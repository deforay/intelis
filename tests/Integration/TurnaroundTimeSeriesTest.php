<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CD4Service;
use App\Services\VlService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The monthly turnaround time chart every Sample Status page draws, read through
 * getTurnaroundTimeSeries() over real rows.
 *
 * A stage counts calendar days. A stage with a missing or out-of-order date is
 * left out of that stage's average, not counted as zero. Months run in date
 * order. A sample with no result, a test date in the future, or a test date
 * before collection is not counted at all. A sample tested on the day it was
 * collected counts, even when its test time defaulted to midnight.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TurnaroundTimeSeriesTest extends TestCase
{
    private const DATABASE = 'intelis_turnaround_time_test';

    private const LAB = 4;

    private const STAGES = ['receivedToTested', 'collectedToTested'];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'global_config', 'system_config', 'r_sample_status', 'form_vl', 'form_cd4',
        ]);
        LegacyAppHarness::db()->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function vl(
        string $collected,
        ?string $received,
        ?string $tested,
        ?string $result = '1000',
        int $lab = self::LAB
    ): void {
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('t', true),
            'facility_id' => 10,
            'lab_id' => $lab,
            'result_status' => 7,
            'sample_collection_date' => $collected,
            'sample_received_at_lab_datetime' => $received,
            'sample_tested_datetime' => $tested,
            'result' => $result,
        ]);
    }

    /** @return array<string, list<string>> */
    private static function vlSeries(array $conditions = [], array $params = []): array
    {
        return ContainerRegistry::get(VlService::class)
            ->getTurnaroundTimeSeries($conditions, $params, '', 'sample', self::STAGES);
    }

    /** Monday evening to Tuesday morning is one day, though under 24 hours. */
    public function testAStageCountsCalendarDays(): void
    {
        self::vl('2025-02-03 08:00:00', '2025-02-03 20:00:00', '2025-02-04 08:00:00');

        $series = self::vlSeries();

        self::assertSame(['Feb-2025'], $series['months']);
        self::assertSame(['1'], $series['receivedToTested']);
    }

    public function testAnOutOfOrderStageIsLeftOutOfTheAverageNotCountedAsZero(): void
    {
        // Received to tested: four days.
        self::vl('2025-11-28 09:00:00', '2025-12-01 09:00:00', '2025-12-05 09:00:00');
        // Tested two days before it was received: a data entry error.
        self::vl('2025-12-07 09:00:00', '2025-12-10 09:00:00', '2025-12-08 09:00:00');

        $series = self::vlSeries();

        self::assertSame(['2'], $series['samplesTested'], 'both samples were tested that month');
        self::assertSame(['4'], $series['receivedToTested'], 'the bad pair is left out, not averaged in as 0');
        self::assertSame(['4'], $series['collectedToTested'], 'its other stage still counts: (7 + 1) / 2');
    }

    public function testMonthsRunInDateOrder(): void
    {
        self::vl('2026-01-05 09:00:00', null, '2026-01-06 09:00:00');
        self::vl('2025-12-05 09:00:00', null, '2025-12-06 09:00:00');
        self::vl('2025-02-05 09:00:00', null, '2025-02-06 09:00:00');

        self::assertSame(['Feb-2025', 'Dec-2025', 'Jan-2026'], self::vlSeries()['months']);
    }

    public function testASameDaySampleWithAMidnightTestTimeCountsAsZeroDays(): void
    {
        self::vl('2026-01-15 10:00:00', null, '2026-01-15 00:00:00');

        $series = self::vlSeries();

        self::assertSame(['Jan-2026'], $series['months']);
        self::assertSame(['0'], $series['collectedToTested'], 'zero days is plotted, not dropped');
        self::assertSame(['null'], $series['receivedToTested'], 'no reception date breaks the line');
    }

    public function testSamplesThatCannotBeCountedAreLeftOut(): void
    {
        self::vl('2025-03-03 09:00:00', null, '2025-03-04 09:00:00');
        // Tested before it was collected.
        self::vl('2025-06-10 09:00:00', null, '2025-06-01 09:00:00');
        // Tested in the future, as an analyzer with a wrong clock reports.
        $future = date('Y-m-d 09:00:00', strtotime('+400 days'));
        self::vl(date('Y-m-d 09:00:00', strtotime('+399 days')), null, $future);
        // No result.
        self::vl('2025-07-03 09:00:00', null, '2025-07-04 09:00:00', '');
        self::vl('2025-08-03 09:00:00', null, '2025-08-04 09:00:00', null);
        // Not tested.
        self::vl('2025-09-03 09:00:00', '2025-09-04 09:00:00', null);

        self::assertSame(['Mar-2025'], self::vlSeries()['months']);
    }

    public function testTheCallersConditionsNarrowTheSamples(): void
    {
        self::vl('2025-02-03 09:00:00', '2025-02-03 10:00:00', '2025-02-04 09:00:00');
        self::vl('2025-02-03 09:00:00', '2025-02-03 10:00:00', '2025-02-20 09:00:00', '1000', self::LAB + 1);

        $series = self::vlSeries(['sample.lab_id = ?'], [self::LAB]);

        self::assertSame(['1'], $series['samplesTested']);
        self::assertSame(['1'], $series['receivedToTested']);
    }

    /** form_cd4 keeps its result in cd4_result. */
    public function testCd4ReadsItsOwnResultColumn(): void
    {
        foreach ([['2025-04-02 09:00:00', '350'], ['2025-05-02 09:00:00', null]] as [$tested, $result]) {
            LegacyAppHarness::db()->insert('form_cd4', [
                'vlsm_instance_id' => 'test',
                'unique_id' => uniqid('c', true),
                'facility_id' => 10,
                'lab_id' => self::LAB,
                'result_status' => 7,
                'sample_collection_date' => '2025-04-01 09:00:00',
                'sample_tested_datetime' => $tested,
                'cd4_result' => $result,
            ]);
        }

        $series = ContainerRegistry::get(CD4Service::class)
            ->getTurnaroundTimeSeries([], [], '', 'sample', self::STAGES);

        self::assertSame(['Apr-2025'], $series['months']);
        self::assertSame(['1'], $series['collectedToTested']);
    }
}
