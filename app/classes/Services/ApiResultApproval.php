<?php

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\SampleStatusUtility;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * Approves a result that an API user sends with their own name under Approved By, when
 * their role may approve results on the web. In every other case the result waits.
 */
final readonly class ApiResultApproval
{
    /** The web page that approves results. The privilege of the page is the right to approve. */
    private const array APPROVAL_PAGES = [
        'vl' => '/vl/results/vl-result-approval.php',
        'eid' => '/eid/results/eid-result-status.php',
    ];

    private const array APPROVAL_DATES = ['vl' => 'approvedOnDateTime', 'eid' => 'approvedOn'];

    public function __construct(
        private UsersService $usersService,
        private CommonService $general,
    ) {
    }

    /**
     * The update with the approval in it, or the update as it is.
     *
     * Call it after SavedResultGuard::guard(), and not for a stale post: that user saw an
     * older result. The guard drops the approver from a post that brings no new result, which
     * is what an approval of a waiting result looks like. So the approver is read from $posted.
     *
     * @param array<string, mixed> $update the columns the endpoint is about to write
     * @param array<string, mixed> $stored the sample as saved
     * @param array<string, mixed> $posted the record as posted
     * @param mixed $result the result of the post, as the endpoint would save it. Without one, the
     *        post corrects the request only.
     * @param array<string, mixed> $user from UsersService::findUserByApiToken()
     * @return array<string, mixed>
     */
    public function approve(
        array $update,
        array $stored,
        array $posted,
        mixed $result,
        string $testType,
        array $user
    ): array {
        $sample = array_merge($stored, $update);
        if (
            (int) ($sample['result_status'] ?? 0) !== PENDING_APPROVAL
            || ($sample['is_sample_rejected'] ?? null) === 'yes'
            || !SampleStatusUtility::rowHasResult($testType, $sample)
            || trim((string) $result) !== trim((string) $sample['result'])
            || !$this->approvesInPerson($posted, $user)
            || !$this->usersService->roleMayOpen((int) ($user['role_id'] ?? 0), self::APPROVAL_PAGES[$testType])
            || !$this->isInScope((int) (($stored['lab_id'] ?? null) ?: ($update['lab_id'] ?? 0)), $user)
        ) {
            return $update;
        }

        $postedDate = $posted[self::APPROVAL_DATES[$testType]] ?? null;
        return array_merge($update, [
            'result_status' => ACCEPTED,
            'result_approved_by' => $user['user_id'],
            'result_approved_datetime' => DateUtility::isoDateFormat((string) $postedDate, true)
                ?: DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ]);
    }

    /**
     * Whether the sender named themselves as the approver. Another system's account is no
     * person. A sample that a colleague entered on the same tablet may name the sender
     * without the sender having seen the result, so it waits.
     *
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $user
     */
    public function approvesInPerson(array $posted, array $user): bool
    {
        $userId = trim((string) ($user['user_id'] ?? ''));
        $approver = $posted['approvedBy'] ?? null;
        $enteredBy = $posted['createdBy'] ?? null;

        return $userId !== ''
            && !UsersService::isIntegrationAccount($user)
            && is_string($approver) && trim($approver) === $userId
            && ($enteredBy === null || $enteredBy === $userId);
    }

    /**
     * An administrator approves any sample, a lab user the samples of their lab. A user of a collection site records requests only.
     *
     * @param int $sampleLab the lab saved on the sample, not one that the post would give it
     * @param array<string, mixed> $user
     */
    private function isInScope(int $sampleLab, array $user): bool
    {
        if ((int) ($user['role_id'] ?? 0) === 1) {
            return true;
        }
        if (($user['access_type'] ?? null) !== 'testing-lab') {
            return false;
        }
        $labId = $this->general->labOfUser($user);

        // Only an STS serves many labs. Elsewhere, an install with no lab set up has one lab.
        return $labId === null
            ? !$this->general->isSTSInstance()
            : $labId === $sampleLab;
    }
}
