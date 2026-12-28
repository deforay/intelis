<?php

declare(strict_types=1);

namespace App\Utilities;

use DateTimeInterface;

/**
 * How often the scheduled tasks run. A production system runs them every minute.
 * A training or test copy ($systemConfig['production'] = false) runs them every
 * five minutes, half a minute late, so it leaves a shared server to the
 * production system.
 */
final class SchedulerPace
{
    /** Every task that runs less often than each minute has a time on this step. */
    public const int MINUTES = 5;
    public const int START_AT_SECOND = 30;

    /** Only the exact value false slows a system down. A missing setting is production. */
    public static function isProduction(array $systemConfig): bool
    {
        return ($systemConfig['production'] ?? true) !== false;
    }

    /**
     * Seconds to wait before this run, or null to leave the run out. Only the run
     * that cron starts is slowed, not a list of the tasks or a task run by hand.
     *
     * @param list<string> $arguments the command line of the scheduler, without its name
     */
    public static function secondsToWait(bool $production, array $arguments, DateTimeInterface $now): ?int
    {
        if ($production || $arguments !== ['schedule:run']) {
            return 0;
        }
        if ((int) $now->format('i') % self::MINUTES !== 0) {
            return null;
        }

        // Never past the minute: the scheduler reads the time again after the wait.
        return max(0, self::START_AT_SECOND - (int) $now->format('s'));
    }
}
