<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Interop\RwandaVlFhirStore;
use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The queries of the VL FHIR init, receive and send pages, against a real
 * database (App\Interop\RwandaVlFhirStore).
 *
 * Every lookup has a decoy row stored before the row it must find. A lookup
 * that loses one of its conditions returns the decoy. Every update has a
 * neighbour row, which it must leave as it was.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
#[RunTestsInSeparateProcesses]
final class RwandaVlFhirStoreTest extends TestCase
{
    private DatabaseService $db;
    private RwandaVlFhirStore $store;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database('intelis_rwanda_vl_fhir_store_test'), [
            'r_sample_status', 'facility_details', 'geographical_divisions', 'r_countries', 'r_vl_sample_type',
            'form_vl',
        ]);
        foreach (range(1, 12) as $statusId) {
            $this->db->insert('r_sample_status', [
                'status_id' => $statusId, 'status_name' => "Status $statusId", 'status' => 'active',
            ]);
        }
        $this->store = new RwandaVlFhirStore($this->db);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $attributes */
    private function facility(int $id, string $name, array $attributes = []): void
    {
        $this->db->insert('facility_details', [
            'facility_id' => $id, 'facility_name' => $name, 'facility_type' => 1, 'status' => 'active',
            'facility_attributes' => $attributes === [] ? null : json_encode($attributes),
        ]);
    }

    /** @return array<string, mixed> */
    private function row(string $table, string $key, int $id): array
    {
        return $this->db->rawQueryOne("SELECT * FROM $table WHERE $key = ?", [$id]) ?: [];
    }

    public function testADivisionIsFoundByItsNameUnderItsParent(): void
    {
        $divisions = [
            [1, 'Kigali', 5],   // a district of another state, with the state's name
            [2, 'North', 0],    // another state
            [3, 'Kigali', 0],
            [4, 'Gasabo', 2],   // the same district name in another state
            [5, 'Gasabo', 3],
        ];
        foreach ($divisions as [$id, $name, $parent]) {
            $this->db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }

        self::assertSame(3, $this->store->divisionId('Kigali', 0));
        self::assertSame(5, $this->store->divisionId('Gasabo', 3));
        self::assertNull($this->store->divisionId('Gasabo', 0));
        self::assertNull($this->store->divisionId('South', 0));
    }

    public function testACountryIsFoundByItsIso3Code(): void
    {
        $this->db->rawQuery(
            "INSERT INTO r_countries (id, iso_name, iso2, iso3, numeric_code)
             VALUES (1, 'Kenya', 'KE', 'KEN', 404), (2, 'Uganda', 'UG', 'UGA', 800)"
        );

        self::assertSame(2, $this->store->countryId('UGA'));
        self::assertNull($this->store->countryId('TZA'));
    }

    public function testASampleTypeIsFoundByItsName(): void
    {
        foreach ([1 => 'Plasma', 2 => 'venous-blood'] as $id => $name) {
            $this->db->insert('r_vl_sample_type', ['sample_id' => $id, 'sample_name' => $name, 'status' => 'active']);
        }

        self::assertSame(2, $this->store->sampleTypeId('venous-blood'));
        self::assertNull($this->store->sampleTypeId('DBS'));
    }

    public function testASampleIsKnownOnlyByItsOwnUniqueId(): void
    {
        $this->db->insert('form_vl', ['vl_sample_id' => 1, 'unique_id' => 'FHIR::100', 'result_status' => 6]);

        self::assertTrue($this->store->hasSample('FHIR::100'));
        self::assertFalse($this->store->hasSample('FHIR::200'));
    }

    public function testAFacilityIsFoundByItsName(): void
    {
        $this->facility(1, 'Decoy');
        $this->facility(2, 'CODE-7');

        self::assertSame(2, (int) ($this->store->facilityByName('CODE-7')['facility_id'] ?? 0));
        self::assertNull($this->store->facilityByName('CODE-8'));
    }

    public function testAFacilityUpdateChangesOnlyThatFacility(): void
    {
        $this->facility(1, 'Neighbour');
        $this->facility(2, 'Posted');
        $neighbour = $this->row('facility_details', 'facility_id', 1);

        $this->store->updateFacility(2, ['facility_code' => 'CODE-7']);

        self::assertSame('CODE-7', $this->row('facility_details', 'facility_id', 2)['facility_code']);
        self::assertSame($neighbour, $this->row('facility_details', 'facility_id', 1));
    }

    public function testASampleUpdateChangesOnlyThatSample(): void
    {
        $this->db->insert('form_vl', ['vl_sample_id' => 1, 'unique_id' => 'FHIR::100', 'result_status' => 6]);
        $this->db->insert('form_vl', ['vl_sample_id' => 2, 'unique_id' => 'FHIR::200', 'result_status' => 6]);
        $neighbour = $this->row('form_vl', 'vl_sample_id', 1);

        $this->store->updateSample(2, ['result_sent_to_source' => 'sent']);

        self::assertSame('sent', $this->row('form_vl', 'vl_sample_id', 2)['result_sent_to_source']);
        self::assertSame($neighbour, $this->row('form_vl', 'vl_sample_id', 1));
    }

    /**
     * A sample with no lab, or a lab without a FHIR id, has none. Without the
     * check, a sample naming no lab stopped the send for every sample after it.
     */
    public function testAFacilityFhirIdIsThatFacilitysOwn(): void
    {
        $this->facility(1, 'Decoy', ['facility_fhir_id' => 'fhir-decoy']);
        $this->facility(2, 'Lab', ['facility_fhir_id' => 'fhir-lab']);
        $this->facility(3, 'No FHIR id');

        self::assertSame('fhir-lab', $this->store->facilityFhirId(2));
        self::assertSame('fhir-lab', $this->store->facilityFhirId('2'));
        self::assertNull($this->store->facilityFhirId(3));
        self::assertNull($this->store->facilityFhirId(9));
        self::assertNull($this->store->facilityFhirId(null));
        self::assertNull($this->store->facilityFhirId(''));
    }
}
