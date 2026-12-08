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
            'long words shortened to three letters' => ['TB Monitoring', 'TB-MON'],
            'words of four letters kept' => ['Lab Data Manager', 'LAB-DATA-MAN'],
            'accents dropped' => ['Infirmière chef', 'INF-CHEF'],
            'punctuation collapsed' => ['  Data-entry (TB) / VL  ', 'DATA-ENT-TB-VL'],
            'word with a digit kept' => ['COVID19 Reviewer', 'COVID19-REV'],
            'long name keeps its last words' => ['Laboratory Monitoring Technicians TB', 'LAB-MON-TEC-TB'],
            'saved entity decoded' => ['Lab &amp; Admin', 'LAB-ADM'],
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

    public function testATypedCodeWithALetterIsKeptInCodeFormNotShortened(): void
    {
        self::assertSame('TB-MONITORING-1', RoleCodeRule::forNewRole('tb monitoring_1', 'Anything', []));
    }

    public function testANameWithNoLetterGivesROLE(): void
    {
        self::assertSame('ROLE', RoleCodeRule::forNewRole('', '123', []));
    }

    public function testATakenCodeGetsTheNextFreeNumber(): void
    {
        self::assertSame('TB-3', RoleCodeRule::forNewRole('', 'TB', ['tb', 'TB-2']));
    }

    public function testApiAndAdAreNeverGiven(): void
    {
        self::assertSame('API-2', RoleCodeRule::forNewRole('', 'Api', []));
        self::assertSame('AD-2', RoleCodeRule::forNewRole('ad', 'x', []));
    }

    public function testASuffixKeepsTheCodeWithinTheLimit(): void
    {
        $long = str_repeat('A', 30);
        $code = RoleCodeRule::forNewRole($long, '', [$long]);
        self::assertSame(str_repeat('A', 28) . '-2', $code);
    }
}
