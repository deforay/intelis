<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\TbTestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The single-result TB request forms show results, so they post back which results
 * they showed. The save compares them: see TbSingleResultFormsTest.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TbRequestResultsTokenTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_tb_request_results_token_test'), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'health_facilities',
            'testing_labs', 'geographical_divisions', 'roles', 'user_details', 'user_facility_map', 'instruments',
            'r_recommended_corrective_actions', 'r_test_types', 'r_tb_test_reasons', 'r_tb_results',
            'r_tb_sample_type', 'r_tb_sample_rejection_reasons', 'r_funding_sources', 'r_implementation_partners',
            's_app_menu', 'activity_log', 'form_tb', 'tb_tests', 'r_sample_status', 'r_countries',
        ], ['modules' => ['tb' => true], 'instance-name' => 'Test']);
        foreach (['vl_form' => '2', 'sample_code' => 'MMYY'] as $name => $value) {
            $db->insert('global_config', ['display_name' => $name, 'name' => $name, 'value' => $value]);
        }
        foreach ([3 => ['Closed Fund', 'inactive'], 5 => ['Open Fund', 'active']] as $id => [$name, $status]) {
            $db->insert('r_funding_sources', [
                'funding_source_id' => $id, 'funding_source_name' => $name, 'funding_source_status' => $status,
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return [
            'South Sudan' => [\COUNTRY\SOUTH_SUDAN],
            'Sierra Leone' => [\COUNTRY\SIERRA_LEONE],
            'Burkina Faso' => [\COUNTRY\BURKINA_FASO],
        ];
    }

    #[DataProvider('forms')]
    public function testTheEditFormPostsTheTokenOfTheResultsItShows(int $form): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [(string) $form]);
        $db->insert('form_tb', [
            'unique_id' => 'U-1', 'vlsm_instance_id' => 'test', 'sample_code' => 'TB-1', 'result_status' => 8,
            'sample_collection_date' => '2026-09-25 09:00:00', 'result' => 'MTB detected',
            'xpert_result_date' => '2026-09-26 10:11:12', 'sample_tested_datetime' => '2026-09-26 10:11:12',
        ]);
        $tbId = (int) $db->getInsertId();
        $db->insert('tb_tests', ['tb_id' => $tbId, 'lab_id' => 1, 'actual_no' => '1', 'test_result' => '1+']);

        $reply = LegacyAppHarness::runPageInProcess('/tb/requests/tb-edit-request.php', [], [
            'userId' => 'u1', 'userName' => 'Test User', 'roleId' => 1, 'roleCode' => 'AD', 'privileges' => [],
            'menuItems' => [], 'landingPage' => '/dashboard/index.php', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ], ['id' => ContainerRegistry::get(SampleAccessService::class)->encode($tbId)]);

        self::assertSame(200, $reply['status'], substr($reply['body'], -2000));
        self::assertStringContainsString('name="xPertMTMResult"', $reply['body']);
        self::assertSame(1, preg_match('~name="resultsToken" value="([^"]+)"~', $reply['body'], $token));
        self::assertSame(
            TbTestsService::resultsToken(
                $db->rawQueryOne('SELECT * FROM form_tb WHERE tb_id = ?', [$tbId]),
                ContainerRegistry::get(TbTestsService::class)->savedTests($tbId)
            ),
            $token[1]
        );
    }

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return [
            'request' => ['/tb/requests/tb-edit-request.php'],
            'result' => ['/tb/results/tb-update-result.php'],
        ];
    }

    /** The page saves the date it shows, so it shows the saved one, not when the request was created. */
    #[DataProvider('pages')]
    public function testTheReceptionDateShownIsTheOneSaved(string $page): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [(string) \COUNTRY\BURKINA_FASO]);
        $db->insert('form_tb', [
            'unique_id' => 'U-1', 'vlsm_instance_id' => 'test', 'sample_code' => 'TB-1', 'result_status' => 6,
            'sample_collection_date' => '2026-09-25 09:00:00', 'request_created_datetime' => '2026-09-25 11:00:00',
            'sample_received_at_lab_datetime' => '2026-09-26 08:30:00',
        ]);

        $reply = LegacyAppHarness::runPageInProcess($page, [], [
            'userId' => 'u1', 'userName' => 'Test User', 'roleId' => 1, 'roleCode' => 'AD', 'privileges' => [],
            'menuItems' => [], 'landingPage' => '/dashboard/index.php', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ], ['id' => ContainerRegistry::get(SampleAccessService::class)->encode((int) $db->getInsertId())]);

        self::assertSame(200, $reply['status'], substr($reply['body'], -2000));
        self::assertSame(1, preg_match('~<input[^>]*name="sampleReceivedDate"[^>]*>~', $reply['body'], $input));
        self::assertStringContainsString('value="26-Sep-2026 08:30"', $input[0]);
    }

    /** The form with one card per test posts what its cards showed, and the save finds the same. */
    public function testTheCardFormPostsTheTokenOfItsCards(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [(string) \COUNTRY\RWANDA]);
        $db->insert('form_tb', [
            'unique_id' => 'U-1', 'vlsm_instance_id' => 'test', 'sample_code' => 'TB-1', 'result_status' => 8,
            'sample_collection_date' => '2026-09-25 09:00:00', 'result' => 'MTB Detected',
            'is_result_finalized' => 'yes', 'is_sample_rejected' => 'no',
            'sample_received_at_lab_datetime' => '2026-09-26 08:30:15',
        ]);
        $tbId = (int) $db->getInsertId();
        foreach ([1, 2] as $labId) {
            $db->insert('tb_tests', [
                'tb_id' => $tbId, 'lab_id' => $labId, 'test_type' => 'Smear Microscopy', 'test_result' => '1+',
                'sample_tested_datetime' => '2026-09-26 10:11:12', 'comments' => 'A & B',
            ]);
        }

        $reply = LegacyAppHarness::runPageInProcess('/tb/requests/tb-edit-request.php', [], [
            'userId' => 'u1', 'userName' => 'Test User', 'roleId' => 1, 'roleCode' => 'AD', 'privileges' => [],
            'menuItems' => [], 'landingPage' => '/dashboard/index.php', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ], ['id' => ContainerRegistry::get(SampleAccessService::class)->encode($tbId)]);

        self::assertSame(200, $reply['status'], substr($reply['body'], -2000));
        self::assertSame(1, preg_match('~name="cardsToken" value="([^"]+)"~', $reply['body'], $token));
        preg_match_all('~name="testResult\[testId\]\[\]" value="(\d+)"~', $reply['body'], $ids);
        self::assertCount(2, $ids[1]);
        $tests = ContainerRegistry::get(TbTestsService::class)->lockedCards($tbId);
        self::assertSame(
            TbTestsService::cardsToken(
                $db->rawQueryOne('SELECT * FROM form_tb WHERE tb_id = ?', [$tbId]),
                TbTestsService::cardsShown($tests, ['testResult' => ['testId' => $ids[1]]])
            ),
            $token[1]
        );
    }
}
