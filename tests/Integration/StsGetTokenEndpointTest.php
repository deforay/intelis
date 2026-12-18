<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\ErrorHandlers\ErrorResponseGenerator;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\STS\MetadataTokenGate;
use App\Services\STS\TokensService;
use App\Utilities\LoggerUtility;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A lab renewing its STS token (remote/v2/get-token.php), driven the way the
 * app runs it. A lab proves who it is with the token it holds, expired or not,
 * and gets a fresh one. After that the old token no longer syncs.
 *
 * One drive per test: the handler uses require_once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsGetTokenEndpointTest extends TestCase
{
    private const LAB = 11;

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(string $token, string $expiry): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $database = TestRun::database('intelis_sts_get_token_endpoint_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'sts' => ['api_key' => 'test-sts-key']]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details', 'track_api_requests',
            'roles', 'user_details',
        ]);
        $this->booted = true;
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'sts-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Lab Eleven', 'facility_type' => 2, 'status' => 'active',
            'sts_token' => $token, 'sts_token_expiry' => $expiry,
        ]);
    }

    /** @return array{0: int, 1: mixed} status and decoded body */
    private static function drive(int $labId, array $headers): array
    {
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = '/remote/v2/get-token.php';
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/remote/v2/get-token.php')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode(['labId' => $labId])));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $response = $handler->handle($request);
        } catch (SystemException $e) {
            return [(int) $e->getCode(), null];
        }
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[RunInSeparateProcess]
    public function testALabWithAnExpiredTokenRenewsItAndTheOldOneStopsWorking(): void
    {
        $this->boot('old-token', '2026-01-01 00:00:00');

        // The lab proves who it is with the expired token it holds.
        [$status, $body] = self::drive(self::LAB, ['X-STS-Token' => 'old-token']);

        self::assertSame(200, $status);
        self::assertSame('success', $body['status']);
        self::assertNotSame('old-token', $body['token'], 'step 1: the lab gets a new token');
        $tokens = ContainerRegistry::get(TokensService::class);
        self::assertTrue($tokens->validateToken($body['token'], self::LAB), 'step 2: it syncs with the new token');
        self::assertFalse($tokens->validateToken('old-token', self::LAB), 'step 3: the old token is refused');
        self::assertTrue($tokens->validateToken($body['token'], self::LAB), 'step 4: that refusal left the new one');
    }

    /** @return iterable<string, array{string}> */
    public static function tokensThatAreNotThisLabs(): iterable
    {
        yield "another lab's valid token" => ['lab-8-token'];
        yield 'a made-up token' => ['made-up-token'];
    }

    #[DataProvider('tokensThatAreNotThisLabs')]
    #[RunInSeparateProcess]
    public function testALabCannotRenewWithAnotherLabsOrAMadeUpToken(string $presented): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        // Lab 8 sorts before lab 11, so a token check that ignored the lab would
        // read lab 8's row first and accept lab 8's token.
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 8, 'facility_name' => 'Lab Eight', 'facility_type' => 2, 'status' => 'active',
            'sts_token' => 'lab-8-token', 'sts_token_expiry' => '2099-01-01 00:00:00',
        ]);
        self::assertTrue(
            ContainerRegistry::get(TokensService::class)->validateToken('lab-8-token', 8),
            "lab 8's token is a real, valid token for lab 8"
        );

        [$status, $body] = self::drive(self::LAB, ['X-STS-Token' => $presented]);

        // 401: without this lab's token or the API key, nothing is handed out.
        self::assertSame(401, $status);
        self::assertNotSame('success', $body['status'] ?? null);
        $stored = LegacyAppHarness::db()
            ->rawQueryOne('SELECT sts_token FROM facility_details WHERE facility_id = ?', [self::LAB]);
        self::assertSame('lab-11-token', $stored['sts_token'], 'the stored token is untouched');
    }

    private static function storedToken(): ?string
    {
        return LegacyAppHarness::db()
            ->rawQueryOne('SELECT sts_token FROM facility_details WHERE facility_id = ?', [self::LAB])['sts_token'];
    }

    #[RunInSeparateProcess]
    public function testALabThatSendsNoTokenYetStillGetsOneWithTheApiKey(): void
    {
        // Older labs: nothing changes for them.
        $this->boot('lab-11-token', '2099-01-01 00:00:00');

        [$status, $body] = self::drive(self::LAB, ['X-API-Key' => 'test-sts-key']);

        self::assertSame(200, $status);
        self::assertSame('lab-11-token', $body['token']);
    }

    #[RunInSeparateProcess]
    public function testALabThatSendsItsTokenStillGetsOneWithTheApiKey(): void
    {
        // Sending its token for the lab's settings does not connect a lab: only
        // showing it here does (see the connected-lab tests below).
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        ContainerRegistry::get(MetadataTokenGate::class)->recordToken(self::LAB);

        [$status, $body] = self::drive(self::LAB, ['X-API-Key' => 'test-sts-key']);

        self::assertSame(200, $status);
        self::assertSame('lab-11-token', $body['token']);
    }

    #[RunInSeparateProcess]
    public function testALabThatSendsItsTokenStillRenewsWithIt(): void
    {
        $this->boot('lab-11-token', '2026-01-01 00:00:00');
        ContainerRegistry::get(MetadataTokenGate::class)->recordToken(self::LAB);

        [$status, $body] = self::drive(self::LAB, ['X-STS-Token' => 'lab-11-token', 'X-API-Key' => 'test-sts-key']);

        self::assertSame(200, $status);
        self::assertNotSame('lab-11-token', $body['token'], 'the expired token is renewed');
        self::assertSame($body['token'], self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testALabWhoseRenewedTokenNeverReachedItRenewsWithTheOneBefore(): void
    {
        $this->boot('old-token', '2026-01-01 00:00:00');
        ContainerRegistry::get(MetadataTokenGate::class)->recordToken(self::LAB);
        // Another sync request found the token expired and replaced it. That
        // request's answer did not carry the new token to the lab.
        $tokens = ContainerRegistry::get(TokensService::class);
        self::assertFalse($tokens->validateToken('old-token', self::LAB));
        $renewed = self::storedToken();
        self::assertNotSame('old-token', $renewed);

        [$status, $body] = self::drive(self::LAB, ['X-STS-Token' => 'old-token']);

        self::assertSame(200, $status);
        self::assertSame($renewed, $body['token'], 'the lab gets the token that replaced its own');
    }

    #[RunInSeparateProcess]
    public function testOnlyTheTokenJustBeforeTheCurrentOneRenews(): void
    {
        $this->boot('first-token', '2026-01-01 00:00:00');
        ContainerRegistry::get(MetadataTokenGate::class)->recordToken(self::LAB);
        $tokens = ContainerRegistry::get(TokensService::class);
        $tokens->createToken(self::LAB);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET sts_token_expiry = '2026-01-01 00:00:00' WHERE facility_id = ?",
            [self::LAB]
        );
        $tokens->createToken(self::LAB);

        [$status] = self::drive(self::LAB, ['X-STS-Token' => 'first-token']);

        self::assertSame(401, $status);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownLabGetsAnErrorNotAnEmptyToken(): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');

        [$status, $body] = self::drive(99, ['X-API-Key' => 'test-sts-key']);

        // 404, not 401: the key was accepted, and the lab is what is missing.
        self::assertSame(404, $status);
        self::assertNotSame('success', $body['status'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testShowingItsTokenConnectsTheLab(): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        $tokens = ContainerRegistry::get(TokensService::class);
        self::assertFalse($tokens->isConnected(self::LAB));

        [$status] = self::drive(self::LAB, ['X-STS-Token' => 'lab-11-token', 'X-API-Key' => 'test-sts-key']);

        self::assertSame(200, $status);
        self::assertTrue($tokens->isConnected(self::LAB));
    }

    #[RunInSeparateProcess]
    public function testAConnectedLabGetsNoTokenForTheApiKey(): void
    {
        // Anyone who knows the STS address can work out the API key.
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        $tokens = ContainerRegistry::get(TokensService::class);
        $tokens->recordTokenShown(self::LAB);

        [$status, $body] = self::drive(self::LAB, ['X-API-Key' => 'test-sts-key']);

        self::assertSame(403, $status);
        self::assertNotSame('success', $body['status'] ?? null);
        self::assertSame('lab-11-token', self::storedToken(), 'the stored token is untouched');
        self::assertSame([self::LAB], array_column($tokens->labsNeedingSetupKey(), 'facility_id'));
    }

    #[RunInSeparateProcess]
    public function testARequestWithoutTheApiKeyListsNoLabAsNeedingAKey(): void
    {
        // Anyone can send a request. Only one with the key every LIS sends counts.
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        $tokens = ContainerRegistry::get(TokensService::class);
        $tokens->recordTokenShown(self::LAB);

        [$status] = self::drive(self::LAB, ['X-STS-Token' => 'not-this-labs']);

        self::assertSame(403, $status);
        self::assertSame([], $tokens->labsNeedingSetupKey());
    }

    #[RunInSeparateProcess]
    public function testAConnectedLabWithAWrongTokenGetsNoTokenForTheApiKey(): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        ContainerRegistry::get(TokensService::class)->recordTokenShown(self::LAB);

        [$status] = self::drive(self::LAB, ['X-STS-Token' => 'not-this-labs', 'X-API-Key' => 'test-sts-key']);

        self::assertSame(403, $status);
        self::assertSame('lab-11-token', self::storedToken());
    }

    #[RunInSeparateProcess]
    public function testAConnectedLabStillRenewsWithItsOwnToken(): void
    {
        $this->boot('lab-11-token', '2026-01-01 00:00:00');
        $tokens = ContainerRegistry::get(TokensService::class);
        $tokens->recordTokenShown(self::LAB);
        $tokens->recordRefusal(self::LAB);

        [$status, $body] = self::drive(self::LAB, ['X-STS-Token' => 'lab-11-token']);

        self::assertSame(200, $status);
        self::assertNotSame('lab-11-token', $body['token']);
        self::assertSame([], $tokens->labsNeedingSetupKey(), 'showing its token clears the refusal');
    }

    /**
     * Drives the page and sends its failure through the error handler, as on a
     * lab's own server, where the answer shows no exception message.
     *
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>, 2: TestHandler} status, answer, what was logged
     */
    private static function refusedAnswer(array $headers, int $labId = self::LAB): array
    {
        if (!defined('APPLICATION_ENV')) {
            define('APPLICATION_ENV', 'production');
        }
        $logs = new TestHandler();
        LoggerUtility::getLogger()->pushHandler($logs);
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = '/remote/v2/get-token.php';
        $page = (new ServerRequestFactory())
            ->createServerRequest('POST', '/remote/v2/get-token.php')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(json_encode(['labId' => $labId])));
        foreach ($headers as $name => $value) {
            $page = $page->withHeader($name, $value);
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($page);
            self::fail('the lab is refused');
        } catch (SystemException $e) {
            self::assertSame([], $logs->getRecords(), 'the page leaves the logging to the error handler');
            $response = (new ErrorResponseGenerator(false))($e, $page);
        }

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true), $logs];
    }

    #[RunInSeparateProcess]
    public function testARefusedLabIsToldWhyAndLoggedOnceAsAWarningWithItsLab(): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');

        [$status, $answer, $logs] = self::refusedAnswer(['X-STS-Token' => 'made-up-token']);

        self::assertSame(401, $status);
        self::assertStringContainsString('Invalid API Key', $answer['error']['message'], 'the lab sees what to fix');
        $records = $logs->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Warning, $records[0]->level);
        self::assertSame(self::LAB, $records[0]->context['requested_lab']);
        self::assertSame($answer['error']['error_id'], $records[0]->context['error_id']);
    }

    #[RunInSeparateProcess]
    public function testARefusalThatNamesTheLabsStateIsLoggedButNotShown(): void
    {
        // Anyone who knows the STS address can work out the API key, so the
        // answer must not tell them which labs are connected.
        $this->boot('lab-11-token', '2099-01-01 00:00:00');
        ContainerRegistry::get(TokensService::class)->recordTokenShown(self::LAB);

        [$status, $answer, $logs] = self::refusedAnswer(['X-API-Key' => 'test-sts-key']);

        self::assertSame(403, $status, 'the LIS reads the code as "ask for a setup key"');
        self::assertStringNotContainsString('connected', $answer['error']['message']);
        self::assertStringNotContainsString((string) self::LAB, $answer['error']['message']);
        self::assertStringContainsString('connected', $logs->getRecords()[0]->message, 'the log keeps the reason');
    }

    #[RunInSeparateProcess]
    public function testAnUnknownLabIsToldSoWithoutItsIdComingBack(): void
    {
        $this->boot('lab-11-token', '2099-01-01 00:00:00');

        [$status, $answer, $logs] = self::refusedAnswer(['X-API-Key' => 'test-sts-key'], 98765);

        self::assertSame(404, $status);
        self::assertStringContainsString('No lab with this ID', $answer['error']['message']);
        self::assertStringNotContainsString('98765', $answer['error']['message'], 'the caller\'s ID is not repeated');
        self::assertSame(98765, $logs->getRecords()[0]->context['requested_lab'], 'the log keeps it');
    }
}
