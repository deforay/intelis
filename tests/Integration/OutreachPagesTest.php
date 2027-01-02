<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Services\SampleFlowService;
use App\Services\SampleStatusDetailsService;
use App\Utilities\SampleExportUtility;
use App\Utilities\SampleTestingReportUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Custom Tests pages and reports with an Outreach sample in them.
 *
 * Each page runs as a request, so its whole query runs too: the lists must show the
 * sample's own district and place, and a district filter must find it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class OutreachPagesTest extends TestCase
{
    private const OUTREACH = 90;
    private const SESSION = ['userName' => 'Test User', 'roleCode' => 'AD', 'privileges' => [], 'menuItems' => [],
        'landingPage' => '/dashboard/index.php', 'roleId' => 1, 'userId' => 'u1', 'accessType' => 'testing-lab',
        'modules' => ['generic-tests' => 'generic-tests'], 'instance' => ['type' => 'remoteuser'],
            'instanceId' => 'test'];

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
        $db = LegacyAppHarness::boot(TestRun::database('intelis_outreach_pages_test'), [
            's_app_menu', 'track_api_requests', 'patients',
            'privileges', 'roles', 'roles_privileges_map',
            'user_details', 'user_facility_map', 's_vlsm_instance',
            'system_config', 'global_config', 'activity_log', 'audit_log', 'facility_details', 'facility_type',
            'health_facilities', 'testing_labs', 'geographical_divisions', 'r_sample_status', 'r_funding_sources',
            'r_implementation_partners', 'r_test_types', 'r_generic_sample_types', 'r_generic_test_reasons',
            'r_generic_sample_rejection_reasons', 'r_generic_symptoms', 'r_generic_test_result_units',
            'r_generic_test_methods', 'r_generic_test_categories', 'r_generic_test_failure_reasons',
            'r_recommended_corrective_actions', 'generic_test_failure_reason_map',
            'generic_sample_rejection_reason_map', 'generic_test_sample_type_map', 'generic_test_reason_map',
            'generic_test_symptoms_map', 'generic_test_methods_map', 'generic_test_result_units_map', 'instruments',
            'instrument_machines', 'batch_details', 'lab_storage', 'specimen_manifests', 'form_generic',
            'generic_test_results', 'queue_sample_code_generation', 's_available_country_forms', 'log_result_updates',
        ]);
        foreach (['global_config', 'r_sample_status'] as $table) {
            LegacyAppHarness::seedDefaults($table);
        }
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'remoteuser']);
        $areas = [[2, "Cote d'Or", '0'], [1, 'North', '0'], [12, 'North East', '1'], [13, 'North West', '1']];
        foreach ($areas as [$id, $name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        $facilities = [
            [5, 'Lab', 2, null], [11, 'Clinic', 1, null], [self::OUTREACH, 'Outreach', 1, '{"outreach":"yes"}'],
        ];
        foreach ($facilities as [$id, $name, $type, $attributes]) {
            $area = $attributes !== null ? [] : ['facility_state_id' => 1, 'facility_state' => 'North',
                'facility_district_id' => 13, 'facility_district' => 'North West'];
            $db->insert('facility_details', $area + ['facility_id' => $id, 'facility_name' => $name,
                'facility_type' => $type, 'vlsm_instance_id' => 'test', 'status' => 'active',
                'facility_attributes' => $attributes]);
            if ($type === 1) {
                $db->insert('health_facilities', ['facility_id' => $id, 'test_type' => 'generic-tests']);
            }
        }
        $db->insert('r_test_types', ['test_type_id' => 1, 'test_standard_name' => 'Malaria',
            'test_generic_name' => 'malaria',
            'test_short_code' => 'MAL', 'test_status' => 'active', 'allow_outreach' => 'yes']);
        $db->insert('r_test_types', ['test_type_id' => 2, 'test_standard_name' => 'Dengue', 'test_status' => 'active']);
        self::sample('OUT-EAST', ['facility_id' => self::OUTREACH, 'collection_district_id' => 12,
            'collection_place' => 'Market']);
        self::sample('CLINIC-WEST', ['facility_id' => 11]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $row */
    private static function sample(string $code, array $row): void
    {
        $db = LegacyAppHarness::db();
        self::assertNotFalse($db->insert('form_generic', $row + [
            'unique_id' => $code, 'vlsm_instance_id' => 'test', 'sample_code' => $code, 'remote_sample_code' => $code,
            'remote_sample' => 'yes', 'test_type' => 1, 'lab_id' => 5, 'result' => 'Positive', 'result_status' => 7,
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'sample_tested_datetime' => date('Y-m-d H:i:s', strtotime('-1 day')),
            'request_created_datetime' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'last_modified_datetime' => date('Y-m-d H:i:s'),
        ]), $db->getLastError());
    }

    private static function range(): string
    {
        return date('d-M-Y', strtotime('-10 days')) . ' to ' . date('d-M-Y');
    }

    /** @param array<string, mixed> $post */
    private static function page(string $path, array $post, array $query = []): string
    {
        $page = LegacyAppHarness::runPageInProcess($path, $post, self::SESSION, $query);
        self::assertSame(200, $page['status'], "$path: " . substr($page['body'], 0, 600));
        return $page['body'];
    }

    /** @return iterable<string, array{string, array<string, mixed>, bool}> path, status fields, shows the district */
    public static function lists(): iterable
    {
        yield 'print results' => ['/generic-tests/results/get-generic-test-result-details.php', [], true];
        yield 'manual results' => ['/generic-tests/results/get-manual-results.php', [], false];
        yield 'export page' => ['/generic-tests/program-management/get-data-export.php', [], false];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('lists')]
    public function testAListShowsAndFiltersByTheSamplesDistrict(string $path, array $extra, bool $showsDistrict): void
    {
        $grid = $extra + ['draw' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 50, 'sEcho' => 1, 'sSearch' => ''];

        $east = self::page($path, $grid + ['district' => '12', 'state' => '1']);
        self::assertStringContainsString('OUT-EAST', $east);
        self::assertStringNotContainsString('CLINIC-WEST', $east);
        self::assertStringContainsString('Outreach - Market', $east);
        if ($showsDistrict) {
            self::assertStringContainsString('North East', $east);
        }

        $west = self::page($path, $grid + ['district' => '13']);
        self::assertStringNotContainsString('OUT-EAST', $west);
        self::assertStringContainsString('CLINIC-WEST', $west);
    }

    /** @return iterable<string, array{string}> */
    public static function otherLists(): iterable
    {
        yield 'requests' => ['/generic-tests/requests/get-request-list.php'];
        yield 'approval' => ['/generic-tests/results/get-generic-results-for-approval.php'];
        yield 'failed results' => ['/generic-tests/results/get-generic-failed-results-details.php'];
        yield 'manifest' => ['/generic-tests/requests/get-manifest-in-grid-helper.php'];
    }

    #[DataProvider('otherLists')]
    public function testTheOtherListsRunAndSearchByPlace(string $path): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_generic SET result_status = ?, sample_package_code = 'M1'",
            [str_contains($path, 'failed') ? 5 : 8]
        );
        $body = self::page($path, ['draw' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 50, 'sEcho' => 1,
            'manifestCode' => 'M1', 'sSearch' => 'Market', 'search' => ['value' => 'Market']]);
        self::assertStringContainsString('OUT-EAST', $body);
        self::assertStringNotContainsString('CLINIC-WEST', $body);
    }

    public function testTheAddFormOffersTheTickBoxAndNotTheFacility(): void
    {
        $body = self::page('/generic-tests/requests/add-request.php', []);
        self::assertStringContainsString('id="outreach"', $body);
        // The small copy, when an earlier test linked the real scripts into WEB_ROOT.
        self::assertMatchesRegularExpression('#/assets/js/outreach(\.min)?\.js#', $body);
        self::assertMatchesRegularExpression('/value="1"[^>]*data-outreach="yes"/', $body);
        self::assertMatchesRegularExpression('/value="2"[^>]*data-outreach="no"/', $body);
        // The list every request form uses, with a quote that would end the attribute.
        self::assertStringContainsString("data-name='Cote d&#039;Or'", $body);
        // The reservation needs the test's id, which the form posts once. A second testType would replace it.
        self::assertStringContainsString('formData += "&prefix="', $body);
        self::assertStringNotContainsString('"&testType="', $body);
        self::assertDoesNotMatchRegularExpression('/<option[^>]*value=[\'"]' . self::OUTREACH . '[\'"]/', $body);
    }

    /** Saving the test's own page sets the option and makes the facility; the page then shows it. */
    public function testATestsPageSavesTheOptionAndMakesTheFacility(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('DELETE FROM health_facilities');
        $db->rawQuery('DELETE FROM facility_details WHERE facility_id = ?', [self::OUTREACH]);
        $post = ['testTypeId' => base64_encode('2'), 'testStandardName' => 'Dengue', 'testGenericName' => 'dengue',
            'testShortCode' => 'DEN', 'testCategory' => '1', 'status' => 'active', 'allowOutreach' => 'yes',
            'fdropDown' => [], 'fieldName' => [], 'fieldOrder' => [], 'resultConfig' => []];
        LegacyAppHarness::runPageInProcess(
            '/generic-tests/configuration/edit-test-type-helper.php',
            $post,
            self::SESSION
        );

        $test = $db->rawQueryOne('SELECT allow_outreach FROM r_test_types WHERE test_type_id = 2');
        self::assertSame('yes', $test['allow_outreach']);
        $made = $db->rawQuery("SELECT facility_id FROM facility_details WHERE facility_name = 'Outreach'");
        self::assertCount(1, $made);
        self::assertCount(1, $db->rawQuery("SELECT 1 FROM health_facilities WHERE test_type = 'generic-tests'"));

        $page = self::page('/generic-tests/configuration/edit-test-type.php', [], ['id' => base64_encode('2')]);
        self::assertMatchesRegularExpression('/name="allowOutreach".*?value="yes" selected/s', $page);
    }

    public function testTheEditFormOpensWithTheTickDistrictAndPlace(): void
    {
        // Inactive since the sample was saved, with a quote that would end the attribute.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE geographical_divisions SET geo_name = 'Nor''th', geo_status = 'inactive' WHERE geo_id = 1"
        );
        $id = (int) LegacyAppHarness::db()
            ->rawQueryOne("SELECT sample_id FROM form_generic WHERE sample_code = 'OUT-EAST'")['sample_id'];
        $pages = [
            '/generic-tests/requests/edit-request.php',
            '/generic-tests/results/update-generic-test-result.php',
        ];
        foreach ($pages as $path) {
            $body = self::page($path, [], ['id' => ContainerRegistry::get(SampleAccessService::class)->encode($id)]);
            self::assertMatchesRegularExpression('/id="outreach"[^>]*checked/', $body, $path);
            self::assertMatchesRegularExpression('/<option selected=.selected. value=.12.>North East/', $body, $path);
            self::assertStringContainsString('value="Market"', $body, $path);
            self::assertMatchesRegularExpression('/data-province-id=.1.[^>]*selected/', $body, $path);
            self::assertStringNotContainsString("data-name='Nor'th'", $body, $path);
        }
    }

    public function testTheClinicReportGivesOutreachARowForEachDistrict(): void
    {
        self::sample('OUT-WEST', ['facility_id' => self::OUTREACH, 'collection_district_id' => 13]);
        LegacyAppHarness::withSession(self::SESSION);
        $rows = SampleTestingReportUtility::fetch(
            'generic-tests',
            ['sampleCollectionDate' => self::range()],
            LegacyAppHarness::db(),
            ContainerRegistry::get(CommonService::class)
        )['rows'];
        $json = (string) json_encode($rows);
        self::assertCount(3, $rows, $json);
        self::assertStringContainsString('North East', $json);
    }

    public function testTheExportSampleFlowAndStatusDetailsReadTheSamplesDistrict(): void
    {
        LegacyAppHarness::withSession(self::SESSION);
        $db = LegacyAppHarness::db();
        $shared = SampleExportUtility::sharedDetailsSql('vl', 'generic-tests');
        $row = $db->rawQueryOne("SELECT {$shared['select']} FROM form_generic AS vl {$shared['joins']}
            WHERE vl.sample_code = 'OUT-EAST'");
        self::assertSame(['Outreach - Market', 'North', 'North East'], [$row['facility_name'], $row['facility_state'],
            $row['facility_district']]);

        $flow = ContainerRegistry::get(SampleFlowService::class);
        $filters = $flow->resolveFilters(['testType' => 'generic-tests', 'dateRange' => self::range()]);
        $found = '';
        foreach (array_keys($flow->getFlow($filters)) as $stage) {
            try {
                $found .= json_encode($flow->getBreakdown($filters, (string) $stage, 'district'))
                    . json_encode(
                        $flow->getSamples($filters, (string) $stage, 'district', 'North East', '', 0, 10, 'Market')
                    );
            } catch (SystemException) {
                continue; // not a stage
            }
        }
        self::assertStringContainsString('"key":"North East"', $found);
        self::assertStringContainsString('OUT-EAST', $found);
        self::assertStringNotContainsString('CLINIC-WEST', $found);

        $listed = ContainerRegistry::get(SampleStatusDetailsService::class)->getSamples(
            ['testType' => 'generic-tests', 'status' => 7, 'filters' => []],
            0,
            10,
            'Market',
            'district',
            'desc'
        );
        self::assertCount(1, $listed['rows']);
        self::assertStringContainsString('North East', (string) json_encode($listed['rows']));
    }

    /** @return iterable<string, array{string}> */
    public static function reports(): iterable
    {
        $names = [
            'get-source-distribution', 'get-api-dashboard-alerts', 'get-api-dashboard-metrics',
            'get-duplicate-suspects', 'get-missing-samples', 'get-duplicates-detail',
        ];
        foreach ($names as $name) {
            yield $name => ["/admin/api-dashboard/$name.php"];
        }
    }

    /** With only Outreach samples left, their district finds all of them and another district finds none. */
    #[DataProvider('reports')]
    public function testTheApiDashboardFiltersByTheSamplesDistrict(string $path): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM form_generic WHERE sample_code = 'CLINIC-WEST'");
        // Six patients with two samples each: the alerts page speaks up from the sixth duplicate.
        foreach (range(1, 12) as $n) {
            self::sample("OUT-$n", [
                'facility_id' => self::OUTREACH, 'collection_district_id' => 12, 'collection_place' => 'School',
                'patient_id' => 'P-' . intdiv($n + 1, 2), 'patient_first_name' => 'Amina',
                'source_of_request' => 'api', 'sample_tested_datetime' => null,
                // One has waited for its test for over 30 days; the others were not received.
                'sample_received_at_lab_datetime' => $n === 12 ? date('Y-m-d H:i:s', strtotime('-40 days')) : null,
            ]);
        }
        $post = [
            'testType' => 'generic-tests', 'dateRange' => self::range(), 'draw' => 1, 'start' => 0, 'length' => 10,
        ];
        // Times differ from one request to the next.
        $read = static fn(array $area): string => (string) preg_replace(
            '/"(timestamp|generated_at|last_updated)":[^,}]*/',
            '',
            self::page($path, $post + $area)
        );

        $all = $read([]);
        self::assertSame($all, $read(['state' => ['1'], 'district' => ['12']]));
        self::assertNotSame($all, $read(['district' => ['13']]));
        self::assertSame($all, $read(['state' => ['1']]));
        self::assertNotSame($all, $read(['state' => ['2']]));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function imports(): iterable
    {
        yield 'an older file keeps the option' => [[], 'yes'];
        yield 'a file with the option sets it' => [['allow_outreach' => 'no'], 'no'];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('imports')]
    public function testUpdatingATestFromAFileKeepsItsOption(array $more, string $expected): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE r_test_types SET test_type_uuid = 'uuid-1' WHERE test_type_id = 1");
        $file = ['format' => 'intelis.custom-test', 'test' => $more + [
            'test_type_uuid' => 'uuid-1', 'test_type_id' => 1, 'test_standard_name' => 'Malaria',
            'test_generic_name' => 'malaria', 'test_short_code' => 'MAL', 'test_status' => 'active',
        ]];
        $page = self::page('/generic-tests/configuration/import-test-type.php', [
            'importMode' => 'update', 'payloadJson' => base64_encode((string) json_encode($file)),
        ]);

        self::assertStringContainsString('name="allowOutreach"', $page);
        self::assertSame($expected, preg_match('/name="allowOutreach".*?value="yes" selected/s', $page) ? 'yes' : 'no');
    }

    /** Tests and districts are shared by every lab, so one lab's operator on the STS changes neither. */
    public function testALabsOperatorOnTheStsChangesNoSharedSetting(): void
    {
        $db = LegacyAppHarness::db();
        $operator = ['roleId' => 2, 'roleCode' => 'LT', 'labId' => 5] + self::SESSION;
        LegacyAppHarness::runPageInProcess('/generic-tests/configuration/edit-test-type-helper.php', [
            'testTypeId' => base64_encode('2'), 'testStandardName' => 'Dengue', 'testGenericName' => 'dengue',
            'testShortCode' => 'DEN', 'testCategory' => '1', 'status' => 'active', 'allowOutreach' => 'yes',
            'fdropDown' => [], 'fieldName' => [], 'fieldOrder' => [], 'resultConfig' => [],
        ], $operator);
        $test = $db->rawQueryOne('SELECT allow_outreach, test_short_code FROM r_test_types WHERE test_type_id = 2');
        self::assertSame(['no', null], [$test['allow_outreach'], $test['test_short_code']], 'nothing is saved');

        $merge = ['mergeType' => 'district', 'primaryDistrict' => '13', 'selectedDistricts' => ['12', '13']];
        $page = '/common/reference/merge-geographical-divisions-helper.php';
        $district = static fn(): int => (int) $db->rawQueryOne(
            "SELECT collection_district_id FROM form_generic WHERE sample_code = 'OUT-EAST'"
        )['collection_district_id'];
        LegacyAppHarness::runPageInProcess($page, $merge, $operator);
        self::assertSame(12, $district());
        LegacyAppHarness::runPageInProcess($page, $merge, self::SESSION);
        self::assertSame(13, $district(), 'an administrator still merges');
    }

    /** The add page shows what the user can correct, and keeps the form as it is. */
    public function testAReservationSaysWhatToCorrect(): void
    {
        $answer = self::page('/generic-tests/requests/insert-sample.php', [
            'testType' => '1', 'sampleCollectionDate' => '25-Sep-2026 09:00',
            'outreach' => 'yes', 'district' => '12', 'outreachPlace' => str_repeat('&amp;', 60),
        ]);
        self::assertSame('The Place of Collection is too long. Shorten it.', trim($answer));
    }

    /** Outreach has no province of its own, so a user with only Outreach is offered all of them. */
    public function testAUserWithOnlyOutreachCanChooseTheProvince(): void
    {
        $user = ['roleId' => 2, 'accessType' => 'collection-site', 'facilityMap' => (string) self::OUTREACH]
            + self::SESSION;
        $page = LegacyAppHarness::runPageInProcess('/generic-tests/requests/add-request.php', [], $user);
        self::assertStringContainsString("data-province-id='1'", $page['body'], substr($page['body'], 0, 300));
    }
}
