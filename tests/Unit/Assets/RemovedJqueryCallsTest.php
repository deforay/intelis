<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** jQuery 4 has no $.trim(), $.parseJSON() and the other small helpers. JavaScript has its own. */
final class RemovedJqueryCallsTest extends TestCase
{
    /** A minified file gives jQuery a name of one letter. */
    private const CALL = '/(?<![\w$.])(?:(?:\$|jQuery)\.(?:trim|type|now)'
        . '|(?:\$|jQuery|[a-z])\.(?:parseJSON|isFunction|isArray|isNumeric|isWindow|camelCase|nodeName))\s*\(/';

    /** The table calls from before DataTables 1.10. DataTables 2 has only the new ones. */
    private const OLD_TABLE_CALL = '/\.dataTable\s*\(|\.fn(?:Settings|Draw|SetColumnVis|Destroy|Filter|PageChange'
        . '|DisplayEnd|RecordsTotal|RecordsDisplay|AddData|ClearTable|DeleteRow|GetData|GetNodes|GetPosition|Update'
        . '|Sort|SortListener|AdjustColumnSizing|Open|Close|IsOpen|VersionCheck|IsDataTable|Tables)\b/';

    /** The option names from before DataTables 1.10. */
    private const OLD_TABLE_OPTION = '/(?<![\w$.\[])["\']?(?:sAjaxSource|fnServerData|aaData|sClass|sTitle'
        . '|sWidth|mData|mRender|aTargets|bJQueryUI|aoColumns|aoColumnDefs|aaSorting|bSort|bSortable|bVisible'
        . '|bSearchable|bInfo|bFilter|bPaginate|bLengthChange|bAutoWidth|bScrollCollapse|bStateSave|bRetrieve'
        . '|bDestroy|bProcessing|bServerSide|iDisplayLength|aLengthMenu|oLanguage|sEmptyTable|sZeroRecords'
        . '|sProcessing|sDom|fnDrawCallback|fnRowCallback|fnInitComplete'
        . '|fnCreatedRow|fnFooterCallback)["\']?\s*:(?!:)/';

    public function testNoPageOrScriptCallsAHelperThatJquery4Removed(): void
    {
        $advice = 'Use JSON.parse(), String(x ?? "").trim(), Array.isArray() or typeof.';
        self::assertSame([], self::uses(self::CALL), $advice);
    }

    public function testNoPageOrScriptUsesTheOldTableCalls(): void
    {
        $advice = 'Use .DataTable({...}), .draw(), .column(n).visible(), .destroy() or .search().';
        self::assertSame([], self::uses(self::OLD_TABLE_CALL), $advice);
        $advice = 'Use the current name: className, columns, order, orderable, visible, pageLength or drawCallback.';
        self::assertSame([], self::uses(self::OLD_TABLE_OPTION), $advice);
    }

    /** @return list<string> */
    private static function uses(string $pattern): array
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $read = 0;
        foreach (["$root/app", "$root/public/assets"] as $folder) {
            $folderFiles = new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS);
            $files = new RecursiveIteratorIterator($folderFiles);
            foreach ($files as $file) {
                // DataTables itself still has its old calls.
                $name = $file->getFilename();
                if (!in_array($file->getExtension(), ['php', 'js'], true) || str_contains($name, 'dataTables')) {
                    continue;
                }
                $read++;
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match($pattern, $line, $call)) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1) . " $call[0]";
                    }
                }
            }
        }

        self::assertGreaterThan(500, $read);
        return $found;
    }

    /** DataTables 3 tells only the table about these events. main.js has onEveryTable(). */
    public function testNoHandlerWaitsOnTheDocumentForAnEventOfTheTable(): void
    {
        $pattern = '/\bon\(\s*[\'"](processing|length|page|order|search|column-visibility)\.dt\b/';
        self::assertSame([], self::uses($pattern));
    }

    /** Every list goes through jQuery, where the session check and the failure row listen. */
    public function testListsSendTheirRequestsThroughJquery(): void
    {
        $main = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/main.js');
        self::assertStringContainsString("\n$.fn.dataTable.util.ajax = $.ajax;\n", $main);
    }
}
