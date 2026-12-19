<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Services\TestsService;
use PHPUnit\Framework\TestCase;

/**
 * Result Status, approval and manual result entry find the samples waiting for
 * review by result_status. Without an index on it, MySQL reads every sample of
 * the test to find a queue of a few hundred, so every test's table has one.
 */
final class ResultStatusIndexTest extends TestCase
{
    public function testEveryTestTableIndexesResultStatus(): void
    {
        $init = (string) file_get_contents(dirname(__DIR__, 3) . '/sql/init.sql');
        $missing = [];
        foreach (TestsService::getTestTypes() as $testType => $meta) {
            $table = $meta['tableName'];
            self::assertSame(
                1,
                preg_match('/^CREATE TABLE `' . preg_quote($table, '/') . '` \((.*?)^\) /ms', $init, $create),
                "init.sql creates $table"
            );
            // An index that starts with result_status serves the filter.
            if (preg_match('/^\s*KEY `[^`]+` \(`result_status`[,)]/m', $create[1]) !== 1) {
                $missing[] = "$testType ($table)";
            }
        }

        self::assertSame([], $missing, 'tests without an index on result_status');
    }
}
