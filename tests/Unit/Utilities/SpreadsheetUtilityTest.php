<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\CommonService;
use App\Utilities\SpreadsheetUtility;
use DateTimeImmutable;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class SpreadsheetUtilityTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/intelis-sheet-' . bin2hex(random_bytes(4)) . '.xlsx';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /** @return array<string, array{0:int, 1:string}> */
    public static function columns(): array
    {
        return [
            'first' => [1, 'A'],
            'last single letter' => [26, 'Z'],
            'first double letter' => [27, 'AA'],
            'end of A block' => [52, 'AZ'],
            'start of B block' => [53, 'BA'],
        ];
    }

    #[DataProvider('columns')]
    public function testColumnLetter(int $column, string $expected): void
    {
        $this->assertSame($expected, SpreadsheetUtility::columnLetter($column));
    }

    public function testReadsRowsKeyedByColumnLetter(): void
    {
        $this->write([
            Row::fromValues(['Sample Code', 'Collected', 'Viral Load']),
            new Row([
                Cell::fromValue(12345),
                Cell::fromValue(
                    new DateTimeImmutable('2026-10-05 14:30:00'),
                    (new Style())->withFormat('yyyy-mm-dd hh:mm:ss')
                ),
                Cell::fromValue(12.5),
            ]),
            Row::fromValues(['', '', '']),
            Row::fromValues(['S-2']),
        ]);

        $rows = SpreadsheetUtility::readRowsByColumnLetter($this->path);

        $this->assertSame([
            ['A' => '12345', 'B' => '2026-10-05 14:30:00', 'C' => '12.5'],
            ['A' => 'S-2', 'B' => null, 'C' => null],
        ], $rows);
    }

    public function testCellsReachPastZ(): void
    {
        $values = array_map(static fn(int $i): string => "v$i", range(1, 53));
        $this->write([Row::fromValues($values), Row::fromValues($values)]);

        $row = SpreadsheetUtility::readRowsByColumnLetter($this->path)[0];

        $this->assertSame('v26', $row['Z']);
        $this->assertSame('v27', $row['AA']);
        $this->assertSame('v52', $row['AZ']);
        $this->assertSame('v53', $row['BA']);
    }

    public function testFormulaCellsReadAsTheirValue(): void
    {
        $this->write([
            Row::fromValues(['Sample Code', 'Patient']),
            new Row([Cell::fromValue('S-1'), new FormulaCell('=UPPER("ana")', null)]),
        ]);
        // The OpenSpout writer saves only the formula; add the value the way Excel does.
        $zip = new ZipArchive();
        $zip->open($this->path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $xml = preg_replace('#(<c r="B2")#', '$1 t="str"', $xml);
        $xml = preg_replace('#</f>#', '</f><v>ANA</v>', $xml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();

        $rows = SpreadsheetUtility::readRowsByColumnLetter($this->path);

        $this->assertSame([['A' => 'S-1', 'B' => 'ANA']], $rows);
    }

    public function testRejectsAnythingButXlsx(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Save the file as .xlsx and upload it again.');
        SpreadsheetUtility::readRowsByColumnLetter(sys_get_temp_dir() . '/requests.xls');
    }

    public function testReadsTheHeadingRowWithoutTrailingEmptyCells(): void
    {
        $this->write([
            Row::fromValues(['Batch Code', '', 'Result', '', '']),
            Row::fromValues(['B-1', 'x', '200']),
        ]);

        $this->assertSame(['Batch Code', null, 'Result'], SpreadsheetUtility::readHeadingRow($this->path));
    }

    public function testHeadingRowOfAnEmptySheetIsEmpty(): void
    {
        $this->write([]);

        $this->assertSame([], SpreadsheetUtility::readHeadingRow($this->path));
    }

    public function testHeadingRowRejectsAnythingButXlsx(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SpreadsheetUtility::readHeadingRow(sys_get_temp_dir() . '/controls.csv');
    }

    public function testUploadMatchesTemplateIgnoringCaseAndSpaces(): void
    {
        $template = sys_get_temp_dir() . '/intelis-template-' . bin2hex(random_bytes(4)) . '.xlsx';
        try {
            $this->writeTo($template, [Row::fromValues(['Batch Code', 'Control Type', 'Tested On'])]);

            $this->write([Row::fromValues(["batch code", "CONTROL\nTYPE", 'TestedOn', '']), Row::fromValues(['B-1'])]);
            $this->assertTrue(CommonService::validateUploadedFile($this->path, $template));

            $this->write([Row::fromValues(['Batch Code', 'Tested On', 'Control Type'])]);
            $this->assertFalse(CommonService::validateUploadedFile($this->path, $template));
        } finally {
            if (is_file($template)) {
                unlink($template);
            }
        }
    }

    /** @param list<Row> $rows */
    private function write(array $rows): void
    {
        $this->writeTo($this->path, $rows);
    }

    /** @param list<Row> $rows */
    private function writeTo(string $path, array $rows): void
    {
        $writer = new Writer();
        $writer->openToFile($path);
        $writer->addRows($rows);
        $writer->close();
    }

    /** The sheet1.xml OpenSpout writes for these rows. */
    private function writtenSheet(Row ...$rows): string
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRows($rows);
        $writer->close();

        // Read the file itself: a reader turns text starting with "=" back
        // into a formula cell, so only the XML shows how it was written.
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        return $sheet;
    }

    /** @return array<string, array{string}> */
    public static function formulaLikeText(): array
    {
        return [
            'a hyperlink' => ['=HYPERLINK("http://x","y")'],
            'a sum' => ['=1+1'],
            'only the sign' => ['='],
        ];
    }

    #[DataProvider('formulaLikeText')]
    public function testEveryRowBuilderWritesFormulaLikeTextAsText(string $text): void
    {
        $style = (new Style())->withFontBold(true);
        $sheet = $this->writtenSheet(
            SpreadsheetUtility::row([$text]),
            SpreadsheetUtility::row([$text], $style),
            SpreadsheetUtility::rowWithStyles(['a' => $text], ['a' => $style]),
            new Row([SpreadsheetUtility::cell($text)]),
        );

        self::assertStringNotContainsString('<f>', $sheet, 'No cell is stored as a formula.');
        self::assertSame(4, substr_count($sheet, '<t>' . htmlspecialchars($text, ENT_QUOTES | ENT_XML1) . '</t>'));
    }

    public function testOtherValuesKeepTheirCellType(): void
    {
        $date = new DateTimeImmutable('2026-12-18 10:00:00');
        $row = SpreadsheetUtility::row(['+1', '-2', '@x', 'A=B', 5, 1.5, true, null, '', $date]);

        $types = array_map(static fn(Cell $cell): string => $cell::class, $row->cells);
        self::assertSame([
            Cell\StringCell::class, Cell\StringCell::class, Cell\StringCell::class, Cell\StringCell::class,
            Cell\NumericCell::class, Cell\NumericCell::class, Cell\BooleanCell::class,
            Cell\EmptyCell::class, Cell\EmptyCell::class, Cell\DateTimeCell::class,
        ], $types);
        self::assertSame(range(0, 9), array_keys($row->cells));

        // Keyed values, such as a database row, still make a list of cells.
        $keyed = SpreadsheetUtility::row(['code' => 'S-1', 'name' => '=x']);
        self::assertSame([0, 1], array_keys($keyed->cells));
    }

    public function testStylesAreKept(): void
    {
        $bold = (new Style())->withFontBold(true);
        $italic = (new Style())->withFontItalic(true);

        foreach (SpreadsheetUtility::row(['=x', 'y'], $bold)->cells as $cell) {
            self::assertSame($bold, $cell->style);
        }

        $row = SpreadsheetUtility::rowWithStyles(['b' => 'y', 'a' => '=x', 'c' => 3], ['a' => $bold, 'b' => $italic]);
        self::assertSame(['y', '=x', 3], array_map(static fn(Cell $cell): mixed => $cell->getValue(), $row->cells));
        self::assertSame($italic, $row->cells[0]->style, 'Styles follow the keys, not the order.');
        self::assertSame($bold, $row->cells[1]->style);
        self::assertNotSame($bold, $row->cells[2]->style);
        self::assertNotSame($italic, $row->cells[2]->style);

        self::assertSame($italic, SpreadsheetUtility::cell('=x', $italic)->style);
    }

    /** @return array<string, array{mixed, mixed}> */
    public static function csvValues(): array
    {
        return [
            'a hyperlink' => ['=HYPERLINK("http://x","y")', '\'=HYPERLINK("http://x","y")'],
            'a plus sum' => ['+1+1', "'+1+1"],
            'a minus sum' => ['-1+1', "'-1+1"],
            'an at sign' => ['@SUM(A1:A2)', "'@SUM(A1:A2)"],
            'a tab first' => ["\t=1+1", "'\t=1+1"],
            'a carriage return first' => ["\r=1+1", "'\r=1+1"],
            'a phone number' => ['+256 772 123456', "'+256 772 123456"],
            'a lone minus' => ['-', "'-"],
            'a number with a line break after it' => ["-2\n", "'-2\n"],
            'a negative number' => ['-2', '-2'],
            'a signed decimal' => ['+1.5', '+1.5'],
            'a decimal without a leading digit' => ['-.5', '-.5'],
            'an exponent' => ['-3e4', '-3e4'],
            'a trailing dot' => ['-2.', '-2.'],
            'an equals sign inside' => ['A=B', 'A=B'],
            'a space first' => [' =1+1', ' =1+1'],
            'plain text' => ['<LDL', '<LDL'],
            'empty text' => ['', ''],
            'an integer' => [-2, -2],
            'a float' => [-1.5, -1.5],
            'null' => [null, null],
        ];
    }

    #[DataProvider('csvValues')]
    public function testCsvValue(mixed $value, mixed $expected): void
    {
        self::assertSame($expected, SpreadsheetUtility::csvValue($value));
    }

    public function testCsvRowKeepsKeys(): void
    {
        self::assertSame(
            ['code' => 'S-1', 'name' => "'=x", 'count' => 3],
            SpreadsheetUtility::csvRow(['code' => 'S-1', 'name' => '=x', 'count' => 3])
        );
    }

    public function testPutCsvDoublesEveryQuoteSoNoFieldEndsEarly(): void
    {
        $handle = fopen('php://memory', 'w+');
        SpreadsheetUtility::putCsv($handle, ['A\\",=1+1,', 'B']);
        rewind($handle);
        $written = (string) stream_get_contents($handle);
        rewind($handle);
        $read = fgetcsv($handle, escape: '');
        fclose($handle);

        self::assertSame("\"A\\\"\",=1+1,\",B\n", $written);
        self::assertSame(['A\\",=1+1,', 'B'], $read, 'A reader that follows RFC 4180 gets the same two fields back');
    }

    public function testPutCsvWritesEachFieldWithItsOptions(): void
    {
        $handle = fopen('php://memory', 'w+');
        SpreadsheetUtility::putCsv($handle, ['=1+1', '-2', 'a"b\\"c'], ';', '"', '');
        rewind($handle);
        $written = stream_get_contents($handle);
        fclose($handle);

        // With no escape character, a backslash before a quote is plain text and the quote is doubled.
        self::assertSame("'=1+1;-2;\"a\"\"b\\\"\"c\"\n", $written);
    }

    public function testTheButtonsScriptComesWithTheHoldThenTheGuard(): void
    {
        $guardFile = dirname(__DIR__, 3) . '/public/assets/js/csv-cell.js';
        $url = '/assets/js/buttons.html5.min.js?v=1&x="';
        $html = SpreadsheetUtility::buttonsWithCsvGuard($url, $guardFile, 'No CSV');

        self::assertSame(
            '<script type="text/javascript" src="/assets/js/buttons.html5.min.js?v=1&amp;x=&quot;"></script>' . "\n"
                . '<script type="text/javascript">' . SpreadsheetUtility::csvButtonHold('No CSV') . '</script>' . "\n"
                . '<script type="text/javascript">' . file_get_contents($guardFile) . '</script>' . "\n",
            $html
        );
    }

    /** @return array<string, array{?string}> */
    public static function unusableGuards(): array
    {
        return [
            'no file' => [null],
            'an empty file' => [''],
            'a closing script tag inside' => ["function guardCsvButtons() {}\n'</SCRIPT>';"],
        ];
    }

    #[DataProvider('unusableGuards')]
    public function testWithoutAUsableGuardTheHoldStays(?string $guard): void
    {
        $guardFile = sys_get_temp_dir() . '/intelis-guard-' . bin2hex(random_bytes(4)) . '.js';
        if ($guard !== null) {
            file_put_contents($guardFile, $guard);
        }
        try {
            $html = SpreadsheetUtility::buttonsWithCsvGuard('/b.js', $guardFile, 'No CSV');
        } finally {
            @unlink($guardFile);
        }

        self::assertSame(
            '<script type="text/javascript" src="/b.js"></script>' . "\n"
                . '<script type="text/javascript">' . SpreadsheetUtility::csvButtonHold('No CSV') . '</script>' . "\n",
            $html
        );
    }

    public function testTheHoldMessageCannotEndItsScript(): void
    {
        $hold = SpreadsheetUtility::csvButtonHold("Pas d'export </script><b>\"x\" & y");

        self::assertStringNotContainsString('</script', $hold);
        self::assertStringNotContainsString('<b>', $hold);
        self::assertStringContainsString(
            'window.alert("Pas d\u0027export \u003C\/script\u003E\u003Cb\u003E\u0022x\u0022 \u0026 y")',
            $hold
        );
    }
}
