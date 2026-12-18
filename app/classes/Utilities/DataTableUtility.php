<?php

namespace App\Utilities;

use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

final class DataTableUtility
{
    /**
     * Build a search WHERE fragment + bind params.
     * Preferred for new code (prevents SQL injection).
     *
     * @return array{0:string,1:array}|null
     */
    public static function buildSearchWhere(array $request, array $columns, bool $split = true): ?array
    {
        $columns = self::normalizeColumns($columns);
        if ($columns === []) {
            return null;
        }

        $clauses = [];
        $params = [];

        $searchText = isset($request['sSearch']) ? trim((string) $request['sSearch']) : '';
        if ($searchText !== '') {
            $terms = $split ? preg_split('/\s+/', $searchText) : [$searchText];

            foreach ($terms as $term) {
                $term = trim((string) $term);
                if ($term === '') {
                    continue;
                }
                [$expr, $exprParams] = self::buildLikeExpression($columns, $term);
                $clauses[] = $expr;
                $params = array_merge($params, $exprParams);
            }
        }

        // Per-column search
        foreach ($columns as $i => $column) {
            $searchKey = 'sSearch_' . $i;
            $searchableKey = 'bSearchable_' . $i;

            if (
                isset($request[$searchableKey], $request[$searchKey]) &&
                $request[$searchableKey] == 'true' &&
                trim((string) $request[$searchKey]) !== ''
            ) {
                $clauses[] = "$column LIKE ?";
                $params[] = '%' . DatabaseService::likeLiteral(trim((string) $request[$searchKey])) . '%';
            }
        }

        return $clauses === [] ? null : [implode(' AND ', $clauses), $params];
    }

    /**
     * Build a search WHERE fragment as a string using $db->escape().
     * Use this for legacy code that still concatenates SQL.
     *
     * @return string|null
     */
    public static function buildSearchWhereEscaped(array $request, array $columns, bool $split = true): ?string
    {
        /** @var DatabaseService $db */
        $db = ContainerRegistry::get(DatabaseService::class);

        $columns = self::normalizeColumns($columns);
        if ($columns === []) {
            return null;
        }

        $clauses = [];

        $searchText = isset($request['sSearch']) ? trim((string) $request['sSearch']) : '';
        if ($searchText !== '') {
            $terms = $split ? preg_split('/\s+/', $searchText) : [$searchText];

            foreach ($terms as $term) {
                $term = trim((string) $term);
                if ($term === '') {
                    continue;
                }
                $clauses[] = self::buildLikeExpressionEscaped($columns, $db->escapeLike($term));
            }
        }

        // Per-column search
        foreach ($columns as $i => $column) {
            $searchKey = 'sSearch_' . $i;
            $searchableKey = 'bSearchable_' . $i;

            if (
                isset($request[$searchableKey], $request[$searchKey]) &&
                $request[$searchableKey] == 'true' &&
                trim((string) $request[$searchKey]) !== ''
            ) {
                $escaped = $db->escapeLike(trim((string) $request[$searchKey]));
                $clauses[] = "$column LIKE '%$escaped%'";
            }
        }

        return $clauses === [] ? null : implode(' AND ', $clauses);
    }

    /**
     * The offset and page size for a legacy DataTables request, as ints.
     *
     * Both are null when the request asks for every row (iDisplayLength -1) or
     * gives no paging, which is when the listings leave LIMIT off.
     *
     * @return array{0: ?int, 1: ?int} [offset, limit]
     */
    public static function paging(array $request): array
    {
        if (!isset($request['iDisplayStart'], $request['iDisplayLength']) || $request['iDisplayLength'] == '-1') {
            return [null, null];
        }
        return [max(0, (int) $request['iDisplayStart']), max(0, (int) $request['iDisplayLength'])];
    }

    /**
     * Build ORDER BY safely from DataTables params.
     *
     * $tieBreaker, when given, is a unique column added last, in the direction
     * of the first sort column. Rows that tie keep one order from page to page,
     * and a sort on an indexed column followed by the primary key can read that
     * index: InnoDB stores the primary key in every index, so "last modified,
     * then id" reads 10 rows where "last modified, then sample code" sorted all
     * of them.
     */
    public static function buildOrder(array $request, array $orderColumns, ?string $tieBreaker = null): ?string
    {
        if (!isset($request['iSortCol_0'])) {
            return null;
        }

        $order = [];
        // A list sorts by at most every one of its columns. A larger count is
        // not a real request, and an unbounded one would keep the loop running.
        $sortingCols = min(isset($request['iSortingCols']) ? (int) $request['iSortingCols'] : 0, count($orderColumns));

        for ($i = 0; $i < $sortingCols; $i++) {
            $sortIndexKey = 'iSortCol_' . $i;
            if (!isset($request[$sortIndexKey])) {
                continue;
            }

            $columnIndex = (int) $request[$sortIndexKey];
            // A column with no name, such as an actions column, cannot be sorted:
            // it would give "ORDER BY  ASC".
            $column = $orderColumns[$columnIndex] ?? null;
            if (!is_string($column) || trim($column) === '') {
                continue;
            }

            $sortableKey = 'bSortable_' . $columnIndex;
            if (!isset($request[$sortableKey]) || $request[$sortableKey] != 'true') {
                continue;
            }

            $dirKey = 'sSortDir_' . $i;
            $dir = isset($request[$dirKey]) ? strtoupper((string) $request[$dirKey]) : 'ASC';
            $dir = $dir === 'DESC' ? 'DESC' : 'ASC';

            $order[] = $column . ' ' . $dir;
        }

        if ($order === []) {
            return null;
        }

        if ($tieBreaker !== null && !in_array($tieBreaker, array_map(fn($o) => strstr($o, ' ', true), $order), true)) {
            $order[] = $tieBreaker . (str_ends_with($order[0], ' DESC') ? ' DESC' : ' ASC');
        }

        return implode(', ', $order);
    }

    /**
     * The columns that hold a name, each kept at its position in the list. The
     * request names a column search by position (sSearch_3), so renumbering
     * after an empty column would apply that search to the next column.
     */
    private static function normalizeColumns(array $columns): array
    {
        return array_filter($columns, static fn($c) => is_string($c) && trim($c) !== '');
    }

    /**
     * Build "(col1 LIKE ? OR col2 LIKE ? ...)" + params.
     */
    private static function buildLikeExpression(array $columns, string $term): array
    {
        $parts = [];
        $params = [];

        foreach ($columns as $column) {
            $parts[] = "$column LIKE ?";
            $params[] = '%' . DatabaseService::likeLiteral($term) . '%';
        }

        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * Build "(col1 LIKE '%x%' OR col2 LIKE '%x%' ...)" using escaped text.
     * Legacy helper for non-parameterized queries.
     */
    private static function buildLikeExpressionEscaped(array $columns, string $escapedTerm): string
    {
        $parts = [];

        foreach ($columns as $column) {
            $parts[] = "$column LIKE '%$escapedTerm%'";
        }

        return '(' . implode(' OR ', $parts) . ')';
    }
}
