<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-spreadsheet-cells.php refuses any OpenSpout call that can
 * write text starting with "=" as a formula: Cell::fromValue() and
 * Row::fromValues*() outside SpreadsheetUtility.
 */
final class CheckSpreadsheetCellsTest extends TestCase
{
    private const string LOADER = '\\App\\Utilities\\SpreadsheetUtility::buttonsWithCsvGuard';

    private const string SCRIPT = __DIR__ . '/../../../bin/build/check-spreadsheet-cells.php';

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/check-spreadsheet-cells-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app/classes/Utilities', 0777, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return array{int, string} exit code and what it printed */
    private function check(string $source, string $file = 'app/page.php'): array
    {
        file_put_contents("{$this->dir}/$file", $source);
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT)
            . ' ' . escapeshellarg($this->dir . '/app');
        exec($command . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** @return array<string, array{string}> */
    public static function refusedCalls(): array
    {
        return [
            'Row::fromValues' => ['$w->addRow(Row::fromValues($data));'],
            'Row::fromValuesWithStyle' => ['$w->addRow(Row::fromValuesWithStyle($data, $style));'],
            'Row::fromValuesWithStyles' => ['$w->addRow(Row::fromValuesWithStyles($data, $styles));'],
            'Cell::fromValue' => ['$cells[] = Cell::fromValue($value);'],
            'another case' => ['$w->addRow(row::FromValues($data));'],
            'a space before the bracket' => ['$w->addRow(Row::fromValues ($data));'],
            'a comment inside the call' => [
                '$w->addRow(Row /* rows */ :: fromValues($data));',
            ],
            'a first-class callable' => ['$make = Row::fromValues(...);'],
            'fully qualified' => [
                '$w->addRow(\OpenSpout\Common\Entity\Row::fromValues($data));',
            ],
            'qualified' => ['$w->addRow(Entity\Row::fromValues($data));'],
            'through an alias' => [
                "use OpenSpout\\Common\\Entity\\Row as SheetRow;\n\$w->addRow(SheetRow::fromValues(\$data));",
            ],
            'a grouped Row alias' => [
                "use OpenSpout\\Common\\Entity\\{Row as R, Cell as C};\n\$w->addRow(R::fromValues(['=1']));",
            ],
            'a grouped Cell alias' => [
                "use OpenSpout\\Common\\Entity\\{Row as R, Cell as C};\n\$c = C::fromValue('=1');",
            ],
            'an alias in a comma list' => [
                "use App\\Utilities\\DateUtility, \\OpenSpout\\Common\\Entity\\Row as SheetRow;\n"
                . "\$r = SheetRow::fromValues(\$d);",
            ],
            'an alias inside a namespace block' => [
                "namespace A;\nuse OpenSpout\\Common\\Entity\\Row as R;\nR::fromValues(\$v);\n"
                . "namespace B;\nuse OpenSpout\\Common\\Entity\\{Cell as R};",
            ],
            'a comment inside the import' => [
                "use OpenSpout\\Common\\Entity\\Row as R /* export */;\nR::fromValues(\$v);",
            ],
            'a class held in a variable' => ['$class = Row::class; $class::fromValues($v);'],
            'static' => ['return static::fromValues($v);'],
            'a callable array' => ["\$r = new Row(array_map([Cell::class, 'fromValue'], ['=1+1']));"],
            'a callable array, another case' => [
                '$cells = array_map([\\OpenSpout\\Common\\Entity\\Cell::class, "FROMVALUE"], $v);',
            ],
            'a callable string' => ["\$r = call_user_func('OpenSpout\\\\Common\\\\Entity\\\\Row::fromValues', \$v);"],
            'an interpolated callable' => [
                "\$class = Cell::class;\n\$c = array_map(\"{\$class}::fromValue\", ['=1+1']);",
            ],
            'a heredoc callable' => ["\$f = <<<TXT\n{\$class}::fromValues\nTXT;\n\$r = \$f(\$v);"],
            'a nowdoc method name' => ["\$m = <<<'TXT'\nfromValue\nTXT;\narray_map([Cell::class, \$m], \$v);"],
            'a heredoc method name' => ["\$m = <<<TXT\nfromValues\nTXT;\n\$r = [Row::class, \$m](\$v);"],
            'through an object' => ['$y = $row->fromValues($data);'],
            'through an object, null-safe' => ['$z = $cell?->fromValue($v);'],
            'a Cell alias' => ["use OpenSpout\\Common\\Entity\\Cell as C;\n\$c = C::fromValue(\$v);"],
        ];
    }

    #[DataProvider('refusedCalls')]
    public function testACallThatCanWriteAFormulaFails(string $code): void
    {
        [$exit, $out] = $this->check("<?php\n\n" . $code . "\n");

        self::assertSame(1, $exit, $out);
        self::assertMatchesRegularExpression('#app/page\.php:\d+: #', $out, 'It names the file and line');
        self::assertStringContainsString('1 call(s)', $out);
    }

    /** @return array<string, array{string}> */
    public static function allowedCode(): array
    {
        return [
            'the helpers' => [
                '$w->addRow(SpreadsheetUtility::row($a, $s));'
                . ' $w->addRow(SpreadsheetUtility::rowWithStyles($a, $b));'
                . ' $c = SpreadsheetUtility::cell($v);',
            ],
            'a comment' => ['// Row::fromValues($data) writes "=" text as a formula' . "\n/** Cell::fromValue(\$v) */"],
            'a string' => ['$help = "Row::fromValues($data)";'],
            'an interpolated field name' => ['$field = "fromValue{$index}";'],
            'a field name after a variable' => ['$name = "{$prefix}fromValue";'],
            'an interpolated name with more after it' => ['$key = "{$class}::fromValue{$n}";'],
            'a string that only mentions the name' => ["\$help = 'call fromValue here';"],
            'a Row built from cells' => ['$w->addRow(new Row($cells));'],
            'another Row method' => ['$r = Row::fromCells($cells);'],
        ];
    }

    #[DataProvider('allowedCode')]
    public function testCodeThatCannotWriteAFormulaPasses(string $code): void
    {
        [$exit, $out] = $this->check("<?php\n\n" . $code . "\n");

        self::assertSame(0, $exit, $out);
    }

    /** @return array<string, array{string}> */
    public static function rawCsvWriting(): array
    {
        return [
            'fputcsv' => ['fputcsv($handle, $row);'],
            'fputcsv, fully qualified' => ['\fputcsv($handle, $row);'],
            'fputcsv, another case' => ['FPutCsv($handle, $row);'],
            'SplFileObject::fputcsv' => ['$file->fputcsv($row);'],
            'a function of that name, which a call in its namespace would reach' => [
                "namespace App;\nfunction fputcsv(\$h, array \$r): int { return 0; }",
            ],
            'fputcsv imported under another name' => ["use function fputcsv as emit;\nemit(\$h, \$row);"],
            'fputcsv as a qualified callable' => ["call_user_func('\\fputcsv', \$h, \$row);"],
            'the writer through a namespace alias' => ["use OpenSpout\\Writer as W;\n\$w = new W\\CSV\\Writer();"],
            'the writer through a vendor alias' => ["use OpenSpout as O;\n\$w = new O\\Writer\\CSV\\Writer();"],
            'fputcsv called on the parent class' => [
                "class F extends \\SplFileObject\n{\n    function w(\$r) { parent::fputcsv(\$r); }\n}",
            ],
            'the writer namespace in a grouped import' => [
                "use OpenSpout\\Writer\\{CSV as C};\n\$w = new C\\Writer();",
            ],
            'fputcsv as a callable' => ["array_map('fputcsv', \$rows);"],
            'the OpenSpout CSV writer' => ['$w = new \OpenSpout\Writer\CSV\Writer();'],
            'its import' => ['use OpenSpout\Writer\CSV\Writer as CsvWriter;'],
            'its import, another case' => ['use openspout\writer\csv\WRITER;'],
            'a grouped import' => ['use OpenSpout\Writer\{CSV\Writer};'],
            'its namespace' => ["use OpenSpout\\Writer\\CSV;\n\$w = new CSV\\Writer();"],
            'its name as text' => ["\$class = 'OpenSpout\\\\Writer\\\\CSV\\\\Writer';"],
            'its name as text, single backslashes' => ["\$class = 'OpenSpout\\Writer\\CSV\\Writer';"],
        ];
    }

    #[DataProvider('rawCsvWriting')]
    public function testCsvWritingThatSkipsTheRuleFails(string $code): void
    {
        [$exit, $out] = $this->check("<?php\n\n" . $code . "\n");

        self::assertSame(1, $exit, $out);
        self::assertMatchesRegularExpression('#app/page\.php:\d+: #', $out, 'It names the file and line');
        self::assertMatchesRegularExpression('/\b[1-9]\d* CSV writer\(s\)/', $out);
        self::assertStringNotContainsString('call(s)', $out, 'It is not counted as a spreadsheet cell');
    }

    /** @return array<string, array{string}> */
    public static function allowedCsvCode(): array
    {
        return [
            'the helpers' => ['SpreadsheetUtility::putCsv($h, $row); $w = new CsvExportWriter();'],
            'reading a CSV' => ['$row = fgetcsv($h); $all = str_getcsv($line);'],
            'a comment' => ["// fputcsv(\$h, \$row) and OpenSpout\\Writer\\CSV\\Writer skip the rule"],
            'the XLSX writer' => ['use OpenSpout\Writer\XLSX\Writer; $w = new \OpenSpout\Writer\XLSX\Writer();'],
            'a class named CSV after a grouped import' => [
                "use OpenSpout\\Writer\\{WriterInterface};\n\$csv = new CSV();",
            ],
            'a constant named like it' => ['$x = Csv::FPUTCSV;'],
        ];
    }

    #[DataProvider('allowedCsvCode')]
    public function testCsvWritingThatKeepsTheRulePasses(string $code): void
    {
        [$exit, $out] = $this->check("<?php\n\n" . $code . "\n");

        self::assertSame(0, $exit, $out);
    }

    /** @return array<string, array{string, string}> */
    public static function browserCsvWithoutTheRule(): array
    {
        $buttons = '<script src="<?= _asset(\'/assets/js/buttons.html5.min.js\') ?>"></script>';
        $loader = "<?= " . self::LOADER . "(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>";
        return [
            'the Buttons HTML5 script in a page' => ['app/page.php', $buttons],
            'with csv-cell.js after it' => [
                'app/page.php',
                $buttons . "\n" . '<script src="/assets/js/csv-cell.js"></script>',
            ],
            'in a comment' => ['app/page.php', '<!-- <script src="/assets/js/buttons.html5.min.js"></script> -->'],
            'from PHP' => ['app/page.php', "<?php echo _asset('/assets/js/Buttons.HTML5.min.js');"],
            'from a script file' => ['app/module.js', "$.getScript('/assets/js/buttons.html5.min.js');"],
            'the loader, then the script again' => ['app/page.php', $loader . "\n" . $buttons],
            'the loader with the unminified script' => [
                'app/page.php',
                "<?= " . self::LOADER . "(_asset('/assets/js/buttons.html5.js'), \$g, \$m) ?>",
            ],
            'the loader in a PHP comment' => [
                'app/page.php',
                "<?php // " . self::LOADER . "(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m)",
            ],
            'the loader as text in markup' => [
                'app/page.php',
                "<script>buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'));</script>",
            ],
            'the loader name on another class' => [
                'app/page.php',
                "<?= PageUtility::buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>",
            ],
            'the loader name as a function' => [
                'app/page.php',
                "<?= buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>",
            ],
            'the loader name on an object' => [
                'app/page.php',
                "<?= SpreadsheetUtility->buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>",
            ],
            'the loader without _asset()' => [
                'app/page.php',
                "<?= " . self::LOADER . "(url('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>",
            ],
            'the loader with more after the path' => [
                'app/page.php',
                "<?= " . self::LOADER . "(_asset('/assets/js/buttons.html5.min.js' . \$v), \$g) ?>",
            ],
            'the loader, double quotes' => [
                'app/page.php',
                '<?= ' . self::LOADER . '( _asset( "/assets/js/buttons.html5.min.js" ), $g, $m) ?>',
            ],
            'the loader with text after _asset()' => [
                'app/page.php',
                "<?= " . self::LOADER . "("
                    . "_asset('/assets/js/buttons.html5.min.js') . '.bak', \$g) ?>",
            ],
            'the loader on another SpreadsheetUtility' => [
                'app/page.php',
                "<?= \\Other\\SpreadsheetUtility::buttonsWithCsvGuard("
                    . "_asset('/assets/js/buttons.html5.min.js'), \$g) ?>",
            ],
            'the loader without the namespace' => [
                'app/page.php',
                "<?= SpreadsheetUtility::buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'), \$g, \$m) ?>",
            ],
            'the loader as PHP text in a script file' => [
                'app/module.js',
                "s = \"<?= " . self::LOADER . "("
                    . "_asset('/assets/js/buttons.html5.min.js'), \$g) ?>\";",
            ],
            'the loader with the path in other case' => [
                'app/page.php',
                "<?= " . self::LOADER . "(_asset('/assets/js/BUTTONS.HTML5.min.js'), \$g) ?>",
            ],
            'the loader in a script file' => [
                'app/module.js',
                "SpreadsheetUtility::buttonsWithCsvGuard(_asset('/assets/js/buttons.html5.min.js'))",
            ],
            'a CSV download built in a page' => [
                'app/page.php',
                "<script>new Blob([a.join(',')], {type: 'text/csv;charset=utf-8;'});</script>",
            ],
            'a CSV download in a page, another case' => ['app/page.php', "<script>t = 'Text/CSV';</script>"],
            'a CSV download in a page, after PHP' => [
                'app/page.php',
                "<?php \$x = 1; ?>\n<script>new Blob([s], {type: 'text/csv'});</script>",
            ],
            'a CSV download in a script file' => ['app/module.js', "new Blob([s], {type: 'text/csv'});"],
        ];
    }

    #[DataProvider('browserCsvWithoutTheRule')]
    public function testBrowserCsvWithoutTheRuleFails(string $file, string $source): void
    {
        [$exit, $out] = $this->check($source, $file);

        self::assertSame(1, $exit, $out);
        self::assertMatchesRegularExpression('#' . preg_quote($file, '#') . ':\d+: #', $out);
        self::assertMatchesRegularExpression('/\b1 CSV writer\(s\)/', $out);
    }

    public function testItNamesTheLineOfACsvDownloadAfterPhp(): void
    {
        [, $out] = $this->check("<?php\n\$x = 1;\n?>\n<p>\n<script>t = 'text/csv';</script>\n");

        self::assertStringContainsString('app/page.php:5: ', $out);
    }

    /** @return array<string, array{string, string}> */
    public static function browserCsvWithTheRule(): array
    {
        return [
            'the loader' => [
                'app/page.php',
                "<?= " . self::LOADER . "(\n"
                    . "    _asset('/assets/js/buttons.html5.min.js'),\n    \$guard,\n    \$message\n) ?>",
            ],
            'the page map' => [
                'app/system/page-callers.php',
                "<?php return ['/assets/js/buttons.html5.min.js' => ['/a.php']];",
            ],
            'a download through csvDownload' => ['app/page.php', "<script>csvDownload('a.csv', rows);</script>"],
            'a server download' => ['app/page.php', "<?php header('Content-Type: text/csv');"],
            'a minified library' => ['app/buttons.html5.min.js', "Blob([a],{type:'text/csv'})"],
            'the helper itself' => ['public/assets/js/csv-cell.js', "new Blob([t], {type: 'text/csv'});\n"],
        ];
    }

    #[DataProvider('browserCsvWithTheRule')]
    public function testBrowserCsvWithTheRulePasses(string $file, string $source): void
    {
        @mkdir(dirname("{$this->dir}/$file"), 0777, true);
        file_put_contents("{$this->dir}/$file", $source);
        $folder = explode('/', $file)[0];
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT)
            . ' ' . escapeshellarg("{$this->dir}/$folder");
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
    }

