<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MiscUtilityYesOrNoTest extends TestCase
{
    /** @return iterable<array{mixed, string}> */
    public static function values(): iterable
    {
        foreach ([true, 1, '1', 'true', 'tru', 'yes', 'YES', ' Yes '] as $yes) {
            yield [$yes, 'yes'];
        }
        foreach ([false, 0, '0', 'false', 'fal', 'no', '', null, 'other', [], ['yes']] as $no) {
            yield [$no, 'no'];
        }
    }

    #[DataProvider('values')]
    public function testAnswersOnlyYesOrNo(mixed $value, string $expected): void
    {
        self::assertSame($expected, MiscUtility::yesOrNo($value));
    }
}
