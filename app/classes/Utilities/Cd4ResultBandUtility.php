<?php

namespace App\Utilities;

/**
 * Sorts a CD4 count into the three clinical bands: below 200, 200 to 499, and
 * 500 and above.
 *
 * A CD4 result is a count of cells per mm3, not positive or negative. The CD4
 * results chart used to show "Positive" for every count above zero, so nearly
 * every tested sample was "Positive" and the chart told a clinician nothing.
 *
 * cd4_result is free text. The SQL reads it as follows:
 *   - Spaces and thousands commas are removed first.
 *   - A number goes into its band. Unit text after the number is ignored, so
 *     "318c/µL", "436 c/ul" and "501 C/ml" (a common typo for c/µL) are counts.
 *   - "<N" is "below 200" only when N is 200 or less. "<300" could fall in
 *     either of two bands, so it counts as OTHER.
 *   - ">N" or ">=N" is "500 and above" only when N is above 499 (or 500 or more
 *     with ">="). Counts are whole cells, so ">499" means 500 or more.
 *   - A number followed by "%" is a CD4 percentage, not a count, so it counts
 *     as OTHER. So does a number followed by "-" or "." (a range or a typo).
 *   - Text with no leading number, such as "Invalid" or "No sample", counts as
 *     OTHER. The chart shows that count, so a lab can see results it does not
 *     band.
 */
final class Cd4ResultBandUtility
{
    public const string BELOW_200 = 'below200';
    public const string FROM_200_TO_499 = '200to499';
    public const string FROM_500 = '500plus';
    public const string OTHER = 'other';

    /** The bands in the order the chart shows them. */
    public const array BANDS = [self::BELOW_200, self::FROM_200_TO_499, self::FROM_500, self::OTHER];

    /**
     * SQL expression that gives the band of one row's cd4_result, or NULL when
     * the row has no result.
     *
     * @param string $alias the table alias cd4_result hangs off
     */
    public static function sqlBand(string $alias = 'sample'): string
    {
        if (preg_match('/^[A-Za-z_]\w*$/', $alias) !== 1) {
            throw new \InvalidArgumentException("Unsafe table alias: $alias");
        }

        $value = "REPLACE(REPLACE(TRIM({$alias}.cd4_result), ',', ''), ' ', '')";
        $number = "CAST(REGEXP_SUBSTR($value, '[0-9]+([.][0-9]+)?') AS DECIMAL(14,2))";
        // The number, then either nothing or unit text that does not start
        // with a digit, ".", "%" or "-", and has no "%" anywhere.
        $count = "[0-9]+([.][0-9]+)?([^0-9.%-][^%]*)?$";

        return "CASE
            WHEN NULLIF(TRIM({$alias}.cd4_result), '') IS NULL THEN NULL
            WHEN $value REGEXP '^$count' THEN
                CASE
                    WHEN $number < 200 THEN '" . self::BELOW_200 . "'
                    WHEN $number < 500 THEN '" . self::FROM_200_TO_499 . "'
                    ELSE '" . self::FROM_500 . "'
                END
            WHEN $value REGEXP '^<$count' AND $number <= 200 THEN '" . self::BELOW_200 . "'
            WHEN $value REGEXP '^>=$count' AND $number >= 500 THEN '" . self::FROM_500 . "'
            WHEN $value REGEXP '^>$count' AND $number >= 499 THEN '" . self::FROM_500 . "'
            ELSE '" . self::OTHER . "'
        END";
    }
}
