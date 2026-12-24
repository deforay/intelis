<?php

declare(strict_types=1);

namespace App\Utilities;

use DateTimeImmutable;
use FilesystemIterator;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Where the request and response bodies of tracked API calls live, and how they
 * are cleared away.
 *
 * Bodies go in var/track-api/{requests,responses}/YYYY/MM/DD/<transaction>.json.zst.
 * They used to go straight into the two flat folders, and on an STS serving dozens
 * of labs those reached several million files each, with a directory index of
 * hundreds of megabytes that ext4 never shrinks. Everything that walked them --
 * housekeeping's find | sort, the permission passes -- kept the disk busy for hours.
 *
 * With one folder per day, nothing is ever large, and expiring old bodies is
 * deleting whole day folders by name without looking inside them. The old flat
 * folders are renamed aside in one step and deleted in the background at idle
 * priority; the database rows are what matter, and are kept for a year anyway.
 */
final class ApiTrackingStorageUtility
{
    public const KINDS = ['requests', 'responses'];

    /** Bodies are kept this long. The track_api_requests rows are kept for 365 days. */
    public const RETENTION_DAYS = 30;

    private const PURGE_MARKER = '.purge-';

    /** Files the repository keeps in an otherwise empty folder. */
    private const array PLACEHOLDERS = ['.gitkeep', '.hgkeep'];

    /** What a secret's value becomes in a kept body. */
    public const REDACTED = '[redacted]';

    /** A key whose value is a secret: a password, a secret, an API key, a passphrase, a login header or a login ID. */
    private const string SECRET_KEY = '/password|passwd|secret|passphrase|api[-_]?key|authorization|login[-_]?id/i';

    /** How a key that holds a token ends: api_token, api_token_previous, previousStsTokenHash. Not token_updated. */
    private const string TOKEN_KEY_END = 'token(?:[-_]?(?:previous|hash))?';

    /**
     * A body with every secret's value replaced, to be kept on disk.
     *
     * A mobile login sends the password in plain text and gets the user's API
     * token back, and the profile save sends a new password; the bodies of both
     * were kept for 30 days as they came. Any key naming a password, a secret,
     * an API key (x-api-key, apiKey), a passphrase, an authorization header or a
     * login ID (login_id, loginId), or ending in "token" (token, api_token,
     * new_token, authToken), with "previous" or "hash" after it or not
     * (api_token_previous), is replaced at any depth. A JSON string is decoded, cleaned and encoded again. JSON
     * that does not parse has the value of each secret key replaced where it
     * stands. In other text, the value of each key=value pair whose key names a
     * secret is replaced (userName=x&password=y). Text with no such pair is kept
     * as it is: nothing in it can be told apart as a secret.
     */
    public static function redactSecrets(mixed $body): mixed
    {
        if (is_string($body)) {
            // Most bodies (sync batches of several MB) hold no secret: skip the decode.
            if (!self::mayHoldASecret($body) && !(str_contains($body, '%') && self::mayHoldASecret(urldecode($body)))) {
                return $body;
            }
            // A byte-order mark makes JSON fail to parse. It is dropped from the kept copy.
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            $decoded = json_decode($body, true);
            if (is_array($decoded)) {
                return JsonUtility::encodeUtf8Json(self::redactSecrets($decoded));
            }
            // JSON that did not parse, such as a body cut off in transit, is read
            // as JSON. Only other text is read as key=value pairs.
            $start = ltrim($body)[0] ?? '';
            return $start === '{' || $start === '['
                ? self::redactJsonLikePairs($body)
                : self::redactFormPairs($body);
        }
        if (is_object($body)) {
            $body = json_decode((string) json_encode($body), true);
        }
        if (!is_array($body)) {
            return $body;
        }
        foreach ($body as $key => $value) {
            $secret = is_string($key) && self::isSecretKey($key);
            if ($secret && $value !== null && $value !== '') {
                $body[$key] = self::REDACTED;
            } elseif (is_array($value) || is_object($value)) {
                $body[$key] = self::redactSecrets($value);
            }
        }
        return $body;
    }

