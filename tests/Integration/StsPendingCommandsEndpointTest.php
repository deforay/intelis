<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DateUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A lab polling the STS for remote commands (remote/v2/pending-commands.php),
 * driven the way the app runs it. Each poll sweeps the lab's expired and stale
 * commands, applies the status updates the lab sends, and hands out the
 * commands that are due. None of it reads or changes another lab's commands.
 *
 * One drive per test: the handler uses require_once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsPendingCommandsEndpointTest extends TestCase
{
    private const LAB = 11;
    private const OTHER_LAB = 12;

    private bool $booted = false;
    private \DateTimeImmutable $now;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $database = TestRun::database('intelis_sts_pending_commands_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'sts' => ['api_key' => 'test-sts-key']]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details', 'track_api_requests',
            'roles', 'user_details', 's_lis_remote_commands',
        ]);
        $this->booted = true;
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'sts-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
                'sts_token' => "lab-$lab-token", 'sts_token_expiry' => '2099-01-01 00:00:00',
            ]);
        }
        // The endpoint's clock, so offsets hold whatever the configured time zone.
        $this->now = new \DateTimeImmutable(DateUtility::getCurrentDateTime());
    }

    private function at(string $offset): string
    {
        return $this->now->modify($offset)->format('Y-m-d H:i:s');
    }

    /** @param array<string, mixed> $row */
    private function command(string $id, array $row): void
    {
        LegacyAppHarness::db()->insert('s_lis_remote_commands', $row + [
            'command_id' => $id,
            'lab_id' => self::LAB,
            'command' => 'sync',
            'status' => 'pending',
            'nonce' => "nonce-$id",
            'requested_at' => $this->at('-1 day'),
        ]);
    }

    private function statusOf(string $id): string
    {
        return (string) LegacyAppHarness::db()
            ->rawQueryOne('SELECT status FROM s_lis_remote_commands WHERE command_id = ?', [$id])['status'];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{0: int, 1: mixed} status and decoded body
     */
    private static function poll(array $body): array
    {
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = '/remote/v2/pending-commands.php';
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/remote/v2/pending-commands.php')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer lab-' . self::LAB . '-token')
            ->withBody((new StreamFactory())->createStream(json_encode(['labId' => self::LAB] + $body)));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $response = $handler->handle($request);
        } catch (SystemException $e) {
            return [(int) $e->getCode(), null];
        }
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[RunInSeparateProcess]
    public function testAPollSweepsOnlyThisLabsExpiredAndStaleCommands(): void
    {
        $this->boot();
        $this->command('expired', ['expires_at' => $this->at('-1 minute')]);
        $this->command('done-and-expired', ['status' => 'completed', 'expires_at' => $this->at('-1 minute')]);
        $this->command('other-lab-expired', ['lab_id' => self::OTHER_LAB, 'expires_at' => $this->at('-1 minute')]);
        $this->command('stale', ['status' => 'running', 'picked_at' => $this->at('-3 hours')]);
        $this->command('recent', ['status' => 'running', 'picked_at' => $this->at('-1 hour')]);
        // 'prepared' waits for an apply, and may wait for days.
        $this->command('prepared', ['status' => 'prepared', 'picked_at' => $this->at('-3 hours')]);
        $this->command('other-lab-stale', [
            'lab_id' => self::OTHER_LAB, 'status' => 'running', 'picked_at' => $this->at('-3 hours'),
        ]);

        [$status, $body] = self::poll([]);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame([], $body['commands']);
        self::assertSame('expired', $this->statusOf('expired'));
        self::assertSame('completed', $this->statusOf('done-and-expired'), 'a finished command stays finished');
        self::assertSame('pending', $this->statusOf('other-lab-expired'));
        self::assertSame('failed', $this->statusOf('stale'));
        self::assertSame('running', $this->statusOf('recent'));
        self::assertSame('prepared', $this->statusOf('prepared'));
        self::assertSame('running', $this->statusOf('other-lab-stale'));
    }

    #[RunInSeparateProcess]
    public function testStatusUpdatesChangeOnlyThisLabsLiveCommandsWithTheRightNonce(): void
    {
        $this->boot();
        $this->command('mine', ['status' => 'picked', 'picked_at' => $this->at('-1 minute')]);
        $this->command('wrong-nonce', ['status' => 'picked', 'picked_at' => $this->at('-1 minute')]);
        $this->command('finished', ['status' => 'cancelled']);
        $this->command('other-lab', [
            'lab_id' => self::OTHER_LAB, 'status' => 'picked', 'picked_at' => $this->at('-1 minute'),
        ]);

        [$status, $body] = self::poll(['statusUpdates' => [
            ['commandId' => 'mine', 'status' => 'completed', 'nonce' => 'nonce-mine'],
            ['commandId' => 'wrong-nonce', 'status' => 'completed', 'nonce' => 'nonce-mine'],
            ['commandId' => 'finished', 'status' => 'running', 'nonce' => 'nonce-finished'],
            ['commandId' => 'other-lab', 'status' => 'completed', 'nonce' => 'nonce-other-lab'],
            // Malformed: skipped, and the rest of the poll still runs.
            ['commandId' => ['mine'], 'status' => 'failed'],
            ['commandId' => 'mine', 'status' => 'failed', 'nonce' => ['nonce-mine']],
        ]]);

        self::assertSame(200, $status, json_encode($body));
        self::assertSame('completed', $this->statusOf('mine'));
        self::assertSame('picked', $this->statusOf('wrong-nonce'));
        self::assertSame('cancelled', $this->statusOf('finished'));
        self::assertSame('picked', $this->statusOf('other-lab'));
        self::assertNotContains(['mine'], $body['acknowledged']);
    }

    #[RunInSeparateProcess]
    public function testAPollHandsOutOnlyDueCommandsAndMarksThemPicked(): void
    {
        $this->boot();
        $this->command('due', ['not_before' => $this->at('-1 minute'), 'expires_at' => $this->at('+1 day')]);
        $this->command('no-window', []);
        $this->command('not-yet', ['not_before' => $this->at('+1 hour')]);
        $this->command('ready-parent', ['status' => 'prepared']);
        $this->command('waiting-parent', ['status' => 'running', 'picked_at' => $this->at('-1 minute')]);
        $this->command('child-of-ready', ['depends_on' => 'ready-parent']);
        $this->command('child-of-waiting', ['depends_on' => 'waiting-parent']);
        // A parent of another lab does not count, even when it is ready.
        $this->command('other-lab-parent', ['lab_id' => self::OTHER_LAB, 'status' => 'completed']);
        $this->command('child-of-other-lab', ['depends_on' => 'other-lab-parent']);
        $this->command('other-lab', ['lab_id' => self::OTHER_LAB]);

        [$status, $body] = self::poll(['instanceId' => 'lab-box-1']);

        self::assertSame(200, $status, json_encode($body));
        $handedOut = array_column($body['commands'], 'commandId');
        sort($handedOut);
        self::assertSame(['child-of-ready', 'due', 'no-window'], $handedOut);
        foreach ($handedOut as $id) {
            self::assertSame('picked', $this->statusOf($id));
        }
        $picked = LegacyAppHarness::db()->rawQueryOne(
            'SELECT picked_by_instance FROM s_lis_remote_commands WHERE command_id = ?',
            ['due']
        );
        self::assertSame('lab-box-1', $picked['picked_by_instance']);
        foreach (['not-yet', 'child-of-waiting', 'child-of-other-lab', 'other-lab'] as $id) {
            self::assertSame('pending', $this->statusOf($id), $id);
        }
    }
}
