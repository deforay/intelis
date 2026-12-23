<?php

namespace App\Utilities;

use App\Services\VlService;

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

    /** The texts that say no virus was found, as the analyzers and VlService's list word them. */
    private const string NOT_DETECTED = '/not\s*detected|^(?:tnd|bdl|negat(?:ive)?)$'
        . '|^below detection (?:limit|level)$|titer min/i';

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

    /**
     * The log value to print with an HIV viral load result: the stored one, or
     * else the log of the number the result holds. A result below a limit, such
     * as "< 40", has the log of the limit. The number may follow the words
     * "HIV-1 Detected", as GeneXpert reports it. With neither, it is ''.
     *
     * A stored log more than 0.5 from the result's own log belongs to another
     * result, so the result's own prints. A plain number below 10 may itself be
     * a log, so it has none. No log above the highest one VlService accepts prints.
     *
     * A result that found no virus has no log, whatever is stored. A result above
     * a limit, such as "> 10000000", prints no stored log below that limit's log.
     */
    public static function log(mixed $result, mixed $storedLog): string
    {
        $stored = trim((string) $storedLog);
        if (!is_numeric($stored) || (float) $stored <= 0 || (float) $stored > VlService::MAX_PLAUSIBLE_VL_LOG) {
            $stored = '';
        }
        $text = trim(html_entity_decode((string) $result, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (preg_match(self::NOT_DETECTED, $text) === 1 || (is_numeric($text) && (float) $text <= 0)) {
            return '';
        }
        // GeneXpert puts the detection before the number.
        $text = (string) preg_replace('/^HIV[\s-]*1?\s*Detected\s*/i', '', $text);
        if (preg_match('/^>\s*(\d+(?:\.\d+)?(?:E[+-]?\d+)?)$/i', $text, $limit) === 1) {
            // A log stored with one decimal can be a little below the limit's own.
            $isBelow = (float) $limit[1] >= self::LOWEST_ROUNDED && (float) $stored < log10((float) $limit[1]) - 0.1;
            return $isBelow ? '' : $stored;
        }
        if (preg_match('/^<?\s*(\d+(?:\.\d+)?(?:E[+-]?\d+)?)$/i', $text, $number) !== 1) {
            return $stored;
        }
        $copies = (float) $number[1];
        $log = $copies >= self::LOWEST_ROUNDED ? log10($copies) : null;
        if ($log === null || $log > VlService::MAX_PLAUSIBLE_VL_LOG) {
            return $stored;
        }
        return $stored !== '' && abs((float) $stored - $log) <= 0.5 ? $stored : number_format($log, 2, '.', '');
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
