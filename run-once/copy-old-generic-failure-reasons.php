<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\DatabaseService;
use App\Utilities\RunOnceUtility;

/*
 * Fills the Custom Tests failure reasons' names and statuses from the columns
 * they were kept in on a drifted table.
 *
 * On at least one lab, r_generic_test_failure_reasons was created with the VL
 * table's columns: failure_id, failure_reason and status. 5.6.2 added
 * test_failure_reason and test_failure_reason_status empty, and 5.9.25 renamed
 * failure_id to test_failure_reason_id. The reasons' names and statuses were
 * still only in the old columns, so the Custom Tests pages listed them blank.
 *
 * Copies a value only where the new column is empty, so nothing entered since
 * is overwritten. On a table without the old columns it does nothing.
 */
RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    $columns = array_column(
        $db->rawQuery(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'r_generic_test_failure_reasons'"
        ),
        'COLUMN_NAME'
    );
    $columns = array_map('strtolower', $columns);

    // New column => the old one it was kept in.
    $pairs = ['test_failure_reason' => 'failure_reason', 'test_failure_reason_status' => 'status'];
    foreach ($pairs as $new => $old) {
        if (!in_array($new, $columns, true) || !in_array($old, $columns, true)) {
            continue;
        }
        $db->rawQuery(
            "UPDATE `r_generic_test_failure_reasons` SET `$new` = `$old`
              WHERE NULLIF(TRIM(`$new`), '') IS NULL AND NULLIF(TRIM(`$old`), '') IS NOT NULL"
        );
        echo "Copied Custom Tests failure reasons' $old into $new where it was empty" . PHP_EOL;
    }
});
