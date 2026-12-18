<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\CommonService;
use App\Services\VlMessageResultRepairService;
use App\Utilities\RunOnceUtility;
use App\Registries\ContainerRegistry;

/*
 * The repair of restore-target-not-detected-from-vl-message.php, for a standalone
 * instance. A standalone instance receives analyzer results too, so it can hold the
 * same wrong results, but that script runs on a lab (LIS) only. It recorded itself as
 * done on a standalone instance without repairing anything, so this script, under a
 * name of its own, runs the repair there. VlMessageResultRepairService says what it
 * changes.
 *
 * Never on an STS, and not on a lab, which runs the other script.
 */

RunOnceUtility::run(__FILE__, function (): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    if (!$general->isStandaloneInstance()) {
        return;
    }
    ContainerRegistry::get(VlMessageResultRepairService::class)->repair();
});
