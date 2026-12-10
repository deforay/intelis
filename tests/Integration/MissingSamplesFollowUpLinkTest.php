<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Follow Up button on the API dashboard's missing samples list.
 *
 * The button used to open VL Edit with the sample code, which Edit cannot read,
 * so it opened no sample. The list now sends each row's Edit link, built from
 * the row's vl_sample_id, and an empty link where there is no VL sample to open.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class MissingSamplesFollowUpLinkTest extends TestCase
{
    private const DATABASE = 'intelis_missing_samples_follow_up_test';

    private const FACILITY_ID = 11;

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
            'roles', 'facility_details', 'r_sample_status', 'user_details', 'form_vl', 'form_eid',
            'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_state_id, facility_district,
                 facility_district_id, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 21, 'Capital', 31, 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (6, 'Received at Testing Lab'), (9, 'Received at Clinic')"
        );

        // Two API requests that have not reached the lab, and one that has.
        $this->seed('form_vl', ['sample_code' => 'VL001']);
        $this->seed('form_vl', ['sample_code' => 'VL002']);
        $this->seed('form_vl', [
            'sample_code' => 'VL003',
            'sample_received_at_lab_datetime' => date('Y-m-d H:i:s', strtotime('-1 day')),
        ]);
        $this->seed('form_eid', ['sample_code' => 'EID001']);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(string $table, array $columns): void
    {
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => self::FACILITY_ID,
            'result_status' => 9,
            'source_of_request' => 'api',
            'request_created_datetime' => date('Y-m-d H:i:s', strtotime('-5 days')),
            'sample_received_at_lab_datetime' => null,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO $table (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /** @return list<array<string, mixed>> the rows the list sends */
    private function listed(string $testType): array
    {
        $request = LegacyAppHarness::withPost([
            'testType' => $testType, 'draw' => 1, 'start' => 0, 'length' => 25, 'sSearch' => '',
        ], '/admin/api-dashboard/get-missing-samples-detail.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertArrayHasKey('data', $json, $body);

        return $json['data'];
    }

    #[RunInSeparateProcess]
    public function testVlFollowUpLinkOpensTheSampleInItsRow(): void
    {
        $rows = $this->listed('vl');
        self::assertSame(['VL001', 'VL002'], $this->codes($rows));

        $access = ContainerRegistry::get(SampleAccessService::class);
        foreach ($rows as $row) {
            $pattern = '#^/vl/requests/edit-vl-request\.php\?id=([^&]+)$#';
            self::assertSame(1, preg_match($pattern, (string) $row['follow_up_url'], $link), $row['follow_up_url']);
            $opened = LegacyAppHarness::db()->rawQueryOne(
                'SELECT sample_code FROM form_vl WHERE vl_sample_id = ?',
                [$access->decode(rawurldecode($link[1]))]
            );
            self::assertSame(
                $row['sample_code'],
                $opened['sample_code'] ?? null,
                "the Follow Up link in row {$row['sample_code']} opens another sample"
            );
        }
    }

    #[RunInSeparateProcess]
    public function testFollowUpLinkIsEmptyWhenTheRowIsNotAVlSample(): void
    {
        $rows = $this->listed('eid');
        self::assertSame(['EID001'], $this->codes($rows));
        self::assertSame('', $rows[0]['follow_up_url']);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function codes(array $rows): array
    {
        $codes = array_map(static fn(array $row): string => (string) $row['sample_code'], $rows);
        sort($codes);
        return $codes;
    }
}
