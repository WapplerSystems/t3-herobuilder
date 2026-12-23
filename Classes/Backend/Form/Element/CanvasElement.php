<?php

declare(strict_types=1);

namespace WapplerSystems\Herobuilder\Backend\Form\Element;

use Doctrine\DBAL\Exception as DbalException;
use TYPO3\CMS\Backend\Form\Element\AbstractFormElement;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Page\JavaScriptModuleInstruction;
use TYPO3\CMS\Core\SystemResource\Publishing\SystemResourcePublisherInterface;
use TYPO3\CMS\Core\SystemResource\Publishing\UriGenerationOptions;
use TYPO3\CMS\Core\SystemResource\SystemResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\StringUtility;
use WapplerSystems\Herobuilder\Domain\Composition;
use WapplerSystems\Herobuilder\Service\TemplateStorage;

/**
 * Custom FormEngine node: renders the drag & drop hero canvas for one collage's `composition` field.
 *
 * The visible <input> is a hidden field carrying the composition JSON; the ES module
 * `@wapplersystems/herobuilder/canvas.js` turns the stage into an interactive editor and
 * writes the JSON back on every change. JS is registered ONLY via the result array so the
 * node also works when loaded through IRRE/AJAX.
 */
class CanvasElement extends AbstractFormElement
{
    /**
     * Device glyphs for the breakpoint buttons (16px, currentColor) — the phone/tablet/screen
     * shape makes the target device readable at a glance, label + width only confirm it.
     */
    private const DEVICE_ICONS = [
        'phone' => '<rect x="4.5" y="1.5" width="7" height="13" rx="1.5"/><path d="M7 12.6h2"/>',
        'tablet' => '<rect x="3" y="1.5" width="10" height="13" rx="1.5"/><path d="M7 12.6h2"/>',
        'laptop' => '<rect x="2.5" y="2.5" width="11" height="8" rx="1"/><path d="M1 12.8h14"/>',
        'desktop' => '<rect x="1.5" y="2.5" width="13" height="8.5" rx="1"/><path d="M6 13.5h4M8 11v2.5"/>',
        'wide' => '<rect x="0.8" y="3.5" width="14.4" height="7.5" rx="1"/><path d="M5.5 13.5h5"/>',
    ];

    /** Which glyph represents which breakpoint. */
    private const BREAKPOINT_DEVICES = [
        'xs' => 'phone',
        'sm' => 'phone',
        'md' => 'tablet',
        'lg' => 'laptop',
        'xl' => 'desktop',
        'xxl' => 'desktop',
        'xxxl' => 'wide',
    ];

    public function __construct(
        private readonly HashService $hashService,
        private readonly IconFactory $iconFactory,
        private readonly SystemResourceFactory $systemResourceFactory,
        private readonly SystemResourcePublisherInterface $resourcePublisher,
    ) {}

