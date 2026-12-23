<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CustomTestAnalyzerSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** How a Custom Test's settings read what an analyzer sends. Nothing is guessed. */
final class CustomTestAnalyzerSetupTest extends TestCase
{
    /** @param array<string, mixed> $changes */
    private static function customTest(array $changes = []): CustomTestAnalyzerSetup
    {
        return new CustomTestAnalyzerSetup(array_replace_recursive([
            'sub_test_name' => ['1' => 'HPV 16', '2' => 'Load'],
            'methods' => ['1' => [7], '2' => ['8']],
            'result_type' => ['1' => 'qualitative', '2' => 'quantitative'],
            'analyzer_names' => ['1' => 'HPV16, HPV 16', '2' => 'LOAD'],
            'qualitative' => [
                'expectedResult' => ['1' => ['1' => 'Positive', '2' => 'Negative', '3' => 'Low']],
                'analyzerValues' => ['1' => ['1' => 'POS; DETECTED', '2' => 'NEG, NOT DETECTED', '3' => '&lt;20']],
            ],
        ], $changes), [7 => 'Method A', 8 => 'Method B'], [3 => 'IU/mL', 4 => "\u{00B5}g/L"]);
    }

    public function testNamesMatchWholeAndWithoutCaseOrExtraSpaces(): void
    {
        self::assertSame([1], self::customTest()->groupsNamed(['hpv  16']));
        self::assertSame([1], self::customTest()->groupsNamed(['other', 'HPV16']));
        self::assertSame([], self::customTest()->groupsNamed(['HPV']));
        self::assertSame([], self::customTest()->groupsNamed(['HPV161', '']));
    }

    public function testNamesOfARemovedGroupAreIgnored(): void
    {
        $config = ['sub_test_name' => ['1' => 'A'], 'analyzer_names' => ['2' => 'X']];
        $setup = new CustomTestAnalyzerSetup($config, [], []);
        self::assertSame([], $setup->groupsNamed(['X']));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function answers(): iterable
    {
        yield 'the answer itself' => ['positive', 'Positive'];
        yield 'a listed value' => ['Detected', 'Positive'];
        yield 'not a part of a value' => ['NOT  DETECTED', 'Negative'];
        yield 'a value the form saved encoded' => ['<20', 'Low'];
        yield 'an unlisted value' => ['Failed', null];
        yield 'an empty value' => ['', null];
    }

    #[DataProvider('answers')]
    public function testAnAnswerIsReadOnlyFromItsOwnValues(string $sent, ?string $answer): void
    {
        self::assertSame(
            $answer === null
                ? CustomTestAnalyzerSetup::UNKNOWN_RESULT
                : ['method' => 'Method A', 'result' => $answer, 'unit' => null],
            self::customTest()->read(1, $sent, '')
        );
    }

    public function testAValueTwoAnswersClaimIsNotRead(): void
    {
        $setup = self::customTest(['qualitative' => ['analyzerValues' => ['1' => ['2' => 'POS']]]]);
        self::assertSame(CustomTestAnalyzerSetup::UNKNOWN_RESULT, $setup->read(1, 'POS', ''));
    }

    public function testAValueThatHoldsACommaMatchesWhole(): void
    {
        $setup = self::customTest(['qualitative' => ['analyzerValues' => ['1' => ['1' => 'HR HPV, 16']]]]);
        self::assertSame('Positive', $setup->read(1, 'hr hpv, 16', '')['result'] ?? null);
    }

    /** @return iterable<string, array{string, string, array{string, ?int}|string}> */
    public static function numbers(): iterable
    {
        yield 'no unit' => ['12.5', '', ['12.5', null]];
        yield 'unit column' => ['1500', 'iu / ml', ['1500', 3]];
        yield 'unit in the result' => ['1500 IU/mL', '', ['1500', 3]];
        yield 'the other micro sign' => ['4', "\u{03BC}g/L", ['4', 4]];
        yield 'exponent' => ['1.2E+03', 'IU/mL', ['1.2E+03', 3]];
        yield 'another unit' => ['3.2', 'log IU/mL', CustomTestAnalyzerSetup::UNKNOWN_UNIT];
        yield 'two units that differ' => ['3 cp/mL', 'IU/mL', CustomTestAnalyzerSetup::UNKNOWN_UNIT];
        yield 'below a limit' => ['<20', 'IU/mL', CustomTestAnalyzerSetup::UNKNOWN_RESULT];
        yield 'a grouped number' => ['1,500', '', CustomTestAnalyzerSetup::UNKNOWN_RESULT];
        yield 'two numbers' => ['1 500', '', CustomTestAnalyzerSetup::UNKNOWN_RESULT];
        yield 'words' => ['Failed', '', CustomTestAnalyzerSetup::UNKNOWN_RESULT];
    }

    /** @param array{string, ?int}|string $expected */
    #[DataProvider('numbers')]
    public function testANumberKeepsItsUnitOrIsNotRead(string $sent, string $unit, array|string $expected): void
    {
        self::assertSame(
            is_string($expected)
                ? $expected
                : ['method' => 'Method B', 'result' => $expected[0], 'unit' => $expected[1]],
            self::customTest()->read(2, $sent, $unit)
        );
    }

    public function testAGroupWithSeveralMethodsIsNotRead(): void
    {
        self::assertSame(
            CustomTestAnalyzerSetup::UNKNOWN_TEST,
            self::customTest(['methods' => ['1' => [7, 8]]])->read(1, 'POS', '')
        );
    }

    public function testAMethodAnotherGroupAlsoHasIsNotRead(): void
    {
        $setup = self::customTest(['sub_test_name' => ['3' => 'HPV 18'], 'methods' => ['3' => ['7']]]);
        self::assertSame(CustomTestAnalyzerSetup::UNKNOWN_TEST, $setup->read(1, 'POS', ''));
        self::assertIsArray($setup->read(2, '3', ''));

        // Left behind by a group that was removed from the test.
        self::assertIsArray(self::customTest(['methods' => ['3' => ['7']]])->read(1, 'POS', ''));
    }

    public function testAMegaUnitIsNotTheMilliUnit(): void
    {
        $setup = static fn(string $unit): CustomTestAnalyzerSetup => new CustomTestAnalyzerSetup([
            'sub_test_name' => ['1' => 'Load'], 'methods' => ['1' => [7]], 'result_type' => ['1' => 'quantitative'],
        ], [7 => 'Method A'], [3 => $unit]);

        self::assertSame(CustomTestAnalyzerSetup::UNKNOWN_UNIT, $setup('mIU/mL')->read(1, '2', 'MIU/mL'));
        self::assertSame(CustomTestAnalyzerSetup::UNKNOWN_UNIT, $setup('MIU/mL')->read(1, '2 mIU/mL', ''));
        self::assertSame(3, $setup('mIU/mL')->read(1, '2', 'miu/ml')['unit']);
        self::assertSame(3, $setup('mmol/L')->read(1, '2', 'mmol/l')['unit']);
        self::assertSame(3, $setup('mol/L')->read(1, '2', 'Mol/L')['unit']);
    }
}
