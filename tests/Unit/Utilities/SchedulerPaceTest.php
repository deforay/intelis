<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\SchedulerHeartbeat;
use App\Utilities\SchedulerPace;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchedulerPaceTest extends TestCase
{
    /** @return array<string, array{bool, list<string>, string, ?int}> */
    public static function runs(): array
    {
        return [
            'production runs every minute' => [true, ['schedule:run'], '10:03:01', 0],
            'production does not wait' => [true, ['schedule:run'], '10:05:01', 0],
            'a copy leaves a minute out' => [false, ['schedule:run'], '10:03:01', null],
            'a copy runs on the fifth minute' => [false, ['schedule:run'], '10:05:01', 29],
            'a copy runs on the hour' => [false, ['schedule:run'], '10:00:00', 30],
            'a late start does not wait into the next minute' => [false, ['schedule:run'], '10:05:58', 0],
            'tasks listed by hand' => [false, ['schedule:list'], '10:03:01', 0],
            'one task run by hand' => [false, ['schedule:run', '-t', '2'], '10:03:01', 0],
            'all tasks run by hand' => [false, ['schedule:run', '--force'], '10:03:01', 0],
        ];
    }

    #[DataProvider('runs')]
    public function testWhenAScheduledRunStarts(
        bool $production,
        array $arguments,
        string $time,
        ?int $wait
    ): void {
        self::assertSame(
            $wait,
            SchedulerPace::secondsToWait($production, $arguments, new DateTimeImmutable("2026-12-28 $time"))
        );
    }

    public function testOnlyTheValueFalseSlowsASystemDown(): void
    {
        self::assertFalse(SchedulerPace::isProduction(['production' => false]));
        self::assertTrue(SchedulerPace::isProduction([]));
        foreach ([true, null, '', 0] as $value) {
            self::assertTrue(SchedulerPace::isProduction(['production' => $value]));
        }
    }

    /** The rule must come before the first task, and an upgrade may start during the wait. */
    public function testTheTaskFileFollowsThePace(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/sys/cron/ScheduledTasks.php');
        self::assertMatchesRegularExpression(
            '/\$wait = SchedulerPace::secondsToWait\(\s*SchedulerPace::isProduction\(SYSTEM_CONFIG\),'
            . '.*?if \(\$wait === null\) \{\s*return \$schedule;'
            . '.*?sleep\(\$wait\);.*?isPaused\(VAR_PATH\)\) \{\s*return \$schedule;.*?\$task\(/s',
            $source
        );
    }

    public function testAnUpgradePausesTheTasksForHalfAnHour(): void
    {
        $var = sys_get_temp_dir() . '/scheduler-pace-' . bin2hex(random_bytes(6));
        mkdir($var);
        try {
            self::assertFalse(SchedulerHeartbeat::isPaused($var));
            touch($var . '/' . SchedulerHeartbeat::PAUSE_FILE, 1000000);
            self::assertTrue(SchedulerHeartbeat::isPaused($var, 1000000 + 29 * 60));
            self::assertFalse(SchedulerHeartbeat::isPaused($var, 1000000 + 30 * 60));
        } finally {
            @unlink($var . '/' . SchedulerHeartbeat::PAUSE_FILE);
            rmdir($var);
        }
    }

    /** A task at any other minute never runs on a training copy. */
    public function testEveryTaskWithATimeRunsOnAMinuteThatACopyKeeps(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/sys/cron/ScheduledTasks.php');
        self::assertGreaterThan(5, preg_match_all("/->cron\('(\S+) /", $source, $minutes));
        self::assertCount(substr_count($source, '->cron('), $minutes[1], 'a time that this test cannot read');
        foreach ($minutes[1] as $minute) {
            $step = str_starts_with($minute, '*/') ? substr($minute, 2) : $minute;
            self::assertTrue(ctype_digit($step), "minute $minute");
            self::assertSame(0, (int) $step % SchedulerPace::MINUTES, "minute $minute");
        }

        preg_match_all('/->((?:every|hourly|daily|weekly|monthly|at|on)\w*)\(/', $source, $named);
        self::assertSame(
            [],
            array_diff($named[1], ['everyMinute', 'everyFiveMinutes', 'everySixHours', 'hourly'])
        );
    }
}
