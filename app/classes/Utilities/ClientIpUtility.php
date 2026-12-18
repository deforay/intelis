<?php

declare(strict_types=1);

namespace App\Utilities;

use Psr\Http\Message\ServerRequestInterface;

/**
 * The address of the client that sent a request.
 *
 * The connection's own address, REMOTE_ADDR, is the client unless the connection
 * comes from a trusted proxy. Only then is X-Forwarded-For read, from the right:
 * each proxy appends the address it was reached from, so the client is the last
 * entry that is not itself a trusted proxy. Entries to the left of it were
 * written by the client and could say anything.
 *
 * Every other header (Client-IP, X-Real-IP, CF-Connecting-IP, Forwarded) is
 * ignored. The address used to come from the first of those headers the client
 * sent, so anyone could write any address into the audit trail and the login
 * history.
 *
 * Trusted without setup: this machine (a local reverse proxy or tunnel) and
 * Cloudflare's published ranges. Any other proxy is listed in the config file,
 * $systemConfig['security']['trusted_proxies'].
 *
 * Private addresses are returned like any other: on a lab's own network every
 * user has one.
 */
final class ClientIpUtility
{
    /** This machine. A proxy here is part of the server. */
    public const array LOOPBACK = ['127.0.0.0/8', '::1/128'];

    /**
     * Cloudflare's published ranges, one per line, kept as data rather than code.
     * See the file's header for where they come from.
     */
    public const string CLOUDFLARE_FILE = 'sys/network/cloudflare-ranges.txt';

    /** @var list<string>|null */
    private static ?array $cloudflare = null;

    /** The first 12 bytes of an IPv4 address written as IPv6, ::ffff:a.b.c.d. */
    private const string MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /** A forwarded chain longer than this is read no further. */
    private const int MAX_HOPS = 20;

    /**
     * @param list<string>|string $configuredProxies IPs or CIDR ranges, as a list
     *        or comma-separated. Entries that are neither are ignored.
     */
    public static function fromRequest(ServerRequestInterface $request, array|string $configuredProxies = []): ?string
    {
        $remote = self::unmap(trim((string) ($request->getServerParams()['REMOTE_ADDR'] ?? '')));
        if (!self::isIp($remote)) {
            return null;
        }

        $trusted = [...self::LOOPBACK, ...self::cloudflare(), ...self::proxyList($configuredProxies)];
        if (!self::inAny($remote, $trusted)) {
            return $remote;
        }

        // Several X-Forwarded-For lines read as one list, in order.
        $chain = array_map(trim(...), explode(',', $request->getHeaderLine('X-Forwarded-For')));
        $hops = 0;
        $client = $remote;
        for ($i = count($chain) - 1; $i >= 0 && $hops < self::MAX_HOPS; $i--, $hops++) {
            $entry = self::unmap(self::stripPort($chain[$i]));
            if (!self::isIp($entry)) {
                // A broken entry ends the part of the chain that can be believed.
                break;
            }
            $client = $entry;
            if (!self::inAny($entry, $trusted)) {
                break;
            }
        }
        return $client;
    }

    /**
     * Cloudflare's ranges, read once per request. A missing or unreadable file
     * trusts none of them, so Cloudflare's own address is recorded.
     *
     * @return list<string>
     */
    public static function cloudflare(): array
    {
        if (self::$cloudflare === null) {
            $lines = @file(dirname(__DIR__, 3) . '/' . self::CLOUDFLARE_FILE, FILE_IGNORE_NEW_LINES) ?: [];
            $ranges = array_filter($lines, static fn (string $line): bool => !str_starts_with(ltrim($line), '#'));
            self::$cloudflare = self::proxyList(array_values($ranges));
        }
        return self::$cloudflare;
    }

    /**
     * @param list<string>|string $proxies
     * @return list<string>
     */
    public static function proxyList(array|string $proxies): array
    {
        if (is_string($proxies)) {
            $proxies = explode(',', $proxies);
        }
        $list = [];
        foreach ($proxies as $proxy) {
            $proxy = trim((string) $proxy);
            if ($proxy !== '' && self::parseRange($proxy) !== null) {
                $list[] = $proxy;
            }
        }
        return $list;
    }

    /** @param list<string> $ranges */
    public static function inAny(string $ip, array $ranges): bool
    {
        $address = @inet_pton(self::unmap($ip));
        if ($address === false) {
            return false;
        }
        foreach ($ranges as $range) {
            $parsed = self::parseRange($range);
            if ($parsed === null || strlen($parsed[0]) !== strlen($address)) {
                continue;
            }
            [$network, $bits] = $parsed;
            $bytes = intdiv($bits, 8);
            if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{string, int}|null the packed network and the prefix length */
    private static function parseRange(string $range): ?array
    {
        $parts = explode('/', $range, 2);
        $network = @inet_pton($parts[0]);
        if ($network === false) {
            return null;
        }
        $max = strlen($network) * 8;
        if (isset($parts[1]) && (!ctype_digit($parts[1]) || (int) $parts[1] > $max)) {
            return null;
        }
        $bits = isset($parts[1]) ? (int) $parts[1] : $max;
        // "::ffff:10.0.0.0/120" is "10.0.0.0/24": addresses are matched unmapped.
        if (strlen($network) === 16 && str_starts_with($network, self::MAPPED_PREFIX) && $bits >= 96) {
            return [substr($network, 12), $bits - 96];
        }
        return [$network, $bits];
    }

    /**
     * "::ffff:127.0.0.1", or "::ffff:7f00:1", as "127.0.0.1". A dual-stack server
     * can report an IPv4 connection this way, and it must still match IPv4 ranges.
     */
    private static function unmap(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, self::MAPPED_PREFIX)) {
            return (string) inet_ntop(substr($packed, 12));
        }
        return $ip;
    }

    private static function isIp(string $value): bool
    {
        return $value !== '' && filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    /** "203.0.113.7:51234" and "[2001:db8::1]:51234" as some proxies write them. */
    private static function stripPort(string $entry): string
    {
        if (preg_match('/^\[([^\]]+)\](?::\d+)?$/', $entry, $m) === 1) {
            return $m[1];
        }
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $entry, $m) === 1) {
            return $m[1];
        }
        return $entry;
    }
}
