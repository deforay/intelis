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
            'log stored as the result is not rounded' => ['6.51', '6.51'],
            'log of 20 copies stored as the result' => ['1.3', '1.3'],
            'log stored as a float' => [3.09, '3.09'],
            'whole number below 10' => ['8', '8'],
            'lowest value that is rounded' => ['10.4', '10'],
            'empty' => ['', ''],
            'null' => [null, ''],
        ];
    }

    #[DataProvider('results')]
    public function testCopiesIsShownAsAWholeNumber(mixed $stored, string $expected): void
    {
        $this->assertSame($expected, VlResultDisplayUtility::copies($stored));
    }

    #[DataProvider('results')]
    public function testIuPerMlFollowsTheSameRules(mixed $stored, string $expected): void
    {
        $this->assertSame($expected, VlResultDisplayUtility::iuPerMl($stored));
    }

    /**
     * Grids and exports print a stored viral load through the helper, never as
     * stored: VL `result`, and the hepatitis HCV and HBV counts. Hepatitis
     * `result` is the interpretation, not a count. The reference lists are
     * excluded: their `result` is an option name, not a measurement.
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function listingFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/app';
        $cases = [];
        $columns = ['vl' => 'result', 'hepatitis' => 'hcv_vl_count|hbv_vl_count'];
        foreach ($columns as $module => $column) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$module"));
            foreach ($files as $file) {
                $path = $file->getPathname();
                if (str_ends_with($path, '.php') && !str_contains($path, '/reference/')) {
                    $cases[substr($path, strlen($root) + 1)] = [$path, $column];
                }
            }
        }
        ksort($cases);
        return $cases;
    }

    #[DataProvider('listingFiles')]
    public function testListingsDoNotPrintAViralLoadAsStored(string $file, string $column): void
    {
        $source = (string) file_get_contents($file);

        $this->assertDoesNotMatchRegularExpression(
            '/\$row\[\]\s*=\s*\(?\$aRow\[\'(' . $column . ')\'\]\)?;/',
            $source,
            basename($file) . ' prints a viral load without VlResultDisplayUtility'
        );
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

    /** @return array<string, array{?string, ?string, string}> the result, the stored log and the log printed */
    public static function logs(): array
    {
        return [
            'stored' => ['1250', '3.1', '3.1'],
            'stored as 0' => ['1250', '0', '3.10'],
            'stored as 0.0' => ['Target Not Detected', '0.0', ''],
            'copies stored as the log' => ['< 40', '40', '1.60'],
            'the log of another result' => ['< 40', '5.2', '1.60'],
            'detected, with a number' => ['HIV-1 Detected 121', null, '2.08'],
            'detected, below a limit' => ['HIV-1 Detected < 40', '5.2', '1.60'],
            'detected, with no number' => ['HIV-1 Detected', null, ''],
            'stored, a little apart' => ['1250', '3.5', '3.5'],
            'a result in words' => ['High', '5.2', ''],
            'a number' => ['1250', null, '3.10'],
            'below a limit' => ['< 40', null, '1.60'],
            'filtered input' => ['&lt;40', '', '1.60'],
            'a decimal limit' => ['< 40.0', null, '1.60'],
            'an exponent' => ['< 4E1', null, '1.60'],
            'above a limit' => ['> 10000000', null, ''],
            'above a limit, with a log above it' => ['> 10000000', '7.2', '7.2'],
            'above a limit, with its log' => ['&gt; 750000', '5.8', '5.8'],
            'above a limit, with the log of another result' => ['> 10000000', '3.1', ''],
            'text' => ['Target Not Detected', null, ''],
            'not detected, with the log of another result' => ['Target Not Detected', '3.1', ''],
            'not detected, as GeneXpert reports it' => ['HIV-1 NOT DETECTED', '3.1', ''],
            'not detected, in one word' => ['HIV1NotDetected', '3.1', ''],
            'detected, above a limit' => ['HIV-1 Detected > 10000000', '3.1', ''],
            'detected, above a limit, with its log' => ['HIV-1 Detected > 10000000', '7.0', '7.0'],
            'not detected, abbreviated' => ['TND', '3.1', ''],
            'below detection' => ['Below Detection Limit', '3.1', ''],
            'below the lowest titer' => ['HIV-1 &lt; Titer min', '3.1', ''],
            'the lowest titer, with no sign' => ['HIV-1 Titer Min', '3.1', ''],
            'negative' => ['Negative', '3.1', ''],
            'not detected, as a number' => ['-1.00', '3.1', ''],
            'zero, with the log of another result' => ['0', '3.1', ''],
            'suppressed, with no count' => ['Suppressed', '2.1', ''],
            'below the threshold' => ['BT', '3.1', ''],
            'above the highest titer' => ['HIV-1 > Titer Max', '3.1', ''],
            'above a limit, with a unit' => ['HIV-1 Detected > 10000000 copies/mL', '3.1', ''],
            'below a limit, with a log above it' => ['< 40', '2.1', '1.60'],
            'below a limit, with its log' => ['< 839', '2.92', '2.92'],
            'detected, with a unit' => ['HIV-1 DETECTED 121 COPIES/ML', '5.2', '2.08'],
            'detected, in French' => ['HIV-1 DÉTECTÉ &lt; 40', null, '1.60'],
            'commas between the thousands' => ['1,250', '5.2', '3.10'],
            'a low count, with the log of another result' => ['5 copies/mL', '5.2', '0.70'],
            'a low count, with its log' => ['5 copies/mL', '0.7', '0.7'],
            'commas as in lakhs' => ['1,00,000', '5.0', '5.0'],
            'a unit' => ['1250 cp/ml', null, '3.10'],
            'its log in brackets' => ['1.25E+3 (3.0969)', '3.0969', '3.0969'],
            'a comma for the decimals' => ['1,6', null, ''],
            'a log with its unit' => ['3.10 Log', '3.1', ''],
            'perhaps a log itself' => ['6.51', null, ''],
            'zero' => ['0', null, ''],
            'more than any assay reads' => ['100000000000', null, ''],
            'no result' => [null, null, ''],
        ];
    }

    #[DataProvider('logs')]
    public function testLogIsTheStoredOneOrTheLogOfTheNumber(?string $result, ?string $stored, string $expected): void
    {
        $this->assertSame($expected, VlResultDisplayUtility::log($result, $stored));
    }

    public static function belowDetectionProvider(): array
    {
        return [
            'words' => ['Target Not Detected', 400, true],
            'words, spaced and with no limit' => [' NOT  DETECTED ', null, true],
            'with the virus named' => ['HIV-1 Not Detected', 400, true],
            'with the virus and the target named' => ['HIV-1 Target Not Detected', 400, true],
            'with the virus named, closed up' => ['HIV1 NotDetected', 400, true],
            'a count under the limit' => ['399', 400, true],
            'the limit' => ['400', 400, false],
            'less than the limit' => ['&lt; 400', '400', true],
            'less than a higher number' => ['< 839', 400, false],
            'more than a number' => ['> 100', 400, false],
            'a number that may be a log' => ['6.51', 400, false],
            'a count with no limit known' => ['350', null, false],
            'a detection' => ['HIV-1 Detected', 400, false],
            'a failure' => ['Failed', 400, false],
            'nothing' => [null, 400, false],
        ];
    }

    #[DataProvider('belowDetectionProvider')]
    public function testIsBelowDetection(mixed $result, mixed $limit, bool $expected): void
    {
        $this->assertSame($expected, VlResultDisplayUtility::isBelowDetection($result, $limit));
    }
}
