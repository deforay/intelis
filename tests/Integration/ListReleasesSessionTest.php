<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * A slow list keeps no other request of its user waiting.
 *
 * The list held the session through its count query and its page query, so a
 * finished PDF opened only when the lists had loaded.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run. Without them the test skips.
 */
final class ListReleasesSessionTest extends TestCase
{
    /** Prints for how many seconds the session file was free, until told to stop. */
    private const PROBE = <<<'PHP'
        [, $file, $stop] = $argv;
        $free = 0.0;
        $last = microtime(true);
        $end = $last + 30;
        while ($last < $end && !file_exists($stop)) {
            $handle = fopen($file, 'r');
            $got = flock($handle, LOCK_SH | LOCK_NB);
            fclose($handle);
            usleep(5000);
            $now = microtime(true);
            $free += $got ? $now - $last : 0;
            $last = $now;
        }
        echo $free;
        PHP;

    #[RunInSeparateProcess]
    public function testTheSessionIsFreeDuringTheCountAndThePageQuery(): void
    {
        $host = (string) getenv('INTELIS_TEST_DB_HOST');
        $user = (string) getenv('INTELIS_TEST_DB_USER');
        if ($host === '' || $user === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = new DatabaseService([
            'host' => $host,
            'username' => $user,
            'password' => (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            'db' => 'information_schema',
            'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
        ]);

        $dir = sys_get_temp_dir() . '/list-session-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        ini_set('session.save_path', $dir);
        session_start();
        $_SESSION['userId'] = 'u1';
        $file = $dir . '/sess_' . session_id();

        $probe = proc_open([PHP_BINARY, '-r', self::PROBE, '--', $file, "$dir/stop"], [1 => ['pipe', 'w']], $pipes);
        // Each query takes a second: the count first, then the page as its rows are read.
        $sql = "SELECT s.SCHEMA_NAME FROM SCHEMATA AS s
            WHERE s.SCHEMA_NAME = 'information_schema' AND SLEEP(1) = 0 LIMIT 0,10";
        try {
            [$rows, $count] = $db->getDataAndCount($sql);
            $found = iterator_to_array($rows, false);
        } finally {
            touch("$dir/stop");
        }
        $free = (float) stream_get_contents($pipes[1]);
        proc_close($probe);

        self::assertSame(1, $count);
        self::assertCount(1, $found);
        self::assertGreaterThan(1.6, $free, 'the session is free during both queries');
        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame('u1', $_SESSION['userId']);
        self::assertCount(1, $_SESSION['queryCounters'], 'the count is kept for the next page');

        // A status change in another request during the count: the old total is not kept.
        $before = microtime(true);
        $db->forgetCachedCounts();
        self::assertGreaterThanOrEqual($before, $_SESSION['countsForgottenAt']);
        self::assertArrayNotHasKey('queryCounters', $_SESSION);
        $_SESSION['countsForgottenAt'] = microtime(true) + 0.5;
        [$rows] = $db->getDataAndCount($sql);
        iterator_to_array($rows, false);
        self::assertArrayNotHasKey('queryCounters', $_SESSION);

        session_destroy();
        unlink("$dir/stop");
        rmdir($dir);
    }
}
