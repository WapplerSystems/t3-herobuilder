<?php

$EM_CONF['herobuilder'] = [
    'title' => 'Hero Builder',
    'description' => 'Graphical per-breakpoint hero composition builder: drag & drop FAL layers onto a stage, position them per breakpoint, and manage multiple collages as a carousel.',
    'category' => 'fe',
    'author' => 'WapplerSystems',
    'author_email' => 'typo3@wappler.systems',
    'author_company' => 'WapplerSystems',
    'state' => 'beta',
    'version' => '14.0.0',
    'constraints' => [
        'depends' => [
            'typo3' => '14.3.0-14.3.99',
            'backend' => '14.3.0-14.3.99',
            'frontend' => '14.3.0-14.3.99',
            'fluid_styled_content' => '14.3.0-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
