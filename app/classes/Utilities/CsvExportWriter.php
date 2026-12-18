<?php

declare(strict_types=1);

namespace App\Utilities;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Options;
use OpenSpout\Writer\CSV\Writer;
use OpenSpout\Writer\WriterInterface;

/**
 * OpenSpout's CSV writer, with each text field written by
 * SpreadsheetUtility::csvValue(), so a spreadsheet program shows text such as
 * =HYPERLINK(...) or +1+1 as text instead of running it.
 *
 * Every CSV export made with OpenSpout uses this class: check-invariants
 * refuses OpenSpout\Writer\CSV\Writer anywhere else.
 */
final class CsvExportWriter implements WriterInterface
{
    private readonly Writer $writer;

    public function __construct(?Options $options = null)
    {
        $this->writer = new Writer($options);
    }

    public function openToFile(string $outputFilePath): void
    {
        $this->writer->openToFile($outputFilePath);
    }

    public function openToBrowser(string $outputFileName): void
    {
        $this->writer->openToBrowser($outputFileName);
    }

    public function addRow(Row $row): void
    {
        $this->writer->addRow(self::csvSafe($row));
    }

    /** @param list<Row> $rows */
    public function addRows(array $rows): void
    {
        $this->writer->addRows(array_map(self::csvSafe(...), $rows));
    }

    public function setCreator(string $creator): void
    {
        $this->writer->setCreator($creator);
    }

    public function getWrittenRowCount(): int
    {
        return $this->writer->getWrittenRowCount();
    }

    public function close(): void
    {
        $this->writer->close();
    }

    /**
     * The row with each text cell, and each formula cell, holding its value
     * as csvValue() writes it. A CSV file stores a formula cell as its text,
     * so it is made safe the same way.
     */
    private static function csvSafe(Row $row): Row
    {
        $cells = array_map(
            static fn(Cell $cell): Cell => $cell instanceof StringCell || $cell instanceof FormulaCell
                ? new StringCell((string) SpreadsheetUtility::csvValue($cell->getValue()), $cell->style)
                : $cell,
            $row->cells
        );
        return new Row($cells, $row->height, $row->outlineLevel, $row->hidden, $row->collapsed);
    }
}
