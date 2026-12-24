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

    public function testNoPageOrScriptCallsAHelperThatJquery4Removed(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $read = 0;
        foreach (["$root/app", "$root/public/assets"] as $folder) {
            $folderFiles = new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS);
            $files = new RecursiveIteratorIterator($folderFiles);
            foreach ($files as $file) {
                if (!in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }
                $read++;
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (preg_match(self::CALL, $line, $call)) {
                        $found[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1) . " $call[0]";
                    }
                }
            }
        }

        self::assertGreaterThan(500, $read);
        self::assertSame([], $found, 'Use JSON.parse(), String(x ?? "").trim(), Array.isArray() or typeof.');
    }

    /**
     * DataTables measures the columns and then removes the measuring boxes. A column
     * without a width has no box, and jQuery 4 stops at the empty entry, so the list
     * never loads. DataTables 1.13.11 still has this. A newer copy needs the change too.
     * tests/Smoke/controls.cjs opens a list in a browser.
     */
    public function testDataTablesRemovesOnlyTheBoxesItMade(): void
    {
        $folder = dirname(__DIR__, 3) . '/public/assets';
        $jquery = (string) file_get_contents("$folder/js/jquery.min.js", length: 100);
        self::assertStringContainsString('jQuery v4.', $jquery);

        $script = (string) file_get_contents("$folder/plugins/datatables/jquery.dataTables.min.js");
        self::assertStringContainsString('DataTables 1.13.8', $script);
        self::assertStringContainsString('return n.forEach(function (t) { t && t.remove() }), a }', $script);
    }
}
