<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;

/**
 * A setting saved from a page is there for the next request.
 *
 * The web server's PHP keeps the compiled configuration file and checks it for
 * a change once a minute. The setup page saves the STS address, and the save
 * of the first administrator, moments later, started from the old file and
 * emptied it again. PHP's built-in server keeps compiled files between
 * requests the same way, which a command-line run does not.
 */
final class ConfigServiceSaveTest extends TestCase
{
    private string $folder = '';
    /** @var resource|null */
    private $server;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->folder !== '') {
            exec('rm -rf ' . escapeshellarg($this->folder));
        }
    }

    public function testASecondSaveKeepsWhatTheFirstSaved(): void
    {
        $base = $this->startServer();

        if (file_get_contents("$base/compiled") !== 'yes') {
            self::markTestSkipped('OPcache is not on in this PHP.');
        }
        file_get_contents("$base/save?key=remoteURL&value=" . urlencode('https://sts.example.org'));
        self::assertSame('https://sts.example.org', file_get_contents("$base/read"), 'the next request reads the save');

        file_get_contents("$base/save?key=system.name&value=lab");
        self::assertSame('https://sts.example.org', file_get_contents("$base/read"), 'the second save keeps the first');
    }

    public function testASaveStartsFromTheFileAsItIsOnDisk(): void
    {
        $base = $this->startServer();
        file_get_contents("$base/compiled");

        // As the command line saves it: the web server's PHP is not told.
        $this->writeConfig("'https://sts.example.org'");
        file_get_contents("$base/save?key=system.name&value=lab");
        self::assertSame('https://sts.example.org', file_get_contents("$base/read"));
    }

    /** Setup once used up a lab's setup key on an STS address that was never saved. */
    public function testASaveToAFileThatCannotBeWrittenThrows(): void
    {
        $base = $this->startServer();
        $this->writeConfig("'https://old.example.org'");
        $file = $this->folder . '/config.production.php';
        chmod($file, 0444);
        clearstatcache();
        if (is_writable($file)) {
            self::markTestSkipped('This user can write a read-only file.');
        }

        self::assertSame(
            "RuntimeException: Could not write the configuration file $file",
            file_get_contents("$base/save?key=remoteURL&value=" . urlencode('https://sts.example.org'))
        );
        self::assertSame('https://old.example.org', file_get_contents("$base/read"), 'the file is as it was');
    }

    /** The file holds the database login: cut short, no page opens. */
    public function testASaveThatTheDiskCutsShortPutsTheEarlierFileBack(): void
    {
        $this->folder = realpath(sys_get_temp_dir()) . '/config-save-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/cache', 0777, true);
        $this->writeConfig("'https://old.example.org'");
        $file = $this->folder . '/config.production.php';
        $before = file_get_contents($file);
        $script = $this->folder . '/save.php';
        file_put_contents($script, '<?php
            define("ROOT_PATH", ' . var_export(dirname(__DIR__, 3), true) . ');
            define("CONFIG_PATH", __DIR__);
            define("CACHE_PATH", __DIR__ . "/cache");
            define("APPLICATION_ENV", "production");
            require ROOT_PATH . "/vendor/autoload.php";
            ini_set("display_errors", "0");
            try {
                (new App\Services\ConfigService(new App\Utilities\FileCacheUtility()))
                    ->updateConfig(["remoteURL" => str_repeat("x", 5000)]);
                echo "saved";
            } catch (RuntimeException $e) {
                echo $e->getMessage();
            }');

        // A limit on the size of a file stops the write partway, as a full disk does.
        $command = "trap '' XFSZ; ulimit -f 2; exec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        $answer = shell_exec('sh -c ' . escapeshellarg($command) . ' 2>/dev/null');

        self::assertSame("Could not write the configuration file $file", $answer);
        self::assertSame($before, file_get_contents($file));
    }

    private function writeConfig(string $stsUrl): void
    {
        file_put_contents(
            $this->folder . '/config.production.php',
            "<?php\n\$systemConfig = [];\n\$systemConfig['remoteURL'] = $stsUrl;\nreturn \$systemConfig;\n"
        );
    }

    private function startServer(): string
    {
        $root = dirname(__DIR__, 3);
        // The real path: on a Mac the temporary folder is behind a link.
        $this->folder = realpath(sys_get_temp_dir()) . '/config-save-' . bin2hex(random_bytes(6));
        mkdir($this->folder . '/cache', 0777, true);
        $this->writeConfig('null');

        $router = $this->folder . '/router.php';
        file_put_contents($router, '<?php
            $page = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
            if ($page === "/") { echo "up"; return; }
            define("ROOT_PATH", ' . var_export($root, true) . ');
            define("CONFIG_PATH", __DIR__);
            define("CACHE_PATH", __DIR__ . "/cache");
            define("APPLICATION_ENV", "production");
            require ROOT_PATH . "/vendor/autoload.php";
            $service = new App\Services\ConfigService(new App\Utilities\FileCacheUtility());
            if ($page === "/save") {
                ini_set("display_errors", "0");
                try {
                    $service->updateConfig([$_GET["key"] => $_GET["value"]]);
                } catch (Throwable $e) {
                    echo get_class($e) . ": " . $e->getMessage();
                }
                return;
            }
            $config = $service->getConfig();
            if ($page === "/read") { echo $config["remoteURL"] ?? "nothing"; return; }
            echo function_exists("opcache_is_script_cached")
                && opcache_is_script_cached(__DIR__ . "/config.production.php") ? "yes" : "no";');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([
            PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.validate_timestamps=1', '-d', 'opcache.revalidate_freq=60',
            '-d', 'opcache.file_update_protection=0', '-S', $address, $router,
        ], [$null, $null, $null], $pipes);
        self::assertIsResource($this->server);
        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents("http://$address/") === 'up') {
                return "http://$address";
            }
            usleep(50000);
        }
        self::fail('the test server did not start');
    }
}
