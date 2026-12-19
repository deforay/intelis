<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * Bulk status changes, accepting failed results, the contact status and the COVID-19 result
 * save change only the operator's own lab's samples.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleStatusChangeLabScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_sample_status_lab_scope_test';
    }

    /** @return iterable<string, array{string, string}> */
    public static function statusEndpoints(): iterable
    {
        yield 'vl' => ['vl', '/vl/results/update-test-status.php'];
        yield 'cd4 approval' => ['cd4', '/cd4/results/update-test-status.php'];
        yield 'cd4 status' => ['cd4', '/cd4/results/update-status.php'];
        yield 'eid' => ['eid', '/eid/results/update-status.php'];
        yield 'covid19' => ['covid19', '/covid-19/results/update-status.php'];
        yield 'hepatitis' => ['hepatitis', '/hepatitis/results/update-status.php'];
        yield 'tb' => ['tb', '/tb/results/update-status.php'];
        yield 'generic-tests' => ['generic-tests', '/generic-tests/results/update-test-status.php'];
    }

    /**
     * A selection with one sample of another lab is refused whole: the user's
     * own sample in it is not changed either, so nothing is half done.
     */
    #[RunInSeparateProcess]
    #[DataProvider('statusEndpoints')]
    public function testABulkStatusChangeWithAnotherLabsSampleChangesNothing(string $testType, string $path): void
    {
        $own = self::seed($testType, self::LAB);
        $theirs = self::seed($testType, self::OTHER_LAB);
        $ownBefore = self::row($testType, $own);
        $theirsBefore = self::row($testType, $theirs);
        self::signIn();

        $refusal = self::drive($path, ['id' => "$own,$theirs", 'status' => (string) ON_HOLD]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden');
        self::assertEquals($theirsBefore, self::row($testType, $theirs), "the other lab's sample is not changed");
        self::assertEquals($ownBefore, self::row($testType, $own), 'the own sample is not changed either');
    }

    #[RunInSeparateProcess]
    #[DataProvider('statusEndpoints')]
    public function testABulkStatusChangeOfTheOperatorsOwnSamplesGoesThrough(string $testType, string $path): void
    {
        // Both were already sent to the other side. The change must go there too.
        $first = self::seed($testType, self::LAB, ['data_sync' => 1]);
        $second = self::seed($testType, self::LAB, ['data_sync' => 1]);
        // In the lab too, but not ticked: the change leaves it alone.
        $notListed = self::seed($testType, self::LAB, ['data_sync' => 1]);
        $notListedBefore = self::row($testType, $notListed);
        // Lists cache their counts only in a live session.
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        ini_set('session.save_path', sys_get_temp_dir());
        session_start();
        self::signIn();
        // A list drawn just before still holds its count of these samples.
        $_SESSION['queryCounters'] = ['list' => ['count' => 3, 'timestamp' => time()]];

        try {
            self::assertNull(self::drive($path, ['id' => "$first,$second", 'status' => (string) ON_HOLD]));
            self::assertArrayNotHasKey('queryCounters', $_SESSION, 'the next draw counts again');
        } finally {
            session_destroy();
        }

        self::assertSame(ON_HOLD, (int) self::row($testType, $first)['result_status']);
        self::assertSame(ON_HOLD, (int) self::row($testType, $second)['result_status']);
        self::assertSame(0, (int) self::row($testType, $first)['data_sync'], 'the change is queued to sync');
        self::assertSame(0, (int) self::row($testType, $second)['data_sync'], 'the change is queued to sync');
        self::assertEquals($notListedBefore, self::row($testType, $notListed), 'a sample not listed is not changed');
    }

    /**
     * The COVID-19 bulk status page reads each listed sample's own row to decide
     * whether the tester is filled in, and writes only that row. A sample not
     * listed, seeded first and already with a tester, keeps its tester.
     */
    #[RunInSeparateProcess]
    public function testACovid19BulkTesterChangeFillsOnlyTheListedSample(): void
    {
        $notListed = self::seed('covid19', self::LAB, ['tested_by' => 'earlier-tester', 'result' => 'negative']);
        $notListedBefore = self::row('covid19', $notListed);
        $listed = self::seed('covid19', self::LAB, ['result' => 'negative']);
        self::signIn();

        self::assertNull(self::drive('/covid-19/results/update-status.php', [
            'id' => (string) $listed, 'status' => '', 'tester' => 'bulk-tester',
        ]));

        self::assertSame('bulk-tester', self::row('covid19', $listed)['tested_by'], 'the listed sample had no tester');
        self::assertEquals($notListedBefore, self::row('covid19', $notListed), 'a sample not listed is not changed');
    }

    /**
     * The check reads a posted id as MySQL does in the update: "12abc" is sample
     * 12. A check that skipped such an id would let it through to the update.
     */
    #[RunInSeparateProcess]
    public function testAnIdWithTrailingTextIsCheckedAsTheSampleItMatches(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $before = self::row('vl', $theirs);
        self::signIn();

        $refusal = self::drive('/vl/results/update-test-status.php', [
            'id' => "{$theirs}abc", 'status' => (string) ON_HOLD,
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $theirs));
    }

    /** An STS user mapped to some facilities changes no sample of another facility. */
    #[RunInSeparateProcess]
    public function testABulkStatusChangeOutsideTheUsersFacilitiesIsRefused(): void
    {
        $outside = self::seed('vl', self::LAB);
        $before = self::row('vl', $outside);
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'collection-site',
            'instance' => ['type' => 'remoteuser'], 'facilityMap' => (string) self::OTHER_LAB,
        ]);

        $refusal = self::drive('/vl/results/update-test-status.php', [
            'id' => (string) $outside, 'status' => (string) ON_HOLD,
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $outside));
    }

    #[RunInSeparateProcess]
    public function testAcceptingFailedResultsRefusesASelectionWithAnotherLabsSample(): void
    {
        $failed = ['result_status' => TEST_FAILED, 'result' => '1200'];
        $own = self::seed('vl', self::LAB, $failed);
        $theirs = self::seed('vl', self::OTHER_LAB, $failed);
        self::signIn();
        $_SESSION['privileges'] = ['/vl/requests/edit-vl-request.php' => 'yes'];

        $refusal = self::drive('/vl/results/accept-failed-result.php', [
            'bulkIds' => 'true', 'vlId' => [(string) $own, (string) $theirs],
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame(TEST_FAILED, (int) self::row('vl', $theirs)['result_status']);
        self::assertSame(TEST_FAILED, (int) self::row('vl', $own)['result_status']);
    }

    #[RunInSeparateProcess]
    public function testAcceptingTheOperatorsOwnFailedResultGoesThrough(): void
    {
        $own = self::seed('vl', self::LAB, ['result_status' => TEST_FAILED, 'result' => '1200']);
        // Lists cache their counts only in a live session.
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        ini_set('session.save_path', sys_get_temp_dir());
        session_start();
        self::signIn();
        $_SESSION['privileges'] = ['/vl/requests/edit-vl-request.php' => 'yes'];
        $_SESSION['queryCounters'] = ['failed' => ['count' => 1, 'timestamp' => time()]];

        try {
            $refusal = self::drive('/vl/results/accept-failed-result.php', [
                'bulkIds' => 'true', 'vlId' => [(string) $own],
            ]);

            self::assertNull($refusal);
            self::assertSame(ACCEPTED, (int) self::row('vl', $own)['result_status']);
            self::assertArrayNotHasKey('queryCounters', $_SESSION, 'the failed list counts again');
        } finally {
            session_destroy();
        }
    }

    #[RunInSeparateProcess]
    public function testTheContactStatusOfAnotherLabsSampleIsNotChanged(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB, ['contact_complete_status' => 'no']);
        self::signIn();

        $refusal = self::drive('/vl/program-management/update-contact-completed-status.php', [
            'id' => (string) $theirs, 'value' => 'yes',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('no', self::row('vl', $theirs)['contact_complete_status']);
    }

    #[RunInSeparateProcess]
    public function testTheContactStatusOfTheOperatorsOwnSampleIsChanged(): void
    {
        $own = self::seed('vl', self::LAB, ['contact_complete_status' => 'no']);
        self::signIn();

        $refusal = self::drive('/vl/program-management/update-contact-completed-status.php', [
            'id' => (string) $own, 'value' => 'yes',
        ]);

        self::assertNull($refusal);
        self::assertSame('yes', self::row('vl', $own)['contact_complete_status']);
    }

    #[RunInSeparateProcess]
    public function testACovid19ConfirmatoryResultForAnotherLabsSampleIsRefused(): void
    {
        $theirs = self::seed('covid19', self::OTHER_LAB, ['result' => 'negative']);
        self::signIn();

        $refusal = self::drive('/covid-19/results/update-record-confirmatory-tests-helper.php', [
            'covid19SampleId' => (string) $theirs, 'labId' => (string) self::LAB, 'result' => 'positive',
            'isSampleRejected' => 'no',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('negative', self::row('covid19', $theirs)['result']);
        self::assertSame(self::OTHER_LAB, (int) self::row('covid19', $theirs)['lab_id']);
    }

    /** @return array{int, int, int, int} sample A, its test, sample B, its test */
    private static function covid19SamplesWithTests(): array
    {
        $db = LegacyAppHarness::db();
        $tests = [];
        foreach (['A', 'B'] as $name) {
            $id = self::seed('covid19', self::LAB);
            $db->insert('covid19_tests', [
                'covid19_id' => $id, 'test_name' => "PCR $name", 'result' => 'negative', 'facility_id' => self::LAB,
            ]);
            $tests[] = $id;
            $tests[] = (int) $db->getInsertId();
        }
        return $tests;
    }

    /** @return array<string, mixed>|null */
    private static function covid19Test(int $testId): ?array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM covid19_tests WHERE test_id = ?', [$testId]);
    }

    /** @return array<string, mixed> */
    private static function covid19ResultPost(int $sampleId, array $post): array
    {
        return $post + [
            'covid19SampleId' => (string) $sampleId,
            'sampleCode' => (string) self::row('covid19', $sampleId)['sample_code'],
            'labId' => (string) self::LAB,
            'patientId' => 'P-1',
            'isSampleRejected' => 'no',
        ];
    }

    /** Saving sample A with sample B's test id in the deleted rows leaves B's test. */
    #[RunInSeparateProcess]
    public function testACovid19ResultSaveDeletesNoTestOfAnotherSample(): void
    {
        [$a, $testOfA, , $testOfB] = self::covid19SamplesWithTests();
        self::signIn();

        $refusal = self::drive('/covid-19/results/covid-19-update-result-helper.php', self::covid19ResultPost($a, [
            'deletedRow' => base64_encode((string) $testOfB) . ',' . base64_encode((string) $testOfA),
        ]));

        self::assertNull($refusal);
        self::assertNotNull(self::covid19Test($testOfB), "sample B's test is not deleted");
        self::assertNull(self::covid19Test($testOfA), "sample A's own test is deleted");
    }

    #[RunInSeparateProcess]
    public function testACovid19ResultSaveChangesNoTestOfAnotherSample(): void
    {
        [$a, , , $testOfB] = self::covid19SamplesWithTests();
        $before = self::covid19Test($testOfB);
        self::signIn();

        $refusal = self::drive('/covid-19/results/covid-19-update-result-helper.php', self::covid19ResultPost($a, [
            'testName' => ['PCR'], 'testId' => [base64_encode((string) $testOfB)], 'testResult' => ['positive'],
            'testDate' => [''], 'testingPlatform' => [''],
        ]));

        self::assertNull($refusal);
        self::assertEquals($before, self::covid19Test($testOfB), "sample B's test is not changed");
    }
}
