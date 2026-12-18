<?php

declare(strict_types=1);

namespace App\Services\Database;

use PhpMyAdmin\SqlParser\Components\Expression;
use PhpMyAdmin\SqlParser\Components\JoinKeyword;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;

/**
 * Removes the LEFT JOINs that cannot change a COUNT(*), so a listing's count
 * reads one table instead of ten.
 *
 * MySQL never drops an unused LEFT JOIN by itself. The VL request list joins
 * nine lookup tables for the names it shows, and on 591,582 rows those joins
 * made the count take 1.7 s instead of 0.2 s.
 *
 * A LEFT JOIN keeps every row on its left. It can only add rows, and only when
 * one row on the left matches more than one row on the right. So a LEFT JOIN
 * leaves the count unchanged when all of these hold:
 *
 * - nothing outside its own ON clause names it: not WHERE, not another join;
 * - its ON clause has no OR, and sets every column of a unique key of the
 *   joined table equal to something that does not read the joined table. Then
 *   at most one row can match;
 * - every column of that key is an integer of at most 32 bits. MySQL compares
 *   a number with a string as doubles, where '1', '01' and '1abc' are all 1, so
 *   a string key compared with a number can match many rows. Distinct 32-bit
 *   integers stay distinct as doubles;
 * - the query has no GROUP BY, HAVING, DISTINCT or UNION, and no NATURAL or
 *   USING join, which match on column names the dropped table may supply.
 *
 * When anything is unclear, the join stays. A missed join costs time, a wrong
 * drop costs a wrong count.
 */
final class UnusedJoinPruner
{
    /** Integer types whose every value is exact as a double. */
    public const array EXACT_INTEGER_TYPES = ['tinyint', 'smallint', 'mediumint', 'int'];

    /** "name.column", optionally in backticks: group 1 the name, group 2 the column. */
    /** A name, either wholly in backticks or not at all. */
    private const string IDENTIFIER = '(?:`[A-Za-z0-9_$]+`|[A-Za-z0-9_$]+)';

    /** "name.column": group 1 the name, group 2 the column, backticks kept. */
    private const string REFERENCE = '(' . self::IDENTIFIER . ')\\s*\\.\\s*(' . self::IDENTIFIER . ')';

    /**
     * A copy of the statement without the joins that cannot change its count.
     * The statement passed in is left as it is.
     *
     * @param callable(list<string>): array<string, list<list<string>>> $uniqueKeys
     *        Takes table names. Gives, per table, its unique keys whose columns
     *        are all of EXACT_INTEGER_TYPES, each key as its column names.
     */
    public static function prune(SelectStatement $statement, callable $uniqueKeys): SelectStatement
    {
        $statement = clone $statement;
        if (!self::mayPrune($statement)) {
            return $statement;
        }

        $candidates = [];
        foreach ($statement->join as $index => $join) {
            $table = self::candidateTable($join);
            if ($table !== null) {
                $candidates[$index] = $table;
            }
        }
        if ($candidates === []) {
            return $statement;
        }

        $keys = $uniqueKeys(array_values(array_unique($candidates)));

        // Later joins go first: dropping one can leave an earlier join that only
        // it named unused, so the loop runs until a pass drops nothing.
        do {
            $dropped = false;
            foreach (array_reverse(array_keys($statement->join), true) as $index) {
                if (!isset($candidates[$index])) {
                    continue;
                }
                $join = $statement->join[$index];
                $name = $join->expr->alias ?: $candidates[$index];
                if (!self::matchesAtMostOneRow($join, $name, $keys[$candidates[$index]] ?? [])) {
                    unset($candidates[$index]);
                    continue;
                }

                $without = clone $statement;
                $without->join = $statement->join;
                unset($without->join[$index]);
                $without->join = array_values($without->join);
                if (self::names($without, $name)) {
                    continue;
                }

                $statement = $without;
                $candidates = self::reindex($candidates, $index);
                $dropped = true;
                break;
            }
        } while ($dropped);

        if ($statement->join === []) {
            $statement->join = null;
        }

        return $statement;
    }

    private static function mayPrune(SelectStatement $statement): bool
    {
        if (empty($statement->join)) {
            return false;
        }
        if (
            !empty($statement->group) || !empty($statement->having) || !empty($statement->union)
            || $statement->into !== null || $statement->procedure !== null
            || ($statement->options?->has('DISTINCT') ?? false)
            || ($statement->options?->has('DISTINCTROW') ?? false)
        ) {
            return false;
        }
        foreach ($statement->join as $join) {
            if (!$join instanceof JoinKeyword || str_starts_with((string) $join->type, 'NATURAL') || $join->using !== null) {
                return false;
            }
        }
        return true;
    }

