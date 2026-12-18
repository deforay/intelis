<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Database\UnusedJoinPruner;
use PhpMyAdmin\SqlParser\Components\Expression;
use PhpMyAdmin\SqlParser\Parser;
use PhpMyAdmin\SqlParser\Statements\SelectStatement;
use PHPUnit\Framework\TestCase;

/**
 * UnusedJoinPruner drops a LEFT JOIN from a count only when the join cannot
 * change the number. Each test here is one way a join can change it, and the
 * join must stay. The database side (which keys count as unique) is faked:
 * every table has a unique key on `id`, and `pair` has one on (a, b).
 */
final class UnusedJoinPrunerTest extends TestCase
{
    /** The count query the pruner leaves, as text. */
    private static function countSql(string $sql, ?callable $keys = null): string
    {
        $statement = (new Parser($sql))->statements[0];
        self::assertInstanceOf(SelectStatement::class, $statement);
        $pruned = UnusedJoinPruner::prune($statement, $keys ?? self::keys(...));
        $pruned->expr = [new Expression('COUNT(*)')];
        $pruned->order = null;
        $pruned->limit = null;
        return $pruned->build();
    }

    /**
     * @param list<string> $tables
     * @return array<string, list<list<string>>>
     */
    private static function keys(array $tables): array
    {
        $keys = [];
        foreach ($tables as $table) {
            $keys[$table] = $table === 'pair' ? [['a', 'b']] : [['id']];
        }
        return $keys;
    }

    public function testAJoinOnAKeyThatNothingNamesIsDropped(): void
    {
        self::assertSame(
            'SELECT COUNT(*) FROM s AS `vl` WHERE vl.status != 12',
            self::countSql(
                'SELECT vl.*, f.name FROM s AS vl LEFT JOIN f ON f.id = vl.facility_id
                    LEFT JOIN `t` AS `b` ON b.id = vl.batch AND b.kind = \'x\' AND b.gone IS NULL
                    WHERE vl.status != 12 ORDER BY vl.id DESC LIMIT 0,10'
            )
        );
    }

    public function testAJoinTheWhereClauseNamesStays(): void
    {
        $count = self::countSql('SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.batch WHERE b.code = 5');
        self::assertStringContainsString('LEFT JOIN t', $count);

        $count = self::countSql('SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.batch WHERE `b`.`code` = 5');
        self::assertStringContainsString('LEFT JOIN t', $count, 'named in backticks');

        $count = self::countSql(
            'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.batch WHERE EXISTS (SELECT 1 FROM u WHERE u.x = b.y)'
        );
        self::assertStringContainsString('LEFT JOIN t', $count, 'named inside a subquery');
    }

    public function testAJoinAnotherJoinReadsStaysUntilThatJoinGoes(): void
    {
        $count = self::countSql(
            'SELECT 1 FROM s vl LEFT JOIN f ON f.id = vl.facility LEFT JOIN g ON g.id = f.state WHERE g.name = 1'
        );
        self::assertStringContainsString('LEFT JOIN f', $count);
        self::assertStringContainsString('LEFT JOIN g', $count);

        self::assertSame(
            'SELECT COUNT(*) FROM s AS `vl`',
            self::countSql('SELECT 1 FROM s vl LEFT JOIN f ON f.id = vl.facility LEFT JOIN g ON g.id = f.state')
        );
    }

