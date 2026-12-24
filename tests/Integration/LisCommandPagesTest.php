<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\ApiTrackingStorageUtility;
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
            'track_api_requests', 'r_sample_status', 'form_vl', 'form_eid',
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
                        JSON_ARRAY('ping', 'refresh-cache', 'upgrade-prepare', 'upgrade-apply', 'rollback',
                            'sample-history')),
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

    // ---- Sample history ----------------------------------------------------

    private static function vlSample(string $code, string $stsCode, int $lab): void
    {
        LegacyAppHarness::db()->rawQuery(
            "INSERT IGNORE INTO r_sample_status (status_id, status_name, status) VALUES (7, 'Accepted', 'active')"
        );
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => "u-$stsCode", 'sample_code' => $code, 'remote_sample_code' => $stsCode, 'lab_id' => $lab,
            'vlsm_instance_id' => 'i', 'vlsm_country_id' => 1, 'result_status' => 7,
        ]);
    }

    public function testASampleHistoryIsQueuedWithBothCodesOfEachSample(): void
    {
        self::vlSample('VL1', 'RVL1', self::LAB);
        self::vlSample('VL2', 'RVL2', self::LAB);
        self::vlSample('VL1', 'RVL9', self::OTHER_LAB);

        $answer = self::post('queue-lis-command.php', [
            'labId' => self::LAB, 'command' => 'sample-history',
            'testType' => 'vl', 'sampleCodes' => "VL1,\n rvl2 ; VL1",
        ]);

        self::assertSame(200, $answer['status'], $answer['body']);
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT lab_id, params FROM s_lis_remote_commands");
        self::assertSame(self::LAB, (int) $row['lab_id']);
        self::assertEquals(
            ['testType' => 'vl', 'codes' => ['VL1', 'RVL1', 'VL2', 'RVL2']],
            json_decode((string) $row['params'], true)
        );
    }

    /** Someone who works as one lab, with every command privilege. */
    private static function asOperatorOf(int $lab, string $page, array $post): array
    {
        $pages = [];
        foreach (['queue-lis-command', 'lis-command-history', 'replay-lis-command', 'cancel-lis-command'] as $name) {
            $pages["/admin/monitoring/$name.php"] = "/admin/monitoring/$name.php";
        }
        return LegacyAppHarness::runPageInProcess("/admin/monitoring/$page", $post, [
            'userId' => 'c-user', 'roleId' => 2, 'userName' => 'Operator', 'labId' => $lab,
            'accessType' => 'testing-lab', 'privileges' => $pages, 'instance' => ['type' => 'remoteuser'],
        ]);
    }

    public function testAnOperatorOfOneLabReadsNoOtherLabsSamples(): void
    {
        self::vlSample('VL1', 'RVL1', self::LAB);
        $ask = ['labId' => self::LAB, 'command' => 'sample-history', 'testType' => 'vl', 'sampleCodes' => 'VL1'];
        self::assertSame(403, self::asOperatorOf(self::OTHER_LAB, 'queue-lis-command.php', $ask)['status']);
        self::assertSame(0, self::pendingFor(self::LAB, 'sample-history'));
        self::assertSame(200, self::asOperatorOf(self::LAB, 'queue-lis-command.php', $ask)['status']);

        $id = self::command(1, self::LAB, 'sample-history', 'completed', [
            'params' => json_encode(['testType' => 'vl', 'codes' => ['VL1']]),
            'result' => json_encode(['samples' => [[
                'sampleCode' => 'VL1', 'versions' => [['fields' => ['result' => 'the-result']]],
            ]]]),
        ]);
        foreach ([['detailFor' => $id], []] as $post) {
            $other = self::asOperatorOf(self::OTHER_LAB, 'get-lis-command-history.php', $post);
            self::assertSame(200, $other['status'], $other['body']);
            self::assertStringNotContainsString('VL1', $other['body']);
            self::assertStringNotContainsString('the-result', $other['body']);
            $own = self::asOperatorOf(self::LAB, 'get-lis-command-history.php', $post);
            self::assertStringContainsString('VL1', $own['body']);
        }
    }

    public function testAnOperatorOfOneLabSendsNoCommandToAnother(): void
    {
        $done = self::command(1, self::LAB, 'rollback', 'completed');
        $waiting = self::command(2, self::LAB, 'refresh-cache', 'pending');
        $queue = ['labId' => self::LAB, 'command' => 'rollback'];

        self::assertSame(403, self::asOperatorOf(self::OTHER_LAB, 'queue-lis-command.php', $queue)['status']);
        foreach (['replay-lis-command.php' => $done, 'cancel-lis-command.php' => $waiting] as $page => $id) {
            $answer = self::asOperatorOf(self::OTHER_LAB, $page, ['commandId' => $id]);
            self::assertSame(404, $answer['status'], $answer['body']);
        }
        self::assertSame(0, self::pendingFor(self::LAB, 'rollback'));
        self::assertSame('pending', self::statusOf($waiting));

        // The lab's own operator still can.
        self::assertSame(200, self::asOperatorOf(self::LAB, 'queue-lis-command.php', $queue)['status']);
        $answer = self::asOperatorOf(self::LAB, 'cancel-lis-command.php', ['commandId' => $waiting]);
        self::assertSame(200, $answer['status'], $answer['body']);
    }

    public function testASampleHistoryIsReplayedOnlyWhileTheLabHasTheSample(): void
    {
        self::vlSample('VL1', 'RVL1', self::LAB);
        $params = ['params' => json_encode(['testType' => 'vl', 'codes' => ['VL1', 'RVL1']])];
        $first = self::command(1, self::LAB, 'sample-history', 'completed', $params);
        $replay = self::post('replay-lis-command.php', ['commandId' => $first]);
        self::assertSame(200, $replay['status'], $replay['body']);
        LegacyAppHarness::db()->rawQuery("UPDATE s_lis_remote_commands SET status = 'completed'");

        LegacyAppHarness::db()->rawQuery('UPDATE form_vl SET lab_id = ?', [self::OTHER_LAB]);
        $replay = self::post('replay-lis-command.php', ['commandId' => $first]);

        self::assertSame(409, $replay['status'], $replay['body']);
        self::assertSame(0, self::pendingFor(self::LAB, 'sample-history'));
    }

    public function testASampleIsAskedAboutOnceWhileAnotherIsWaiting(): void
    {
        self::vlSample('VL1', 'RVL1', self::LAB);
        self::vlSample('VL 2', 'RVL 2', self::LAB);
        $ask = static fn(string $code): int => self::post('queue-lis-command.php', [
            'labId' => self::LAB, 'command' => 'sample-history', 'testType' => 'vl', 'sampleCodes' => [$code],
        ])['status'];

        self::assertSame(200, $ask('RVL1'));
        self::assertSame(200, $ask('RVL 2'), 'another sample, whose code has a space');
        self::assertSame(409, $ask('RVL1'), 'already waiting');
        self::assertSame(2, self::pendingFor(self::LAB, 'sample-history'));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusedSampleHistories(): iterable
    {
        yield 'a sample of another lab' => [['testType' => 'vl', 'sampleCodes' => 'VL1 VL3'], 'VL3'];
        yield 'another test type' => [['testType' => 'eid', 'sampleCodes' => 'VL1'], 'VL1'];
        yield 'no samples' => [['testType' => 'vl', 'sampleCodes' => ' , '], 'at least one'];
        yield 'too many samples' => [
            ['testType' => 'vl', 'sampleCodes' => implode(' ', range(1, 201))], 'at most 200',
        ];
        yield 'an unknown test type' => [['testType' => 'user_details', 'sampleCodes' => 'VL1'], 'test type'];
    }

    /** @param array<string, string> $post */
    #[DataProvider('refusedSampleHistories')]
    public function testASampleHistoryIsRefused(array $post, string $why): void
    {
        self::vlSample('VL1', 'RVL1', self::LAB);
        self::vlSample('VL3', 'RVL3', self::OTHER_LAB);

        $answer = self::post('queue-lis-command.php', $post + ['labId' => self::LAB, 'command' => 'sample-history']);

        self::assertSame(400, $answer['status'], $answer['body']);
        self::assertStringContainsString($why, json_decode($answer['body'], true)['error']);
        self::assertSame(0, self::pendingFor(self::LAB, 'sample-history'));
    }

    public function testTheDetailPaneShowsTheLabsVersionsSideBySide(): void
    {
        $id = self::command(1, self::LAB, 'sample-history', 'completed', ['result' => json_encode(['samples' => [[
            'sampleCode' => 'VL1', 'remoteSampleCode' => 'RVL1',
            'versions' => [
                ['replacedOn' => '2026-12-05 17:45:00', 'replacedBy' => 'interface',
                    'fields' => ['result' => '&lt; 20', 'import_machine_file_name' => '<b>run1</b>', 'locked' => 'no']],
                ['replacedOn' => null, 'replacedBy' => null,
                    'fields' => [
                        'result' => 'Target Not Detected', 'locked' => 'no', 'patient_first_name' => 'Unasked',
                    ]],
            ],
        ], 'not a sample', ['versions' => 'nor this']]])]);

        $answer = self::post('get-lis-command-history.php', ['detailFor' => $id]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString('VL1 / RVL1', $answer['body']);
        self::assertStringContainsString('Replaced by an analyzer result', $answer['body']);
        self::assertStringContainsString('<td>&lt; 20</td>', $answer['body']);
        self::assertStringContainsString('<td class="warning">Target Not Detected</td>', $answer['body']);
        self::assertStringContainsString('&lt;b&gt;run1&lt;/b&gt;', $answer['body']);
        self::assertStringNotContainsString('<td class="warning">no</td>', $answer['body']);
        self::assertStringNotContainsString('Unasked', $answer['body']);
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

    /** The page prints the bodies inside a script block, and an API caller chose their text. */
    public function testABodyCannotEndTheScriptItIsPrintedIn(): void
    {
        $note = ['note' => '</script><script>alert(1)</script>'];
        // Text that is JSON itself was printed as it came.
        $text = json_encode($note, JSON_UNESCAPED_SLASHES);
        $on = date('Y-m-d H:i:s');
        LegacyAppHarness::db()->insert('track_api_requests', [
            'api_track_id' => 1, 'transaction_id' => 'tx-script', 'api_url' => '/api', 'requested_on' => $on,
        ]);
        $files = [];
        try {
            foreach (['requests' => $note, 'responses' => $text] as $kind => $body) {
                $day = ApiTrackingStorageUtility::dayDirectory($kind, $on);
                MiscUtility::makeDirectory($day);
                $files[] = "$day/tx-script.json";
                file_put_contents("$day/tx-script.json", json_encode($body, JSON_UNESCAPED_SLASHES));
            }
            $answer = LegacyAppHarness::runPageInProcess(
                '/admin/monitoring/show-params.php',
                [],
                self::SESSION,
                ['id' => MiscUtility::sqid(1)]
            );
        } finally {
            array_map(unlink(...), array_filter($files, is_file(...)));
        }

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringNotContainsString('<script>alert(', $answer['body']);
        foreach (['requestData' => $note, 'responseData' => $text] as $name => $body) {
            self::assertSame(1, preg_match("/const $name = (.+);\\R/", $answer['body'], $printed), $name);
            self::assertSame($body, json_decode($printed[1], true), "$name keeps its text");
        }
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
}
