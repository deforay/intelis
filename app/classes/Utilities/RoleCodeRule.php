<?php

namespace App\Utilities;

use Normalizer;

/**
 * The code a new role is saved with.
 *
 * People typed numbers such as "123" as role codes. A code is now made from
 * the role name, with long words shortened: "TB Monitoring" becomes TB-MON.
 * It holds only A-Z, 0-9
 * and hyphens, and has at least one letter. A code another role has
 * already taken gets -2, -3 and so on. Roles saved before this rule keep their
 * codes, underscores included.
 *
 * API and AD are always treated as taken. The app gives a role whose code is
 * API the rules of an API user, so a role named "Api" must not get that code.
 *
 * The Add Role page fills the code in with the same rule as the user types
 * (add-role.php); the save helper applies it again, since a request can skip
 * the form.
 */
final class RoleCodeRule
{
    public const MAX_LENGTH = 30;

    /** Codes the app gives a meaning to. A new role never gets one of these. */
    public const RESERVED = ['API', 'AD'];

    /** Turns any text into code form: LAB-MANAGER. Can return ''. */
    public static function normalize(?string $text, bool $capped = true): string
    {
        // Invisible characters go first, so a zero-width space inside a word
        // does not split it in two.
        $text = SingleLineText::clean(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // "Infirmière" -> "Infirmiere": split off the accents, then drop them.
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $text;
        }
        $code = self::words($text);
        return $capped ? trim(substr($code, 0, self::MAX_LENGTH), '-') : $code;
    }

    /** The text in code form, not yet cut to MAX_LENGTH. */
    private static function words(string $text): string
    {
        $code = preg_replace('/[^A-Z0-9]+/', '-', strtoupper($text)) ?? '';
        return trim($code, '-');
    }

    /**
     * The code made from a role name: words of up to four letters stay whole,
     * longer words keep their first three. "TB Monitoring" -> TB-MON,
     * "Lab Manager" -> LAB-MAN. A word with a digit (COVID19) stays whole.
     */
    public static function fromName(?string $name): string
    {
        $words = array_map(
            static fn(string $w): string => (strlen($w) > 4 && ctype_alpha($w)) ? substr($w, 0, 3) : $w,
            // Shortened before the length cap, so a long name keeps its last words.
            array_filter(explode('-', self::normalize($name, false)), 'strlen')
        );
        return trim(substr(implode('-', $words), 0, self::MAX_LENGTH), '-');
    }

    /** Whether a code is usable as it is: it has at least one letter. */
    public static function hasLetter(string $code): bool
    {
        return preg_match('/[A-Z]/', $code) === 1;
    }

    /**
     * The code to save for a new role.
     *
     * Uses the typed code when it has a letter (in code form, not shortened),
     * otherwise one made from the name, otherwise ROLE. Then makes it unique.
     *
     * @param string[] $taken codes other roles already have
     */
    public static function forNewRole(?string $typedCode, ?string $roleName, array $taken): string
    {
        $code = self::normalize($typedCode);
        if (!self::hasLetter($code)) {
            $code = self::fromName($roleName);
        }
        if (!self::hasLetter($code)) {
            $code = 'ROLE';
        }
        return self::unique($code, $taken);
    }

    /**
     * Adds -2, -3... until the code is not taken. Case is ignored.
     *
     * @param string[] $taken
     */
    public static function unique(string $code, array $taken): string
    {
        $used = [];
        foreach (array_merge($taken, self::RESERVED) as $t) {
            $used[strtoupper(trim((string) $t))] = true;
        }
        if (!isset($used[$code])) {
            return $code;
        }
        for ($n = 2;; $n++) {
            $suffix = '-' . $n;
            $candidate = rtrim(substr($code, 0, self::MAX_LENGTH - strlen($suffix)), '-') . $suffix;
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }
    }
}
