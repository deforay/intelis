<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Services\UsersService;
use App\Utilities\InputSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A value a user types is stored with every character of its text kept, and
 * with no markup in it.
 *
 * From 2025-11-17 every request string went through HTML Purifier with no tag
 * allowed. It also deleted a "<" followed by a letter: a result typed as "<LDL"
 * was saved empty and "Below <LDL" as "Below ". clean() keeps that text. Markup
 * that can do anything is still removed exactly as before, because several
 * pages read stored text back into the page as HTML.
 */
final class InputSanitizerTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function labText(): iterable
    {
        $values = [
            '<LDL', '< LDL', '<TND', '<Titer min', 'Below <LDL', '<LDL (Abbott)', 'a<b', '<LDL<TND', '<',
            '< 20', '<20', '>1.7E+08', 'HIV-1 RNA <20 cp/mL', 'CD4<200', '50% < 60%', 'x > y < z', 'é <àb',
            'Tom & Jerry', 'a && b', 'AT&T', 'a=1&b=2', 'O\'Brien', 'say "hi"',
            'é ü 中文', 'emoji 😀', "line1\nline2", "tab\tx", '  padded  ', '', '0',
        ];
        foreach ($values as $value) {
            yield json_encode($value, JSON_UNESCAPED_UNICODE) => [$value];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function markup(): iterable
    {
        $values = [
            '<b>bold</b>', '<script>alert(1)</script>', '<img src=x onerror=alert(1)>',
            '<img src=x onerror=alert(1)//', '<svg/onload=alert(1)>', '<a href="javascript:x">y</a>',
            '"><img src=x onerror=alert(1)>', '<x onmouseover=alert(1)>hover', '{"a":1,"b":"<x>"}',
            '<!-- c -->', 'x<!--y', "<p title='a'>t</p>", '<i`x`>', '<p>10<sup>3</sup></p>',
            '<img src&#61;x onerror&#61;alert(1)&gt;', '<img/src/onerror&#x3D;alert(1)&gt;',
            '<script x&gt;alert(1)//', '<script x< >alert(1)//', '<script x<>alert(1)//',
            '<script x<2>alert(1)', '<style<>@import url(//evil.example/x.css);', '<ScRiPt x< >alert(1)//',
            '<img src&#61x onerror&#61alert(1)&#62', '<script x&#62alert(1)//', '<script x&#00000062alert(1)//',
            '<a&#34 x', '<a&#39 x', '<a&#96 x',
        ];
        foreach ($values as $value) {
            yield json_encode($value, JSON_UNESCAPED_UNICODE) => [$value];
        }
    }

    #[DataProvider('labText')]
    public function testNoCharacterOfLabTextIsLost(string $typed): void
    {
        $stored = InputSanitizer::clean($typed);

        self::assertSame($typed, html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Markup is removed exactly as the purifier removed it: pages read stored text back as HTML. */
    #[DataProvider('markup')]
    public function testMarkupIsRemovedAsBefore(string $typed): void
    {
        self::assertSame(InputSanitizer::purifiedAsBefore($typed), InputSanitizer::clean($typed));
    }

    #[DataProvider('labText')]
    #[DataProvider('markup')]
    public function testTheStoredTextHoldsNoMarkup(string $typed): void
    {
        $stored = InputSanitizer::clean($typed);

        self::assertStringNotContainsString('<', $stored);
        self::assertStringNotContainsString('>', $stored);
    }

    /**
     * Read back with its entities decoded, as a page that copies it from a data-*
     * attribute into .html() does, no kept text forms a tag the browser builds.
     */
    #[DataProvider('markup')]
    public function testNoMarkupComesBackWhenThePageDecodesIt(string $typed): void
    {
        $decoded = html_entity_decode(InputSanitizer::clean($typed), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertDoesNotMatchRegularExpression('/<\/?\p{L}[^<]*>/u', $decoded);
    }

    /** @return iterable<string, array{string}> tags whose characters are sent as entities */
    public static function codedMarkup(): iterable
    {
        $values = [
            '&lt;img src=x&gt;', '&lt;&#98;&gt;', '&lt;&#x62;&gt;', '<&#98;>', '&#60&#98;&gt;', '&#x3C;b>',
            '<&sol;script>', '&lt;&excl;--',
        ];
        foreach ($values as $value) {
            yield $value => [$value];
        }
    }

    /** Analyzer text gains a space where a tag could start, and loses nothing. */
    #[DataProvider('labText')]
    #[DataProvider('markup')]
    #[DataProvider('codedMarkup')]
    public function testAnalyzerTextLosesNoCharacter(string $sent): void
    {
        $stored = InputSanitizer::withoutTags($sent);
        $decoded = html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        self::assertSame(str_replace(' ', '', $sent), str_replace(' ', '', $stored));
        self::assertDoesNotMatchRegularExpression('~<[a-z/!?]~i', $decoded);
        self::assertSame($stored, InputSanitizer::withoutTags($stored));
    }

    public function testAnalyzerTextThatCannotStartATagIsNotTouched(): void
    {
        $sent = [
            '< 20', '<20', '> 10000000', '<1.30 log', '1250', "O'Brien", 'say "hi"', 'Smith & Sons', 'A&amp;B',
            '&lt; 20', '<', 'x > y < z', "line1\nline2", '', null, 12.5, 0, false,
        ];

        self::assertSame($sent, InputSanitizer::withoutTags($sent));
        self::assertSame('< LDL', InputSanitizer::withoutTags('<LDL'));
    }

    /** A value saved again, as a re-posted form does, does not change. */
    #[DataProvider('labText')]
    #[DataProvider('markup')]
    public function testCleaningTwiceChangesNothing(string $typed): void
    {
        $once = InputSanitizer::clean($typed);

        self::assertSame($once, InputSanitizer::clean($once));
    }

    /** @return iterable<string, array{string, string}> */
    public static function storedAsBefore(): iterable
    {
        yield 'a count below a limit' => ['< 20', '&lt; 20'];
        yield 'an ampersand' => ['Tom & Jerry', 'Tom &amp; Jerry'];
        yield 'an apostrophe' => ["O'Brien", "O'Brien"];
        yield 'a quote' => ['say "hi"', 'say "hi"'];
        yield 'text already encoded' => ['&lt; 40', '&lt; 40'];
        yield 'an encoded ampersand' => ['&amp;', '&amp;'];
        yield 'a typed entity' => ['&quot;', '"'];
        yield 'a windows line break' => ["a\r\nb", "a\nb"];
    }

    /** Every value the purifier kept is stored as it stored it, so stored rows read the same. */
    #[DataProvider('storedAsBefore')]
    public function testAValueThePurifierKeptIsStoredAsBefore(string $typed, string $stored): void
    {
        self::assertSame($stored, InputSanitizer::clean($typed));
        self::assertSame($stored, InputSanitizer::purifiedAsBefore($typed));
    }

    /**
     * Analyzer readings reach the STS as JSON text. The purifier deleted
     * everything after the "<" of "<LDL", and MySQL refused the cut JSON, so
     * the lab's result was refused on every retry.
     */
    public function testAnalyzerReadingsWithATagShapedValueStayValidJson(): void
    {
        $readings = '[{"name":"HIV-1","value":"Target Not Detected","flag":"<LDL","unit":null}]';

        $stored = InputSanitizer::clean($readings);

        self::assertTrue(json_validate($stored), $stored);
        $read = json_decode($stored, true);
        self::assertSame('<LDL', html_entity_decode($read[0]['flag'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        self::assertSame('Target Not Detected', $read[0]['value']);
        self::assertNull($read[0]['unit']);
    }

    /** The whole request body goes through the same cleaning, as /remote/v2/results.php reads it. */
    public function testAResultsPushKeepsItsReadings(): void
    {
        $body = json_encode([
            'labId' => 333,
            'results' => [['sample_code' => 'VL1', 'analyzer_readings' => '[{"name":"Ct","value":"<Titer min"}]']],
        ]);

        $data = _sanitizeJson($body, true, true);

        $readings = $data['results'][0]['analyzer_readings'];
        self::assertTrue(json_validate($readings), $readings);
        self::assertSame('&lt;Titer min', json_decode($readings, true)[0]['value']);
    }

    /** Only the strings change: numbers, spacing and shape stay as sent. */
    public function testJsonKeepsEverythingButTheStrings(): void
    {
        $sent = '{"0":"<a", "x":{}, "l":[], "n":1.0, "big":9223372036854775809, "e":1E+3, "z":null, "u":"\\u00e9"}';

        self::assertSame(
            '{"0":"&lt;a", "x":{}, "l":[], "n":1.0, "big":9223372036854775809, "e":1E+3, "z":null, "u":"\\u00e9"}',
            InputSanitizer::clean($sent)
        );
    }

    /** @return iterable<string, array{string}> */
    public static function jsonThatWouldLoseText(): iterable
    {
        yield 'a reading clean() keeps only in part' => ['{"value":"<LDL (limit=20)","unit":"<TND"}'];
        yield 'keys that would become one' => ['{"<LDL":12,"&lt;LDL":34,"flag":"<LDL"}'];
        yield 'a tag-shaped key' => ['{"<svg/onload=alert(1)>":"<LDL"}'];
        yield 'a tag' => ['{"a":"<img src=x onerror=alert(1)>","b":"<LDL"}'];
        yield 'a script' => ['[{"v":"<script>alert(1)</script>"},"<LDL"]'];
        yield 'a quote breaking out' => ['{"a":"\\"><img src=x onerror=alert(1)>","b":"<TND"}'];
    }

    /**
     * A repair that would lose any text is not made, and neither is one of JSON
     * that holds markup: the value is stored as the purifier stores it, and the
     * save fails as it did, instead of keeping a reading with part of it gone.
     */
    #[DataProvider('jsonThatWouldLoseText')]
    public function testJsonIsNotRepairedWhenTextWouldBeLost(string $typed): void
    {
        $stored = InputSanitizer::clean($typed);

        self::assertSame(InputSanitizer::purifiedAsBefore($typed), $stored);
        self::assertStringNotContainsString('<', $stored);
        self::assertStringNotContainsString('>', $stored);
    }

    /** JSON the purifier left valid is stored as it stored it, so stored rows read the same. */
    public function testJsonThePurifierKeptIsStoredAsBefore(): void
    {
        $values = [
            '{"a":1,"b":"<x>"}', '[{"name":"HIV-1","value":"< 20"}]', '{ "spaced" : "x" }', '{"u":"\u00e9"}',
            // Escaped, so the purifier sees no "<" and leaves it valid: no repair.
            '{"v":"\u003cLDL"}',
        ];
        foreach ($values as $v) {
            self::assertSame(InputSanitizer::purifiedAsBefore($v), InputSanitizer::clean($v), $v);
        }
    }

    public function testATagShapedResultIsKept(): void
    {
        self::assertSame('&lt;LDL', InputSanitizer::clean('<LDL'));
        self::assertSame('Below &lt;LDL', InputSanitizer::clean('Below <LDL'));
    }

    /**
     * Passwords hashed before 2026-08-12 were hashed in the purifier's form. That
     * form must not change, or those users cannot sign in.
     */
    public function testThePasswordFormOfBeforeIsUnchanged(): void
    {
        self::assertSame('Abc', UsersService::sanitizedAsBefore('Abc<def12'));
        self::assertSame('Pass&amp;word1', UsersService::sanitizedAsBefore('Pass&word1'));
        self::assertSame('', UsersService::sanitizedAsBefore('<LDL'));
    }

    public function testRichTextKeepsItsFormattingAndNothingElse(): void
    {
        self::assertSame(
            '<p><b>Note</b> &lt;LDL <i>x</i> 10<sup>3</sup></p><ul><li>one</li></ul>',
            InputSanitizer::richText(
                '<p onclick="x()"><b>Note</b> &lt;LDL <i>x</i> 10<sup>3</sup></p><ul><li>one</li></ul>'
            )
        );
        self::assertSame('', InputSanitizer::richText('<script>alert(1)</script>'));
        self::assertSame('<p>a</p>', InputSanitizer::richText('<p>a<img src="/etc/passwd"></p>'));
        self::assertSame('', InputSanitizer::richText(['not', 'a', 'string']));
    }

    /** An editor emptied by the user posts "<p><br></p>": nothing to print. */
    public function testAnEmptiedEditorGivesNothing(): void
    {
        self::assertSame('', InputSanitizer::richText('<p><br></p>'));
        self::assertSame('', InputSanitizer::richText('<p>&nbsp;</p>'));
    }
}
