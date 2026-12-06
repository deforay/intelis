<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\SchedulerHeartbeat;
use PHPUnit\Framework\TestCase;

final class SchedulerHeartbeatTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/intelis-heartbeat-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/' . SchedulerHeartbeat::HEARTBEAT_FILE);
        @unlink($this->dir . '/' . SchedulerHeartbeat::PAUSE_FILE);
        @rmdir($this->dir);
    }

    public function testARecentRunIsHealthy(): void
    {
        $this->heartbeat(minutesAgo: 1);

        self::assertNull(SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    public function testFifteenMinutesWithoutARunIsStale(): void
    {
        $this->heartbeat(minutesAgo: 15);

        self::assertSame(15, SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    public function testFourteenMinutesIsNotYetStale(): void
    {
        $this->heartbeat(minutesAgo: 14);

        self::assertNull(SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    public function testASchedulerThatNeverRanSaysSo(): void
    {
        self::assertSame(-1, SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    public function testAnUpgradePauseIsNotAFault(): void
    {
        $this->heartbeat(minutesAgo: 20);
        $this->touch(SchedulerHeartbeat::PAUSE_FILE, minutesAgo: 5);

        self::assertNull(SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    public function testAPauseCronShWouldIgnoreDoesNotHideAStoppedScheduler(): void
    {
        $this->heartbeat(minutesAgo: 120);
        $this->touch(SchedulerHeartbeat::PAUSE_FILE, minutesAgo: 31);

        self::assertSame(120, SchedulerHeartbeat::staleMinutes($this->dir, self::NOW));
    }

    private function heartbeat(int $minutesAgo): void
    {
        $this->touch(SchedulerHeartbeat::HEARTBEAT_FILE, $minutesAgo);
    }

    private function touch(string $name, int $minutesAgo): void
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, '');
        touch($path, self::NOW - $minutesAgo * 60);
    }
}
