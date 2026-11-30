<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Utilities\TurnaroundTimeUtility;
use PHPUnit\Framework\TestCase;

/**
 * How a stage is measured and how months are grouped and ordered is driven over
 * real rows in Tests\Integration\TurnaroundTimeSeriesTest. What is left here is
 * the chart series built from the rows, and the SQL the detail exports reuse.
 */
final class TurnaroundTimeUtilityTest extends TestCase
{
    public function testPlausibilityGuardsAreAliasAware(): void
    {
        // The detail exports still alias the form table as vl.
        $conditions = implode(' AND ', TurnaroundTimeUtility::plausibleDateConditions('vl'));

        $this->assertStringContainsString('vl.sample_tested_datetime < CURDATE() + INTERVAL 1 DAY', $conditions);
    }

    public function testCallerConditionsAndJoinsAreApplied(): void
    {
        $sql = TurnaroundTimeUtility::buildQuery(
            'form_eid',
            ['sample.lab_id = ?'],
            'result',
            'LEFT JOIN batch_details AS batch ON batch.batch_id = sample.sample_batch_id'
        );

        $this->assertStringContainsString('sample.lab_id = ?', $sql);
        $this->assertStringContainsString('LEFT JOIN batch_details AS batch', $sql);
    }

    public function testZeroDayAverageIsPlottedRatherThanDroppedAsAGap(): void
    {
        $series = TurnaroundTimeUtility::toChartSeries([
            [
                'monthLabel' => 'Jan-2026',
                'samplesTested' => 10,
                'collectedToReceived' => '0.00',
                'receivedToTested' => null,
            ],
        ], ['collectedToReceived', 'receivedToTested']);

        // The old "> 0 ? value : 'null'" test turned a genuine same-day average
        // into a hole in the line.
        $this->assertSame(['0'], $series['collectedToReceived']);
        // A month where nothing completed the stage still breaks the line.
        $this->assertSame(['null'], $series['receivedToTested']);
        $this->assertSame(['Jan-2026'], $series['months']);
        $this->assertSame(['10'], $series['samplesTested']);
    }

    public function testRowsWithoutAMonthLabelAreSkipped(): void
    {
        $series = TurnaroundTimeUtility::toChartSeries([
            ['monthLabel' => null, 'samplesTested' => 3, 'collectedToTested' => '5'],
            ['monthLabel' => 'Feb-2026', 'samplesTested' => 4, 'collectedToTested' => '6'],
        ], ['collectedToTested']);

        $this->assertSame(['Feb-2026'], $series['months']);
        $this->assertSame(['6'], $series['collectedToTested']);
    }
}
