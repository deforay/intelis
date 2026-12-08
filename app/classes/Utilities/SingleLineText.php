<?php

namespace App\Utilities;

/**
 * Cleans a one-line value such as a role name or a person's name.
 *
 * Text copied from a web page, a spreadsheet or a chat message can carry
 * characters nobody sees: non-breaking spaces, tabs, line breaks, zero-width
 * spaces, a byte order mark, direction marks. Saved as they are, they make two
 * names that look the same compare as different, and break sign-in when they
 * are in a login ID.
 *
 * clean() turns every kind of space and line break into one plain space,
 * removes control and invisible formatting characters, and trims the ends.
 * Letters in any script, accents and punctuation are kept.
 *
 * Pages do the same as text is typed or pasted (main.js.php, inputs marked
 * data-clean="single-line"). The page matters: the request sanitizer deletes
 * a non-breaking space outright, which joins "Lab Manager" into
 * "LabManager" before this class sees it.
 */
final class SingleLineText
{
    public static function clean(?string $text): string
    {
        $s = (string) $text;
        if (!mb_check_encoding($s, 'UTF-8')) {
            $s = mb_scrub($s, 'UTF-8');
        }
        // Every space and line break first: tabs and newlines are also control
        // characters, and removing them would join the words on either side.
        $s = preg_replace('/[\p{Z}\t\n\r\x{000B}\x{000C}\x{0085}]+/u', ' ', $s) ?? $s;
        // Then control, invisible formatting (zero-width, BOM, direction marks),
        // private-use and unassigned characters.
        $s = preg_replace('/\p{C}+/u', '', $s) ?? $s;
        $s = preg_replace('/ {2,}/', ' ', $s) ?? $s;
        return trim($s);
    }
}
