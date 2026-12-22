<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\EidService;
use App\Utilities\MiscUtility;
use App\Utilities\RunOnceUtility;
use App\Utilities\SpreadsheetUtility;

use const COUNTRY\DRC;

/*
 * @run-once-background
 *
 * One-time correction of the infant's age on the EID requests of one country form.
 *
 * The request form counted the age to the day of typing, not to the day the sample
 * was collected. A request typed months later holds an age months too high. The form
 * counts it to the collection now, and this corrects the requests saved before. See
 * EidService::recordedAgeAtCollection() for the requests that keep their age.
 *
 * The audit log keeps the row after a change, not before it. So each old age goes to
 * var/run-once/infant-ages-before-correction.csv first. The file holds no patient
 * details. Without the file nothing changes, and the next upgrade tries again.
 *
 * The STS and each lab run this and reach the same ages, so last_modified_datetime and
 * data_sync stay, and old requests are not sent again. A lab that sends an old age
 * later does not undo it: the STS counts the age again as it receives the result.
 */

RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    if ((int) $general->getGlobalConfig('vl_form') !== DRC) {
        return;
    }

    $folder = VAR_PATH . '/run-once';
    MiscUtility::makeDirectory($folder);
    // Added to, never replaced: a second run must not lose the ages of the first.
    $before = fopen("$folder/infant-ages-before-correction.csv", 'a');
    if ($before === false) {
        throw new RuntimeException("Could not write the old ages in $folder.");
    }

    $ages = ['child_age', 'child_age_in_weeks', 'child_age_in_days'];
    $corrected = 0;
    $lastId = 0;
    while (
        $rows = $db->rawQuery(
            'SELECT eid_id, child_dob, sample_collection_date, ' . implode(', ', $ages) . '
               FROM form_eid WHERE eid_id > ? ORDER BY eid_id LIMIT 500',
            [$lastId]
        )
    ) {
        foreach ($rows as $row) {
            $lastId = (int) $row['eid_id'];
            $new = array_filter(
                EidService::recordedAgeAtCollection($row),
                static fn(int $age, string $column): bool => (string) $row[$column] !== (string) $age,
                ARRAY_FILTER_USE_BOTH
            );
            if ($new === []) {
                continue;
            }
            $old = [$lastId, ...array_map(static fn(string $column) => $row[$column], $ages)];
            if (SpreadsheetUtility::putCsv($before, $old) === false || !fflush($before)) {
                throw new RuntimeException("Could not write the old age of request $lastId.");
            }
            // The dates and the old ages are compared again, so a request edited meanwhile keeps its edit.
            $db->rawQuery(
                'UPDATE form_eid SET ' . implode(', ', array_map(static fn($column) => "$column = ?", array_keys($new)))
                    . ' WHERE eid_id = ? AND child_dob = ? AND sample_collection_date = ? AND '
                    . implode(' AND ', array_map(static fn($column) => "$column <=> ?", $ages)),
                [
                    ...array_values($new), $lastId, $row['child_dob'], $row['sample_collection_date'],
                    ...array_map(static fn(string $column) => $row[$column], $ages),
                ]
            );
            $corrected += max(0, $db->count);
        }
        usleep(100000);
    }
    fclose($before);

    MiscUtility::safeCliEcho("Infant ages counted to the collection date: $corrected request(s) corrected." . PHP_EOL);
});
