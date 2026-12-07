<?php

declare(strict_types=1);

return [
    'system_database' => [
        'parent' => 'system',
        'access' => 'admin',
        'path' => '/module/system/dbint',
        'iconIdentifier' => 'module-dbint',
        'labels' => 'backend.modules.system',
        'appearance' => [
            'dependsOnSubmodules' => true,
        ],
        'showSubmoduleOverview' => true,
    ],
];
