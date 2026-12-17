<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\App\AppAuthMiddleware;
use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A new lab's setup page downloads the STS metadata before anyone can sign in.
 * The download is open without a session only until the first administrator
 * exists, as the setup page itself decides it, and closed if the database
 * cannot say.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AppAuthSetupGateTest extends TestCase
{
    private const DATABASE = 'intelis_app_auth_setup_gate_test';

    private DatabaseService $db;

    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['roles', 'user_details']);
        foreach ([1 => 'admin', 2 => 'lab'] as $roleId => $code) {
            $this->db->insert('roles', [
                'role_id' => $roleId, 'role_name' => $code, 'role_code' => $code, 'status' => 'active',
            ]);
        }
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    private static function downloadReached(string $path = '/tasks/remote/sts-metadata-receiver.php'): bool
    {
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest');

        (new AppAuthMiddleware(cli: false))->process($request, $handler);

        return $handler->reached;
    }

    public function testOpenWhileNoAdministratorExists(): void
    {
        $this->db->insert('user_details', ['user_id' => 'tester', 'user_name' => 'Tester', 'role_id' => 2]);

        $this->assertTrue(self::downloadReached());
    }

    public function testClosedOnceAnAdministratorExists(): void
    {
        $this->db->insert('user_details', ['user_id' => 'admin', 'user_name' => 'Admin', 'role_id' => 1]);

        $this->assertFalse(self::downloadReached());
        $this->assertFalse(self::downloadReached('/setup/check-sts-url.php'));
    }

    public function testTheStsUrlCheckIsOpenWhileNoAdministratorExists(): void
    {
        $this->assertTrue(self::downloadReached('/setup/check-sts-url.php'));
    }

    public function testClosedWhenTheDatabaseCannotSay(): void
    {
        $this->db->rawQuery('DROP TABLE user_details');

        $this->assertFalse(self::downloadReached());
    }
}
