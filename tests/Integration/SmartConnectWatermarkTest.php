<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\ApiService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SmartConnectService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Smart Connect sends only what changed after the last sync: sample rows past
 * the module's watermark, and reference rows past the reference-data watermark.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SmartConnectWatermarkTest extends TestCase
{
    private bool $booted = false;

    /** @var list<array<string, mixed>> */
    private array $history = [];

    private DatabaseService $db;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param list<Response> $answers */
    private function smartConnect(array $answers): SmartConnectService
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_smart_connect_watermark_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database]]);
        }
        $this->db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'track_api_requests',
            'facility_details', 'geographical_divisions', 'instrument_machines', 'instruments',
        ]);
        $this->booted = true;
        LegacyAppHarness::seedDefaults('r_sample_status');
        $this->db->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'lab-instance', 'sc_api_token' => 'stored-token',
            'vl_last_dash_sync' => '2026-06-01 00:00:00', 'last_vldash_sync' => '2026-06-01 00:00:00',
        ]);
        $this->db->insert('global_config', ['name' => 'vldashboard_url', 'value' => 'https://sc.example']);

        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->history));
        $general = ContainerRegistry::get(CommonService::class);

        $api = new ApiService($general, new Client(['handler' => $stack]), maxRetries: 0);

        return new SmartConnectService($this->db, $general, $api);
    }

    #[RunInSeparateProcess]
    public function testSamplesSyncedBeforeTheWatermarkAreNotSentAgain(): void
    {
        $sc = $this->smartConnect([new Response(200, [], '{"status":"success"}')]);
        $this->db->insert('form_vl', [
            'unique_id' => 'old-1', 'sample_code' => 'OLD-1', 'result_status' => 7,
            'last_modified_datetime' => '2026-05-01 10:00:00',
        ]);

        $result = $sc->syncModule('vl');

        self::assertSame('nothing', $result['outcome']);
        self::assertCount(1, $this->history, 'only the version probe went out');
    }

    #[RunInSeparateProcess]
    public function testReferenceRowsChangedBeforeTheWatermarkAreNotSentAgain(): void
    {
        $sc = $this->smartConnect([
            new Response(200, [], '{"status":"success"}'),
            new Response(200, [], '{"status":"success"}'),
        ]);
        $this->db->rawQuery(
            "INSERT INTO geographical_divisions (geo_id, geo_name, geo_parent, geo_status, updated_datetime) VALUES
                (1, 'Unchanged Province', 0, 'active', '2026-05-01 10:00:00'),
                (2, 'Renamed Province', 0, 'active', '2026-07-01 10:00:00')"
        );

        $sc->syncMetadata();

        self::assertCount(2, $this->history);
        // The reference file goes up gzipped inside the multipart body.
        $body = (string) $this->history[1]['request']->getBody();
        $start = (int) strpos($body, "\x1f\x8b");
        $sent = (string) gzdecode(substr($body, $start, (int) strpos($body, "\r\n--", $start) - $start));
        self::assertStringContainsString('geographical_divisions', $sent);
        self::assertStringContainsString('Renamed Province', $sent);
        self::assertStringNotContainsString('Unchanged Province', $sent);
    }
}
