<?php

namespace App\Services;

use Sqids\Sqids;
use App\Exceptions\SystemException;
use App\Utilities\DateUtility;

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The one place that turns a sample id into a link and a link back into a sample.
 *
 * Pages used to pick their own id format: some read base64_decode($_GET['id']),
 * others MiscUtility::desqid(). When a page and the links to it disagreed, the page
 * decoded the wrong number. In #472 the EID result page opened sample 15948 from
 * the link for sample 123. A link built with url() and read with load() always
 * agrees, and load() also checks the user may open the sample.
 *
 * The encoding hides nothing: access is decided by assertCanOpen(), not by the id
 * being hard to guess. The "s." prefix is there because base64 and sqids never
 * produce a ".", so a link in an old format fails to decode instead of opening a
 * different sample.
 */
final class SampleAccessService
{
    private const string PREFIX = 's.';
    private const int MIN_LENGTH = 10;
    private const string RESERVATIONS = 'reservedSampleIds';
    private const int RESERVATIONS_KEPT = 50;
    private const string RESERVATION_TRIES = 'reservedSampleTries';

    /** What the Sample ID queue and the sync write on a new row that nobody has edited. */
    private const array SET_WITHOUT_AN_EDIT = [
        'sample_code', 'sample_code_format', 'sample_code_key', 'remote_sample', 'remote_sample_code',
        'remote_sample_code_format', 'remote_sample_code_key', 'data_sync', 'form_attributes',
    ];

