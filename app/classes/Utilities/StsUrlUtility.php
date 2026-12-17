<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Which STS a lab's metadata sync pulls from.
 */
final class StsUrlUtility
{
    /**
     * The configured STS, or during first setup the one the setup page names.
     *
     * The sync also runs from the web, which anyone can reach, and it took the
     * STS from the request. A request could point the lab at another server and
     * have the lab apply what that server sent as its settings, facilities and
     * users. The setup page still names the STS before it is saved, to list its
     * labs, so a named STS is used only while none is configured, and only if it
     * is an http or https URL.
     */
    public static function forMetadataSync(?string $configured, mixed $named): ?string
    {
        $configured = trim((string) $configured);
        if ($configured !== '') {
            return $configured;
        }
        $named = is_string($named) ? trim($named) : '';
        if ($named === '' || filter_var($named, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($named, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $named : null;
    }
}
