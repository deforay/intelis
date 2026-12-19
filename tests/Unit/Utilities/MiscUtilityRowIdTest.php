<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MiscUtility::rowIdOrNull() reads a posted id by the same rule the 5.9.26
 * migration uses for sample_batch_id: a whole number from 1 to the largest INT,
 * leading zeros allowed, and nothing else.
 */
final class MiscUtilityRowIdTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?int}> */
    public static function values(): iterable
    {
        yield 'plain' => ['12', 12];
        yield 'leading zeros' => ['007', 7];
        yield 'ten digits' => ['1000000000', 1000000000];
        yield 'largest INT' => ['2147483647', 2147483647];
        yield 'past the largest INT' => ['2147483648', null];
        yield 'eleven digits' => ['99999999999', null];
        yield 'int' => [5, 5];
        yield 'int past the largest INT' => [2147483648, null];
        yield 'empty' => ['', null];
        yield 'zero' => ['0', null];
        yield 'zeros' => ['00', null];
        yield 'int zero' => [0, null];
        yield 'negative' => ['-3', null];
        yield 'leading space' => [' 5', null];
        yield 'trailing newline' => ["5\n", null];
        yield 'number then text' => ['12abc', null];
        yield 'text' => ['abc', null];
        yield 'decimal' => ['1.5', null];
        yield 'null' => [null, null];
        yield 'array' => [['1'], null];
        yield 'float' => [7.0, null];
    }

    #[DataProvider('values')]
    public function testReadsOnlyAWholeNumberInRange(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, MiscUtility::rowIdOrNull($value));
    }
}
