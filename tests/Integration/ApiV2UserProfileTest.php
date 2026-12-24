<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\Api\V2\SaveUserProfileHandler;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * POST /api/v2/user/profile: the strict replacement for the v1.1 profile push.
 * A lab authenticates with its STS token and labId, a user with an API token,
 * and nothing else gets in. A pushed profile can never grant access: login id,
 * role and password are ignored, an existing user keeps its status, a new one
 * arrives inactive.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiV2UserProfileTest extends TestCase
{
    private const DATABASE = 'intelis_api_v2_profile_test';

    private const LAB_TOKEN = 'sts_lab-token-for-facility-7';

    private const USER_TOKEN = 'api-user-token';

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
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads');
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
        ]);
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
        $db->insert('facility_details', [
            'facility_id' => 7,
            'facility_name' => 'Lab Seven',
            'status' => 'active',
            'sts_token' => self::LAB_TOKEN,
            'sts_token_expiry' => date('Y-m-d H:i:s', strtotime('+30 days')),
        ]);
        $db->insert('facility_details', ['facility_id' => 8, 'facility_name' => 'Lab Eight', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => 'lab8-user',
            'user_name' => 'Eight Person',
            'login_id' => 'eight',
            'email' => 'eight@example.org',
            'phone_number' => '888',
            'status' => 'active',
            'role_id' => 1,
            'testing_lab_id' => 8,
        ]);
        $db->insert('user_details', [
            'user_id' => 'api-user',
            'user_name' => 'API User',
            'login_id' => 'api',
            'api_token' => self::USER_TOKEN,
            'status' => 'active',
            'role_id' => 1,
        ]);
        // Pushed before labs were stamped: no testing_lab_id yet.
        $db->insert('user_details', [
            'user_id' => 'existing-1',
            'user_name' => 'Old Name',
            'login_id' => 'old',
            'email' => 'old@example.org',
            'phone_number' => '111',
            'status' => 'active',
            'role_id' => 1,
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{code: int, payload: array<string, mixed>}
     */
    private function post(?string $bearer, array $body): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v2/user/profile')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        if ($bearer !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $bearer);
        }

        $response = ContainerRegistry::get(SaveUserProfileHandler::class)($request);

        return [
            'code' => $response->getStatusCode(),
            'payload' => json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    /** @return array<string, mixed> */
    private static function user(string $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM user_details WHERE user_id = ?', [$id]) ?? [];
    }

    #[RunInSeparateProcess]
    public function testLabTokenWithLabIdCreatesAnInactiveUserWithoutCredentials(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => [
                'userId' => 'new-1',
                'userName' => 'New Person',
                'email' => 'new@example.org',
                'phoneNo' => '123',
                'loginId' => 'sneaky',
                'password' => 'sneaky',
                'role' => 1,
                'status' => 'active',
            ],
        ]);

        self::assertSame(200, $code, json_encode($payload));
        self::assertSame('success', $payload['status']);
        self::assertSame(['userId' => 'new-1', 'action' => 'created', 'caller' => 'lab'], $payload['data']);

        $row = self::user('new-1');
        self::assertSame('New Person', $row['user_name']);
        self::assertSame('inactive', $row['status']);
        self::assertNull($row['login_id']);
        self::assertNull($row['password']);
        self::assertNull($row['role_id']);
        self::assertSame(7, (int) $row['testing_lab_id']);
    }

    #[RunInSeparateProcess]
    public function testLabTokenUpdatesAnExistingUserByEmailAndKeepsItsStatus(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => ['userName' => 'Renamed', 'email' => 'old@example.org', 'status' => 'inactive'],
        ]);

        self::assertSame(200, $code, json_encode($payload));
        self::assertSame('updated', $payload['data']['action']);
        $row = self::user('existing-1');
        self::assertSame('Renamed', $row['user_name']);
        self::assertSame('active', $row['status']);
        self::assertSame('old', $row['login_id']);
        // Omitted fields stay; an unstamped user is adopted by the pushing lab.
        self::assertSame('111', $row['phone_number']);
        self::assertSame(7, (int) $row['testing_lab_id']);
    }

    /** A 1x1 PNG. The file is written only after the row is saved and recorded on it. */
    #[RunInSeparateProcess]
    public function testSignatureIsStoredAndRecordedOnTheUser(): void
    {
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => [
                'userId' => 'signed-1',
                'userName' => 'Signed Person',
                'signature' => ['filename' => 'sig.png', 'content' => $png],
            ],
        ]);

        self::assertSame(200, $code, json_encode($payload));
        $row = self::user('signed-1');
        self::assertSame('usign-signed-1.png', $row['user_signature']);
        self::assertFileExists(UPLOAD_PATH . '/users-signature/' . $row['user_signature']);
        self::assertFileDoesNotExist(UPLOAD_PATH . '/users-signature/usign-signed-1.png.incoming');
    }

    #[RunInSeparateProcess]
    public function testLabCannotTouchAnotherLabsUser(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => ['userId' => 'lab8-user', 'userName' => 'Hijacked', 'email' => 'eight@example.org'],
        ]);

        self::assertSame(403, $code, json_encode($payload));
        self::assertSame('forbidden', $payload['error']['code']);
        self::assertSame('Eight Person', self::user('lab8-user')['user_name']);
    }

    /** An ID made for another lab's user is that lab's, even before the user is here. */
    #[RunInSeparateProcess]
    public function testLabAddsAUserWithAMadeIdOnlyWhenItIsItsOwn(): void
    {
        $uuid = 'cd6cde2c-c2e9-51ef-a9dd-060a9ae6967a';
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'own', 'user_name' => 'Own', 'email' => 'own@example.org', 'testing_lab_id' => 7,
        ]);
        $send = fn(string $id, array $more = []): int => $this->post(self::LAB_TOKEN, [
            'labId' => 7, 'profile' => ['userId' => $id, 'userName' => 'Ann Tester'] + $more,
        ])['code'];

        self::assertSame(403, $send("lab8-$uuid"));
        foreach (["l\u{00E1}b8-$uuid", "lab8-$uuid.", "lab8-$uuid-", "lab8-.$uuid", 'a b', 'a@b.org'] as $malformed) {
            self::assertSame(400, $send($malformed), $malformed);
        }
        self::assertSame(403, $send("lab8-$uuid", ['email' => 'own@example.org']), 'nor with an email it may use');
        self::assertSame('Own', self::user('own')['user_name']);
        self::assertSame([], self::user("lab8-$uuid"));
        self::assertSame(200, $send("lab7-$uuid"));
    }

    /**
     * A facility's contact is the STS's, which sends its name, email and phone to
     * every lab. No lab adds one the STS has no row for, or changes one it has,
     * found by id or by email, even when the contact is the lab's own user.
     */
    #[RunInSeparateProcess]
    public function testLabCannotAddOrChangeAFacilitysContact(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('user_details', [
            'user_id' => 'contact', 'user_name' => 'Contact', 'email' => 'contact@example.org', 'testing_lab_id' => 7,
        ]);
        foreach (['ghost', 'contact'] as $i => $contact) {
            $db->insert('facility_details', [
                'facility_id' => 20 + $i, 'facility_name' => "Clinic $i", 'contact_person' => $contact,
            ]);
        }
        $before = self::user('contact');
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

        foreach (
            [
                'no row' => ['userId' => 'ghost', 'email' => 'ghost@example.org'],
                'by id' => ['userId' => 'contact', 'email' => 'changed@example.org'],
                'by email' => ['email' => 'contact@example.org'],
            ] as $case => $profile
        ) {
            ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
                'labId' => 7,
                'profile' => $profile + [
                    'userName' => 'Hijacked', 'phoneNo' => '999',
                    'signature' => ['filename' => 'sig.png', 'content' => $png],
                ],
            ]);
            self::assertSame(403, $code, $case . ': ' . json_encode($payload));
            self::assertSame('forbidden', $payload['error']['code']);
        }

        self::assertSame([], self::user('ghost'), 'the contact is not added');
        self::assertSame($before, self::user('contact'), 'nor changed');
        self::assertFileDoesNotExist(UPLOAD_PATH . '/users-signature/usign-ghost.png');
        self::assertFileDoesNotExist(UPLOAD_PATH . '/users-signature/usign-contact.png');
    }

    /** A contact with an API token still edits their own profile. */
    #[RunInSeparateProcess]
    public function testAFacilitysContactEditsTheirOwnProfile(): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 20, 'facility_name' => 'Clinic', 'contact_person' => 'api-user',
        ]);

        ['code' => $code, 'payload' => $payload] = $this->post(self::USER_TOKEN, [
            'profile' => ['userName' => 'My New Name'],
        ]);

        self::assertSame(200, $code, json_encode($payload));
        self::assertSame('My New Name', self::user('api-user')['user_name']);
    }

    #[RunInSeparateProcess]
    public function testLabTokenForAnotherLabIsRejected(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 8,
            'profile' => ['userName' => 'X', 'email' => 'x@example.org'],
        ]);

        self::assertSame(401, $code);
        self::assertSame('invalid_credential', $payload['error']['code']);
        $rows = LegacyAppHarness::db()->rawQuery("SELECT * FROM user_details WHERE email = 'x@example.org'");
        self::assertSame([], $rows);
    }

    /** A lab token past its expiry no longer authenticates the lab. */
    #[RunInSeparateProcess]
    public function testAnExpiredLabTokenIsRejected(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET sts_token_expiry = '2020-01-01 00:00:00' WHERE facility_id = 7"
        );

        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => ['userName' => 'X', 'email' => 'x@example.org'],
        ]);

        self::assertSame(401, $code, json_encode($payload));
        self::assertSame('invalid_credential', $payload['error']['code']);
        $rows = LegacyAppHarness::db()->rawQuery("SELECT * FROM user_details WHERE email = 'x@example.org'");
        self::assertSame([], $rows);
    }

    /** A deactivated user's token stops working, even on its own profile. */
    #[RunInSeparateProcess]
    public function testAnInactiveUsersTokenIsRejected(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET status = 'inactive' WHERE user_id = 'api-user'");

        ['code' => $code, 'payload' => $payload] = $this->post(self::USER_TOKEN, [
            'profile' => ['userName' => 'Reactivated Name', 'email' => 'api@example.org'],
        ]);

        self::assertSame(401, $code, json_encode($payload));
        self::assertSame('invalid_credential', $payload['error']['code']);
        self::assertSame('API User', self::user('api-user')['user_name']);
    }

    #[RunInSeparateProcess]
    public function testNoTokenIsRejectedEvenWithTheLegacyKeyField(): void
    {
        ['code' => $code] = $this->post(null, [
            'x-api-key' => 'anything',
            'labId' => 7,
            'profile' => ['userName' => 'X', 'email' => 'x@example.org'],
        ]);

        self::assertSame(401, $code);
    }

    /** A user token edits its own profile only, whatever userId or email the body names. */
    #[RunInSeparateProcess]
    public function testUserTokenEditsItselfOnly(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::USER_TOKEN, [
            'profile' => ['userId' => 'lab8-user', 'userName' => 'My New Name', 'email' => 'eight@example.org'],
        ]);

        self::assertSame(200, $code, json_encode($payload));
        self::assertSame(['userId' => 'api-user', 'action' => 'updated', 'caller' => 'user'], $payload['data']);
        self::assertSame('My New Name', self::user('api-user')['user_name']);
        self::assertSame('Eight Person', self::user('lab8-user')['user_name']);
        self::assertSame([], LegacyAppHarness::db()->rawQuery("SELECT * FROM user_details WHERE user_id = 'new-2'"));
    }

    #[RunInSeparateProcess]
    public function testASavedProfileIsTheFirstUseOfARenewedToken(): void
    {
        // Renewed: a phone may still be on the token before.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_token_previous = 'token-before' WHERE user_id = 'api-user'"
        );

        ['code' => $code] = $this->post(self::USER_TOKEN, [
            'profile' => ['userName' => 'My New Name', 'email' => 'api@example.org'],
        ]);

        self::assertSame(200, $code);
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT api_token_previous_until FROM user_details WHERE user_id = 'api-user'"
        );
        self::assertNotNull($row['api_token_previous_until'], 'The token before had no end set');
    }

    /** A saved profile renews a token that is due and sends the new one, as other API answers do. */
    #[RunInSeparateProcess]
    public function testASavedProfileSendsTheRenewedToken(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        $db->rawQuery(
            "UPDATE user_details SET api_token_generated_datetime = ? WHERE user_id = 'api-user'",
            [date('Y-m-d H:i:s', time() - 40 * 86400)]
        );

        ['code' => $code, 'payload' => $payload] = $this->post(self::USER_TOKEN, [
            'profile' => ['userName' => 'My New Name', 'email' => 'api@example.org'],
        ]);

        self::assertSame(200, $code);
        $stored = self::user('api-user')['api_token'];
        self::assertNotSame(self::USER_TOKEN, $stored, 'Renewed');
        self::assertSame($stored, $payload['token'] ?? null, 'The answer carries the new token');
        self::assertTrue($payload['token_updated'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testMissingNameIsA400WithTheReason(): void
    {
        ['code' => $code, 'payload' => $payload] = $this->post(self::LAB_TOKEN, [
            'labId' => 7,
            'profile' => ['email' => 'x@example.org'],
        ]);

        self::assertSame(400, $code);
        self::assertSame('invalid_request', $payload['error']['code']);
        self::assertStringContainsString('userName', $payload['error']['message']);
    }
}
