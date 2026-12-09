<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Reads a PHP expression printed by <?= … ?>, for the output-escaping scans.
 *
 * A scan that accepts an echo because it starts with an escaping helper is
 * fooled by `_jsStringEscape($a) . $raw`: the helper escapes $a and $raw is
 * printed as it is. An echo is only as safe as its whole expression, so the
 * scans accept a safe start only when the expression is one term: nothing
 * joined to it with `.`, and no `?:`, `??` or ternary that can print another
 * value instead.
 */
final class EchoExpression
{
    public static function isSingleTerm(string $expr): bool
    {
        $tokens = token_get_all('<?php ' . $expr . ';');
        $depth = 0;
        foreach ($tokens as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $type = is_array($token) ? $token[0] : null;
            $opens = in_array($text, ['(', '[', '{'], true)
                || $type === T_CURLY_OPEN || $type === T_DOLLAR_OPEN_CURLY_BRACES;
            if ($opens) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true)) {
                $depth--;
            } elseif ($depth === 0 && (in_array($text, ['.', '?', ':'], true) || $type === T_COALESCE)) {
                return false;
            }
        }
        return true;
    }
}
