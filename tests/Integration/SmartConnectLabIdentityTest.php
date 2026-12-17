<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\ApiService;
use App\Services\CommonService;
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
 * Which laboratory an installation tells Smart Connect it sends for.
 *
 * Smart Connect stamps the laboratory of a credential on every row that
 * credential uploads. An STS sends rows from every laboratory it serves, so it
 * must enroll without one. It enrolled with its own sc_testing_lab_id, and
 * every other laboratory's results were stored as that one.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SmartConnectLabIdentityTest extends TestCase
{
    private bool $booted = false;

    /** @var list<array<string, mixed>> */
    private array $history = [];

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function smartConnect(string $instanceType): SmartConnectService
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_smart_connect_lab_identity_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'track_api_requests',
            'facility_details', 'geographical_divisions', 'instrument_machines', 'instruments',
        ]);
        $this->booted = true;
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->insert('form_vl', [
            'unique_id' => 'vl-1', 'sample_code' => 'VL-1', 'result_status' => 7, 'lab_id' => 39,
            'last_modified_datetime' => '2026-07-01 10:00:00',
        ]);
        $db->insert('system_config', ['name' => 'sc_user_type', 'value' => $instanceType]);
        $db->insert('system_config', ['name' => 'sc_testing_lab_id', 'value' => '40']);
        $db->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'the-instance', 'vl_last_dash_sync' => '2026-06-01 00:00:00',
        ]);
        $db->insert('global_config', ['name' => 'vldashboard_url', 'value' => 'https://sc.example']);
        $db->insert('global_config', ['name' => 'smart_connect_enrollment_key', 'value' => 'the-key']);

        $stack = HandlerStack::create(new MockHandler([
            // The version probe, the enrollment, then the reference data.
            new Response(200, [], '{"status":"success"}'),
            new Response(201, [], '{"status":"success","data":{"token":"new-token"}}'),
            new Response(200, [], '{"status":"success"}'),
        ]));
        $stack->push(Middleware::history($this->history));
        $general = ContainerRegistry::get(CommonService::class);
        $api = new ApiService($general, new Client(['handler' => $stack]), maxRetries: 0);

        return new SmartConnectService($db, $general, $api);
    }

    /** @return array<string, mixed> */
    private function enrollmentSent(): array
    {
        foreach ($this->history as $call) {
            if ($call['request']->getUri()->getPath() === '/api/v2/enroll') {
                return json_decode((string) $call['request']->getBody(), true);
            }
        }
        self::fail('no enrollment was sent');
    }

    private function uploadBody(string $path): string
    {
        foreach ($this->history as $call) {
            if ($call['request']->getUri()->getPath() === $path) {
                return (string) $call['request']->getBody();
            }
        }
        self::fail("nothing was sent to $path");
    }

    private const LAB_40 = '/name="labId"\r\n(?:[^\r\n]+\r\n)*\r\n40\r\n/';

    #[RunInSeparateProcess]
    public function testAnStsEnrollsWithoutALaboratory(): void
    {
        $sc = $this->smartConnect('remoteuser');

        $sc->syncMetadata();

        $enrollment = $this->enrollmentSent();
        self::assertArrayHasKey('lab_id', $enrollment);
        self::assertNull($enrollment['lab_id'], 'an STS sends for every laboratory it serves');
        self::assertStringNotContainsString('name="labId"', $this->uploadBody('/api/v2/metadata'));
    }

    #[RunInSeparateProcess]
    public function testAnStsSendsResultsWithoutALaboratory(): void
    {
        $sc = $this->smartConnect('remoteuser');

        $sc->syncModule('vl');

        self::assertNull($this->enrollmentSent()['lab_id']);
        $body = $this->uploadBody('/api/v2/vl');
        self::assertStringNotContainsString('name="labId"', $body);
    }

    #[RunInSeparateProcess]
    public function testALisSendsResultsWithItsOwnLaboratory(): void
    {
        $sc = $this->smartConnect('vluser');

        $sc->syncModule('vl');

        self::assertMatchesRegularExpression(self::LAB_40, $this->uploadBody('/api/v2/vl'));
    }

    #[RunInSeparateProcess]
    public function testALisEnrollsWithItsOwnLaboratory(): void
    {
        $sc = $this->smartConnect('vluser');

        $sc->syncMetadata();

        self::assertSame('40', $this->enrollmentSent()['lab_id']);
        self::assertMatchesRegularExpression(self::LAB_40, $this->uploadBody('/api/v2/metadata'));
    }
}
