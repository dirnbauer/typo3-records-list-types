<?php

declare(strict_types=1);

use Webconsulting\RecordsListTypes\Controller\Ajax\CanvasLayoutController;
use Webconsulting\RecordsListTypes\Controller\Ajax\ViewModeController;

/**
 * AJAX routes for the Records List Types extension
 */
return [
    // Save view mode preference
    'records_list_types_set_view_mode' => [
        'path' => '/records-list-types/set-view-mode',
        'target' => ViewModeController::class . '::setViewModeAction',
    ],
    // Get current view mode
    'records_list_types_get_view_mode' => [
        'path' => '/records-list-types/get-view-mode',
        'target' => ViewModeController::class . '::getViewModeAction',
    ],
    // Save canvas card arrangement
    'records_list_types_canvas_layout_save' => [
        'path' => '/records-list-types/canvas-layout/save',
        'methods' => ['POST'],
        'target' => CanvasLayoutController::class . '::saveAction',
        'inheritAccessFromModule' => 'records',
    ],
    // Reset canvas card arrangement
    'records_list_types_canvas_layout_reset' => [
        'path' => '/records-list-types/canvas-layout/reset',
        'methods' => ['POST'],
        'target' => CanvasLayoutController::class . '::resetAction',
        'inheritAccessFromModule' => 'records',
    ],
];
