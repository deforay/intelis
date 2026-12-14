<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\CryptoUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS escrow of lab backup keys (remote/v2/backup-key-recovery.php and
 * backup-key-release.php).
 *
 * A lab stores each version of its key. The STS hands a key back only for a
 * recovery token an admin approved for that row, and only once. Every test
 * keeps rows of other labs and versions beside the one it addresses, which a
 * post must leave as they were.
 *
 * LegacyRequestHandler requires a page with require_once, so every test runs in
 * its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BackupKeyEscrowTest extends TestCase
{
    private const TOKEN = 'lab-one-sts-token';
    private const RECOVERY_TOKEN = 'ABCD2345EFGH6789';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $_SERVER['HTTP_HOST'] ??= 'localhost';
        $_SERVER['REQUEST_URI'] ??= '/remote/v2/backup-key-recovery.php';

        $db = LegacyAppHarness::boot(TestRun::database('intelis_backup_key_escrow_test'), [
            'system_config', 'global_config', 'facility_details', 'roles', 'user_details', 's_lis_backup_key_recovery',
            'track_api_requests', 's_vlsm_instance',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'sts']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([1 => self::TOKEN, 2 => 'lab-two-sts-token'] as $labId => $token) {
            $db->insert('facility_details', [
                'facility_id' => $labId, 'facility_name' => "Lab $labId", 'facility_type' => 2, 'status' => 'active',
                'sts_token' => $token, 'sts_token_expiry' => date('Y-m-d H:i:s', strtotime('+30 days')),
            ]);
        }
        CryptoUtility::setKey(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * An escrowed key, as the recovery page stores it.
     *
     * @param array<string, mixed> $extra
     */
    private static function escrow(int $id, int $labId, int $version, string $key, array $extra = []): void
    {
        LegacyAppHarness::db()->insert('s_lis_backup_key_recovery', $extra + [
            'id' => $id, 'facility_id' => $labId, 'key_version' => $version,
            'encrypted_key' => CryptoUtility::encrypt($key), 'fingerprint' => hash('sha256', $key),
            'release_status' => 'stored', 'saved_at' => '2026-12-01 10:00:00',
        ]);
    }

    /** An approval of the recovery token for a row, as the admin command makes it. */
    private static function approval(string $token, string $expires = '+1 hour'): array
    {
        return [
            'release_status' => 'release_approved',
            'release_token_hash' => hash('sha256', $token),
            'release_token_expires' => date('Y-m-d H:i:s', strtotime($expires)),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private static function rows(): array
    {
        $rows = [];
        foreach (LegacyAppHarness::db()->rawQuery('SELECT * FROM s_lis_backup_key_recovery ORDER BY id') as $row) {
            $rows[(int) $row['id']] = $row;
        }
        return $rows;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function call(string $path, array $body, ?string $token = null): array
    {
        $_SERVER['REQUEST_URI'] = $path;
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
        if ($token !== null) {
            $request = $request->withHeader('Authorization', "Bearer $token");
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function store(string $key, int $version): array
    {
        return self::call('/remote/v2/backup-key-recovery.php', [
            'labId' => 1, 'backupKey' => $key, 'fingerprint' => hash('sha256', $key), 'keyVersion' => $version,
        ], self::TOKEN);
    }

    /** @return array<string, mixed> */
    private static function release(string $token): array
    {
        return self::call('/remote/v2/backup-key-release.php', ['recoveryToken' => $token]);
    }

    /**
     * A lab storing its key again replaces that version only. Another version,
     * and another lab's key of the same version, stay as they were.
     */
    #[RunInSeparateProcess]
    public function testStoringAKeyReplacesOnlyThatLabsVersion(): void
    {
        self::escrow(1, 2, 2, 'lab-two-key-version-two');
        self::escrow(2, 1, 1, 'lab-one-key-version-one');
        self::escrow(3, 1, 2, 'lab-one-key-version-two');
        $before = self::rows();

        $response = self::store('lab-one-key-version-two-new', 2);

        self::assertSame('success', $response['status'], (string) json_encode($response));
        $after = self::rows();
        self::assertCount(3, $after);
        self::assertSame(hash('sha256', 'lab-one-key-version-two-new'), $after[3]['fingerprint']);
        self::assertSame($before[1], $after[1]);
        self::assertSame($before[2], $after[2]);
    }

    #[RunInSeparateProcess]
    public function testANewVersionIsStoredBesideTheOthers(): void
    {
        self::escrow(1, 2, 3, 'lab-two-key-version-three');
        self::escrow(2, 1, 1, 'lab-one-key-version-one');
        $before = self::rows();

        self::assertSame('success', self::store('lab-one-key-version-three', 3)['status']);

        $after = self::rows();
        self::assertCount(3, $after);
        self::assertSame($before[1], $after[1]);
        self::assertSame($before[2], $after[2]);
    }

    /**
     * The approved token releases its own row's key and is spent: its hash is
     * gone, so it finds nothing again. Every other row stays as it was.
     */
    #[RunInSeparateProcess]
    public function testATokenReleasesOnlyItsOwnKeyAndOnlyOnce(): void
    {
        self::escrow(1, 2, 1, 'lab-two-key', self::approval('ZZZZ9999YYYY8888'));
        self::escrow(2, 1, 1, 'lab-one-key', self::approval(self::RECOVERY_TOKEN));
        $other = self::rows()[1];

        $response = self::release(self::RECOVERY_TOKEN);

        self::assertSame('success', $response['status'], (string) json_encode($response));
        self::assertSame('lab-one-key', $response['key']);
        $after = self::rows();
        self::assertSame('released', $after[2]['release_status']);
        self::assertNull($after[2]['release_token_hash']);
        self::assertSame($other, $after[1]);
    }

    /** A token no admin approved finds nothing, though another lab's key waits. */
    #[RunInSeparateProcess]
    public function testATokenThatMatchesNoApprovalReleasesNothing(): void
    {
        self::escrow(1, 2, 1, 'lab-two-key', self::approval('ZZZZ9999YYYY8888'));
        $before = self::rows();

        $response = self::release(self::RECOVERY_TOKEN);

        self::assertSame('error', $response['status']);
        self::assertArrayNotHasKey('key', $response);
        self::assertSame($before, self::rows());
    }

    /**
     * A row whose release is not approved keeps its key, even when a token
     * hash and an expiry in the future are still stored on it.
     */
    #[RunInSeparateProcess]
    public function testATokenOnARowNotApprovedReleasesNothing(): void
    {
        // Everything an approval writes except the status: the status alone stops it.
        $approval = ['release_status' => 'stored'] + self::approval(self::RECOVERY_TOKEN);
        self::escrow(1, 1, 1, 'lab-one-key', $approval);
        $before = self::rows();

        $response = self::release(self::RECOVERY_TOKEN);

        self::assertSame('error', $response['status']);
        self::assertArrayNotHasKey('key', $response);
        self::assertSame($before, self::rows());
    }
}
