<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.5 removes the empty rows a double save left under one manifest code.
 *
 * Rows of one code, module, type and lab are one manifest, and its newest row
 * is kept. An older row goes only when no sample of any module is on it and its
 * status is pending or the kept row's. Its print and change history first moves
 * to the kept row. Everything else stays as it was.
 *
 * The file is run through bin/migrate.php's own functions, as the runner does.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ManifestDedupeMigrationTest extends TestCase
{
    /** Each form table, its primary key, and the columns a row needs. */
    private const FORMS = [
        'vl' => ['form_vl', 'vl_sample_id', ['vlsm_instance_id' => 't', 'result_status' => 9]],
        'eid' => ['form_eid', 'eid_id', ['vlsm_instance_id' => 't', 'result_status' => 9]],
        'covid19' => ['form_covid19', 'covid19_id', ['result_status' => 9]],
        'hepatitis' => ['form_hepatitis', 'hepatitis_id', ['result_status' => 9]],
        'tb' => ['form_tb', 'tb_id', ['sample_code_key' => 1, 'result_status' => 9]],
        'cd4' => ['form_cd4', 'cd4_id', ['vlsm_instance_id' => 't', 'result_status' => 9]],
        'generic-tests' => ['form_generic', 'sample_id', [
            'vlsm_instance_id' => 't', 'request_created_by' => 'u1', 'result_status' => 9,
        ]],
    ];

    private const PRINTED_A = ['date' => '2025-11-05 09:07:37', 'printedBy' => 'u1'];
    private const PRINTED_B = ['date' => '2025-11-25 10:40:14', 'printedBy' => 'u1'];
    private const PRINTED_C = ['date' => '2025-11-26 08:00:00', 'printedBy' => 'u2'];
    private const CHANGED = ['date' => '2026-02-03 10:11:02', 'reason' => 'Out of reagent', 'changedBy' => 'u3'];

    private static ?DatabaseService $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        self::$db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::FORMS as [$table]) {
            self::$db->rawQuery("DELETE FROM `$table`");
        }
        self::$db->rawQuery('DELETE FROM specimen_manifests');
    }

    protected function tearDown(): void
    {
        self::$db?->rawQuery('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function testAnEmptyOlderRowGoesAndTheOthersStay(): void
    {
        $emptyOld = $this->manifest('M-DOUBLE');
        $kept = $this->manifest('M-DOUBLE');
        $this->sample('vl', $kept);
        // The same code for another lab, or another module, is another manifest.
        $otherLab = $this->manifest('M-DOUBLE', lab: 6);
        $otherModule = $this->manifest('M-DOUBLE', module: 'eid');
        // Rows with no code are not one manifest.
        $blankA = $this->manifest('');
        $blankB = $this->manifest('');
        // A manifest of no lab is still one manifest.
        $noLabOld = $this->manifest('M-NOLAB', lab: null);
        $noLabKept = $this->manifest('M-NOLAB', lab: null);

        $this->runMigration();

        self::assertSame(
            [$kept, $otherLab, $otherModule, $blankA, $blankB, $noLabKept],
            $this->manifestIds(),
            "removed: $emptyOld, $noLabOld"
        );
        // A second run changes nothing.
        $this->runMigration();
        self::assertSame([$kept, $otherLab, $otherModule, $blankA, $blankB, $noLabKept], $this->manifestIds());
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::FORMS) as $module) {
            yield $module => [$module];
        }
    }

    /** A sample of any module on an older row keeps that row, and the sample stays on it. */
    #[DataProvider('modules')]
    public function testAnOlderRowWithASampleStays(string $module): void
    {
        $old = $this->manifest('M-HELD', module: $module);
        $kept = $this->manifest('M-HELD', module: $module);
        $sample = $this->sample($module, $old);

        $this->runMigration();

        self::assertSame([$old, $kept], $this->manifestIds());
        [$table, $primaryKey] = self::FORMS[$module];
        self::assertSame($old, (int) self::$db->rawQueryOne(
            "SELECT sample_package_id FROM `$table` WHERE `$primaryKey` = ?",
            [$sample]
        )['sample_package_id']);
    }

    /** A status further on than the kept row's is not lost. */
    public function testAnOlderRowFurtherOnStays(): void
    {
        $dispatched = $this->manifest('M-SENT', status: 'dispatch');
        $kept = $this->manifest('M-SENT');
        $receivedOld = $this->manifest('M-RECEIVED', status: 'received');
        $receivedKept = $this->manifest('M-RECEIVED', status: 'received');

        $this->runMigration();

        self::assertSame([$dispatched, $kept, $receivedKept], $this->manifestIds(), "removed: $receivedOld");
    }

    /** The history of a removed row moves to the kept row, once. */
    public function testTheHistoryOfARemovedRowMovesToTheKeptRow(): void
    {
        $old = $this->manifest('M-PRINTED', printed: [self::PRINTED_A, self::PRINTED_B], changed: [self::CHANGED]);
        $kept = $this->manifest('M-PRINTED', printed: [self::PRINTED_B, self::PRINTED_C]);

        $this->runMigration();
        $this->runMigration();

        self::assertSame([$kept], $this->manifestIds(), "removed: $old");
        $row = self::$db->rawQueryOne(
            'SELECT manifest_print_history p, manifest_change_history c FROM specimen_manifests WHERE manifest_id = ?',
            [$kept]
        );
        self::assertEquals([self::PRINTED_A, self::PRINTED_B, self::PRINTED_C], json_decode((string) $row['p'], true));
        self::assertEquals([self::CHANGED], json_decode((string) $row['c'], true));
    }

    /**
     * A row whose history did not reach the kept row stays: a run cut short
     * between the merge and the delete loses nothing.
     */
    public function testTheDeleteWaitsForThePrintHistoryToMove(): void
    {
        $old = $this->manifest('M-PRINTED', printed: [self::PRINTED_A]);
        $kept = $this->manifest('M-PRINTED');

        $this->runMigration(onlyTheDelete: true);

        self::assertSame([$old, $kept], $this->manifestIds());
    }

    public function testTheDeleteWaitsForTheChangeHistoryToMove(): void
    {
        $old = $this->manifest('M-CHANGED', changed: [self::CHANGED]);
        $kept = $this->manifest('M-CHANGED');

        $this->runMigration(onlyTheDelete: true);

        self::assertSame([$old, $kept], $this->manifestIds());
    }

    /** One print of two older rows, printed together, moves as one entry. */
    public function testAnEntryOnTwoOlderRowsMovesOnce(): void
    {
        $this->manifest('M-TRIPLE', printed: [self::PRINTED_A]);
        $this->manifest('M-TRIPLE', printed: [self::PRINTED_A]);
        $kept = $this->manifest('M-TRIPLE');

        $this->runMigration();

        self::assertSame([$kept], $this->manifestIds());
        self::assertEquals([self::PRINTED_A], json_decode((string) self::$db->rawQueryOne(
            'SELECT manifest_print_history p FROM specimen_manifests WHERE manifest_id = ?',
            [$kept]
        )['p'], true));
    }

    /** A history that is not a list is left alone, with its row. */
    public function testARowWithAHistoryThatIsNotAListStays(): void
    {
        $old = $this->manifest('M-ODD');
        self::$db->rawQuery(
            'UPDATE specimen_manifests SET manifest_print_history = ? WHERE manifest_id = ?',
            ['{"date": "2025-11-05"}', $old]
        );
        $kept = $this->manifest('M-ODD');

        $this->runMigration();

        self::assertSame([$old, $kept], $this->manifestIds());
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function histories(): iterable
    {
        yield 'print history' => ['manifest_print_history', 'printed', self::PRINTED_A];
        yield 'change history' => ['manifest_change_history', 'changed', self::CHANGED];
    }

    /**
     * A kept row's history that is not a list is left alone too: the older
     * row's entries do not turn it into one, and the older row stays.
     *
     * @param array<string, string> $entry
     */
    #[DataProvider('histories')]
    public function testAKeptRowWithAHistoryThatIsNotAListIsLeftAlone(
        string $column,
        string $argument,
        array $entry
    ): void {
        $old = $this->manifest('M-KEPT-ODD', ...[$argument => [$entry]]);
        $kept = $this->manifest('M-KEPT-ODD');
        self::$db->rawQuery(
            "UPDATE specimen_manifests SET `$column` = ? WHERE manifest_id = ?",
            ['{"date": "2025-11-05"}', $kept]
        );

        $this->runMigration();

        self::assertSame([$old, $kept], $this->manifestIds());
        self::assertSame(['date' => '2025-11-05'], json_decode((string) self::$db->rawQueryOne(
            "SELECT `$column` h FROM specimen_manifests WHERE manifest_id = ?",
            [$kept]
        )['h'], true));
    }

    private function runMigration(bool $onlyTheDelete = false): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.5.sql');

        foreach (migration_statements($sql) as $query) {
            if ($onlyTheDelete && !str_starts_with(ltrim($query), 'DELETE')) {
                continue;
            }
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }

    /** @return list<int> */
    private function manifestIds(): array
    {
        return array_map('intval', array_column(
            self::$db->rawQuery('SELECT manifest_id FROM specimen_manifests ORDER BY manifest_id'),
            'manifest_id'
        ));
    }

    /**
     * @param list<array<string, string>>|null $printed
     * @param list<array<string, string>>|null $changed
     */
    private function manifest(
        string $code,
        string $module = 'vl',
        ?int $lab = 5,
        string $status = 'pending',
        ?array $printed = null,
        ?array $changed = null
    ): int {
        self::$db->insert('specimen_manifests', [
            'manifest_code' => $code,
            'module' => $module,
            'manifest_type' => 'collection',
            'lab_id' => $lab,
            'manifest_status' => $status,
            'manifest_print_history' => $printed === null ? null : json_encode($printed),
            'manifest_change_history' => $changed === null ? null : json_encode($changed),
        ]);
        return (int) self::$db->getInsertId();
    }

    private function sample(string $module, int $manifestId): int
    {
        [$table, , $required] = self::FORMS[$module];
        $saved = self::$db->insert($table, $required + [
            'unique_id' => 'dedupe-' . bin2hex(random_bytes(4)),
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_package_id' => $manifestId,
            'sample_collection_date' => '2026-09-01 10:00:00',
        ]);
        self::assertNotFalse($saved, "a $table row is seeded: " . self::$db->getLastError());
        return (int) self::$db->getInsertId();
    }
}
