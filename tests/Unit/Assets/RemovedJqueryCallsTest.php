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
}
