<?php

namespace App\Utilities;

/**
 * How a role's Access Type is shown to people.
 *
 * On an STS, a role is either a Testing Lab role, whose users sign in and work
 * as one lab (the Cloud LIS), or a Collection Site role, whose users send
 * requests and see results (the STS). The roles list, the users list and the
 * user forms all show that the same way, from here.
 */
final class AccessTypeUtility
{
    public const TESTING_LAB = 'testing-lab';
    public const COLLECTION_SITE = 'collection-site';

    /** The name people see for an Access Type: "Cloud LIS", "STS", or "" when unknown. */
    public static function systemName(?string $accessType): string
    {
        return match ($accessType) {
            self::TESTING_LAB => _translate('Cloud LIS'),
            self::COLLECTION_SITE => _translate('STS'),
            default => '',
        };
    }

    /**
     * What the Access Type gives a user, in one or two short sentences, or ""
     * when the Access Type is unknown. Plain text: escape it where it is printed.
     */
    public static function description(?string $accessType): string
    {
        return match ($accessType) {
            self::TESTING_LAB => _translate('For testing lab staff. Users sign in here and work as one testing lab.'),
            self::COLLECTION_SITE => _translate(
                'For collection site staff. Users add test requests and see results for the facilities mapped to them.'
            ),
            default => '',
        };
    }

    /**
     * What Cloud LIS access gives a superadmin (role 1), whose testing lab is
     * optional. Plain text: escape it where it is printed.
     */
    public static function superadminDescription(): string
    {
        return _translate(
            'Full access. With a testing lab, the user works as that lab.'
            . ' With no testing lab, the user works across all testing labs.'
        );
    }

    /** "Cloud LIS access" or "STS access", the heading for description(). */
    public static function accessName(?string $accessType): string
    {
        return match ($accessType) {
            self::TESTING_LAB => _translate('Cloud LIS access'),
            self::COLLECTION_SITE => _translate('STS access'),
            default => '',
        };
    }

    /** A small coloured label for a list row; "" when the Access Type is unknown. */
    public static function label(?string $accessType): string
    {
        $name = self::systemName($accessType);
        if ($name === '') {
            return '';
        }
        $class = $accessType === self::TESTING_LAB ? 'access-label-lis' : 'access-label-sts';
        return '<span class="access-label ' . $class . '">' . htmlspecialchars($name, ENT_QUOTES) . '</span>';
    }

    /** A status label: Active, or a muted Inactive. */
    public static function statusLabel(?string $status): string
    {
        $active = strtolower(trim((string) $status)) === 'active';
        return '<span class="status-label ' . ($active ? 'status-label-active' : 'status-label-inactive') . '">'
            . htmlspecialchars($active ? _translate('Active') : _translate('Inactive'), ENT_QUOTES) . '</span>';
    }

    /**
     * The value a list request asked to filter on: one of the two Access Types,
     * or null for all. Anything else is read as all.
     */
    public static function requested(mixed $value): ?string
    {
        return in_array($value, [self::TESTING_LAB, self::COLLECTION_SITE], true) ? $value : null;
    }

    /**
     * Whether any role gives Cloud LIS access to ordinary users: a Testing Lab
     * role other than Admin and API User, active or not. Admin and API User
     * ship as Testing Lab on every install, so they alone do not mean the
     * Cloud LIS is in use. Until one does, the lists leave out the Cloud LIS
     * filter, so an STS that does not use it is not asked about it.
     */
    public static function hasCloudLisRoles(\App\Services\DatabaseService $db): bool
    {
        $row = $db->rawQueryOne(
            "SELECT 1 AS found FROM roles
                WHERE access_type = ? AND role_id <> 1
                AND UPPER(TRIM(IFNULL(role_code, ''))) <> 'API'
                LIMIT 1",
            [self::TESTING_LAB]
        );
        return !empty($row);
    }

    /**
     * The filter chips above the roles and users lists: All / Cloud LIS / STS
     * (only when $withAccess: on an STS that has Cloud LIS roles), then
     * All / Active / Inactive.
     * Each group is one choice. All and Active start pressed. /assets/js/list-chips.js reads and toggles them.
     */
    public static function filterChipsMarkup(string $id, bool $withAccess): string
    {
        $chip = static fn(string $group, string $value, string $text, bool $pressed): string =>
            '<button type="button" class="list-chip" data-group="' . $group . '" data-value="' . $value . '"'
            . ' aria-pressed="' . ($pressed ? 'true' : 'false') . '">'
            . htmlspecialchars($text, ENT_QUOTES) . '</button>';

        $html = '<div class="list-chips" id="' . htmlspecialchars($id, ENT_QUOTES) . '">'
            . '<span class="list-chips-label">' . htmlspecialchars(_translate('Show'), ENT_QUOTES) . '</span>';
        if ($withAccess) {
            $html .= '<div class="list-chip-group" role="group"'
                . ' aria-label="' . htmlspecialchars(_translate('Access'), ENT_QUOTES) . '">'
                . $chip('access', '', _translate('All'), true)
                . $chip('access', self::TESTING_LAB, _translate('Cloud LIS'), false)
                . $chip('access', self::COLLECTION_SITE, _translate('STS'), false)
                . '</div>';
        }
        $html .= '<div class="list-chip-group" role="group"'
            . ' aria-label="' . htmlspecialchars(_translate('Status'), ENT_QUOTES) . '">'
            . $chip('status', '', _translate('All'), false)
            . $chip('status', 'active', _translate('Active'), true)
            . $chip('status', 'inactive', _translate('Inactive'), false)
            . '</div>';
        return $html . '</div>';
    }
}
