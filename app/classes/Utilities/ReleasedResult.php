<?php

declare(strict_types=1);

namespace App\Utilities;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * Which results the API gives a user who records requests only
 * (SavedResultGuard::recordsRequestsOnly()): the approved and the rejected ones.
 * Until then such a user sees the sample and its status, and no result.
 */
final class ReleasedResult
{
    /** What an endpoint calls the result, the rejection and the notes on them. */
    private const array RESULT_FIELDS = [
        'result', 'testResult', 'vlResult', 'vlResultDecimal', 'vlLog', 'hivDetection', 'vlResultCategory',
        'xpertMtbResult', 'resultUnit', 'finalResultInterpretation',
        'isSampleRejected', 'sampleRejected', 'rejectionReason', 'rejectionReasonId', 'sampleRejectionReason',
        'rejectionDate', 'labComments', 'approverComments',
        'reasonForVlResultChanges', 'reasonForEidResultChanges', 'reasonForCovid19ResultChanges',
        'reasonFortbResultChanges', 'reasonForGenericResultChanges',
        // The Custom Tests get-request returns the columns under their own names.
        'final_result_interpretation', 'result_unit', 'is_sample_rejected', 'reason_for_sample_rejection',
        'rejection_on', 'rejection_reason_name', 'rejection_reason_code', 'lab_tech_comments', 'approver_comments',
        'reason_for_test_result_changes',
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

    /** @param array<string, mixed> $sample */
    private static function isReleased(array $sample): bool
    {
        // The EID endpoints call the status "status".
        $status = $sample['resultStatus'] ?? $sample['result_status'] ?? $sample['status'] ?? 0;
        return in_array((int) $status, [ACCEPTED, REJECTED], true);
    }
}
