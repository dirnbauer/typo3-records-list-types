<?php

declare(strict_types=1);

use Webconsulting\RecordsListTypes\Integration\RecordlistFilter\RecordlistFilterRouteGuardMiddleware;

return [
    'backend' => [
        'webconsulting/records-list-types/recordlist-filter-route-guard' => [
            'target' => RecordlistFilterRouteGuardMiddleware::class,
            'after' => [
                'typo3/cms-backend/backend-routing',
                'typo3/cms-backend/authentication',
            ],
        ],
    ],
];