    private static function mayHoldASecret(string $text): bool
    {
        return preg_match(self::SECRET_KEY, $text) === 1
            || preg_match('/' . self::TOKEN_KEY_END . '["=]/i', $text) === 1;
    }

    private static function isSecretKey(string $key): bool
    {
        return preg_match(self::SECRET_KEY, $key) === 1 || preg_match('/' . self::TOKEN_KEY_END . '$/i', $key) === 1;
    }

    /**
     * A body that is not JSON, with the value of every key=value pair whose key
     * names a secret replaced. The rest is kept byte for byte: pairs are not
     * decoded and encoded again, so keys, order and repeats stay as they came,
     * and a body of any length is read whole. Text with no key=value pair is
     * left as it is.
     */
    private static function redactFormPairs(string $body): string
    {
        $pairs = explode('&', $body);
        foreach ($pairs as $i => $pair) {
            $equals = strpos($pair, '=');
            if ($equals === false || $equals === strlen($pair) - 1) {
                continue;
            }
            $key = substr($pair, 0, $equals);
            // A form key is short and has none of these. A sentence, a CSV row
            // or an analyzer segment that happens to hold "=" is not a pair.
            if ($equals > 128 || strpbrk($key, " \t\r\n:|\"{},;") !== false) {
                continue;
            }
            if (self::isSecretKey(urldecode($key))) {
                // The value ends at the pair's end, or at a line break.
                $rest = substr($pair, $equals + 1);
                $end = strcspn($rest, "\r\n");
                $pairs[$i] = $key . '=' . rawurlencode(self::REDACTED) . substr($rest, $end);
            }
        }
        return implode('&', $pairs);
    }

    /**
     * JSON that does not parse, such as a body cut off in transit, with the
     * value of every "key": value whose key names a secret replaced. A value is
     * a string, a number or a literal. A string cut off before its closing
     * quote runs to the end of the body. An array or object value is not
     * replaced. The repeats are possessive, so a long
     * value cannot exhaust the matcher. If matching still fails, the body is
     * not kept: keeping it as sent would keep its secrets.
     */
    private static function redactJsonLikePairs(string $body): string
    {
        $cleaned = preg_replace_callback(
            // s: an escape may take any character, a newline included. The value
            // ends at its closing quote, or at the end of a body cut off inside it.
            '/"([^"\\\\]{1,128})"(\s*+:\s*+)'
                . '("(?:[^"\\\\]++|\\\\.)*+(?:"|\\\\?+(?![\s\S]))|[-0-9.eE+]++|true|false|null)/s',
            fn(array $m): string => self::isSecretKey($m[1])
                ? '"' . $m[1] . '"' . $m[2] . '"' . self::REDACTED . '"'
                : $m[0],
            $body
        );
        return $cleaned ?? '[body not kept: it could not be checked for secrets]';
    }

    /**
     * The id a call is tracked under, safe to name its body files with.
     *
     * Endpoints track a call under the caller's X-Request-ID when it sends one,
     * and the id names the body files. An id with a slash or dots in it wrote
     * those files outside the tracking folder, so anything but letters, digits,
     * dashes and underscores gets a new id instead.
     */
    public static function safeTransactionId(mixed $transactionId): string
    {
        $id = is_scalar($transactionId) ? trim((string) $transactionId) : '';
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/', $id) === 1 ? $id : MiscUtility::generateULID();
    }

    public static function root(): string
    {
        return VAR_PATH . DIRECTORY_SEPARATOR . 'track-api';
    }

    public static function kindRoot(string $kind): string
    {
        return self::root() . DIRECTORY_SEPARATOR . $kind;
    }

    /** The day folder a call made at $requestedOn (Y-m-d H:i:s) keeps its bodies in. */
    public static function dayDirectory(string $kind, string $requestedOn): string
    {
        $date = preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $requestedOn, $m) === 1
            ? [$m[1], $m[2], $m[3]]
            : explode('-', date('Y-m-d'));

