<?php

namespace App\Services;

use Sqids\Sqids;
use App\Exceptions\SystemException;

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
        $_SESSION[self::RESERVATIONS][$testType] = array_slice(array_values(array_unique($ids)), -self::RESERVATIONS_KEPT);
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

    private function sqids(): Sqids
    {
        return new Sqids('', self::MIN_LENGTH);
    }
}
