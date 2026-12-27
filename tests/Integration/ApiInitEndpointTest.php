<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\AppTabletService;
use App\Services\CommonService;
use App\Services\UsersService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * /api/v1.1/init.php end to end: the shape InteLIS Mobile parses on first
 * login. Pins what the app reads at the top level, that the module blocks no
 * longer carry copies of the district and province lists, and that facility
 * rows carry the ten fields the app stores and nothing heavier.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiInitEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_api_init_endpoint_test';

    private const TOKEN = 'init-test-token';

    private const INSTALLATION = '0b9c7f7e-7a55-4f0e-9a43-3f1d5a0c1a01';

    private const OTHER_INSTALLATION = '0b9c7f7e-7a55-4f0e-9a43-3f1d5a0c1a02';

    private const MODULES = ['vl' => true, 'eid' => true, 'covid19' => true, 'tb' => true];

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'track_api_requests', 'app_phones',
        'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details', 'user_facility_map',
        'geographical_divisions', 'facility_details', 'health_facilities', 'testing_labs', 'instruments',
        'r_countries', 'r_funding_sources', 'r_implementation_partners', 'r_sample_status',
        'r_vl_art_regimen', 'r_vl_results', 'r_vl_sample_type', 'r_vl_test_failure_reasons',
        'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
        'r_eid_results', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons', 'r_eid_test_reasons',
        'r_covid19_results', 'r_covid19_sample_type', 'r_covid19_test_reasons', 'r_covid19_symptoms',
        'r_covid19_comorbidities', 'r_covid19_sample_rejection_reasons',
        'r_tb_results', 'r_tb_sample_type', 'r_tb_sample_rejection_reasons', 'r_tb_test_reasons',
    ];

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
        require_once ROOT_PATH . '/app/system/version.php';
        // init.php reads the module switches from both the constant and the container.
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['modules' => self::MODULES, 'system' => ['debug_mode' => false]]);
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES, ['modules' => self::MODULES]);
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type',
            'name' => 'sc_user_type',
            'value' => 'vlsm',
        ]);
        $db->insert('roles', [
            'role_id' => 1,
            'role_name' => 'Lab',
            'role_code' => 'lab',
            'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-1',
            'user_name' => 'API User',
            'login_id' => 'api',
            'api_token' => self::TOKEN,
            'status' => 'active',
            'role_id' => 1,
            'app_access' => 'yes',
        ]);
        $db->insert('geographical_divisions', [
            'geo_id' => 1,
            'geo_name' => 'North',
            'geo_parent' => '0',
            'geo_status' => 'active',
        ]);
        $db->insert('geographical_divisions', [
            'geo_id' => 10,
            'geo_name' => 'Alpha',
            'geo_parent' => '1',
            'geo_status' => 'active',
        ]);
        foreach ([[1, 'Clinic One'], [2, 'Clinic Two']] as [$id, $name]) {
            $db->insert('facility_details', [
                'facility_id' => $id,
                'facility_name' => $name,
                'facility_code' => "F$id",
                'facility_type' => 1,
                'facility_state_id' => 1,
                'facility_state' => 'North',
                'facility_district_id' => 10,
                'facility_district' => 'Alpha',
                'facility_attributes' => '{"big":"' . str_repeat('x', 200) . '"}',
                'status' => 'active',
                'updated_datetime' => '2026-01-01 00:00:00',
            ]);
            $db->insert('health_facilities', ['facility_id' => $id, 'test_type' => 'vl']);
            $db->insert('user_facility_map', ['user_id' => 'user-1', 'facility_id' => $id]);
        }
        // A clinic of the same district the user is not mapped to. The app must never list it.
        $db->insert('facility_details', [
            'facility_id' => 3,
            'facility_name' => 'Clinic Unmapped',
            'facility_code' => 'F3',
            'facility_type' => 1,
            'facility_state_id' => 1,
            'facility_state' => 'North',
            'facility_district_id' => 10,
            'facility_district' => 'Alpha',
            'status' => 'active',
            'updated_datetime' => '2026-01-01 00:00:00',
        ]);
        $db->insert('health_facilities', ['facility_id' => 3, 'test_type' => 'vl']);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, mixed> */
    private function init(string $body = '{}'): array
    {
        $path = '/api/v1.1/init.php';
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = $path;

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('deviceId', 'the-tablet')
            ->withBody((new StreamFactory())->createStream($body));

        // The handler loads a page once per process. A second call needs a plain require.
        if (in_array((string) realpath(ROOT_PATH . '/app/api/v1.1/init.php'), get_included_files(), true)) {
            AppRegistry::set('request', $request);
            ob_start();
            require ROOT_PATH . '/app/api/v1.1/init.php';
            return json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        }

        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    #[RunInSeparateProcess]
    public function testInitServesTheListsOnceAtTheTopLevelWithoutFacilityAttributes(): void
    {
        $payload = $this->init();

        self::assertSame(1, $payload['status'], json_encode($payload));
        $data = $payload['data'];

        foreach (
            ['formId', 'activeModule', 'facilitiesList', 'testingLabsList', 'provinceList', 'districtList',
             'implementingPartnerList', 'fundingSourceList', 'nationalityList', 'labTechniciansList', 'userList',
             'vl', 'eid', 'covid19', 'tb'] as $key
        ) {
            self::assertArrayHasKey($key, $data, $key);
        }

        // The district and province lists live at the top level only.
        self::assertSame(['Alpha'], array_column($data['districtList'], 'show'));
        self::assertSame(['North'], array_column($data['provinceList'], 'show'));
        foreach (['eid', 'covid19'] as $module) {
            self::assertArrayNotHasKey('districtList', $data[$module], $module);
            self::assertArrayNotHasKey('provinceList', $data[$module], $module);
            self::assertArrayHasKey('statusFilterList', $data[$module], $module);
            self::assertArrayHasKey('resultsList', $data[$module], $module);
        }

        // Facility rows: only the clinics the user is mapped to, never the unmapped one.
        self::assertSame(['1', '2'], array_map('strval', array_column($data['facilitiesList'], 'facility_id')));
        // Facility rows: the ten fields the app stores, and no attributes blob.
        $facility = $data['facilitiesList'][0];
        foreach (
            ['facility_id', 'facility_name', 'facility_code', 'facility_state', 'facility_state_id',
             'facility_district', 'facility_district_id', 'other_id', 'testing_points', 'status'] as $field
        ) {
            self::assertArrayHasKey($field, $facility, $field);
        }
        self::assertArrayNotHasKey('facility_attributes', $facility);

        // Clinics offering any active test type. The list of types used to be
        // matched as one string ('vl,eid,...'), which no row equals.
        self::assertSame(
            ['1', '2'],
            array_map('strval', array_column($data['healthFacilitiesList'], 'facility_id'))
        );
    }

    /**
     * The app asks for what changed since its last sync with latestDateTime, which
     * init.php hands to every list query. It went into the SQL unencoded, so a
     * value that closed the quote and added OR '1'='1' listed every facility no
     * matter the date.
     */
    #[RunInSeparateProcess]
    public function testALatestDateTimeCannotRewriteTheListQueries(): void
    {
        $payload = $this->init((string) json_encode(['latestDateTime' => "3000-01-01' OR '1'='1"]));

        self::assertSame(1, $payload['status'], json_encode($payload));
        self::assertSame([], $payload['data']['facilitiesList']);
    }

    #[RunInSeparateProcess]
    public function testALatestDateTimeListsOnlyWhatChangedSince(): void
    {
        $payload = $this->init((string) json_encode(['latestDateTime' => '2025-12-31 00:00:00']));

        self::assertSame(1, $payload['status'], json_encode($payload));
        self::assertSame(
            ['1', '2'],
            array_map('strval', array_column($payload['data']['facilitiesList'], 'facility_id'))
        );
    }

    #[RunInSeparateProcess]
    public function testANewInstallationGetsTheNextNumber(): void
    {
        LegacyAppHarness::db()->insert('app_phones', ['phone_id' => 22, 'installation_id' => self::OTHER_INSTALLATION]);

        self::assertSame(23, $this->phoneId(['installationId' => self::INSTALLATION]));
        self::assertSame('the-tablet', LegacyAppHarness::db()->rawQueryValue(
            'SELECT device_id FROM app_phones WHERE phone_id = 23 LIMIT 1'
        ));
    }

    #[RunInSeparateProcess]
    public function testASavedInstallationKeepsItsNumberInALaterSync(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('app_phones', ['phone_id' => 7, 'installation_id' => self::INSTALLATION]);
        $db->insert('app_phones', ['phone_id' => 8, 'installation_id' => self::OTHER_INSTALLATION]);

        self::assertSame(7, $this->phoneId([
            'installationId' => self::INSTALLATION, 'latestDateTime' => '2030-01-01 00:00:00',
        ]));
        self::assertCount(2, $db->rawQuery('SELECT * FROM app_phones'));
    }

    #[RunInSeparateProcess]
    public function testAClientThatDoesNotNameAnInstallationSeesNoChange(): void
    {
        self::assertNull($this->phoneId([]));
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT * FROM app_phones'));
    }

    #[RunInSeparateProcess]
    public function testOnlyAnInstallationIdGetsANumber(): void
    {
        $tablets = ContainerRegistry::get(AppTabletService::class);

        foreach ([null, '', 'short', ['a'], 12345678901234567, "x' OR 1=1 -- -----", str_repeat('a', 65)] as $id) {
            self::assertNull($tablets->tabletId($id, 'the-tablet'), (string) json_encode($id));
        }
        self::assertSame(1, $tablets->tabletId(self::INSTALLATION, str_repeat('d', 300)));
        self::assertSame(2, $tablets->tabletId(self::OTHER_INSTALLATION, ''));
        self::assertSame(1, $tablets->tabletId(self::INSTALLATION, 'the-tablet'));
    }

    /** The code of a server can be newer than its database for a short time. */
    #[RunInSeparateProcess]
    public function testAMissingTableDoesNotStopTheSync(): void
    {
        LegacyAppHarness::db()->rawQuery('DROP TABLE app_phones');

        self::assertNull($this->phoneId(['installationId' => self::INSTALLATION]));
    }

    /** @return array<string, mixed> */
    private function lists(?string $version = null, array $more = []): array
    {
        $body = $more + [
            'installationId' => self::INSTALLATION,
            'lists' => ['facilitiesList', 'vl', 'unknown', 5],
            'listsVersion' => $version,
        ];
        $payload = $this->init((string) json_encode($body));
        self::assertSame(1, $payload['status'], (string) json_encode($payload));
        return $payload['data'];
    }

    #[RunInSeparateProcess]
    public function testAClientGetsOnlyTheListsThatItNames(): void
    {
        $data = $this->lists();

        self::assertEqualsCanonicalizing(
            ['formId', 'activeModule', 'ownLabId', 'phoneId', 'facilitiesList', 'vl', 'listsVersion'],
            array_keys($data + ['ownLabId' => null])
        );
        self::assertCount(2, $data['facilitiesList']);
    }

    #[RunInSeparateProcess]
    public function testAClientWithTheSameListsGetsNoLists(): void
    {
        $version = $this->lists()['listsVersion'];

        self::assertSame(
            ['phoneId' => 2, 'listsUnchanged' => true, 'listsVersion' => $version],
            $this->lists($version, ['installationId' => self::OTHER_INSTALLATION]),
            'the number of the tablet is not part of the version'
        );
    }

    #[RunInSeparateProcess]
    public function testAVersionCoversTheCompleteListsAlsoWithALatestDateTime(): void
    {
        $later = ['latestDateTime' => '2030-01-01 00:00:00'];
        $saved = $this->lists(null, $later);
        self::assertCount(2, $saved['facilitiesList']);
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_facility_map WHERE facility_id = 2');

        $data = $this->lists($saved['listsVersion'], $later);

        self::assertArrayNotHasKey('listsUnchanged', $data);
        self::assertCount(1, $data['facilitiesList']);
    }

    #[RunInSeparateProcess]
    public function testAChangedClinicSendsTheListsAgain(): void
    {
        $version = $this->lists()['listsVersion'];
        LegacyAppHarness::db()->rawQuery("UPDATE facility_details SET status = 'inactive' WHERE facility_id = 2");

        $data = $this->lists($version);

        self::assertArrayNotHasKey('listsUnchanged', $data);
        self::assertNotSame($version, $data['listsVersion']);
        self::assertSame(['active', 'inactive'], array_column($data['facilitiesList'], 'status'));
    }

    #[RunInSeparateProcess]
    public function testAnotherLabOfTheUserSendsTheListsAgain(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        $db->rawQuery('UPDATE user_details SET testing_lab_id = 76');
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $version = $this->lists()['listsVersion'];
        $db->rawQuery('UPDATE user_details SET testing_lab_id = 77');
        // The service keeps the user for one request. This is a new one.
        (new ReflectionProperty(UsersService::class, 'lastTokenUser'))
            ->setValue(ContainerRegistry::get(UsersService::class), null);

        $data = $this->lists($version);

        self::assertArrayNotHasKey('listsUnchanged', $data);
        self::assertSame(77, $data['ownLabId']);
    }

    #[RunInSeparateProcess]
    public function testAClientThatNamesNoListsSeesNoVersion(): void
    {
        self::assertArrayNotHasKey('listsVersion', $this->init()['data']);
    }

    #[RunInSeparateProcess]
    public function testALabUserOfAnStsIsToldTheirLab(): void
    {
        self::assertSame(77, $this->dataForAnSts('testing_lab_id = 77')['ownLabId'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAnIntegrationAccountIsNeverGivenOneLab(): void
    {
        $data = $this->dataForAnSts("testing_lab_id = 77, api_integration_account = 'yes'");

        self::assertArrayNotHasKey('ownLabId', $data);
    }

    #[RunInSeparateProcess]
    public function testAUserWithoutALabSeesNoChange(): void
    {
        self::assertArrayNotHasKey('ownLabId', $this->dataForAnSts('testing_lab_id = NULL'));
    }

    /** @return array<string, mixed> */
    private function dataForAnSts(string $userSettings): array
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        $db->rawQuery("UPDATE user_details SET $userSettings");
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        return $this->init()['data'];
    }

    /** @param array<string, mixed> $body */
    private function phoneId(array $body): ?int
    {
        $payload = $this->init((string) json_encode((object) $body));
        self::assertSame(1, $payload['status'], (string) json_encode($payload));
        return $payload['data']['phoneId'] ?? null;
    }
}
