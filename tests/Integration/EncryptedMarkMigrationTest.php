<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\CommonService;
use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.37 takes the encrypted mark off a row whose patient is plain text, and gives an
 * encrypted name room on VL and CD4. The runner's own functions run the file.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EncryptedMarkMigrationTest extends TestCase
{
    private const array COLUMNS = ['patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name'];

    /** Its column length before 5.9.37. */
    private const array WIDENED = ['form_vl' => 100, 'form_cd4' => 64];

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
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $this->setForm('1');
        foreach (self::WIDENED as $table => $length) {
            $this->setLength($table, $length);
        }
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        foreach (self::tables() as [$table]) {
            self::$db->rawQuery("DELETE FROM `$table`");
        }
        $this->setForm(null);
        foreach (array_keys(self::WIDENED) as $table) {
            $this->setLength($table, 512);
        }
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    /** @return iterable<string, array{string, string, string}> table, patient ID and name columns */
    public static function tables(): iterable
    {
        yield 'VL' => ['form_vl', 'patient_art_no', 'patient_first_name'];
        yield 'CD4' => ['form_cd4', 'patient_art_no', 'patient_last_name'];
        yield 'EID child' => ['form_eid', 'child_id', 'child_name'];
        yield 'EID mother' => ['form_eid', 'mother_id', 'mother_surname'];
        yield 'COVID-19' => ['form_covid19', 'patient_id', 'patient_name'];
        yield 'hepatitis' => ['form_hepatitis', 'patient_id', 'patient_surname'];
        yield 'TB' => ['form_tb', 'patient_id', 'patient_name'];
        yield 'Custom Tests' => ['form_generic', 'patient_id', 'patient_middle_name'];
        yield 'patients' => ['patients', 'patient_code', 'patient_last_name'];
    }

    #[DataProvider('tables')]
    public function testOnlyARowOfPlainTextLosesItsMark(string $table, string $id, string $name): void
    {
        $key = str_repeat('k', 32);
        $secret = CommonService::encrypt('Example', $key);
        $rows = [
            'plain' => ['yes', 'P-1', 'Example Name'],
            'no name' => ['yes', 'P-2', null],
            'encrypted' => ['yes', CommonService::encrypt('P-3', $key), $secret],
            'only the ID encrypted' => ['yes', CommonService::encrypt('P-4', $key), ''],
            'only the name encrypted' => ['yes', 'P-5', $secret],
            'cut by the short column' => ['yes', 'P-6', substr(CommonService::encrypt('A long name', $key), 0, 64)],
            'not marked' => ['no', 'P-7', 'Example'],
            'never marked' => [null, 'P-8', 'Example'],
        ];
        $codes = $table === 'patients' ? 'system_patient_code' : 'unique_id';
        foreach (array_keys($rows) as $i => $row) {
            [$mark, $patientId, $patientName] = $rows[$row];
            self::$db->rawQuery(
                "INSERT INTO `$table` (`$codes`, `is_encrypted`, `$id`, `$name`) VALUES (?, ?, ?, ?)",
                ["row-$i", $mark, $patientId, $patientName]
            );
        }

        $this->runMigration();
        $this->runMigration();

        $saved = self::$db->rawQuery(
            "SELECT `is_encrypted` AS mark, `$id` AS id, `$name` AS name FROM `$table` ORDER BY `$codes`"
        );
        $expected = $rows;
        $expected['plain'][0] = $expected['no name'][0] = 'no';
        self::assertSame(array_values($expected), array_map(array_values(...), $saved));
    }

    public function testALongEncryptedNameFitsAndTheListIndexesStay(): void
    {
        $this->runMigration();

        $key = str_repeat('k', 32);
        $name = str_repeat('é', 70);
        foreach (array_keys(self::WIDENED) as $table) {
            foreach (self::COLUMNS as $column) {
                self::$db->rawQuery("DELETE FROM `$table`");
                $secret = CommonService::encrypt($name, $key);
                self::$db->rawQuery("INSERT INTO `$table` (`$column`) VALUES (?)", [$secret]);
                $saved = self::$db->rawQueryOne("SELECT `$column` AS v FROM `$table`")['v'];
                self::assertSame($name, CommonService::decrypt($saved, $key), "$table.$column");
            }
            $indexes = array_column(self::$db->rawQuery("SHOW INDEX FROM `$table`"), 'Key_name');
            self::assertContains('art_no_shown', $indexes);
            self::assertContains('first_name_shown', $indexes);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function encryptedColumns(): iterable
    {
        $parts = ['patient_first_name', 'patient_middle_name', 'patient_last_name'];
        $names = ['patient_id', 'patient_name', 'patient_surname'];
        $child = ['child_id', 'child_name', 'child_surname', 'mother_id', 'mother_name', 'mother_surname'];
        yield 'VL' => ['form_vl', ['patient_art_no', ...$parts]];
        yield 'CD4' => ['form_cd4', ['patient_art_no', ...$parts]];
        yield 'EID' => ['form_eid', $child];
        yield 'COVID-19' => ['form_covid19', $names];
        yield 'hepatitis' => ['form_hepatitis', $names];
        yield 'TB' => ['form_tb', $names];
        yield 'Custom Tests' => ['form_generic', ['patient_id', ...$parts]];
        yield 'patients' => ['patients', ['patient_code', ...$parts]];
    }

    /** @param list<string> $columns */
    #[DataProvider('encryptedColumns')]
    public function testOneEncryptedColumnKeepsTheMark(string $table, array $columns): void
    {
        $code = $table === 'patients' ? 'system_patient_code' : 'unique_id';
        $secret = CommonService::encrypt('a', str_repeat('k', 32));
        foreach ($columns as $column) {
            self::$db->rawQuery(
                "INSERT INTO `$table` (`$code`, `is_encrypted`, `$column`) VALUES (?, 'yes', ?)",
                [$column, $secret]
            );
        }

        $this->runMigration();

        $marks = self::$db->rawQuery("SELECT `$code` AS code, `is_encrypted` AS mark FROM `$table`");
        self::assertEqualsCanonicalizing($columns, array_column($marks, 'code'));
        self::assertSame(['yes'], array_values(array_unique(array_column($marks, 'mark'))));
    }

    /** There the option hides these patients on purpose. */
    #[DataProvider('tables')]
    public function testTheMarksOfForm4Stay(string $table, string $id, string $name): void
    {
        $this->setForm('4');
        $code = $table === 'patients' ? 'system_patient_code' : 'unique_id';
        self::$db->rawQuery(
            "INSERT INTO `$table` (`$code`, `is_encrypted`, `$id`, `$name`) VALUES ('row', 'yes', 'P-1', 'Example')"
        );

        $this->runMigration();

        self::assertSame('yes', self::$db->rawQueryOne("SELECT is_encrypted FROM `$table`")['is_encrypted']);
    }

    /** 5.2.4 gave form_vl 512 characters, and an instance may still have them. */
    public function testAWiderColumnKeepsItsLengthAndItsText(): void
    {
        $this->setLength('form_vl', 512);
        $text = CommonService::encrypt(str_repeat('n', 300), str_repeat('k', 32));
        self::$db->rawQuery('INSERT INTO form_vl (is_encrypted, patient_first_name) VALUES (?, ?)', ['yes', $text]);

        $this->runMigration();

        self::assertSame(
            ['is_encrypted' => 'yes', 'patient_first_name' => $text],
            self::$db->rawQueryOne('SELECT is_encrypted, patient_first_name FROM form_vl')
        );
    }

    private function setForm(?string $form): void
    {
        self::$db->rawQuery("DELETE FROM global_config WHERE name = 'vl_form'");
        self::$db->rawQuery(
            "INSERT INTO global_config (display_name, name, value) VALUES ('Form', 'vl_form', ?)",
            [$form]
        );
    }

    private function setLength(string $table, int $length): void
    {
        $changes = array_map(
            static fn(string $column): string => "MODIFY `$column` varchar($length) DEFAULT NULL",
            self::COLUMNS
        );
        self::$db->rawQuery("ALTER TABLE `$table` " . implode(', ', $changes));
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.37.sql');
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
