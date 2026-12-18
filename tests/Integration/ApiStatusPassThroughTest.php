<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\ApiAuthMiddleware;
use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * An API answer goes out with the status its page set. Every answer used to be
 * sent as 200, errors too, so a client could tell a failure only from the body.
 *
 * A renewed token goes only into a successful answer: clients read it from
 * there, and one put into an error was lost.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiStatusPassThroughTest extends TestCase
{
    private const DATABASE = 'intelis_api_status_pass_through_test';

    /** How often a test's answer body was read. */
    public static int $reads = 0;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config',
        ]);
        $db->insert('roles', [
            'role_id' => 1, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        // Due for renewal on its next successful call.
        $db->insert('user_details', [
            'user_id' => 'user-1', 'user_name' => 'API User', 'login_id' => 'api', 'status' => 'active',
            'role_id' => 1, 'api_token' => 'old-token',
            'api_token_generated_datetime' => date('Y-m-d H:i:s', time() - 40 * 86400),
        ]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param int|false $pageSet what http_response_code() gives after the page ran
     */
    private static function call(
        int|false $pageSet,
        int $handlerStatus = 200,
        string $token = 'old-token',
        string $body = '{"status":"success","data":[]}'
    ): ResponseInterface {
        $middleware = new ApiAuthMiddleware(
            ContainerRegistry::get(UsersService::class),
            static fn (): int|false => $pageSet
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'https://lab.example/api/v1.1/vl/save-request.php')
            ->withHeader('Authorization', "Bearer $token");
        $handler = new class ($handlerStatus, $body) implements RequestHandlerInterface {
            public function __construct(private readonly int $status, private readonly string $body)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response($this->status);
                $response->getBody()->write($this->body);
                return $response;
            }
        };
        return $middleware->process($request, $handler);
    }

    private static function storedToken(): string
    {
        return (string) LegacyAppHarness::db()->rawQueryValue(
            "SELECT api_token FROM user_details WHERE user_id = 'user-1' LIMIT 1"
        );
    }

    /** @return iterable<string, array{0: int|false, 1: int}> */
    public static function pageStatuses(): iterable
    {
        yield 'a server error' => [500, 500];
        yield 'a bad request' => [400, 400];
        yield 'not allowed' => [403, 403];
        yield 'not found' => [404, 404];
    }

    #[RunInSeparateProcess]
    #[DataProvider('pageStatuses')]
    public function testAnErrorGoesOutAsTheErrorItIs(int|false $pageSet, int $sent): void
    {
        $response = self::call($pageSet, 200, 'old-token', '{"status":"failed","message":"Could not save"}');

        self::assertSame($sent, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertArrayNotHasKey('token', $body, 'A new token in an error is lost');
        self::assertSame('old-token', self::storedToken(), 'Not renewed on an error');
    }

    /** @return iterable<string, array{0: int|false}> */
    public static function successes(): iterable
    {
        yield 'the page set nothing' => [false];
        yield 'the page set 200' => [200];
        yield 'the page set 201' => [201];
        yield 'not a status' => [0];
        yield 'past the last status' => [700];
    }

    #[RunInSeparateProcess]
    #[DataProvider('successes')]
    public function testASuccessCarriesTheRenewedToken(int|false $pageSet): void
    {
        $response = self::call($pageSet);

        self::assertSame($pageSet === 201 ? 201 : 200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame(self::storedToken(), $body['token']);
        self::assertNotSame('old-token', $body['token']);
        self::assertTrue($body['token_updated']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function failuresSentAs200(): iterable
    {
        yield 'failed' => ['{"status":"failed","message":"Could not save"}'];
        // generate-manifest.php spells it so.
        yield 'Failed' => ['{"status":"Failed","message":"No samples"}'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('failuresSentAs200')]
    public function testAFailureSentAs200RenewsNothing(string $body): void
    {
        // Older pages still answer 200 with the failure in the body.
        $response = self::call(false, 200, 'old-token', $body);

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('token', json_decode((string) $response->getBody(), true));
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAStatusThatIsNotTextIsNoFailure(): void
    {
        self::call(false, 200, 'old-token', '{"status":["failed"]}');

        self::assertNotSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAnAnswerThatIsNotJsonIsStillRenewed(): void
    {
        self::call(false, 200, 'old-token', 'plain text');

        self::assertNotSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testARenewalThatFailsLeavesTheAnswerAlone(): void
    {
        // The page's work is done when the renewal fails to write.
        LegacyAppHarness::db()->mysqli()->query(
            "CREATE TRIGGER refuse_user_updates BEFORE UPDATE ON user_details FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'locked'"
        );

        $response = self::call(false);

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('success', $body['status']);
        self::assertArrayNotHasKey('token', $body);
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testTheAnswerIsNotReadWhenTheTokenNeedsNothing(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_token_generated_datetime = ? WHERE user_id = 'user-1'",
            [date('Y-m-d H:i:s')]
        );
        $middleware = new ApiAuthMiddleware(
            ContainerRegistry::get(UsersService::class),
            static fn (): int|false => false
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'https://lab.example/api/v1.1/vl/fetch-results.php')
            ->withHeader('Authorization', 'Bearer old-token');
        // An answer of tens of megabytes: reading it again costs as much memory.
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $body = new class (fopen('php://temp', 'r+')) extends Stream {
                    public function __toString(): string
                    {
                        ApiStatusPassThroughTest::$reads++;
                        return parent::__toString();
                    }

                    public function getContents(): string
                    {
                        ApiStatusPassThroughTest::$reads++;
                        return parent::getContents();
                    }
                };
                return (new Response(200))->withBody($body);
            }
        };

        self::assertSame(200, $middleware->process($request, $handler)->getStatusCode());
        self::assertSame(0, self::$reads, 'The answer was read');
    }

    #[RunInSeparateProcess]
    public function testAStatusTheHandlerChoseIsKept(): void
    {
        // A redirect, or a handler that builds its own status, is not the page's.
        self::assertSame(302, self::call(500, 302)->getStatusCode());
        self::assertSame('old-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAnUnknownTokenIsStillRefused(): void
    {
        self::assertSame(401, self::call(false, 200, 'no-such-token')->getStatusCode());
    }

    #[RunInSeparateProcess]
    public function testAClientThatFailsFirstIsRenewedOnItsNextSuccess(): void
    {
        self::assertSame(500, self::call(500)->getStatusCode());
        $body = json_decode((string) self::call(false)->getBody(), true);

        self::assertTrue($body['token_updated']);
        self::assertSame(self::storedToken(), $body['token']);
    }
}
