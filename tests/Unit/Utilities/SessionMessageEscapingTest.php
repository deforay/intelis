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

    /**
     * Every print of alertMsg is json_encode() with JSON_HEX_TAG, not only the
     * bare forms: a (string) cast or a json_encode() without the flag lets
     * "</script>" end the page's script. Every page prints it inside alert(), so
     * htmlspecialchars() is wrong there too: the alert would not be a string.
     */
    public function testAlertMsgIsNeverPrintedRaw(): void
    {
        $prints = 0;
        $raw = [];
        foreach (self::sources() as $path => $source) {
            preg_match_all('/<\?(?:=|php\s+echo\s)(.*?)\?>/s', $source, $echoes);
            foreach ($echoes[1] as $expression) {
                if (!preg_match('/\[\'alertMsg\'\]|\$alertMsg\b/', $expression)) {
                    continue;
                }
                $prints++;
                $expression = trim($expression, " \t\n\r;");
                if (!str_starts_with($expression, 'json_encode(') || !str_contains($expression, 'JSON_HEX_TAG')) {
                    $raw[] = "$path: $expression";
                }
            }
        }
        self::assertGreaterThan(4, $prints, 'The pages that print alertMsg were not found.');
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
