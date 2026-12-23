<?php

namespace App\Services;

use App\Utilities\InputSanitizer;

/**
 * Finds the sample a row of an imported result file belongs to.
 *
 * A sample code is not unique: on a server shared by many labs the same code is used
 * by several of them, and a few codes repeat within one lab. A file is imported for
 * one lab, so its results may only reach that lab's samples, or a sample no lab has
 * been given yet (lab_id is set only once a lab takes the sample on). When the code
 * still points at more than one sample, none of them is chosen: writing the result to
 * one of them by guess, or to all of them, is worse than asking the user.
 *
 * A locked sample is found but not chosen, unless the user holds the test type's
 * "Edit Locked Samples" privilege: an import must not replace a result the edit
 * pages would refuse to change.
 *
 * When a result is about to be written (findForWrite), a sample whose result a
 * person has already released is not chosen either, unless the file holds a newer
 * run. See keepsRecordedResult().
 */
final class ImportedSampleMatcher
{
    public const MATCHED = 'matched';
    public const NONE = 'none';
    public const AMBIGUOUS = 'ambiguous';
    public const OTHER_LAB = 'other-lab';
    public const LOCKED = 'locked';
    public const KEPT = 'kept';

    // Stored in temp_sample_import.sample_details and shown on the review screen.
    public const DETAILS_NEW = 'New Sample';
    public const DETAILS_EXISTING = 'Existing Sample';
    public const DETAILS_HAS_RESULT = 'Result already exists';
    public const DETAILS_OTHER_LAB = 'Sample belongs to another lab';
    public const DETAILS_AMBIGUOUS = 'Sample ID matches more than one sample';
    public const DETAILS_LOCKED = 'Sample is locked';
    public const DETAILS_KEPT = 'Result already released';

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * @return array{status: string, id: ?int, row: ?array<string, mixed>}
     */
    public function find(string $testType, mixed $sampleCode, mixed $labId): array
    {
        $sampleCode = trim((string) $sampleCode);
        if ($sampleCode === '') {
            return ['status' => self::NONE, 'id' => null, 'row' => null];
        }

        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $byCode = "SELECT * FROM $table WHERE sample_code = ?";
        $candidates = $this->db->rawQuery($byCode, [$sampleCode]) ?: [];
        $storedCode = InputSanitizer::withoutTags($sampleCode);
        if ($candidates === [] && $storedCode !== $sampleCode) {
            // An earlier import may have created the sample, with its ID in this form
            $candidates = $this->db->rawQuery($byCode, [$storedCode]) ?: [];
        }
        if ($candidates === []) {
            return ['status' => self::NONE, 'id' => null, 'row' => null];
        }

        $labId = (int) $labId;
        if ($labId > 0) {
            $own = array_values(array_filter(
                $candidates,
                static fn(array $row): bool => (int) $row['lab_id'] === $labId
            ));
            $unassigned = array_values(array_filter(
                $candidates,
                static fn(array $row): bool => $row['lab_id'] === null
            ));
            $candidates = $own !== [] ? $own : $unassigned;
            if ($candidates === []) {
                return ['status' => self::OTHER_LAB, 'id' => null, 'row' => null];
            }
        }

        if (count($candidates) > 1) {
            return ['status' => self::AMBIGUOUS, 'id' => null, 'row' => null];
        }

        if (!SampleAccessService::mayEditIfLocked($testType, $candidates[0])) {
            return ['status' => self::LOCKED, 'id' => null, 'row' => $candidates[0]];
        }

        return ['status' => self::MATCHED, 'id' => (int) $candidates[0][$primaryKey], 'row' => $candidates[0]];
    }

    /**
     * find(), for a result about to be written. A sample whose recorded result must
     * stand is returned as KEPT, with no id, so no importer writes to it.
     *
     * @param mixed $incomingTestedAt The test time the file gives the result, as read.
     * @return array{status: string, id: ?int, row: ?array<string, mixed>}
     */
    public function findForWrite(string $testType, mixed $sampleCode, mixed $labId, mixed $incomingTestedAt): array
    {
        $match = $this->find($testType, $sampleCode, $labId);
        if ($match['status'] === self::MATCHED && self::keepsRecordedResult($match['row'] ?? [], $incomingTestedAt)) {
            return ['status' => self::KEPT, 'id' => null, 'row' => $match['row']];
        }
        return $match;
    }

