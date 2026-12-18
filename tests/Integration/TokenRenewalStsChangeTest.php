<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * bin/token.php reads the STS address when it starts, and saves the token the
 * STS sends back. sts-setup can move the lab to another STS in between: it
 * removes the old STS's token, then saves the new address. The renewal then
 * saved the old STS's token, and the next one sent it to the new STS.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TokenRenewalStsChangeTest extends TestCase
{
    private const DATABASE = 'intelis_token_renewal_sts_change_test';

    private const TOKEN = 'token-from-the-old-sts';

    /** @var resource|null */
    private $sts = null;

    private string $folder = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->folder = VAR_PATH . '/token-renewal-' . getmypid();
        @mkdir($this->folder . '/configs', 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->sts)) {
            proc_terminate($this->sts);
            proc_close($this->sts);
        }
        foreach (['/configs/config.testing.php', '/sts.php'] as $file) {
            @unlink($this->folder . $file);
        }
        @rmdir($this->folder . '/configs');
        @rmdir($this->folder);
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** An STS on a free local port that hands out a token. Returns its address. */
    private function startSts(): string
    {
        file_put_contents($this->folder . '/sts.php', '<?php header("Content-Type: application/json"); '
            . 'echo json_encode(["status" => "success", "token" => "' . self::TOKEN . '"]);');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($probe);
        $this->sts = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $this->folder . '/sts.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
        return "http://127.0.0.1:$port";
    }

    /**
     * Runs a renewal that started with $startedWith as the STS address, while
     * the config file names $configured.
     *
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function renew(string $startedWith, string $configured, array $args = []): array
    {
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'activity_log',
        ], ['remoteURL' => $startedWith]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => '1']);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        file_put_contents(
            $this->folder . '/configs/config.testing.php',
            '<?php return ' . var_export(['remoteURL' => $configured], true) . ';'
        );

        return LegacyAppHarness::runCliInProcess('bin/token.php', $args, '', [
            'INTELIS_CLI_TEST_CONFIG_PATH' => $this->folder . '/configs',
        ]);
    }

    private static function savedToken(): ?string
    {
        $token = LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sts_token');
        return $token === null ? null : (string) $token;
    }

    /** Install, upgrade and sync-sts run the renewal without --strict, and must go on. */
    public function testATokenFromAnStsNoLongerConfiguredIsNotSaved(): void
    {
        $run = $this->renew($this->startSts(), 'https://new-sts.example.org');

        self::assertNull(self::savedToken(), $run['output']);
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('The STS address changed during renewal', $run['output']);
    }

    public function testAStrictRenewalFailsWhenTheStsAddressChanged(): void
    {
        $run = $this->renew($this->startSts(), 'https://new-sts.example.org', ['--strict']);

        self::assertNull(self::savedToken(), $run['output']);
        self::assertNotSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('The STS address changed during renewal', $run['output']);
    }

    /** The same STS under another spelling of its address is no change. */
    public function testATokenFromTheStsStillConfiguredIsSaved(): void
    {
        $sts = $this->startSts();

        $run = $this->renew($sts, $sts . '/');

        self::assertSame(self::TOKEN, self::savedToken(), $run['output']);
        self::assertSame(0, $run['exit'], $run['output']);
    }
}
