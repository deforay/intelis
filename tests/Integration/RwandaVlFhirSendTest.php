<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Interop\Fhir;
use App\Interop\RwandaVlFhirSend;
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use ArrayObject;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * One run of the Rwanda VL FHIR send (app/vl/interop/fhir/forms/rwanda/send-rwanda.php)
 * against a real database, with the FHIR post replaced by a recorder.
 *
 * Each run takes 100 unsent rows. A row it takes but has no bundle for stays
 * unsent and comes back next run, so it must never be taken; and each row it
 * sends must carry its own bundle, not the one built for the row before it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RwandaVlFhirSendTest extends TestCase
{
    private const FACILITY = 1;
    private const LAB = 2;

    private bool $booted = false;

    /** @var ArrayObject<int, string> JSON bodies the send posted, in order */
    private ArrayObject $posted;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): DatabaseService
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_rwanda_vl_fhir_send_test');
        if (!defined('SYSTEM_CONFIG')) {
            // No API tracking bodies on disk: the row in track_api_requests is enough here.
            define('SYSTEM_CONFIG', [
                'database' => ['db' => $database],
                'modules' => ['vl' => true],
                'system' => ['api_tracking_bodies' => 'off'],
            ]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 'r_sample_status', 'roles', 'user_details', 'facility_details', 'form_vl',
            'r_vl_sample_rejection_reasons', 'track_api_requests',
        ]);
        $this->booted = true;
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (4, 'Rejected'), (6, 'Registered'), (7, 'Accepted')"
        );

        foreach ([self::FACILITY => 'fhir-facility', self::LAB => 'fhir-lab'] as $id => $fhirId) {
            $db->insert('facility_details', [
                'facility_id' => $id,
                'facility_name' => "Facility $id",
                'facility_type' => $id === self::LAB ? 2 : 1,
                'status' => 'active',
                'facility_attributes' => json_encode(['facility_fhir_id' => $fhirId]),
            ]);
        }

        $this->posted = new ArrayObject();
        $client = new class ('https://fhir.invalid', 'none', $this->posted) extends Fhir {
            public function __construct(string $url, string $token, private readonly ArrayObject $posted)
            {
                parent::__construct($url, $token);
            }

            public function post($path = null, $body = [])
            {
                $this->posted->append((string) $body);
                return '{}';
            }
        };
        ContainerRegistry::getContainer()->set(RwandaVlFhirSend::CLIENT_ENTRY, $client);

        return $db;
    }

    /** A FHIR request with the given result, waiting to be sent back. */
    private static function request(DatabaseService $db, string $code, ?string $result): int
    {
        $db->insert('form_vl', [
            'unique_id' => "fhir-$code",
            'sample_code' => $code,
            'external_sample_code' => "EXT-$code",
            'source_of_request' => 'fhir',
            'facility_id' => self::FACILITY,
            'lab_id' => self::LAB,
            'result' => $result,
            'result_status' => $result === null || $result === '' ? 6 : 7,
            'sample_collection_date' => '2026-11-20 08:00:00',
            'sample_received_at_lab_datetime' => '2026-11-21 08:00:00',
            'sample_tested_datetime' => '2026-11-22 08:00:00',
            'last_modified_datetime' => '2026-11-22 09:00:00',
            'form_attributes' => json_encode(['fhir' => [
                'OHRI_ENCOUNTER_UUID' => "enc-$code",
                'serviceRequest' => "sr-$code",
                'task' => "task-$code",
                'specimen' => "spec-$code",
                'patient' => "pat-$code",
            ]]),
        ]);
        return (int) $db->getInsertId();
    }

    private static function sentState(DatabaseService $db, string $code): ?string
    {
        $row = $db->rawQueryOne('SELECT result_sent_to_source FROM form_vl WHERE sample_code = ?', [$code]);
        return $row['result_sent_to_source'] ?? null;
    }

    private function runSend(): void
    {
        ob_start();
        try {
            (static function (): void {
                require APPLICATION_PATH . '/vl/interop/fhir/forms/rwanda/send-rwanda.php';
            })();
        } finally {
            ob_end_clean();
        }
    }

    #[RunInSeparateProcess]
    public function testEachSampleSendsItsOwnBundleAndAnEmptyResultIsLeftAlone(): void
    {
        $db = $this->boot();
        self::request($db, 'A', '1200');
        self::request($db, 'B', '');
        self::request($db, 'C', '850');

        $this->runSend();

        $this->assertCount(2, $this->posted, 'A and C are posted, B is not');
        [$forA, $forC] = $this->posted->getArrayCopy();
        $this->assertStringContainsString('EXT-A', $forA);
        $this->assertStringContainsString('EXT-C', $forC);
        $this->assertStringNotContainsString('EXT-A', $forC, "C's bundle must not repeat A's");
        $this->assertStringNotContainsString('EXT-B', $forC);

        $this->assertSame('sent', self::sentState($db, 'A'));
        $this->assertSame('sent', self::sentState($db, 'C'));
        $this->assertNotSame('sent', self::sentState($db, 'B'));
    }

    #[RunInSeparateProcess]
    public function testAHundredEmptyResultsDoNotBlockTheQueue(): void
    {
        $db = $this->boot();
        for ($i = 1; $i <= 100; $i++) {
            self::request($db, sprintf('EMPTY%03d', $i), '');
        }
        self::request($db, 'REAL', '1200');

        $this->runSend();

        $this->assertSame('sent', self::sentState($db, 'REAL'));
        $this->assertCount(1, $this->posted);
        $this->assertStringContainsString('EXT-REAL', $this->posted[0]);
    }

    #[RunInSeparateProcess]
    public function testARejectedSampleIsSentWhateverItsResult(): void
    {
        $db = $this->boot();
        foreach (['R1' => null, 'R2' => '', 'R3' => '1200'] as $code => $result) {
            $id = self::request($db, $code, $result);
            $db->whereEq('vl_sample_id', $id);
            $db->update('form_vl', ['is_sample_rejected' => 'yes', 'result_status' => 4]);
        }

        $this->runSend();

        foreach (['R1', 'R2', 'R3'] as $code) {
            $this->assertSame('sent', self::sentState($db, $code), "$code is sent");
        }
    }

    #[RunInSeparateProcess]
    public function testAStatusFourSampleIsSentWithoutTheRejectedFlag(): void
    {
        $db = $this->boot();
        $id = self::request($db, 'S4', null);
        $db->whereEq('vl_sample_id', $id);
        $db->update('form_vl', ['is_sample_rejected' => 'no', 'result_status' => 4]);

        $this->runSend();

        $this->assertSame('sent', self::sentState($db, 'S4'), 'status 4 alone marks the sample rejected');
        $this->assertCount(1, $this->posted);
        $this->assertStringContainsString('EXT-S4', $this->posted[0]);
    }
}
