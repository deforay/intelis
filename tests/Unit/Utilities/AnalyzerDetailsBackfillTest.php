<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Setup fills in the Interface Tool's database on every machine. Where the tool
 * is turned off, this step tried to connect to it, and failed, at every update.
 */
final class AnalyzerDetailsBackfillTest extends TestCase
{
    private const SCRIPT = 'backfill-run-details-from-interface-tool.php';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/backfill-' . bin2hex(random_bytes(6));
        mkdir("$this->dir/run-once", 0755, true);
        copy(dirname(__DIR__, 3) . '/run-once/' . self::SCRIPT, "$this->dir/run-once/" . self::SCRIPT);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array<string, array{array<string, mixed>, string, int}> settings, what the step does, exit status */
    public static function settings(): array
    {
        $database = ['host' => 'localhost', 'username' => 'root'];
        return [
            'tool turned off' => [['enabled' => false, 'database' => $database], '', 3],
            'tool never set up' => [['database' => $database], '', 3],
            'tool turned on' => [['enabled' => true, 'database' => $database], 'goes on', 1],
            'tool turned on, no database here' => [['enabled' => true, 'database' => []], 'marked as done', 0],
        ];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('settings')]
    public function testItWaitsForTheInterfaceToolToBeTurnedOn(array $settings, string $does, int $status): void
    {
        // Stands in for the application: no database, and the step's own code
        file_put_contents("$this->dir/bootstrap.php", '<?php
            namespace App\Utilities {
                final class RunOnceUtility {
                    public const EXIT_SKIPPED = 3;
                    public static function run(string $file, callable $work): void {
                        $db = new \ReflectionClass(\App\Services\DatabaseService::class);
                        $work($db->newInstanceWithoutConstructor());
                        fwrite(STDERR, "marked as done");
                    }
                }
            }
            namespace App\Registries {
                final class ContainerRegistry {
                    public static function get(string $id): object { fwrite(STDERR, "goes on"); exit(1); }
                }
            }
            namespace {
                require ' . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ';
                define("SYSTEM_CONFIG", ["interfacing" => ' . var_export($settings, true) . ']);
            }');
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$this->dir/run-once/" . self::SCRIPT);
        exec("$command 2>&1 >/dev/null", $said, $ended);

        self::assertSame([$does, $status], [implode("\n", $said), $ended]);
    }
}
