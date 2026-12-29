<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Services\DatabaseService;
use App\Services\TestsService;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * Which results the API gives a user who records requests only
 * (SavedResultGuard::recordsRequestsOnly()): the approved and the rejected ones.
 * Until then such a user sees the sample and its status, and no result.
 */
final class ReleasedResult
{
    /** What an endpoint calls the result, the rejection, the notes on them, and what follows from them. */
    private const array RESULT_FIELDS = [
        'result', 'testResult', 'vlResult', 'vlResultDecimal', 'vlLog', 'hivDetection', 'vlResultCategory',
        'xpertMtbResult', 'resultUnit', 'finalResultInterpretation',
        'isSampleRejected', 'sampleRejected', 'rejectionReason', 'rejectionReasonId', 'sampleRejectionReason',
        'rejectionDate', 'sampleRejectionFacility', 'recommendedCorrectiveAction', 'reasonForFailure',
        'labComments', 'approverComments',
        // The other disease found in a sample that is not positive for COVID-19.
        'otherDiseases',
        'reasonForVlResultChanges', 'reasonForEidResultChanges', 'reasonForCovid19ResultChanges',
        'reasonFortbResultChanges', 'reasonForGenericResultChanges',
        // The Custom Tests get-request returns the columns under their own names.
        'final_result_interpretation', 'result_unit', 'is_sample_rejected', 'reason_for_sample_rejection',
        'rejection_on', 'sample_rejection_facility', 'rejection_reason_id', 'rejection_reason_name',
        'rejection_reason_code', 'rejection_reason_status', 'rejection_type', 'reason_for_failure',
        'contributed_by_lab_id', 'repeat_sample_collection', 'lab_tech_comments', 'approver_comments',
        'reason_for_test_result_changes',
        // Other names of the log value and the rejection reason.
        'result_value_log', 'rejection_reason',
        // Made from the result, so a reader could try each possible result until one matches.
        'resultVersion',
    ];

    /** The per-test results that come with a sample. */
    private const array TEST_LISTS = ['c19Tests', 'tbTests', 'genericTests'];

    /**
     * The samples as this user may see them. Every field stays in the answer, so a
     * client reads the same shape before and after the approval.
     *
     * @param list<array<string, mixed>> $samples rows of a get-request or fetch-results endpoint
     * @param array<string, mixed> $user from UsersService::findUserByApiToken()
     * @return list<array<string, mixed>>
     */
    public static function forUser(array $samples, array $user): array
    {
        if (!SavedResultGuard::recordsRequestsOnly($user)) {
            return $samples;
        }
        return array_map(static function (array $sample): array {
            if (self::isReleased($sample)) {
                return $sample;
            }
            foreach (self::RESULT_FIELDS as $field) {
                if (isset($sample[$field])) {
                    // The EID endpoints answer an empty result as '', the others as null.
                    $sample[$field] = $field === 'result' && array_key_exists('childId', $sample) ? '' : null;
                }
            }
            foreach (self::TEST_LISTS as $list) {
                if (isset($sample[$list])) {
                    $sample[$list] = [];
                }
            }
            return $sample;
        }, $samples);
    }

    /**
     * The samples whose result this user received, for the marks that say a result
     * was sent.
     *
     * @param list<array<string, mixed>> $samples
     * @param array<string, mixed> $user
     * @return list<int|string> the IDs under $idField
     */
    public static function sentIds(array $samples, array $user, string $idField): array
    {
        if (SavedResultGuard::recordsRequestsOnly($user)) {
            $samples = array_filter($samples, self::isReleased(...));
        }
        return array_values(array_filter(array_unique(array_column($samples, $idField))));
    }

    /**
     * What a save-request endpoint adds for a client that declared result-version:
     * the version the client holds from now on, and whether its result was set aside
     * for the lab's newer one, which it should pull again. A user who may not see the
     * result yet gets no version, and has nothing to pull.
     *
     * @param array<string, mixed> $user
     * @param string $testType a TestsService key; covid19, not covid-19
     * @return array{resultVersion: ?string, resultKept?: true}
     */
    public static function savedVersion(
        DatabaseService $db,
        array $user,
        string $testType,
        mixed $id,
        bool $resultKept = false
    ): array {
        if (SavedResultGuard::recordsRequestsOnly($user)) {
            // Locked, as currentVersion() reads it: a plain read sees the start of the
            // transaction, and could release the version of a result the lab withdrew since.
            $sample = $db->rawQueryOne(
                'SELECT result_status FROM `' . TestsService::getTestTableName($testType) . '` WHERE `'
                    . TestsService::getPrimaryColumn($testType) . '` = ? FOR UPDATE',
                [$id]
            ) ?: [];
            if (!self::isReleased($sample)) {
                return ['resultVersion' => null];
            }
        }
        $version = ['resultVersion' => SavedResultGuard::currentVersion($db, $testType, $id)];
        return $resultKept ? $version + ['resultKept' => true] : $version;
    }

    /** @param array<string, mixed> $sample */
    private static function isReleased(array $sample): bool
    {
        // The EID endpoints call the status "status".
        $status = $sample['resultStatus'] ?? $sample['result_status'] ?? $sample['status'] ?? 0;
        return in_array((int) $status, [ACCEPTED, REJECTED], true);
    }
}