    public function render(): array
    {
        $resultArray = $this->initializeResultArray();
        $parameterArray = $this->data['parameterArray'];
        $config = $parameterArray['fieldConf']['config'] ?? [];

        $itemName = (string)$parameterArray['itemFormElName'];
        $itemValue = (string)($parameterArray['itemFormElValue'] ?? '');
        $fieldId = StringUtility::getUniqueId('herobuilder-');

        // Stage aspect ratios come from page TSconfig (tx_herobuilder.stages.<bp>.ratio) so the
        // editor matches the frontend per site — e.g. a flatter hero for a given site.
        // Both stage modes are handed to the editor: the content element's `stage_mode` field sits
        // in the same form, and canvas.js switches as soon as it changes — before it is saved.
        $tsStages = Composition::parseTsConfigStages((array)($this->data['pageTsConfig']['tx_herobuilder.']['stages.'] ?? []));
        $stagesByMode = [
            Composition::STAGE_MODE_RATIO => Composition::stageConfig($tsStages, Composition::STAGE_MODE_RATIO),
            Composition::STAGE_MODE_HEIGHT => Composition::stageConfig($tsStages, Composition::STAGE_MODE_HEIGHT),
        ];
        [$contentUid, $stageMode] = $this->parentStageMode();
        $stages = $stagesByMode[$stageMode];
        $classes = $this->layerClasses();

        // TYPO3 Link Browser wiring: a proxy input the browser writes into (change event),
        // plus the wizard_link URL (same params the core link field uses).
        $linkProxyName = 'herobuilder_link_' . substr(md5($itemName), 0, 12);
        $linkWizardUrl = (string)GeneralUtility::makeInstance(UriBuilder::class)->buildUriFromRoute('wizard_link', [
            'P' => [
                'params' => ['allowedTypes' => 'page,url,file,folder,mail,telephone,record'],
                'table' => 'tx_herobuilder_collage',
                'uid' => (int)($this->data['databaseRow']['uid'] ?? 0),
                'pid' => (int)($this->data['databaseRow']['pid'] ?? 0),
                'field' => 'composition',
                'formName' => 'editform',
                'itemName' => $linkProxyName,
                'hmac' => $this->hashService->hmac('editform' . $linkProxyName, 'wizard_js'),
            ],
        ]);

        // Field information / wizards (labels, help).
        $fieldInformationResult = $this->renderFieldInformation();
        $resultArray = $this->mergeChildReturnIntoExistingResult(
            $resultArray,
            $fieldInformationResult,
            false
        );

        // Mobile first: the editor opens on the smallest breakpoint, the base every larger one
        // inherits from — same choice canvas.js makes, so the markup below already matches the
        // first render.
        $activeBp = Composition::BREAKPOINTS[0];

        // Breakpoint switcher: plain toggle buttons, NOT tabs — canvas.js animates the stage
        // and every layer over to the geometry stored for the picked breakpoint.
        $bpButtons = [];
        foreach (Composition::BREAKPOINTS as $bp) {
            $active = $bp === $activeBp;
            $bpButtons[] = sprintf(
                '<button type="button" class="btn btn-sm btn-default herobuilder-bp t3js-herobuilder-bp%s"'
                . ' data-breakpoint="%s" aria-pressed="%s" title="%s · %dpx · %s">'
                . '%s<span class="herobuilder-bp-label">%s</span><span class="herobuilder-bp-meta">%d</span>'
                . '</button>',
                $active ? ' active' : '',
                htmlspecialchars($bp),
                $active ? 'true' : 'false',
                htmlspecialchars(strtoupper($bp)),
                (int)$stages[$bp]['width'],
                htmlspecialchars($stages[$bp]['height'] ?? $stages[$bp]['ratio']),
                $this->deviceIcon($bp),
                htmlspecialchars(strtoupper($bp)),
                (int)$stages[$bp]['width']
            );
        }

        $initData = [
            'fieldId' => $fieldId,
            'name' => $itemName,
            'breakpoints' => Composition::BREAKPOINTS,
            'activeBp' => $activeBp,
            'minStageHeight' => Composition::MIN_STAGE_HEIGHT,
            'stages' => $stages,
            'stagesByMode' => $stagesByMode,
            'stageMode' => $stageMode,
            'recordTstamp' => (int)($this->data['databaseRow']['tstamp'] ?? 0),
            'stageModeField' => $contentUid !== '' ? 'data[tt_content][' . $contentUid . '][stage_mode]' : '',
            'classes' => $classes,
            'defaultClasses' => $this->defaultLayerClasses($classes),
            'classGroups' => Composition::layerClassGroupsFromTsConfig(
                (array)($this->data['pageTsConfig']['tx_herobuilder.']['layerClassGroups.'] ?? [])
            ),
            'labels' => $this->jsLabels(),
            'uid' => (int)($this->data['databaseRow']['uid'] ?? 0),
            'pid' => (int)($this->data['databaseRow']['pid'] ?? ($this->data['effectivePid'] ?? 0)),
            'linkWizardUrl' => $linkWizardUrl,
            'linkProxyName' => $linkProxyName,
            'templatePid' => GeneralUtility::makeInstance(TemplateStorage::class)->pidFor((int)($this->data['effectivePid'] ?? $this->data['databaseRow']['pid'] ?? 0)),
            'value' => $itemValue,
            // Same URL the deprecated PathUtility::getPublicResourceWebPath() produced:
            // site-path prefixed, no cache busting.
            'moveableUrl' => (string)$this->resourcePublisher->generateUri(
                $this->systemResourceFactory->createPublicResource(
                    'EXT:herobuilder/Resources/Public/JavaScript/Vendor/moveable.min.js'
                ),
                $this->data['request'] ?? null,
                new UriGenerationOptions(cacheBusting: false),
            ),
        ];

        $html = [];
        $html[] = '<div class="formengine-field-item t3js-formengine-field-item">';
        $html[] = $fieldInformationResult['html'];
        $html[] = '<div class="form-wizards-wrap"><div class="form-wizards-element">';
        $html[] = '<div class="herobuilder" id="' . htmlspecialchars($fieldId) . '"';
        $html[] = ' data-herobuilder="' . htmlspecialchars(json_encode($initData, JSON_HEX_QUOT | JSON_HEX_APOS | JSON_THROW_ON_ERROR)) . '">';

        // ---- Toolbar: title | actions --------------------------------------
        $html[] = '<div class="herobuilder-toolbar">';
        $html[] = '<div class="herobuilder-title">' . htmlspecialchars($this->getLabel('editor.title', 'Composition')) . '</div>';
        $html[] = '<div class="herobuilder-actions">';
        // Undo / redo drive the in-memory history stack in canvas.js (disabled state is toggled there).
        $html[] = $this->iconButton('t3js-herobuilder-undo', 'actions-undo', 'button.undo', 'Undo');
        $html[] = $this->iconButton('t3js-herobuilder-redo', 'actions-redo', 'button.redo', 'Redo');
        $html[] = $this->iconButton('t3js-herobuilder-add', 'actions-image', 'button.addImage', 'Add image');
        $html[] = $this->iconButton('t3js-herobuilder-add-text', 'content-text', 'button.addText', 'Add text');
        $html[] = $this->iconButton('t3js-herobuilder-add-button', 'actions-link', 'button.addButton', 'Add button');
        // Snapping toggle. Pressed state and persistence live in canvas.js (localStorage), the
        // markup only ships the initial state so the button does not flicker on load.
        $html[] = sprintf(
            '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-magnet" aria-pressed="false" title="%s">%s <span>%s</span></button>',
            htmlspecialchars($this->getLabel('magnet.hint', 'Snap layers to stage edges, centre and other layers while dragging')),
            $this->magnetIcon(),
            htmlspecialchars($this->getLabel('button.magnet', 'Snap'))
        );
        $html[] = '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-templates">' . htmlspecialchars($this->getLabel('button.templates', 'Templates')) . '</button>';
        $html[] = '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-save-template">' . htmlspecialchars($this->getLabel('button.saveTemplate', 'Save as template')) . '</button>';
        $html[] = '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-export">' . htmlspecialchars($this->getLabel('button.export', 'Export image')) . '</button>';
        $html[] = '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-preview">' . htmlspecialchars($this->getLabel('button.preview', 'Live preview')) . '</button>';
        // Help: a dialog with the concepts, plus the switch for the inline help texts (canvas.js).
        $html[] = '<button type="button" class="btn btn-sm btn-default t3js-herobuilder-help" title="'
            . htmlspecialchars($this->getLabel('help.title', 'How the Hero Builder works')) . '">'
            . '<span class="herobuilder-help-icon" aria-hidden="true">?</span> '
            . htmlspecialchars($this->getLabel('help.button', 'Help')) . '</button>';
        $html[] = '</div>';
        $html[] = '</div>';

        // ---- Breakpoint bar (its own row below the toolbar) -----------------
        $html[] = '<div class="herobuilder-breakpoints">';
        $html[] = '<div class="herobuilder-bpbar" role="group" aria-label="'
            . htmlspecialchars($this->getLabel('breakpoints.label', 'Breakpoint')) . '">'
            . implode('', $bpButtons) . '</div>';
        // Inline help (hidden with the editor's "help texts" switch, see canvas.js).
        $html[] = '<div class="hb-help herobuilder-bp-help">'
            . htmlspecialchars($this->getLabel('help.bp', 'Mobile first: a breakpoint without settings of its own takes those of the next smaller one.')) . '</div>';
        $html[] = '</div>';

        // ---- 3-column grid --------------------------------------------------
        $html[] = '<div class="herobuilder-grid">';

        // Left sidebar: layer panel (populated by JS into .herobuilder-layerlist)
        $html[] = '<div class="herobuilder-sidebar herobuilder-sidebar-left">';
        $html[] = '<div class="herobuilder-sidebar-head">' . htmlspecialchars($this->getLabel('list.title', 'Layers')) . '</div>';
        $html[] = '<div class="herobuilder-layerlist"></div>';
        $html[] = '</div>';

        // Center: canvas with stage + zoom badge (preview iframe mounts here via JS).
        // Width AND height are explicit px rather than aspect-ratio, because canvas.js
        // transitions both when morphing the stage to another breakpoint.
        [$stageW, $stageH] = $this->stageBox($stages[$activeBp]);
        $html[] = '<div class="herobuilder-canvas">';
        // Zoom picker, floating over the top-right of the stage area (options filled by JS,
        // because the available steps depend on the breakpoint's minimum zoom).
        $html[] = '<div class="herobuilder-zoom"><select class="form-select form-select-sm t3js-herobuilder-zoom" aria-label="'
            . htmlspecialchars($this->getLabel('zoom.label', 'Zoom')) . '"></select></div>';
        $html[] = '<div class="herobuilder-stage-wrap">';
        // Light checkerboard like the live preview: in the frontend the stage is transparent over
        // the (usually light) page, so a dark stage would hide dark text that is fine on the site.
        // It only shows while the server rendering loads — that document paints the page background.
        $html[] = '<div class="herobuilder-stage t3js-herobuilder-stage" style="position:relative;width:' . $stageW . 'px;height:' . $stageH . 'px;background:#fff repeating-conic-gradient(#eee 0% 25%,transparent 0% 50%) 50% / 20px 20px;overflow:hidden;border:1px solid var(--typo3-component-border-color,#ccc);border-radius:4px;"></div>';
        $html[] = '</div>'; // .herobuilder-stage-wrap
        $html[] = '</div>'; // .herobuilder-canvas

        // Right sidebar: property tabs + panel body (populated by JS)
        $html[] = '<div class="herobuilder-sidebar herobuilder-sidebar-right">';
        $html[] = '<div class="herobuilder-proptabs">';
        $html[] = '<button type="button" class="herobuilder-proptab active" data-tab="content">' . htmlspecialchars($this->getLabel('panel.tabContent', 'Content')) . '</button>';
        $html[] = '<button type="button" class="herobuilder-proptab" data-tab="style">' . htmlspecialchars($this->getLabel('panel.tabStyle', 'Design')) . '</button>';
        $html[] = '<button type="button" class="herobuilder-proptab" data-tab="position">' . htmlspecialchars($this->getLabel('panel.tabPosition', 'Position')) . '</button>';
        $html[] = '<button type="button" class="herobuilder-proptab" data-tab="anim">' . htmlspecialchars($this->getLabel('panel.tabAnimation', 'Animation')) . '</button>';
        $html[] = '</div>';
        $html[] = '<div class="herobuilder-panel"></div>';
        $html[] = '</div>';

        $html[] = '</div>'; // .herobuilder-grid

        // Persisted value — kept INSIDE .herobuilder so the JS root query finds it.
        $html[] = sprintf(
            '<input type="hidden" name="%s" value="%s" class="t3js-herobuilder-input" data-formengine-input-name="%s" />',
            htmlspecialchars($itemName),
            htmlspecialchars($itemValue, ENT_QUOTES),
            htmlspecialchars($itemName)
        );

        // Proxy input the TYPO3 Link Browser writes into (not part of the record — no data[] name).
        $html[] = sprintf(
            '<input type="hidden" name="%1$s" value="" data-formengine-input-name="%1$s" class="t3js-herobuilder-linkproxy" />',
            htmlspecialchars($linkProxyName)
        );

        $html[] = '</div>'; // .herobuilder
        $html[] = '</div></div></div>';

        $resultArray['html'] = implode(LF, $html);

        $resultArray['javaScriptModules'][] = JavaScriptModuleInstruction::create(
            '@wapplersystems/herobuilder/Backend/canvas.js'
        )->instance($fieldId);

        $resultArray['stylesheetFiles'][] = 'EXT:herobuilder/Resources/Public/Css/backend.css';

        return $resultArray;
    }

