<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EchoExpression;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * What PHP prints inside an inline event handler (onclick="…", onchange="…")
 * is escaped for JavaScript.
 *
 * The browser decodes the attribute as HTML and then runs it as JavaScript, so
 * htmlspecialchars() alone is not enough: &#039; turns back into a quote before
 * the script runs. A French message such as "l'échantillon" stopped the handler,
 * and a logo file name with a quote in it could run code.
 *
 * Inside a JS string, print _jsTranslate("…") or _jsStringEscape($value).
 * As a whole argument, print _jsAttributeEscape($value), or (int) for a number.
 */
final class InlineHandlerEchoTest extends TestCase
{
    /** Output that is safe anywhere in a handler. */
    private const SAFE = '/^(?:_jsStringEscape\(|_jsTranslate\(|_jsAttributeEscape\('
        . '|\(int\)|\(float\)|intval\(|base64_encode\('
        . '|\$general->encrypt\(|CommonService::encrypt\(|-?\d+$)/s';

    /** Handler code built in PHP, printed outside any JS string. */
    private const SAFE_AS_CODE = '/^htmlspecialchars\(/';

    private const ECHO = '/^<\?(?:=|php\s+echo\b)\s*(.*?)\s*;?\s*\?>$/s';

    /**
     * Unsafe echoes inside the inline handlers of one PHP source.
     *
     * @return list<array{offset: int, expr: string}>
     */
    public static function unsafeEchoes(string $source): array
    {
        // Hide PHP blocks first, so a quote inside PHP code does not end the attribute.
        $blocks = [];
        $masked = preg_replace_callback('/<\?(?:php\b|=)?.*?\?>/s', function (array $m) use (&$blocks): string {
            $blocks[] = [$m[0][0], $m[0][1]];
            return "\x00" . (count($blocks) - 1) . "\x00";
        }, $source, -1, $count, PREG_OFFSET_CAPTURE);

        $found = [];
        preg_match_all('/(?<![\w-])on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')/s', (string) $masked, $attrs);
        foreach ($attrs[1] as $attr) {
            $body = substr($attr, 1, -1);
            preg_match_all('/\x00(\d+)\x00/', $body, $marks, PREG_OFFSET_CAPTURE);
            foreach ($marks[1] as $i => [$index]) {
                [$tag, $offset] = $blocks[(int) $index];
                if (!preg_match(self::ECHO, $tag, $m)) {
                    continue;
                }
                $expr = trim($m[1]);
                if (preg_match(self::SAFE, $expr) && EchoExpression::isSingleTerm($expr)) {
                    continue;
                }
                $before = (string) preg_replace('/\x00\d+\x00/', '0', substr($body, 0, $marks[0][$i][1]));
                if (!self::insideString($before) && preg_match(self::SAFE_AS_CODE, $expr)) {
                    continue;
                }
                $found[] = ['offset' => $offset, 'expr' => $expr];
            }
        }
        return $found;
    }

    private static function insideString(string $js): bool
    {
        $quote = null;
        $length = strlen($js);
        for ($i = 0; $i < $length; $i++) {
            $ch = $js[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
            } elseif ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
            }
        }
        return $quote !== null;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function scannerCases(): iterable
    {
        yield 'raw in a string' => ['<a onclick="go(\'<?= $a ?>\')">', ['$a']];
        yield 'raw number' => ['<a onclick="go(<?= $n ?>)">', ['$n']];
        yield 'quote inside PHP' => ['<a onclick="go(\'<?php echo "id##" . $id; ?>\')">', ['"id##" . $id']];
        yield 'translated, unescaped' => ['<a onclick="alert(\'<?= _translate("Hi") ?>\')">', ['_translate("Hi")']];
        yield 'single-quoted attribute' => ["<a onclick='go(\"<?= \$b ?>\")'>", ['$b']];
        yield 'escaped' => ['<a onclick="go(\'<?= _jsStringEscape($a) ?>\', <?= (int) $n ?>)">', []];
        yield 'handler code' => ['<a onclick="<?= htmlspecialchars($code) ?>">', []];
        yield 'escaped, then joined to a raw value' => [
            '<a onclick="go(\'<?= _jsStringEscape(\'prefix\') . $filename ?>\')">',
            ["_jsStringEscape('prefix') . \$filename"],
        ];
        yield 'escaped, or a raw fallback' => [
            '<a onclick="go(\'<?= _jsStringEscape($a) ?: $b ?>\')">',
            ['_jsStringEscape($a) ?: $b'],
        ];
        yield 'html-escaped in a string' => [
            '<a onclick="go(\'<?= htmlspecialchars($a) ?>\')">',
            ['htmlspecialchars($a)'],
        ];
        yield 'not a handler' => ['<a title="<?= $t ?>" data-on="<?= $d ?>">', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('scannerCases')]
    public function testTheScannerFindsUnsafeHandlerEchoes(string $source, array $expected): void
    {
        $this->assertSame($expected, array_column(self::unsafeEchoes($source), 'expr'));
    }

    public function testNothingIsPrintedRawInsideAnInlineHandler(): void
    {
        $raw = [];
        $root = dirname(__DIR__, 3);
        foreach (['app', 'public'] as $dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir"));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $path = substr($file->getPathname(), strlen($root) + 1);
                if ($path === 'app/classes/Utilities/OutputEscapeUtility.php') {
                    continue; // its doc comments show handler examples
                }
                $source = (string) file_get_contents($file->getPathname());
                foreach (self::unsafeEchoes($source) as $echo) {
                    $line = substr_count($source, "\n", 0, $echo['offset']) + 1;
                    $raw[] = "$path:$line: " . $echo['expr'];
                }
            }
        }
        $this->assertSame(
            [],
            $raw,
            'In an inline handler, print _jsStringEscape()/_jsTranslate() inside a string,'
                . ' or _jsAttributeEscape()/(int) as an argument.'
        );
    }
}
