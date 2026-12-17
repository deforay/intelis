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
        self::assertSame(1, preg_match_all('/\\$syncStartedAt\s*=[^=]/', $source), 'nor takes the time again');
    }
}
