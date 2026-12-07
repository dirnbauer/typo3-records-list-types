<?php

declare(strict_types=1);

/*
 * Fixture table without workspace support. Inside a workspace its rows are
 * always the live rows, so filters must behave exactly as in LIVE.
 */
return [
    'ctrl' => [
        'title' => 'Filter fixture plain record',
        'label' => 'title',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'default_sortby' => 'uid',
        'enablecolumns' => [
            'disabled' => 'hidden',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'types' => [
        '0' => [
            'showitem' => 'title, hidden',
        ],
    ],
    'columns' => [
        'title' => [
            'label' => 'Title',
            'config' => [
                'type' => 'input',
            ],
        ],
        'hidden' => [
            'label' => 'Hidden',
            'config' => [
                'type' => 'check',
                'default' => 0,
            ],
        ],
    ],
];
