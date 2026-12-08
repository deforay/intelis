<?php

namespace App\Utilities;

/**
 * How long a role name may be.
 *
 * A role name shows in lists, in dropdowns and under the user's name in the
 * navbar. A sentence-length name breaks those layouts, so names are capped. The
 * roles table column is wider; the cap is enforced by the role forms and their
 * save helpers. A role saved before the cap keeps its name until it is edited.
 */
final class RoleNameRule
{
    public const MAX_LENGTH = 40;

    public static function isTooLong(?string $name): bool
    {
        // Saved input holds & < > as entities; count the characters people typed.
        $typed = html_entity_decode(trim((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strlen($typed) > self::MAX_LENGTH;
    }

    /** The message shown when a name is over the limit. */
    public static function tooLongMessage(): string
    {
        return sprintf(
            _translate('A role name can be up to %d characters. Shorten it and save again.'),
            self::MAX_LENGTH
        );
    }

    /** The hint shown under the Role Name field. */
    public static function hint(): string
    {
        return sprintf(_translate('Up to %d characters.'), self::MAX_LENGTH);
    }
}
