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
    /** @return array<string, array{int, int, int}> */
    public static function machines(): array
    {
        return [
            'a 1 GB machine gets the MySQL default' => [1024, 128, 1],
            'a 2 GB machine leaves 1536 MB to the rest' => [1967, 384, 1],
            'a 4 GB machine takes half, in 128 MB chunks' => [3900, 1920, 1],
            'a 5 GB machine keeps its reserve with 2 instances' => [4800, 2304, 2],
            'an 8 GB machine takes half, in chunks for 2 instances' => [7937, 3840, 2],
            'a 16 GB machine takes half, in chunks for 4 instances' => [16000, 7680, 4],
            'a 64 GB machine stops at 8 instances' => [64000, 31744, 8],
        ];
    }

    /**
     * MySQL rounds the pool up to a whole number of 128 MB chunks per instance.
     * The pool asked for is what MySQL allocates only when it already is one,
     * so the memory left beside it is the memory the script set aside.
     */
    #[DataProvider('machines')]
    public function testThePoolLeavesRoomForTheWebStack(int $totalMb, int $poolMb, int $instances): void
    {
        [$pool, $poolInstances] = self::bash(
            "mysql_buffer_pool_mb $totalMb; mysql_buffer_pool_instances \"\$(mysql_buffer_pool_mb $totalMb)\""
        );

        $this->assertSame($poolMb, $pool);
        $this->assertSame($instances, $poolInstances);
        $this->assertSame(0, $pool % (128 * $poolInstances), 'MySQL allocates the pool asked for');
    }

    /**
     * Both MySQL version branches write the instance count the pool was rounded
     * for. With a fixed 16, MySQL rounds a 5 GB machine's 2304 MB up to 4096 MB.
     */
    public function testTheUpgradeWritesTheInstancesThePoolWasRoundedFor(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');

        preg_match_all('~^\s*mysql_settings\["innodb_buffer_pool_instances"\]=(.*)$~m', $script, $set);
        $this->assertSame(['"${buffer_pool_instances}"', '"${buffer_pool_instances}"'], $set[1]);
        $instances = '~^buffer_pool_instances="\$\(mysql_buffer_pool_instances "\$buffer_pool_mb"\)"$~m';
        $this->assertSame(1, preg_match_all($instances, $script), 'the count is that of the pool written');
        $this->assertSame(
            1,
            preg_match_all('~^buffer_pool_size="\$\{buffer_pool_mb\}M"$~m', $script),
            'the pool written is the one rounded'
        );
        preg_match_all('~^\s*\["innodb_buffer_pool_size"\]=(.*)$~m', $script, $pool);
        $this->assertSame(['"${buffer_pool_size}"'], $pool[1], 'MySQL is given the rounded pool');
    }

    /** @return list<int> */
    private static function bash(string $calls): array
    {
        $script = dirname(__DIR__, 3) . '/scripts/upgrade.sh';
        $functions = '';
        foreach (['mysql_buffer_pool_mb', 'mysql_buffer_pool_instances'] as $name) {
            $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
            $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg($script));
            self::assertNotEmpty($function, "scripts/upgrade.sh has no $name.");
            $functions .= $function . "\n";
        }

        exec('bash -c ' . escapeshellarg($functions . $calls), $output, $status);
        self::assertSame(0, $status);
        return array_map('intval', $output);
    }
}
