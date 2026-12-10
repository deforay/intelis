<?php

namespace App\Utilities;

/**
 * Formats a viral load result for people to read: HIV in copies/mL, hepatitis
 * B and C in IU/mL.
 *
 * Both units are concentrations that an analyzer estimates from a standard
 * curve, so a result can arrive with a fraction. The Roche cobas 5800, for
 * example, sends "286" with the unit "10*-1.{copies}/mL", which the LIS stores
 * as 28.6. A fraction of a copy or of an IU has no clinical meaning, and an
 * assay's precision does not support one, so every display shows the result
 * as a whole number.
 *
 * Only the display changes. The stored result, the log value and the
 * suppression checks keep the value the instrument reported.
 *
 * The rules:
 *   - A plain number is rounded half away from zero and printed without an
 *     exponent or a thousands separator: "28.6" becomes "29", "1.23E+04"
 *     becomes "12300".
 *   - A number below 10 with a fraction is returned as it is. Some result-file
 *     imports store the log value when the file has no copies figure, so
 *     "6.51" can be a log of 3,235,936 copies. Rounded, it would read as 7
 *     copies. No assay quantifies below 10 copies or 10 IU per mL, and no log
 *     reaches 10, so a value that could be a log is never rounded.
 *   - Anything else is returned as it is. That covers text ("Target Not
 *     Detected"), bounds with an operator ("< 20", "> 10000000") and results
 *     that still carry a unit ("1.46 Log", "286 10*-1.{copies}/mL"). A unit in
 *     the text means the result was never converted, so a number in it may be
 *     a log.
 *   - Nothing is decoded or escaped. A stored "&lt; 40" comes back as
 *     "&lt; 40", so the helper can replace the stored value wherever a page
 *     printed it, and each page keeps the encoding it had.
 */
final class VlResultDisplayUtility
{
    /** No log value reaches this, and no assay quantifies below it. */
    private const float LOWEST_ROUNDED = 10.0;

    /** An HIV viral load result in copies/mL. */
    public static function copies(mixed $result): string
    {
        return self::wholeNumber($result);
    }

    /** A hepatitis B or C viral load result in IU/mL. */
    public static function iuPerMl(mixed $result): string
    {
        return self::wholeNumber($result);
    }

    private static function wholeNumber(mixed $result): string
    {
        if ($result === null) {
            return '';
        }

        $text = trim((string) $result);

        if (!is_numeric($text) || !is_finite((float) $text)) {
            return (string) $result;
        }

        $value = (float) $text;
        if (abs($value) < self::LOWEST_ROUNDED && $value !== floor($value)) {
            return (string) $result;
        }

        return number_format(round($value), 0, '.', '');
    }
}
