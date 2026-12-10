<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\ImportedSampleMatcher;
use App\Services\SampleAccessService;
use App\Services\TestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\ON_HOLD;

/**
 * A sample locks some days after its result is approved. A role edits a
 * locked sample only with its test type's "Edit Locked Samples" privilege.
 *
 * Before, the edit pages let only the superadmin edit a locked sample, so the
 * privilege did nothing. The VL request edit page read the lock from a
 * variable it never set, so it let any role with VL Edit edit a locked
 * sample. The save handlers did not check the lock at all, so a role that
 * posted a locked sample's id saved over it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LockedSampleEditTest extends TestCase
{
    private const DATABASE = 'intelis_locked_sample_edit_test';

    private const LAB = 5;

    private const CLINIC = 11;

    /** Test type => [table, its "Edit Locked Samples" privilege]. */
    private const MODULES = [
        'vl' => ['form_vl', '/vl/requests/edit-locked-vl-samples'],
        'eid' => ['form_eid', '/eid/requests/edit-locked-eid-samples'],
        'covid19' => ['form_covid19', '/covid-19/requests/edit-locked-covid19-samples'],
        'tb' => ['form_tb', '/tb/requests/edit-locked-tb-samples'],
        'cd4' => ['form_cd4', '/cd4/requests/edit-locked-cd4-samples'],
        'hepatitis' => ['form_hepatitis', '/hepatitis/requests/edit-locked-hepatitis-samples'],
        'generic-tests' => ['form_generic', '/generic-tests/requests/edit-locked-generic-tests-samples'],
    ];

    /** The pages that open a sample to edit it, and the test type of each. */
    private const EDIT_PAGES = [
        'vl/requests/edit-vl-request.php' => 'vl',
        'vl/results/update-vl-test-result.php' => 'vl',
        'eid/requests/eid-edit-request.php' => 'eid',
        'eid/results/eid-update-result.php' => 'eid',
        'covid-19/requests/covid-19-edit-request.php' => 'covid19',
        'covid-19/results/covid-19-update-result.php' => 'covid19',
        'hepatitis/requests/hepatitis-edit-request.php' => 'hepatitis',
        'hepatitis/results/hepatitis-update-result.php' => 'hepatitis',
        'tb/requests/tb-edit-request.php' => 'tb',
        'tb/results/tb-update-result.php' => 'tb',
        'cd4/requests/cd4-edit-request.php' => 'cd4',
        'cd4/results/cd4-update-result.php' => 'cd4',
        'generic-tests/requests/edit-request.php' => 'generic-tests',
    ];

    /** The handlers that save those pages. */
    private const SAVE_HANDLERS = [
        'vl/requests/edit-vl-request-helper.php' => 'vl',
        'vl/results/update-vl-test-result-helper.php' => 'vl',
        'eid/requests/eid-edit-request-helper.php' => 'eid',
        'eid/results/eid-update-result-helper.php' => 'eid',
        'covid-19/requests/covid-19-edit-request-helper.php' => 'covid19',
        'covid-19/results/covid-19-update-result-helper.php' => 'covid19',
        'hepatitis/requests/hepatitis-edit-request-helper.php' => 'hepatitis',
        'hepatitis/results/hepatitis-update-result-helper.php' => 'hepatitis',
        'tb/requests/tb-edit-request-helper.php' => 'tb',
        'tb/results/tb-update-result-helper.php' => 'tb',
        'cd4/requests/cd4-edit-request-helper.php' => 'cd4',
        'cd4/results/cd4-update-result-helper.php' => 'cd4',
        'generic-tests/requests/edit-request-helper.php' => 'generic-tests',
        'generic-tests/results/update-generic-test-result-helper.php' => 'generic-tests',
        'covid-19/results/update-record-confirmatory-tests-helper.php' => 'covid19',
        'classes/Services/Covid19Service.php' => 'covid19',
        'classes/Services/EidService.php' => 'eid',
    ];

    /** The bulk status changes, by test type. */
    private const STATUS_PAGES = [
        '/vl/results/update-test-status.php' => 'vl',
        '/cd4/results/update-test-status.php' => 'cd4',
        '/cd4/results/update-status.php' => 'cd4',
        '/eid/results/update-status.php' => 'eid',
        '/covid-19/results/update-status.php' => 'covid19',
        '/hepatitis/results/update-status.php' => 'hepatitis',
        '/tb/results/update-status.php' => 'tb',
        '/generic-tests/results/update-test-status.php' => 'generic-tests',
    ];

    /** The other handlers that change the status or result of several samples. */
    private const BULK_HANDLERS = [
        'vl/results/accept-failed-result.php' => 'vl',
        'tb/results/save-tb-referral-helper.php' => 'tb',
        'generic-tests/results/save-generic-referral-helper.php' => 'generic-tests',
    ];

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log',
            'r_sample_status', 'facility_details', 'geographical_divisions', 'lab_storage',
            'log_result_updates', 'test_result_attempts', 'instruments',
            'form_vl', 'r_vl_test_reasons', 'r_vl_sample_rejection_reasons', 'r_vl_art_regimen',
            'form_eid', 'form_tb', 'tb_tests', 'form_covid19', 'form_cd4', 'form_hepatitis',
            'form_generic', 'queue_sample_code_generation', 'batch_details',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name)
                       VALUES (1, 'On Hold'), (6, 'Received at lab'), (7, 'Accepted')");
        $db->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Lab', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param list<string> $privileges */
    private static function signIn(array $privileges, int $roleId = 2): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => $roleId, 'accessType' => 'testing-lab', 'labId' => self::LAB,
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
            'privileges' => array_combine($privileges, $privileges) ?: [],
        ]);
    }

    private static function seed(string $testType, string $locked, array $row = []): int
    {
        [$table] = self::MODULES[$testType];
        $db = LegacyAppHarness::db();
        $saved = $db->insert($table, $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'facility_id' => self::CLINIC,
            'lab_id' => self::LAB,
            'result_status' => 7,
            'locked' => $locked,
        ]);
        self::assertNotFalse($saved, "a $table row is seeded: " . $db->getLastError());
        return (int) $db->getInsertId();
    }

    private static function access(): SampleAccessService
    {
        return ContainerRegistry::get(SampleAccessService::class);
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    #[DataProvider('modules')]
    public function testALockedSampleIsNotSavedWithoutTheEditLockedPrivilege(string $testType): void
    {
        $id = self::seed($testType, 'yes');
        self::signIn([]);

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanEdit($testType, $id);
    }

    #[DataProvider('modules')]
    public function testALockedSampleIsSavedWithTheEditLockedPrivilege(string $testType): void
    {
        $id = self::seed($testType, 'yes');
        self::signIn([self::MODULES[$testType][1]]);

        self::access()->assertCanEdit($testType, $id);
        $this->addToAssertionCount(1);
    }

    #[DataProvider('modules')]
    public function testAnotherTestTypesEditLockedPrivilegeDoesNotCount(string $testType): void
    {
        $id = self::seed($testType, 'yes');
        $others = array_diff_key(self::MODULES, [$testType => true]);
        self::signIn(array_column($others, 1));

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanEdit($testType, $id);
    }

    public function testAnUnlockedSampleIsSavedWithoutIt(): void
    {
        $id = self::seed('vl', 'no');
        self::signIn([]);

        self::access()->assertCanEdit('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testTheSuperadminSavesALockedSample(): void
    {
        $id = self::seed('vl', 'yes');
        self::signIn([], 1);

        self::access()->assertCanEdit('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testAnEditPageOpensALockedSampleOnlyWithBothPrivileges(): void
    {
        $edit = '/vl/requests/edit-vl-request.php';
        $locked = ['locked' => 'yes'];

        self::signIn([$edit]);
        self::assertFalse(SampleAccessService::canEdit('vl', $locked, $edit), 'Edit alone');
        self::assertTrue(SampleAccessService::canEdit('vl', ['locked' => 'no'], $edit), 'Edit, unlocked');

        self::signIn(['/vl/requests/edit-locked-vl-samples']);
        self::assertFalse(SampleAccessService::canEdit('vl', $locked, $edit), 'Edit Locked Samples alone');

        self::signIn([$edit, '/vl/requests/edit-locked-vl-samples']);
        self::assertTrue(SampleAccessService::canEdit('vl', $locked, $edit), 'both');
    }

    /** Each edit page applies the rule to the sample it loaded, not to some other variable. */
    public function testEveryEditPageAppliesTheRuleToTheSampleItLoaded(): void
    {
        $wrong = [];
        foreach (self::EDIT_PAGES as $page => $testType) {
            $source = (string) file_get_contents(self::app($page));
            $pattern = '/SampleAccessService::canEdit\(\'' . preg_quote($testType, '/') . '\', \$(\w+), "[^"]+"\)/';
            if (preg_match($pattern, $source, $m) !== 1) {
                $wrong[] = "$page: no SampleAccessService::canEdit('$testType', ...)";
                continue;
            }
            $loaded = '/\$' . $m[1] . ' = \$\w+->(load\(|rawQueryOne\()/';
            if (preg_match($loaded, $source) !== 1) {
                $wrong[] = "$page: \${$m[1]} is not the sample the page loaded";
            }
        }
        self::assertSame([], $wrong);
    }

    public function testEverySaveHandlerChecksTheLock(): void
    {
        $wrong = [];
        foreach (self::SAVE_HANDLERS as $handler => $testType) {
            $source = (string) file_get_contents(self::app($handler));
            if (!str_contains($source, "->assertCanEdit('$testType',")) {
                $wrong[] = $handler;
            }
        }
        self::assertSame([], $wrong, 'These save handlers do not call assertCanEdit().');
    }

    public function testEveryBulkHandlerChecksTheLock(): void
    {
        $wrong = [];
        $handlers = self::BULK_HANDLERS;
        foreach (self::STATUS_PAGES as $page => $testType) {
            $handlers[ltrim($page, '/')] = $testType;
        }
        foreach ($handlers as $handler => $testType) {
            $source = (string) file_get_contents(self::app($handler));
            if (!str_contains($source, "->assertCanEditAll('$testType',")) {
                $wrong[] = $handler;
            }
        }
        self::assertSame([], $wrong, 'These handlers do not call assertCanEditAll().');
    }

    /**
     * Each grid draws "Locked" in place of the edit link when the user may not
     * edit a locked sample, by the one rule in mayEditIfLocked(). A sample
     * locks when it is Accepted, Rejected or Expired. The grids used to check
     * the lock only on Accepted samples. LockedSampleGridTest drives two of
     * the grids; this check holds the rest to the same code.
     */
    public function testEveryGridHidesTheEditLinkOfAnyLockedSample(): void
    {
        $grids = [
            'vl/requests/get-request-list.php' => 'vl',
            'vl/results/get-manual-results.php' => 'vl',
            'vl/results/get-results-for-print.php' => 'vl',
            'eid/requests/get-request-list.php' => 'eid',
            'eid/results/eid-samples-for-manual-result-entry.php' => 'eid',
            'covid-19/requests/get-request-list.php' => 'covid19',
            'covid-19/results/covid-19-samples-for-manual-result-entry.php' => 'covid19',
            'hepatitis/requests/get-request-list.php' => 'hepatitis',
            'hepatitis/results/hepatitis-samples-for-manual-result-entry.php' => 'hepatitis',
            'tb/requests/get-request-list.php' => 'tb',
            'tb/results/tb-samples-for-manual-result-entry.php' => 'tb',
            'cd4/requests/get-request-list.php' => 'cd4',
            'cd4/results/get-manual-results.php' => 'cd4',
            'cd4/results/get-results-for-print.php' => 'cd4',
            'generic-tests/requests/get-request-list.php' => 'generic-tests',
            'generic-tests/results/get-manual-results.php' => 'generic-tests',
            'generic-tests/results/get-generic-test-result-details.php' => 'generic-tests',
        ];
        $wrong = [];
        foreach ($grids as $grid => $testType) {
            $source = (string) file_get_contents(self::app($grid));
            $rule = '/!SampleAccessService::mayEditIfLocked\(\'' . preg_quote($testType, '/') . '\', \$aRow\)\) \{\s*'
                . '\$\w+(\[\])? = \'<a href="javascript:void\(0\);"[^\n]*fa-lock/';
            if (preg_match($rule, $source) !== 1) {
                $wrong[] = $grid;
            }
        }
        self::assertSame([], $wrong, 'These grids do not draw "Locked" by mayEditIfLocked().');
    }

    public function testABulkRefusalNamesTheLockedSamples(): void
    {
        $open = self::seed('vl', 'no');
        $locked = self::seed('vl', 'yes', ['sample_code' => 'LOCKED-1']);
        self::signIn([]);

        try {
            self::access()->assertCanEditAll('vl', [$open, $locked]);
            self::fail('a selection with a locked sample is refused');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
            self::assertStringContainsString('LOCKED-1', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function statusPages(): iterable
    {
        foreach (self::STATUS_PAGES as $page => $testType) {
            yield $page => [$page, $testType];
        }
    }

    /**
     * A selection with a locked sample is refused whole. Rejecting it would
     * clear its result, which the edit pages refuse to change.
     */
    #[RunInSeparateProcess]
    #[DataProvider('statusPages')]
    public function testABulkStatusChangeWithALockedSampleChangesNothing(string $page, string $testType): void
    {
        $open = self::seed($testType, 'no');
        $locked = self::seed($testType, 'yes');
        self::signIn([$page]);

        $refusal = self::drive($page, ['id' => "$open,$locked", 'status' => (string) ON_HOLD]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden');
        self::assertSame(ACCEPTED, self::statusOf($testType, $locked), 'the locked sample is not changed');
        self::assertSame(ACCEPTED, self::statusOf($testType, $open), 'the rest of the selection is not changed either');
    }

    #[RunInSeparateProcess]
    #[DataProvider('statusPages')]
    public function testABulkStatusChangeOfALockedSampleGoesThroughWithTheEditLockedPrivilege(
        string $page,
        string $testType
    ): void {
        $locked = self::seed($testType, 'yes');
        self::signIn([$page, self::MODULES[$testType][1]]);

        $refusal = self::drive($page, ['id' => (string) $locked, 'status' => (string) ON_HOLD]);
        self::assertNull($refusal, (string) $refusal?->getMessage());

        self::assertSame(ON_HOLD, self::statusOf($testType, $locked));
    }

    /**
     * The Custom Tests status change answers as the other modules do, and
     * leaves out a sample with no result when the status says it has one.
     */
    #[RunInSeparateProcess]
    public function testTheCustomTestsStatusChangeSkipsAcceptingASampleWithNoResult(): void
    {
        $page = '/generic-tests/results/update-test-status.php';
        $noResult = self::seed('generic-tests', 'no', ['result_status' => 6, 'sample_code' => 'NO-RESULT']);
        $withResult = self::seed('generic-tests', 'no', ['result_status' => 6, 'result' => 'Positive']);
        self::signIn([$page]);

        $request = LegacyAppHarness::withPost(['id' => "$noResult,$withResult", 'status' => (string) ACCEPTED], $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $reply = json_decode((string) $handler->handle($request)->getBody(), true);

        self::assertSame('ok', $reply['status'] ?? null);
        self::assertSame(1, $reply['updated'] ?? null);
        self::assertSame(['NO-RESULT'], $reply['skipped'] ?? null);
        self::assertSame(6, self::statusOf('generic-tests', $noResult));
        self::assertSame(ACCEPTED, self::statusOf('generic-tests', $withResult));
    }

    /** An imported result does not replace a locked sample's result. */
    #[DataProvider('modules')]
    public function testAnImportDoesNotChooseALockedSample(string $testType): void
    {
        self::seed($testType, 'yes', ['sample_code' => 'IMP-1']);
        $matcher = ContainerRegistry::get(ImportedSampleMatcher::class);

        self::signIn([]);
        $match = $matcher->find($testType, 'IMP-1', self::LAB);
        self::assertSame(ImportedSampleMatcher::LOCKED, $match['status']);
        self::assertNull($match['id']);
        self::assertFalse(ImportedSampleMatcher::writable($match, true), 'not written, and not added as a new sample');
        self::assertSame(ImportedSampleMatcher::DETAILS_LOCKED, ImportedSampleMatcher::details($match));

        self::signIn([self::MODULES[$testType][1]]);
        self::assertSame(ImportedSampleMatcher::MATCHED, $matcher->find($testType, 'IMP-1', self::LAB)['status']);
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveRefusesALockedSample(): void
    {
        $id = self::seed('vl', 'yes', ['patient_art_no' => 'ART-1']);
        self::signIn(['/vl/requests/edit-vl-request.php']);

        $refusal = self::drive('/vl/requests/edit-vl-request-helper.php', [
            'vlSampleId' => (string) $id,
            'sampleCode' => 'S-1',
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'artNo' => 'ART-CHANGED',
        ]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT patient_art_no FROM form_vl WHERE vl_sample_id = ?', [$id]);
        self::assertSame('ART-1', $row['patient_art_no'], 'the sample is not changed');
    }

    /** Runs a handler. Returns the refusal it threw, or null when it ran to its redirect. */
    private static function drive(string $path, array $post): ?SystemException
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return null;
                }
            }
            if ($e instanceof SystemException) {
                return $e;
            }
            throw $e;
        }
        return null;
    }

    private static function statusOf(string $testType, int $id): int
    {
        [$table] = self::MODULES[$testType];
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT result_status FROM $table WHERE $primaryKey = ?", [$id]);
        return (int) ($row['result_status'] ?? 0);
    }

    private static function app(string $path): string
    {
        return dirname(__DIR__, 2) . '/app/' . $path;
    }
}
