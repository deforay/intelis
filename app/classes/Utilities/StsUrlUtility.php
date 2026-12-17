<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Which STS a lab syncs with.
 */
final class StsUrlUtility
{
    /**
     * The configured STS address as scheme, host and port, with https when it
     * names no scheme. Null when it names no host.
     *
     * The port was dropped, so an STS on its own port was reached on the
     * scheme's default one.
     */
    public static function base(mixed $configured): ?string
    {
        $url = is_string($configured) ? trim($configured) : '';
        if ($url === '') {
            return null;
        }
        if (!preg_match('~^(?:f|ht)tps?://~i', $url)) {
            $url = "https://$url";
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * The configured STS, or during first setup the one the setup page names.
     *
     * The sync also runs from the web, which anyone can reach, and it took the
     * STS from the request. A request could point the lab at another server and
     * have the lab apply what that server sent as its settings, facilities and
     * users. The setup page still names the STS before it is saved, to list its
     * labs, so a named STS is used only while none is configured, and only if it
     * is an http or https URL. A configured address that is not usable gives no
     * STS at all: it is not first setup.
     *
     * @param mixed $configured the address as configured, before base() reads it
     */
    public static function forMetadataSync(mixed $configured, mixed $named): ?string
    {
        if (is_string($configured) && trim($configured) !== '') {
            return self::base($configured);
        }
        $named = is_string($named) ? trim($named) : '';
        if ($named === '' || filter_var($named, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $scheme = strtolower((string) parse_url($named, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) ? $named : null;
    }
}
