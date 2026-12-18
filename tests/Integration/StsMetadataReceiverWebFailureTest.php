<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The setup wizard downloads the STS lists by posting to the metadata receiver,
 * and offers to download them again only when the answer is an error status.
 * The receiver answered 200 when the STS could not be reached and when the
 * download failed, so the lab never saw that the lists were missing.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsMetadataReceiverWebFailureTest extends TestCase
{
    private const DATABASE = 'intelis_sts_metadata_receiver_web_failure_test';

    private const PATH = '/tasks/remote/sts-metadata-receiver.php';

    /** @var resource|null */
    private $sts = null;

    private string $stsFolder = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'activity_log',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => '1']);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->sts)) {
            proc_terminate($this->sts);
            proc_close($this->sts);
        }
        if ($this->stsFolder !== '') {
            @unlink($this->stsFolder . '/sts.php');
            @rmdir($this->stsFolder);
        }
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** A local port that nothing listens on. */
    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        return (int) substr($address, strrpos($address, ':') + 1);
    }

    /**
     * An STS that answers the connection check, then answers the metadata
     * request with an error. Returns its address.
     */
    private function startFailingSts(): string
    {
        $this->stsFolder = VAR_PATH . '/failing-sts-' . getmypid();
        @mkdir($this->stsFolder, 0777, true);
        file_put_contents($this->stsFolder . '/sts.php', <<<'PHP'
            <?php
            header('Content-Type: application/json');
            if (str_starts_with($_SERVER['REQUEST_URI'], '/api/version.php')) {
                echo '{"status":"ok"}';
                return;
            }
            http_response_code(500);
            echo '{"error":{"error_id":"ERR-TEST-0001"}}';
            PHP);
        $port = self::freePort();
        $this->sts = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $this->stsFolder . '/sts.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
        return "http://127.0.0.1:$port";
    }

    public function testAnStsThatDoesNotAnswerIsABadGateway(): void
    {
        $page = LegacyAppHarness::runPageInProcess(
            self::PATH,
            ['remoteURL' => 'http://127.0.0.1:' . self::freePort()],
            []
        );

        self::assertSame(502, $page['status'], $page['body']);
    }

    /** A request that names no STS: the address posted is no URL, and none is configured. */
    public function testNoStsAddressIsABadGateway(): void
    {
        $page = LegacyAppHarness::runPageInProcess(self::PATH, ['remoteURL' => 'not an address'], []);

        self::assertSame(502, $page['status'], $page['body']);
    }

    public function testARequestThatCannotBeReadIsABadGateway(): void
    {
        $page = LegacyAppHarness::runPageInProcess(
            self::PATH,
            ['remoteURL' => 'http://127.0.0.1:' . self::freePort()],
            [],
            unreadableBody: true
        );

        self::assertSame(502, $page['status'], $page['body']);
    }

    public function testAFailedDownloadIsABadGateway(): void
    {
        // force: ask for every list, as the wizard's first download does.
        $page = LegacyAppHarness::runPageInProcess(
            self::PATH,
            ['remoteURL' => $this->startFailingSts(), 'force' => '1'],
            []
        );

        self::assertSame(502, $page['status'], $page['body']);
    }
}
