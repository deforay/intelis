<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\CommonService;
use App\Services\VlMessageResultRepairService;
use App\Utilities\RunOnceUtility;
use App\Registries\ContainerRegistry;

/*
 * One-time repair for interfaced VL results stored as the Low or High Viral Load
 * Message from Global Configuration. VlMessageResultRepairService says what it
 * changes.
 *
 * It runs on a lab (LIS) only. Each repaired row is marked unsent and modified now, so
 * the corrected result goes up with the next result sync and replaces the wrong one
 * the STS already has. A standalone instance runs the same repair from
 * restore-target-not-detected-from-vl-message-standalone.php.
 */

RunOnceUtility::run(__FILE__, function (): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);

    // The lab owns its results and its instruments. It repairs its own rows and sends
    // them up again; an STS rewriting a lab's results, or marking them to go back to
    // the lab as requests, is not its place.
    if (!$general->isLISInstance()) {
        return;
    }
    ContainerRegistry::get(VlMessageResultRepairService::class)->repair();
});
