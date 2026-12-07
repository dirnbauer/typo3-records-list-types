<?php

declare(strict_types=1);

use Webconsulting\RecordsListTypes\Tests\Functional\Filter\Fixtures\FixtureItemsProcFunc;

/*
 * Workspace-aware fixture table with TCA that differs from the core tables the
 * filter defaults were written for:
 *
 * - ctrl.label points to "internal_code", a database column that has no entry
 *   in "columns" (it only exists in ext_tables.sql);
 * - no enablecolumns, therefore no "hidden" field;
 * - native DATE and DATETIME columns next to integer timestamps;
 * - select fields fed by itemsProcFunc and by foreign_table;
 * - "virtual_note", a TCA column of type "none" without a database column.
 */
return [
    'ctrl' => [
        'title' => 'Filter fixture item',
        'label' => 'internal_code',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'versioningWS' => true,
        'default_sortby' => 'uid',
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'types' => [
        '0' => [
            'showitem' => 'name, native_date, native_datetime, stamp, nullable_stamp, status, code, proc_level, related_page, flag, categories',
        ],
    ],
    'columns' => [
        'name' => [
            'label' => 'Name',
            'config' => [
                'type' => 'input',
            ],
        ],
        'native_date' => [
            'label' => 'Native date',
            'config' => [
                'type' => 'datetime',
                'format' => 'date',
                'dbType' => 'date',
                'nullable' => true,
            ],
        ],
        'native_datetime' => [
            'label' => 'Native datetime',
            'config' => [
                'type' => 'datetime',
                'dbType' => 'datetime',
                'nullable' => true,
            ],
        ],
        'stamp' => [
            'label' => 'Integer timestamp',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
            ],
        ],
        'nullable_stamp' => [
            'label' => 'Nullable integer timestamp',
            'config' => [
                'type' => 'datetime',
                'nullable' => true,
            ],
        ],
        'status' => [
            'label' => 'Status',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'Draft', 'value' => 'draft'],
                    ['label' => 'Published', 'value' => 'published'],
                    ['label' => 'Archived', 'value' => 'archived'],
                ],
                'default' => 'draft',
            ],
        ],
        'code' => [
            'label' => 'Numeric-looking code stored as string',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [
                    ['label' => 'Zero', 'value' => '0'],
                    ['label' => 'One', 'value' => '1'],
                    ['label' => 'Leading zero', 'value' => '01'],
                    ['label' => 'Hundred', 'value' => '100'],
                ],
                'default' => '0',
            ],
        ],
        'proc_level' => [
            'label' => 'Level from itemsProcFunc',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'items' => [],
                'itemsProcFunc' => FixtureItemsProcFunc::class . '->addLevels',
                'default' => '',
            ],
        ],
        'related_page' => [
            'label' => 'Related page (foreign_table)',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectSingle',
                'foreign_table' => 'pages',
                'items' => [],
                'default' => 0,
            ],
        ],
        'flag' => [
            'label' => 'Flag',
            'config' => [
                'type' => 'check',
                'default' => 0,
            ],
        ],
        'categories' => [
            'config' => [
                'type' => 'category',
            ],
        ],
        'virtual_note' => [
            'label' => 'Virtual note without database column',
            'config' => [
                'type' => 'none',
            ],
        ],
    ],
];
