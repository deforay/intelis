<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The "CD4 Results" pie on the CD4 dashboard tab and the CD4 sample status page.
 *
 * The pie used to count every result above zero as "Positive". A CD4 result is a
 * count, so the pie must show the clinical bands: below 200, 200 to 499, and 500
 * and above. Rejected samples are not results and stay out of it.
 *
 * Cd4ResultBandTest covers each kind of value. This test drives the page and
 * reads the counts the chart is given.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Cd4ResultsChartTest extends TestCase
{
    private const DATABASE = 'intelis_cd4_results_chart_test';
    private const PAGE = '/cd4/management/get-sample-status.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_cd4_sample_types', 'r_cd4_sample_rejection_reasons', 'r_cd4_test_reasons',
            'form_cd4', 'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (4, 'Rejected'), (6, 'Received at Testing Lab'), (7, 'Accepted')"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(array $columns): void
    {
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => 11,
            'lab_id' => 21,
            'sample_code' => 'CD4' . bin2hex(random_bytes(4)),
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result_status' => 7,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_cd4 (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /** The script that draws the results pie, or null when the page draws none. */
    private function resultsChart(): ?string
    {
        $request = LegacyAppHarness::withPost([], self::PAGE);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();

        $start = strpos($body, "$('#cd4SamplesOverview').highcharts(");
        if ($start === false) {
            return null;
        }
        $end = strpos($body, '});', $start);
        return substr($body, $start, $end === false ? null : $end - $start);
    }

    /**
     * @return array<string, int>|null slice name => count, or null when the page draws no results pie
     */
    private function resultSlices(): ?array
    {
        $chart = $this->resultsChart();
        if ($chart === null) {
            return null;
        }
        self::assertSame(1, preg_match('/data:\s*(\[.*?\])\s*\}\]/', $chart, $m), $chart);
        $data = json_decode($m[1], true);
        self::assertIsArray($data, $m[1]);

        $slices = [];
        foreach ($data as $point) {
            $slices[$point['name']] = $point['y'];
        }
        return $slices;
    }

    #[RunInSeparateProcess]
    public function testResultsAreCountedInTheirCd4Bands(): void
    {
        foreach (['150', '<50', '199'] as $result) {
            $this->seed(['cd4_result' => $result]);
        }
        foreach (['200', '350', '499'] as $result) {
            $this->seed(['cd4_result' => $result]);
        }
        foreach (['500', '1,200'] as $result) {
            $this->seed(['cd4_result' => $result]);
        }
        // No rejection flag written at all: still a result.
        $this->seed(['cd4_result' => '120', 'is_sample_rejected' => null]);
        // Counts typed with a unit, c/ml included (a typo for c/uL).
        $this->seed(['cd4_result' => '318c/µL']);
        $this->seed(['cd4_result' => '501 C/ml']);
        $this->seed(['cd4_result' => 'Invalid']);
        $this->seed(['cd4_result' => '23%']);
        // Rejected, with a result left on it, and a sample not yet tested.
        $this->seed(['cd4_result' => '100', 'is_sample_rejected' => 'yes', 'result_status' => 4]);
        $this->seed(['cd4_result' => null, 'result_status' => 6]);

        self::assertSame([
            'Below 200' => 4,
            '200 to 499' => 4,
            '500 and above' => 3,
            'No valid result' => 2,
        ], $this->resultSlices());
    }

    #[RunInSeparateProcess]
    public function testNoValidResultIsLeftOutWhenEveryResultHasABand(): void
    {
        $this->seed(['cd4_result' => '150']);
        $this->seed(['cd4_result' => '800']);

        self::assertSame([
            'Below 200' => 1,
            '200 to 499' => 0,
            '500 and above' => 1,
        ], $this->resultSlices());
    }

    #[RunInSeparateProcess]
    public function testNoResultsPieIsDrawnWhenNoSampleHasAResult(): void
    {
        $this->seed(['cd4_result' => null, 'result_status' => 6]);

        self::assertNull($this->resultSlices());
    }

    #[RunInSeparateProcess]
    public function testEachSliceLabelShowsItsCountAndPercentage(): void
    {
        $this->seed(['cd4_result' => '150']);

        $chart = $this->resultsChart();
        self::assertNotNull($chart);
        self::assertSame(1, preg_match("/dataLabels:\\s*\\{[^}]*format:\\s*'([^']*)'/", $chart, $m), $chart);
        self::assertStringContainsString('{point.y}', $m[1]);
        self::assertStringContainsString('{point.percentage:.1f}%', $m[1]);
    }
}
