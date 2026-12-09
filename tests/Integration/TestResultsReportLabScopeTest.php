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
 * The Test Results Report (Admin, Monitoring) on a cloud instance that serves
 * several labs.
 *
 * Lab users do not see the page in the menu, but the access check reads only
 * the privilege. A lab user whose role had it could open the page by its URL
 * and list every lab's results. The report now lists only the user's own lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TestResultsReportLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_test_results_report_lab_scope_test';
    private const PAGE = '/admin/monitoring/get-test-results-report.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_vl_sample_rejection_reasons', 'instruments', 'form_vl',
            'activity_log', 'system_config', 'global_config',
        ]);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
        foreach (['OWN-1' => 5, 'OWN-2' => 5, 'OTHER-1' => 9, 'NOLAB-1' => null] as $code => $labId) {
            $db->rawQuery(
                "INSERT INTO form_vl
                    (vlsm_instance_id, unique_id, sample_code, lab_id, result, result_status, sample_tested_datetime)
                 VALUES ('test', '" . bin2hex(random_bytes(8)) . "', '$code', "
                    . ($labId === null ? 'NULL' : $labId) . ", '40', 7, NOW())"
            );
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function actAsCloudLabUser(?int $labId): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        LegacyAppHarness::withSession([
            'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => $labId,
            'instance' => ['type' => 'remoteuser'],
            'privileges' => ['/admin/monitoring/test-results-metadata.php' => 'yes'],
        ]);
    }

    /** @return list<string> the sample codes the report lists, sorted */
    private function listedSamples(string $search = ''): array
    {
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => $search,
            'testType' => 'vl',
        ], self::PAGE);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        $codes = array_column($json['aaData'], 0);
        sort($codes);
        return $codes;
    }

    #[RunInSeparateProcess]
    public function testACloudLabUserSeesOnlyTheirOwnLabsResults(): void
    {
        $this->actAsCloudLabUser(5);

        self::assertSame(['NOLAB-1', 'OWN-1', 'OWN-2'], $this->listedSamples());
    }

    #[RunInSeparateProcess]
    public function testACloudUserWithNoLabSeesNothing(): void
    {
        $this->actAsCloudLabUser(null);

        self::assertSame([], $this->listedSamples());
    }

    #[RunInSeparateProcess]
    public function testAnAdministratorSeesEveryLab(): void
    {
        LegacyAppHarness::withSession(['roleId' => 1]);

        self::assertSame(['NOLAB-1', 'OTHER-1', 'OWN-1', 'OWN-2'], $this->listedSamples());
    }

    #[RunInSeparateProcess]
    public function testASearchOfTwoWordsMatchesRowsWithBoth(): void
    {
        LegacyAppHarness::withSession(['roleId' => 1]);

        self::assertSame(['OWN-2'], $this->listedSamples('OWN-2 40'));
    }
}