    /** The table a join reads, when the join may be dropped at all. */
    private static function candidateTable(JoinKeyword $join): ?string
    {
        $expr = $join->expr;
        if (
            $join->type !== 'LEFT' || empty($join->on) || !$expr instanceof Expression
            || $expr->subquery !== null || $expr->database !== null || $expr->table === null
            || !preg_match('/\A[A-Za-z0-9_$]+\z/', $expr->table)
            || ($expr->alias !== null && !preg_match('/\A[A-Za-z0-9_$]+\z/', $expr->alias))
        ) {
            return null;
        }
        return $expr->table;
    }

    /**
     * Whether the ON clause pins every column of one of the keys.
     *
     * The clause must be a plain chain of simple pieces joined by AND, read
     * from its text. A piece may be "column = value", another comparison of a
     * column with a value, or "column IS [NOT] NULL". Anything else, such as
     * brackets, NOT, OR, BETWEEN or a function, keeps the join: in
     * "NOT (b.code = x AND b.id = y)" the "b.id = y" pins nothing.
     *
     * @param list<list<string>> $keys
     */
    private static function matchesAtMostOneRow(JoinKeyword $join, string $name, array $keys): bool
    {
        if ($keys === []) {
            return false;
        }

        $text = trim(implode(' ', array_map(fn($condition) => $condition->expr, $join->on)));
        $pinned = [];
        foreach (preg_split('/\s+AND\s+|\s*&&\s*/i', $text) as $piece) {
            $piece = trim($piece);
            if (preg_match('/\A' . self::REFERENCE . '\s+IS\s+(?:NOT\s+)?NULL\z/i', $piece)) {
                continue;
            }
            $sides = self::comparison($piece);
            if ($sides === null) {
                return false;
            }
            [$left, $operator, $right] = $sides;
            if ($operator !== '=') {
                continue;
            }
            foreach ([[$left, $right], [$right, $left]] as [$column, $value]) {
                if (
                    preg_match('/\A' . self::REFERENCE . '\z/', $column, $m)
                    && strcasecmp(trim($m[1], '`'), $name) === 0
                    && !self::textNames($value, $name)
                ) {
                    $pinned[strtolower(trim($m[2], '`'))] = true;
                }
            }
        }

        foreach ($keys as $key) {
            $covered = $key !== [];
            foreach ($key as $column) {
                $covered = $covered && isset($pinned[strtolower($column)]);
            }
            if ($covered) {
                return true;
            }
        }
        return false;
    }

    /**
     * "a op b" split into its sides, when each side is a column or a plain
     * literal and op compares them.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function comparison(string $piece): ?array
    {
        // A backtick or quote left open, as when the split at AND cut through
        // a quoted name or a string, matches neither, so the join stays.
        $reference = self::IDENTIFIER . '\\s*\\.\\s*' . self::IDENTIFIER;
        $value = '(?:' . $reference . '|-?[0-9]+(?:\\.[0-9]+)?|\'[^\'\\\\]*\')';
        $pattern = '/\A(?<left>' . $value . ')\s*(?<op>=|<>|!=|<=|>=|<|>)\s*(?<right>' . $value . ')\z/';
        if (!preg_match($pattern, $piece, $m)) {
            return null;
        }
        return [$m['left'], $m['op'], $m['right']];
    }

    /** Whether the statement, read as text, names the table anywhere. */
    private static function names(SelectStatement $statement, string $name): bool
    {
        $probe = clone $statement;
        $probe->expr = [new Expression('1')];
        $probe->order = null;
        $probe->limit = null;
        return self::textNames($probe->build(), $name);
    }

    /**
     * Whether "name." or "`name`." appears. Reads string literals too, so a
     * search term that happens to look like a reference keeps the join.
     */
    private static function textNames(string $sql, string $name): bool
    {
        $quoted = preg_quote($name, '/');
        return (bool) preg_match('/(?<![A-Za-z0-9_$])`?' . $quoted . '`?\s*\./i', $sql);
    }

    /**
     * @param array<int, string> $candidates
     * @return array<int, string>
     */
    private static function reindex(array $candidates, int $dropped): array
    {
        $shifted = [];
        foreach ($candidates as $index => $table) {
            if ($index < $dropped) {
                $shifted[$index] = $table;
            } elseif ($index > $dropped) {
                $shifted[$index - 1] = $table;
            }
        }
        return $shifted;
    }
}