    public function testAJoinThatCanMatchManyRowsStays(): void
    {
        foreach (
            [
                'not a key' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.sample = vl.id',
                'part of a key' => 'SELECT 1 FROM s vl LEFT JOIN pair p ON p.a = vl.id',
                'OR' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x OR b.id = vl.y',
                'OR in brackets' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.k = 1 AND (b.id = vl.x OR b.id = vl.y)',
                'key set from itself' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = b.parent',
                'not equal' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id >= vl.x',
                'null-safe equal' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id <=> vl.x',
                'a function' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = COALESCE(vl.x, vl.y)',
                'arithmetic' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x + 1',
                'negated' => 'SELECT 1 FROM s vl LEFT JOIN t b ON NOT b.id = vl.x',
                'unqualified' => 'SELECT 1 FROM s vl LEFT JOIN t b ON id = vl.x',
                'negated pair' => 'SELECT 1 FROM s vl LEFT JOIN t b ON NOT (b.code = vl.c AND b.id = vl.x)',
                'negated bang' => 'SELECT 1 FROM s vl LEFT JOIN t b ON !(b.k = 1) AND b.id = vl.x',
                'in brackets' => 'SELECT 1 FROM s vl LEFT JOIN t b ON (b.id = vl.x AND b.k = 1)',
                'between' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.k BETWEEN 1 AND 2 AND b.id = vl.x',
                'or with pipes' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x || b.k = 1',
                'AND in a quoted name' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.`flag = 1 AND b.id` = vl.x',
                'AND in a string' => "SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x AND b.k = 'a AND b.id = 1'",
            ] as $case => $sql
        ) {
            self::assertStringContainsString(' JOIN t', str_replace('pair', 't', self::countSql($sql)), $case);
        }

        self::assertSame(
            'SELECT COUNT(*) FROM s AS `vl`',
            self::countSql('SELECT 1 FROM s vl LEFT JOIN pair p ON p.b = vl.y AND p.a = vl.x'),
            'every column of the key'
        );

        self::assertSame(
            'SELECT COUNT(*) FROM s AS `vl`',
            self::countSql('SELECT 1 FROM s vl LEFT JOIN t b ON `b`.`id` = `vl`.`x` AND `b`.`k` IS NOT NULL'),
            'names in backticks'
        );
    }

    public function testATableWithNoUsableKeyStays(): void
    {
        $count = self::countSql('SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x', fn(array $tables) => []);

        self::assertStringContainsString('LEFT JOIN t', $count);
    }

    public function testOnlyLeftJoinsOnTablesAreDropped(): void
    {
        foreach (
            [
                'inner' => 'SELECT 1 FROM s vl INNER JOIN t b ON b.id = vl.x',
                'plain' => 'SELECT 1 FROM s vl JOIN t b ON b.id = vl.x',
                'right' => 'SELECT 1 FROM s vl RIGHT JOIN t b ON b.id = vl.x',
                'subquery' => 'SELECT 1 FROM s vl LEFT JOIN (SELECT id FROM t) b ON b.id = vl.x',
                'other database' => 'SELECT 1 FROM s vl LEFT JOIN other.t b ON b.id = vl.x',
            ] as $case => $sql
        ) {
            self::assertStringContainsString('JOIN', self::countSql($sql), $case);
        }
    }

    public function testNothingIsDroppedFromAQueryThatReadsColumnsByName(): void
    {
        foreach (
            [
                'group' => 'SELECT vl.x FROM s vl LEFT JOIN t b ON b.id = vl.x GROUP BY vl.x',
                'distinct' => 'SELECT DISTINCT vl.x FROM s vl LEFT JOIN t b ON b.id = vl.x',
                'using' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x LEFT JOIN u USING (code)',
                'natural' => 'SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x NATURAL LEFT JOIN u',
            ] as $case => $sql
        ) {
            self::assertStringContainsString('JOIN t', self::countSql($sql), $case);
        }
    }

    public function testANameThatOnlyEndsLikeTheAliasDoesNotKeepIt(): void
    {
        self::assertSame(
            'SELECT COUNT(*) FROM s AS `vl` WHERE r_b.x = 1',
            self::countSql('SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x WHERE r_b.x = 1')
        );
    }

    public function testTextThatLooksLikeTheAliasKeepsIt(): void
    {
        $count = self::countSql("SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x WHERE vl.code LIKE '%b.1%'");

        self::assertStringContainsString('LEFT JOIN t', $count);
    }

    public function testTheStatementPassedInIsLeftAsItIs(): void
    {
        $statement = (new Parser('SELECT 1 FROM s vl LEFT JOIN t b ON b.id = vl.x'))->statements[0];
        self::assertInstanceOf(SelectStatement::class, $statement);

        UnusedJoinPruner::prune($statement, self::keys(...));

        self::assertCount(1, $statement->join);
    }
}
