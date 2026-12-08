<?php

namespace App\Utilities;

use Normalizer;

/**
 * The code a new role is saved with.
 *
 * People typed numbers such as "123" as role codes. A code is now made from
 * the role name: "Lab Manager" becomes LAB_MANAGER. It holds only A-Z, 0-9
 * and underscores, and has at least one letter. A code another role has
 * already taken gets _2, _3 and so on.
 *
 * API and AD are always treated as taken. The app gives a role whose code is
 * API the rules of an API user, so a role named "Api" must not get that code.
 *
 * The Add Role page fills the code in with the same rule as the user types
 * (addRole.php); the save helper applies it again, since a request can skip
 * the form.
 */
final class RoleCodeRule
{
    public const MAX_LENGTH = 30;

    /** Codes the app gives a meaning to. A new role never gets one of these. */
    public const RESERVED = ['API', 'AD'];

    /** Turns any text into code form: LAB_MANAGER. Can return ''. */
    public static function normalize(?string $text): string
    {
        $text = html_entity_decode(trim((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // "Infirmière" -> "Infirmiere": split off the accents, then drop them.
        $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
        if ($decomposed !== false) {
            $text = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $text;
        }
        $code = preg_replace('/[^A-Z0-9]+/', '_', strtoupper($text)) ?? '';
        $code = trim(substr(trim($code, '_'), 0, self::MAX_LENGTH), '_');
        return $code;
    }

    /** Whether a code is usable as it is: it has at least one letter. */
    public static function hasLetter(string $code): bool
    {
        return preg_match('/[A-Z]/', $code) === 1;
    }

    /**
     * The code to save for a new role.
     *
     * Uses the typed code when it has a letter, otherwise one made from the
     * name, otherwise ROLE. Then makes it unique.
     *
     * @param string[] $taken codes other roles already have
     */
    public static function forNewRole(?string $typedCode, ?string $roleName, array $taken): string
    {
        $code = self::normalize($typedCode);
        if (!self::hasLetter($code)) {
            $code = self::normalize($roleName);
        }
        if (!self::hasLetter($code)) {
            $code = 'ROLE';
        }
        return self::unique($code, $taken);
    }

    /**
     * Adds _2, _3... until the code is not taken. Case is ignored.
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
            $suffix = '_' . $n;
            $candidate = rtrim(substr($code, 0, self::MAX_LENGTH - strlen($suffix)), '_') . $suffix;
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }
    }
}
