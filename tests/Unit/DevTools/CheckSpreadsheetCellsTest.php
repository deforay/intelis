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
            'a Row built from cells' => ['$w->addRow(new Row($cells));'],
            'another class' => ['$x = Grid::fromValues($data); $y = $row->fromValues($data);'],
            'another Row method' => ['$r = Row::fromCells($cells);'],
        ];
    }

    #[DataProvider('allowedCode')]
    public function testCodeThatCannotWriteAFormulaPasses(string $code): void
    {
        [$exit, $out] = $this->check("<?php\n\n" . $code . "\n");

        self::assertSame(0, $exit, $out);
    }

    public function testSpreadsheetUtilityItselfIsExempt(): void
    {
        [$exit, $out] = $this->check(
            "<?php\n\nreturn Cell::fromValue(\$v);\n",
            'app/classes/Utilities/SpreadsheetUtility.php'
        );

        self::assertSame(0, $exit, $out);
    }

    public function testARelativeFolderKeepsTheExemption(): void
    {
        $root = dirname(__DIR__, 3);
        $command = 'cd ' . escapeshellarg($root) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg('bin/build/check-spreadsheet-cells.php') . ' app/classes/Utilities';
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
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
