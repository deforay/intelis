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
 * 5.9.6 removes the Custom Tests "Send Result Mail" menu entry with its pages.
 *
 * The entry opened the old mail page, whose form posted to an empty page, so it
 * sent nothing. "E-mail Test Result" sends Custom Tests results and stays.
 *
 * The menu rows are the ones sql/init.sql installs, and the file is run through
 * bin/migrate.php's own functions, as the runner does.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GenericMailMenuMigrationTest extends TestCase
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
    }

    public function testEveryCustomTestsMenuEntryOpensAPage(): void
    {
        $this->runMigration();
        $this->runMigration();

        $missing = [];
        foreach ($this->customTestsLinks() as $link) {
            $path = dirname(__DIR__, 2) . '/app' . strtok($link, '?');
            if (!is_file($path)) {
                $missing[] = $link;
            }
        }
        self::assertSame([], $missing, 'a menu entry opens a page that is not there');
        self::assertContains('/generic-tests/results/email-results.php', $this->customTestsLinks());
    }

    /** @return list<string> */
    private function customTestsLinks(): array
    {
        return array_column(self::$db->rawQuery(
            "SELECT link FROM s_app_menu
              WHERE status = 'active' AND link LIKE '/generic-tests/%'"
        ), 'link');
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.6.sql');

        foreach (migration_statements($sql) as $query) {
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }
}
