<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * A save keeps a result's signers (tested, reviewed, approved, revised,
 * authorized by) within the operator's lab: its own lab's users and users with
 * no lab. A signer of another lab is not saved, so a report cannot print
 * another lab's signature. The signer a sample already holds stays, though
 * they have moved lab since. See UsersService::withSignersInScope().
 *
 * The operator signs in as a testing-lab user of lab 5 on a cloud-LIS.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SignerLabScopeTest extends SampleLabScopeTestCase
{
    private const OWN = 'signer-own-lab';
    private const NO_LAB = 'signer-no-lab';
    private const OTHER = 'signer-other-lab';
    private const MOVED = 'signer-moved-away';
    private const VL_RESULT_PAGE = '/vl/results/update-vl-test-result-helper.php';

    protected static function databaseName(): string
    {
        return 'intelis_signer_lab_scope_test';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = LegacyAppHarness::db();
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'LAB', 'status' => 'active']);
        $labs = [
            self::OWN => self::LAB, self::NO_LAB => null,
            self::OTHER => self::OTHER_LAB, self::MOVED => self::OTHER_LAB,
        ];
        foreach ($labs as $id => $lab) {
            $db->insert('user_details', [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $id, 'status' => 'active',
                'role_id' => 2, 'testing_lab_id' => $lab,
            ]);
        }
    }

    private static function users(): UsersService
    {
        return ContainerRegistry::get(UsersService::class);
    }

    #[RunInSeparateProcess]
    public function testOwnLabAndNoLabSignersAreSavedAndAnotherLabsAreNot(): void
    {
        self::signIn();

        $data = self::users()->withSignersInScope([
            'tested_by' => self::OWN, 'result_reviewed_by' => self::NO_LAB, 'result_approved_by' => self::OTHER,
            'revised_by' => '', 'authorized_by' => self::OTHER, 'lab_tech_comments' => self::OTHER,
        ], 'form_vl', 'vl_sample_id', null);

        self::assertSame([
            'tested_by' => self::OWN, 'result_reviewed_by' => self::NO_LAB, 'result_approved_by' => null,
            'revised_by' => '', 'authorized_by' => null, 'lab_tech_comments' => self::OTHER,
        ], $data, 'only the signers are checked, and only another lab\'s is dropped');
    }

    /**
     * A sample keeps the signer it holds, though they moved lab since: editing
     * an old result must not lose its approver. Naming another lab's user in
     * their place keeps the one the sample holds.
     */
    #[RunInSeparateProcess]
    public function testTheSignerASampleHoldsStays(): void
    {
        $id = self::seed('vl', self::LAB, ['result_approved_by' => self::MOVED, 'tested_by' => self::MOVED]);
        self::signIn();

        $data = self::users()->withSignersInScope(
            ['result_approved_by' => self::MOVED, 'tested_by' => self::OTHER],
            'form_vl',
            'vl_sample_id',
            $id
        );

        self::assertSame(['result_approved_by' => self::MOVED, 'tested_by' => self::MOVED], $data);
    }

    /** A session that does not act as a lab, here an STS user of no lab, is not narrowed. */
    #[RunInSeparateProcess]
    public function testASessionNotActingAsALabIsNotNarrowed(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'collection-site',
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);

        $data = self::users()
            ->withSignersInScope(['result_approved_by' => self::OTHER], 'form_vl', 'vl_sample_id', null);

        self::assertSame(['result_approved_by' => self::OTHER], $data);
    }

    /** The check reads the database, which drops a pending WHERE: run after one, it refuses. */
    #[RunInSeparateProcess]
    public function testTheCheckRefusesToRunAfterTheSavesWhereIsSet(): void
    {
        self::signIn();
        $db = LegacyAppHarness::db();
        $db->whereEq('vl_sample_id', 1);
        try {
            self::users()->withSignersInScope(['result_approved_by' => self::OTHER], 'form_vl', 'vl_sample_id', 1);
            self::fail('the check ran with a WHERE pending');
        } catch (\LogicException $e) {
            self::assertStringContainsString('before setting the WHERE', $e->getMessage());
        } finally {
            $db->reset();
        }
    }

    /** A signer not saved keeps their sign-off date: the posted date belongs to the signer refused. */
    #[RunInSeparateProcess]
    public function testARefusedSignerKeepsTheirSignOffDate(): void
    {
        $id = self::seed('vl', self::LAB, [
            'result_approved_by' => self::OWN, 'result_approved_datetime' => '2026-09-28 10:00:00',
        ]);
        self::signIn();

        $data = self::users()->withSignersInScope([
            'result_approved_by' => self::OTHER, 'result_approved_datetime' => '2026-09-29 11:00:00',
            'result_reviewed_by' => self::OWN, 'result_reviewed_datetime' => '2026-09-29 11:00:00',
        ], 'form_vl', 'vl_sample_id', $id);

        self::assertSame([
            'result_approved_by' => self::OWN, 'result_approved_datetime' => '2026-09-28 10:00:00',
            'result_reviewed_by' => self::OWN, 'result_reviewed_datetime' => '2026-09-29 11:00:00',
        ], $data, 'the refused approver\'s date goes back with them, and the kept reviewer\'s stays as posted');
    }

    /**
     * An API client has no session. A client assigned to a lab is held to it,
     * though nothing narrows the call otherwise.
     */
    #[RunInSeparateProcess]
    public function testAnApiClientOfALabIsHeldToIt(): void
    {
        LegacyAppHarness::withSession([
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test', 'accessType' => null, 'labId' => null,
        ]);
        $posted = ['tested_by' => self::OWN, 'result_approved_by' => self::OTHER];

        self::assertSame(
            ['tested_by' => self::OWN, 'result_approved_by' => null],
            self::users()->withSignersInScope($posted, 'form_vl', 'vl_sample_id', null, self::LAB)
        );
        self::assertSame(
            $posted,
            self::users()->withSignersInScope($posted, 'form_vl', 'vl_sample_id', null),
            'a client of no lab is not narrowed'
        );
    }

    /**
     * Users are mapped to a lab only on an STS. A LIS is one lab: its sessions
     * and its API clients name any signer, though a user carries another lab,
     * for one, after the install's own lab changed.
     */
    #[RunInSeparateProcess]
    public function testALisIsNotNarrowed(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $db->insert('system_config', [
            'display_name' => 'Testing lab', 'name' => 'sc_testing_lab_id', 'value' => (string) self::LAB,
        ]);
        LegacyAppHarness::withSession([
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test', 'labId' => self::LAB,
        ]);
        \App\Utilities\MemoUtility::clear();
        $posted = ['tested_by' => self::OWN, 'result_approved_by' => self::OTHER];

        self::assertSame($posted, self::users()->withSignersInScope($posted, 'form_vl', 'vl_sample_id', null));
        self::assertSame(
            $posted,
            self::users()->withSignersInScope($posted, 'form_vl', 'vl_sample_id', null, self::LAB),
            'nor is an API client of the lab'
        );
        self::assertTrue(self::users()->isSignerInScope(self::OTHER));
        self::assertArrayHasKey(
            self::OTHER,
            self::users()->getActiveLabScopedUsers(),
            'the signer lists are not narrowed either'
        );
    }

    /** A value that is no user's ID, a name some forms take as free text, is saved as posted. */
    #[RunInSeparateProcess]
    public function testAValueThatIsNoUsersIdIsSavedAsPosted(): void
    {
        self::signIn();
        $posted = ['authorized_by' => 'Dr Smith', 'result_approved_by' => self::OTHER];

        self::assertSame(
            ['authorized_by' => 'Dr Smith', 'result_approved_by' => null],
            self::users()->withSignersInScope($posted, 'form_covid19', 'covid19_id', null)
        );
        self::assertTrue(self::users()->isSignerInScope('Dr Smith'));
    }

    /** MySQL matches user IDs without regard to case: another case is the same user, and is refused. */
    #[RunInSeparateProcess]
    public function testAnotherLabsSignerInAnotherCaseIsRefused(): void
    {
        self::signIn();

        self::assertSame(
            ['result_approved_by' => null],
            self::users()->withSignersInScope(
                ['result_approved_by' => strtoupper(self::OTHER)],
                'form_vl',
                'vl_sample_id',
                null
            )
        );
        self::assertFalse(self::users()->isSignerInScope(strtoupper(self::OTHER)));
    }

    /** A signer kept though they moved lab keeps their sign-off date: it is not re-dated. */
    #[RunInSeparateProcess]
    public function testAHeldSignerOfAnotherLabIsNotReDated(): void
    {
        $id = self::seed('vl', self::LAB, [
            'result_approved_by' => self::MOVED, 'result_approved_datetime' => '2026-09-28 10:00:00',
        ]);
        self::signIn();

        $data = self::users()->withSignersInScope([
            'result_approved_by' => self::MOVED, 'result_approved_datetime' => '2026-09-30 12:00:00',
        ], 'form_vl', 'vl_sample_id', $id);

        self::assertSame(
            ['result_approved_by' => self::MOVED, 'result_approved_datetime' => '2026-09-28 10:00:00'],
            $data
        );
    }

    /** A signer the record holds stays on a page that names one posted signer. */
    #[RunInSeparateProcess]
    public function testAPostedSignerTheRecordHoldsStays(): void
    {
        self::signIn();
        $_POST = ['testerName' => self::MOVED];

        self::users()->dropPostedSignersOutOfScope(['testerName'], ['testerName' => self::MOVED]);
        self::assertSame(self::MOVED, $_POST['testerName']);

        self::users()->dropPostedSignersOutOfScope(['testerName'], ['testerName' => self::OWN]);
        self::assertSame('', $_POST['testerName'], 'one the record does not hold is emptied');
    }

    /** A page that names one signer for many samples, a result import, empties one outside the lab. */
    #[RunInSeparateProcess]
    public function testAPostedSignerOutsideTheLabIsEmptied(): void
    {
        self::signIn();
        $_POST = ['appBy' => self::OTHER, 'reviewedBy' => self::NO_LAB, 'testBy' => self::OWN];

        self::users()->dropPostedSignersOutOfScope(['appBy', 'reviewedBy', 'testBy', 'notPosted']);

        self::assertSame(['appBy' => '', 'reviewedBy' => self::NO_LAB, 'testBy' => self::OWN], $_POST);
    }

    /** A TB test card saves its own lab's tester, and not another lab's. */
    #[RunInSeparateProcess]
    public function testTbTestCardsSaveOnlyTheLabsSigners(): void
    {
        $id = self::seed('tb', self::LAB);
        self::signIn();

        ContainerRegistry::get(\App\Services\TbTestsService::class)->saveCards($id, [
            'labId' => [self::LAB, self::LAB], 'testType' => ['xpert', 'xpert'], 'testResult' => ['n', 'n'],
            'testedBy' => [self::OWN, self::OTHER], 'approvedBy' => [self::NO_LAB, self::OTHER],
        ], [], 'u1');

        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT tested_by, result_approved_by FROM tb_tests WHERE tb_id = ? ORDER BY tb_test_id',
            [$id]
        );
        self::assertSame([
            ['tested_by' => self::OWN, 'result_approved_by' => self::NO_LAB],
            ['tested_by' => null, 'result_approved_by' => null],
        ], $rows);
    }

    /** A Custom Test card saves its own lab's tester, and not another lab's. */
    #[RunInSeparateProcess]
    public function testCustomTestCardsSaveOnlyTheLabsSigners(): void
    {
        $id = self::seed('generic-tests', self::LAB);
        self::signIn();

        ContainerRegistry::get(\App\Services\GenericTestsService::class)->saveMultiTestResults($id, [
            'testResult' => [
                'labId' => [self::LAB, self::LAB], 'testType' => ['pcr', 'pcr'], 'testResult' => ['a', 'b'],
                'testedBy' => [self::OWN, self::OTHER], 'approvedBy' => [self::NO_LAB, self::OTHER],
            ],
        ], 'u1');

        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT tested_by, result_approved_by FROM generic_test_results WHERE generic_id = ? ORDER BY test_id',
            [$id]
        );
        self::assertSame([
            ['tested_by' => self::OWN, 'result_approved_by' => self::NO_LAB],
            ['tested_by' => null, 'result_approved_by' => null],
        ], $rows);
    }

    /**
     * Each add page with a signer of the operator's lab, kept, and one of
     * another lab, dropped. A page runs once a test: a second run in the same
     * process does not run the page again.
     *
     * @return iterable<string, array{string, string, string, string, ?string}>
     */
    public static function addPages(): iterable
    {
        foreach (self::addHandlers() as $name => [$testType, $path, $idKey]) {
            // The Custom Tests add page names no signer of its own: its test rows do.
            if ($testType === 'generic-tests') {
                continue;
            }
            yield "$name, own lab" => [$testType, $path, $idKey, self::OWN, self::OWN];
            yield "$name, other lab" => [$testType, $path, $idKey, self::OTHER, null];
        }
    }

    /** Each add page saves its own lab's signer, and not another lab's. */
    #[DataProvider('addPages')]
    #[RunInSeparateProcess]
    public function testEachAddPageSavesOnlyTheLabsSigners(
        string $testType,
        string $path,
        string $idKey,
        string $posted,
        ?string $saved
    ): void {
        $id = self::seed($testType, self::LAB);
        self::signIn();
        self::reserve($testType, $id);

        self::assertNull(self::drive($path, self::addPost($testType, $idKey, $id) + [
            'reviewedBy' => $posted, 'approvedBy' => $posted,
        ]));

        $row = self::row($testType, $id);
        // TB saves an empty approver as ''.
        self::assertSame($saved, $row['result_reviewed_by'] === '' ? null : $row['result_reviewed_by']);
    }

    /** The VL result page drops another lab's tester, and saves the rest of the result. */
    #[RunInSeparateProcess]
    public function testTheVlResultPageDropsAnotherLabsSigner(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();

        self::assertNull(self::drive(self::VL_RESULT_PAGE, self::vlResultPost($id, self::OTHER)));

        self::assertNull(self::row('vl', $id)['tested_by'], 'another lab\'s tester is not saved');
        self::assertSame('checked', self::row('vl', $id)['lab_tech_comments'], 'the rest of the save goes through');
    }

    /** The VL result page keeps the approver a sample holds, though they moved lab since. */
    #[RunInSeparateProcess]
    public function testTheVlResultPageKeepsTheApproverASampleHolds(): void
    {
        $id = self::seed('vl', self::LAB, ['result_approved_by' => self::MOVED]);
        self::signIn();

        self::assertNull(self::drive(self::VL_RESULT_PAGE, self::vlResultPost($id, self::MOVED)));

        self::assertSame(self::MOVED, self::row('vl', $id)['result_approved_by']);
        self::assertSame('checked', self::row('vl', $id)['lab_tech_comments']);
    }

    /** @return array<string, string> */
    private static function vlResultPost(int $id, string $signer): array
    {
        return [
            'vlSampleId' => (string) $id, 'sampleCode' => (string) self::row('vl', $id)['sample_code'],
            'labId' => (string) self::LAB, 'artNo' => 'ART-1', 'sampleReceivedDate' => '2026-09-26 10:00:00',
            'rejectionDate' => '', 'labComments' => 'checked', 'approvedBy' => $signer, 'testedBy' => $signer,
        ];
    }
}
