<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Escaping for values a page prints, by where they land.
 *
 * The global helpers _sanitizeOutput(), _escapeRequestValue() and _jsEscape()
 * are one-line wrappers over these, so pages keep calling the short names and
 * tests exercise the same code the pages run.
 */
final class OutputEscapeUtility
{
    /** HTML text or a quoted attribute; every & is encoded. */
    public static function html(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * HTML text or a quoted attribute, for a value from the request.
     *
     * _sanitizeInput() strips tags but leaves quotes, so its output can still close
     * an attribute. It does turn & into &amp;, and echoing that raw is what pages
     * have always done, so entities already present are kept rather than encoded a
     * second time: a value renders exactly as before, but cannot break out. (A
     * character produced by an entity is text to the HTML parser, never a quote or
     * tag delimiter.)
     *
     * Not for inline event handlers (onclick="...") or <script>: there the decoded
     * text becomes JS source, so use jsInAttribute() or js() instead.
     */
    public static function requestValue(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', false);
    }

    /**
     * Stored text as plain text, for anything that is not an HTML page: an API
     * answer, an export cell, a DHIS2 or FHIR value, a plain-text email.
     *
     * _sanitizeInput() stores < > & as &lt; &gt; &amp;, and nothing else, so a
     * lab's "< 40" is saved as "&lt; 40". This reverses exactly those three, once:
     * "&amp;lt;" (a typed "&lt;") comes back as "&lt;". Text saved before the
     * encoding started, or by a result import, holds none of them and passes
     * through unchanged. Other entities such as &quot; are left as they are.
     *
     * Never print the result into HTML: it is raw text again.
     */
    public static function plainText(mixed $value): mixed
    {
        if (!is_string($value) || !str_contains($value, '&')) {
            return $value;
        }
        return strtr($value, ['&lt;' => '<', '&gt;' => '>', '&amp;' => '&']);
    }

    /**
     * plainText() for every string in a row or a list of rows, at any depth.
     * Keys, numbers and nulls are left as they are.
     */
    public static function plainTextDeep(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::plainTextDeep(...), $value);
        }
        return self::plainText($value);
    }

    /**
     * A complete, quoted JS literal, safe inside <script> (no </script> breakout)
     * and, wrapped in html(), inside an inline handler. Do not add quotes around it.
     */
    public static function js(mixed $value): string
    {
        // json_encode returns false on invalid UTF-8 (e.g. attacker-supplied bytes);
        // fall back to an empty JS string so the output is always a valid literal.
        return json_encode(
            $value ?? '',
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
        ) ?: '""';
    }

    /**
     * The inside of a JS string, without quotes, for text printed into one that
     * the page already opened: alert("<?= ... ?>"), '<option>' + "<?= ... ?>".
     *
     * Safe in '...', "..." and `...` strings, and inside <script>: quotes,
     * backslashes, line breaks, < > & and a template literal's ` and $ are all
     * escaped, so the string the browser builds is exactly the value.
     */
    public static function jsString(mixed $value): string
    {
        $text = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';
        $json = json_encode(
            $text,
            JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
        ) ?: '""';
        // Written as '\\' . 'u0060' so no editor turns the escape back into the character.
        return str_replace(['`', '$'], ['\\' . 'u0060', '\\' . 'u0024'], substr($json, 1, -1));
    }

    /**
     * A complete, quoted JS literal for an inline handler: onclick="fn(<?= ... ?>)".
     *
     * The browser decodes the attribute before running the handler, so the literal
     * is HTML-escaped on top: its quotes survive the decode as quotes of one JS
     * string, never as the end of the attribute or of the string.
     */
    public static function jsInAttribute(mixed $value): string
    {
        return self::html(self::js($value));
    }
}
