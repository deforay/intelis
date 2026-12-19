<?php

declare(strict_types=1);

namespace Tests\Unit\Listing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Export Data and Print Result tables name their sortable columns
 * (<th data-name>), and each endpoint sorts by those names. A name the page
 * gives and the endpoint does not know would leave that column unsortable, so
 * every name on each page must be in its endpoint's $orderColumns map, and each
 * table's default sort must name one of its own columns.
 */
final class ExportAndPrintColumnNamesTest extends TestCase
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
        ];
        foreach ($pairs as [$page, $endpoint, $default]) {
            yield $page => [$page, $endpoint, $default];
        }
    }

    #[DataProvider('pages')]
    public function testEveryNamedColumnIsOneTheEndpointCanSort(string $page, string $endpoint, string $default): void
    {
        $pageSource = self::source($page);
        $endpointSource = self::source($endpoint);

        preg_match_all('/<th\b[^>]*\bdata-name="([a-z_]+)"/', $pageSource, $m);
        $names = array_values(array_unique($m[1]));
        self::assertNotEmpty($names, "$page names none of its columns");

        $known = self::orderColumnNames($endpointSource);
        self::assertSame([], array_values(array_diff($names, $known)), "$page names columns $endpoint cannot sort");

        // Each table sorts by default on its own column, found by name.
        preg_match_all(
            '/\$\(\'#(\w+)\'\)\.dataTable\(\{.*?"aaSorting":\s*\[\s*\[\s*(.*?"(?:asc|desc)")/s',
            $pageSource,
            $tables,
            PREG_SET_ORDER
        );
        self::assertNotEmpty($tables, "$page has no table");
        foreach ($tables as [, $table, $sort]) {
            self::assertMatchesRegularExpression(
                '/^\$\(\'#' . $table . ' thead th\[data-name="' . $default . '"\]\'\)\.index\(\), "(asc|desc)"/',
                trim($sort),
                "#$table sorts by default on $default"
            );
            self::assertMatchesRegularExpression(
                '/id="' . $table . '".*?<thead>.*?data-name="' . $default . '".*?<\/thead>/s',
                $pageSource,
                "#$table has a $default column"
            );
        }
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
