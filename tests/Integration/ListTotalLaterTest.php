<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Services\DatabaseService;
use App\Utilities\ListTotal;
use App\Utilities\WebSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The VL print list gives its rows without counting, and its total in a second
 * request that reads no rows. Together they give what one request gives.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ListTotalLaterTest extends TestCase
{
    private const string PAGE = '/vl/results/get-results-for-print.php';

    /** @return array<string, array{array<string, string>, int, int, bool}> */
    public static function requests(): array
    {
        return [
            'the rows, without a count' => [['countLater' => '1'], 2, 0, true],
            // The table repeats its request, so "countLater" is still in it.
            'the total, without rows' => [['countLater' => '1', 'countOnly' => '1'], 0, 3, false],
            'the last page, which gives its own total' =>
                [['countLater' => '1', 'iDisplayStart' => '2'], 1, 3, false],
            'both, as any other list' => [[], 2, 3, false],
        ];
    }

    /** @param array<string, string> $flags */
    #[RunInSeparateProcess]
    #[DataProvider('requests')]
    public function testTheRowsAndTheTotalComeApart(array $flags, int $rows, int $total, bool $later): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once __DIR__ . '/../Support/SentListHeaders.php';
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_list_total_later_test'),
            [...ListingSortProbe::tablesFor(self::PAGE), 'instruments']
        );
        LegacyAppHarness::seedDefaults('r_sample_status');
        LegacyAppHarness::withSession(['roleId' => 1]);
        for ($id = 1; $id <= 3; $id++) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL000$id", 'result' => '20',
                'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1, 'result_status' => ACCEPTED,
                'last_modified_datetime' => '2026-12-01 10:00:00',
            ]);
        }
        try {
            [$json, $body] = ListingSortProbe::post(
                self::PAGE,
                $flags + ['iDisplayLength' => '2'] + ListingSortProbe::FIRST_COLUMN_SORT
            );
            self::assertIsArray($json, "Page did not return JSON: $body");
            self::assertCount($rows, $json['aaData']);
            self::assertSame($total, (int) $json['iTotalDisplayRecords']);
            $said = in_array(ListTotal::HEADER . ': later', $GLOBALS['sentListHeaders'] ?? [], true);
            self::assertSame($later, $said, 'the answer says when its total is still to come');
        } finally {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testAPrintMakesTheServerCountAgain(): void
    {
        $db = $this->databaseWithSession();
        $sql = "SELECT s.SCHEMA_NAME FROM SCHEMATA AS s WHERE s.SCHEMA_NAME = 'information_schema' LIMIT 0,10";
        $total = static fn(): int => $db->getDataAndCount($sql)[1];

        self::assertSame(1, $total());
        $key = (string) array_key_first($_SESSION['queryCounters']);
        $_SESSION['queryCounters'][$key]['count'] = 99;
        self::assertSame(99, $total(), 'the total is kept for the next page');

        // The rows alone drop the old total too: the page may need no count.
        $_POST = ['countAgain' => '1', 'countLater' => '1'];
        $total();
        $_POST = [];
        self::assertSame(1, $total());
        self::assertSame(1, $_SESSION['queryCounters'][$key]['count'], 'the new total is kept');
        self::assertGreaterThan(0, $_SESSION['countsForgottenAt'], 'a count still running is not kept');
    }

    #[RunInSeparateProcess]
    public function testACountFromBeforeAPrintIsNotKept(): void
    {
        $db = $this->databaseWithSession();
        // A print that comes after this count starts.
        $_SESSION['countsForgottenAt'] = microtime(true) + 60;

        $db->getDataAndCount('SELECT s.SCHEMA_NAME FROM SCHEMATA AS s LIMIT 0,1');

        self::assertSame([], $_SESSION['queryCounters'] ?? []);
    }

    /** The session's id may be renewed at the start of the same request: the user stays signed in. */
    #[RunInSeparateProcess]
    public function testACountLeavesTheSearchOfAnotherTabForItsExport(): void
    {
        $db = $this->databaseWithSession();
        $_SESSION = ['userId' => 'u1', 'list' => 'SELECT 2', 'note' => 'before'];
        session_write_close();
        session_start();
        session_regenerate_id(false);
        $_POST = ['countLater' => '1', 'countOnly' => '1'];
        $sql = 'SELECT s.SCHEMA_NAME FROM SCHEMATA AS s';

        WebSession::rememberSearches();
        $_SESSION['list'] = $sql;
        $_SESSION['note'] = 'after';
        [, $total] = $db->getDataAndCount("$sql LIMIT 0,1");
        WebSession::keepCount('list', "$sql LIMIT 0,1", $total);

        self::assertGreaterThan(0, $total);
        self::assertSame('SELECT 2', $_SESSION['list']);
        self::assertArrayNotHasKey('listCount', $_SESSION);
        self::assertSame(['u1', 'after'], [$_SESSION['userId'], $_SESSION['note']]);
    }

    #[RunInSeparateProcess]
    public function testACountThatFailsIsAnErrorAndNotAnEmptyList(): void
    {
        $db = $this->databaseWithSession();
        $_POST = ['countLater' => '1', 'countOnly' => '1'];

        $this->expectException(SystemException::class);
        $db->getDataAndCount('SELECT s.SCHEMA_NAME FROM SCHEMATA AS s WHERE s.NO_SUCH_COLUMN = 1 LIMIT 0,10');
    }

    private function databaseWithSession(): DatabaseService
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $dir = sys_get_temp_dir() . '/list-total-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        register_shutdown_function(static function () use ($dir): void {
            array_map(unlink(...), glob("$dir/sess_*") ?: []);
            rmdir($dir);
        });
        ini_set('session.save_path', $dir);
        session_start();
        return new DatabaseService([
            'host' => (string) getenv('INTELIS_TEST_DB_HOST'),
            'username' => (string) getenv('INTELIS_TEST_DB_USER'),
            'password' => (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            'db' => 'information_schema',
            'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
        ]);
    }
}
