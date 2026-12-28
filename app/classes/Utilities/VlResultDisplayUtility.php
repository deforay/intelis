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

    /** How far a stored log may be from the one it is checked against, when rounding alone sets them apart. */
    private const float LOG_ROUNDING = 0.1;

    /** Whole results, in lower case, that say so beside the spellings of "Not Detected". */
    private const array BELOW_DETECTION = [
        'undetected', 'tnd', 'below detection level', 'below detection limit', 'bdl',
    ];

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
     * The log value to print with an HIV viral load result, or '' for none. Only
     * a result that holds a number has one: "1250", "< 40", "> 10000000",
     * "HIV-1 Detected 121 copies/mL". Words alone, such as "Target Not Detected",
     * have none, whatever is stored.
     *
     * The stored log prints when it agrees with the number: within 0.5 of a
     * count, at or below the limit of "< 40", at or above the limit of
     * "> 10000000". Otherwise it belongs to another result, and the log of the
     * count or of the lower limit prints. An upper limit then prints none.
     *
     * A number below 10 with no unit may itself be a log, so only the stored log
     * prints with it. No log above the highest one VlService accepts prints.
     */
    public static function log(mixed $result, mixed $storedLog): string
    {
        $number = self::number($result);
        if ($number === null || $number[1] <= 0) {
            return '';
        }
        $stored = trim((string) $storedLog);
        if (!is_numeric($stored) || (float) $stored <= 0 || (float) $stored > VlService::MAX_PLAUSIBLE_VL_LOG) {
            $stored = '';
        }
        [$sign, $copies, $hasUnit] = $number;
        $log = log10($copies);
        if (($copies < self::LOWEST_ROUNDED && !$hasUnit) || $log > VlService::MAX_PLAUSIBLE_VL_LOG) {
            return $stored;
        }
        $above = (float) $stored - $log;
        $agrees = $stored !== '' && match ($sign) {
            '<' => $above >= -0.5 && $above <= self::LOG_ROUNDING,
            '>' => $above >= -self::LOG_ROUNDING,
            default => abs($above) <= 0.5,
        };
        if ($agrees) {
            return $stored;
        }
        return $sign === '>' ? '' : number_format($log, 2, '.', '');
    }

    /**
     * Whether a result is below what the analyzer can measure: words such as
     * "Target Not Detected" or "Below Detection Level", a count under the lower
     * limit, or "< 400" with a limit of 400.
     *
     * A number below 10 may be a log, so it never counts as below the limit: "6.51"
     * can stand for 3,235,936 copies.
     */
    public static function isBelowDetection(mixed $result, mixed $lowerLimit): bool
    {
        $text = html_entity_decode((string) $result, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $words = strtolower((string) preg_replace('/\s+/', ' ', trim($text)));
        // "Not Detected", "Target Not Detected", "HIV-1 Not Detected", "HIV1 NotDetected"
        $notDetected = preg_match('/^(?:hiv[\s-]*1?\s*)?(?:target )?not ?detected$/', $words) === 1;
        if ($notDetected || in_array($words, self::BELOW_DETECTION, true)) {
            return true;
        }
        $number = self::number($result);
        if ($number === null || !is_numeric($lowerLimit) || $number[1] < self::LOWEST_ROUNDED) {
            return false;
        }
        return match ($number[0]) {
            '<' => $number[1] <= (float) $lowerLimit,
            '>' => false,
            default => $number[1] < (float) $lowerLimit,
        };
    }

    /**
     * The sign ("<", ">" or "") and the number of a viral load result, and
     * whether its unit follows. Null when it holds words alone. The number may follow the detection GeneXpert
     * reports, have commas between its thousands, as "100,000" or "1,00,000",
     * and end with its unit or with its log in brackets.
     *
     * @return array{string, float, bool}|null
     */
    private static function number(mixed $result): ?array
    {
        $text = trim(html_entity_decode((string) $result, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $found = preg_match(
            '/^(?:HIV[\s-]*1?\s*D[eé]tect(?:ed|é)\s*)?([<>]?)\s*'
                . '(-?\d{1,3}(?:,\d{2,3})*,\d{3}|-?\d+(?:\.\d+)?(?:E[+-]?\d+)?)'
                . '\s*((?:copies|cp|c)(?:\s*\/\s*mL)?)?\s*(?:\(\d+(?:\.\d+)?\))?$/iu',
            $text,
            $match
        );
        return $found === 1 ? [$match[1], (float) str_replace(',', '', $match[2]), ($match[3] ?? '') !== ''] : null;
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
