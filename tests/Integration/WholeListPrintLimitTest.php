<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * A print with no sample picked prints the whole list, up to 100 results. The page may
 * not know the total yet, so the server checks it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class WholeListPrintLimitTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function modules(): iterable
    {
        yield 'EID' => ['/eid', 'eidPrintQuery', 'eid_id'];
        yield 'TB' => ['/tb', 'tbPrintQuery', 'tb_id'];
        yield 'COVID-19' => ['/covid-19', 'covid19PrintQuery', 'covid19_id'];
        yield 'Hepatitis' => ['/hepatitis', 'hepatitisPrintQuery', 'hepatitis_id'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAListOfMoreThanAHundredIsRefused(string $module, string $queryKey, string $id): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $page = "$module/results/generate-result-pdf.php";
        LegacyAppHarness::boot(TestRun::database('intelis_print_limit_test'), ListingSortProbe::tablesFor($page));
        try {
            LegacyAppHarness::withSession(['roleId' => 1, $queryKey => "WITH RECURSIVE listed ($id) AS
                (SELECT 1 UNION ALL SELECT $id + 1 FROM listed WHERE $id < 101) SELECT $id FROM listed"]);

            $this->expectException(SystemException::class);
            $this->expectExceptionMessage('Maximum of 100 results allowed to print at a time');
            ListingSortProbe::post($page, ['source' => 'print', 'id' => '']);
        } finally {
            LegacyAppHarness::shutdown();
        }
    }
}
