<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * /recency/sendResult.php sends each unsent recency VL result to the Recency
 * app. A result the app accepts is marked as sent. No other sample changes.
 *
 * The Recency app is a stub on a free local port that accepts every result.
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class RecencySendResultTest extends TestCase
{
    private const DATABASE = 'intelis_recency_send_result_test';

    /** @var resource|null */
    private $receiver = null;

    private string $folder = '';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $port = $this->startReceiver();
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'recency' => ['url' => "http://127.0.0.1:$port/", 'crosslogin' => false],
                'system' => ['debug_mode' => false],
            ]);
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'r_sample_status',
            'facility_details', 'form_vl',
        ]);
        $db->insert('r_sample_status', ['status_id' => ACCEPTED, 'status_name' => 'Accepted']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Tester', 'roleId' => 1, 'privileges' => [],
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->receiver)) {
            proc_terminate($this->receiver);
            proc_close($this->receiver);
        }
        if ($this->folder !== '') {
            @unlink($this->folder . '/receiver.php');
            @rmdir($this->folder);
        }
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function startReceiver(): int
    {
        $this->folder = VAR_PATH . '/recency-receiver-' . getmypid();
        @mkdir($this->folder, 0777, true);
        file_put_contents(
            $this->folder . '/receiver.php',
            '<?php header("Content-Type: application/json"); echo json_encode(["status" => "success"]);'
        );
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($probe);
        $this->receiver = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $this->folder . '/receiver.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
        return $port;
    }

    /** @param array<string, mixed> $row */
    private static function vlSample(string $key, array $row): void
    {
        LegacyAppHarness::db()->insert('form_vl', $row + [
            'unique_id' => "U-$key",
            'vlsm_instance_id' => 'test',
            'sample_code' => "S-$key",
            'remote_sample_code' => "R-$key",
            'sample_collection_date' => '2026-09-25 09:00:00',
            'result' => '450',
            'recency_vl' => 'yes',
            'recency_sync' => 0,
            'result_status' => ACCEPTED,
        ]);
    }

    private static function synced(string $key): int
    {
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT recency_sync FROM form_vl WHERE unique_id = ?', ["U-$key"]);
        return (int) $row['recency_sync'];
    }

    #[RunInSeparateProcess]
    public function testOnlyTheSentRecencyResultsAreMarkedAsSent(): void
    {
        self::vlSample('sent', []);
        self::vlSample('not-recency', ['recency_vl' => 'no']);
        self::vlSample('no-result', ['result' => null]);

        $request = LegacyAppHarness::withPost([], '/recency/sendResult.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        ob_start();
        try {
            $handler->handle($request);
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, self::synced('sent'));
        self::assertSame(0, self::synced('not-recency'));
        self::assertSame(0, self::synced('no-result'));
    }
}
