<?php

namespace App\Services;

use App\Utilities\OutputEscapeUtility;
use App\Utilities\DateUtility;
use App\Utilities\MemoUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

final class FacilitiesService
{
    private array $facilityTypeTableList = [
        1 => "health_facilities",
        2 => "testing_labs",
        3 => "health_facilities",
    ];

    /** The TB platforms a testing lab can pick in its facility settings. */
    public const array TB_PLATFORMS = ['microscopy', 'xpert', 'lam'];

    protected string $table = 'facility_details';

    public function __construct(protected DatabaseService $db)
    {
    }

    public function getAllFacilities($facilityType = null, $onlyActive = true): mixed
    {
        return MemoUtility::remember(function () use ($facilityType, $onlyActive) {

            $this->db->orderBy("facility_name", "asc");

            if (!empty($facilityType)) {
                $this->db->whereEq("facility_type", $facilityType);
            }

            if ($onlyActive) {
                $this->db->whereEq('status', 'active');
            }

            return $this->db->get("facility_details");
        });
    }

    /**
     * The labs results may be imported for. An operator of one lab on a server shared
     * by many labs imports only for that lab: the lab chosen decides which samples
     * the results reach.
     */
    public function getFacilitiesForResultUpload($testType): mixed
    {
        $labs = $this->allFacilitiesForResultUpload($testType) ?: [];
        $general = ContainerRegistry::get(CommonService::class);
        if ($general->isCloudLisNonAdmin()) {
            $ownLabId = (int) $general->getOwnLabId();
            $labs = array_values(array_filter(
                $labs,
                static fn(array $lab): bool => (int) $lab['facility_id'] === $ownLabId
            ));
        }
        return $labs;
    }

    /** Whether results may be imported for $labId by this user. */
    public function canUploadResultsFor(string $testType, mixed $labId): bool
    {
        foreach ($this->getFacilitiesForResultUpload($testType) as $lab) {
            if ((string) $lab['facility_id'] === trim((string) $labId)) {
                return true;
            }
        }
        return false;
    }

    private function allFacilitiesForResultUpload($testType): mixed
    {
        return MemoUtility::remember(function () use ($testType) {

            $fQuery = 'SELECT * FROM facility_details as f
            INNER JOIN testing_labs as t ON t.facility_id=f.facility_id
            WHERE t.test_type = ?
                AND f.facility_type=2
                AND (f.facility_attributes->>"$.allow_results_file_upload" = "yes"
                    OR f.facility_attributes->>"$.allow_results_file_upload" IS NULL)
            ORDER BY f.facility_name ASC';
            return $this->db->rawQuery($fQuery, [$testType]);
        });
    }


    public function getFacilityName($facilityId)
    {
        if (!empty($facilityId)) {
            $this->db->whereEq("facility_id", $facilityId);
        }
        return $this->db->getValue("facility_details", "facility_name");
    }

    public function getFacilityById($facilityId)
    {
        if (!empty($facilityId)) {
            $this->db->whereEq("facility_id", $facilityId);
        }
        return $this->db->getOne("facility_details");
    }

    public function getFacilityByAttribute($attributeName, $attributeValue)
    {
        $fQuery = "SELECT * FROM facility_details as f
                    WHERE f.facility_attributes->>\"$.$attributeName\" = ?
                    AND f.facility_attributes->>\"$.$attributeName\" is NOT NULL";

        return $this->db->rawQueryOne($fQuery, [$attributeValue]);
    }

