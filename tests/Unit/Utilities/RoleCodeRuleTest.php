<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\RoleCodeRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A new role's code is made from its name when the typed code has no letter,
 * is unique among the saved codes, and is never API or AD.
 */
final class RoleCodeRuleTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function names(): array
    {
        return [
            'words joined by underscores' => ['Lab Manager', 'LAB_MANAGER'],
            'accents dropped' => ['Infirmière chef', 'INFIRMIERE_CHEF'],
            'punctuation collapsed' => ['  Data-entry (TB) / VL  ', 'DATA_ENTRY_TB_VL'],
            'saved entity decoded' => ['Lab &amp; Admin', 'LAB_ADMIN'],
            'capped, no trailing underscore' => [str_repeat('a', 29) . ' b', str_repeat('A', 29)],
        ];
    }

    #[DataProvider('names')]
    public function testANameBecomesACode(string $name, string $code): void
    {
        self::assertSame($code, RoleCodeRule::forNewRole('', $name, []));
    }

    public function testANumberTypedAsTheCodeIsReplacedByOneFromTheName(): void
    {
        self::assertSame('TB', RoleCodeRule::forNewRole('123', 'TB', []));
    }

    public function testATypedCodeWithALetterIsKeptInCodeForm(): void
    {
        self::assertSame('TB_TECH_1', RoleCodeRule::forNewRole('tb tech 1', 'Anything', []));
    }

    public function testANameWithNoLetterGivesROLE(): void
    {
        self::assertSame('ROLE', RoleCodeRule::forNewRole('', '123', []));
    }

    public function testATakenCodeGetsTheNextFreeNumber(): void
    {
        self::assertSame('TB_3', RoleCodeRule::forNewRole('', 'TB', ['tb', 'TB_2']));
    }

    public function testApiAndAdAreNeverGiven(): void
    {
        self::assertSame('API_2', RoleCodeRule::forNewRole('', 'Api', []));
        self::assertSame('AD_2', RoleCodeRule::forNewRole('ad', 'x', []));
    }

    public function testASuffixKeepsTheCodeWithinTheLimit(): void
    {
        $long = str_repeat('A', 30);
        $code = RoleCodeRule::forNewRole($long, '', [$long]);
        self::assertSame(str_repeat('A', 28) . '_2', $code);
    }
}
