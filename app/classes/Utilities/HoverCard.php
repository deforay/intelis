<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * The small card that ui-controls.js shows next to an element under the mouse
 * or with the keyboard focus.
 *
 * The card travels as JSON in a data-card attribute, and the script writes each
 * value as text. So pass values as the database has them, never escaped ones.
 */
final class HoverCard
{
    /**
     * A card from lines such as "Batch Code : B-12". The label goes left, the value right.
     *
     * @param array<int, string|null> $lines A line without a value is left out.
     * @return string The attributes with a leading space, or '' when there is nothing to show.
     */
    public static function lines(array $lines): string
    {
        $rows = [];
        foreach ($lines as $line) {
            $parts = array_map(self::text(...), explode(' : ', $line . ' ', 2));
            if (end($parts) !== '') {
                $rows[] = $parts;
            }
        }
        return self::attributes(['rows' => $rows]);
    }

    /**
     * A card with a table.
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, string|null>> $rows One array of cells per row.
     */
    public static function table(array $headers, array $rows): string
    {
        return self::attributes([
            'head' => array_map(self::text(...), $headers),
            'rows' => array_map(static fn(array $cells): array => array_map(self::text(...), $cells), $rows),
        ]);
    }

    private static function text(mixed $value): string
    {
        return trim((string) OutputEscapeUtility::plainText((string) $value));
    }

    private static function attributes(array $card): string
    {
        if ($card['rows'] === []) {
            return '';
        }
        $json = json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return ' tabindex="0" data-card="' . OutputEscapeUtility::html($json) . '"';
    }
}