    /**
     * A facility name as it should be stored and compared: every run of
     * whitespace (tabs, line breaks, non-breaking spaces) becomes one space,
     * and none at either end.
     */
    public static function normalizeFacilityName(?string $facilityName): string
    {
        $name = (string) $facilityName;
        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $name) ?? $name);
    }

    /**
     * Whether another facility already has this name in the same province and
     * district. The same name may be used in a different province/district.
     * Case and accents are ignored by the column collation; surrounding and
     * repeated spaces are ignored here. A missing province or district matches
     * only facilities that are also missing it.
     *
     * @param int|null $excludeFacilityId Skip this facility (for edits).
     */
    public function isFacilityNameTakenInArea(string $facilityName, $stateId, $districtId, ?int $excludeFacilityId = null): bool
    {
        $name = self::normalizeFacilityName($facilityName);
        if ($name === '') {
            return false;
        }
        $stateId = (is_numeric($stateId) && (int) $stateId > 0) ? (int) $stateId : null;
        $districtId = (is_numeric($districtId) && (int) $districtId > 0) ? (int) $districtId : null;

        // Stored names can carry tabs, line breaks or non-breaking spaces (imports,
        // copy-paste). MySQL's TRIM() strips only plain spaces, so a stored
        // "\tMAMAN WA HURUMA" slipped past it: every kind of whitespace is folded
        // to one space on both sides before comparing.
        $sql = "SELECT 1 FROM facility_details
                WHERE TRIM(REGEXP_REPLACE(facility_name, '[[:space:]\\\\x{00A0}]+', ' ')) = ?
                  AND facility_state_id <=> ?
                  AND facility_district_id <=> ?";
        $params = [$name, $stateId, $districtId];
        if (!empty($excludeFacilityId)) {
            $sql .= " AND facility_id != ?";
            $params[] = $excludeFacilityId;
        }
        return !empty($this->db->rawQueryOne($sql . " LIMIT 1", $params));
    }

    /**
     * Build a short, human-readable facility code from a facility name and make
     * it unique against existing facility_details.facility_code values
     * (the column carries a UNIQUE index, so callers must persist what this returns).
     *
     * The result is strictly uppercase Latin letters (A-Z) -- no digits, accents or
     * symbols -- so on STS the "-<code>" sample-code postfix never blurs into the
     * trailing numeric sequence. Heuristics, in order:
     *   1. Single word      -> first 3 letters                 ("Kinshasa" -> KIN)
     *   2. Multi-word       -> initial of each word, but short
     *      all-caps tokens are kept whole as acronyms          ("CH Monkole" -> CHM,
     *                                                            "National Reference Lab" -> NRL)
     *   3. Still under 3    -> padded from the first word       ("Saint Mary" -> SMA)
     *   4. Nothing usable   -> letters-only hash of the name    (non-latin / empty names)
     *
     * Capped at $maxLen (default 4). On collision a letter-only suffix is appended
     * (A..Z, then AA..ZZ) while keeping the total within $maxLen ("NRL" -> "NRLA").
     *
     * @param int|null $excludeFacilityId Skip this facility when checking uniqueness (for edits).
     */
    public function generateFacilityCode(string $facilityName, ?int $excludeFacilityId = null, int $maxLen = 4): string
    {
        $base = $this->buildFacilityCodeCandidate($facilityName, $maxLen);
        if ($base === '') {
            // Last-ditch: derive letters-only from a non-cryptographic hash of
            // the name (no digits/symbols). xxh128 keeps the 0-9a-f charset the
            // strtr mapping relies on; this is code generation, not security.
            $base = substr(strtr(hash('xxh128', $facilityName), '0123456789abcdef', 'ABCDEFGHIJKLMNOP'), 0, $maxLen);
        }
        return $this->ensureUniqueFacilityCode($base, $excludeFacilityId, $maxLen);
    }

    /**
     * Column headings of the bulk facility upload sheet, in column order (A-L).
     * The facility export writes this same layout so an export can be edited
     * and uploaded again as-is.
     */
    public static function bulkUploadHeadings(): array
    {
        return [
            _translate("Facility Name") . '*',
            _translate("Facility Code"),
            _translate("External Facility Code"),
            _translate("Province/State") . '*',
            _translate("District/County") . '*',
            _translate("Facility Type") . '* (1 - ' . _translate("Health Facility") . ', 2 - ' . _translate("Testing Lab") . ', 3 - ' . _translate("Collection Site") . ')',
            _translate("Address"),
            _translate("Email"),
            _translate("Phone Number"),
            _translate("Latitude"),
            _translate("Longitude"),
            _translate("Status") . ' (active/inactive)',
        ];
    }

    /**
     * Normalise a user-entered or imported facility code to plain uppercase
     * alphanumerics plus hyphen (A-Z, 0-9, "-"). Accents are folded (É -> E),
     * spaces and every other symbol are dropped, runs of hyphens are collapsed
     * to a single "-", and leading/trailing hyphens are stripped (including any
     * left dangling by length truncation). Returns '' when nothing usable remains.
     *
     * Digits are kept on purpose: facility codes legitimately contain them
     * (e.g. "CSL2", "FAC001", "102207"). Stripping them silently corrupts or
     * blanks an edited code, and distinct codes like "ABC1"/"ABC2" would fold
     * to the same "ABC" and collide under the UNIQUE index, making the save
     * fail. Hyphen is allowed for codes like "ABC-1"; the sample-code postfix
     * is itself hyphen-delimited ("...-<code>") but split from the right, so an
     * internal hyphen never blurs the boundary. Auto-generated codes stay
     * letters-only via generateFacilityCode().
     */
    public function sanitizeFacilityCode(?string $code, int $maxLen = 32): string
    {
        $code = $this->foldLatinAccents((string) $code);
        $code = preg_replace('/[^A-Za-z0-9-]/', '', $code) ?? '';
        $code = preg_replace('/-{2,}/', '-', $code) ?? '';   // collapse "--" -> "-"
        $code = trim($code, '-');                            // no leading/trailing hyphen
        $code = substr(strtoupper($code), 0, $maxLen);
        return trim($code, '-');                             // truncation may leave a trailing "-"
    }

    /**
     * Fold common Latin accents to ASCII so francophone/lusophone names (Hôpital,
     * Général, São) tokenise on word boundaries instead of on the accented letter.
     */
    private function foldLatinAccents(string $text): string
    {
        return strtr($text, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ç' => 'c', 'ñ' => 'n',
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ç' => 'C', 'Ñ' => 'N',
        ]);
    }

    private function buildFacilityCodeCandidate(string $name, int $maxLen): string
    {
        $name = $this->foldLatinAccents(trim($name));
        if ($name === '') {
            return '';
        }

        // Split on anything that isn't a Latin letter (digits/symbols are not allowed in codes).
        $words = preg_split('/[^A-Za-z]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Drop common filler words, but never empty the list entirely.
        $stopWords = ['of', 'the', 'and', 'for', 'de', 'des', 'du', 'la', 'le', 'les'];
        $words = array_values(array_filter(
            $words,
            static fn($w) => !in_array(strtolower($w), $stopWords, true)
        )) ?: $words;

        if ($words === []) {
            return '';
        }

        if (count($words) === 1) {
            return strtoupper(substr($words[0], 0, 3));
        }

        $code = '';
        foreach ($words as $word) {
            // Keep short all-caps tokens whole (e.g. "CH", "NRL"); otherwise take the initial.
            $code .= (preg_match('/^[A-Z]{2,4}$/', $word) === 1) ? $word : substr($word, 0, 1);
            if (strlen($code) >= $maxLen) {
                break;
            }
        }
        $code = strtoupper($code);

        // Pad from the first word if the initials came out too short ("Saint Mary" -> "SM" -> "SMA").
        if (strlen($code) < 3) {
            $code = strtoupper(substr($code . substr($words[0], 1), 0, 3));
        }

        return substr($code, 0, $maxLen);
    }

    private function ensureUniqueFacilityCode(string $base, ?int $excludeFacilityId, int $maxLen): string
    {
        $base = substr($base, 0, $maxLen);
        if ($base !== '' && !$this->facilityCodeExists($base, $excludeFacilityId)) {
            return $base;
        }

        // On collision append a letter-only suffix (A..Z, then AA..ZZ) so the code stays
        // purely alphabetic, trimming the base so the whole code stays within $maxLen.
        $letters = range('A', 'Z');
        foreach ($letters as $l1) {
            $candidate = substr($base, 0, max(1, $maxLen - 1)) . $l1;
            if (!$this->facilityCodeExists($candidate, $excludeFacilityId)) {
                return $candidate;
            }
        }
        foreach ($letters as $l1) {
            foreach ($letters as $l2) {
                $candidate = substr($base, 0, max(1, $maxLen - 2)) . $l1 . $l2;
                if (!$this->facilityCodeExists($candidate, $excludeFacilityId)) {
                    return $candidate;
                }
            }
        }

        // Extremely unlikely safety net (letters-only, non-cryptographic hash
        // of the base). xxh128 preserves the 0-9a-f charset for the strtr map.
        return substr(strtr(hash('xxh128', $base . microtime()), '0123456789abcdef', 'ABCDEFGHIJKLMNOP'), 0, $maxLen);
    }

    private function facilityCodeExists(string $code, ?int $excludeFacilityId): bool
    {
        $sql = "SELECT 1 FROM facility_details WHERE facility_code = ?";
        $params = [$code];
        if (!empty($excludeFacilityId)) {
            $sql .= " AND facility_id != ?";
            $params[] = $excludeFacilityId;
        }
        $sql .= " LIMIT 1";
        return !empty($this->db->rawQueryOne($sql, $params));
    }

    public function getTestingPoints($facilityId)
    {

        if (empty($facilityId)) {
            return null;
        }

        return MemoUtility::remember(function () use ($facilityId) {

            $response = null;
            $this->db->whereEq("facility_id", $facilityId);
            $testingPointsJson = $this->db->getValue($this->table, 'testing_points');
            if ($testingPointsJson) {
                $response = json_decode($testingPointsJson, true);
            }
            return $response;
        });
    }

    public function getUserFacilityMap($userId): mixed
    {
        if (empty($userId)) {
            return null;
        }

        // Self lookups can reuse the session-cached scope map.
        $isSelf = session_status() !== PHP_SESSION_NONE && $userId == ($_SESSION['userId'] ?? null);

        // A lab user's work is scoped by lab, never by facility: the facility map
        // is for collection sites. Rows kept from before cloud-LIS are ignored.
        // An admin keeps a map, which can limit an STS admin to a region, and an
        // API user keeps one, which scopes the app API.
        if ($isSelf && ContainerRegistry::get(CommonService::class)->isLabUserSession()) {
            $_SESSION['facilityMap'] = null;
            return null;
        }

        if ($isSelf && isset($_SESSION['facilityMap'])) {
            return $_SESSION['facilityMap'];
        }

        // Explicit, deterministic cache key so the mapping can be invalidated
        // by clearUserFacilityMapCache() the moment it is edited (otherwise a
        // saved change appears "not persisted" until the cache TTL lapses).
        $userfacilityMap = MemoUtility::memo(
            self::userFacilityMapCacheKey($userId),
            function () use ($userId) {
                $this->db->whereEq("user_id", $userId);
                $response = $this->db->getValue("user_facility_map", "facility_id", null);
                if ($this->db->count > 0) {
                    // Normalize to a clean CSV of positive integer facility ids at the
                    // source so every consumer (login session, grid + manifest lab
                    // scoping) can interpolate it safely without re-sanitizing.
                    $facilityIds = array_values(array_filter(array_map('intval', (array) $response)));
                    return $facilityIds !== [] ? implode(",", $facilityIds) : null;
                }
                return null;
            }
        );

        if ($isSelf) {
            $_SESSION['facilityMap'] = $userfacilityMap;
        }

        return $userfacilityMap;
    }

    /**
     * The facilities this user is mapped to, as stored: what the user edit page
     * shows and saves. Unlike getUserFacilityMap(), never the session's map, which
     * a lab user signs in without while their stored map still scopes the app API.
     */
    public function getStoredFacilityMap(string $userId): ?string
    {
        $ids = array_values(array_filter(array_map(
            'intval',
            array_column($this->db->rawQuery('SELECT facility_id FROM user_facility_map WHERE user_id = ?', [$userId]) ?: [], 'facility_id')
        )));
        return $ids !== [] ? implode(',', $ids) : null;
    }

    private static function userFacilityMapCacheKey($userId): string
    {
        return 'user_facility_map_' . hash('sha256', (string) $userId);
    }

    /**
     * Invalidate every cache layer for a user's facility map after it is
     * edited, so the next read reflects the DB immediately. Covers the
     * cross-request file cache, the in-request memo, and (for self-edits)
     * the session-cached scope map used for data isolation.
     */
    public function clearUserFacilityMapCache($userId): void
    {
        if (empty($userId)) {
            return;
        }

        MemoUtility::forget(self::userFacilityMapCacheKey($userId));

        if (session_status() !== PHP_SESSION_NONE && $userId == ($_SESSION['userId'] ?? null)) {
            unset($_SESSION['facilityMap']);
            // Re-derive fresh so lab-scoping that reads the session copy stays correct.
            $this->getUserFacilityMap($userId);
        }
    }


    /**
     * The TB platforms saved for $labId in its facility settings. A lab with
     * none saved, or no lab, gets every platform, so the TB forms show them all.
     *
     * @return list<string>
     */
    public function getTbPlatforms(int $labId): array
    {
        if ($labId > 0) {
            $row = $this->db->whereEq('facility_id', $labId)
                ->whereEq('test_type', 'tb')
                ->getOne('testing_labs', 'attributes');
            $saved = json_decode((string) ($row['attributes'] ?? ''), true);
            $platforms = is_array($saved) ? (array) ($saved['platforms'] ?? []) : [];
            $platforms = array_values(array_intersect(self::TB_PLATFORMS, $platforms));
            if ($platforms !== []) {
                return $platforms;
            }
        }

        return self::TB_PLATFORMS;
    }

    /**
     * The attributes JSON for a lab's TB row from the platforms picked on the
     * facility form, or null when none were picked.
     */
    public static function tbPlatformAttributes(mixed $picked): ?string
    {
        $platforms = array_values(array_intersect(self::TB_PLATFORMS, is_array($picked) ? $picked : []));

        return $platforms === [] ? null : json_encode(['platforms' => $platforms]);
    }

    public function getTestingLabFacilityMap($labId)
    {
        if (empty($labId)) {
            return null;
        }

        return MemoUtility::remember(function () use ($labId): string|array|null|int|float|false {
            $this->db->whereEq("vl_lab_id", $labId);
            $fMapResult = $this->db->getValue('testing_lab_health_facilities_map', 'facility_id', null);

            if (!empty($fMapResult)) {
                //$fMapResult = array_map('current', $fMapResult);
                $fMapResult = implode(",", $fMapResult);
            }

            return $fMapResult;
        });
    }



    // $testType = vl, eid, covid19 or any other tests that might be there.
    // Default $testType is null and returns all facilities
    // $byPassFacilityMap = true -> bypass facility map check, false -> do not bypass facility map check
    // $condition = WHERE condition (for eg. "facility_state = 1")
    // $allColumns = (false -> only facility_id and facility_name, true -> all columns)
    // $onlyActive = true/false
    public function getHealthFacilities($testType = null, $byPassFacilityMap = false, $allColumns = false, $condition = [], $onlyActive = true, $userId = null)
    {
        $userId ??= null;
        if (isset($_SESSION['userId']) && $userId === null) {
            $userId ??= $_SESSION['userId'];
        }
        if (!$byPassFacilityMap && !empty($userId)) {
            $facilityMap = $this->getUserFacilityMap($userId);
            if (!empty($facilityMap)) {
                $this->db->whereRaw("`facility_id` IN ($facilityMap)");
            }
        }

        if (!empty($testType)) {
            // Facilities set up for this test.
            $this->db->whereRaw(
                'facility_id IN (SELECT facility_id FROM health_facilities WHERE test_type = ?)',
                [(string) $testType]
            );
        }

        if ($onlyActive) {
            $this->db->whereEq('status', 'active');
        }

        if (!empty($condition)) {
            $condition = is_array($condition) ? $condition : [$condition];
            foreach ($condition as $cond) {
                // A condition the caller wrote, such as "facility_id = 5". In
                // parentheses, so an OR in it stays inside.
                $this->db->whereRaw((string) $cond);
            }
        }

        $this->db->orderBy("facility_name", "asc");

        if ($allColumns) {
            return $this->db->get("facility_details");
        } else {

            $response = [];

            $results = $this->db->get("facility_details", null, "facility_id,facility_name,facility_district");

            foreach ($results as $row) {
                $response[$row['facility_id']] = $row['facility_name'];
            }
            return self::addDistrictToRepeatedNames($response, array_column($results, 'facility_district', 'facility_id'));
        }
    }


    public function updateFacilitySyncTime($facilityIds, $currentDateTime = null): void
    {
        $currentDateTime ??= DateUtility::getCurrentDateTime();
        if (!empty($facilityIds)) {
            $facilityIds = array_unique(array_filter($facilityIds));
            $sql = 'UPDATE facility_details
                        SET facility_attributes = JSON_SET(COALESCE(facility_attributes, "{}"), "$.remoteRequestsSync", ?, "$.vlRemoteRequestsSync", ?)
                        WHERE facility_id IN (' . implode(",", $facilityIds) . ')';
            $this->db->rawQuery($sql, [$currentDateTime, $currentDateTime]);
        }
    }


    // $testType = vl, eid, covid19 or any other tests that might be there.
    // Default $testType is null and returns all facilities with type=2 (testing site)
    // $byPassFacilityMap = true -> bypass faciliy map check, false -> do not bypass facility map check
    // For testing labs we usually want to show all so we bypass = true by default
    // $condition = WHERE condition (for eg. "facility_state = 1")
    // $allColumns = (false -> only facility_id and facility_name, true -> all columns)
    // $onlyActive = true/false
    /**
     * @param int|string|null $alwaysIncludeLabId A lab to keep in the list even when
     *        $onlyActive would drop it. Pass the lab already stored on the record an
     *        edit form is rendering: deactivating a lab must not make it vanish from
     *        the forms of samples still assigned to it. When it does vanish, the
     *        select falls back to its placeholder and the field -- which is required
     *        -- forces the user to pick some OTHER lab merely to save, silently
     *        reassigning the sample. Appended after the sorted active labs.
     *        It is kept whether or not it is still active, set up for $testType,
     *        inside the user's facility map or matching $condition: the record holds
     *        it either way, and the form must be able to show and keep it. It must
     *        still be a testing lab (facility_type 2). Pass only the lab stored on
     *        the record, never a value from the request.
     */
    public function getTestingLabs($testType = null, $byPassFacilityMap = true, $allColumns = false, $condition = [], $onlyActive = true, $userId = null, $alwaysIncludeLabId = null)
    {
        $userId ??= null;
        if (isset($_SESSION['userId']) && $userId === null) {
            $userId ??= $_SESSION['userId'];
        }
        if (!$byPassFacilityMap && !empty($userId)) {
            $facilityMap = $this->getUserFacilityMap($userId);
            if (!empty($facilityMap)) {
                $this->db->whereRaw("`facility_id` IN ($facilityMap)");
            }
        }

        if (!empty($testType)) {
            // Facilities set up for this test.
            $this->db->whereRaw(
                'facility_id IN (SELECT facility_id FROM testing_labs WHERE test_type = ?)',
                [(string) $testType]
            );
        }

        if ($onlyActive) {
            $this->db->whereEq('status', 'active');
        }

        if (!empty($condition)) {
            $condition = is_array($condition) ? $condition : [$condition];
            foreach ($condition as $cond) {
                // A condition the caller wrote, such as "facility_id = 5". In
                // parentheses, so an OR in it stays inside.
                $this->db->whereRaw((string) $cond);
            }
        }

        $this->db->whereEq('facility_type', 2);
        $this->db->orderBy("facility_name", "asc");

        $keepLabId = (int) ($alwaysIncludeLabId ?? 0);

        if ($allColumns) {
            $labs = $this->db->get("facility_details");
            if ($keepLabId > 0 && !in_array($keepLabId, array_column($labs, 'facility_id'))) {
                $missing = $this->db->rawQueryOne(
                    "SELECT * FROM facility_details WHERE facility_id = ? AND facility_type = 2",
                    [$keepLabId]
                );
                if (!empty($missing)) {
                    $labs[] = $missing;
                }
            }
            return $labs;
        }

        $response = [];
        $results = $this->db->get("facility_details", null, "facility_id,facility_name,facility_district");
        $districts = [];
        foreach ($results as $row) {
            $response[$row['facility_id']] = $row['facility_name'];
            $districts[$row['facility_id']] = $row['facility_district'];
        }
        if ($keepLabId > 0 && !isset($response[$keepLabId])) {
            $missing = $this->db->rawQueryOne(
                "SELECT facility_id, facility_name, facility_district FROM facility_details WHERE facility_id = ? AND facility_type = 2",
                [$keepLabId]
            );
            if (!empty($missing['facility_id'])) {
                $response[$missing['facility_id']] = $missing['facility_name'];
                $districts[$missing['facility_id']] = $missing['facility_district'];
            }
        }
        return self::addDistrictToRepeatedNames($response, $districts);
    }

    public function getOrCreateProvince(string $provinceName, ?string $provinceCode = null): int
    {
        return MemoUtility::remember(function () use ($provinceName, $provinceCode) {
            // check if there is a province matching the input params, if yes then return province id
            // geo_parent = 0: a district sharing the name is not the province.
            $this->db->whereEq('geo_name', $provinceName)->whereEq('geo_parent', 0);
            if ($provinceCode != "") {
                $this->db->whereEq('geo_code', $provinceCode);
            }
            $provinceInfo = $this->db->getOne('geographical_divisions');

            if (isset($provinceInfo['geo_id']) && $provinceInfo['geo_id'] != "") {
                return $provinceInfo['geo_id'];
            } else {


                // if not then insert and return the new province id
                $data = ['geo_name' => $provinceName, 'geo_status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
                $this->db->insert('geographical_divisions', $data);
                // Read the id before activityLog() inserts its own row and replaces it.
                $geoId = (int) $this->db->getInsertId();

                /** @var CommonService $general */
                $general = ContainerRegistry::get(CommonService::class);
                $general->activityLog('add-province', ($_SESSION['userName'] ?? '') . " added a new province $provinceName", 'geographical-divisions');

                return $geoId;
            }
        });
    }

    /**
     * The distinct district names of the facilities in a state, as rows with a
     * facility_district key. The state name comes from a stored facility row, so
     * it is bound: one with an apostrophe used to break the forms that asked.
     *
     * @return list<array{facility_district: ?string}>
     */
    public function getDistrictNamesInState(?string $stateName, bool $activeOnly = true): array
    {
        return $this->db->rawQuery(
            'SELECT DISTINCT facility_district FROM facility_details WHERE facility_state = ?'
            . ($activeOnly ? " AND status='active'" : ''),
            [(string) $stateName]
        );
    }

    public function getOrCreateDistrict(?string $districtName, ?string $districtCode = null, ?int $provinceId = null): int
    {
        return MemoUtility::remember(function () use ($districtName, $districtCode, $provinceId) {
            // check if there is a district matching the input params, if yes then return province id
            $this->db->whereEq('geo_name', (string) $districtName)->whereEq('geo_parent', (int) $provinceId);
            if ($districtCode != "") {
                $this->db->whereEq('geo_code', $districtCode);
            }
            $districtInfo = $this->db->getOne('geographical_divisions');

            if (isset($districtInfo['geo_id']) && $districtInfo['geo_id'] != "") {
                return $districtInfo['geo_id'];
            } else {
                // if not then insert and return the new province id
                $data = ['geo_name' => $districtName, 'geo_parent' => $provinceId, 'geo_status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
                $this->db->insert('geographical_divisions', $data);
                // Read the id before activityLog() inserts its own row and replaces it.
                $geoId = (int) $this->db->getInsertId();

                /** @var CommonService $general */
                $general = ContainerRegistry::get(CommonService::class);
                $general->activityLog('add-district', ($_SESSION['userName'] ?? '') . " added a new district $districtName", 'geographical-divisions');

                return $geoId;
            }
        });
    }

    /**
     * Two facilities may share a name when they sit in different districts.
     * Where a name appears more than once in a list, add the district so the
     * user can tell them apart: "Health Centre A (North)". Names that appear
     * once, and repeated names without a district, are left as they are.
     *
     * @param array<int|string, ?string> $names     facility_id => facility_name
     * @param array<int|string, ?string> $districts facility_id => facility_district
     * @return array<int|string, ?string> facility_id => label, in the same order
     */
    public static function addDistrictToRepeatedNames(array $names, array $districts): array
    {
        $counts = array_count_values(array_map(
            static fn($name): string => mb_strtolower(trim((string) $name)),
            $names
        ));
        foreach ($names as $id => $name) {
            $district = trim((string) ($districts[$id] ?? ''));
            if ($district !== '' && $counts[mb_strtolower(trim((string) $name))] > 1) {
                $names[$id] = "$name ($district)";
            }
        }
        return $names;
    }

    /**
     * The facility ids in a user's facility map: a comma-separated string or a
     * list. Anything that is not a whole number is dropped.
     *
     * @return list<int>
     */
    private static function facilityMapIds(string|int|array $facilityMap): array
    {
        $values = is_array($facilityMap) ? $facilityMap : explode(',', (string) $facilityMap);
        $ids = [];
        foreach ($values as $value) {
            $value = trim((string) $value);
            if (ctype_digit($value) && (int) $value > 0) {
                $ids[] = (int) $value;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * The ON clause that joins a facility (alias f) to its contact person (alias u).
     * The contact is a user, so the lab scope for users applies: a cloud-LIS
     * operator gets no name for another lab's user. The facility still matches.
     */
    public function contactPersonJoin(): string
    {
        $scope = trim(ContainerRegistry::get(CommonService::class)->labAdminScopeWhere('testing_lab_id', 'u'));
        return 'u.user_id=f.contact_person' . ($scope === '' ? '' : " AND $scope");
    }

    public function getFacilitiesDropdown($testType, $facilityType, $provinceName = null, $districtRequested = null, $option = null, $comingFromUser = null): string
    {
        // The list is cached across requests, keyed by what the closure uses. The
        // user's facility map and lab scope are among those, so users mapped to
        // different facilities or labs never share a cached list.
        $facilityMap = $_SESSION['facilityMap'] ?? null;
        $facilityIds = empty($facilityMap) ? null : self::facilityMapIds($facilityMap);
        $contactJoin = $this->contactPersonJoin();

        return MemoUtility::remember(function () use ($testType, $facilityType, $provinceName, $districtRequested, $option, $comingFromUser, $facilityIds, $contactJoin) {
            $facilityTypeTable = $this->facilityTypeTableList[$facilityType];

            $this->db->whereEq("f.status", 'active');
            $this->db->orderBy("f.facility_name", "ASC");

            if (!empty($provinceName)) {
                if (is_numeric($provinceName)) {
                    $this->db->whereEq("f.facility_state_id", $provinceName);
                } else {
                    $this->db->whereEq("f.facility_state", $provinceName);
                }
            }

            if (!empty($districtRequested)) {
                if (is_numeric($districtRequested)) {
                    $this->db->whereEq("f.facility_district_id", $districtRequested);
                } else {
                    $this->db->whereEq("f.facility_district", $districtRequested);
                }
            }
            $this->db->leftJoin("user_details u", $contactJoin);
            $this->db->innerJoin("$facilityTypeTable h", "h.facility_id=f.facility_id");
            $this->db->whereEq("h.test_type", (string) $testType);

            if ($facilityIds !== null) {
                // A map with no valid facility id lists no facility.
                if ($facilityIds === []) {
                    $this->db->whereRaw('1 = 0');
                } else {
                    $this->db->whereIn('f.facility_id', $facilityIds);
                }
            }

            $facilityInfo = $this->db->get('facility_details f', null, 'f.* , u.user_name as contact_person');
            $facility = '';
            if ($facilityInfo) {
                $labels = self::addDistrictToRepeatedNames(
                    array_column($facilityInfo, 'facility_name', 'facility_id'),
                    array_column($facilityInfo, 'facility_district', 'facility_id')
                );
                if (!isset($comingFromUser)) {
                    $facility .= $option;
                }
                foreach ($facilityInfo as $fDetails) {
                    $fcode = (isset($fDetails['facility_code']) && $fDetails['facility_code'] != "") ? ' - ' . $fDetails['facility_code'] : '';

                    $facility .= "<option data-code='" . OutputEscapeUtility::requestValue($fDetails['facility_code']) . "' data-emails='" . OutputEscapeUtility::html($fDetails['facility_emails']) . "' data-mobile-nos='" . OutputEscapeUtility::html($fDetails['facility_mobile_numbers']) . "' data-contact-person='" . OutputEscapeUtility::html($fDetails['contact_person']) . "' value='" . (int) $fDetails['facility_id'] . "'>" . (htmlspecialchars((string) $labels[$fDetails['facility_id']])) . OutputEscapeUtility::requestValue($fcode) . "</option>";
                }
            } else {
                $facility .= $option;
            }
            return $facility;
        });
    }

    /** Readable labels for the fields activitySnapshot() returns. */
    private const array ACTIVITY_LABELS = [
        'facility_name' => 'Facility name',
        'facility_code' => 'Facility code',
        'other_id' => 'Other ID',
        'facility_type' => 'Facility type',
        'status' => 'Status',
        'facility_state' => 'Province',
        'facility_district' => 'District',
        'facility_hub_name' => 'Hub name',
        'address' => 'Address',
        'country' => 'Country',
        'latitude' => 'Latitude',
        'longitude' => 'Longitude',
        'facility_emails' => 'Email',
        'report_email' => 'Report email',
        'contact_person' => 'Contact person',
        'facility_mobile_numbers' => 'Phone number',
        'test_type' => 'Test types',
        'testing_points' => 'Testing points',
        'header_text' => 'Report header text',
        'facility_logo' => 'Logo',
        'facility_attributes' => 'Settings',
        'targets' => 'Targets',
    ];

    /**
     * A facility as the activity log compares it: its type by name, its test
     * types and testing points as lists, its settings field by field, and a
     * testing lab's monthly targets per test type.
     *
     * @return array<string, mixed>|null
     */
    public function activitySnapshot(int $facilityId): ?array
    {
        // The log must never stop the save it records: an unreadable record
        // is logged without its changes.
        try {
            return $this->readActivitySnapshot($facilityId);
        } catch (\Throwable $e) {
            \App\Utilities\LoggerUtility::logWarning('Activity log snapshot not read: ' . $e->getMessage());
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function readActivitySnapshot(int $facilityId): ?array
    {
        $row = $this->db->rawQueryOne(
            "SELECT f.facility_name, f.facility_code, f.other_id, ft.facility_type_name AS facility_type,
                    f.status, f.facility_state, f.facility_district, f.facility_hub_name, f.address,
                    f.country, f.latitude, f.longitude, f.facility_emails, f.report_email,
                    f.contact_person, f.facility_mobile_numbers, f.test_type, f.testing_points,
                    f.header_text, f.facility_logo, f.facility_attributes
               FROM facility_details AS f
               LEFT JOIN facility_type AS ft ON ft.facility_type_id = f.facility_type
              WHERE f.facility_id = ?",
            [$facilityId]
        );
        if ($row === null) {
            return null;
        }
        $row['test_type'] = array_values(array_filter(array_map('trim', explode(',', (string) $row['test_type']))));
        foreach (['testing_points', 'facility_attributes'] as $json) {
            $decoded = json_decode((string) $row[$json], true);
            $row[$json] = is_array($decoded) ? $decoded : (string) $row[$json];
        }
        $targets = [];
        foreach ($this->db->rawQuery(
            "SELECT test_type, monthly_target, suppressed_monthly_target FROM testing_labs WHERE facility_id = ?",
            [$facilityId]
        ) ?: [] as $lab) {
            $targets[(string) $lab['test_type']] = [
                'monthly_target' => $lab['monthly_target'],
                'suppressed_monthly_target' => $lab['suppressed_monthly_target'],
            ];
        }
        $row['targets'] = $targets;
        return $row;
    }

    /**
     * What to pass CommonService::activityLog() for a save of one facility: the
     * facility and the fields that changed since $before (null for a new one).
     * A change of status or type is flagged: it decides where the facility can
     * be picked on request and result forms.
     *
     * @param array<string, mixed>|null $before from activitySnapshot(), taken before the save
     * @return array<string, mixed>
     */
    public function activityDetails(int $facilityId, ?array $before): array
    {
        $after = $this->activitySnapshot($facilityId);
        return [
            'entity' => ['type' => 'facility', 'id' => $facilityId, 'label' => $after['facility_name'] ?? ($before['facility_name'] ?? (string) $facilityId)],
            'changes' => ActivityLogService::changes($before, $after, self::ACTIVITY_LABELS),
            'importantFields' => $before === null ? [] : ['status', 'facility_type'],
            'reason' => 'Changes where the facility can be selected',
        ];
    }
}
