<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\ControlChartService;
use App\Services\DatabaseService;
use App\Services\InstrumentControlService;
use App\Services\InterfacingService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Controls that the Interface Tool sends are saved one time, apart from the results of
 * patients, and the control chart reads them for one instrument and one test.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentControlsTest extends TestCase
{
    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database('intelis_instrument_controls_test'), [
            'r_sample_status', 'system_config', 'global_config', 'facility_details', 'form_vl', 'instruments',
            'instrument_machines', 'instrument_control_results', 'vl_imported_controls',
        ]);
        $this->db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Received at lab')");
        LegacyAppHarness::withSession();
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $row */
    private static function control(string $uid, array $row = []): array
    {
        return $row + [
            'id' => crc32($uid), 'ingestion_id' => $uid, 'order_id' => 'HIV_LOPOS', 'test_id' => 'HIV_LOPOS',
            'test_type' => 'HIV0.6ml', 'results' => '1500', 'test_unit' => 'Copies / mL', 'instrument_id' => 'M2000-1',
            'machine_used' => 'M2000-1', 'analysed_date_time' => '2026-11-13 10:00:00',
            'control_type' => 'low_positive',
        ];
    }

    public function testAControlIsSavedOneTimeAndNeverOnASampleWithItsId(): void
    {
        $this->db->insert('form_vl', [
            'vlsm_instance_id' => 'test', 'unique_id' => 'u1', 'sample_code' => 'HIV_LOPOS',
            'facility_id' => 1, 'lab_id' => 1, 'result_status' => 6,
        ]);
        $service = ContainerRegistry::get(InterfacingService::class);

        // Two runs of the same control in one batch, a repeat of the first, and one without an ID
        $report = $service->importBatch([
            self::control('a'),
            self::control('b', ['results' => '2', 'test_unit' => 'Log (Copies / mL)']),
            self::control('a', ['id' => 7]),
            self::control('', ['id' => 8]),
            self::control(str_repeat('a', 37), ['id' => 9]),
        ], 1);

        self::assertSame(
            [
                [1, 'control_stored'], [1, 'control_stored'], [1, 'already_up_to_date'],
                [2, 'control_without_id'], [2, 'control_without_id'],
            ],
            array_map(static fn(array $row): array => [$row['limsSyncStatus'], $row['reason']], $report)
        );
        $saved = $this->db->rawQuery(
            'SELECT control_uid, lab_id, control_type, result, result_value
               FROM instrument_control_results ORDER BY control_uid'
        );
        self::assertSame(['a', 1, 'low_positive', '1500', 1500.0], [
            $saved[0]['control_uid'], (int) $saved[0]['lab_id'], $saved[0]['control_type'], $saved[0]['result'],
            (float) $saved[0]['result_value'],
        ]);
        self::assertNull($saved[1]['result_value'], 'a log value has no number for the chart');
        self::assertCount(2, $saved);
        self::assertNull($this->db->rawQueryOne('SELECT result FROM form_vl')['result']);
    }

    public function testTheStsKeepsWhatALabSendsUnderThatLab(): void
    {
        $service = ContainerRegistry::get(InstrumentControlService::class);
        $service->storeFromTool(self::control('a', ['results' => '3.26E+05 cp/mL']), 1, 'importer');
        $row = $this->db->rawQueryOne('SELECT * FROM instrument_control_results');

        $service->storeRelayed([$row, $row, 'not a row'], 2);

        $relayed = $this->db->rawQuery('SELECT * FROM instrument_control_results WHERE lab_id = 2');
        self::assertCount(1, $relayed);
        $columns = ['control_uid', 'instrument_id', 'test_type', 'control_name', 'result', 'result_value', 'tested_at'];
        foreach ($columns as $column) {
            self::assertSame($row[$column], $relayed[0][$column], $column);
        }
        self::assertSame('relay', $relayed[0]['received_via']);
    }

    public function testTheChartReadsOneInstrumentAndLeavesOutControlsWithoutANumber(): void
    {
        $service = ContainerRegistry::get(InstrumentControlService::class);
        $service->storeFromTool(self::control('a', ['results' => '1000']), 1, 'importer');
        $service->storeFromTool(self::control('b', ['results' => '2000']), 1, 'importer');
        $service->storeFromTool(self::control('c', ['results' => 'Failed']), 1, 'importer');
        $service->storeFromTool(self::control('e', ['results' => '3000', 'test_type' => 'OTHER']), 1, 'importer');
        $service->storeFromTool(self::control('f', ['results' => '5', 'control_type' => 'positive']), 1, 'importer');
        $service->storeFromTool(
            self::control('d', [
                'results' => '9000', 'instrument_id' => 'M2000-2', 'analysed_date_time' => '2026-11-14 10:00:00',
            ]),
            1,
            'importer'
        );
        foreach (['3000', ''] as $value) {
            $this->db->insert('vl_imported_controls', [
                'control_code' => 'X', 'control_type' => 'LPC', 'result_value_absolute' => $value,
                'sample_tested_datetime' => '2026-11-13 12:00:00',
            ]);
        }
        $chart = ContainerRegistry::get(ControlChartService::class);
        $range = ['2026-11-01 00:00:00', '2026-11-30 23:59:59'];

        $all = $chart->vlChart('LPC', ...$range);
        self::assertSame(['2026-11-13' => 2250.0, '2026-11-14' => 9000.0], $all['days']);
        self::assertSame(3600.0, $all['mean']);

        $one = $chart->vlChart('LPC', $range[0], $range[1], '1:M2000-1', 'HIV0.6ml');
        self::assertSame(['2026-11-13' => 1500.0], $one['days']);
        self::assertEqualsWithDelta(707.11, $one['sd'], 0.01);

        self::assertTrue($chart->choices()['positive']);
        self::assertSame(['2026-11-13' => 5.0], $chart->vlChart('PC', ...$range)['days']);
        self::assertSame(['days' => [], 'mean' => 0.0, 'sd' => 0.0], $chart->vlChart('HPC', ...$range));
    }

    public function testANamedControlHasItsOwnChart(): void
    {
        $service = ContainerRegistry::get(InstrumentControlService::class);
        foreach (['a' => 'QC 1', 'b' => 'QC 1', 'c' => 'QC 2', 'd' => 'BARCODE-9'] as $uid => $name) {
            $service->storeFromTool(self::control($uid, [
                'order_id' => $name, 'control_type' => 'other', 'results' => $name === 'QC 1' ? '1035.95' : '58.98',
            ]), 1, 'importer');
        }
        $chart = ContainerRegistry::get(ControlChartService::class);

        self::assertSame(['QC 1'], $chart->choices()['names']);
        $days = $chart->vlChart('name:QC 1', '2026-11-01 00:00:00', '2026-11-30 23:59:59')['days'];
        self::assertEqualsWithDelta(1035.95, $days['2026-11-13'], 0.001);
    }

    public function testOnASharedServerALabSeesOnlyItsOwnControls(): void
    {
        $service = ContainerRegistry::get(InstrumentControlService::class);
        $service->storeFromTool(self::control('a', ['results' => '1000']), 1, 'relay');
        $service->storeFromTool(self::control('b', ['results' => '5000']), 2, 'relay');
        foreach ([1 => '3000', 2 => '7000'] as $labId => $value) {
            $this->db->insert('vl_imported_controls', [
                'control_code' => 'X', 'control_type' => 'LPC', 'result_value_absolute' => $value, 'lab_id' => $labId,
                'sample_tested_datetime' => '2026-11-13 12:00:00',
            ]);
        }
        $this->db->rawQuery("DELETE FROM system_config WHERE name = 'sc_user_type'");
        $this->db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        LegacyAppHarness::withSession(['roleId' => 4, 'accessType' => 'testing-lab', 'labId' => 1]);
        $chart = ContainerRegistry::get(ControlChartService::class);

        $range = ['2026-11-01 00:00:00', '2026-11-30 23:59:59'];
        self::assertSame(['2026-11-13' => 2000.0], $chart->vlChart('LPC', ...$range)['days']);
        self::assertSame([], $chart->vlChart('LPC', $range[0], $range[1], '2:M2000-1')['days']);
        self::assertSame(['1:M2000-1'], array_keys($chart->choices()['instruments']));
    }

    public function testThePageAndItsChartShowTheControls(): void
    {
        ContainerRegistry::get(InstrumentControlService::class)->storeFromTool(
            self::control('a', ['instrument_id' => 'A & B']),
            1,
            'importer'
        );
        $post = ['sampleTestDate' => '01-Nov-2026 to 30-Nov-2026', 'cType' => 'LPC', 'instrument' => '1:A & B'];
        $session = ['userId' => 1, 'roleCode' => 'AD', 'roleId' => 1, 'privileges' => [
            '/vl/program-management/vl-control-report.php' => '/vl/program-management/vl-control-report.php',
        ]];

        $chart = LegacyAppHarness::runPageInProcess('/vl/program-management/get-control-chart.php', $post, $session);
        self::assertSame(200, $chart['status'], $chart['body']);
        self::assertStringContainsString("'13-November-2026'", $chart['body']);
        self::assertMatchesRegularExpression('/data: \[1500,/', $chart['body']);

        $refused = LegacyAppHarness::runPageInProcess(
            '/vl/program-management/get-control-chart.php',
            $post,
            ['roleId' => 4, 'privileges' => []] + $session
        );
        self::assertStringNotContainsString('13-November-2026', $refused['body']);
    }
}
