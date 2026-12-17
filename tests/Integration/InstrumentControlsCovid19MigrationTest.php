<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.20 saves every COVID-19 instrument control row as covid19.
 *
 * A row saved as covid-19 moves to covid19. Where an instrument has both rows,
 * the one saved last stays, and its covid19 row when both were saved at the
 * same time. Other tests' rows stay.
 *
 * The file's instrument_controls statements run through bin/migrate.php's own
 * functions, as the runner runs them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentControlsCovid19MigrationTest extends TestCase
{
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
        self::$db->rawQuery('DELETE FROM instrument_controls');
    }

    public function testAnOlderCovid19RowMovesToTheNewSpelling(): void
    {
        $this->control('i-old', 'covid-19', 3);
        $this->control('i-old', 'vl', 5);

        $this->runMigration();

        self::assertSame(['covid19' => 3, 'vl' => 5], $this->counts('i-old'));
    }

    public function testTheRowSavedLastStaysWhenAnInstrumentHasBoth(): void
    {
        $this->control('i-old-newer', 'covid-19', 4, '2026-10-02 08:00:00');
        $this->control('i-old-newer', 'covid19', 0, '2026-10-01 08:00:00');
        $this->control('i-new-newer', 'covid-19', 1, '2026-10-01 08:00:00');
        $this->control('i-new-newer', 'covid19', 2, '2026-10-02 08:00:00');
        $this->control('i-same-time', 'covid-19', 7, '2026-10-01 08:00:00');
        $this->control('i-same-time', 'covid19', 8, '2026-10-01 08:00:00');
        $this->control('i-no-dates', 'covid-19', 9, null);
        $this->control('i-no-dates', 'covid19', 10, null);
        // A row with no date was saved before any dated row.
        $this->control('i-old-dated', 'covid-19', 11, '2026-10-01 08:00:00');
        $this->control('i-old-dated', 'covid19', 12, null);
        $this->control('i-new-dated', 'covid-19', 13, null);
        $this->control('i-new-dated', 'covid19', 14, '2026-10-01 08:00:00');
        // Another instrument's covid19 row does not make this one's go.
        $this->control('i-only-old', 'covid-19', 5);
        $this->control('i-other', 'covid19', 6);

        $this->runMigration();

        self::assertSame(['covid19' => 4], $this->counts('i-old-newer'));
        self::assertSame(['covid19' => 2], $this->counts('i-new-newer'));
        self::assertSame(['covid19' => 8], $this->counts('i-same-time'));
        self::assertSame(['covid19' => 10], $this->counts('i-no-dates'));
        self::assertSame(['covid19' => 11], $this->counts('i-old-dated'));
        self::assertSame(['covid19' => 14], $this->counts('i-new-dated'));
        self::assertSame(['covid19' => 5], $this->counts('i-only-old'));
        self::assertSame(['covid19' => 6], $this->counts('i-other'));
    }

    /**
     * STS replaces an instrument's controls with the rows the sync sends, and
     * the sync sends rows changed since the last one. A renamed instrument's
     * other rows are sent too, or STS would drop them.
     */
    public function testEveryRowOfARenamedInstrumentIsMarkedChanged(): void
    {
        $synced = '2026-10-01 08:00:00';
        $this->control('i-old', 'covid-19', 3, $synced);
        $this->control('i-old', 'vl', 5, $synced);
        $this->control('i-untouched', 'covid19', 6, $synced);
        $this->control('i-untouched', 'eid', 7, $synced);

        $this->runMigration();

        self::assertSame(['covid19', 'vl'], $this->rowsSentAfter('i-old', $synced), 'both rows of i-old are sent');
        self::assertSame([], $this->rowsSentAfter('i-untouched', $synced));

        // One sync sends both rows: they carry one date, so the sync after it sends neither.
        $dates = array_unique(array_map(
            static fn(array $row): ?string => $row['updated_datetime'],
            self::$db->rawQuery('SELECT updated_datetime FROM instrument_controls WHERE instrument_id = ?', ['i-old'])
        ));
        self::assertCount(1, $dates, 'both rows of i-old carry one date');
        $date = reset($dates);
        self::assertNotNull($date);
        self::assertSame([], $this->rowsSentAfter('i-old', (string) $date));
    }

    public function testRunningItAgainChangesNothing(): void
    {
        $this->control('i-old', 'covid-19', 3);

        $this->runMigration();
        $this->runMigration();

        self::assertSame(['covid19' => 3], $this->counts('i-old'));
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.20.sql');

        $ran = 0;
        foreach (migration_statements($sql) as $query) {
            if (!str_contains($query, '`instrument_controls`')) {
                continue;
            }
            $ran++;
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
        self::assertSame(3, $ran, 'the migration has its two deletes and its update');
    }

    private function control(
        string $instrumentId,
        string $testType,
        int $inHouse,
        ?string $updated = '2026-10-01 08:00:00'
    ): void {
        self::$db->insert('instrument_controls', [
            'instrument_id' => $instrumentId,
            'test_type' => $testType,
            'number_of_in_house_controls' => $inHouse,
            'number_of_manufacturer_controls' => $inHouse + 100,
            'number_of_calibrators' => $inHouse + 200,
            'updated_datetime' => $updated,
        ]);
    }

    /**
     * The test types of the instrument's rows the next sync sends after a sync
     * at $lastSync, by LabMetadataBatchReader's own condition.
     *
     * @return list<string>
     */
    private function rowsSentAfter(string $instrumentId, string $lastSync): array
    {
        $rows = self::$db->rawQuery(
            'SELECT test_type FROM instrument_controls
             WHERE instrument_id = ? AND (updated_datetime > ? OR updated_datetime IS NULL) ORDER BY test_type',
            [$instrumentId, $lastSync]
        );
        return array_map(static fn(array $row): string => (string) $row['test_type'], $rows);
    }

    /**
     * Each row is seeded with manufacturer controls 100 and calibrators 200
     * above its in-house count, so a row keeps all three counts or this fails.
     *
     * @return array<string, int> in-house control count by test type
     */
    private function counts(string $instrumentId): array
    {
        $rows = self::$db->rawQuery(
            'SELECT test_type, number_of_in_house_controls, number_of_manufacturer_controls, number_of_calibrators
             FROM instrument_controls
             WHERE instrument_id = ? ORDER BY test_type',
            [$instrumentId]
        );
        $counts = [];
        foreach ($rows as $row) {
            $inHouse = (int) $row['number_of_in_house_controls'];
            self::assertSame($inHouse + 100, (int) $row['number_of_manufacturer_controls'], 'manufacturers kept');
            self::assertSame($inHouse + 200, (int) $row['number_of_calibrators'], 'calibrators kept');
            $counts[(string) $row['test_type']] = $inHouse;
        }
        return $counts;
    }
}
