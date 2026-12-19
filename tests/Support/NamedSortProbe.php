<?php

declare(strict_types=1);

namespace Tests\Support;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;

/**
 * Drives a DataTables list whose table names its columns (<th data-name>), as
 * the Export Data and Print Result pages do. DataTables sends the names in
 * column order as sColumns, and the sort as the position of one of them.
 *
 * The names given here start with an unnamed column (the checkbox or nothing)
 * and an extra name no endpoint knows, as a column a page shows on one install
 * only, so a sort that still went by position would land on the wrong column.
 *
 * LegacyRequestHandler requires a page with require_once, so call this once per
 * process: the test must run in a separate process.
 */
final class NamedSortProbe
{
    /**
     * @param list<string> $names the table's column names, in order
     * @param array<string, mixed> $post the page's other fields
     * @return list<string> each listed row's first match of $codePattern, in order
     */
    public static function codes(
        string $endpoint,
        array $names,
        string $sortBy,
        string $direction,
        string $codePattern,
        array $post = []
    ): array {
        $codes = [];
        foreach (self::rows($endpoint, $names, $sortBy, $direction, $post) as $row) {
            foreach ($row as $cell) {
                if (preg_match($codePattern, strip_tags((string) $cell), $m) === 1) {
                    $codes[] = $m[0];
                    break;
                }
            }
        }

        return $codes;
    }

    /**
     * @param list<string> $names the table's column names, in order
     * @param array<string, mixed> $post the page's other fields
     * @param array{string, string}|null $thenBy a second sort: a name and its direction
     * @return list<list<mixed>> the rows the endpoint listed, in order
     */
    public static function rows(
        string $endpoint,
        array $names,
        string $sortBy,
        string $direction,
        array $post = [],
        ?array $thenBy = null
    ): array {
        $names = ['', 'column_on_some_installs_only', ...$names];
        $sorts = [[$sortBy, $direction]];
        if ($thenBy !== null) {
            $sorts[] = $thenBy;
        }
        $fields = ['iSortingCols' => count($sorts)];
        foreach ($sorts as $i => [$name, $dir]) {
            $position = array_search($name, $names, true);
            if ($position === false) {
                throw new \InvalidArgumentException("$name is not one of the names");
            }
            $fields += ["iSortCol_$i" => $position, "sSortDir_$i" => $dir, "bSortable_$position" => 'true'];
        }

        $request = LegacyAppHarness::withPost($post + $fields + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'sColumns' => implode(',', $names),
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        if (!is_array($json) || !isset($json['aaData']) || !is_array($json['aaData'])) {
            throw new \RuntimeException("$endpoint did not list rows: $body");
        }

        return array_map(static fn(mixed $row): array => array_values((array) $row), $json['aaData']);
    }
}