    /** @var array{string, int}|null the reservation assertCanComplete() took in this request */
    private ?array $taken = null;

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
    ) {}

    /** The id, or ids, as they go into a link or a form field. */
    public function encode(int ...$ids): string
    {
        if ($ids === []) {
            throw new SystemException('encode() needs at least one id');
        }
        foreach ($ids as $id) {
            if ($id <= 0) {
                throw new SystemException('A sample id must be a positive number');
            }
        }
        return self::PREFIX . $this->sqids()->encode($ids);
    }

    /**
     * The ids in a value that encode() made, or [] for anything else.
     *
     * @return list<int>
     */
    public function decodeList(?string $value): array
    {
        $value = trim((string) $value);
        if (!str_starts_with($value, self::PREFIX)) {
            return [];
        }
        $payload = substr($value, strlen(self::PREFIX));
        if ($payload === '') {
            return [];
        }
        $ids = $this->sqids()->decode($payload);
        // Several strings decode to the same ids. Only the one encode() writes is
        // accepted, so a hand-edited value cannot pass as a valid link.
        if ($ids === [] || $this->sqids()->encode($ids) !== $payload) {
            return [];
        }
        foreach ($ids as $id) {
            if ($id <= 0) {
                return [];
            }
        }
        return array_values($ids);
    }

    /** The id in a value that encode() made from one id, or null. */
    public function decode(?string $value): ?int
    {
        $ids = $this->decodeList($value);
        return count($ids) === 1 ? $ids[0] : null;
    }

    /** A link to a page that opens one sample, e.g. url('/eid/results/eid-update-result.php', $eidId). */
    public function url(string $page, int $sampleId): string
    {
        return $page . '?id=' . rawurlencode($this->encode($sampleId));
    }

    /**
     * The sample a link points to, after checking the user may open it.
     *
     * @throws SystemException 404 when the link or the sample is not valid,
     *                         403 when the user may not open it
     */
    public function load(string $testType, ?string $value): array
    {
        $id = $this->decode($value);
        if ($id === null) {
            throw new SystemException(_translate('This link is not valid. Open the sample from the list.'), 404);
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $sample = $this->db->rawQueryOne("SELECT * FROM $table WHERE $primaryKey = ?", [$id]);
        if (empty($sample)) {
            throw new SystemException(_translate('Sample not found'), 404);
        }
        $this->assertCanOpen($sample);
        return $sample;
    }

    /**
     * Stops when the user may not open this sample. For pages that load the sample
     * with their own query.
     *
     * @throws SystemException 403
     */
    public function assertCanOpen(array $sample): void
    {
        $this->general->assertFacilityAllowed((int) ($sample['facility_id'] ?? 0));
        if (!$this->general->sampleInLabScope($sample)) {
            throw new SystemException(_translate('This sample belongs to another lab'), 403);
        }
    }

    /**
     * Stops when the user may not change the sample with this id. For save
     * handlers: the id comes from the posted form, so the check the page made
     * when it opened the sample does not cover the save. A save needs the same
     * rule as opening: the user's facilities and, in cloud-LIS, the user's lab.
     *
     * An id that matches no sample passes: the save then changes nothing.
     *
     * @throws SystemException 403
     */
    public function assertCanChange(string $testType, int $sampleId): void
    {
        $this->assertCanChangeAll($testType, [$sampleId]);
    }

    /**
     * The privilege that lets a role edit a locked sample, by test type. A
     * sample locks some days after its result is approved.
     */
    private const array EDIT_LOCKED = [
        'vl' => '/vl/requests/edit-locked-vl-samples',
        'eid' => '/eid/requests/edit-locked-eid-samples',
        'covid19' => '/covid-19/requests/edit-locked-covid19-samples',
        'hepatitis' => '/hepatitis/requests/edit-locked-hepatitis-samples',
        'tb' => '/tb/requests/edit-locked-tb-samples',
        'cd4' => '/cd4/requests/edit-locked-cd4-samples',
        'generic-tests' => '/generic-tests/requests/edit-locked-generic-tests-samples',
    ];

    /**
     * Whether the user may edit this sample on a page that needs $editPrivilege.
     * A locked sample also needs the test type's "Edit Locked Samples" privilege.
     *
     * @param array<string, mixed> $sample the sample's row
     */
    public static function canEdit(string $testType, array $sample, string $editPrivilege): bool
    {
        return _isAllowed($editPrivilege) && self::mayEditIfLocked($testType, $sample);
    }

    /**
     * Stops when the user may not edit the sample with this id: the rule of
     * assertCanChange(), and a locked sample also needs the test type's "Edit
     * Locked Samples" privilege. For the save handlers of the edit pages: the
     * page hides the form, but the save takes any id that is posted.
     *
     * @throws SystemException 403
     */
    public function assertCanEdit(string $testType, int $sampleId): void
    {
        $this->assertCanEditAll($testType, [$sampleId]);
    }

    /**
     * Stops when the user may not edit any one of these samples: the rule of
     * assertCanChangeAll(), and a locked sample also needs the test type's
     * "Edit Locked Samples" privilege. For bulk actions that change a sample's
     * status or result. Every id is checked before any sample is changed, and
     * the refusal names the locked samples so the user can leave them out.
     *
     * @param array<mixed> $sampleIds
     * @throws SystemException 403
     */
    public function assertCanEditAll(string $testType, array $sampleIds): void
    {
        $this->assertCanChangeAll($testType, $sampleIds);
        if (self::mayEditLocked($testType)) {
            return;
        }
        $ids = [];
        foreach ($sampleIds as $sampleId) {
            $id = is_scalar($sampleId) ? (int) $sampleId : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $locked = [];
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->db->rawQuery(
                "SELECT $primaryKey, sample_code, remote_sample_code FROM $table
                    WHERE $primaryKey IN ($placeholders) AND locked = 'yes'",
                $chunk
            ) ?: [];
            foreach ($rows as $row) {
                $locked[] = ($row['sample_code'] ?? '') ?: (($row['remote_sample_code'] ?? '') ?: $row[$primaryKey]);
            }
        }
        if ($locked === []) {
            return;
        }
        if (count($ids) === 1) {
            throw new SystemException(_translate('Cannot Edit Locked Samples'), 403);
        }
        $listed = implode(', ', array_slice($locked, 0, 15));
        if (count($locked) > 15) {
            $listed .= ' ' . sprintf(_translate('and %s more'), count($locked) - 15);
        }
        throw new SystemException(
            sprintf(_translate('Nothing was changed. These samples are locked: %s'), $listed),
            403
        );
    }

    /**
     * Whether the user may change this sample's result, given its lock. A
     * sample that is not locked passes.
     *
     * @param array<string, mixed> $sample the sample's row, with its locked column
     */
    public static function mayEditIfLocked(string $testType, array $sample): bool
    {
        return ($sample['locked'] ?? '') !== 'yes' || self::mayEditLocked($testType);
    }

    /** Whether the user holds the test type's "Edit Locked Samples" privilege. */
    private static function mayEditLocked(string $testType): bool
    {
        $privilege = self::EDIT_LOCKED[$testType] ?? null;
        return $privilege !== null && _isAllowed($privilege);
    }

    /**
     * The samples in this batch, after checking the user may change every one.
     * A batch has no lab of its own: it is the lab's whose samples are in it. A
     * batch can also hold a sample a second lab may see: one referred to it, or
     * one with no lab yet. Letting that lab in on such a sample would let it
     * rename the batch, change its positions and TB pools, and print it. So the
     * user must be able to change every sample in the batch.
     *
     * Stops when the batch is of another test type, or holds a sample the user
     * may not change. A batch that does not exist, or is empty, passes.
     *
     * @return list<int>
     * @throws SystemException 403
     */
    public function batchSamplesTheUserMayChange(string $testType, int $batchId): array
    {
        [$samples, $own] = $this->batchSamples($testType, $batchId);
        if (count($own) !== count($samples)) {
            throw new SystemException(_translate('This batch has samples of another lab'), 403);
        }
        return $own;
    }

    /**
     * The samples in this batch, after checking the user may print its worksheet.
     * As batchSamplesTheUserMayChange(), and an empty batch must be the lab's too:
     * the worksheet prints the batch code and its creator's name. With no samples
     * to go by, the batch is its creator's lab's, so a lab user may print an
     * empty batch only when its creator is of the user's lab.
     *
     * A batch that does not exist passes: the print pages then say so.
     *
     * @return list<int>
     * @throws SystemException 403
     */
    public function batchSamplesTheUserMayPrint(string $testType, int $batchId): array
    {
        $own = $this->batchSamplesTheUserMayChange($testType, $batchId);
        if ($own !== [] || !$this->general->isCloudLisNonAdmin()) {
            return $own;
        }
        $batch = $this->db->rawQueryOne(
            'SELECT u.testing_lab_id FROM batch_details AS b
                LEFT JOIN user_details AS u ON u.user_id = b.created_by
                WHERE b.batch_id = ?',
            [$batchId]
        );
        if (empty($batch)) {
            return [];
        }
        $labId = (int) ($_SESSION['labId'] ?? 0);
        if ($labId <= 0 || (int) ($batch['testing_lab_id'] ?? 0) !== $labId) {
            throw new SystemException(_translate('This batch belongs to another lab'), 403);
        }
        return [];
    }

    /**
     * SQL that is true for a sample row the user may not change, or '' when
     * the user may change every sample. The list form of assertCanOpen(), so a
     * list of batches shows only batches the batch pages then open.
     *
     * @param string $alias the sample table's alias in the query
     */
    public function cannotChangeSampleSql(string $testType, string $alias): string
    {
        $out = [];
        // The same tests, in the same order, as CommonService::assertFacilityAllowed().
        $facilityMap = $_SESSION['facilityMap'] ?? '';
        if (
            !$this->general->isLISInstance()
            && (int) ($_SESSION['roleId'] ?? 0) !== 1
            && $this->general->isSTSInstance()
            && !empty($facilityMap)
        ) {
            $facilities = implode(',', array_map('intval', explode(',', (string) $facilityMap)));
            // COALESCE throughout: a NULL would make the whole condition NULL, not true.
            $out[] = "(COALESCE($alias.facility_id, 0) > 0 AND $alias.facility_id NOT IN ($facilities))";
        }
        if ($this->general->isCloudLisNonAdmin()) {
            $labId = (int) ($_SESSION['labId'] ?? 0);
            if ($labId <= 0) {
                return '1=1';
            }
            $own = ["COALESCE($alias.lab_id, 0) IN (0, $labId)"];
            if (in_array(TestsService::getTestTableName($testType), ['form_tb', 'form_generic'], true)) {
                $own[] = "COALESCE($alias.referred_to_lab_id, 0) = $labId";
                $own[] = "COALESCE($alias.referred_by_lab_id, 0) = $labId";
            }
            $out[] = 'NOT (' . implode(' OR ', $own) . ')';
        }
        return $out === [] ? '' : '(' . implode(' OR ', $out) . ')';
    }

    /**
     * Stops unless the user may change every sample in this batch.
     *
     * @throws SystemException 403
     */
    public function assertCanChangeBatch(string $testType, int $batchId): void
    {
        $this->batchSamplesTheUserMayChange($testType, $batchId);
    }

    /**
     * The batch's samples, and the ids of those the user may change.
     *
     * @return array{list<array<string, mixed>>, list<int>}
     * @throws SystemException 403 when the batch is of another test type
     */
    private function batchSamples(string $testType, int $batchId): array
    {
        if ($batchId <= 0) {
            return [[], []];
        }
        $batch = $this->db->rawQueryOne('SELECT test_type FROM batch_details WHERE batch_id = ?', [$batchId]);
        if (empty($batch)) {
            return [[], []];
        }
        $batchType = trim((string) ($batch['test_type'] ?? ''));
        if ($batchType !== '' && $batchType !== $testType) {
            throw new SystemException(_translate('This batch is of another test type'), 403);
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        // sample_batch_id is a text column: a number would not use its index.
        $samples = $this->db->rawQuery(
            "SELECT * FROM $table WHERE sample_batch_id = ?",
            [(string) $batchId]
        ) ?: [];
        $own = [];
        foreach ($samples as $sample) {
            if ($this->canOpen($sample)) {
                $own[] = (int) $sample[$primaryKey];
            }
        }
        return [$samples, $own];
    }

    /** @param array<string, mixed> $sample */
    private function canOpen(array $sample): bool
    {
        try {
            $this->assertCanOpen($sample);
            return true;
        } catch (SystemException $e) {
            if ((int) $e->getCode() === 403) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * Reserves a row for an add page, once per opened page. The page sends the same
     * reservationKey each time it tries to save. When a dropped connection lost
     * the answer, the next try gets the row that is already there. A new row
     * would leave the first one behind as an incomplete sample.
     *
     * The row is new when its reservation was used, when a detail that decides the
     * Sample ID or that the add save leaves alone is different, or when anyone
     * has changed the row since.
     *
     * @param array<string, mixed> $post what insertSample() gets
     * @param callable(): mixed $insert insertSample() with its sample data returned
     * @return array{id: int, uniqueId: ?string}
     */
    public function reserveOnce(string $testType, array $post, callable $insert): array
    {
        $key = $post['reservationKey'] ?? null;
        $key = is_string($key) && preg_match('/^[0-9a-f]{32}$/D', $key) === 1 ? $key : null;
        $details = $this->reservationDetails($post);

        $earlier = $key === null ? null : $this->earlierReservation($testType, $key, $details);
        if ($earlier !== null) {
            return $earlier;
        }

        $inserted = $insert();
        $id = is_array($inserted) ? (int) ($inserted['id'] ?? 0) : 0;
        if ($id <= 0) {
            return ['id' => 0, 'uniqueId' => null];
        }
        $this->recordReservation($testType, $id);
        if ($key !== null && isset($_SESSION[self::RESERVATIONS][$testType])) {
            $tries = $_SESSION[self::RESERVATION_TRIES][$testType] ?? [];
            $tries[$id] = [
                'key' => $key,
                'details' => $details,
                'content' => $this->reservedRow($testType, $id)['content'] ?? null,
            ];
            $_SESSION[self::RESERVATION_TRIES][$testType] = array_slice($tries, -self::RESERVATIONS_KEPT, null, true);
        }
        return ['id' => $id, 'uniqueId' => $inserted['uniqueId'] ?? null];
    }

    /** @return array{id: int, uniqueId: ?string}|null the unused, unchanged row this page reserved before */
    private function earlierReservation(string $testType, string $key, string $details): ?array
    {
        $unused = $_SESSION[self::RESERVATIONS][$testType] ?? [];
        foreach ($_SESSION[self::RESERVATION_TRIES][$testType] ?? [] as $id => $try) {
            if ($try['key'] !== $key || $try['details'] !== $details || !in_array($id, $unused, true)) {
                continue;
            }
            $row = $this->reservedRow($testType, $id);
            if ($row !== null && $row['content'] === $try['content']) {
                return ['id' => $id, 'uniqueId' => $row['unique_id']];
            }
        }
        return null;
    }

    /**
     * The row, when this user may open it, with a hash of its content. The last
     * modified time cannot show a change on its own: it holds whole seconds.
     *
     * @return array{unique_id: ?string, content: string}|null
     */
    private function reservedRow(string $testType, int $id): ?array
    {
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $scope = $this->general->labScopeWhere('');
        $row = $this->db->rawQueryOne(
            "SELECT * FROM $table WHERE $primaryKey = ?" . ($scope === '' ? '' : " AND $scope"),
            [$id]
        );
        // The add save asks the same, before it writes a corrected facility.
        if (empty($row) || !$this->canOpen($row) || $this->hasTestResults($testType, $id)) {
            return null;
        }
        $content = array_diff_key($row, array_flip(self::SET_WITHOUT_AN_EDIT));
        // The queue sets one of these two again. Any other status, such as cancelled, is someone's decision.
        if (in_array((int) $row['result_status'], [RECEIVED_AT_CLINIC, RECEIVED_AT_TESTING_LAB], true)) {
            unset($content['result_status']);
        }
        return ['unique_id' => $row['unique_id'], 'content' => hash('sha256', serialize($content))];
    }

    /** Whether tests are saved for this sample. The add save of some modules replaces them. */
    private function hasTestResults(string $testType, int $id): bool
    {
        $child = TestsService::getChildResultTable($testType);
        if ($child === null) {
            return false;
        }
        ['table' => $table, 'key' => $sampleColumn] = $child;
        return !empty($this->db->rawQueryOne("SELECT 1 AS found FROM $table WHERE $sampleColumn = ? LIMIT 1", [$id]));
    }

    /**
     * What a row keeps from the moment it is reserved: its Sample ID, which comes from
     * the date, the province, the prefix and the lab, and the province itself, which
     * not every add save writes again.
     *
     * @param array<string, mixed> $post
     */
    private function reservationDetails(array $post): string
    {
        $collected = $post['sampleCollectionDate'] ?? null;
        $details = [is_string($collected) ? (DateUtility::isoDateFormat($collected) ?? $collected) : null];
        foreach (['province', 'provinceId', 'provinceCode', 'prefix', 'testType', 'labId'] as $field) {
            $details[] = $post[$field] ?? null;
        }
        return hash('sha256', (string) json_encode($details, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Records a row the add page reserved for this session (insertSample), so
     * the add save can fill in that row and no other. Keeps the latest
     * RESERVATIONS_KEPT ids per test type: one for each add page opened.
     */
    public function recordReservation(string $testType, int $sampleId): void
    {
        if ($sampleId <= 0 || !isset($_SESSION) || !is_array($_SESSION)) {
            return;
        }
        $ids = $_SESSION[self::RESERVATIONS][$testType] ?? [];
        $ids = is_array($ids) ? array_values(array_filter($ids, 'is_int')) : [];
        $ids[] = $sampleId;
        $kept = array_slice(array_values(array_unique($ids)), -self::RESERVATIONS_KEPT);
        $_SESSION[self::RESERVATIONS][$testType] = $kept;
    }

    /**
     * Stops when an add-request save may not fill in this row. The add page
     * reserves a new row (insertSample) and the save then fills it in by its
     * posted id. So the id must be one this session reserved and has not saved
     * yet, and the row one the user may change. Any other id would let the add page overwrite an
     * existing request, with no Edit privilege needed: one of the user's own
     * lab, an approved one, or in cloud-LIS one of another lab.
     *
     * An id that is not positive, or matches no sample, passes: the save then
     * changes nothing.
     *
     * @throws SystemException 400 for an id that is not a single value, 403
     */
    public function assertCanComplete(string $testType, mixed $sampleId): void
    {
        if ($sampleId !== null && !is_scalar($sampleId)) {
            throw new SystemException(_translate('This request could not be saved. Open the add page again.'), 400);
        }
        $id = (int) $sampleId;
        if ($id <= 0) {
            return;
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $sample = $this->db->rawQueryOne("SELECT * FROM $table WHERE $primaryKey = ?", [$id]);
        if (empty($sample)) {
            return;
        }
        $this->assertCanOpen($sample);
        $reserved = $_SESSION[self::RESERVATIONS][$testType] ?? [];
        if (!is_array($reserved) || !in_array($id, $reserved, true)) {
            throw new SystemException(
                _translate('This request was not started on this page. Open the request list to edit it.'),
                403
            );
        }
        // One save per reservation. The add page reserves a new row on each
        // save click, so a second post of this id is a replay: after the lab
        // approved the request, it would clear the result.
        $_SESSION[self::RESERVATIONS][$testType] = array_values(array_diff($reserved, [$id]));
        $this->taken = [$testType, $id];
    }

    /**
     * Keeps the reservation used up for good. For the add saves, right after the
     * request row is saved: a failure from there on must not give it back, or
     * the saved request could be posted again and overwritten.
     */
    public function keepReservationUsed(): void
    {
        $this->taken = null;
    }

    /**
     * Gives back the reservation assertCanComplete() took in this request. For
     * the add saves' failure handlers: a save that failed before its request
     * row was saved may be submitted again. Once keepReservationUsed() has run,
     * and after a refusal, there is nothing to give back.
     */
    public function restoreReservation(): void
    {
        if ($this->taken !== null) {
            [$testType, $id] = $this->taken;
            $this->taken = null;
            $this->recordReservation($testType, $id);
        }
    }

    /**
     * Stops when the user may not change any one of these samples. For bulk
     * actions: every id is checked before any sample is changed, so a refusal
     * leaves the whole selection as it was.
     *
     * Ids are read as integers, as MySQL reads them in the update that follows.
     * An id that is not positive, or matches no sample, passes.
     *
     * @param array<mixed> $sampleIds
     * @throws SystemException 403
     */
    public function assertCanChangeAll(string $testType, array $sampleIds): void
    {
        $ids = [];
        foreach ($sampleIds as $sampleId) {
            $id = is_scalar($sampleId) ? (int) $sampleId : 0;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return;
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        foreach (array_chunk(array_values($ids), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $samples = $this->db->rawQuery("SELECT * FROM $table WHERE $primaryKey IN ($placeholders)", $chunk) ?: [];
            foreach ($samples as $sample) {
                $this->assertCanOpen($sample);
            }
        }
    }

    /**
     * Stops unless the user may change every sample on this referral. For the
     * referral edit pages: the manifest code is in the link, so changing it
     * would otherwise open another lab's referral. A code that matches no
     * sample passes: the page then shows an empty referral.
     *
     * @throws SystemException 403
     */
    public function assertCanChangeReferral(string $testType, string $manifestCode): void
    {
        $manifestCode = trim($manifestCode);
        if ($manifestCode === '') {
            return;
        }
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $rows = $this->db->rawQuery(
            "SELECT $primaryKey FROM $table WHERE referral_manifest_code = ?",
            [$manifestCode]
        ) ?: [];
        $this->assertCanChangeAll($testType, array_column($rows, $primaryKey));
    }

    private function sqids(): Sqids
    {
        return new Sqids('', self::MIN_LENGTH);
    }
}
