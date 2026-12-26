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
 * 5.9.41 leaves Is Sample Rejected? of a new sample open until the lab answers it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleRejectedDefaultMigrationTest extends TestCase
{
    private static ?DatabaseService $db = null;
    private string $table = 'form_vl';

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->rawQuery("DELETE FROM `$this->table`");
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    /** @return array<string, array{string}> */
    public static function tables(): array
    {
        $tables = ['form_vl', 'form_eid', 'form_covid19', 'form_tb', 'form_hepatitis', 'form_cd4', 'form_generic'];
        return array_combine($tables, array_map(static fn(string $table): array => [$table], $tables));
    }

    #[DataProvider('tables')]
    public function testANewSampleHasNoAnswerAndASavedOneKeepsIts(string $table): void
    {
        $this->table = $table;
        self::$db->rawQuery("ALTER TABLE `$table` ALTER COLUMN is_sample_rejected SET DEFAULT 'no'");
        self::$db->rawQuery("INSERT INTO `$table` (unique_id) VALUES ('before')");
        self::$db->rawQuery("INSERT INTO `$table` (unique_id, is_sample_rejected) VALUES ('rejected', 'yes')");

        $this->runMigration();
        $this->runMigration();
        self::$db->rawQuery("INSERT INTO `$table` (unique_id) VALUES ('after')");

        $answers = array_column(
            self::$db->rawQuery("SELECT unique_id, is_sample_rejected FROM `$table`"),
            'is_sample_rejected',
            'unique_id'
        );
        ksort($answers);
        self::assertSame(['after' => null, 'before' => 'no', 'rejected' => 'yes'], $answers);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.41.sql');
        foreach (migration_statements($sql) as $query) {
            if (str_contains($query, 'sc_version')) {
                continue;
            }
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }
}
