<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Whether the scheduler is still running, read from the files it leaves in var/.
 *
 * sys/cron/ScheduledTasks.php touches var/.cron_heartbeat on every run, once a
 * minute. When the scheduler stops, sync with the central server, sample code
 * generation, backups and the health checks all stop with it, and nothing says
 * so: bin/health.php is itself one of the scheduled tasks. So whatever reads this
 * must not run from the scheduler. The footer reads it on each page.
 *
 * An upgrade pauses the scheduler on purpose with var/cron-paused (see cron.sh),
 * and cron.sh ignores a marker older than 30 minutes. A pause it would still
 * honour is not a fault.
 */
final class SchedulerHeartbeat
{
    public const string HEARTBEAT_FILE = '.cron_heartbeat';
    public const string PAUSE_FILE = 'cron-paused';
    /** The scheduler runs every minute. Fifteen missed runs is not a slow run. */
    public const int STALE_AFTER_MINUTES = 15;
    /** cron.sh MAX_PAUSE_MINUTES. */
    public const int MAX_PAUSE_MINUTES = 30;

    /**
     * Minutes since the scheduler last ran when that is too long, -1 when it has
     * never run, and null when all is well (recent, or paused by an upgrade).
     */
    public static function staleMinutes(string $varPath, ?int $now = null): ?int
    {
        $now ??= time();

        if (self::isPaused($varPath, $now)) {
            return null;
        }

        $lastRun = @filemtime($varPath . DIRECTORY_SEPARATOR . self::HEARTBEAT_FILE);
        if ($lastRun === false) {
            return -1;
        }

        $minutes = intdiv(max(0, $now - $lastRun), 60);

        return $minutes >= self::STALE_AFTER_MINUTES ? $minutes : null;
    }

    /** Whether an upgrade holds the scheduled tasks back, by the same rule as cron.sh. */
    public static function isPaused(string $varPath, ?int $now = null): bool
    {
        clearstatcache(true, $varPath . DIRECTORY_SEPARATOR . self::PAUSE_FILE);
        $paused = @filemtime($varPath . DIRECTORY_SEPARATOR . self::PAUSE_FILE);

        return $paused !== false && ($now ?? time()) - $paused < self::MAX_PAUSE_MINUTES * 60;
    }
}
