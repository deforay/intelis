<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\RunOnceUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);

    if ($general->isSTSInstance()) {
        // Not required on STS — return so the harness still records it as
        // applied (it won't be retried every upgrade) without doing any work.
        return;
    }

    $instrumentResult = $db->rawQuery("SELECT * FROM instruments");

    $updatedOn = DateUtility::getCurrentDateTime();

    // spinnerStart renders this message on its own line directly above the bar,
    // so it is the single "what's running" line followed by the progress bar.
    $total = count($instrumentResult);
    $bar = $total > 0 ? MiscUtility::spinnerStart($total, 'Updating instrument IDs…') : null;

    foreach ($instrumentResult as $row) {

        $oldInstrumentId = null;
        if (is_numeric($row['instrument_id'])) {
            $oldInstrumentId = $row['instrument_id'];
            $instrumentId = MiscUtility::generateULID();
            $db->whereEq('instrument_id', $row['instrument_id']);
            $db->update('instruments', ['instrument_id' => $instrumentId, 'updated_datetime' => $updatedOn]);

            $db->whereEq('instrument_id', $row['instrument_id']);
            $db->update('instrument_controls', ['instrument_id' => $instrumentId, 'updated_datetime' => $updatedOn]);

            $db->whereEq('instrument_id', $row['instrument_id']);
            $db->update('instrument_machines', ['instrument_id' => $instrumentId, 'updated_datetime' => $updatedOn]);
        } else {
            $instrumentId = $row['instrument_id'];
        }

        // A sample points at this instrument when it names the instrument's
        // machine as its platform, or when it carries the instrument's old id.
        $pointAtInstrument = static function (string $table, string $platformColumn) use (
            $db,
            $row,
            $oldInstrumentId,
            $instrumentId
        ): void {
            $conditions = [];
            $params = [];
            if ($row['machine_name'] !== null) {
                $conditions[] = "`$platformColumn` = ?";
                $params[] = (string) $row['machine_name'];
            }
            if (!empty($oldInstrumentId)) {
                $conditions[] = 'instrument_id = ?';
                $params[] = (string) $oldInstrumentId;
            }
            if ($conditions === []) {
                return;
            }
            $db->whereRaw(implode(' OR ', $conditions), $params);
            $db->update($table, ['instrument_id' => $instrumentId]);
        };

        $pointAtInstrument('form_vl', 'vl_test_platform');
        $pointAtInstrument('form_eid', 'eid_test_platform');
        $pointAtInstrument('covid19_tests', 'testing_platform');
        $pointAtInstrument('form_hepatitis', 'hepatitis_test_platform');
        $pointAtInstrument('form_tb', 'tb_test_platform');

        if ($bar !== null) {
            MiscUtility::spinnerAdvance($bar);
        }
    }

    if ($bar !== null) {
        MiscUtility::spinnerFinish($bar);
    }
});
