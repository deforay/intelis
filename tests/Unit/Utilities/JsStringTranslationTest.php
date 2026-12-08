<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A translation printed inside a JavaScript string is escaped for JavaScript.
 *
 * alert("<?= _translate("…") ?>") ran fine in English, then stopped the whole
 * script on a page whose French text had a quote or an apostrophe in it.
 * _jsTranslate() gives the same text with the quotes escaped.
 */
final class JsStringTranslationTest extends TestCase
{
    private const ECHO = '/<\?(?:=|php\s+echo)\s*_translate\(\s*'
        . '(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\')'
        . '\s*\)\s*;?\s*\?>/';

    private static function appPath(): string
    {
        return dirname(__DIR__, 3) . '/app';
    }

    /** Whether $pos on its line is inside a JavaScript string. */
    private static function inJsString(string $body, int $pos): bool
    {
        $lineStart = (int) strrpos(substr($body, 0, $pos), "\n");
        $quote = null;
        for ($i = $lineStart; $i < $pos; $i++) {
            $ch = $body[$i];
            if ($quote === null && ($ch === '"' || $ch === "'" || $ch === '`')) {
                $quote = $ch;
            } elseif ($quote !== null && $ch === '\\') {
                $i++;
            } elseif ($ch === $quote) {
                $quote = null;
            }
        }
        return $quote !== null;
    }

    public function testNoRawTranslationInsideAJavaScriptString(): void
    {
        $raw = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/<script\b[^>]*>(.*?)<\/script>/s', $source, $scripts);
            foreach ($scripts[1] as $body) {
                preg_match_all(self::ECHO, $body, $echoes, PREG_OFFSET_CAPTURE);
                foreach ($echoes[0] as [$echo, $offset]) {
                    if (self::inJsString($body, $offset)) {
                        $raw[] = substr($file->getPathname(), strlen(self::appPath()) + 1) . ': ' . $echo;
                    }
                }
            }
        }
        self::assertSame([], $raw, 'Use _jsTranslate() inside a JavaScript string.');
    }
}