    /** @return array<string, array{string, bool}> */
    public static function csvExemptFiles(): array
    {
        // file => whether a spreadsheet cell call there still fails
        return [
            'SpreadsheetUtility' => ['app/classes/Utilities/SpreadsheetUtility.php', false],
            'CsvExportWriter' => ['app/classes/Utilities/CsvExportWriter.php', true],
            'AuditArchiveService, whose CSV files the app reads back' => [
                'app/classes/Services/AuditArchiveService.php',
                true,
            ],
        ];
    }

    #[DataProvider('csvExemptFiles')]
    public function testTheCsvExemptionCoversOnlyCsvWriting(string $file, bool $cellsStillChecked): void
    {
        @mkdir(dirname("{$this->dir}/$file"), 0777, true);
        [$exit, $out] = $this->check("<?php\n\nfputcsv(\$h, \$r);\nuse OpenSpout\\Writer\\CSV\\Writer;\n", $file);
        self::assertSame(0, $exit, $out);

        [$exit, $out] = $this->check("<?php\n\nfputcsv(\$h, \$r);\n\$r = Row::fromValues(\$v);\n", $file);
        self::assertSame($cellsStillChecked ? 1 : 0, $exit, $out);
        self::assertStringNotContainsString('CSV writer(s)', $out);
    }

