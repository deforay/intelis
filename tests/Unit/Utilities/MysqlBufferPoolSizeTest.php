<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * mysql_buffer_pool_mb in scripts/upgrade.sh, run through bash.
 *
 * The upgrade used to leave 1024 MB beside the buffer pool. On a 2 GB machine
 * that gave a 943 MB pool, and with the cron jobs of several instances
 * starting together the kernel killed mysqld several times a day.
 */
final class MysqlBufferPoolSizeTest extends TestCase
{
    /** @return array<string, array{int, int}> */
    public static function machines(): array
    {
        return [
            'a 1 GB machine gets the MySQL default' => [1024, 128],
            'a 2 GB machine leaves 1536 MB to the rest' => [1967, 384],
            'a 4 GB machine takes half, in 128 MB chunks' => [3900, 1920],
            'an 8 GB machine takes half' => [7937, 3968],
            'a 16 GB machine takes half, in 128 MB chunks' => [16000, 7936],
        ];
    }

    #[DataProvider('machines')]
    public function testThePoolLeavesRoomForTheWebStack(int $totalMb, int $poolMb): void
    {
        $script = dirname(__DIR__, 3) . '/scripts/upgrade.sh';
        $range = escapeshellarg('/^mysql_buffer_pool_mb\(\) \{/,/^}/');
        $function = shell_exec('awk ' . $range . ' ' . escapeshellarg($script));
        $this->assertNotEmpty($function, 'scripts/upgrade.sh has no mysql_buffer_pool_mb.');

        $command = 'bash -c ' . escapeshellarg($function . "\nmysql_buffer_pool_mb " . $totalMb);
        exec($command, $output, $status);

        $this->assertSame(0, $status);
        $this->assertSame([(string) $poolMb], $output);
    }
}
