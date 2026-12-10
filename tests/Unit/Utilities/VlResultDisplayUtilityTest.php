<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\VlResultDisplayUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VlResultDisplayUtilityTest extends TestCase
{
    /** @return array<string, array{0:mixed, 1:string}> */
    public static function results(): array
    {
        return [
            'cobas 10*-1 result stored as a decimal' => ['28.6', '29'],
            'cobas lower limit of quantitation' => ['20.0', '20'],
            'half rounds away from zero' => ['28.5', '29'],
            'just below a half' => ['28.49', '28'],
            'below a threshold' => ['999.4', '999'],
            'whole number unchanged' => ['286', '286'],
            'float from the database' => [1234.56, '1235'],
            'integer from the database' => [5000, '5000'],
            'scientific notation' => ['1.23E+04', '12300'],
            'large result prints without an exponent' => ['1.5E+07', '15000000'],
            'surrounding spaces' => [' 28.6 ', '29'],
            'text keeps its spacing' => [' Target Not Detected', ' Target Not Detected'],
            'text result untouched' => ['Target Not Detected', 'Target Not Detected'],
            'lower bound untouched' => ['< 20', '< 20'],
            'encoded lower bound left encoded' => ['&lt; 40', '&lt; 40'],
            'encoded upper bound left encoded' => ['&gt; 10000000', '&gt; 10000000'],
            'log result with its unit untouched' => ['1.46 Log', '1.46 Log'],
            'unconverted cobas result untouched' => ['286 10*-1.{copies}/mL', '286 10*-1.{copies}/mL'],
            'empty' => ['', ''],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('results')]
    public function testCopiesIsShownAsAWholeNumber(mixed $stored, string $expected): void
    {
        $this->assertSame($expected, VlResultDisplayUtility::copies($stored));
    }

    /**
     * Every VL result PDF prints the result through the helper. A PDF that
     * rounds on its own (to two decimals, as they all did) prints 28.6.
     *
     * @return array<string, array{0:string}>
     */
    public static function resultPdfs(): array
    {
        $files = glob(dirname(__DIR__, 3) . '/app/vl/results/pdf/result-pdf-*.php') ?: [];
        $cases = [];
        foreach ($files as $file) {
            $cases[basename($file)] = [$file];
        }
        return $cases;
    }

    #[DataProvider('resultPdfs')]
    public function testResultPdfPrintsCopiesThroughTheHelper(string $file): void
    {
        $source = (string) file_get_contents($file);

        $this->assertStringContainsString(
            "VlResultDisplayUtility::copies(\$result['result'] ?? '')",
            $source,
            basename($file) . ' must print the result with VlResultDisplayUtility::copies()'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/round\(\s*\(float\)\s*\$decodedResult/',
            $source,
            basename($file) . ' still rounds the result itself'
        );
    }
}
