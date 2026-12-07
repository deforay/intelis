<?php

declare(strict_types=1);

namespace App\Utilities;

use Throwable;

/**
 * Records the requests the stricter ACL rule (PageAccessRule) would treat
 * differently from what the AJAX and Referer headers let in today.
 *
 * One tab-separated line per request: time, verdict, page, referring page,
 * role id and which header let it in. No user names. A session writes each
 * line once, and the day's file stops growing at MAX_BYTES, so the log stays
 * small on a busy lab server. Housekeeping prunes var/logs as a whole.
 */
final class AclObservationLog
{
    public const MAX_BYTES = 1048576;
    private const MAX_SEEN_PER_SESSION = 300;

    /** Tests point this at a temporary folder. Null means var/logs. */
    public static ?string $directory = null;

    public static function file(?string $date = null): string
    {
        return (self::$directory ?? LOG_PATH) . '/acl-observations-' . ($date ?? date('Y-m-d')) . '.tsv';
    }

    /** Never throws: the log must not stop the request it describes. */
    public static function record(string $verdict, string $path, string $refererPath, int $roleId, string $via): void
    {
        try {
            $key = "$verdict|$path|$refererPath|$roleId|$via";
            $seen = $_SESSION['aclObserved'] ?? [];
            if (!is_array($seen) || isset($seen[$key]) || count($seen) >= self::MAX_SEEN_PER_SESSION) {
                return;
            }
            $seen[$key] = true;
            $_SESSION['aclObserved'] = $seen;

            $file = self::file();
            if (is_file($file) && (int) filesize($file) >= self::MAX_BYTES) {
                return;
            }
            $line = implode("\t", [
                date('Y-m-d H:i:s'),
                $verdict,
                self::clean($path),
                self::clean($refererPath),
                (string) $roleId,
                $via,
            ]) . "\n";
            @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Nothing to do: losing one line of this log is harmless
        }
    }

    private static function clean(string $value): string
    {
        return substr(str_replace(["\t", "\r", "\n"], ' ', $value), 0, 300);
    }
}
