<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The patient's province on the COVID-19 edit and result pages. A request can hold it as a
 * name or, from an older add, as an id. Each page must show it selected: a blank one is
 * saved over the province on the edit page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19ProvinceOnPagesTest extends TestCase
{
    private const EDIT = '/covid-19/requests/covid-19-edit-request.php';

    private const RESULT = '/covid-19/results/covid-19-update-result.php';

    private const SESSION = ['userName' => 'Test User', 'roleCode' => 'AD',
        'privileges' => [self::EDIT => self::EDIT, self::RESULT => self::RESULT],
        'menuItems' => [], 'landingPage' => '/dashboard/index.php', 'roleId' => 1, 'userId' => 'u1',
        'accessType' => 'testing-lab', 'modules' => ['covid19' => 'covid19'], 'instance' => ['type' => 'remoteuser'],
        'instanceId' => 'test', 'facilityMap' => null];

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
        $db = LegacyAppHarness::boot(TestRun::database('intelis_covid19_province_pages'), [
            'form_covid19',
            's_app_menu', 'track_api_requests', 'patients', 'privileges', 'roles', 'roles_privileges_map',
            'user_details', 'user_facility_map', 's_vlsm_instance', 'system_config', 'global_config',
            'activity_log', 'audit_log', 'facility_details', 'facility_type', 'health_facilities', 'testing_labs',
            'geographical_divisions', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
            'r_countries', 'r_recommended_corrective_actions', 'r_covid19_comorbidities', 'r_covid19_results',
            'r_covid19_sample_rejection_reasons', 'r_covid19_sample_type', 'r_covid19_symptoms',
            'r_covid19_test_reasons', 'r_covid19_qc_testkits', 'qc_covid19', 'covid19_patient_comorbidities',
            'covid19_patient_symptoms', 'covid19_reasons_for_testing', 'covid19_tests',
            'instruments', 'instrument_machines', 'batch_details', 'log_result_updates', 'test_result_attempts',
            's_available_country_forms',
        ]);
        foreach (['global_config', 'r_sample_status'] as $table) {
            LegacyAppHarness::seedDefaults($table);
        }
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'remoteuser']);
        foreach ([[1, 'First Province'], [7, 'Home Province'], [9, 'Spaced '], [10, 'Closed']] as [$id, $name]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => 0,
                'geo_status' => $name === 'Closed' ? 'inactive' : 'active',
            ]);
        }
        foreach ([5 => 2, 11 => 1] as $id => $type) {
            $db->insert('facility_details', ['facility_id' => $id, 'facility_name' => "Facility $id",
                'facility_type' => $type, 'facility_state_id' => 1, 'vlsm_instance_id' => 'test',
                'status' => 'active']);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function pages(): iterable
    {
        $countries = ['South Sudan' => 1, 'Sierra Leone' => 2, 'DRC' => 3, 'Cameroon' => 4, 'PNG' => 5];
        foreach ($countries as $country => $form) {
            yield "$country, edit" => [self::EDIT, $form];
            yield "$country, result" => [self::RESULT, $form];
        }
    }

    #[DataProvider('pages')]
    public function testThePageShowsThePatientsProvince(string $path, int $form): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [(string) $form]);
        $cases = [
            'a name' => ['Home Province', 'Home Province'],
            'an id, as the add form saved it' => ['7', 'Home Province'],
            'a name whose last space the save took off' => ['Spaced', 'Spaced'],
            'the id of a name that ends with a space' => ['9', 'Spaced'],
            'a province made inactive' => ['Closed', 'Closed'],
        ];
        foreach ($cases as $case => [$saved, $shown]) {
            // One request at a time: the DRC pages list the provinces that requests hold
            $db->rawQuery('DELETE FROM form_covid19');
            self::assertNotFalse($db->insert('form_covid19', [
                'unique_id' => bin2hex(random_bytes(4)), 'vlsm_instance_id' => 'test',
                'sample_code' => bin2hex(random_bytes(4)), 'sample_collection_date' => '2026-09-25 09:00:00',
                'facility_id' => 11, 'lab_id' => 5, 'result_status' => 6, 'patient_province' => $saved,
            ]), $db->getLastError());
            $id = ContainerRegistry::get(SampleAccessService::class)->encode((int) $db->getInsertId());

            $page = LegacyAppHarness::runPageInProcess($path, [], self::SESSION, ['id' => $id]);

            self::assertSame(200, $page['status'], "$case: " . substr($page['body'], 0, 600));
            self::assertSame(1, preg_match('/<select[^>]*id="patientProvince".*?<\/select>/s', $page['body'], $list));
            preg_match("/<option value='([^']*)' selected='selected'/", $list[0], $option);
            self::assertSame($shown, $option[1] ?? null, $case);
            if ($form !== 3) {
                self::assertStringContainsString("getPatientDistrictDetails('$shown');", $page['body'], $case);
            }
        }
    }
}
