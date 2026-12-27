<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\DatabaseService;
use App\Utilities\RunOnceUtility;

/*
 * Makes sample_package_code VARCHAR(64) in the tables where it is still TEXT.
 *
 * Migration 5.2.7 changed this column, but on some servers form_eid still has it
 * as TEXT. A table where it is VARCHAR already is not touched. A table with a code
 * longer than 64 characters is left as it is, and the script runs again with the
 * next upgrade.
 */
RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    $left = [];
    foreach (['form_vl', 'form_eid', 'form_cd4'] as $table) {
        $column = $db->rawQueryOne(
            "SELECT CHARACTER_SET_NAME AS charset, COLLATION_NAME AS collation
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'sample_package_code'
                AND DATA_TYPE LIKE '%text'",
            [$table]
        );
        if (empty($column)) {
            continue;
        }

        $longest = $db->rawQueryOne("SELECT MAX(CHAR_LENGTH(sample_package_code)) AS longest FROM `$table`");
        if ((int) ($longest['longest'] ?? 0) > 64) {
            echo "$table.sample_package_code stays TEXT: a code has {$longest['longest']} characters." . PHP_EOL;
            $left[] = $table;
            continue;
        }

        // Strict: a longer code saved since the check stops the change, and is not cut.
        $db->rawQuery("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',STRICT_ALL_TABLES')");
        // A long report on this table must not hold up the upgrade and every save behind it.
        $db->rawQuery('SET SESSION lock_wait_timeout = 60');
        $db->rawQuery(
            "ALTER TABLE `$table` MODIFY `sample_package_code` VARCHAR(64)
             CHARACTER SET {$column['charset']} COLLATE {$column['collation']} NULL DEFAULT NULL"
        );
        if ($db->getLastErrno() > 0) {
            throw new RuntimeException("$table: " . $db->getLastError());
        }
        echo "$table.sample_package_code is now VARCHAR(64)." . PHP_EOL;
    }

    if ($left !== []) {
        throw new RuntimeException('sample_package_code is too long for VARCHAR(64) in ' . implode(', ', $left));
    }
});
