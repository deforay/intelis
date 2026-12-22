<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Rwanda TB request forms ask for the funding source that the result
 * report prints. Only the API could set it before.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TbFundingSourceFieldTest extends TestCase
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
        $db = LegacyAppHarness::boot(TestRun::database('intelis_tb_funding_source_field_test'), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'health_facilities',
            'testing_labs', 'geographical_divisions', 'roles', 'user_details', 'user_facility_map', 'instruments',
            'r_recommended_corrective_actions', 'r_test_types', 'r_tb_test_reasons', 'r_tb_results',
            'r_tb_sample_type', 'r_tb_sample_rejection_reasons', 'r_funding_sources', 'r_implementation_partners',
            's_app_menu', 'activity_log', 'form_tb', 'tb_tests', 'r_sample_status',
        ], ['modules' => ['tb' => true], 'instance-name' => 'Test']);
        foreach (['vl_form' => '7', 'sample_code' => 'MMYY'] as $name => $value) {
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

    /**
     * @param array<string, string> $query
     * @return string the funding source dropdown the page draws
     */
    private static function dropdownOn(string $page, array $query = []): string
    {
        $reply = LegacyAppHarness::runPageInProcess($page, [], [
            'userId' => 'u1', 'userName' => 'Test User', 'roleId' => 1, 'roleCode' => 'AD', 'privileges' => [],
            'menuItems' => [], 'landingPage' => '/dashboard/index.php', 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ], $query);
        self::assertSame(200, $reply['status'], substr($reply['body'], -2000));
        self::assertSame(1, preg_match('~<select name="fundingSource".*?</select>~s', $reply['body'], $select));
        return $select[0];
    }

    public function testTheAddFormOffersTheActiveFundingSources(): void
    {
        $dropdown = self::dropdownOn('/tb/requests/tb-add-request.php');

        self::assertStringContainsString('>Open Fund<', $dropdown);
        self::assertStringNotContainsString('Closed Fund', $dropdown);
    }

    private static function dropdownOnEditOf(int $fundingSource): string
    {
        LegacyAppHarness::db()->insert('form_tb', [
            'unique_id' => 'U-1', 'vlsm_instance_id' => 'test', 'sample_code' => 'TB-1', 'result_status' => 6,
            'sample_collection_date' => '2026-09-25 09:00:00', 'funding_source' => $fundingSource,
        ]);
        $id = ContainerRegistry::get(SampleAccessService::class)->encode((int) LegacyAppHarness::db()->getInsertId());

        return self::dropdownOn('/tb/requests/tb-edit-request.php', ['id' => $id]);
    }

    public function testTheEditFormShowsTheSavedFundingSourceEvenWhenInactive(): void
    {
        $dropdown = self::dropdownOnEditOf(3);

        self::assertStringContainsString("<option value='3' selected='selected'>Closed Fund<", $dropdown);
        self::assertStringContainsString('>Open Fund<', $dropdown);
    }

    /** The API saves a numeric id as sent, so it may not be in this instance's list. */
    public function testTheEditFormKeepsASavedFundingSourceThisInstanceDoesNotHave(): void
    {
        self::assertStringContainsString("<option value='99' selected='selected'>99<", self::dropdownOnEditOf(99));
    }
}