    public function testSpreadsheetUtilityItselfIsExempt(): void
    {
        [$exit, $out] = $this->check(
            "<?php\n\nreturn Cell::fromValue(\$v);\n",
            'app/classes/Utilities/SpreadsheetUtility.php'
        );

        self::assertSame(0, $exit, $out);
    }

    public function testARelativeFolderKeepsTheExemptionAndStillReadsTheRest(): void
    {
        mkdir("{$this->dir}/app/reports");
        $utility = "{$this->dir}/app/classes/Utilities/SpreadsheetUtility.php";
        file_put_contents($utility, "<?php\nreturn Cell::fromValue(\$v);\n");
        file_put_contents("{$this->dir}/app/reports/export.php", "<?php\n\$w->addRow(Row::fromValues(\$d));\n");
        $command = 'cd ' . escapeshellarg($this->dir) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg(self::SCRIPT) . ' app';
        exec($command . ' 2>&1', $out, $code);
        $out = implode("\n", $out);

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('app/reports/export.php:2: Row::fromValues()', $out);
        self::assertStringNotContainsString('SpreadsheetUtility.php', $out);
        self::assertStringContainsString('1 call(s)', $out);
    }

    public function testAFolderThatDoesNotExistFails(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT) . ' '
            . escapeshellarg($this->dir . '/no-such-folder');
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(1, $code, implode("\n", $out));
        self::assertStringContainsString('no such folder', implode("\n", $out));
    }

    public function testFilesInSubfoldersAreRead(): void
    {
        mkdir("{$this->dir}/app/vl/reports", 0777, true);
        [$exit, $out] = $this->check("<?php\n\n\n\$w->addRow(Row::fromValues(\$d));\n", 'app/vl/reports/export.php');

        self::assertSame(1, $exit, $out);
        self::assertStringContainsString('app/vl/reports/export.php:4: Row::fromValues()', $out);
    }

    public function testTheRepositoryPasses(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(self::SCRIPT) . ' 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
    }
}
