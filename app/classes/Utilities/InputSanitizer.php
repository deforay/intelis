<?php

namespace App\Utilities;

use HTMLPurifier;
use HTMLPurifier_Config;

final class InputSanitizer
{
    /** The formatting the rich-text editor can produce, and nothing else. */
    private const RICH_TEXT_TAGS = 'p,br,b,strong,i,em,u,s,strike,sup,sub,ul,ol,li';

    /** @var array<string, HTMLPurifier> */
    private static array $purifiers = [];

    private static function purifier(string $allowed): HTMLPurifier
    {
        if (!isset(self::$purifiers[$allowed])) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set('Core.Encoding', 'UTF-8');
            $config->set('HTML.Allowed', $allowed);
            $config->set('Cache.DefinitionImpl', null);
            self::$purifiers[$allowed] = new HTMLPurifier($config);
        }

        return self::$purifiers[$allowed];
    }

    /**
     * A request value as it is stored, with no markup in it.
     *
     * HTML Purifier removes markup and writes <, > and & as entities. It also
     * deleted any "<" followed by a letter, as the start of a tag, and a "<" at
     * the end: a result typed as "<LDL" was saved empty, "Below <LDL" as
     * "Below " and "a<b" as "a".
     *
     * Each such "<" is now written as an entity before the purifier runs, so it
     * is kept. That result is used only when, with its entities read as a
     * browser reads them, it holds none of = > " ' or `: then it cannot be
     * markup that does anything. Otherwise the value is stored exactly as the
     * purifier alone stores it.
     */
    public static function clean(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $purified = self::purifier('')->purify($value);
        $json = self::cleanJson($value, $purified);
        if ($json !== null) {
            return $json;
        }
        $escaped = preg_replace('/<(?=\p{L}|$)/u', '&lt;', $value);
        if ($escaped === null || $escaped === $value) {
            return $purified;
        }
        $kept = self::purifier('')->purify($escaped);
        $read = html_entity_decode($kept, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/[=>"\'`]/', $read) === 1 ? $purified : $kept;
    }

    /**
     * Text from an analyzer or another program, with nothing deleted.
     *
     * A "<" that could start a tag gets a space after it, so "<LDL" becomes
     * "< LDL". A browser never reads "< " as a tag, not even when a page decodes
     * the text and shows it again. "< 20", "<20" and "A & B" stay as they are.
     *
     * Quotes stay too, so a page still escapes the text it prints. Not for a value
     * that finds a record, such as a sample ID: the space makes it another value.
     *
     * @template T
     * @param T $value a string, or an array whose strings are all handled
     * @return T
     */
    public static function withoutTags(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::withoutTags(...), $value);
        }
        if (!is_string($value)) {
            return $value;
        }
        return preg_replace('~(?:<|&(?:lt|#0*60|#x0*3c);?)(?=[a-z/!?]|&(?:#|sol|excl|quest))~i', '$0 ', $value) ?? $value;
    }

    /**
     * withoutTags() on a row about to be written. The ids in it, such as the
     * tester's, name a record and stay as they are.
     *
     * @param array<string, mixed> $row
     * @param list<string> $keep other columns that find a record
     * @return array<string, mixed>
     */
    public static function rowWithoutTags(array $row, array $keep = []): array
    {
        foreach ($row as $column => $value) {
            if (!in_array($column, $keep, true) && preg_match('/_(?:by|id)$/', $column) !== 1) {
                $row[$column] = self::withoutTags($value);
            }
        }
        return $row;
    }

    /**
     * A JSON object or list sent as one text value, with each string in it
     * cleaned on its own, when the purifier broke it.
     *
     * Analyzer readings reach the STS as JSON text, such as
     * [{"name":"HIV-1","value":"<LDL"}]. The purifier read "<LDL"} as the start
     * of a tag and deleted the rest of the value, and MySQL refused the cut
     * JSON. The lab sent the result again every few seconds, failing each time.
     *
     * Only the string values are rewritten. Numbers, keys, spacing and shape
     * stay exactly as sent. A value is rewritten only when clean() keeps all of
     * its text, as "<LDL" becomes "&lt;LDL", so nothing is lost and no markup is
     * kept. Null means no such repair: the value is not JSON the purifier
     * broke, or a key or value would change in a way that loses text. It is
     * then stored as the purifier alone stores it, as before.
     */
    private static function cleanJson(string $value, string $purified): ?string
    {
        $first = ltrim($value)[0] ?? '';
        if (($first !== '{' && $first !== '[') || json_validate($purified) || !json_validate($value)) {
            return null;
        }

        $refused = false;
        $repaired = preg_replace_callback(
            '/"(?:[^"\\\\]++|\\\\.)*+"/s',
            static function (array $match) use ($value, &$refused): string {
                [$literal, $offset] = $match[0];
                $text = json_decode($literal);
                $kept = is_string($text) ? self::clean($text) : '';
                if (!is_string($text) || $kept === $text) {
                    return $literal;
                }
                $isKey = preg_match('/\G\s*:/', $value, $unused, 0, $offset + strlen($literal)) === 1;
                $read = html_entity_decode($kept, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($isKey || $read !== $text) {
                    $refused = true;
                    return $literal;
                }
                return (string) json_encode($kept, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            },
            $value,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        );

        if ($refused || $repaired === null || !json_validate($repaired)) {
            return null;
        }
        return $repaired;
    }

    /**
     * HTML from a rich-text editor field, read from the raw request: its
     * paragraphs, line breaks, bold, italics, underline, strikethrough,
     * superscript, subscript and lists are kept, and every other tag and
     * attribute is removed. Text the user typed reaches here already escaped by
     * the editor, so none of it is lost. An editor left empty gives ''.
     */
    public static function richText(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $html = self::purifier(self::RICH_TEXT_TAGS)->purify($value);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim($text, " \t\n\r\0\x0B\u{00A0}") === '' ? '' : $html;
    }

    /**
     * HTML Purifier's output alone, as clean() returned it until 2026-11-30. Only
     * for checking a password hashed in that form. Nothing new is stored this way.
     */
    public static function purifiedAsBefore(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        return self::purifier('')->purify($value);
    }
}
