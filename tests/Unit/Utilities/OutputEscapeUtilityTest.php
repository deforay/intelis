<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\InputSanitizer;
use App\Utilities\OutputEscapeUtility;
use PHPUnit\Framework\TestCase;

/**
 * The escaping pages use to print a request value where it lands.
 */
final class OutputEscapeUtilityTest extends TestCase
{
    public function testAQuoteCannotCloseTheAttributeARequestValueIsPrintedIn(): void
    {
        $this->assertSame(
            '12&quot; onmouseover=&quot;alert(1)',
            OutputEscapeUtility::requestValue('12" onmouseover="alert(1)')
        );
        $this->assertSame('&#039;&gt;&lt;svg&gt;', OutputEscapeUtility::requestValue("'><svg>"));
    }

    public function testASanitizedRequestValueRendersAsBefore(): void
    {
        // The input sanitizer has already turned & into &amp;; encoding it again
        // would show "A&amp;B" where the page has always shown "A&B".
        $this->assertSame('A&amp;B', OutputEscapeUtility::requestValue('A&amp;B'));
        $this->assertSame('A&amp;B', OutputEscapeUtility::requestValue('A&B'));
        $range = '15-Sep-2026 to 16-Sep-2026';
        $this->assertSame($range, OutputEscapeUtility::requestValue($range));
    }

    public function testHtmlEncodesEveryAmpersand(): void
    {
        $this->assertSame('A&amp;amp;B &quot;x&quot;', OutputEscapeUtility::html('A&amp;B "x"'));
    }

    public function testMissingValuesPrintNothing(): void
    {
        $this->assertSame('', OutputEscapeUtility::requestValue(null));
        $this->assertSame('', OutputEscapeUtility::html(null));
        $this->assertSame('""', OutputEscapeUtility::js(null));
    }

    public function testAJavaScriptLiteralCannotEndTheScriptBlock(): void
    {
        $literal = OutputEscapeUtility::js('</script><script>alert(1)</script>');

        $this->assertStringNotContainsString('<', $literal);
        $this->assertSame('</script><script>alert(1)</script>', json_decode($literal));
        $this->assertSame('""', OutputEscapeUtility::js("\xB1\x31"));
    }

    public function testAnInlineHandlerArgumentStaysOneJavaScriptString(): void
    {
        $payload = "1');alert(1);//";
        $attribute = OutputEscapeUtility::jsInAttribute($payload);

        // What the browser hands the JS engine after decoding the attribute.
        $decoded = html_entity_decode($attribute, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertSame($payload, json_decode($decoded));
        $this->assertStringNotContainsString('"', $attribute);
        $this->assertStringNotContainsString("'", $attribute);
    }

    /**
     * Whatever a lab types, the API, an export or DHIS2 must get back exactly
     * that, after _sanitizeInput() has stored it.
     */
    public function testPlainTextGivesBackWhatWasTypedBeforeItWasStored(): void
    {
        foreach (['< 40', '>1.7E+08', 'a & b', '<LDL', 'Below <LDL', 'say "hi"'] as $typed) {
            $stored = InputSanitizer::clean($typed);
            $this->assertSame($typed, OutputEscapeUtility::plainText($stored), "stored as: $stored");
        }
    }

    public function testPlainTextLeavesTextThatWasNeverEncodedAlone(): void
    {
        foreach (['< 40', 'Target Not Detected', 'R&D', '&quot;quoted&quot;', '&nbsp;'] as $raw) {
            $this->assertSame($raw, OutputEscapeUtility::plainText($raw));
        }
        // One decode only: a stored "&amp;lt;" was a typed "&lt;" and stays that.
        $this->assertSame('&lt; &gt; &amp;', OutputEscapeUtility::plainText('&amp;lt; &amp;gt; &amp;amp;'));
        $this->assertNull(OutputEscapeUtility::plainText(null));
        $this->assertSame(40, OutputEscapeUtility::plainText(40));
    }

    public function testPlainTextDeepDecodesEveryStringInNestedRows(): void
    {
        $rows = [
            ['result' => '&lt; 40', 'count' => 3, 'empty' => null, 'tests' => [['result' => '&gt;1.7E+08']]],
        ];

        $this->assertSame(
            [['result' => '< 40', 'count' => 3, 'empty' => null, 'tests' => [['result' => '>1.7E+08']]]],
            OutputEscapeUtility::plainTextDeep($rows)
        );
    }

    /** Text printed inside a JS string the page opened: alert("<?= ... ?>"). */
    public function testJsStringEscapesEverythingThatCouldEndOrBendTheString(): void
    {
        $out = OutputEscapeUtility::jsString("it's \"x\" `y` \${z} C:\\results\n</script>&");
        foreach (["'", '"', '`', '$', "\n", '<', '>', '&'] as $raw) {
            $this->assertStringNotContainsString($raw, $out);
        }
        // The backslash of C:\results is doubled, so JS keeps it as a backslash.
        $this->assertStringContainsString('C:\\\\results', $out);
    }

    /** The string JS builds from the escaped text is exactly the value. */
    public function testJsStringDecodesBackToTheValue(): void
    {
        $value = "L'échantillon \"A\" `B` \${C} D:\\tmp\n</script>&";
        $decoded = json_decode('"' . OutputEscapeUtility::jsString($value) . '"');
        $this->assertSame($value, $decoded);
    }

    public function testJsStringPrintsWhatEchoWouldForScalars(): void
    {
        $this->assertSame('5', OutputEscapeUtility::jsString(5));
        $this->assertSame('', OutputEscapeUtility::jsString(null));
        $this->assertSame('1', OutputEscapeUtility::jsString(true));
        $this->assertSame('', OutputEscapeUtility::jsString(['an array']));
    }
}
