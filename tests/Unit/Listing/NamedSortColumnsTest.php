<?php

declare(strict_types=1);

namespace Tests\Unit\Listing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Export Data, Print Result and result approval tables name their sortable columns
 * (<th data-name>), and each endpoint sorts by those names. A name the page
 * gives and the endpoint does not know would leave that column unsortable, so
 * every name on each page must be in its endpoint's $orderColumns map, and each
 * table's default sort must name one of its own columns. Export Data tables name
 * every column: they hold data only, with no Action buttons.
 */
final class NamedSortColumnsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> page, endpoint, default sort */
    public static function pages(): iterable
    {
        $pairs = [
            [
                'vl/program-management/vl-export-data.php',
                'vl/program-management/get-data-export.php',
                'last_modified',
            ],
            ['eid/management/eid-export-data.php', 'eid/management/get-data-export.php', 'sample_code'],
            ['cd4/management/cd4-export-data.php', 'cd4/management/get-data-export.php', 'sample_code'],
            ['tb/management/tb-export-data.php', 'tb/management/get-data-export.php', 'sample_code'],
            [
                'hepatitis/management/hepatitis-export-data.php',
                'hepatitis/management/get-data-export.php',
                'sample_code',
            ],
            [
                'generic-tests/program-management/generic-export-data.php',
                'generic-tests/program-management/get-data-export.php',
                'sample_code',
            ],
            ['vl/results/vl-print-results.php', 'vl/results/get-results-for-print.php', 'last_modified'],
            ['eid/results/eid-print-results.php', 'eid/results/get-results-for-print.php', 'last_modified'],
            ['cd4/results/cd4-print-results.php', 'cd4/results/get-results-for-print.php', 'last_modified'],
            ['tb/results/tb-print-results.php', 'tb/results/get-results-for-print.php', 'last_modified'],
            [
                'hepatitis/results/hepatitis-print-results.php',
                'hepatitis/results/get-results-for-print.php',
                'last_modified',
            ],
            ['covid-19/management/covid-19-export-data.php', 'covid-19/management/get-data-export.php', 'sample_code'],
            [
                'covid-19/results/covid-19-print-results.php',
                'covid-19/results/get-results-for-print.php',
                'last_modified',
            ],
            [
                'generic-tests/results/generic-print-result.php',
                'generic-tests/results/get-generic-test-result-details.php',
                'last_modified',
            ],
            ['vl/results/vl-result-approval.php', 'vl/results/get-vl-results-for-approval.php', 'last_modified'],
            [
                'generic-tests/results/generic-result-approval.php',
                'generic-tests/results/get-generic-results-for-approval.php',
                'last_modified',
            ],
        ];
        foreach ($pairs as [$page, $endpoint, $default]) {
            yield $page => [$page, $endpoint, $default];
        }
    }

    #[DataProvider('pages')]
    public function testEveryNamedColumnIsOneTheEndpointCanSort(string $page, string $endpoint, string $default): void
    {
        $pageSource = self::source($page);
        $known = self::orderColumnNames(self::source($endpoint));
        if (str_contains($page, 'export-data')) {
            // Results are printed from Print Result, not from Export Data.
            self::assertStringNotContainsString('convertSearchResultToPdf', self::source($endpoint), $endpoint);
        }

        preg_match_all(
            '/\$\(\'#(\w+)\'\)\.dataTable\(\{.*?"aaSorting":\s*\[\s*\[\s*(.*?"(?:asc|desc)")/s',
            $pageSource,
            $tables,
            PREG_SET_ORDER
        );
        self::assertNotEmpty($tables, "$page has no table");
        foreach ($tables as [, $table, $sort]) {
            $names = [];
            $unnamed = 0;
            foreach (self::headings($pageSource, $table) as $th) {
                if (preg_match('/\bdata-name="([a-z_]+)"/', $th, $name)) {
                    $names[] = $name[1];
                    continue;
                }
                $unnamed++;
                // Only the print pages' row checkbox and Action buttons go
                // unnamed: they are not sortable. Export Data lists data only.
                self::assertStringNotContainsString(
                    'export-data',
                    $page,
                    "#$table on $page has an unnamed column: $th"
                );
                self::assertMatchesRegularExpression(
                    '/type="checkbox"|_translate\("Action"\)/',
                    $th,
                    "#$table on $page leaves a column unnamed: $th"
                );
            }
            // Every named column sorts: only the unnamed ones are marked unsortable.
            self::assertSame($unnamed, self::unsortableColumns($pageSource, $table), "#$table on $page");

            $unknown = array_values(array_diff($names, $known));
            self::assertSame([], $unknown, "#$table names columns $endpoint cannot sort");
            self::assertContains($default, $names, "#$table has a $default column");

            // Each table sorts by default on its own column, found by name.
            self::assertMatchesRegularExpression(
                '/^\$\(\'#' . $table . ' thead th\[data-name="' . $default . '"\]\'\)\.index\(\), "(asc|desc)"/',
                trim($sort),
                "#$table sorts by default on $default"
            );
        }
    }

    /** The columns the table's own aoColumns mark "bSortable": false, leaving out comments. */
    private static function unsortableColumns(string $source, string $table): int
    {
        self::assertSame(
            1,
            preg_match('/\$\(\'#' . $table . '\'\)\.dataTable\(\{(.*?)"aaSorting"/s', $source, $setup),
            "no setup for #$table"
        );
        $code = preg_replace('~^\s*//.*$~m', '', $setup[1]);

        return preg_match_all('/"bSortable":\s*false/', (string) $code);
    }

    /** @return list<string> the <th> elements in the header of the table with this id */
    private static function headings(string $source, string $table): array
    {
        self::assertSame(
            1,
            preg_match('/<table\b[^>]*\bid="' . $table . '"[^>]*>.*?<thead>(.*?)<\/thead>/s', $source, $head),
            "no header for #$table"
        );
        preg_match_all('/<th\b[^>]*>.*?<\/th>/s', $head[1], $th);
        self::assertNotEmpty($th[0], "#$table has no headings");

        return $th[0];
    }

    /** @return list<string> */
    private static function orderColumnNames(string $source): array
    {
        self::assertSame(1, preg_match('/\$orderColumns = \[\R(.*?)\R\s*\];/s', $source, $m), 'no $orderColumns map');
        preg_match_all("/^\s*'([a-z_]+)'\s*=>/m", $m[1], $keys);

        return $keys[1];
    }

    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . "/app/$path");
    }
}
