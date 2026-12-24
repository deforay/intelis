<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\STS\MetadataTokenGate;
use App\Utilities\FileCacheUtility;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\PatientKeyService;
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
            'health_facilities', 'testing_labs', 'r_funding_sources', 'r_implementation_partners',
            'geographical_divisions', 'r_sample_status', ...array_keys(PatientKeyService::ENCRYPTED),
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
        return $this->startSts(500, '{"error":{"error_id":"ERR-TEST-0001"}}');
    }

    /** An STS that answers the connection check, and the metadata request with $answer. */
    private function startSts(int $status, string $answer): string
    {
        $this->stsFolder = VAR_PATH . '/failing-sts-' . getmypid();
        @mkdir($this->stsFolder, 0777, true);
        file_put_contents($this->stsFolder . '/sts.php', <<<PHP
            <?php
            header('Content-Type: application/json');
            if (str_starts_with(\$_SERVER['REQUEST_URI'], '/api/version.php')) {
                echo '{"status":"ok"}';
                return;
            }
            http_response_code($status);
            echo '$answer';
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

    /** The lab saves the key its STS sends, and its encrypted patients open with it. */
    public function testASyncTakesTheKeyOfTheStsAndEncryptsThePatientsAgain(): void
    {
        $db = LegacyAppHarness::db();
        [$old, $new] = [str_repeat('o', 32), str_repeat('n', 32)];
        $db->insert('global_config', [
            'display_name' => 'Key', 'name' => 'key', 'value' => base64_encode($old), 'remote_sync_needed' => 'yes',
        ]);
        $db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
        $db->insert('form_vl', ['is_encrypted' => 'yes', 'patient_art_no' => CommonService::encrypt('P-1', $old)]);
        $answer = json_encode(['globalConfig' => [[
            'display_name' => 'Key', 'name' => 'key', 'value' => base64_encode($new),
            'updated_datetime' => '2026-12-24 10:00:00',
        ]]], JSON_THROW_ON_ERROR);

        $page = LegacyAppHarness::runPageInProcess(self::PATH, ['remoteURL' => $this->startSts(200, $answer)], []);

        self::assertSame(200, $page['status'], $page['body']);
        self::assertSame(
            base64_encode($new),
            $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value']
        );
        $saved = $db->rawQueryOne('SELECT patient_art_no FROM form_vl')['patient_art_no'];
        self::assertSame('P-1', CommonService::decrypt($saved, $new));
    }

    /** The whole way: the STS makes a key, the lab gets it and saves a patient, and the STS reads that patient. */
    public function testTheStsReadsThePatientALabEncryptedWithItsKey(): void
    {
        $db = LegacyAppHarness::db();
        $become = static function (string $type) use ($db): void {
            $db->rawQuery("UPDATE system_config SET value = ? WHERE name = 'sc_user_type'", [$type]);
            unset($_SESSION['instance']);
            ContainerRegistry::get(FileCacheUtility::class)->clear();
        };
        $become('remoteuser');
        self::assertTrue(ContainerRegistry::get(PatientKeyService::class)->createIfMissing());
        $settings = MetadataTokenGate::globalConfigFor(MetadataTokenGate::WITH_TOKEN, $db->rawQuery(
            'SELECT * FROM global_config WHERE '
                . MetadataTokenGate::globalConfigCondition(MetadataTokenGate::WITH_TOKEN, '1 = 0')
        ));
        $keyOfTheSts = $settings[0]['value'];

        // The lab has no key. It gets this one with the sync.
        $db->rawQuery("DELETE FROM global_config WHERE name = 'key'");
        $become('vluser');
        $url = $this->startSts(200, json_encode(['globalConfig' => $settings], JSON_THROW_ON_ERROR));
        $page = LegacyAppHarness::runPageInProcess(self::PATH, ['remoteURL' => $url], []);
        self::assertSame(200, $page['status'], $page['body']);
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $general = ContainerRegistry::get(CommonService::class);
        $keyOfTheLab = (string) $general->getGlobalConfig('key');
        $row = CommonService::encryptPatientDetails(['patient_first_name' => 'Example'], 'form_vl', $keyOfTheLab);
        self::assertSame('yes', $row['is_encrypted']);
        self::assertSame('Example', CommonService::crypto('decrypt', $row['patient_first_name'], $keyOfTheLab));

        $become('remoteuser');
        self::assertStringNotContainsString('Example', $row['patient_first_name']);
        self::assertSame('Example', CommonService::crypto('decrypt', $row['patient_first_name'], $keyOfTheSts));
        $another = base64_encode(str_repeat('x', 32));
        self::assertSame('', CommonService::crypto('decrypt', $row['patient_first_name'], $another));
    }
}