    /**
     * A toolbar button prefixed with a core TYPO3 icon (rendered inline by the IconFactory).
     */
    private function iconButton(string $cssClass, string $iconIdentifier, string $labelKey, string $default): string
    {
        return sprintf(
            '<button type="button" class="btn btn-sm btn-default %s">%s <span>%s</span></button>',
            htmlspecialchars($cssClass),
            $this->iconFactory->getIcon($iconIdentifier, IconSize::SMALL)->render(),
            htmlspecialchars($this->getLabel($labelKey, $default))
        );
    }

    /**
     * Inline horseshoe-magnet glyph for the snapping toggle. Inline rather than an IconFactory
     * identifier because the TYPO3 core icon set has no magnet.
     */
    private function magnetIcon(): string
    {
        return '<svg class="herobuilder-magnet-icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"'
            . ' fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round">'
            . '<path d="M4 13V7a4 4 0 0 1 8 0v6"/><path d="M4 10h3"/><path d="M9 10h3"/>'
            . '</svg>';
    }

    /**
     * Inline device glyph for a breakpoint button (falls back to the desktop shape for
     * breakpoints without an explicit mapping).
     */
    private function deviceIcon(string $bp): string
    {
        $device = self::BREAKPOINT_DEVICES[$bp] ?? 'desktop';
        return '<svg class="herobuilder-bp-icon" viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"'
            . ' fill="none" stroke="currentColor" stroke-width="1.2" stroke-linecap="round" stroke-linejoin="round">'
            . self::DEVICE_ICONS[$device]
            . '</svg>';
    }

