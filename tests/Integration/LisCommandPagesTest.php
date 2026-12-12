<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\AuditArchiveService;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS pages that queue, replay, cancel and show commands for a lab's LIS
 * read and change only the command, lab and status they are asked about.
 *
 * Each test keeps other commands in the table: another lab's, another
 * command's, one in another status. A condition that is lost changes which
 * row the page finds. The pages refuse with exit, so each one runs in a PHP
 * process of its own.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LisCommandPagesTest extends TestCase
{
    private const DATABASE = 'intelis_lis_command_pages_test';

    private const LAB = 5;

    private const OTHER_LAB = 6;

    private const SESSION = ['userId' => 'b-user', 'roleId' => 1, 'userName' => 'Admin'];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details', 's_lis_remote_commands', 'roles', 'user_details',
            'track_api_requests', 'r_sample_status', 'form_vl',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            // The lab's courier has reported the commands it handles.
            $db->rawQuery(
                "UPDATE facility_details SET facility_attributes = JSON_OBJECT(
                    'capabilities', JSON_OBJECT('commandPlane', true, 'supports',
                        JSON_ARRAY('ping', 'refresh-cache', 'upgrade-prepare', 'upgrade-apply', 'rollback')),
                    'capabilitiesSeenAt', ?) WHERE facility_id = ?",
                [date('c'), $lab]
            );
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** A command id in the form the pages accept. The number sets the sort order. */
    private static function id(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    private static function command(int $n, int $lab, string $command, string $status, array $extra = []): string
    {
        LegacyAppHarness::db()->insert('s_lis_remote_commands', $extra + [
            'command_id' => self::id($n), 'lab_id' => $lab, 'command' => $command, 'status' => $status,
            'nonce' => self::id($n + 500),
        ]);
        return self::id($n);
    }

    private static function statusOf(string $commandId): string
    {
        return (string) LegacyAppHarness::db()->rawQueryOne(
            'SELECT status FROM s_lis_remote_commands WHERE command_id = ?',
            [$commandId]
        )['status'];
    }

    /** @return array{status: int, body: string} */
    private static function post(string $page, array $post): array
    {
        return LegacyAppHarness::runPageInProcess("/admin/monitoring/$page", $post, self::SESSION);
    }

    private static function pendingFor(int $lab, string $command): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM s_lis_remote_commands WHERE lab_id = ? AND command = ? AND status = 'pending'",
            [$lab, $command]
        )['n'];
    }

    // ---- Queue -------------------------------------------------------------

    public function testACommandIsQueuedWhenOnlyOtherCommandsAreInFlight(): void
    {
        self::command(1, self::OTHER_LAB, 'ping', 'pending');
        self::command(2, self::LAB, 'refresh-cache', 'pending');
        self::command(3, self::LAB, 'ping', 'completed');

        $answer = self::post('queue-lis-command.php', ['labId' => (string) self::LAB, 'command' => 'ping']);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame(1, self::pendingFor(self::LAB, 'ping'));
    }

    public function testACommandIsRefusedWhileTheSameOneIsInFlightForTheLab(): void
    {
        self::command(1, self::LAB, 'ping', 'pending');

        $answer = self::post('queue-lis-command.php', ['labId' => (string) self::LAB, 'command' => 'ping']);

        self::assertSame(409, $answer['status'], $answer['body']);
    }

    /** @return array<string, array{callable(): string}> */
    public static function preparedUpgradesThatAreNotThisLabs(): array
    {
        return [
            "another lab's prepared upgrade" => [
                static fn(): string => self::command(1, self::OTHER_LAB, 'upgrade-prepare', 'prepared'),
            ],
            'another command in the prepared state' => [
                static fn(): string => self::command(1, self::LAB, 'rollback', 'prepared'),
            ],
            'an upgrade that is no longer prepared' => [
                static fn(): string => self::command(1, self::LAB, 'upgrade-prepare', 'completed'),
            ],
            'an id with no command, while another upgrade is prepared' => [
                static function (): string {
                    self::command(1, self::LAB, 'upgrade-prepare', 'prepared');
                    return self::id(99);
                },
            ],
        ];
    }

    /** @param callable(): string $dependsOn */
    #[DataProvider('preparedUpgradesThatAreNotThisLabs')]
    public function testAnApplyIsRefusedUnlessItDependsOnThisLabsPreparedUpgrade(callable $dependsOn): void
    {
        $answer = self::post('queue-lis-command.php', [
            'labId' => (string) self::LAB, 'command' => 'upgrade-apply', 'dependsOn' => $dependsOn(),
        ]);

        self::assertSame(400, $answer['status'], $answer['body']);
        self::assertSame(0, self::pendingFor(self::LAB, 'upgrade-apply'));
    }

    public function testAnApplyIsQueuedOnThisLabsPreparedUpgrade(): void
    {
        $prepared = self::command(1, self::LAB, 'upgrade-prepare', 'prepared');

        $answer = self::post('queue-lis-command.php', [
            'labId' => (string) self::LAB, 'command' => 'upgrade-apply', 'dependsOn' => $prepared,
        ]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame(1, self::pendingFor(self::LAB, 'upgrade-apply'));
    }

    // ---- Replay ------------------------------------------------------------

    public function testAFinishedCommandIsReplayedWhenOnlyOtherCommandsAreInFlight(): void
    {
        // Sorted first, so a lookup that lost its id would find this one.
        self::command(1, self::LAB, 'refresh-cache', 'pending');
        self::command(2, self::OTHER_LAB, 'ping', 'pending');
        $source = self::command(3, self::LAB, 'ping', 'completed');

        $answer = self::post('replay-lis-command.php', ['commandId' => $source]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame(1, self::pendingFor(self::LAB, 'ping'));
    }

    /** @return array<string, array{callable(): string}> */
    public static function dependenciesThatAreNotPrepared(): array
    {
        return [
            "another lab's prepared upgrade" => [
                static fn(): string => self::command(1, self::OTHER_LAB, 'upgrade-prepare', 'prepared'),
            ],
            'an upgrade that is no longer prepared' => [
                static fn(): string => self::command(1, self::LAB, 'upgrade-prepare', 'completed'),
            ],
            'an id with no command, while another upgrade is prepared' => [
                static function (): string {
                    self::command(1, self::LAB, 'upgrade-prepare', 'prepared');
                    return self::id(99);
                },
            ],
        ];
    }

    /** @param callable(): string $dependsOn */
    #[DataProvider('dependenciesThatAreNotPrepared')]
    public function testAnApplyIsReplayedOnlyOnThisLabsStillPreparedUpgrade(callable $dependsOn): void
    {
        $source = self::command(50, self::LAB, 'upgrade-apply', 'failed', ['depends_on' => $dependsOn()]);

        $answer = self::post('replay-lis-command.php', ['commandId' => $source]);

        self::assertSame(409, $answer['status'], $answer['body']);
        self::assertSame(0, self::pendingFor(self::LAB, 'upgrade-apply'));
    }

    // ---- Cancel ------------------------------------------------------------

    public function testCancellingAPendingCommandCancelsOnlyThatCommand(): void
    {
        // Sorted first, so a lookup that lost its id would find a finished command.
        self::command(1, self::LAB, 'refresh-cache', 'completed');
        $other = self::command(2, self::OTHER_LAB, 'ping', 'pending');
        $target = self::command(3, self::LAB, 'ping', 'pending');

        $answer = self::post('cancel-lis-command.php', ['commandId' => $target]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame('cancelled', self::statusOf($target));
        self::assertSame('pending', self::statusOf($other));
        self::assertSame('completed', self::statusOf(self::id(1)));
    }

    public function testAFinishedCommandIsNotCancelled(): void
    {
        self::command(1, self::LAB, 'ping', 'pending');
        $finished = self::command(2, self::LAB, 'ping', 'completed');

        $answer = self::post('cancel-lis-command.php', ['commandId' => $finished]);

        self::assertSame(409, $answer['status'], $answer['body']);
        self::assertSame('completed', json_decode($answer['body'], true)['currentStatus'] ?? null);
        self::assertSame('completed', self::statusOf($finished));
        self::assertSame('pending', self::statusOf(self::id(1)));
    }

    public function testCancellingACommandThatDoesNotExistIsNotFound(): void
    {
        self::command(1, self::LAB, 'ping', 'pending');

        $answer = self::post('cancel-lis-command.php', ['commandId' => self::id(99)]);

        self::assertSame(404, $answer['status'], $answer['body']);
        self::assertSame('pending', self::statusOf(self::id(1)));
    }

    // ---- History detail ----------------------------------------------------

    public function testTheDetailPaneShowsTheCommandsOwnLabAndRequester(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('user_details', ['user_id' => 'a-user', 'user_name' => 'Decoy User', 'status' => 'active']);
        $db->insert('user_details', ['user_id' => 'b-user', 'user_name' => 'Target User', 'status' => 'active']);
        self::command(1, self::LAB, 'refresh-cache', 'completed', ['requested_by' => 'a-user']);
        $target = self::command(2, self::OTHER_LAB, 'ping', 'completed', ['requested_by' => 'b-user']);

        $answer = self::post('get-lis-command-history.php', ['detailFor' => $target]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString($target, $answer['body']);
        self::assertStringContainsString('Lab ' . self::OTHER_LAB, $answer['body']);
        self::assertStringNotContainsString('Lab ' . self::LAB, $answer['body']);
        self::assertStringContainsString('Target User', $answer['body']);
        self::assertStringNotContainsString('Decoy User', $answer['body']);
    }

    // ---- API call parameters -----------------------------------------------

    public function testAnApiCallsParametersAreThoseOfThatCall(): void
    {
        $db = LegacyAppHarness::db();
        foreach ([1 => 'https://first.example/api', 2 => 'https://second.example/api'] as $n => $url) {
            $db->insert('track_api_requests', [
                'api_track_id' => $n, 'transaction_id' => "tx-$n", 'api_url' => $url,
                'requested_on' => date('Y-m-d H:i:s'),
            ]);
        }

        $answer = LegacyAppHarness::runPageInProcess(
            '/admin/monitoring/show-params.php',
            [],
            self::SESSION,
            ['id' => MiscUtility::sqid(2)]
        );

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString('second.example', $answer['body']);
        self::assertStringNotContainsString('first.example', $answer['body']);
    }

    public function testAnIdThatDecodesToSeveralNumbersIsRefused(): void
    {
        $answer = LegacyAppHarness::runPageInProcess(
            '/admin/monitoring/show-params.php',
            [],
            self::SESSION,
            ['id' => MiscUtility::sqid([1, 2])]
        );

        self::assertSame(400, $answer['status'], $answer['body']);
    }

    // ---- Audit trail -------------------------------------------------------

    /** @return array<string, array{array<string, mixed>, ?int, bool}> session, the sample's lab, may view */
    public static function auditViewers(): array
    {
        $cloudLab = ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB];
        return [
            "cloud-LIS operator, own lab's sample" => [$cloudLab, self::LAB, true],
            "cloud-LIS operator, another lab's sample" => [$cloudLab, self::OTHER_LAB, false],
            'cloud-LIS operator with no lab, sample with no lab' => [['labId' => null] + $cloudLab, null, false],
            'cloud-LIS admin' => [['roleId' => 1] + $cloudLab, self::OTHER_LAB, true],
            'STS user who works as no lab' => [['accessType' => 'collection-site'] + $cloudLab, self::OTHER_LAB, true],
        ];
    }

    /** @param array<string, mixed> $session */
    #[DataProvider('auditViewers')]
    public function testTheAuditTrailShowsACloudLisOperatorOnlyTheirOwnLabsSamples(
        array $session,
        ?int $sampleLab,
        bool $mayView
    ): void {
        $db = LegacyAppHarness::db();
        LegacyAppHarness::seedDefaults('r_sample_status');
        // Sorted first: a lookup that lost its id would read this sample's lab.
        $db->insert('form_vl', [
            'unique_id' => 'a-sample', 'sample_code' => 'A', 'result_status' => 7,
            'lab_id' => $sampleLab === self::LAB ? self::OTHER_LAB : self::LAB,
        ]);
        $db->insert('form_vl', [
            'unique_id' => 'b-sample', 'sample_code' => 'B', 'lab_id' => $sampleLab, 'result_status' => 7,
        ]);
        LegacyAppHarness::withSession($session);

        $allowed = ContainerRegistry::get(AuditArchiveService::class)->mayViewSample(
            $db,
            ContainerRegistry::get(CommonService::class),
            'form_vl',
            'b-sample'
        );

        self::assertSame($mayView, $allowed);
    }
}
