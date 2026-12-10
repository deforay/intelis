<?php

namespace App\Utilities;

/**
 * Formats a viral load result in copies/mL for people to read.
 *
 * Copies/mL is a concentration that an analyzer estimates from a standard
 * curve, so it can arrive with a fraction. The Roche cobas 5800, for example,
 * sends "286" with the unit "10*-1.{copies}/mL", which the LIS stores as 28.6.
 * A fraction of a copy has no clinical meaning, and an assay's precision does
 * not support one, so every display shows the result as a whole number.
 *
 * Only the display changes. The stored result, the log value and the
 * suppression checks keep the value the instrument reported.
 *
 * The rules:
 *   - A plain number is rounded half away from zero and printed without an
 *     exponent or a thousands separator: "28.6" becomes "29", "1.23E+04"
 *     becomes "12300".
 *   - Anything else is returned as it is. That covers text ("Target Not
 *     Detected"), bounds with an operator ("< 20", "> 10000000") and results
 *     that still carry a unit ("1.46 Log", "286 10*-1.{copies}/mL"). A unit in
 *     the text means the result was never converted to copies, so a number in
 *     it may be a log, which must never be rounded.
 *   - Nothing is decoded or escaped. A stored "&lt; 40" comes back as
 *     "&lt; 40", so the helper can replace the stored value wherever a page
 *     printed it, and each page keeps the encoding it had.
 */
final class VlResultDisplayUtility
{
    public static function copies(mixed $result): string
    {
        if ($result === null) {
            return '';
        }

        $text = trim((string) $result);

        if (!is_numeric($text) || !is_finite((float) $text)) {
            return (string) $result;
        }

        return number_format(round((float) $text), 0, '.', '');
    }
}
