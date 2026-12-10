<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The turnaround time table on the Sample Status pages follows the Testing
 * Lab filter.
 *
 * The page posts the Testing Lab dropdown as labName. The charts always read
 * it, but the EID, Hepatitis, COVID-19 and Custom Tests tables read a
 * facilityName key that no page posts, so they listed every lab's samples
 * whatever lab was picked. The Excel export reuses the table's conditions
 * from the session, so it showed every lab too.
 *
 * Every test runs in its own process and drives the handler once.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleStatusTatLabFilterTest extends TestCase
{
    private const DATABASE = 'intelis_sample_status_tat_lab_test';

    private const LAB_A = 801;
    private const LAB_B = 802;
    private const FACILITY_ID = 803;

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'facility_details', 'batch_details', 'roles', 'user_details',
            'r_generic_sample_types',
            'form_eid', 'form_covid19', 'form_hepatitis', 'form_generic',
            'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_district, facility_type, vlsm_instance_id, status)
             VALUES (" . self::LAB_A . ", 'Lab A', 'North', 'Capital', 2, 'test', 'active'),
                    (" . self::LAB_B . ", 'Lab B', 'South', 'Coast', 2, 'test', 'active'),
                    (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 'Capital', 1, 'test', 'active')"
        );
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name, status) VALUES (7, 'Accepted', 'active')");
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string, string}> table and handler path per module */
    public static function modules(): array
    {
        return [
            'EID' => ['form_eid', '/eid/management/get-eid-sample-tat-details.php'],
            'Hepatitis' => ['form_hepatitis', '/hepatitis/management/get-hepatitis-sample-tat-details.php'],
            'COVID-19' => ['form_covid19', '/covid-19/management/get-covid-19-sample-tat-details.php'],
            'Custom Tests' => ['form_generic', '/generic-tests/program-management/get-sample-tat-details.php'],
        ];
    }

    /** Seeds one tested sample with a result at the given lab. */
    private function seedTested(string $table, string $sampleCode, int $labId): void
    {
        $row = [
            'unique_id' => 'uid-' . $sampleCode,
            'vlsm_instance_id' => 'test',
            'vlsm_country_id' => 1,
            'sample_code' => $sampleCode,
            'remote_sample_code' => $sampleCode,
            'facility_id' => self::FACILITY_ID,
            'lab_id' => $labId,
            'result_status' => 7,
            'result' => 'Positive',
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-10 days')),
            'sample_received_at_lab_datetime' => date('Y-m-d H:i:s', strtotime('-8 days')),
            'sample_tested_datetime' => date('Y-m-d H:i:s', strtotime('-5 days')),
        ];
        $db = LegacyAppHarness::db();
        $names = array_map(static fn(string $name): string => "`$name`", array_keys($row));
        $values = array_map(static fn($value): string => "'" . $db->escape((string) $value) . "'", $row);
        $db->rawQuery("INSERT INTO $table (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")");
    }

    /** @return list<string> every cell of the table's rows, flattened */
    private function drive(string $path, string $labName): array
    {
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25,
            'labName' => $labName, 'sampleCollectionDate' => '', 'batchCode' => '',
            'sampleType' => '', 'sampleReceivedDateAtLab' => '', 'sampleTestedDate' => '',
        ], $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertArrayHasKey('aaData', $json, $body);

        return array_map('strval', array_merge(...array_map('array_values', $json['aaData'] ?: [[]])));
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testPickingATestingLabListsOnlyThatLabsSamples(string $table, string $path): void
    {
        $this->seedTested($table, 'LABA001', self::LAB_A);
        $this->seedTested($table, 'LABB001', self::LAB_B);

        $cells = $this->drive($path, (string) self::LAB_A);

        self::assertContains('LABA001', $cells, json_encode($cells));
        self::assertNotContains('LABB001', $cells, 'a sample from another lab is listed: ' . json_encode($cells));
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testNoTestingLabListsEveryLabsSamples(string $table, string $path): void
    {
        $this->seedTested($table, 'LABA001', self::LAB_A);
        $this->seedTested($table, 'LABB001', self::LAB_B);

        $cells = $this->drive($path, '');

        self::assertContains('LABA001', $cells, json_encode($cells));
        self::assertContains('LABB001', $cells, json_encode($cells));
    }
}
