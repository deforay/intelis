<?php

declare(strict_types=1);

namespace Tests\Support;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;

/**
 * Drives a DataTables list page with a sort on a column the list does not have.
 *
 * The list pages used to build ORDER BY in their own loop. Column 99, marked
 * sortable, read an undefined key and sent "ORDER BY  ASC" to MySQL. With
 * DataTableUtility::buildOrder() the page skips that column and lists its rows
 * as if no sort was asked for.
 *
 * LegacyRequestHandler requires a page with require_once, so call this once per
 * process: the test must run in a separate process.
 */
final class ListingSortProbe
{
    /** The sort the old loop could not handle: column 99, marked sortable. */
    public const BAD_SORT = ['iSortCol_0' => 99, 'bSortable_99' => 'true', 'iSortingCols' => 1];

    /**
     * @param array<string, mixed> $post extra fields, and overrides of BAD_SORT
     * @return array{0: mixed, 1: string} the decoded JSON and the raw body
     */
    public static function post(string $page, array $post = []): array
    {
        $request = LegacyAppHarness::withPost($post + self::BAD_SORT + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();

        return [json_decode($body, true), $body];
    }

    /** A sort the page can do: its first column, descending. */
    public const FIRST_COLUMN_SORT = [
        'iSortCol_0' => 0, 'bSortable_0' => 'true', 'sSortDir_0' => 'desc', 'iSortingCols' => 1,
    ];

    /**
     * A huge column count. The pages in $hugeCount already skipped a column they
     * do not have, but their loop ran once for every column the request claimed.
     */
    public const HUGE_COUNT = ['iSortingCols' => 5000000];

    /**
     * Two requests for each page: a sort it cannot do, and one it can.
     *
     * @param list<string> $pages
     * @param list<string> $hugeCount pages whose bad sort is HUGE_COUNT
     * @param array<string, array<string, mixed>> $fields fields a page's screen always sends, by page
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public static function cases(array $pages, array $hugeCount = [], array $fields = []): iterable
    {
        foreach ($pages as $page) {
            $bad = in_array($page, $hugeCount, true) ? self::HUGE_COUNT : [];
            $own = $fields[$page] ?? [];
            yield "$page, a sort it cannot do" => [$page, $own + $bad];
            yield "$page, a sort on its first column" => [$page, $own + self::FIRST_COLUMN_SORT];
        }
    }

    /** Tables most list pages read through the services they call. */
    private const BASE_TABLES = [
        'roles', 'user_details', 'activity_log', 'system_config', 'global_config',
        'facility_details', 'user_facility_map', 's_vlsm_instance',
    ];

    /** Tables a module's services read, which its pages do not name. */
    private const MODULE_TABLES = [
        '/covid-19/' => ['form_covid19', 'r_covid19_results'],
        '/eid/' => ['r_eid_results'],
        '/tb/' => ['form_tb', 'r_tb_results'],
        '/generic-tests/' => ['form_generic'],
        '/hepatitis/' => ['r_hepatitis_results'],
    ];

    /** Tables another table points at with a foreign key: they are created first. */
    private const REFERENCED_FIRST = ['r_sample_status', 'r_test_types', 'r_generic_test_reasons', 'form_covid19'];

    /**
     * The tables a page names in its source, with BASE_TABLES, in an order that
     * lets every foreign key find its table.
     *
     * @return list<string>
     */
    public static function tablesFor(string $page): array
    {
        static $known = null;
        if ($known === null) {
            $init = (string) file_get_contents(dirname(__DIR__, 2) . '/sql/init.sql');
            $known = preg_match_all('/^CREATE TABLE `([a-z0-9_]+)`/m', $init, $m) ? $m[1] : [];
        }

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app' . $page);
        $named = array_values(array_filter(
            $known,
            static fn(string $t): bool => preg_match('/\\b' . preg_quote($t, '/') . '\\b/', $source) === 1
        ));
        $tables = array_merge(self::BASE_TABLES, $named);
        if (str_contains($source, 'CollectionArea')) {
            // Named in CollectionArea, not in the page.
            $tables[] = 'facility_details';
            $tables[] = 'geographical_divisions';
        }
        foreach (self::MODULE_TABLES as $prefix => $moduleTables) {
            if (str_starts_with($page, $prefix)) {
                $tables = array_merge($tables, $moduleTables);
            }
        }
        $tables = array_values(array_unique($tables));

        // A table with a foreign key needs the table it points at.
        if (array_intersect(['form_vl', 'covid19_tests', 'generic_test_reason_map'], $tables) !== []) {
            $tables = array_merge(self::REFERENCED_FIRST, $tables);
        }
        $first = array_values(array_intersect(self::REFERENCED_FIRST, $tables));
        return array_values(array_unique(array_merge($first, array_diff($tables, $first))));
    }
}
