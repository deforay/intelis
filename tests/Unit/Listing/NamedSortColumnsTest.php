<?php

declare(strict_types=1);

namespace Tests\Unit\Listing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Export Data, Print Result, result approval, Result Status and manual result
 * entry tables name their sortable columns
 * (<th data-name>), and each endpoint sorts by those names. A name the page
 * gives and the endpoint does not know would leave that column unsortable, so
 * every name on each page must be in its endpoint's $orderColumns map, and each
 * table's default sort must name one of its own columns. Export Data tables name
 * every column: they hold data only, with no Action buttons.
 */
final class NamedSortColumnsTest extends TestCase
{
    /**
     * The headings each name may sit on. A name on the heading of another column
     * sorts that heading by the wrong column, as the Facility heading of some
     * manual result entry lists once sorted by a patient column.
     */
    private const LABELS = [
        'batch_code' => ['Batch Code'],
        'child_id' => ["Child's ID"],
        'child_name' => ["Child's Name"],
        'district' => ['District/County'],
        'facility' => ['Facility Name'],
        'funding_source' => ['Funding Source'],
        'hbv_result' => ['HBV VL Result'],
        'hbv_vl_count' => ['HBV VL Count', 'HBV VL Result'],
        'hcv_result' => ['HCV VL Result'],
        'hcv_vl_count' => ['HCV VL Count', 'HCV VL Result'],
        'health_insurance_code' => ['Universal Health Coverage'],
        'implementing_partner' => ['Implementing Partner'],
        'lab' => ['Lab Name', 'Testing Lab', 'Testing Labs'],
        'lab_assigned_code' => ['Lab Assigned Code'],
        'last_modified' => ['Last Modified On', 'Last Modified on', 'Modified On'],
        'mother_id' => ['Mother ID', "Mother's ID"],
        'mother_name' => ['Mother Name', "Mother's Name"],
        'patient_id' => ["Child's ID", 'Patient ID', 'Unique ART No', 'Unique ART No.'],
        'patient_name' => ["Child's Name", 'Paitent Name', 'Patient Name', "Patient's Name"],
        'remote_sample_code' => ['Remote Sample ID'],
        'request_created' => ['Request Created On'],
        'result' => ['Result'],
        'sample_code' => ['Sample ID'],
        'sample_collection_date' => ['Sample Collection Date'],
        'sample_tested_on' => ['Sample Tested On'],
        'sample_type' => ['Sample Type'],
        'state' => ['Province/State'],
        'status' => ['Status'],
        'testing_lab' => ['Testing Lab'],
    ];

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
            ['cd4/results/cd4-result-status.php', 'cd4/results/get-cd4-result-status.php', 'last_modified'],
            [
                'covid-19/results/covid-19-result-status.php',
                'covid-19/results/get-covid-19-result-status.php',
                'last_modified',
            ],
            ['eid/results/eid-result-status.php', 'eid/results/get-eid-result-status.php', 'last_modified'],
            [
                'hepatitis/results/hepatitis-result-status.php',
                'hepatitis/results/get-hepatitis-result-status.php',
                'last_modified',
            ],
            ['tb/results/tb-result-status.php', 'tb/results/get-tb-result-status.php', 'last_modified'],
            ['vl/results/vl-test-result.php', 'vl/results/get-manual-results.php', 'last_modified'],
            ['cd4/results/cd4-manual-results.php', 'cd4/results/get-manual-results.php', 'last_modified'],
            [
                'generic-tests/results/generic-test-results.php',
                'generic-tests/results/get-manual-results.php',
                'last_modified',
            ],
            [
                'covid-19/results/covid-19-manual-results.php',
                'covid-19/results/covid-19-samples-for-manual-result-entry.php',
                'last_modified',
            ],
            [
                'eid/results/eid-manual-results.php',
                'eid/results/eid-samples-for-manual-result-entry.php',
                'last_modified',
            ],
            [
                'hepatitis/results/hepatitis-manual-results.php',
                'hepatitis/results/hepatitis-samples-for-manual-result-entry.php',
                'last_modified',
            ],
            ['tb/results/tb-manual-results.php', 'tb/results/tb-samples-for-manual-result-entry.php', 'last_modified'],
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
            $unnamed = [];
            foreach (self::headings($pageSource, $table) as $position => $th) {
                if (preg_match('/\bdata-name="([a-z_]+)"/', $th, $name)) {
                    $names[] = $name[1];
                    self::assertMatchesRegularExpression('/_translate\("([^"]+)"/', $th, "#$table on $page: $th");
                    preg_match('/_translate\("([^"]+)"/', $th, $label);
                    self::assertContains(
                        $label[1],
                        self::LABELS[$name[1]] ?? [],
                        "#$table on $page names its \"{$label[1]}\" heading {$name[1]}"
                    );
                    continue;
                }
                $unnamed[] = $position;
                // Only a row checkbox, the Action buttons and the CD4 Result
                // Status drop-down go unnamed: they are not sortable. Export Data
                // lists data only.
                self::assertStringNotContainsString(
                    'export-data',
                    $page,
                    "#$table on $page has an unnamed column: $th"
                );
                self::assertMatchesRegularExpression(
                    '/type="checkbox"|_translate\("(Action|Status)"\)/',
                    $th,
                    "#$table on $page leaves a column unnamed: $th"
                );
            }
            // Every named column sorts: the unnamed ones, and only they, are marked
            // unsortable, at the same positions.
            $columns = self::columnSettings($pageSource, $table);
            self::assertCount(count($names) + count($unnamed), $columns, "#$table on $page: one setting a heading");
            $unsortable = array_keys(array_filter(
                $columns,
                static fn(string $column): bool => preg_match('/"bSortable":\s*false/', $column) === 1
            ));
            self::assertSame($unnamed, $unsortable, "#$table on $page: the unsortable columns");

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

    /**
     * The table's aoColumns entries, in order, as every install renders them: a
     * column shown only on some installs is counted, as its heading is.
     *
     * @return list<string>
     */
    private static function columnSettings(string $source, string $table): array
    {
        self::assertSame(
            1,
            preg_match(
                '/\$\(\'#' . $table . '\'\)\.dataTable\(\{.*?"aoColumns":\s*\[(.*?)\]\s*,\s*"aaSorting"/s',
                $source,
                $setup
            ),
            "no aoColumns for #$table"
        );
        // A column some installs show may be echoed from PHP, so the PHP stays: an
        // if's braces always hold a column's braces, never only text.
        $code = (string) preg_replace('~^\s*//.*$~m', '', $setup[1]);
        preg_match_all('/\{[^{}]*\}/', $code, $columns);

        return $columns[0];
    }

    /** @return list<string> the <th> elements in the header of the table with this id */
    private static function headings(string $source, string $table): array
    {
        self::assertSame(
            1,
            preg_match('/<table\b[^>]*\bid="' . $table . '"[^>]*>.*?<thead>(.*?)<\/thead>/s', $source, $head),
            "no header for #$table"
        );
        // A heading inside an HTML comment is not part of the table.
        $header = (string) preg_replace('/<!--.*?-->/s', '', $head[1]);
        preg_match_all('/<th\b[^>]*>.*?<\/th>/s', $header, $th);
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
