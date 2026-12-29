<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\ApiService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\STS\LabConnectService;
use App\Utilities\FileCacheUtility;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A LIS connecting to its STS with a setup key (LabConnectService), against
 * the answers an STS gives. Connected, it holds the lab's id and token. An
 * STS older than setup keys answers 404, and the LIS then falls back to its
 * lab picker. Nothing else saves anything.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabConnectServiceTest extends TestCase
{
    private const DATABASE = 'intelis_lab_connect_test';
    private const KEY = '4821-0937-5562-1048';

    /** @var \ArrayObject<int, array<string, mixed>> */
    private \ArrayObject $sent;

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Testing Lab ID', 'name' => 'sc_testing_lab_id', 'value' => '',
        ]);
        $db->insert('system_config', ['display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => 'vluser']);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param list<Response> $answers */
    private function service(array $answers): LabConnectService
    {
        $api = (new ReflectionClass(ApiService::class))->newInstanceWithoutConstructor();
        $noRetries = ['maxRetries' => 0, 'delayMultiplier' => 0, 'jitterFactor' => 0.0, 'maxRetryDelay' => 0];
        foreach ($noRetries as $name => $value) {
            (new ReflectionProperty(ApiService::class, $name))->setValue($api, $value);
        }
        $client = (new ReflectionMethod(ApiService::class, 'createApiClient'))->invoke($api);
        self::assertInstanceOf(Client::class, $client);
        $stack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $stack->setHandler(new MockHandler($answers));
        $this->sent = new \ArrayObject();
        $stack->push(Middleware::history($this->sent));
        (new ReflectionProperty(ApiService::class, 'client'))->setValue($api, $client);
        $api->setHeaders(['X-Instance-ID' => '', 'X-Requestor-Version' => 'test']);

        return new LabConnectService(
            LegacyAppHarness::db(),
            $api,
            ContainerRegistry::get(FileCacheUtility::class)
        );
    }

    private static function connected(int $labId, string $token, string $labName = 'Lab Eleven'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status' => 'success', 'labId' => $labId, 'labName' => $labName, 'token' => $token,
        ]));
    }

    /** @return array{token: ?string, labId: string} */
    private static function saved(): array
    {
        $db = LegacyAppHarness::db();
        $token = $db->getValue('s_vlsm_instance', 'sts_token');
        $db->whereEq('name', 'sc_testing_lab_id');
        return ['token' => $token, 'labId' => (string) $db->getValue('system_config', 'value')];
    }

    public function testAConnectedLisHoldsTheLabAndItsToken(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'lis-instance', 'sts_token' => 'stale',
            'sts_token_refused_at' => '2026-12-01 00:00:00',
        ]);
        // getSystemConfig() reads through a cache: connecting must not leave it stale.
        $general = ContainerRegistry::get(CommonService::class);
        self::assertSame('', (string) $general->getSystemConfig('sc_testing_lab_id'));

        $result = $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example/', self::KEY);

        self::assertSame(['result' => LabConnectService::CONNECTED, 'labId' => 11, 'labName' => 'Lab Eleven'], $result);
        self::assertSame(['token' => 'sts_new', 'labId' => '11'], self::saved());
        self::assertNull(LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sts_token_refused_at'));
        self::assertSame('11', (string) $general->getSystemConfig('sc_testing_lab_id'));

        $request = $this->sent[0]['request'];
        self::assertSame('https://sts.example/remote/v2/connect.php', (string) $request->getUri());
        self::assertSame(['setupKey' => '4821093755621048'], json_decode((string) $request->getBody(), true));
    }

    /** Else the new STS's address would stay beside the earlier STS's token. */
    public function testAConnectionTheDatabaseDoesNotKeepPutsTheAddressBack(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'old']);
        $service = $this->service([self::connected(11, 'sts_new')]);
        $address = 'old';
        $tokenAtUndo = '';
        $saveAddress = static function () use ($service, &$address, &$tokenAtUndo): callable {
            $undo = $service->changeAddress(static function () use (&$address): void {
                $address = 'new';
            }, static function () use (&$address, &$tokenAtUndo): void {
                $tokenAtUndo = self::tokenOthersSee();
                $address = 'old';
            });
            // The database refuses the new token.
            self::otherConnection()->query("CREATE TRIGGER refuse_new_token BEFORE UPDATE ON s_vlsm_instance
                FOR EACH ROW
                IF NEW.sts_token = 'sts_new' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF");
            return $undo;
        };

        try {
            $service->connect('https://sts.example', self::KEY, $saveAddress);
            $thrown = false;
        } catch (\Throwable) {
            $thrown = true;
        } finally {
            self::otherConnection()->query('DROP TRIGGER IF EXISTS refuse_new_token');
        }
        self::assertTrue($thrown, 'the refused save was noticed');
        self::assertNull($tokenAtUndo, 'the token comes back only after the address');
        self::assertSame('old', $address);
        self::assertSame('old', self::saved()['token']);
    }

    /** The transaction is the first statement after the address changed, so it can find the connection gone. */
    public function testAConnectionLostBeforeTheTokenIsSavedPutsTheAddressBack(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'old']);
        $address = 'old';
        $saveAddress = static function () use ($db, &$address): callable {
            $address = 'new';
            $db->autoReconnect = false;
            self::otherConnection()->query('KILL ' . (int) $db->rawQueryOne('SELECT CONNECTION_ID() AS id')['id']);
            return static function () use (&$address): void {
                $address = 'old';
            };
        };

        try {
            $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example', self::KEY, $saveAddress);
            $thrown = false;
        } catch (\mysqli_sql_exception) {
            $thrown = true;
        } finally {
            $db->autoReconnect = true;
        }

        self::assertTrue($thrown, 'the lost connection was noticed');
        self::assertSame('old', $address);
    }

    /** The token as another process, such as a sync, reads it. */
    private static function tokenOthersSee(): ?string
    {
        return self::otherConnection()->query('SELECT sts_token FROM s_vlsm_instance')->fetch_row()[0];
    }

    public function testTheOldTokenIsGoneForEveryoneBeforeTheAddressChanges(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'old']);
        $service = $this->service([self::connected(11, 'sts_new')]);
        $seen = 'not written';
        $saveAddress = static function () use ($service, &$seen): callable {
            return $service->changeAddress(static function () use (&$seen): void {
                $seen = self::tokenOthersSee();
            }, static function (): void {
            });
        };

        $service->connect('https://sts.example', self::KEY, $saveAddress);

        self::assertNull($seen);
        self::assertSame('sts_new', self::tokenOthersSee());
    }

    public function testTheOldTokenComesBackWhenTheAddressCannotBeWritten(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'old']);
        try {
            $this->service([])->changeAddress(static function (): void {
                throw new \RuntimeException('read-only');
            }, static function (): void {
            });
            $thrown = '';
        } catch (\RuntimeException $e) {
            $thrown = $e->getMessage();
        }
        self::assertSame('read-only', $thrown);
        self::assertSame('old', self::tokenOthersSee());
    }

    public function testANewInstallGetsItsInstanceRow(): void
    {
        $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example', self::KEY);

        self::assertSame(1, (int) LegacyAppHarness::db()->getValue('s_vlsm_instance', 'COUNT(*)'));
        self::assertSame(['token' => 'sts_new', 'labId' => '11'], self::saved());
        self::assertNotEmpty(LegacyAppHarness::db()->getValue('s_vlsm_instance', 'vlsm_instance_id'));
    }

    /** @return iterable<string, array{0: Response, 1: string}> */
    public static function otherAnswers(): iterable
    {
        yield 'an STS without setup keys' => [new Response(404), LabConnectService::UNSUPPORTED];
        yield 'a refused key' => [new Response(401), LabConnectService::REFUSED];
        yield 'a server error' => [new Response(500), LabConnectService::FAILED];
        yield 'no token' => [
            new Response(200, [], json_encode(['status' => 'success', 'labId' => 11])),
            LabConnectService::FAILED,
        ];
        yield 'no lab' => [
            new Response(200, [], json_encode(['status' => 'success', 'token' => 'sts_x'])),
            LabConnectService::FAILED,
        ];
        yield 'an error with a token' => [
            new Response(200, [], json_encode(['status' => 'error', 'labId' => 11, 'token' => 'sts_x'])),
            LabConnectService::FAILED,
        ];
        yield 'not JSON' => [new Response(200, [], '<html></html>'), LabConnectService::FAILED];
    }

    #[DataProvider('otherAnswers')]
    public function testAnyOtherAnswerSavesNothing(Response $answer, string $expected): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'lis-instance', 'sts_token' => 'kept',
        ]);

        $result = $this->service([$answer])->connect('https://sts.example', self::KEY);

        self::assertSame(['result' => $expected], $result);
        self::assertSame(['token' => 'kept', 'labId' => ''], self::saved());
    }

    public function testAMistypedKeyNeverReachesTheSts(): void
    {
        // The STS allows few attempts: a typing error must not use one.
        $result = $this->service([])->connect('https://sts.example', '4821-0937-5562');

        self::assertSame(['result' => LabConnectService::REFUSED], $result);
        self::assertCount(0, $this->sent);
    }

    /** @return iterable<string, array{0: Response, 1: string}> */
    public static function probeAnswers(): iterable
    {
        yield 'an STS with setup keys refuses no key' => [new Response(401), LabConnectService::READY];
        yield 'an STS without setup keys has no such page' => [new Response(404), LabConnectService::UNSUPPORTED];
        yield 'a server error' => [new Response(500), LabConnectService::FAILED];
    }

    #[DataProvider('probeAnswers')]
    public function testTheProbeAsksWithNoKeyAndSavesNothing(Response $answer, string $expected): void
    {
        self::assertSame($expected, $this->service([$answer])->probe('https://sts.example'));

        self::assertSame(['setupKey' => ''], json_decode((string) $this->sent[0]['request']->getBody(), true));
        self::assertSame(['token' => null, 'labId' => ''], self::saved());
    }

    /**
     * What the web setup reads to skip the setup key: a lab, a token, no refusal.
     *
     * @return iterable<string, array{string, string, ?string, ?array{labId: int, labName: ?string}}>
     */
    public static function connectionStates(): iterable
    {
        yield 'connected' => ['11', 'sts_tok', null, ['labId' => 11, 'labName' => 'Lab Eleven']];
        yield 'no lab chosen' => ['', 'sts_tok', null, null];
        yield 'no token' => ['11', '', null, null];
        yield 'token the STS refused' => ['11', 'sts_tok', '2026-12-01 00:00:00', null];
    }

    #[DataProvider('connectionStates')]
    public function testOnlyALabWithAnUnrefusedTokenIsConnected(
        string $labId,
        string $token,
        ?string $refusedAt,
        ?array $expected
    ): void {
        $db = LegacyAppHarness::db();
        // Another lab first, so only the lab's own row gives its name.
        $db->insert('facility_details', ['facility_id' => 7, 'facility_name' => 'Lab Seven', 'status' => 'active']);
        $db->insert('facility_details', ['facility_id' => 11, 'facility_name' => 'Lab Eleven', 'status' => 'active']);
        $db->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'lis-instance', 'sts_token' => $token, 'sts_token_refused_at' => $refusedAt,
        ]);
        $db->whereEq('name', 'sc_testing_lab_id');
        $db->update('system_config', ['value' => $labId]);

        self::assertSame($expected, $this->service([])->connectedLab());
    }

    public function testAConnectedLabNotYetInTheFacilityListHasTheStssName(): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 7, 'facility_name' => 'Lab Seven', 'status' => 'active',
        ]);
        $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example', self::KEY);

        self::assertSame(['labId' => 11, 'labName' => 'Lab Eleven'], $this->service([])->connectedLab());
    }

    /**
     * The facility list can be another STS's, where id 11 is another lab: when
     * the new STS's lists did not download, the name is still the new STS's.
     */
    public function testTheNameIsTheOneTheStsGaveNotTheFacilityLists(): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Old Lab', 'status' => 'active',
        ]);

        $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example', self::KEY);

        self::assertSame(['labId' => 11, 'labName' => 'Lab Eleven'], $this->service([])->connectedLab());
    }

    /**
     * An upgraded LIS has the row the 5.9.24 migration added, with no value, so
     * every connect there updates it. A second connect, as another lab, keeps
     * that lab's name.
     */
    public function testAnUpgradedLisKeepsTheNameOfTheLabItConnectedAsLast(): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'Testing Lab Name', 'name' => 'sc_testing_lab_name', 'value' => null,
        ]);

        $this->service([self::connected(11, 'sts_eleven')])->connect('https://sts.example', self::KEY);
        $this->service([self::connected(12, 'sts_twelve', 'Lab Twelve')])->connect('https://sts.example', self::KEY);

        self::assertSame(['labId' => 12, 'labName' => 'Lab Twelve'], $this->service([])->connectedLab());
    }

    /** An STS that sends no name: the facility list names the lab. */
    public function testAnEmptyNameFromTheStsIsTheFacilityLists(): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Lab Eleven From The List', 'status' => 'active',
        ]);

        $this->service([self::connected(11, 'sts_new', '')])->connect('https://sts.example', self::KEY);

        self::assertSame(
            ['labId' => 11, 'labName' => 'Lab Eleven From The List'],
            $this->service([])->connectedLab()
        );
    }

    /** Accents and slashes are kept as they are, so a name takes no more room than it needs. */
    public function testTheNameIsSavedUnescaped(): void
    {
        $name = 'Laboratoire Régional / Nord';

        $this->service([self::connected(11, 'sts_new', $name)])->connect('https://sts.example', self::KEY);

        $db = LegacyAppHarness::db();
        $db->whereEq('name', 'sc_testing_lab_name');
        self::assertSame('{"labId":11,"labName":"' . $name . '"}', $db->getValue('system_config', 'value'));
        self::assertSame(['labId' => 11, 'labName' => $name], $this->service([])->connectedLab());
    }

    /** A lab picked from the list after connecting is named by the list, not by the connected lab's name. */
    public function testTheStssNameIsOnlyForTheLabItWasGivenFor(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', ['facility_id' => 7, 'facility_name' => 'Lab Seven', 'status' => 'active']);
        $this->service([self::connected(11, 'sts_new')])->connect('https://sts.example', self::KEY);

        $db->whereEq('name', 'sc_testing_lab_id');
        $db->update('system_config', ['value' => '7']);

        self::assertSame(['labId' => 7, 'labName' => 'Lab Seven'], $this->service([])->connectedLab());
    }

    public function testANewInstallIsNotConnected(): void
    {
        self::assertNull($this->service([])->connectedLab());
    }

    private static function isLockWaitTimeout(\Throwable $e): bool
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ((int) $e->getCode() === 1205 || str_contains($e->getMessage(), 'Lock wait timeout')) {
                return true;
            }
        }
        return false;
    }

    /** A connection of its own: it sees only what the service committed. */
    private static function otherConnection(): mysqli
    {
        return new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            TestRun::database(self::DATABASE),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
    }

    /** @return list<array{vlsm_instance_id: string, sts_token: ?string}> */
    private static function committedInstances(): array
    {
        $other = self::otherConnection();
        $rows = $other->query('SELECT vlsm_instance_id, sts_token FROM s_vlsm_instance')->fetch_all(MYSQLI_ASSOC);
        $other->close();
        return $rows;
    }

    public function testSavingATokenOnANewInstallAddsOneInstanceRow(): void
    {
        $this->service([])->saveToken('sts_first');
        $first = self::committedInstances();
        self::assertCount(1, $first);
        self::assertSame('sts_first', $first[0]['sts_token']);
        self::assertNotSame('', $first[0]['vlsm_instance_id']);

        // The next save replaces the token and keeps the install's identity.
        $this->service([])->saveToken('sts_second');
        self::assertSame(
            [['vlsm_instance_id' => $first[0]['vlsm_instance_id'], 'sts_token' => 'sts_second']],
            self::committedInstances()
        );
    }

    public function testSavingATokenReplacesTheOneTheLisHeld(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'sts_old']);

        $this->service([])->saveToken('sts_new');

        // The install keeps its identity.
        self::assertSame(
            [['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'sts_new']],
            self::committedInstances()
        );
    }

    /**
     * A first save that has taken its lock and not yet added the row makes a
     * second one wait. The lock is the lab id's config row: the empty
     * table's gap locks alone would let both read no row.
     */
    public function testASecondSaveWaitsOnTheFirstSavesLock(): void
    {
        $other = self::otherConnection();
        $db = LegacyAppHarness::db();
        $other->begin_transaction();
        $other->query("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
        $db->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $waited = false;
            try {
                $this->service([])->saveToken('sts_second');
            } catch (\Throwable $e) {
                // 1205: the lock wait timed out, so the save waited and gave up.
                $waited = self::isLockWaitTimeout($e);
            }
            self::assertTrue($waited, 'the second save waits for the first');
            self::assertSame([], self::committedInstances());
        } finally {
            $other->rollback();
            $other->close();
            $db->rawQuery('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    /** The web setup's new instance row keeps the token a setup key saved. */
    public function testReplacingTheInstanceKeepsTheSavedToken(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'old-instance', 'sts_token' => 'sts_kept',
        ]);

        $kept = $this->service([])->replaceInstance([
            'vlsm_instance_id' => 'new-instance', 'instance_added_on' => '2026-12-18 10:00:00',
        ]);

        self::assertSame('sts_kept', $kept);
        self::assertSame(
            [['vlsm_instance_id' => 'new-instance', 'sts_token' => 'sts_kept']],
            self::committedInstances()
        );
    }

    /**
     * Replacing the instance takes the token save's first lock: while a token
     * save holds it, the replace waits, and gives up with the rows unchanged.
     */
    public function testReplacingTheInstanceWaitsOnATokenSavesLock(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'old-instance', 'sts_token' => 'sts_kept']);
        $other = self::otherConnection();
        $other->begin_transaction();
        $other->query("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
        $db->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $waited = false;
            try {
                $this->service([])->replaceInstance(['vlsm_instance_id' => 'new-instance']);
            } catch (\Throwable $e) {
                // 1205: the lock wait timed out, so the replace waited and gave up.
                $waited = self::isLockWaitTimeout($e);
            }
            self::assertTrue($waited, 'the replace waits for the token save');
            self::assertSame(
                [['vlsm_instance_id' => 'old-instance', 'sts_token' => 'sts_kept']],
                self::committedInstances()
            );
        } finally {
            $other->rollback();
            $other->close();
            $db->rawQuery('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    /**
     * Two first saves at once: the second waits for the first to commit, then
     * updates the row the first added, so an install never gets two instance
     * ids. The other connection is the first save, done the way saveToken()
     * does it, and not yet committed. The second save runs in a process of its
     * own, as a process cannot wait on a lock and release it.
     */
    public function testASecondSaveWaitsForTheFirstThenUpdatesItsRow(): void
    {
        $other = self::otherConnection();
        $other->begin_transaction();
        $other->query("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
        $other->query('SELECT COUNT(*) FROM s_vlsm_instance FOR UPDATE');
        $other->query("INSERT INTO s_vlsm_instance (vlsm_instance_id, sts_token) VALUES ('first-run', 'sts_first')");
        try {
            $this->commitOnceItWaits($other, [
                dirname(__DIR__) . '/Support/save-sts-token.php', TestRun::database(self::DATABASE), 'sts_second',
            ]);
            self::assertSame(
                [['vlsm_instance_id' => 'first-run', 'sts_token' => 'sts_second']],
                self::committedInstances()
            );
        } finally {
            $other->close();
        }
    }

    /**
     * A token saved while the web setup waits to replace the instance is kept,
     * with the lab it is for: the setup reads the token only once it holds the
     * locks, and the lab picked in its form does not replace the token's.
     */
    public function testReplacingTheInstanceKeepsATokenAndLabSavedWhileItWaited(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', ['vlsm_instance_id' => 'old-instance']);
        $other = self::otherConnection();
        $other->begin_transaction();
        $other->query("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
        $other->query("UPDATE s_vlsm_instance SET sts_token = 'sts_newer'");
        $other->query("UPDATE system_config SET value = '7' WHERE name = 'sc_testing_lab_id'");
        try {
            $kept = $this->commitOnceItWaits($other, [
                dirname(__DIR__) . '/Support/replace-instance.php',
                TestRun::database(self::DATABASE),
                'new-instance',
                '3',
            ]);
            self::assertSame('sts_newer', $kept);
            self::assertSame(
                [['vlsm_instance_id' => 'new-instance', 'sts_token' => 'sts_newer']],
                self::committedInstances()
            );
            self::assertSame('7', self::saved()['labId']);
        } finally {
            $other->close();
        }
    }

    /** With no token kept, the lab picked in the web setup is this LIS's lab. */
    public function testReplacingAnInstanceWithoutATokenSavesTheLab(): void
    {
        LegacyAppHarness::db()->insert('s_vlsm_instance', ['vlsm_instance_id' => 'old-instance']);

        self::assertSame('', $this->service([])->replaceInstance(['vlsm_instance_id' => 'new-instance'], '3'));

        self::assertSame(['token' => null, 'labId' => '3'], self::saved());
    }

    /**
     * The lab is saved in the replace's own transaction. Saved after it, a token
     * and lab that sts-setup saves between the two would lose their lab.
     */
    public function testALabThatCannotBeSavedLeavesTheInstanceAsItWas(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'old-instance']);
        $db->mysqli()->query(
            "CREATE TRIGGER refuse_lab BEFORE UPDATE ON system_config FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
        );

        $refused = false;
        try {
            $this->service([])->replaceInstance(['vlsm_instance_id' => 'new-instance'], '3');
        } catch (\Throwable) {
            $refused = true;
        }

        self::assertTrue($refused);
        self::assertSame([['vlsm_instance_id' => 'old-instance', 'sts_token' => null]], self::committedInstances());
    }

    /**
     * Runs a script in a process of its own, commits $other once that process
     * waits on a lock, and returns what the script printed after its connection
     * id. Fails when it never waits, or does not finish.
     *
     * @param list<string> $command the script and its arguments
     */
    private function commitOnceItWaits(mysqli $other, array $command): string
    {
        $process = proc_open([PHP_BINARY, ...$command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            // The script sends its connection id before it starts to write.
            $connectionId = (int) fgets($pipes[1]);
            if ($connectionId === 0 || !self::waitForALockWait($connectionId, 10)) {
                proc_terminate($process);
                $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                self::fail("the second write never waited while the first was open: $output");
            }

            $other->commit();
            $output = (string) stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            $code = proc_close($process);
            $process = null;
            self::assertSame(0, $code, "the second write goes on and commits: $output$errors");
            return $output;
        } finally {
            if ($process !== null) {
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    /**
     * Whether the given connection waits on a lock within $seconds. Any other
     * connection's wait, from another test or another app, does not count.
     */
    private static function waitForALockWait(int $connectionId, int $seconds): bool
    {
        $watch = self::otherConnection();
        try {
            $until = microtime(true) + $seconds;
            do {
                $waiting = (int) $watch->query(
                    "SELECT COUNT(*) FROM performance_schema.data_lock_waits w
                       JOIN performance_schema.threads t ON t.THREAD_ID = w.REQUESTING_THREAD_ID
                      WHERE t.PROCESSLIST_ID = $connectionId"
                )->fetch_row()[0];
                if ($waiting > 0) {
                    return true;
                }
                usleep(50_000);
            } while (microtime(true) < $until);
            return false;
        } finally {
            $watch->close();
        }
    }
}
