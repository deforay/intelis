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
        $escaped = preg_replace('/<(?=\p{L}|$)/u', '&lt;', $value);
        if ($escaped === null || $escaped === $value) {
            return $purified;
        }
        $kept = self::purifier('')->purify($escaped);
        $read = html_entity_decode($kept, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return preg_match('/[=>"\'`]/', $read) === 1 ? $purified : $kept;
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
