<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\STS\SetupKeyService;
use App\Services\STS\TokensService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A LIS connecting with a setup key (remote/v2/connect.php), driven the way
 * the app runs it. The key names the lab, and the answer is the lab's id,
 * name and a new token. A refused key is a 401, never a 404: the LIS reads
 * 404 as an STS that does not know setup keys.
 *
 * One drive per test: the handler uses require_once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsConnectEndpointTest extends TestCase
{
    private const LAB = 11;

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(string $status = 'active', string $instanceType = 'remoteuser'): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $database = TestRun::database('intelis_sts_connect_endpoint_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'sts' => ['api_key' => 'test-sts-key']]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details', 'track_api_requests',
            'roles', 'user_details', 'sts_setup_keys', 'activity_log',
        ]);
        $this->booted = true;
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'sts-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => $instanceType,
        ]);
        $db->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Lab Eleven', 'facility_type' => 2, 'status' => $status,
            'sts_token' => 'old-token', 'sts_token_expiry' => '2099-01-01 00:00:00',
        ]);
    }

    /** @return array{0: int, 1: mixed} status and decoded body */
    private static function drive(string $setupKey): array
    {
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = '/remote/v2/connect.php';
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/remote/v2/connect.php')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode(['setupKey' => $setupKey])));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $response = $handler->handle($request);
        } catch (SystemException $e) {
            return [(int) $e->getCode(), null];
        }
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private static function storedToken(): string
    {
        return (string) LegacyAppHarness::db()
            ->rawQueryOne('SELECT sts_token FROM facility_details WHERE facility_id = ?', [self::LAB])['sts_token'];
    }

    #[RunInSeparateProcess]
    public function testAKeyConnectsItsLabWithANewToken(): void
    {
        $this->boot();
        $key = ContainerRegistry::get(SetupKeyService::class)->create(self::LAB, 'user:admin');

        [$status, $body] = self::drive(str_replace('-', ' ', $key));

        self::assertSame(200, $status);
        self::assertSame('success', $body['status']);
        self::assertSame(self::LAB, $body['labId']);
        self::assertSame('Lab Eleven', $body['labName']);
        self::assertNotSame('old-token', $body['token']);
        self::assertSame($body['token'], self::storedToken());

        $tokens = ContainerRegistry::get(TokensService::class);
        self::assertTrue($tokens->isConnected(self::LAB));
        self::assertFalse($tokens->tokenHeldByFacility('old-token', self::LAB), 'the old machine is cut off');
        self::assertNull(ContainerRegistry::get(SetupKeyService::class)->redeem($key), 'the key is used up');

        $tracked = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM track_api_requests');
        self::assertStringNotContainsString($body['token'], json_encode($tracked));
    }

    #[RunInSeparateProcess]
    public function testAWrongKeyIsRefusedWith401(): void
    {
        $this->boot();
        ContainerRegistry::get(SetupKeyService::class)->create(self::LAB, 'user:admin');

        [$status] = self::drive('0000-0000-0000-0000');

        self::assertSame(401, $status);
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testNoKeyIsRefusedWith401(): void
    {
        // The LIS asks with no key to learn whether this STS takes setup keys.
        $this->boot();

        [$status] = self::drive('');

        self::assertSame(401, $status);
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAUsedKeyIsRefusedWith401(): void
    {
        $this->boot();
        $keys = ContainerRegistry::get(SetupKeyService::class);
        $key = $keys->create(self::LAB, 'user:admin');
        $keys->redeem($key);

        [$status] = self::drive($key);

        self::assertSame(401, $status);
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAKeyForALabNoLongerActiveIsRefused(): void
    {
        $this->boot('inactive');
        $key = ContainerRegistry::get(SetupKeyService::class)->create(self::LAB, 'user:admin');

        [$status] = self::drive($key);

        self::assertSame(401, $status);
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testALisAnswers404(): void
    {
        // Only an STS hands out tokens. On a LIS this page is as good as absent.
        $this->boot('active', 'vluser');
        $key = ContainerRegistry::get(SetupKeyService::class)->create(self::LAB, 'user:admin');

        [$status] = self::drive($key);

        self::assertSame(404, $status);
        self::assertSame('old-token', self::storedToken());
    }
}
