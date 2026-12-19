<?php

namespace App\Utilities;

use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

final class DataTableUtility
{
    /**
     * The columns a request form can store encrypted (sodium, random nonce) when
     * the patient's identifying details are kept private. Every table that holds
     * them has an is_encrypted flag. See identifyingSort().
     */
    private const ENCRYPTABLE_COLUMNS = 'patient_art_no|patient_id|patient_code|patient_first_name'
        . '|patient_middle_name|patient_last_name|patient_name|patient_surname'
        . '|child_id|child_name|child_surname|mother_id|mother_name|mother_surname';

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
        $sorted = [];
        $stored = [];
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

            $sorted[] = $column;
            $order[] = self::identifyingSort($column) . ' ' . $dir;
            if (self::identifyingSort($column) !== $column) {
                $stored[] = "$column $dir";
            }
        }

        if ($order === []) {
            return null;
        }

        if ($tieBreaker !== null && !in_array($tieBreaker, $sorted, true)) {
            $order[] = $tieBreaker . (str_ends_with($order[0], ' DESC') ? ' DESC' : ' ASC');
        }
        if ($tieBreaker === null) {
            $order = [...$order, ...array_unique($stored)];
        }

        return implode(', ', $order);
    }

    /**
     * Build ORDER BY from the names of the columns the table sorts by.
     *
     * Each sortable column of the table carries a name (data-name on its <th>),
     * and DataTables sends the names in column order as sColumns. A sort is then
     * found by name, not by position, so a column that a page shows or hides
     * (by country, instance type or anything else) cannot shift every sort to
     * the next column.
     *
     * $columns maps each name to its SQL column, or to a list of columns: the
     * first is the sort, the rest break ties in the same direction after every
     * requested sort, so a single sort can follow a composite index such as
     * (sample_code, facility_id). $tieBreaker is a
     * unique column added last, as in buildOrder(). A name the map does not
     * hold, or a column the table marks as not sortable, adds nothing.
     *
     * @param array<string, string|list<string>> $columns
     */
    public static function buildOrderByName(array $request, array $columns, ?string $tieBreaker = null): ?string
    {
        if (!isset($request['iSortCol_0'], $request['sColumns']) || !is_string($request['sColumns'])) {
            return null;
        }

        $names = explode(',', $request['sColumns']);
        $sortingCols = min(isset($request['iSortingCols']) ? (int) $request['iSortingCols'] : 0, count($names));

        $order = [];
        $used = [];
        $ties = [];
        $stored = [];
        $direction = null;
        for ($i = 0; $i < $sortingCols; $i++) {
            $columnIndex = (int) ($request['iSortCol_' . $i] ?? -1);
            $name = $names[$columnIndex] ?? '';
            if ($name === '' || !isset($columns[$name])) {
                continue;
            }
            if (($request['bSortable_' . $columnIndex] ?? '') !== 'true') {
                continue;
            }

            $dir = strtoupper((string) ($request['sSortDir_' . $i] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $direction ??= $dir;
            $mapped = (array) $columns[$name];
            $column = array_shift($mapped);
            if (!isset($used[$column])) {
                $used[$column] = true;
                $order[] = self::identifyingSort($column) . " $dir";
                if (self::identifyingSort($column) !== $column) {
                    $stored[$column] ??= "$column $dir";
                }
            }
            foreach ($mapped as $tie) {
                $ties[] = [$tie, $dir];
            }
        }

        if ($order === []) {
            return null;
        }
        // Index tie-breakers go after every sort the user asked for, so they
        // never decide the order ahead of a second sort column.
        foreach ($ties as [$tie, $dir]) {
            if (!isset($used[$tie])) {
                $used[$tie] = true;
                $order[] = self::identifyingSort($tie) . " $dir";
                if (self::identifyingSort($tie) !== $tie) {
                    $stored[$tie] ??= "$tie $dir";
                }
            }
        }
        if ($tieBreaker !== null && !isset($used[$tieBreaker])) {
            $order[] = "$tieBreaker $direction";
        }
        if ($tieBreaker === null) {
            $order = [...$order, ...array_values($stored)];
        }

        return implode(', ', $order);
    }

    /**
     * Sort by a stored code's label, as the list shows it, not by the code.
     *
     * Some tests store a result as the id of a row in their result list (TB
     * stores 4 for "Positive" and 5 for "Invalid"). The list shows the label,
     * so a sort on the id puts the rows in an order the user cannot follow.
     * $labels maps each code to the label shown for it. A code with no label
     * is shown as it is stored, and sorts the same way. A code matches byte for
     * byte, as the list's own lookup matches it: "A-POS" is not "a-pos". Codes
     * go in as hex, so a caller that folds the whitespace of its ORDER BY cannot
     * change one. A code whose label is NULL is shown as stored, so it is left
     * to the fallback. A label is quoted text: a caller must not fold the
     * whitespace of the ORDER BY it is part of.
     *
     * @param array<int|string, ?string> $labels
     */
    public static function byLabel(DatabaseService $db, string $column, array $labels): string
    {
        $cases = [];
        foreach ($labels as $code => $label) {
            if ($label !== null) {
                // Labels are stored with < > & encoded: sort the text shown.
                $shown = html_entity_decode($label, ENT_QUOTES | ENT_HTML5);
                $cases[] = "WHEN X'" . bin2hex((string) $code) . "' THEN " . $db->quote($shown);
            }
        }
        if ($cases === []) {
            return $column;
        }
        return "CASE CAST($column AS BINARY) " . implode(' ', $cases) . " ELSE $column END";
    }

    /**
     * A sort on a column that a request can store encrypted.
     *
     * Each encrypted value carries a random nonce, so its order means nothing.
     * The sort treats an encrypted row's value as empty: rows stored as plain
     * text sort by their value, and encrypted rows sort together where empty
     * values go. The flag is read from the table the column belongs to (its
     * alias), or unqualified for an unqualified column.
     *
     * Encrypted rows then tie. A sort with no unique tie-breaker ends with the
     * stored values: each ciphertext differs, so tied rows keep one order from
     * page to page. With a tie-breaker it is left out, so a sort on an indexed
     * expression and the primary key still reads that index.
     */
    private static function identifyingSort(string $column): string
    {
        $pattern = '/(?<![\w.`])(?:([A-Za-z_]\w*)\.)?(?:' . self::ENCRYPTABLE_COLUMNS . ')(?![\w`])/';
        // Text in quotes is a value, such as a result label, never a column.
        $identifiers = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", "''", $column);
        if (!preg_match($pattern, $identifiers, $match)) {
            return $column;
        }
        $flag = ($match[1] ?? '') !== '' ? "{$match[1]}.is_encrypted" : 'is_encrypted';
        return "IF($flag = 'yes', NULL, $column)";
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