    /**
     * Whether an imported result must not replace the one the sample holds.
     *
     * A result file can be imported a second time, or an older export imported by
     * mistake. Each import used to replace what the sample held: corrections went
     * back to the file's reading, and approval and print dates were reset, so a
     * report already sent out no longer matched the record.
     *
     * - A run older than the one on record never replaces it.
     * - A newer run is a real repeat and is imported. The result it replaces is
     *   retained as an attempt, as before.
     * - The same run, or a row with no test time, does not replace a result a person
     *   has released or worked on: entered by hand, approved, printed or dispatched.
     *   An import is approved by the person who accepts it, so any approval counts.
     *   A result waiting for approval can still be replaced.
     *
     * @param array<string, mixed> $existing The sample as stored.
     */
    public static function keepsRecordedResult(array $existing, mixed $incomingTestedAt): bool
    {
        $recordedRun = self::moment($existing['sample_tested_datetime'] ?? null);
        if ($recordedRun === null || !self::hasResult($existing)) {
            return false;
        }
        $incomingRun = self::moment($incomingTestedAt);
        if ($incomingRun !== null && $incomingRun !== $recordedRun) {
            return $incomingRun < $recordedRun;
        }

        if (strtolower(trim((string) ($existing['manual_result_entry'] ?? ''))) === 'yes') {
            return true;
        }
        if (
            self::moment($existing['result_printed_datetime'] ?? null) !== null
            || self::moment($existing['result_dispatched_datetime'] ?? null) !== null
        ) {
            return true;
        }
        return self::moment($existing['result_approved_datetime'] ?? null) !== null
            && (int) ($existing['result_status'] ?? 0) === \SAMPLE_STATUS\ACCEPTED;
    }

    /** A stored or reported date-time as a timestamp, or null when it holds no date. */
    private static function moment(mixed $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    /**
     * Fills in what the review screen and the processing step need on a row about to
     * be staged in temp_sample_import: the matched sample, its facility and a note.
     * $data must carry sample_code and lab_id.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function stage(string $testType, array $data): array
    {
        // The columns come from a result file. The sample ID finds the sample and the
        // sample type finds the control, so both stay as sent.
        $data = InputSanitizer::rowWithoutTags($data, ['sample_code', 'sample_type']);
        $match = $this->findForWrite(
            $testType,
            $data['sample_code'] ?? null,
            $data['lab_id'] ?? null,
            $data['sample_tested_datetime'] ?? null
        );
        $data['matched_sample_id'] = $match['id'];
        $data['sample_details'] = self::details($match);
        if ($match['row'] !== null) {
            $data['facility_id'] = $match['row']['facility_id'];
        }
        return $data;
    }

    /** @param array{status: string, row: ?array<string, mixed>} $match */
    public static function details(array $match): string
    {
        return match ($match['status']) {
            self::MATCHED => self::hasResult($match['row']) ? self::DETAILS_HAS_RESULT : self::DETAILS_EXISTING,
            self::OTHER_LAB => self::DETAILS_OTHER_LAB,
            self::AMBIGUOUS => self::DETAILS_AMBIGUOUS,
            self::LOCKED => self::DETAILS_LOCKED,
            self::KEPT => self::DETAILS_KEPT,
            default => self::DETAILS_NEW,
        };
    }

    /** Hepatitis keeps its results in the HCV and HBV counts. */
    private static function hasResult(?array $row): bool
    {
        foreach (['result', 'hcv_vl_count', 'hbv_vl_count'] as $column) {
            if (trim((string) ($row[$column] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a staged result may be written: to the sample it matched, or as a new
     * sample only when its code is unknown everywhere. A code that belongs to another
     * lab, or to several samples, is left for the user to correct.
     *
     * @param array{status: string} $match
     */
    public static function writable(array $match, bool $importNonMatching): bool
    {
        return $match['status'] === self::MATCHED
            || ($match['status'] === self::NONE && $importNonMatching);
    }
}
