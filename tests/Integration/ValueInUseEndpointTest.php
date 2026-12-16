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
 * POST /internal/value-in-use tells an add or edit form whether a code or a
 * name is already taken. It replaced /includes/check-duplicate.php, which
 * answered any signed-in user about any table and column the browser named.
 *
 * The requests go through the same routes and guard public/index.php uses.
 *
 * Every test runs in its own process.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ValueInUseEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_value_in_use_test';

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

    private function start(): void
    {
        $db = LegacyAppHarness::boot(
            TestRun::database(self::DATABASE),
            [
                'roles', 'user_details', 'privileges', 'system_config', 'global_config',
                'r_vl_sample_type', 'r_recommended_corrective_actions', 'r_test_types',
            ]
        );
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        foreach (
            [
                ['u-1', 'first', 'first@example.org'],
                ['u-2', 'second', 'second@example.org'],
            ] as [$id, $login, $email]
        ) {
            $db->insert('user_details', [
                'user_id' => $id,
                'user_name' => "User $login",
                'login_id' => $login,
                'email' => $email,
                'password' => 'x',
                'role_id' => 2,
                'status' => 'active',
            ]);
        }
        $db->insert('r_vl_sample_type', ['sample_id' => 7, 'sample_name' => 'Plasma', 'status' => 'active']);
        $db->insert('r_test_types', [
            'test_type_id' => 4,
            'test_standard_name' => 'Malaria',
            'test_loinc_code' => '1234-5',
        ]);
        $db->insert('r_test_types', [
            'test_type_id' => 5,
            'test_standard_name' => 'Dengue',
            'test_loinc_code' => '2222-2, 3333-3',
        ]);
        $db->insert('r_recommended_corrective_actions', [
            'recommended_corrective_action_id' => 3,
            'test_type' => 'eid',
            'recommended_corrective_action_name' => 'Recollect sample',
            'status' => 'active',
        ]);
    }

    /** @param array<string, string> $privileges */
    private static function signIn(array $privileges, int $roleId = 2, string $userId = 'u-1'): void
    {
        LegacyAppHarness::withSession([
            'userId' => $userId,
            'roleId' => $roleId,
            'privileges' => $privileges,
            'csrf_token' => self::CSRF,
        ]);
    }

    /**
     * @param array<string, string> $body
     * @param array<string, string> $headers replace the same-origin and CSRF headers a page sends
     * @return array{code: int, payload: array<string, mixed>}
     */
    private function post(
        array $body,
        array $headers = [],
        string $path = '/internal/value-in-use',
        string $method = 'POST'
    ): array {
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, "http://localhost$path")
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

        return [
            'code' => $response->getStatusCode(),
            'payload' => json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    private function inUse(array $body): bool
    {
        $result = $this->post($body);
        self::assertSame(200, $result['code'], json_encode($result['payload']));
        return $result['payload']['data']['inUse'];
    }

    #[RunInSeparateProcess]
    public function testAValueAnotherRecordHoldsIsInUse(): void
    {
        $this->start();
        self::signIn(['/users/add-user.php' => '/users/add-user.php']);

        self::assertTrue($this->inUse(['check' => 'user-details.login-id', 'value' => 'second']));
        self::assertFalse($this->inUse(['check' => 'user-details.login-id', 'value' => 'third']));
        // Trimmed, as the saves trim; spaces inside are kept, as the saves keep them
        self::assertTrue($this->inUse(['check' => 'user-details.user-name', 'value' => "  User second "]));
        self::assertFalse($this->inUse(['check' => 'user-details.user-name', 'value' => 'User  second']));
    }

    #[RunInSeparateProcess]
    public function testTheRecordBeingEditedDoesNotCountItsOwnValue(): void
    {
        $this->start();
        self::signIn(['/users/edit-user.php' => '/users/edit-user.php']);

        $email = ['check' => 'user-details.email', 'value' => 'first@example.org'];

        self::assertFalse($this->inUse($email + ['excludeId' => 'u-1']));
        self::assertTrue($this->inUse($email + ['excludeId' => 'u-2']));
    }

    #[RunInSeparateProcess]
    public function testAUserWhoMayOpenNoneOfTheCheckPagesIsRefused(): void
    {
        $this->start();
        // May add VL sample types, nothing about users
        self::signIn(['/vl/reference/add-vl-sample-type.php' => '/vl/reference/add-vl-sample-type.php']);

        $result = $this->post(['check' => 'user-details.login-id', 'value' => 'second']);

        self::assertSame(403, $result['code']);
        self::assertArrayNotHasKey('data', $result['payload']);
        self::assertTrue($this->inUse(['check' => 'vl-sample-type.sample-name', 'value' => 'plasma']));
    }

    #[RunInSeparateProcess]
    public function testTheBrowserCannotNameATableOrAColumn(): void
    {
        $this->start();
        self::signIn([], 1);

        foreach (
            [
                ['check' => 'user_details', 'value' => 'second'],
                ['check' => 'user_details.login_id', 'value' => 'second'],
                ['tableName' => 'user_details', 'fieldName' => 'login_id', 'value' => 'second'],
            ] as $body
        ) {
            self::assertSame(400, $this->post($body)['code'], json_encode($body));
        }
    }

    #[RunInSeparateProcess]
    public function testTheProfileCheckLeavesOutOnlyTheSignedInUser(): void
    {
        $this->start();
        // edit-profile.php has no privilege: every signed-in user may use it
        self::signIn([], 2, 'u-1');

        self::assertFalse($this->inUse(['check' => 'my-profile.email', 'value' => 'first@example.org']));
        // A key sent by the browser is ignored: it cannot hide another user's row
        $theirs = ['check' => 'my-profile.email', 'value' => 'second@example.org', 'excludeId' => 'u-2'];
        self::assertTrue($this->inUse($theirs));
    }

    #[RunInSeparateProcess]
    public function testACorrectiveActionIsCheckedWithinItsOwnTestType(): void
    {
        $this->start();
        // No role holds the corrective-action pages: only the superadmin opens them
        self::signIn([], 1);
        $check = 'recommended-corrective-actions.recommended-corrective-action-name';

        // The old check excluded the page's own test type and looked only at the others
        $action = ['check' => $check, 'value' => 'Recollect sample'];

        self::assertTrue($this->inUse($action + ['scope' => 'eid']));
        self::assertFalse($this->inUse($action + ['scope' => 'vl']));
        self::assertFalse($this->inUse($action + ['scope' => 'eid', 'excludeId' => '3']));
        self::assertSame(400, $this->post($action)['code']);
    }

    #[RunInSeparateProcess]
    public function testACorrectiveActionCheckNeedsThePagePrivilegeOfThatTestType(): void
    {
        $this->start();
        $page = '/common/reference/add-recommended-corrective-action.php?testType=vl';
        self::signIn([$page => $page]);
        $check = 'recommended-corrective-actions.recommended-corrective-action-name';

        self::assertSame(200, $this->post(['check' => $check, 'value' => 'x', 'scope' => 'vl'])['code']);
        self::assertSame(403, $this->post(['check' => $check, 'value' => 'x', 'scope' => 'eid'])['code']);
    }

    #[RunInSeparateProcess]
    public function testEachLoincCodeInAListIsCheckedOnItsOwn(): void
    {
        $this->start();
        $page = '/generic-tests/configuration/add-test-type.php';
        self::signIn([$page => $page]);
        $loinc = ['check' => 'test-types.test-loinc-code'];

        self::assertTrue($this->inUse($loinc + ['value' => '6789-0, 1234-5']));
        self::assertFalse($this->inUse($loinc + ['value' => '6789-0,1111-1']));
        self::assertFalse($this->inUse($loinc + ['value' => '1234-5', 'excludeId' => '4']));
        // A saved test can hold a list too: each of its codes counts
        self::assertTrue($this->inUse($loinc + ['value' => '3333-3']));
        self::assertTrue($this->inUse($loinc + ['value' => '9999-9,2222-2']));
        self::assertFalse($this->inUse($loinc + ['value' => '3333-3', 'excludeId' => '5']));
        self::assertFalse($this->inUse($loinc + ['value' => '333-3']));
        // Other names are compared whole: a comma is part of the name
        self::assertFalse($this->inUse(['check' => 'test-types.test-standard-name', 'value' => 'Dengue, Malaria']));
    }

    /**
     * An STS with one VL sample per ART number: facility 1 at lab 10, facility 1 not
     * yet at a lab, facility 1 at lab 20, facility 3 at lab 10.
     */
    private function startSts(): void
    {
        $db = LegacyAppHarness::boot(
            TestRun::database(self::DATABASE),
            [
                'roles', 'user_details', 'privileges', 'system_config', 'global_config',
                'facility_details', 'geographical_divisions', 'r_sample_status', 'form_vl', 'instruments',
                'lab_storage',
            ]
        );
        $db->insert('r_sample_status', ['status_id' => 6, 'status_name' => 'Received at lab']);
        foreach ([1, 3] as $facilityId) {
            $db->insert('facility_details', [
                'facility_id' => $facilityId, 'facility_name' => "Clinic $facilityId",
                'facility_type' => 1, 'status' => 'active',
            ]);
        }
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        foreach (
            [
                1 => ['ART-OWN-LAB', 1, 10],
                5 => ['ART  SPACED', 1, 10],
                2 => ['ART-NO-LAB-YET', 1, null],
                3 => ['ART-OTHER-LAB', 1, 20],
                4 => ['ART-OTHER-FACILITY', 3, 10],
            ] as $id => [$artNo, $facility, $lab]
        ) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "vl-$id", 'vlsm_instance_id' => 'test',
                'patient_art_no' => $artNo, 'facility_id' => $facility, 'lab_id' => $lab,
                'sample_collection_date' => '2026-11-01 00:00:00', 'result_status' => 6,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return list<string>
     */
    private function artNumbersSeen(array $session): array
    {
        $page = '/vl/requests/add-vl-request.php';
        LegacyAppHarness::withSession(array_filter($session + [
            'roleId' => 2, 'privileges' => [$page => $page], 'csrf_token' => self::CSRF,
            'instance' => ['type' => 'remoteuser'],
        ], static fn($value): bool => $value !== null));
        $seen = [];
        foreach (['ART-OWN-LAB', 'ART-NO-LAB-YET', 'ART-OTHER-LAB', 'ART-OTHER-FACILITY'] as $artNo) {
            if ($this->inUse(['check' => 'form-vl.patient-art-no', 'value' => $artNo])) {
                $seen[] = $artNo;
            }
        }
        return $seen;
    }

    #[RunInSeparateProcess]
    public function testACloudLisOperatorLearnsNothingOfAnotherLabsOrFacilitysSamples(): void
    {
        $this->startSts();

        $seen = $this->artNumbersSeen([
            'userId' => 'u-1', 'accessType' => 'testing-lab', 'labId' => 10, 'facilityMap' => '1,2',
        ]);

        self::assertSame(['ART-OWN-LAB', 'ART-NO-LAB-YET'], $seen);
    }

    #[RunInSeparateProcess]
    public function testASampleIdentifierIsLookedUpAsTyped(): void
    {
        $this->startSts();
        $page = '/vl/requests/add-vl-request.php';
        self::signIn([$page => $page]);
        $_SESSION['instance'] = ['type' => 'remoteuser'];
        $_SESSION['labId'] = 10;

        self::assertTrue($this->inUse(['check' => 'form-vl.patient-art-no', 'value' => ' ART  SPACED ']));
        self::assertFalse($this->inUse(['check' => 'form-vl.patient-art-no', 'value' => 'ART SPACED']));
    }

    #[RunInSeparateProcess]
    public function testACollectionSiteUserLearnsNothingOfOtherFacilitiesSamples(): void
    {
        $this->startSts();

        $seen = $this->artNumbersSeen(['userId' => 'u-1', 'accessType' => 'collection-site', 'facilityMap' => '1']);

        self::assertSame(['ART-OWN-LAB', 'ART-NO-LAB-YET', 'ART-OTHER-LAB'], $seen);
    }

    #[RunInSeparateProcess]
    public function testTheScopeIsReadBeforeTheQueryIsBuilt(): void
    {
        $this->startSts();

        // No instance type in the session: finding it out queries system_config
        $seen = $this->artNumbersSeen([
            'userId' => 'u-1', 'accessType' => 'collection-site', 'facilityMap' => '1', 'instance' => null,
        ]);

        self::assertSame(['ART-OWN-LAB', 'ART-NO-LAB-YET', 'ART-OTHER-LAB'], $seen);
    }

    #[RunInSeparateProcess]
    public function testAUserWhoMustChangeTheirPasswordMayCheckOnlyTheirEmail(): void
    {
        $this->start();
        $_SESSION = [];
        LegacyAppHarness::withSession([
            'userId' => 'u-1', 'roleId' => 1, 'csrf_token' => self::CSRF, 'forcePasswordReset' => 1,
        ]);

        self::assertSame(200, $this->post(['check' => 'my-profile.email', 'value' => 'second@example.org'])['code']);
        self::assertSame(403, $this->post(['check' => 'user-details.login-id', 'value' => 'second'])['code']);
    }

    #[RunInSeparateProcess]
    public function testACloudLisOperatorLearnsNothingOfAnotherLabsUsersInstrumentsOrStorage(): void
    {
        $this->startSts();
        $db = LegacyAppHarness::db();
        foreach ([['u-10', 'Lab Ten Person', 10], ['u-20', 'Lab Twenty Person', 20]] as [$id, $name, $lab]) {
            $db->insert('user_details', [
                'user_id' => $id, 'user_name' => $name, 'login_id' => $id, 'email' => "$id@example.org",
                'password' => 'x', 'role_id' => 2, 'status' => 'active', 'testing_lab_id' => $lab,
            ]);
        }
        foreach ([['i-10', 'Analyser Ten', 10], ['i-20', 'Analyser Twenty', 20]] as [$id, $name, $lab]) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $name, 'lab_id' => $lab, 'max_no_of_samples_in_a_batch' => 96,
            ]);
        }
        foreach ([10, 20] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            $db->insert('lab_storage', ['storage_id' => "s-$lab", 'storage_code' => "FREEZER-$lab", 'lab_id' => $lab]);
        }
        $pages = [
            '/users/add-user.php' => '/users/add-user.php',
            '/instruments/add-instrument.php' => '/instruments/add-instrument.php',
            '/common/reference/add-lab-storage.php' => '/common/reference/add-lab-storage.php',
        ];
        LegacyAppHarness::withSession([
            'userId' => 'u-1', 'roleId' => 2, 'privileges' => $pages, 'csrf_token' => self::CSRF,
            'instance' => ['type' => 'remoteuser'], 'accessType' => 'testing-lab', 'labId' => 10,
        ]);

        self::assertTrue($this->inUse(['check' => 'user-details.user-name', 'value' => 'Lab Ten Person']));
        self::assertFalse($this->inUse(['check' => 'user-details.user-name', 'value' => 'Lab Twenty Person']));
        self::assertTrue($this->inUse(['check' => 'user-details.email', 'value' => 'u-10@example.org']));
        self::assertFalse($this->inUse(['check' => 'user-details.email', 'value' => 'u-20@example.org']));
        self::assertFalse($this->inUse(['check' => 'my-profile.email', 'value' => 'u-20@example.org']));
        self::assertTrue($this->inUse(['check' => 'instruments.machine-name', 'value' => 'Analyser Ten']));
        self::assertFalse($this->inUse(['check' => 'instruments.machine-name', 'value' => 'Analyser Twenty']));
        self::assertTrue($this->inUse(['check' => 'lab-storage.storage-code', 'value' => 'FREEZER-10']));
        self::assertFalse($this->inUse(['check' => 'lab-storage.storage-code', 'value' => 'FREEZER-20']));
        // A login ID signs in across the instance, so it is checked across it
        self::assertTrue($this->inUse(['check' => 'user-details.login-id', 'value' => 'u-20']));
        // Leaving out another lab's user does not tell whose login it is
        self::assertTrue($this->inUse(['check' => 'user-details.login-id', 'value' => 'u-20', 'excludeId' => 'u-20']));
        self::assertFalse($this->inUse(['check' => 'user-details.login-id', 'value' => 'u-10', 'excludeId' => 'u-10']));
    }

    #[RunInSeparateProcess]
    public function testOnlyASignedInSameOriginRequestWithTheCsrfTokenGetsIn(): void
    {
        $this->start();
        $body = ['check' => 'vl-sample-type.sample-name', 'value' => 'plasma'];

        $_SESSION = [];
        self::assertSame(401, $this->post($body)['code']);

        self::signIn([], 1);
        self::assertSame(403, $this->post($body, ['Origin' => 'http://evil.example'])['code']);
        self::assertSame(403, $this->post($body, ['Origin' => '', 'Referer' => ''])['code']);
        self::assertSame(403, $this->post($body, ['X-CSRF-Token' => ''])['code']);
        self::assertSame(403, $this->post($body, ['X-CSRF-Token' => 'wrong'])['code']);
        self::assertSame(200, $this->post($body)['code']);
    }

    #[RunInSeparateProcess]
    public function testNothingElseUnderInternalReachesAPage(): void
    {
        $this->start();
        self::signIn([], 1);

        self::assertSame(404, $this->post([], [], '/internal/value-in-use', 'GET')['code']);
        self::assertSame(404, $this->post([], [], '/internal/anything.php')['code']);
        self::assertSame(404, $this->post([], [], '/internal')['code']);
    }
}