    /**
     * The content element this collage belongs to (uid, or a NEW… id while unsaved) and its
     * stored stage mode. Inside the content element's form the inline parent is known; a collage
     * opened on its own carries the link in content_uid.
     *
     * @return array{0: string, 1: string}
     */
    private function parentStageMode(): array
    {
        $contentUid = ($this->data['inlineParentTableName'] ?? '') === 'tt_content'
            ? (string)($this->data['inlineParentUid'] ?? '')
            : (string)(int)($this->data['databaseRow']['content_uid'] ?? 0);
        if ($contentUid === '0') {
            $contentUid = '';
        }
        $mode = null;
        if (ctype_digit($contentUid)) {
            try {
                // getRecordWSOL, not Connection::select(): the latter applies the frontend
                // restrictions (a hidden content element — the usual state of a hero being
                // prepared — was not found and fell back to "ratio") and ignores workspaces.
                $mode = BackendUtility::getRecordWSOL('tt_content', (int)$contentUid, ['stage_mode'])['stage_mode'] ?? null;
            } catch (DbalException $e) {
                // AbstractNode is LoggerAware; the logger is set when the node is instantiated.
                $this->logger?->warning(Composition::STAGE_MODE_SCHEMA_HINT, ['exception' => $e]);
            }
        }
        return [$contentUid, Composition::normalizeStageMode($mode)];
    }

