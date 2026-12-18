<?php

declare(strict_types=1);

namespace App\Utilities;

use DateInterval;
use DateTimeInterface;
use InvalidArgumentException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Reads uploaded spreadsheets and builds export rows and CSV fields.
 */
final class SpreadsheetUtility
{
    /**
     * A cell that holds the value as written, never as a formula.
     *
     * OpenSpout's Cell::fromValue() writes any text that starts with "=" as a
     * formula. A patient name or an analyzer reading such as =HYPERLINK(...)
     * then runs when the lab opens the file. Every export cell goes through
     * here instead; check-invariants refuses Cell::fromValue() and
     * Row::fromValues*() anywhere else.
     *
     * @param array<mixed>|bool|DateInterval|DateTimeInterface|float|int|string|null $value
     */
    public static function cell(
        array|bool|DateInterval|DateTimeInterface|float|int|string|null $value,
        ?Style $style = null
    ): Cell {
        if (is_string($value) && str_starts_with($value, '=')) {
            return new StringCell($value, $style);
        }
        return Cell::fromValue($value, $style);
    }

    /**
     * The first characters that make Excel and other spreadsheet programs read
     * a CSV field as a formula: = + - @, tab and carriage return.
     */
    private const array CSV_FORMULA_STARTS = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * A CSV field that a spreadsheet program shows as text, never runs.
     *
     * A CSV file has no cell types, so Excel reads every field as if typed:
     * =HYPERLINK(...), +1+1, -1+1 or @SUM(...) in a patient name would run.
     * Text that starts with one of CSV_FORMULA_STARTS gets a leading
     * apostrophe, which marks typed text as text. A plain number such as -2,
     * +1.5 or -3e4 stays as it is, so it is still read as a number.
     */
    public static function csvValue(mixed $value): mixed
    {
        if (
            !is_string($value)
            || $value === ''
            || !in_array($value[0], self::CSV_FORMULA_STARTS, true)
            || preg_match('/^[+-]?(\d+(\.\d*)?|\.\d+)([eE][+-]?\d+)?$/D', $value) === 1
        ) {
            return $value;
        }
        return "'" . $value;
    }

    /**
     * A CSV row, each value written by csvValue(), keyed like the values.
     *
     * @param array<mixed> $values
     * @return array<mixed>
     */
    public static function csvRow(array $values): array
    {
        return array_map(self::csvValue(...), $values);
    }

    /**
     * Writes one CSV row with fputcsv(), each value written by csvValue().
     * Every CSV export writes its rows here or through CsvExportWriter.
     *
     * There is no escape character by default, as RFC 4180 and Excel expect:
     * a quote inside a field is always doubled. With PHP's default backslash,
     * a field such as A\",=1+1 closed its quotes early and put =1+1 in a
     * cell of its own.
     *
     * @param resource $handle
     * @param array<mixed> $values
     */
    public static function putCsv(
        $handle,
        array $values,
        string $delimiter = ',',
        string $enclosure = '"',
        string $escape = ''
    ): int|false {
        return fputcsv($handle, self::csvRow($values), $delimiter, $enclosure, $escape);
    }

    /**
     * The script tags that load the DataTables Buttons HTML5 script with its
     * CSV buttons held safe. Every page loads it this way: check-invariants
     * refuses that script's file named anywhere but as this method's first argument.
     *
     * Three scripts, in this order:
     *
     * 1. The Buttons HTML5 script, which defines the csvHtml5 button.
     * 2. csvButtonHold(): the CSV button tells the user export is not
     *    available, instead of exporting. Printed from here, it cannot go
     *    missing.
     * 3. The CSV guard (public/assets/js/csv-cell.js), inline. It puts the
     *    export back, with each value written as text.
     *
     * If the guard file cannot be read, holds a closing script tag, or does
     * not run (cut short, say), the hold stays: the page and its table work,
     * and only CSV export is refused.
     */
    public static function buttonsWithCsvGuard(
        string $buttonsScriptUrl,
        string $guardFile,
        string $unavailableMessage
    ): string {
        static $guards = [];
        $guard = $guards[$guardFile] ??= is_file($guardFile) ? (string) file_get_contents($guardFile) : '';
        $html = '<script type="text/javascript" src="' . htmlspecialchars($buttonsScriptUrl, ENT_QUOTES) . '"></script>'
            . "\n" . '<script type="text/javascript">' . self::csvButtonHold($unavailableMessage) . '</script>' . "\n";
        if ($guard !== '' && stripos($guard, '</script') === false) {
            $html .= '<script type="text/javascript">' . $guard . '</script>' . "\n";
        }
        return $html;
    }

