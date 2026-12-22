<?php

declare(strict_types=1);

namespace Tests\Integration;

use mysqli;
use PHPUnit\Framework\TestCase;

/**
 * The login ID lock ends with the request that took it.
 *
 * The app's MySQL connections are persistent, so an idle PHP worker keeps its
 * connection, and MySQL keeps that connection's locks. The setup page asks the
 * STS a question as it opens, under this lock, and exits: the lock then stayed
 * with that worker, and the Connect button's request, on another worker, was
 * refused. PHP's built-in server keeps a persistent connection between
 * requests the same way, which a command-line run does not.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LoginIdLockReleaseTest extends TestCase
{
    /** @var resource|null */
    private $server;
    private string $router = '';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if ($this->router !== '') {
            unlink($this->router);
        }
    }

    public function testARequestThatExitsWithTheLockLeavesItFree(): void
    {
        $base = $this->startServer();

        $answer = json_decode((string) file_get_contents($base . '/lock'), true);
        self::assertTrue($answer['locked'] ?? null, 'the request takes the lock');

        $db = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) getenv('INTELIS_TEST_DB_PASS'),
            'information_schema',
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $alive = $db->query('SELECT COUNT(*) FROM processlist WHERE id = ' . (int) $answer['connection']);
        self::assertSame('1', (string) $alive->fetch_row()[0], 'the connection outlives the request');

        // GET_LOCK waits up to 2 seconds: the answer can arrive before the
        // request has finished ending.
        $free = $db->query("SELECT GET_LOCK(CONCAT('intelis-login-id:', CRC32('information_schema')), 2)");
        self::assertSame('1', (string) $free->fetch_row()[0], 'the next request can take the lock');
        $db->close();
    }

    /** Starts PHP's built-in server on a page that takes the lock and exits. */
    private function startServer(): string
    {
        $root = dirname(__DIR__, 2);
        $this->router = (string) tempnam(sys_get_temp_dir(), 'login-id-lock-');
        file_put_contents($this->router, '<?php
            if ($_SERVER["REQUEST_URI"] !== "/lock") { echo "up"; return; }
            require ' . var_export($root . '/vendor/autoload.php', true) . ';
            $db = new App\Services\DatabaseService([
                "host" => getenv("INTELIS_TEST_DB_HOST"),
                "username" => getenv("INTELIS_TEST_DB_USER"),
                "password" => (string) getenv("INTELIS_TEST_DB_PASS"),
                "db" => "information_schema",
                "port" => (int) (getenv("INTELIS_TEST_DB_PORT") ?: 3306),
            ]);
            $users = (new ReflectionClass(App\Services\UsersService::class))->newInstanceWithoutConstructor();
            (function () use ($db) { $this->db = $db; })->call($users);
            echo json_encode([
                "locked" => $users->lockLoginIds(),
                "connection" => $db->rawQueryValue("SELECT CONNECTION_ID() LIMIT 1"),
            ]);
            exit;');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $null = ['file', '/dev/null', 'w'];
        $this->server = proc_open([PHP_BINARY, '-S', $address, $this->router], [$null, $null, $null], $pipes, $root);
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