    /**
     * Rendered stage box [width, height] in px for a stage config, so the initial markup already
     * carries the exact box canvas.js animates between (no jump on the first render).
     *
     * Height follows from width ÷ ratio; a box flatter than Composition::MIN_STAGE_HEIGHT is
     * scaled up as a whole (ratio preserved) — the same zoom canvas.js opens that breakpoint at.
     * It is only the opening view: the picker offers the whole ladder down from 100%.
     *
     * @param array{ratio: string, ratioCss: string, width: int} $stage
     * @return array{0: int, 1: int}
     */
    private function stageBox(array $stage): array
    {
        $parts = array_map('floatval', explode(':', $stage['ratio']));
        $w = (float)$stage['width'];
        if (($parts[0] ?? 0) <= 0 || ($parts[1] ?? 0) <= 0 || $w <= 0) {
            return [(int)$w, 0];
        }
        $h = $w * $parts[1] / $parts[0];
        if ($h < Composition::MIN_STAGE_HEIGHT) {
            $w *= Composition::MIN_STAGE_HEIGHT / $h;
            $h = Composition::MIN_STAGE_HEIGHT;
        }
        return [(int)round($w), (int)round($h)];
    }

    private function getLabel(string $key, string $default): string
    {
        $label = $this->getLanguageService()->sL(
            'LLL:EXT:herobuilder/Resources/Private/Language/locallang_db.xlf:' . $key
        );
        return $label !== '' ? $label : $default;
    }

