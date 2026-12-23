<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * A list can show its rows first and its total later: counting a large list takes
 * seconds, and its rows do not.
 *
 * The table asks for its page with "countLater". The answer then says in a header that
 * the total is still to come, and the table sends the same request again with
 * "countOnly", which counts and reads no rows. See "The total comes later" in
 * public/assets/js/main.js.php.
 */
final class ListTotal
{
    public const string HEADER = 'X-List-Total';

    private static bool $pending = false;

    public static function comesLater(): bool
    {
        return isset($_POST['countLater']) && !self::only();
    }

    public static function only(): bool
    {
        return isset($_POST['countOnly']);
    }

    /** After a print the list is shorter, so the total kept from before does not count. */
    public static function again(): bool
    {
        return isset($_POST['countAgain']);
    }

    /** Whether this answer left without its total. */
    public static function pending(): bool
    {
        return self::$pending;
    }

    /** Tells the table that this answer has no total. */
    public static function announce(): void
    {
        self::$pending = true;
        if (!headers_sent()) {
            header(self::HEADER . ': later');
        }
    }
}
