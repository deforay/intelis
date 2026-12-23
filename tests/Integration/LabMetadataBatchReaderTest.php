<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\LabMetadataBatchReader;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * What the lab reads to send the STS on each metadata sync: the small tables and
 * users changed since the last sync, and its sample storage history in batches.
 *
 * The history used to go whole on a lab's first sync and on every forced one, all of
 * it held in memory at once. It now goes past a watermark on the lab's own history_id,
 * oldest first, a capped batch per run; 5.7.87 starts each lab where its last sync
 * left it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabMetadataBatchReaderTest extends TestCase
{
    private bool $booted = false;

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
        LegacyAppHarness::boot(TestRun::database('intelis_lab_metadata_batch_test'), [
            'system_config', 'global_config', 's_vlsm_instance', 'lab_storage_history',
            'instruments', 'roles', 'user_details', 'facility_details', 'instrument_controls',
        ]);
        $this->booted = true;
        LegacyAppHarness::addMigrationColumns('5.7.87', ['s_vlsm_instance']);
    }

    /** History rows with the given ids, each stored at the given time. */
    private static function history(array $storedAtById): void
    {
        foreach ($storedAtById as $id => $storedAt) {
            LegacyAppHarness::db()->insert('lab_storage_history', [
                'history_id' => $id, 'test_type' => 'vl', 'sample_unique_id' => "sample-$id",
                'volume' => 1, 'freezer_id' => 'F1', 'rack' => 1, 'box' => 1, 'position' => $id,
                'sample_status' => 'Stored', 'updated_datetime' => $storedAt, 'updated_by' => 'u1',
            ]);
        }
    }

    private static function next(mixed $sentUpTo, int $limit = 100, bool $fromStart = false): array
    {
        $rows = ContainerRegistry::get(LabMetadataBatchReader::class)
            ->next('lab_storage_history', 'history_id', $sentUpTo, $limit, $fromStart);
        return array_map(static fn(array $row): int => (int) $row['history_id'], $rows);
    }

    /**
     * History rows read by their storing time, which many rows can share, then
     * by id, past the time and id of the last row sent.
     *
     * @return list<int>
     */
    private static function nextByTime(mixed $sentUpTo, mixed $sentUpToId, int $limit): array
    {
        $rows = ContainerRegistry::get(LabMetadataBatchReader::class)
            ->next('lab_storage_history', 'updated_datetime', $sentUpTo, $limit, false, 'history_id', $sentUpToId);
        return array_map(static fn(array $row): int => (int) $row['history_id'], $rows);
    }

    /** The watermark 5.7.87 sets, read back on its own. */
    private static function seedWatermark(?string $lastMetadataSync): ?int
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'lab-instance', 'last_lab_metadata_sync' => $lastMetadataSync,
        ]);
        $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.7.87.sql');
        if (preg_match('/^UPDATE `s_vlsm_instance` i\b.*?;$/ms', $migration, $match) !== 1) {
            throw new RuntimeException('sys/migrations/5.7.87.sql no longer seeds the watermark');
        }
        $db->rawQuery($match[0]);
        $value = $db->rawQueryOne('SELECT last_lab_storage_history_id AS v FROM s_vlsm_instance')['v'] ?? null;
        return $value === null ? null : (int) $value;
    }

    /** @return list<string> */
    private static function ids(array $rows, string $key): array
    {
        $ids = array_map(static fn(array $row): string => (string) $row[$key], $rows);
        sort($ids);
        return $ids;
    }

    #[RunInSeparateProcess]
    public function testOnlyRowsChangedSinceTheLastSyncGoAndEveryRowOnTheFirst(): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $changedAt = ['before' => '2026-11-01 09:00:00', 'after' => '2026-11-03 09:00:00', 'unknown' => null];
        foreach ($changedAt as $id => $at) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $id, 'max_no_of_samples_in_a_batch' => 10,
                'updated_datetime' => $at,
            ]);
        }
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);

        $this->assertSame(
            ['after', 'unknown'],
            self::ids($reader->changed('instruments', '2026-11-02 09:00:00'), 'instrument_id')
        );
        $this->assertSame(
            ['after', 'before', 'unknown'],
            self::ids($reader->changed('instruments', null), 'instrument_id')
        );
    }

    /**
     * Every user goes, so STS reports can name whoever worked on a result: a
     * tester an import added has no login, and a user who left is inactive.
     * How a user signs in stays on the lab.
     */
    #[RunInSeparateProcess]
    public function testEveryUserGoesWithoutHowTheySignIn(): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $users = [
            'active-new' => ['login_id' => 'a', 'status' => 'active', 'updated_datetime' => '2026-11-03 09:00:00'],
            'active-old' => ['login_id' => 'b', 'status' => 'active', 'updated_datetime' => '2026-11-01 09:00:00'],
            'inactive-new' => ['login_id' => 'c', 'status' => 'inactive', 'updated_datetime' => '2026-11-03 09:00:00'],
            'no-login-new' => ['login_id' => null, 'status' => 'active', 'updated_datetime' => '2026-11-03 09:00:00'],
        ];
        foreach ($users as $id => $columns) {
            $db->insert('user_details', ['user_id' => $id, 'user_name' => $id, 'email' => "$id@lab.test",
                'password' => 'hash', 'api_token' => 'token', 'api_token_generated_datetime' => '2026-11-01 09:00:00',
                'api_token_exipiration_days' => 30, 'force_password_reset' => 1, 'app_access' => 'yes'] + $columns);
        }
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);

        $this->assertSame(
            ['active-new', 'inactive-new', 'no-login-new'],
            self::ids($reader->users('2026-11-02 09:00:00'), 'user_id')
        );
        $all = $reader->users(null);
        $this->assertSame(['active-new', 'active-old', 'inactive-new', 'no-login-new'], self::ids($all, 'user_id'));
        foreach ($all as $user) {
            $this->assertSame($user['user_id'], $user['user_name']);
            $this->assertSame($user['user_id'] . '@lab.test', $user['email']);
            $signIn = [
                'login_id', 'password', 'role_id', 'status', 'api_token', 'api_token_generated_datetime',
                'api_token_exipiration_days', 'force_password_reset', 'app_access', 'api_integration_account',
                'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
            ];
            foreach ($signIn as $column) {
                $this->assertArrayNotHasKey($column, $user, "{$user['user_id']} goes without $column");
            }
        }
    }

    #[RunInSeparateProcess]
    public function testABacklogGoesACappedBatchAtATimeAndTheNextRunCarriesOn(): void
    {
        $this->boot();
        self::history([1 => '2026-01-01', 2 => '2026-01-02', 3 => '2026-01-03', 4 => '2026-01-04', 5 => '2026-01-05']);

        $this->assertSame([1, 2], self::next(null, 2));
        $this->assertSame([3, 4], self::next(2, 2));
        $this->assertSame([5], self::next(4, 2));
        $this->assertSame([], self::next(5, 2));
    }

    /**
     * A row saved in the same second as the last sync's time, after that sync
     * read the table, goes on the next run.
     */
    #[RunInSeparateProcess]
    public function testARowSavedInTheSecondOfTheLastSyncGoes(): void
    {
        $this->boot();
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'same-second', 'machine_name' => 'A', 'max_no_of_samples_in_a_batch' => 10,
            'updated_datetime' => '2026-11-02 09:00:00',
        ]);

        $this->assertSame(
            ['same-second'],
            self::ids(
                ContainerRegistry::get(LabMetadataBatchReader::class)->changed('instruments', '2026-11-02 09:00:00'),
                'instrument_id'
            )
        );
    }

    /** The sync time and every watermark sent are saved, on this lab's own row only. */
    #[RunInSeparateProcess]
    public function testWhatTheStsAcceptedIsSaved(): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $before = [
            'last_lab_metadata_sync' => '2026-11-01 09:00:00',
            'last_instrument_activity_sync' => '2026-11-01 08:00:00', 'last_instrument_activity_id' => 10,
            'last_instrument_usage_sync' => '2026-11-01 08:30:00', 'last_instrument_usage_id' => 20,
            'last_lab_storage_history_id' => 30,
        ];
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lab-instance'] + $before);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'other-instance'] + $before);
        $saved = static fn(string $id): array => array_intersect_key(
            $db->rawQueryOne('SELECT * FROM s_vlsm_instance WHERE vlsm_instance_id = ?', [$id]),
            $before
        );
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);

        $watermarks = [
            'last_instrument_activity_sync' => '2026-11-02 08:00:00', 'last_instrument_activity_id' => 11,
            // Its second was still open, so the id goes back to empty: see nextBatch().
            'last_instrument_usage_sync' => '2026-11-02 08:30:00', 'last_instrument_usage_id' => null,
            'last_lab_storage_history_id' => 31,
        ];
        $reader->saveSent($watermarks, '2026-11-02 09:00:00', 'lab-instance');

        $this->assertEquals(['last_lab_metadata_sync' => '2026-11-02 09:00:00'] + $watermarks, $saved('lab-instance'));
        $this->assertNull($saved('lab-instance')['last_instrument_usage_id']);
        $this->assertEquals($before, $saved('other-instance'), 'another instance keeps its own');

        $reader->saveSent([], '2026-11-03 09:00:00', 'lab-instance');

        $this->assertEquals(
            ['last_lab_metadata_sync' => '2026-11-03 09:00:00'] + $watermarks,
            $saved('lab-instance'),
            'a run with no batches moves only the sync time'
        );
    }

    /**
     * A row changed while a run was under way, after it read the table, goes on
     * the next run. One the run already sent does not go again.
     */
    #[RunInSeparateProcess]
    public function testARowChangedDuringARunGoesOnTheNext(): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lab-instance']);
        $instrument = static fn(string $id, string $at) => $db->insert('instruments', [
            'instrument_id' => $id, 'machine_name' => $id, 'max_no_of_samples_in_a_batch' => 10,
            'updated_datetime' => $at,
        ]);
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);

        $instrument('already-sent', '2026-11-02 08:00:00');
        $syncStartedAt = '2026-11-02 09:00:00';
        $this->assertSame(['already-sent'], self::ids($reader->changed('instruments', null), 'instrument_id'));
        $instrument('during-the-upload', '2026-11-02 09:00:05');
        $reader->saveSent([], $syncStartedAt, 'lab-instance');

        $lastSync = $db->getValue('s_vlsm_instance', 'last_lab_metadata_sync');
        $next = $reader->changed('instruments', $lastSync);
        $this->assertSame(['during-the-upload'], self::ids($next, 'instrument_id'));
    }

    /**
     * Instrument events stored together share one time. A batch that stops
     * partway through a second goes on from the next row of that second, and a
     * second bigger than a batch still lets the sync move on.
     */
    #[RunInSeparateProcess]
    public function testABatchThatStopsInsideASecondGoesOnFromTheNextRow(): void
    {
        $this->boot();
        $t1 = '2026-11-02 09:00:00';
        $t2 = '2026-11-02 09:00:05';
        self::history([1 => $t1, 2 => $t1, 3 => $t1, 4 => $t1, 5 => $t2]);

        $this->assertSame([1, 2], self::nextByTime(null, null, 2));
        $this->assertSame([3, 4], self::nextByTime($t1, 2, 2));
        $this->assertSame([5], self::nextByTime($t1, 4, 2));
        $this->assertSame([], self::nextByTime($t2, 5, 2), 'nothing is sent twice');
    }

    private const SPEC = [
        'deltaColumn' => 'updated_datetime', 'watermark' => 'sent_time', 'limit' => 2,
        'idColumn' => 'history_id', 'idWatermark' => 'sent_id',
    ];

    /**
     * Runs nextBatch() as the sender does, each run starting from the watermarks
     * the one before it set.
     *
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $instance
     * @return list<list<int>>
     */
    private static function runs(array $spec, array &$instance, int $times, ?string $startedAt = null): array
    {
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);
        $sent = [];
        for ($i = 0; $i < $times; $i++) {
            [$rows, $watermarks] = $reader->nextBatch('lab_storage_history', $spec, $instance, false, $startedAt);
            $sent[] = array_map(static fn(array $row): int => (int) $row['history_id'], $rows);
            $instance = $watermarks + $instance;
        }
        return $sent;
    }

    /** Each run goes on from the watermarks the run before set, through a shared second. */
    #[RunInSeparateProcess]
    public function testRunsGoOnThroughASecondFromTheLastRowSent(): void
    {
        $this->boot();
        $t1 = '2026-11-02 09:00:00';
        self::history([1 => $t1, 2 => $t1, 3 => $t1, 4 => $t1, 5 => '2026-11-02 09:00:05']);
        $instance = ['sent_time' => null, 'sent_id' => null];

        $this->assertSame([[1, 2], [3, 4], [5], []], self::runs(self::SPEC, $instance, 4));
        $this->assertSame(['sent_time' => '2026-11-02 09:00:05', 'sent_id' => 5], $instance);
    }

    /** Rows revised in place go on from the last row sent once its second has ended. */
    #[RunInSeparateProcess]
    public function testRowsRevisedInPlaceGoOnPastASecondThatEnded(): void
    {
        $this->boot();
        $t1 = '2026-11-02 09:00:00';
        self::history([1 => $t1, 2 => $t1, 3 => $t1]);
        $instance = ['sent_time' => null, 'sent_id' => null];

        $this->assertSame([[1, 2], [3], []], self::runs(self::SPEC + ['revisedInPlace' => true], $instance, 3));
        $this->assertSame(['sent_time' => $t1, 'sent_id' => 3], $instance, 'a second that has ended is done');
    }

    /** Rows revised in place read the second the run began again, full batch or not. */
    #[RunInSeparateProcess]
    public function testRowsRevisedInPlaceReadAnOpenSecondAgain(): void
    {
        $this->boot();
        $t1 = '2026-11-02 09:00:00';
        self::history([1 => $t1, 2 => $t1, 3 => $t1]);
        $spec = self::SPEC + ['revisedInPlace' => true];
        $instance = ['sent_time' => null, 'sent_id' => null];

        $this->assertSame([[1, 2], [1, 2]], self::runs($spec, $instance, 2, $t1), 'the second is still open');
        $this->assertSame([[1, 2], [3]], self::runs($spec, $instance, 2, '2026-11-02 09:00:01'), 'and then ended');

        $spec['limit'] = 10;
        $instance = ['sent_time' => null, 'sent_id' => null];
        $this->assertSame([[1, 2, 3], [1, 2, 3]], self::runs($spec, $instance, 2, $t1), 'a short batch too');
    }

    /** Before 5.9.21 adds the id watermark, the table waits rather than going round. */
    #[RunInSeparateProcess]
    public function testATableWaitsForItsIdWatermark(): void
    {
        $this->boot();
        self::history([1 => '2026-11-02 09:00:00']);
        $instance = ['sent_time' => null];

        $this->assertSame([[]], self::runs(self::SPEC, $instance, 1));
        $this->assertSame(['sent_time' => null], $instance);
    }

    /**
     * A facility's contact is the STS's and is not sent back, with or without
     * a login on the lab. Every other user goes.
     */
    #[RunInSeparateProcess]
    public function testAFacilityContactFromTheStsIsNotSentBack(): void
    {
        $this->boot();
        $db = ContainerRegistry::get(DatabaseService::class);
        $db->rawQuery('DELETE FROM user_details');
        $db->insert('user_details', ['user_id' => 'sts-contact', 'user_name' => 'Contact']);
        $db->insert('user_details', ['user_id' => 'lab-contact', 'user_name' => 'Lab', 'login_id' => 'lab']);
        $db->insert('user_details', ['user_id' => 'tester', 'user_name' => 'Imported Tester']);
        $db->insert('user_details', ['user_id' => 'lab-user', 'user_name' => 'Lab User', 'login_id' => 'user']);
        $db->rawQuery("INSERT INTO facility_details (facility_id, facility_name, facility_type, contact_person)
            VALUES (1, 'Clinic', 1, 'sts-contact'), (2, 'Lab', 2, 'lab-contact')");

        $sent = array_column(ContainerRegistry::get(LabMetadataBatchReader::class)->users(null), 'user_id');
        sort($sent);

        $this->assertSame(['lab-user', 'tester'], $sent);
    }

    /**
     * The STS replaces an instrument's controls with the ones sent, so a
     * changed control sends all of its instrument's controls.
     */
    #[RunInSeparateProcess]
    public function testAChangedControlSendsAllOfItsInstrumentsControls(): void
    {
        $this->boot();
        $db = ContainerRegistry::get(DatabaseService::class);
        $db->rawQuery("INSERT INTO instrument_controls (test_type, instrument_id, updated_datetime) VALUES
            ('vl', 'i-1', '2026-11-02 09:00:00'), ('eid', 'i-1', '2026-11-02 09:00:01'),
            ('vl', 'i-2', '2026-11-02 08:00:00')");

        $rows = ContainerRegistry::get(LabMetadataBatchReader::class)
            ->changed('instrument_controls', '2026-11-02 09:00:01');
        $sent = array_map(static fn(array $row): string => $row['instrument_id'] . ':' . $row['test_type'], $rows);
        sort($sent);

        $this->assertSame(['i-1:eid', 'i-1:vl'], $sent);
    }

    /**
     * Deleted controls leave no row to send, so the instrument is listed
     * instead: a changed one with no controls, and on a forced sync every one.
     */
    #[RunInSeparateProcess]
    public function testAnInstrumentWhoseControlsWereDeletedIsListed(): void
    {
        $this->boot();
        $db = ContainerRegistry::get(DatabaseService::class);
        $changed = '2026-11-03 09:00:00';
        foreach (['i-1' => $changed, 'i-2' => $changed, 'i-old' => '2026-11-01 09:00:00'] as $id => $at) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $id, 'max_no_of_samples_in_a_batch' => 10,
                'updated_datetime' => $at,
            ]);
        }
        $db->rawQuery("INSERT INTO instrument_controls (test_type, instrument_id) VALUES
            ('vl', 'i-1'), ('eid', 'i-1'), ('vl', 'i-2')");
        $reader = ContainerRegistry::get(LabMetadataBatchReader::class);
        $lastSync = '2026-11-02 09:00:00';

        $this->assertSame([], $reader->instrumentsWithoutControls($lastSync));

        $db->rawQuery("DELETE FROM instrument_controls WHERE instrument_id = 'i-1' AND test_type = 'eid'");
        $this->assertSame([], $reader->instrumentsWithoutControls($lastSync), 'one control is left');

        $db->rawQuery("DELETE FROM instrument_controls WHERE instrument_id = 'i-1'");
        $this->assertSame(['i-1'], $reader->instrumentsWithoutControls($lastSync));
        $this->assertSame(['i-1', 'i-old'], $reader->instrumentsWithoutControls(null), 'a forced sync');
    }

    /** Before the lab kept an id, the last second is read again rather than skipped. */
    #[RunInSeparateProcess]
    public function testWithoutAnIdTheLastSecondIsReadAgain(): void
    {
        $this->boot();
        self::history([1 => '2026-11-02 09:00:00', 2 => '2026-11-02 09:00:00', 3 => '2026-11-02 09:00:05']);

        $this->assertSame([1, 2, 3], self::nextByTime('2026-11-02 09:00:00', null, 10));
    }

    #[RunInSeparateProcess]
    public function testRowsGoInTheOrderTheLabWroteThemWhateverTheirTimes(): void
    {
        $this->boot();
        // A clock set back between two storings: the id still orders them.
        self::history([7 => '2026-03-01', 8 => '2025-12-31', 9 => '2026-03-02']);

        $this->assertSame([7, 8, 9], self::next(null));
        $this->assertSame([8, 9], self::next(7));
    }

    #[RunInSeparateProcess]
    public function testAForcedSyncStartsOverFromTheFirstRowButStaysCapped(): void
    {
        $this->boot();
        self::history([1 => '2026-01-01', 2 => '2026-01-02', 3 => '2026-01-03']);

        $this->assertSame([1, 2], self::next(3, 2, fromStart: true));
    }

    #[RunInSeparateProcess]
    public function testTheUpgradeStartsALabWhereItsLastSyncLeftIt(): void
    {
        $this->boot();
        self::history([1 => '2026-01-01 08:00:00', 2 => '2026-01-02 09:00:00', 3 => '2026-01-03 10:00:00']);

        $watermark = self::seedWatermark('2026-01-02 09:00:00');

        $this->assertSame(2, $watermark);
        $this->assertSame([3], self::next($watermark));
    }

    #[RunInSeparateProcess]
    public function testTheUpgradeNeverSkipsARowTheLastSyncDidNotSend(): void
    {
        $this->boot();
        // A clock set back: row 7 came after the last sync, row 8 carries an earlier
        // time. The newest row sent is 8, but 7 was never sent.
        self::history([6 => '2026-01-10', 7 => '2026-03-01', 8 => '2025-12-31', 9 => '2026-03-02']);

        $watermark = self::seedWatermark('2026-01-15 00:00:00');

        $this->assertSame(6, $watermark);
        $this->assertSame([7, 8, 9], self::next($watermark));
    }

    #[RunInSeparateProcess]
    public function testALabWithNothingUnsentStartsAfterItsNewestRow(): void
    {
        $this->boot();
        self::history([1 => '2026-01-01', 2 => '2026-01-02']);

        $this->assertSame(2, self::seedWatermark('2026-01-15 00:00:00'));
    }

    #[RunInSeparateProcess]
    public function testALabThatNeverSyncedStartsFromTheFirstRow(): void
    {
        $this->boot();
        self::history([1 => '2026-01-01', 2 => '2026-01-02']);

        $watermark = self::seedWatermark(null);

        $this->assertNull($watermark);
        $this->assertSame([1, 2], self::next($watermark));
    }

    #[RunInSeparateProcess]
    public function testALabWhoseHistoryAllCameAfterItsLastSyncSendsAllOfIt(): void
    {
        $this->boot();
        self::history([1 => '2026-02-01', 2 => '2026-02-02']);

        $watermark = self::seedWatermark('2026-01-15 00:00:00');

        $this->assertSame(0, $watermark);
        $this->assertSame([1, 2], self::next($watermark));
    }
}