    /**
     * Localized UI strings handed to the canvas JS (so the editor is fully translatable).
     *
     * @return array<string, string>
     */
    private function jsLabels(): array
    {
        $keys = [
            'panel.text', 'panel.tag', 'tag.div', 'tag.p', 'tag.h1', 'tag.h2', 'tag.h3', 'tag.h4', 'tag.h5', 'tag.h6',
            'panel.classes', 'panel.animation', 'panel.delay', 'panel.duration',
            'panel.fit', 'panel.visible', 'panel.deleteLayer', 'panel.noClasses', 'panel.classUnavailable', 'panel.animNone',
            'fit.fill', 'fit.cover', 'fit.contain', 'list.empty', 'list.hidden', 'prompt.fileUid',
            'ctx.align', 'ctx.alignLeft', 'ctx.alignCenterH', 'ctx.alignRight', 'ctx.alignTop',
            'ctx.alignMiddle', 'ctx.alignBottom', 'ctx.fillStage', 'ctx.fillStagePlain',
            'ctx.matchLarger', 'bp.own', 'bp.inherited', 'bp.reset', 'ctx.toFront', 'ctx.toBack',
            'panel.geometry', 'panel.heightAuto', 'panel.focus', 'panel.overlay', 'panel.overlayImage', 'panel.overlayColor',
            'overlay.own', 'overlay.inherited', 'overlay.base', 'panel.align', 'panel.alignV', 'ctx.alignLeft', 'ctx.alignCenterH',
            'ctx.alignRight', 'list.reorder', 'list.toggleVisible', 'list.toggleLock',
            'list.duplicate', 'zoom.in', 'zoom.out', 'zoom.reset', 'zoom.fit', 'zoom.label',
            'preview.replay', 'preview.replayNoAnim', 'preview.replayNoImage', 'preview.replayNone',
            'button.matchLarger', 'button.preview', 'panel.link', 'link.choose', 'link.remove',
            'panel.alt', 'panel.altFromFile', 'panel.altNone', 'hint.buttonNoLink', 'hint.imageLinkNoAlt',
            'panel.empty', 'panel.visibleOn', 'panel.classesOther', 'panel.overlayLocked', 'list.delete', 'list.typeText', 'list.typeButton',
            'template.title', 'template.apply', 'template.applyBtn', 'template.savePrompt', 'template.saved',
            'template.applyHint', 'template.empty', 'template.saveError',
            'button.templates', 'button.saveTemplate', 'template.duplicate', 'template.duplicated', 'template.rename',
            'template.renamed', 'template.delete', 'template.deleteConfirm', 'template.deleted', 'template.actionError',
            'template.preset', 'template.presetHint', 'template.cancel', 'template.save',
            'layer.newText', 'layer.newButton',
            'bg.title', 'bg.type', 'bg.none', 'bg.color', 'bg.linear', 'bg.radial', 'bg.from', 'bg.to', 'bg.angle', 'bg.linearShort', 'bg.radialShort', 'bg.swap',
            'button.export', 'export.title', 'export.hint', 'export.rendering', 'export.error',
            'draft.available', 'draft.restore', 'draft.discard',
            'panel.imageEdit', 'panel.flipH', 'panel.flipV', 'panel.crop', 'panel.cropReset',
            'panel.autoTrim', 'trim.none', 'trim.already', 'panel.artDirection',
            'crop.hint', 'crop.cancel', 'crop.reset', 'crop.apply',
            'sidebar.collapse', 'sidebar.expand',
            'button.magnet', 'magnet.hint', 'magnet.on', 'magnet.off', 'magnet.suspended', 'magnet.altHint',
            'help.button', 'help.title', 'help.showHints', 'help.showHintsNote', 'help.close',
            'help.fit', 'hint.fitDistort', 'help.height', 'help.visible', 'help.overlay', 'help.anim', 'help.slide',
            'list.lockHint', 'list.slideHint',
            'help.s.stage.title', 'help.s.stage.text', 'help.s.layers.title', 'help.s.layers.text',
            'help.s.images.title', 'help.s.images.text', 'help.s.position.title', 'help.s.position.text',
            'help.s.design.title', 'help.s.design.text', 'help.s.anim.title', 'help.s.anim.text',
            'help.s.slide.title', 'help.s.slide.text', 'help.s.templates.title', 'help.s.templates.text',
            'help.s.keys.title', 'help.s.keys.text',
        ];
        $labels = [];
        foreach ($keys as $key) {
            $labels[$key] = $this->getLabel($key, $key);
        }
        return $labels;
    }

