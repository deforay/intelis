<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Text that reaches a page from the session or the database is escaped where it
 * is printed.
 *
 * alertMsg was printed as alert("<?= $alertMsg ?>"). Some callers put an
 * exception message in it, so a crafted import file could run script on the
 * next page. The admin's training-mode banner text was printed into the navbar
 * as HTML.
 *
 * Callers now store plain text, and every page that shows it escapes it once.
 */
final class SessionMessageEscapingTest extends TestCase
{
    private static function appPath(): string
    {
        return dirname(__DIR__, 3) . '/app';
    }

    /** @return array<string, string> app-relative path => source */
    private static function sources(): array
    {
        $sources = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
        foreach ($files as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $path = substr($file->getPathname(), strlen(self::appPath()) + 1);
                $sources[$path] = (string) file_get_contents($file->getPathname());
            }
        }
        return $sources;
    }

    public function testAlertMsgIsNeverPrintedRaw(): void
    {
        // An echo whose whole expression is the session value or $alertMsg.
        $rawEcho = '/<\?(?:=|php\s+echo)\s*'
            . '(?:\$_SESSION(?:\[\'_systemAdmin\'\])?\[\'alertMsg\'\]|\$alertMsg)'
            . '\s*;?\s*\?>/';
        $raw = [];
        foreach (self::sources() as $path => $source) {
            if (preg_match($rawEcho, $source)) {
                $raw[] = $path;
            }
        }
        self::assertSame([], $raw, 'Print alertMsg with json_encode() and the JSON_HEX_* flags.');
    }

    /** The page escapes alertMsg, so a caller that escapes it too shows ' for an apostrophe. */
    public function testAlertMsgIsStoredAsPlainText(): void
    {
        $escaped = [];
        foreach (self::sources() as $path => $source) {
            if (preg_match('/\[\'alertMsg\'\]\s*\.?=\s*_translate\([^;]*,\s*(?:true|\'js\')\s*\)\s*;/', $source)) {
                $escaped[] = $path;
            }
        }
        self::assertSame([], $escaped, 'Store alertMsg as plain _translate() text.');
    }

    /** The page notices print it as JSON; nothing prints it as HTML. */
    public function testTrainingModeTextIsNeverPrintedRaw(): void
    {
        $raw = [];
        foreach (self::sources() as $path => $source) {
            if (preg_match('/<\?=\s*\$arr\[\'training_mode_text\'\]\s*;?\s*\?>/', $source)) {
                $raw[] = $path;
            }
        }
        self::assertSame([], $raw);
    }
}
