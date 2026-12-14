<?php

declare(strict_types=1);

namespace App\Interop;

use App\Services\DatabaseService;

/**
 * The database reads and writes of the VL FHIR pages under
 * app/vl/interop/fhir/forms/rwanda/: init (facilities), receive (requests)
 * and send (results).
 *
 * The pages need the FHIR parser library, which a test install does not
 * have. The queries live here so a test can check each one against a real
 * database.
 */
final readonly class RwandaVlFhirStore
{
    public function __construct(private DatabaseService $db)
    {
    }

    /**
     * The facility_fhir_id attribute of a facility, or null when the sample
     * names no facility, the facility does not exist or it has no FHIR id.
     */
    public function facilityFhirId(int|string|null $facilityId): ?string
    {
        if ($facilityId === null || $facilityId === '') {
            return null;
        }
        $this->db->whereEq('facility_id', $facilityId);
        $row = $this->db->getOne('facility_details', 'facility_attributes');
        $attributes = json_decode((string) ($row['facility_attributes'] ?? ''), true);
        $fhirId = is_array($attributes) ? ($attributes['facility_fhir_id'] ?? null) : null;
        return $fhirId === null ? null : (string) $fhirId;
    }

    /**
     * The geographical division with this name under this parent. A state has
     * parent 0.
     */
    public function divisionId(string $name, int $parentId): ?int
    {
        $this->db->whereEq('geo_name', $name);
        $this->db->whereEq('geo_parent', $parentId);
        $row = $this->db->getOne('geographical_divisions', 'geo_id');
        return empty($row) ? null : (int) $row['geo_id'];
    }

    public function countryId(string $iso3): ?int
    {
        $this->db->whereEq('iso3', $iso3);
        $row = $this->db->getOne('r_countries', 'id');
        return empty($row) ? null : (int) $row['id'];
    }

    public function sampleTypeId(string $sampleName): ?int
    {
        $this->db->whereEq('sample_name', $sampleName);
        $row = $this->db->getOne('r_vl_sample_type', 'sample_id');
        return empty($row) ? null : (int) $row['sample_id'];
    }

    public function hasSample(string $uniqueId): bool
    {
        $this->db->whereEq('unique_id', $uniqueId);
        return !empty($this->db->getOne('form_vl', 'vl_sample_id'));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function facilityByName(string $facilityName): ?array
    {
        $this->db->whereEq('facility_name', $facilityName);
        $row = $this->db->getOne('facility_details');
        return empty($row) ? null : $row;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateFacility(int $facilityId, array $data): void
    {
        $this->db->whereEq('facility_id', $facilityId);
        $this->db->update('facility_details', $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateSample(int $vlSampleId, array $data): void
    {
        $this->db->whereEq('vl_sample_id', $vlSampleId);
        $this->db->update('form_vl', $data);
    }
}