    /**
     * The script that holds the csvHtml5 button until the CSV guard runs. It
     * keeps the button's own action as unguardedAction, for the guard to
     * wrap, and puts in an action that shows $message instead.
     */
    public static function csvButtonHold(string $message): string
    {
        $text = json_encode(
            $message,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR
        );
        return '(function ($) {'
            . ' var buttons = $ && $.fn && $.fn.dataTable && $.fn.dataTable.ext && $.fn.dataTable.ext.buttons;'
            . ' var csv = buttons && buttons.csvHtml5;'
            . ' if (!csv) { return; }'
            . ' csv.unguardedAction = csv.action;'
            . ' csv.action = function () { window.alert(' . $text . '); };'
            . ' })(window.jQuery);';
    }

    /**
     * An export row, each value written by cell(), all with one style.
     *
     * @param array<array<mixed>|bool|DateInterval|DateTimeInterface|float|int|string|null> $values
     */
    public static function row(array $values, ?Style $style = null): Row
    {
        return new Row(array_values(array_map(
            static fn(mixed $value): Cell => self::cell($value, $style),
            $values
        )));
    }

    /**
     * An export row with a style per column, keyed like the values.
     *
     * @param array<array<mixed>|bool|DateInterval|DateTimeInterface|float|int|string|null> $values
     * @param array<Style> $styles
     */
    public static function rowWithStyles(array $values, array $styles): Row
    {
        $cells = [];
        foreach ($values as $key => $value) {
            $cells[] = self::cell($value, $styles[$key] ?? null);
        }
        return new Row($cells);
    }

    /**
     * Rows of the first sheet, heading row and blank rows left out, each keyed by
     * column letter ('A', 'B', ... 'AA') with cells as text, or null when empty.
     * Every row carries the same columns, as wide as the widest row.
     *
     * @return list<array<string, ?string>>
     */
    public static function readRowsByColumnLetter(string $path): array
    {
        self::assertXlsx($path);

        $reader = new Reader();
        $reader->open($path);
        $rows = [];
        $width = 0;
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $isHeading = true;
                foreach ($sheet->getRowIterator() as $sheetRow) {
                    if ($isHeading) {
                        $isHeading = false;
                        continue;
                    }
                    $values = self::rowValues($sheetRow);
                    if (array_filter($values, static fn(?string $value): bool => $value !== null) === []) {
                        continue;
                    }
                    $width = max($width, count($values));
                    $rows[] = $values;
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }

        $letters = array_map(self::columnLetter(...), range(1, max($width, 1)));
        return array_map(
            static fn(array $values): array => array_combine($letters, array_pad($values, count($letters), null)),
            $rows
        );
    }

    /**
     * The heading row of the first sheet as text, empty cells as null and
     * empty cells at the end left out.
     *
     * @return list<?string>
     */
    public static function readHeadingRow(string $path): array
    {
        self::assertXlsx($path);

        $reader = new Reader();
        $reader->open($path);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $sheetRow) {
                    $values = self::rowValues($sheetRow);
                    while ($values !== [] && end($values) === null) {
                        array_pop($values);
                    }
                    return $values;
                }
                break; // first sheet only
            }
        } finally {
            $reader->close();
        }
        return [];
    }

    /** 1 => 'A', 26 => 'Z', 27 => 'AA', 53 => 'BA' */
    public static function columnLetter(int $column): string
    {
        $letter = '';
        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $letter = chr(65 + $remainder) . $letter;
            $column = intdiv($column - 1, 26);
        }
        return $letter;
    }

    private static function assertXlsx(string $path): void
    {
        if (MiscUtility::getFileExtension($path) !== 'xlsx') {
            throw new InvalidArgumentException(_translate('Save the file as .xlsx and upload it again.'));
        }
    }

    /** @return list<?string> */
    private static function rowValues(Row $row): array
    {
        // A formula cell's getValue() is the formula; take the value Excel saved with it.
        return array_map(
            static fn(Cell $cell): ?string => self::cellToString(
                $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue()
            ),
            $row->cells
        );
    }

    private static function cellToString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value instanceof \DateInterval) {
            return $value->format('%H:%I:%S');
        }
        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }
        if (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX) {
            return (string) (int) $value;
        }
        return (string) $value;
    }
}
