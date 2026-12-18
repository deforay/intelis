<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\CsvExportWriter;
use App\Utilities\MiscUtility;
use App\Utilities\SpreadsheetUtility;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options;
use PHPUnit\Framework\TestCase;

/**
 * Every CSV export writes text that a spreadsheet program would run, such as
 * =1+1 or -1+1, with a leading apostrophe: CsvExportWriter for OpenSpout
 * exports, MiscUtility::generateCsv() and generateCsvStream() for the rest.
 */
final class CsvExportWriterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/intelis-csv-' . bin2hex(random_bytes(4)) . '.csv';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    /** The file's lines, the UTF-8 mark at the start left out. */
    private function lines(): array
    {
        $text = (string) file_get_contents($this->path);
        $text = str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
        return explode("\n", rtrim($text, "\n"));
    }

    public function testTheWriterWritesFormulaLikeTextAsText(): void
    {
        $writer = new CsvExportWriter();
        $writer->openToFile($this->path);
        $writer->addRow(SpreadsheetUtility::row(['Patient', 'Result', 'Count']));
        $writer->addRow(SpreadsheetUtility::row(['=HYPERLINK("http://x")', '-1+1', 5]));
        $writer->addRows([
            SpreadsheetUtility::row(['@SUM(A1)', '-2', -3]),
            new Row([new FormulaCell('=1+1', null), new StringCell('+2+2', null)]),
        ]);
        $count = $writer->getWrittenRowCount();
        $writer->close();

        self::assertSame(4, $count);
        self::assertSame([
            'Patient,Result,Count',
            '"\'=HYPERLINK(""http://x"")",\'-1+1,5',
            "'@SUM(A1),-2,-3",
            "'=1+1,'+2+2",
        ], $this->lines());
    }

    public function testTheWriterKeepsOtherCellsAndTheRowAsTheyAre(): void
    {
        $writer = new CsvExportWriter(new Options(FIELD_DELIMITER: ';'));
        $writer->openToFile($this->path);
        $writer->addRow(new Row(
            SpreadsheetUtility::row([true, null, 1.5, new DateTimeImmutable('2026-12-18 10:00:00+00:00')])->cells
        ));
        $writer->close();

        self::assertSame(['1;;1.5;2026-12-18T10:00:00+00:00'], $this->lines());
    }

    public function testGenerateCsvWritesFormulaLikeTextAsText(): void
    {
        MiscUtility::generateCsv(['Name', '=Heading'], [['=1+1', '-2'], ['+1', '@x']], $this->path);

        self::assertSame(["Name,'=Heading", "'=1+1,-2", '+1,\'@x'], $this->lines());
    }

    public function testGenerateCsvStreamWritesFormulaLikeTextAsText(): void
    {
        $rows = (static function (): \Generator {
            yield ['=1+1', '-2'];
            yield ['-1+1', 'S-1'];
        })();
        MiscUtility::generateCsvStream(['Name', '@Result'], $rows, $this->path);

        self::assertSame(["Name,'@Result", "'=1+1,-2", "'-1+1,S-1"], $this->lines());
    }
}
