<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Http\WebApp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * POST /internal/site-options fills the province, district, facility and
 * testing lab drop-downs of the request, result, patient, facility and user
 * pages. It replaced /includes/site-information-dropdown-options.php.
 *
 * The requests go through the same routes and guard public/index.php uses.
 *
 * Every test runs in its own process.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SiteOptionsEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_site_options_test';

    private const CSRF = 'csrf-token-for-tests';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * Two provinces with a district each. Clinic North (VL), Clinic South (EID) and
     * Clinic South VL are health facilities, Lab North is a VL testing lab.
     */
    private function start(): void
    {
        $db = LegacyAppHarness::boot(
            TestRun::database(self::DATABASE),
            [
                'roles', 'user_details', 'privileges', 'system_config', 'global_config',
                'geographical_divisions', 'facility_details', 'health_facilities', 'testing_labs',
            ]
        );
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => 'u-contact',
            'user_name' => 'Dr Contact',
            'login_id' => 'contact',
            'password' => 'x',
            'role_id' => 2,
            'status' => 'active',
        ]);
        foreach (
            [
                [1, 'North', 0, 'NO'],
                [2, 'South', 0, 'SO'],
                [3, "East's Hills", 0, 'EA'],
                [11, 'North District', 1, 'NO1'],
                [21, 'South District', 2, 'SO1'],
            ] as [$id, $name, $parent, $code]
        ) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id,
                'geo_name' => $name,
                'geo_parent' => $parent,
                'geo_code' => $code,
                'geo_status' => 'active',
            ]);
        }
        foreach (
            [
                [100, 'Clinic North', 1, 'North', 11, 'North District', 1],
                [200, 'Clinic South', 2, 'South', 21, 'South District', 1],
                [201, 'Clinic South VL', 2, 'South', 21, 'South District', 1],
                [300, 'Lab North', 1, 'North', 11, 'North District', 2],
            ] as [$id, $name, $stateId, $state, $districtId, $district, $type]
        ) {
            $db->insert('facility_details', [
                'facility_id' => $id,
                'facility_name' => $name,
                'facility_code' => "F$id",
                'facility_state_id' => $stateId,
                'facility_state' => $state,
                'facility_district_id' => $districtId,
                'facility_district' => $district,
                'facility_type' => $type,
                'contact_person' => 'u-contact',
                'status' => 'active',
            ]);
        }
        $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 100]);
        $db->insert('health_facilities', ['test_type' => 'eid', 'facility_id' => 200]);
        $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 201]);
        $db->insert('testing_labs', ['test_type' => 'vl', 'facility_id' => 300]);
    }

    /** @param array<string, mixed> $session */
    private static function signIn(array $session = []): void
    {
        LegacyAppHarness::withSession($session + [
            'userId' => 'u-contact',
            'roleId' => 2,
            'privileges' => [],
            'csrf_token' => self::CSRF,
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers replace the same-origin and CSRF headers a page sends
     * @return array{code: int, body: string}
     */
    private function post(array $body, array $headers = []): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/internal/site-options')
            ->withParsedBody($body);
        $headers += [
            'Host' => 'localhost',
            'Origin' => 'http://localhost',
            'X-CSRF-Token' => self::CSRF,
            'X-Requested-With' => 'XMLHttpRequest',
        ];
        foreach ($headers as $name => $value) {
            $request = $value === '' ? $request->withoutHeader($name) : $request->withHeader($name, $value);
        }

        $response = WebApp::create(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                TestCase::fail('A path under /internal reached the page route.');
            }
        })->handle($request);

        return ['code' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }

    /**
     * The parts of a 200 answer, split as the pages split it.
     *
     * @param array<string, string> $body
     * @return list<string>
     */
    private function parts(array $body): array
    {
        $result = $this->post($body);
        self::assertSame(200, $result['code'], $result['body']);
        return explode('###', $result['body']);
    }

    #[RunInSeparateProcess]
    public function testAFacilityGivesItsProvinceDistrictAndContactPerson(): void
    {
        $this->start();
        self::signIn();

        [$provinces, $districts, $contact] = $this->parts(['cName' => '100']);

        self::assertMatchesRegularExpression("/value='1##NO' selected='selected'>North</", $provinces);
        self::assertMatchesRegularExpression("/<option selected='selected' value='11'>North District</", $districts);
        self::assertStringNotContainsString('South District', $districts);
        // A quote in a name cannot end the attribute it sits in
        self::assertStringContainsString("data-name='East&#039;s Hills' value='3##EA' >East&#039;s Hills<", $provinces);
        self::assertSame('Dr Contact', $contact);
    }

    #[RunInSeparateProcess]
    public function testAFacilityOutsideTheUsersFacilityMapGivesNothingAboutIt(): void
    {
        $this->start();
        self::signIn(['facilityMap' => '200']);

        [$provinces, $districts, $contact] = $this->parts(['cName' => '100']);

        self::assertStringNotContainsString('selected', $provinces . $districts);
        self::assertSame('', $contact);
        self::assertSame('Dr Contact', $this->parts(['cName' => '200'])[2]);
    }

    /**
     * On an STS, a testing-lab operator works as one lab. A facility's contact
     * person is a user, so another lab's user is not named, though the facility
     * is still listed.
     */
    #[RunInSeparateProcess]
    public function testACloudLisOperatorIsNotToldAnotherLabsContactPerson(): void
    {
        $this->start();
        $db = LegacyAppHarness::db();
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery("UPDATE user_details SET testing_lab_id = 20 WHERE user_id = 'u-contact'");
        $db->insert('user_details', [
            'user_id' => 'u-own', 'user_name' => 'Dr Own Lab', 'login_id' => 'own', 'password' => 'x',
            'role_id' => 2, 'status' => 'active', 'testing_lab_id' => 10,
        ]);
        $db->rawQuery("UPDATE facility_details SET contact_person = 'u-own' WHERE facility_id = 201");
        self::signIn(['instance' => ['type' => 'remoteuser'], 'accessType' => 'testing-lab', 'labId' => 10]);

        self::assertSame('', $this->parts(['cName' => '100'])[2]);
        self::assertSame('Dr Own Lab', $this->parts(['cName' => '201'])[2]);

        [$facilities] = $this->parts(['testType' => 'vl']);
        self::assertStringContainsString("data-contact-person='' value='100'>Clinic North", $facilities);
        self::assertStringContainsString("data-contact-person='Dr Own Lab' value='201'", $facilities);
        self::assertStringNotContainsString('Dr Contact', $facilities);

        // The same request from lab 20, cache untouched: lab 10's list is not reused
        self::signIn(['instance' => ['type' => 'remoteuser'], 'accessType' => 'testing-lab', 'labId' => 20]);
        [$facilities] = $this->parts(['testType' => 'vl']);
        self::assertStringContainsString("data-contact-person='Dr Contact' value='100'", $facilities);
        self::assertStringNotContainsString('Dr Own Lab', $facilities);
    }

    #[RunInSeparateProcess]
    public function testAFacilityListHoldsOnlyTheUsersMappedFacilities(): void
    {
        $this->start();
        self::signIn(['facilityMap' => '100']);

        [$facilities] = $this->parts(['testType' => 'vl']);

        self::assertStringContainsString("value='100'>Clinic North", $facilities);
        self::assertStringNotContainsString('Clinic South VL', $facilities);
    }

    #[RunInSeparateProcess]
    public function testAProvinceListsItsFacilitiesForTheTestAndItsDistricts(): void
    {
        $this->start();
        self::signIn();

        [$facilities, $districts] = $this->parts(['pName' => 'North##NO', 'testType' => 'vl']);

        self::assertStringContainsString("value='100'>Clinic North", $facilities);
        // Clinic South VL serves VL too: only the province keeps it out
        self::assertStringNotContainsString('Clinic South', $facilities);
        self::assertStringNotContainsString('Lab North', $facilities);
        self::assertStringContainsString("value='11'>North District", $districts);
        self::assertStringNotContainsString('South District', $districts);

        // fType 2: the province's testing labs instead
        [$labs] = $this->parts(['pName' => 'North##NO', 'testType' => 'vl', 'fType' => '2']);
        self::assertStringContainsString("value='300'>Lab North", $labs);
        self::assertStringNotContainsString('Clinic North', $labs);

        // South holds an EID and a VL clinic: only the test type tells them apart
        [$eid] = $this->parts(['pName' => 'South##SO', 'testType' => 'eid']);
        self::assertStringContainsString("value='200'>Clinic South", $eid);
        self::assertStringNotContainsString('Clinic South VL', $eid);
    }

    #[RunInSeparateProcess]
    public function testADistrictAloneListsItsFacilitiesForTheTest(): void
    {
        $this->start();
        self::signIn();

        [$facilities] = $this->parts(['dName' => '11', 'testType' => 'vl']);

        self::assertStringContainsString("value='100'>Clinic North", $facilities);
        self::assertStringNotContainsString('Clinic South VL', $facilities);
    }

    #[RunInSeparateProcess]
    public function testAProvinceAndADistrictGiveTheDistrictsWithThatOneSelected(): void
    {
        $this->start();
        self::signIn();

        $byId = $this->parts(['pName' => '1', 'dName' => '11']);
        $forPatient = $this->parts(['pName' => 'North##NO', 'dName' => '11', 'requestType' => 'patient']);

        foreach ([$byId, $forPatient] as [$first, $districts, $third]) {
            self::assertSame('', $first);
            self::assertSame('', $third);
            self::assertStringContainsString("<option selected='selected' value='11'>North District", $districts);
        }
    }

    #[RunInSeparateProcess]
    public function testNoPlaceGivesTheTestsFacilitiesAndTestingLabs(): void
    {
        $this->start();
        self::signIn();

        [$facilities, $labs] = $this->parts(['testType' => 'eid']);

        self::assertStringContainsString("value='200'>Clinic South", $facilities);
        self::assertStringNotContainsString('Clinic North', $facilities);
        // Lab North tests VL only
        self::assertStringNotContainsString('Lab North', $labs);
        self::assertStringContainsString('Lab North', $this->parts(['testType' => 'vl'])[1]);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownFacilityTypeIsRefused(): void
    {
        $this->start();
        self::signIn();

        foreach (['0', '4', '-1', 'health_facilities', '1 OR 1=1'] as $type) {
            self::assertSame(400, $this->post(['pName' => 'North', 'fType' => $type])['code'], $type);
        }
        // fType[]=4: an array is refused, not read as "no type given"
        self::assertSame(400, $this->post(['pName' => 'North', 'fType' => ['4']])['code']);
    }

    #[RunInSeparateProcess]
    public function testAUserWhoMustChangeTheirPasswordIsRefused(): void
    {
        $this->start();
        self::signIn(['forcePasswordReset' => 1]);

        $result = $this->post(['cName' => '100']);

        self::assertSame(403, $result['code']);
        self::assertStringNotContainsString('Dr Contact', $result['body']);
    }

    #[RunInSeparateProcess]
    public function testARequestWithoutTheCsrfTokenOrFromAnotherSiteIsRefused(): void
    {
        $this->start();
        self::signIn();

        foreach ([['X-CSRF-Token' => ''], ['Origin' => 'https://elsewhere.example']] as $headers) {
            $result = $this->post(['cName' => '100'], $headers);
            self::assertSame(403, $result['code'], json_encode($headers));
            self::assertStringNotContainsString('Dr Contact', $result['body']);
        }
    }
}
