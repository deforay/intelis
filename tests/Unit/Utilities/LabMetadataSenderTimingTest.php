<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\LabMetadataBatchReader;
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
        self::assertSame(1, preg_match_all('/\\$syncStartedAt\s*=[^=]/', $source), 'and not taken again');
        // What saveSent() does with it is tested in LabMetadataBatchReaderTest.
        self::assertStringContainsString(
            '$batchReader->saveSent($batchedWatermarks, $syncStartedAt, ',
            $source,
            'and is the time the sender saves'
        );
    }

    /** An STS that does not know the controls ignores them, so the lab sends them again later. */
    public function testControlsStayWaitingUntilTheStsConfirmsThem(): void
    {
        $waiting = ['instrumentControlResults' => ['last_instrument_control_id' => 6]];

        self::assertSame([], LabMetadataBatchReader::confirmed($waiting, '{"status":"success"}'));
        self::assertSame([], LabMetadataBatchReader::confirmed($waiting, ''));
        self::assertSame(
            ['last_instrument_control_id' => 6],
            LabMetadataBatchReader::confirmed($waiting, '{"stored":["instrumentControlResults"]}')
        );
        self::assertStringContainsString(
            '$batchedWatermarks += LabMetadataBatchReader::confirmed($unconfirmedWatermarks, ',
            (string) file_get_contents(dirname(__DIR__, 3) . '/app/tasks/remote/lab-metadata-sender.php')
        );
    }

    /**
     * Read before the controls, the list would miss controls deleted in between,
     * and the STS would keep the ones the payload still carries.
     */
    public function testInstrumentsWithoutControlsAreReadAfterTheControlsAndSent(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/app/tasks/remote/lab-metadata-sender.php');

        $controls = strpos($source, '$batchReader->changed(');
        $list = strpos($source, '$withoutControls = $batchReader->instrumentsWithoutControls($changedSince);');
        self::assertNotFalse($controls);
        self::assertNotFalse($list);
        self::assertGreaterThan($controls, $list);
        self::assertStringContainsString("\$payload['instrumentsWithoutControls'] = \$withoutControls;", $source);
    }
}
