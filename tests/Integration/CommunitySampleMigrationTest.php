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
 * 5.9.38 fills in the community answer that the "Add" form showed and did not send.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class CommunitySampleMigrationTest extends TestCase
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
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->rawQuery('DELETE FROM form_vl');
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    /** @return iterable<string, array{list<?string>, list<?string>, 2?: string, 3?: ?string, 4?: string, 5?: int}> */
    public static function samples(): iterable
    {
        $filled = ['yes', 'community'];
        yield 'location not sent' => [['yes', null], $filled];
        yield 'community sample not sent' => [[null, 'community'], $filled];
        yield 'empty text counts as blank' => [['', 'community'], $filled];
        yield 'answers that do not agree' => [['yes', 'facility'], ['yes', 'facility']];
        yield 'the other way round' => [['no', 'community'], ['no', 'community']];
        yield 'not a community sample' => [['no', null], ['no', null]];
        yield 'no answer' => [[null, null], [null, null]];
        yield 'before the fault' => [['yes', null], ['yes', null], '2026-04-02 23:59:59'];
        $may = '2026-05-01 10:00:00';
        yield 'typed in a lab' => [['yes', null], $filled, $may, null, 'vlsm'];
        yield 'from the API, in the lab that got it' => [['yes', null], ['yes', null], $may, 'APP-1'];
        yield 'from the API without a code' => [['yes', null], ['yes', null], $may, null, 'API'];
        yield 'another form' => [['yes', null], ['yes', null], $may, null, 'vlsts', 4];
    }

    /**
     * @param list<?string> $saved community_sample and location_of_sample_collection
     * @param list<?string> $expected
     */
    #[DataProvider('samples')]
    public function testOnlyWhatTheFormDidNotSendIsFilledIn(
        array $saved,
        array $expected,
        string $created = '2026-05-01 10:00:00',
        ?string $appCode = null,
        string $source = 'vlsts',
        int $form = 1
    ): void {
        self::$db->rawQuery(
            'INSERT INTO form_vl (unique_id, community_sample, location_of_sample_collection,
                request_created_datetime, app_sample_code, source_of_request, vlsm_country_id,
                last_modified_datetime) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            ['row-1', ...$saved, $created, $appCode, $source, $form, $created]
        );

        $this->runMigration();
        $this->runMigration();

        $row = self::$db->rawQueryOne(
            'SELECT community_sample, location_of_sample_collection, last_modified_datetime FROM form_vl'
        );
        self::assertSame([...$expected, $created], array_values($row));
    }


    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.38.sql');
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
