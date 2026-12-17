<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\ResultsService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS credits a lab's result to the lab's own approver.
 *
 * A lab sends its approver's user_id and name. The STS replaced the id with
 * whichever STS user had the same name, so lab 7's "John Doe" was credited to
 * lab 8's John Doe on every STS report. The lab's id is now kept when the STS
 * has that user, and a name is looked up among the sending lab's users first.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsResultApproverTest extends TestCase
{
    private const LAB = 7;

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_sts_result_approver_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'roles',
            'user_details', 'r_vl_sample_rejection_reasons', 'facility_details', 'specimen_manifests',
            'audit_log', 'test_result_attempts',
        ]);
        $this->booted = true;
        $db->rawQuery(
            "INSERT INTO roles (role_id, role_name, role_code, status) VALUES (4, 'Lab Tech', 'LT', 'active')"
        );
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type)
             VALUES (7, 'Lab Seven', 2), (8, 'Lab Eight', 2)"
        );
        // Lab 8's John Doe, created on the STS before lab 7's was synced.
        $db->insert('user_details', ['user_id' => 'lab8-john', 'user_name' => 'John Doe', 'testing_lab_id' => 8]);
        $_SESSION = [];
    }

    private static function approvedBy(string $uniqueId, ?string $sentUserId, ?string $name = 'John Doe'): ?string
    {
        $record = [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'sample_code' => "L-$uniqueId",
            'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'lab-instance',
            'result' => '40', 'result_status' => 7, 'result_approved_by' => $sentUserId,
            'approved_by_name' => $name,
        ];
        ContainerRegistry::get(ResultsService::class)
            ->receiveResults('vl', ['labId' => self::LAB, 'results' => [$record]]);
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_approved_by FROM form_vl WHERE unique_id = ?',
            [$uniqueId]
        );
        self::assertIsArray($row, 'the result is stored');
        return $row['result_approved_by'];
    }

    #[RunInSeparateProcess]
    public function testTheLabsApproverIsKeptWhenTheStsHasThem(): void
    {
        $this->boot();
        // The STS has lab 7's user under another spelling, so only the id names them.
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'lab7-john', 'user_name' => 'J. Doe', 'testing_lab_id' => self::LAB,
        ]);

        self::assertSame('lab7-john', self::approvedBy('S1', 'lab7-john'));
    }

    /** A facility's contact is the STS's to edit, but the lab's user still approves. */
    #[RunInSeparateProcess]
    public function testALabsUserWhoIsAContactStillApproves(): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('user_details', ['user_id' => 'lab7-head', 'user_name' => 'Head', 'testing_lab_id' => self::LAB]);
        $db->rawQuery("UPDATE facility_details SET contact_person = 'lab7-head' WHERE facility_id = 7");

        self::assertSame('lab7-head', self::approvedBy('S8', 'lab7-head'));
    }

    /** A user a lab sent before users carried a lab, which no STS login claims. */
    #[RunInSeparateProcess]
    public function testAnUnclaimedCopyOfTheLabsApproverIsKept(): void
    {
        $this->boot();
        LegacyAppHarness::db()->insert('user_details', ['user_id' => 'old-john', 'user_name' => 'J. Doe']);

        self::assertSame('old-john', self::approvedBy('S4', 'old-john'));
    }

    /** The lab's own sender sends no name for an approver it no longer has. */
    #[RunInSeparateProcess]
    public function testAnotherLabsUserIdIsDroppedWhenNoNameComes(): void
    {
        $this->boot();

        self::assertNull(self::approvedBy('S5', 'lab8-john', null));
    }

    #[RunInSeparateProcess]
    public function testAnIdOfZeroIsCheckedToo(): void
    {
        $this->boot();
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => '0', 'user_name' => 'Lab 8 Zero', 'testing_lab_id' => 8,
        ]);

        self::assertNull(self::approvedBy('S7', '0', null));
    }

    /** A user with a login and no lab is an STS account, which no lab claims by name. */
    #[RunInSeparateProcess]
    public function testALabCannotCreditItsResultToAnStsAccountByName(): void
    {
        $this->boot();
        LegacyAppHarness::db()->rawQuery('DELETE FROM user_details');
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'sts-john', 'user_name' => 'John Doe', 'login_id' => 'john', 'role_id' => 4,
        ]);

        $approver = self::approvedBy('S6', 'unknown-id');

        self::assertNotNull($approver, 'the approver is one of the lab\'s');
        self::assertNotSame('sts-john', $approver);
    }

    #[RunInSeparateProcess]
    public function testALabCannotCreditItsResultToAnotherLabsUserById(): void
    {
        $this->boot();

        $approver = self::approvedBy('S3', 'lab8-john');

        self::assertNotNull($approver, 'the approver is found by name');
        self::assertNotSame('lab8-john', $approver, "lab 8's user is lab 8's");
    }

    #[RunInSeparateProcess]
    public function testAnApproverTheStsLacksIsNotCreditedToAnotherLab(): void
    {
        $this->boot();

        $approver = self::approvedBy('S2', 'lab7-john-not-synced');

        self::assertNotSame('lab8-john', $approver, "lab 8's John Doe did not approve it");
        $user = LegacyAppHarness::db()->rawQueryOne(
            'SELECT user_name, testing_lab_id FROM user_details WHERE user_id = ?',
            [$approver]
        );
        self::assertSame('John Doe', $user['user_name'] ?? null);
        self::assertSame(self::LAB, (int) ($user['testing_lab_id'] ?? 0), "the approver is one of the lab's");
    }
}
