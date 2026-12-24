<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Exceptions\SystemException;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sqids\Sqids;

/** The choices of a Dualbox reach the server as one field, for one ID or for thousands. */
final class PostedIdsTest extends TestCase
{
    /** @return iterable<string, array{mixed, list<int>}> */
    public static function values(): iterable
    {
        $many = range(1, 5000);
        yield 'none' => ['[]', []];
        yield 'one' => ['["7"]', [7]];
        yield 'order kept, each once' => ['["9","2","9",2]', [9, 2]];
        yield '5,000' => [json_encode(array_map(strval(...), $many)), $many];
        yield 'a page open before the update' => [(new Sqids())->encode([9, 2]), [9, 2]];
        yield 'one, before the update' => [(new Sqids())->encode([7]), [7]];
        yield 'no field' => [null, []];
        yield 'an empty field' => ['', []];
        yield 'an array, before the update' => [['7', '7', '8'], [7, 8]];
    }

    /** @return iterable<string, array{mixed}> */
    public static function damaged(): iterable
    {
        yield 'broken JSON' => ['["7"'];
        yield 'broken Sqids' => ['7,8'];
        yield 'Sqids without the end' => [substr((new Sqids())->encode([7, 8]), 0, 3)];
        yield 'SQL' => ['["3","7 OR 1=1"]'];
        yield 'zero' => ['["0"]'];
        yield 'negative' => ['[-1]'];
        yield 'fraction' => ['[1.5]'];
        yield 'true' => ['[true]'];
        yield 'null' => ['[null]'];
        yield 'a list in the list' => ['[["8"]]'];
        yield 'an object' => ['[{"a":1}]'];
        yield 'an array with text' => [['7', 'x']];
    }

    /** @param list<int> $ids */
    #[DataProvider('values')]
    public function testItReadsTheIds(mixed $posted, array $ids): void
    {
        // What the pages do with every posted value first.
        self::assertSame($ids, MiscUtility::postedIds(_sanitizeInput($posted)));
    }

    /** A save replaces the old choices, so a damaged list must not count as an empty one. */
    #[DataProvider('damaged')]
    public function testItRefusesADamagedList(mixed $posted): void
    {
        $this->expectException(SystemException::class);
        $this->expectExceptionCode(400);
        MiscUtility::postedIds(_sanitizeInput($posted));
    }

    public function testItReadsTexts(): void
    {
        self::assertSame([], MiscUtility::postedTexts(null));
        self::assertSame([], MiscUtility::postedTexts('[]'));
        self::assertSame(['Sample ID', 'Is Patient Pregnant?'], MiscUtility::postedTexts(
            _sanitizeInput('["Sample ID","Is Patient Pregnant?","Sample ID"]')
        ));
        self::assertSame(['Urgency'], MiscUtility::postedTexts(['Urgency']));
        foreach (['["Urgency"', 'Urgency', '[true]', '[["Urgency"]]'] as $damaged) {
            try {
                MiscUtility::postedTexts($damaged);
                self::fail($damaged);
            } catch (SystemException $e) {
                self::assertSame(400, $e->getCode());
            }
        }
    }
}