    /**
     * Classes a new text / button layer starts with: page TSconfig
     * `tx_herobuilder.defaultLayerClasses.text|button` (space-separated). Only classes offered for
     * that layer type in layerClasses are kept — the same whitelist the frontend applies — so a
     * typo cannot put an unknown class on every new layer. Without configuration: text none,
     * button `btn btn-primary` (as before).
     *
     * @param array<string, list<array{value: string, label: string}>> $classes
     * @return array{text: string, button: string}
     */
    private function defaultLayerClasses(array $classes): array
    {
        $conf = $this->data['pageTsConfig']['tx_herobuilder.']['defaultLayerClasses.'] ?? [];
        $fallback = ['text' => '', 'button' => 'btn btn-primary'];
        $out = [];
        foreach ($fallback as $type => $default) {
            $configured = is_array($conf) && isset($conf[$type]) ? (string)$conf[$type] : null;
            if ($configured === null) {
                $out[$type] = $default;
                continue;
            }
            $allowed = array_column($classes[$type] ?? [], 'value');
            $tokens = preg_split('/\s+/', trim($configured)) ?: [];
            $out[$type] = implode(' ', array_values(array_unique(array_filter(
                $tokens,
                static fn(string $c): bool => $c !== '' && in_array($c, $allowed, true)
            ))));
        }
        return $out;
    }

    /**
     * Predefined layer CSS classes per layer type from page TSconfig `tx_herobuilder.layerClasses`
     * (see Composition::layerClassesFromTsConfig()). Same source the frontend validates against.
     *
     * @return array<string, list<array{value: string, label: string}>> type => classes
     */
    private function layerClasses(): array
    {
        $conf = $this->data['pageTsConfig']['tx_herobuilder.']['layerClasses.'] ?? [];
        $byType = [];
        foreach (Composition::layerClassesFromTsConfig(is_array($conf) ? $conf : []) as $type => $classes) {
            $byType[$type] = [];
            foreach ($classes as $value => $label) {
                $byType[$type][] = ['value' => (string)$value, 'label' => $label];
            }
        }
        return $byType;
    }
}
