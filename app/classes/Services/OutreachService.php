<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SystemException;
use App\Utilities\CollectionArea;
use App\Utilities\DateUtility;

/**
 * Samples collected outside any clinic.
 *
 * One facility named Outreach serves the whole country and every district. It has
 * no district of its own; the sample keeps the district and the place (see
 * CollectionArea). Each Custom Test allows Outreach samples or not. The STS, or a
 * standalone install, creates the facility when an administrator first allows them
 * on a test, and labs receive both with their metadata.
 */
final readonly class OutreachService
{
    private const int PLACE_LENGTH = 255;

    public function __construct(private DatabaseService $db, private CommonService $general)
    {
    }

    /** Whether this Custom Test, or with null any active one, allows Outreach samples. */
    public function isOn(string $testType, ?int $customTestId = null): bool
    {
        if (!CollectionArea::supports($testType)) {
            return false;
        }
        [$which, $params] = $customTestId === null
            ? ["test_status = 'active'", []]
            : ['test_type_id = ?', [$customTestId]];
        return !empty($this->db->rawQueryOne(
            "SELECT test_type_id FROM r_test_types WHERE allow_outreach = 'yes' AND $which LIMIT 1",
            $params
        ));
    }

    /** The Outreach facility, or null when this install has none yet. */
    public function facilityId(): ?int
    {
        $row = $this->db->rawQueryOne(
            "SELECT facility_id FROM facility_details
              WHERE facility_attributes->>'$.outreach' = 'yes'
              ORDER BY facility_id LIMIT 1"
        );
        return empty($row) ? null : (int) $row['facility_id'];
    }

    /**
     * Creates the Outreach facility when there is none, and offers it for this test.
     * Never on a lab's own install: a facility made there would take an id the STS
     * gives to another facility.
     */
    public function setUp(string $testType): void
    {
        if (!CollectionArea::supports($testType) || $this->general->isLISInstance()) {
            return;
        }
        $now = DateUtility::getCurrentDateTime();
        $facilityId = $this->facilityId();
        if ($facilityId === null) {
            $this->db->insert('facility_details', [
                'facility_name' => 'Outreach',
                'vlsm_instance_id' => (string) $this->general->getInstanceId(),
                'facility_type' => 1,
                'facility_attributes' => json_encode(['outreach' => 'yes']),
                'updated_datetime' => $now,
                'status' => 'active',
            ]);
            $facilityId = (int) $this->db->getInsertId();
        } else {
            $this->db->whereEq('facility_id', $facilityId);
            $this->db->whereRaw("status <> 'active'");
            $this->db->update('facility_details', ['status' => 'active', 'updated_datetime' => $now]);
        }

        $offered = $this->db->rawQueryOne(
            'SELECT facility_id FROM health_facilities WHERE facility_id = ? AND test_type = ?',
            [$facilityId, $testType]
        );
        if (empty($offered)) {
            $this->db->insert('health_facilities', [
                'test_type' => $testType,
                'facility_id' => $facilityId,
                'updated_datetime' => $now,
            ]);
        }
    }

    /**
     * What the request form shows. The page has the tick box when any test allows
     * Outreach; the script shows it for those tests only. A saved Outreach sample
     * keeps its tick box after its test stops allowing them.
     *
     * @param array<string, mixed>|null $sample the saved sample, null on a new request
     * @return array{shown: bool, ready: bool, ticked: bool, facilityId: ?int,
     *               provinceId: ?int, districtId: ?int, place: string}
     */
    public function formState(string $testType, ?array $sample = null): array
    {
        $facilityId = $this->facilityId();
        $ticked = $facilityId !== null && (int) ($sample['facility_id'] ?? 0) === $facilityId;
        $districtId = $ticked ? ((int) ($sample['collection_district_id'] ?? 0) ?: null) : null;

        return [
            'shown' => $ticked || ($this->isOn($testType) && ($facilityId === null || $this->isAllowed($facilityId))),
            'ready' => $facilityId !== null,
            'ticked' => $ticked,
            'facilityId' => $facilityId,
            'provinceId' => $districtId === null ? null : $this->provinceOf($districtId),
            'districtId' => $districtId,
            'place' => $ticked ? (string) ($sample['collection_place'] ?? '') : '',
        ];
    }

    /**
     * The posted form with its facility and collection fields settled: the Outreach
     * facility, district and place for an Outreach sample, and neither district nor
     * place for a clinic's sample.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed>|null $sample the saved sample, null on a new request
     * @return array<string, mixed> $post with facilityId, collectionDistrictId and collectionPlace
     */
    public function applyToPost(string $testType, array $post, ?array $sample = null): array
    {
        $post['collectionDistrictId'] = $post['collectionPlace'] = null;
        $facilityId = $this->facilityId();

        if (($post['outreach'] ?? '') !== 'yes') {
            if ($facilityId !== null && (int) ($post['facilityId'] ?? 0) === $facilityId) {
                throw new SystemException(_translate('Tick Outreach (no clinic) and select the district.'), 400);
            }
            return $post;
        }

        $wasOutreach = $facilityId !== null && (int) ($sample['facility_id'] ?? 0) === $facilityId;
        if ($facilityId === null) {
            throw new SystemException(_translate('Outreach is not set up here yet. Sync with the STS and try again.'), 400);
        }
        $customTestId = is_numeric($post['testType'] ?? null) ? (int) $post['testType'] : 0;
        $keepsTest = $wasOutreach && (int) ($sample['test_type'] ?? 0) === $customTestId;
        if (!$keepsTest && !$this->isOn($testType, $customTestId)) {
            throw new SystemException(_translate('This test does not allow Outreach samples. Select the clinic.'), 400);
        }

        $districtId = is_numeric($post['district'] ?? null) ? (int) $post['district'] : 0;
        $keepsDistrict = $wasOutreach && (int) ($sample['collection_district_id'] ?? 0) === $districtId;
        if ($this->provinceOf($districtId) === null || (!$keepsDistrict && $this->isRetired($districtId))) {
            throw new SystemException(_translate('Select the district where the Outreach sample was collected.'), 400);
        }

        $place = is_scalar($post['outreachPlace'] ?? null) ? (string) $post['outreachPlace'] : '';
        $place = FacilitiesService::normalizeFacilityName($place);
        // An "&" is stored as "&amp;", so the text can be longer here than it was typed.
        if (mb_strlen($place) > self::PLACE_LENGTH) {
            throw new SystemException(_translate('The Place of Collection is too long. Shorten it.'), 400);
        }

        $post['facilityId'] = $facilityId;
        // The Outreach facility has no code, and a posted one would be saved on it.
        $post['facilityCode'] = null;
        $post['collectionDistrictId'] = $districtId;
        $post['collectionPlace'] = $place === '' ? null : $place;
        return $post;
    }

    /** Moves the Outreach samples of merged districts to the district that stays. */
    public function moveDistrict(array $fromDistrictIds, int $toDistrictId): void
    {
        $fromDistrictIds = array_values(array_filter(array_map('intval', $fromDistrictIds)));
        if ($fromDistrictIds === [] || $toDistrictId <= 0) {
            return;
        }
        $this->db->whereIn('collection_district_id', $fromDistrictIds);
        $this->db->update('form_generic', ['collection_district_id' => $toDistrictId, 'data_sync' => 0]);
    }

    /** The province of a district, or null when the id is not a district. */
    private function provinceOf(int $districtId): ?int
    {
        $row = $districtId <= 0 ? null : $this->db->rawQueryOne(
            'SELECT CAST(geo_parent AS UNSIGNED) AS province_id FROM geographical_divisions WHERE geo_id = ?',
            [$districtId]
        );
        return ((int) ($row['province_id'] ?? 0)) ?: null;
    }

    /** A district merged into another one, or set to inactive, takes no new samples. */
    private function isRetired(int $districtId): bool
    {
        return $this->db->rawQueryOne(
            "SELECT geo_id FROM geographical_divisions WHERE geo_id = ? AND geo_status = 'inactive'",
            [$districtId]
        ) !== null;
    }

    /** An STS user limited to some facilities gets Outreach only when it is one of them. */
    private function isAllowed(int $facilityId): bool
    {
        $map = (string) ($_SESSION['facilityMap'] ?? '');
        return !$this->general->isSTSInstance() || $map === ''
            || in_array($facilityId, array_map('intval', explode(',', $map)), true);
    }
}
