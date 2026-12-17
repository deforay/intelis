<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * The lab metadata sync records, as its time, the moment before it read any
 * table. Recorded after the upload, it was later than every change saved
 * while the upload was under way, and the next run never sent those changes.
 */
final class LabMetadataSenderTimingTest extends TestCase
{
    public function testTheSyncTimeIsTakenBeforeAnyTableIsRead(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/app/tasks/remote/lab-metadata-sender.php');

        $taken = strpos($source, '$syncStartedAt = DateUtility::getCurrentDateTime();');
        $firstRead = strpos($source, '$batchReader->changed(');
        self::assertNotFalse($taken, 'the sync time is taken');
        self::assertNotFalse($firstRead);
        self::assertLessThan($firstRead, $taken, 'before the first table is read');
        self::assertStringContainsString("['last_lab_metadata_sync' => \$syncStartedAt]", $source);
        self::assertSame(1, substr_count($source, "'last_lab_metadata_sync' =>"), 'and nothing else sets it');
    }

    /** The spec of one batched table, as the sender writes it. */
    private static function spec(string $source, string $table): string
    {
        $start = strpos($source, "'$table' => [");
        self::assertNotFalse($start, "$table is batched");
        return substr($source, $start, strpos($source, '],', $start) - $start);
    }

    /**
     * Activity events are only added, so their batch goes on from the last row
     * sent. A usage row is revised in place, so its batch reads its last second
     * again: past the last row sent, a revision within that second was lost.
     */
    public function testOnlyTheActivityBatchGoesOnFromItsLastRow(): void
    {
        $root = dirname(__DIR__, 3);
        $source = (string) file_get_contents($root . '/app/tasks/remote/lab-metadata-sender.php');

        self::assertStringContainsString(
            "'idWatermark' => 'last_instrument_activity_id'",
            self::spec($source, 'instrument_activity_log')
        );
        self::assertStringContainsString(
            '`last_instrument_activity_id`',
            (string) file_get_contents($root . '/sql/init.sql')
        );
        $usage = self::spec($source, 'instrument_usage_statistics_daily');
        self::assertStringContainsString("'idColumn' => 'usage_statistic_id'", $usage);
        self::assertStringNotContainsString('idWatermark', $usage);
    }
}
