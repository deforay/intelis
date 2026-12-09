<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EchoExpression;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * What PHP prints inside a JavaScript string is escaped for JavaScript.
 *
 * alert("<?= _translate("…") ?>") ran fine in English, then stopped the whole
 * script on a page whose French text had a quote in it. A facility name with an
 * apostrophe did the same to '<?= $facility ?>', and a Windows path printed
 * into "…" lost its backslashes. Inside a string, print _jsTranslate("…") or
 * _jsStringEscape($value): the string the browser builds is then exactly the
 * value.
 *
 * The scan follows each <script> block as JavaScript, so a string that runs
 * over several lines (a `template`, or a "…\ continuation) counts too.
 */
final class JsStringEchoTest extends TestCase
{
    /** An echo whose output is already safe inside a JS string. */
    private const SAFE = '/^(?:_jsTranslate\(|_jsStringEscape\(|_escapeTranslated\(.*\'js\'\)$'
        . '|_translate\(.*,\s*(?:true|\'js\')\s*\)$|\(int\)|\(float\)|intval\(|count\(|-?\d+$)/s';

    private const ECHO = '/^<\?(?:=|php\s+echo\b)\s*(.*?)\s*;?\s*\?>$/s';

    /**
     * Echoes printed inside a JS string in one <script> body.
     *
     * @return list<array{offset: int, expr: string}>
     */
    public static function echoesInStrings(string $body): array
    {
        $found = [];
        $state = 'code';
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            if (substr_compare($body, '<?', $i, 2) === 0) {
                $end = strpos($body, '?>', $i);
                if ($end === false) {
                    break;
                }
                $tag = substr($body, $i, $end + 2 - $i);
                if (in_array($state, ["'", '"', '`'], true) && preg_match(self::ECHO, $tag, $m)) {
                    $found[] = ['offset' => $i, 'expr' => trim($m[1])];
                }
                $i = $end + 1;
                continue;
            }
            $ch = $body[$i];
            if ($state === 'code') {
                if (substr_compare($body, '//', $i, 2) === 0) {
                    $state = 'line-comment';
                } elseif (substr_compare($body, '/*', $i, 2) === 0) {
                    $state = 'block-comment';
                } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                    $state = $ch;
                }
            } elseif ($state === 'line-comment') {
                if ($ch === "\n") {
                    $state = 'code';
                }
            } elseif ($state === 'block-comment') {
                if (substr_compare($body, '*/', $i, 2) === 0) {
                    $state = 'code';
                    $i++;
                }
            } elseif ($ch === '\\') {
                $i++;
            } elseif ($ch === $state || ($ch === "\n" && $state !== '`')) {
                $state = 'code';
            }
        }
        return $found;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function scannerCases(): iterable
    {
        yield 'double quotes' => ['alert("<?= $a ?>");', ['$a']];
        yield 'outside a string' => ['var n = <?= $n ?>;', []];
        yield 'template over lines' => ["var t = `\n  <b><?= \$b ?></b>\n`;", ['$b']];
        yield 'continued string' => ["var s = '<p>\\\n<?= \$c ?></p>';", ['$c']];
        yield 'line comment' => ["// it's <?= \$d ?>\nvar x = 1;", []];
        yield 'after a closed string' => ['f("a", <?= $e ?>);', []];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function termCases(): iterable
    {
        yield 'one call' => ['_jsStringEscape($a)', true];
        yield 'call with a join inside' => ['_jsStringEscape($a . $b)', true];
        yield 'nested call' => ['_jsTranslate(sprintf("%s", $a))', true];
        yield 'cast' => ['(int) $row["id"]', true];
        yield 'joined after the call' => ['_jsStringEscape($a) . $b', false];
        yield 'short ternary' => ['_jsStringEscape($a) ?: $b', false];
        yield 'null coalescing' => ['_jsStringEscape($a) ?? $b', false];
        yield 'ternary' => ['$x ? _jsStringEscape($a) : $b', false];
    }

    #[DataProvider('termCases')]
    public function testOnlyAWholeSafeExpressionCountsAsSafe(string $expr, bool $expected): void
    {
        $this->assertSame($expected, EchoExpression::isSingleTerm($expr));
    }

    /** @param list<string> $expected */
    #[DataProvider('scannerCases')]
    public function testTheScannerFindsEchoesInsideStringsOnly(string $body, array $expected): void
    {
        $this->assertSame($expected, array_column(self::echoesInStrings($body), 'expr'));
    }

    public function testNothingIsPrintedRawInsideAJavaScriptString(): void
    {
        $raw = [];
        $root = dirname(__DIR__, 3);
        foreach (['app', 'public'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir"));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all('/<script\b[^>]*>(.*?)<\/script>/s', $source, $scripts, PREG_OFFSET_CAPTURE);
                foreach ($scripts[1] as [$body, $bodyOffset]) {
                    foreach (self::echoesInStrings($body) as $echo) {
                        if (!preg_match(self::SAFE, $echo['expr']) || !EchoExpression::isSingleTerm($echo['expr'])) {
                            $line = substr_count($source, "\n", 0, $bodyOffset + $echo['offset']) + 1;
                            $path = substr($file->getPathname(), strlen($root) + 1);
                            $raw[] = "$path:$line: " . $echo['expr'];
                        }
                    }
                }
            }
        }
        $this->assertSame([], $raw, 'Inside a JavaScript string, print _jsTranslate() or _jsStringEscape().');
    }

    /**
     * A translation already escaped for JavaScript, escaped a second time.
     *
     * _translate("…", true) and _jsTranslate("…") return text escaped for a JS
     * string. Wrapping that in _jsStringEscape() escapes the escapes, so the
     * browser shows them: "d'approbation" became "d\u0027approbation" on the
     * French dashboard.
     */
    private const ESCAPED_TWICE = '/_jsStringEscape\(\s*(?:_jsTranslate\('
        . '|_translate\((?:[^()]|\([^()]*\))*?,\s*(?:escapeTextOrContext:\s*)?(?:true|\'js\')\s*\)\s*\)'
        . '|_escapeTranslated\((?:[^()]|\([^()]*\))*?\'js\'\s*\)\s*\))/';

    /** @return iterable<string, array{string, bool}> */
    public static function escapedTwiceCases(): iterable
    {
        yield 'named true' => ['_jsStringEscape(_translate("A", escapeTextOrContext: true))', true];
        yield 'named js' => ["_jsStringEscape(_translate(\"A\", escapeTextOrContext: 'js'))", true];
        yield 'positional true' => ['_jsStringEscape(_translate("A", true))', true];
        yield 'jsTranslate' => ['_jsStringEscape(_jsTranslate("A"))', true];
        yield 'plain translate' => ['_jsStringEscape(_translate("A"))', false];
        yield 'plain translate joined' => ['_jsStringEscape(_translate("Hello") . ",")', false];
        yield 'jsTranslate alone' => ['_jsTranslate("A")', false];
    }

    #[DataProvider('escapedTwiceCases')]
    public function testTheDoubleEscapePatternMatchesOnlyNestedEscapes(string $code, bool $expected): void
    {
        $this->assertSame($expected, preg_match(self::ESCAPED_TWICE, $code) === 1);
    }

    public function testNoTranslationIsEscapedForJavaScriptTwice(): void
    {
        $found = [];
        $root = dirname(__DIR__, 3);
        foreach (['app', 'public'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir"));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all(self::ESCAPED_TWICE, $source, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$code, $offset]) {
                    $line = substr_count($source, "\n", 0, $offset) + 1;
                    $found[] = substr($file->getPathname(), strlen($root) + 1) . ":$line: $code";
                }
            }
        }
        $this->assertSame([], $found, 'Print _jsTranslate("…") alone: it is already escaped for JavaScript.');
    }
}