        return self::kindRoot($kind) . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $date);
    }

    /**
     * The day folder for $requestedOn, created if missing, writable by whoever owns
     * the kind folder.
     *
     * Root's cron (Smart Connect sync) and the web server both write bodies, and
     * whichever comes first after midnight makes the day's folders. Made by root,
     * they were root's with a umask-narrowed ACL mask, so every web call for the
     * rest of the day failed to write -- and lost its tracking row with it. Each
     * new level now takes its parent's owner, group, mode and ACL, as
     * moveAsideFlatFolder() does for the kind folder.
     */
    public static function ensureDayDirectory(string $kind, string $requestedOn): string
    {
        $dayDir = self::dayDirectory($kind, $requestedOn);
        if (is_dir($dayDir)) {
            return $dayDir;
        }

        $parent = self::kindRoot($kind);
        $relative = substr($dayDir, strlen($parent) + 1);
        foreach (explode(DIRECTORY_SEPARATOR, $relative) as $part) {
            $dir = $parent . DIRECTORY_SEPARATOR . $part;
            if (!is_dir($dir)) {
                $stat = @stat($parent);
                // Another writer may create it first; is_dir() below settles it.
                @mkdir($dir, $stat === false ? 0775 : $stat['mode'] & 0777);
                if ($stat !== false && is_dir($dir)) {
                    @chmod($dir, $stat['mode'] & 07777);
                    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                        @chown($dir, $stat['uid']);
                        @chgrp($dir, $stat['gid']);
                    }
                    self::copyAcl($parent, $dir);
                }
            }
            $parent = $dir;
        }

        return $dayDir;
    }

    /**
     * Where to look for a call's body: its day folder, then the flat folder that
     * calls recorded before the dated layout still point at.
     *
     * @return list<string>
     */
    public static function candidateDirectories(string $kind, ?string $requestedOn): array
    {
        $dirs = [];
        if (!empty($requestedOn)) {
            $dirs[] = self::dayDirectory($kind, $requestedOn);
        }
        $dirs[] = self::kindRoot($kind);
        return $dirs;
    }

    /** The oldest day (Y-m-d) whose bodies are still kept on $today; earlier days are purged. */
    public static function retentionCutoff(DateTimeImmutable $today, int $retentionDays = self::RETENTION_DAYS): string
    {
        return $today->setTime(0, 0)->modify("-{$retentionDays} days")->format('Y-m-d');
    }

    /**
     * Whether a call made at $requestedOn (Y-m-d H:i:s) is past the retention window,
     * so housekeeping has deleted its bodies while the row itself stays for a year.
     * A missing or unreadable date is not called expired: the viewer can still look.
     */
    public static function bodyExpired(?string $requestedOn, DateTimeImmutable $today): bool
    {
        if ($requestedOn === null || preg_match('/^\d{4}-\d{2}-\d{2}/', $requestedOn, $m) !== 1) {
            return false;
        }
        return $m[0] < self::retentionCutoff($today);
    }

    /**
     * Day folders older than the retention window, found from their names alone.
     *
     * @return list<string>
     */
    public static function expiredDayDirectories(string $kind, DateTimeImmutable $today, int $retentionDays): array
    {
        $cutoff = self::retentionCutoff($today, $retentionDays);
        $expired = [];

        foreach (self::numberedChildren(self::kindRoot($kind), 4) as $year) {
            foreach (self::numberedChildren($year, 2) as $month) {
                foreach (self::numberedChildren($month, 2) as $day) {
                    $date = basename($year) . '-' . basename($month) . '-' . basename($day);
                    if ($date < $cutoff) {
                        $expired[] = $day;
                    }
                }
            }
        }

        return $expired;
    }

    /** Remove month and year folders left empty once their days are gone. */
    public static function removeEmptyDateFolders(string $kind): void
    {
        foreach (self::numberedChildren(self::kindRoot($kind), 4) as $year) {
            foreach (self::numberedChildren($year, 2) as $month) {
                @rmdir($month); // only succeeds when empty
            }
            @rmdir($year);
        }
    }

    /**
     * Whether a kind folder still holds bodies in the old flat layout.
     *
     * Stops at the first file. The dated layout holds nothing but year folders at
     * this level, so this reads a handful of entries either way -- never the
     * millions a flat folder may hold.
     */
    public static function hasFlatFiles(string $kind): bool
    {
        $dir = self::kindRoot($kind);
        if (!is_dir($dir)) {
            return false;
        }

        try {
            foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->isFile() && !str_starts_with($entry->getFilename(), '.')) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Rename a flat kind folder aside and put an empty one with the same owner,
     * mode and ACL in its place. A rename is one metadata operation however many
     * files the folder holds, and the new folder starts with a small index again.
     *
     * @return string|null the renamed folder, to delete later; null if nothing moved
     */
    public static function moveAsideFlatFolder(string $kind, DateTimeImmutable $now): ?string
    {
        $dir = self::kindRoot($kind);
        $stat = @stat($dir);
        if ($stat === false) {
            return null;
        }

        $aside = $dir . self::PURGE_MARKER . $now->format('YmdHis');
        if (!@rename($dir, $aside)) {
            return null;
        }

        // A writer may already have recreated it in the moment between the two.
        if (!is_dir($dir)) {
            @mkdir($dir, $stat['mode'] & 0777);
        }
        @chmod($dir, $stat['mode'] & 07777);
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($dir, $stat['uid']);
            @chgrp($dir, $stat['gid']);
        }
        self::copyAcl($aside, $dir);

        // The placeholders the repository keeps in the folder go back into it: deleted
        // with the rest, they left every git checkout with a change it did not make,
        // and `git pull --rebase` (composer refresh) refuses to run on one.
        foreach (self::PLACEHOLDERS as $placeholder) {
            if (is_file($aside . DIRECTORY_SEPARATOR . $placeholder)) {
                @rename($aside . DIRECTORY_SEPARATOR . $placeholder, $dir . DIRECTORY_SEPARATOR . $placeholder);
            }
        }

        return $aside;
    }

    /**
     * Renamed-aside folders still waiting to be deleted, including any left by a
     * purge that was interrupted.
     *
     * @return list<string>
     */
    public static function pendingPurges(): array
    {
        $found = [];
        foreach (self::KINDS as $kind) {
            foreach (glob(self::kindRoot($kind) . self::PURGE_MARKER . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $found[] = $dir;
            }
        }
        return $found;
    }

    /**
     * Delete folders at idle I/O priority so the deletion never competes with the
     * application for the disk. Returns the folders that could not be removed.
     *
     * @param list<string> $dirs
     * @return list<string>
     */
    public static function deleteAtLowPriority(array $dirs): array
    {
        $failed = [];
        foreach ($dirs as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $command = ['rm', '-rf', '--', $dir];
            if (self::commandExists('nice')) {
                $command = ['nice', '-n', '19', ...$command];
            }
            if (self::commandExists('ionice')) {
                $command = ['ionice', '-c3', ...$command];
            }

            // Explicit cwd: the caller's may be inside a folder that was just renamed.
            $process = new Process($command, '/');
            $process->setTimeout(null);
            $process->run();

            if (is_dir($dir)) {
                $failed[] = $dir;
            }
        }
        return $failed;
    }

    /** @return list<string> subfolders whose names are exactly $digits digits, sorted */
    private static function numberedChildren(string $dir, int $digits): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $children = [];
        try {
            foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $entry) {
                if ($entry->isDir() && preg_match('/^\d{' . $digits . '}$/', $entry->getFilename()) === 1) {
                    $children[] = $entry->getPathname();
                }
            }
        } catch (Throwable) {
            return [];
        }
        sort($children);
        return $children;
    }

    private static function copyAcl(string $from, string $to): void
    {
        if (!self::commandExists('getfacl') || !self::commandExists('setfacl')) {
            return;
        }
        $process = Process::fromShellCommandline(
            'getfacl -p -- "$FROM" 2>/dev/null | setfacl --set-file=- -- "$TO" 2>/dev/null',
            '/'
        );
        $process->run(null, ['FROM' => $from, 'TO' => $to]);
    }

    private static function commandExists(string $name): bool
    {
        static $known = [];
        if (!array_key_exists($name, $known)) {
            $process = Process::fromShellCommandline('command -v "$NAME"', '/');
            $process->run(null, ['NAME' => $name]);
            $known[$name] = $process->isSuccessful();
        }
        return $known[$name];
    }
}
