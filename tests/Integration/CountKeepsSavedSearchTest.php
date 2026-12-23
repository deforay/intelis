<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * A list saves its search for its print and export. A request that only counts repeats an
 * earlier search, so it must not replace the one saved last.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class CountKeepsSavedSearchTest extends TestCase
{
    /** @return array<string, array{string, string, mixed, array<string, string>, bool}> */
    public static function requests(): array
    {
        $rows = ['countLater' => '1'];
        $total = ['countLater' => '1', 'countOnly' => '1'];
        $print = ['/eid/results/get-results-for-print.php', 'eidPrintQuery', 'SELECT 2'];
        $times = '/eid/management/get-eid-sample-tat-details.php';
        return [
            'a query, with the rows' => [...$print, $rows, false],
            'a query, with the total' => [...$print, $total, true],
            'filters, with the rows' => [$times, 'eidTatData', ['sWhere' => 'vl.eid_id = 2'], $rows, false],
            'filters, with the total' => [$times, 'eidTatData', ['sWhere' => 'vl.eid_id = 2'], $total, true],
            'no filter, with the total' => [$times, 'eidTatData', [], $total, true],
        ];
    }

    /** @param array<string, string> $flags */
    #[RunInSeparateProcess]
    #[DataProvider('requests')]
    public function testOnlyACountLeavesTheSavedSearch(
        string $page,
        string $key,
        mixed $saved,
        array $flags,
        bool $kept
    ): void {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(
            TestRun::database('intelis_count_keeps_search_test'),
            array_values(array_unique([...ListingSortProbe::tablesFor($page), 'instruments', 'batch_details']))
        );
        try {
            LegacyAppHarness::withSession(['roleId' => 1, 'userId' => 'u1', $key => $saved]);

            [$json, $body] = ListingSortProbe::post($page, $flags + ListingSortProbe::FIRST_COLUMN_SORT);

            self::assertIsArray($json, "Page did not return JSON: $body");
            self::assertSame($kept, $_SESSION[$key] === $saved);
            self::assertSame('u1', $_SESSION['userId']);
        } finally {
            LegacyAppHarness::shutdown();
        }
    }
}
