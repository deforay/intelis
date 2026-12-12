<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\Covid19Service;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * COVID-19 bulk import saves a sample under a lab the user may use, not whichever
 * lab the spreadsheet names (Covid19Service::saveBulkImportRow). A cloud-LIS user
 * of one lab typed another lab's name and created samples in that lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19BulkImportLabTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_bulk_import_lab_test';

    private const OWN_LAB = 5;

    private const OTHER_LAB = 6;

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'geographical_divisions',
        'form_covid19', 'covid19_tests', 'r_covid19_test_reasons', 'r_covid19_sample_type',
        'r_covid19_sample_rejection_reasons', 'r_covid19_results', 'r_sample_status',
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
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        // Cloud LIS: an STS install whose operators sign in as a testing lab.
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([self::OWN_LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function signIn(?int $labId): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'roleCode' => 'lab-user', 'accessType' => 'testing-lab',
            'labId' => $labId, 'instance' => ['type' => 'remoteuser'],
        ]);
    }

    /** An STS user who works as no one lab, so the sheet's lab column is theirs to fill. */
    private static function signInToSts(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'roleCode' => 'sts-user', 'accessType' => 'collection-site',
            'labId' => null, 'instance' => ['type' => 'remoteuser'],
        ]);
    }

    /** One spreadsheet row, by column letter, naming $labName as the testing lab (column AY), with one test. */
    private static function import(string $sampleCode, string $labName): int
    {
        return ContainerRegistry::get(Covid19Service::class)->saveBulkImportRow([
            'A' => $sampleCode, 'F' => 'Clinic', 'G' => 'Patient', 'L' => 'F',
            'AU' => '2026-11-01 10:00:00', 'AY' => $labName,
            'BC' => 'PCR', 'BD' => '2026-11-02 10:00:00', 'BF' => 'negative',
        ]);
    }

    private static function labOf(string $sampleCode): ?int
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT lab_id FROM form_covid19 WHERE sample_code = ?',
            [$sampleCode]
        );
        return $row === null ? null : (int) $row['lab_id'];
    }

    /** The lab on each test saved for the sample: the tests carry the sample's lab too. */
    private static function testLabsOf(string $sampleCode): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT t.facility_id FROM covid19_tests t
               JOIN form_covid19 f ON f.covid19_id = t.covid19_id
              WHERE f.sample_code = ?',
            [$sampleCode]
        );
        return array_map(fn($r) => (int) $r['facility_id'], $rows);
    }

    public function testARowNamingAnotherLabIsSavedInTheUsersOwnLab(): void
    {
        self::signIn(self::OWN_LAB);

        self::import('C19-1', 'Lab ' . self::OTHER_LAB);

        self::assertSame(self::OWN_LAB, self::labOf('C19-1'));
        self::assertSame([self::OWN_LAB], self::testLabsOf('C19-1'));
    }

    public function testARowNamingTheUsersOwnLabKeepsIt(): void
    {
        self::signIn(self::OWN_LAB);

        self::import('C19-2', 'Lab ' . self::OWN_LAB);

        self::assertSame(self::OWN_LAB, self::labOf('C19-2'));
    }

    /** A sample already saved, with one test, as an earlier import or the request form left it. */
    /** @param array<string, mixed> $extra */
    private static function saved(string $sampleCode, ?int $labId, string $patientName, array $extra = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_covid19', [
            'sample_code' => $sampleCode, 'unique_id' => "ULID-$sampleCode", 'lab_id' => $labId,
            'facility_id' => 11, 'patient_name' => $patientName,
        ] + $extra);
        $id = (int) $db->getInsertId();
        $db->insert('covid19_tests', [
            'covid19_id' => $id, 'test_name' => 'Antigen', 'facility_id' => $labId, 'result' => 'positive',
        ]);
        return $id;
    }

    /** @return array<string, mixed> */
    private static function sample(int $covid19Id): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT lab_id, unique_id, patient_name FROM form_covid19 WHERE covid19_id = ?',
            [$covid19Id]
        );
    }

    /** @return list<array{test_name: string, result: string}> */
    private static function testsOf(int $covid19Id): array
    {
        return LegacyAppHarness::db()->rawQuery(
            'SELECT test_name, result FROM covid19_tests WHERE covid19_id = ? ORDER BY test_id',
            [$covid19Id]
        );
    }

    public function testReImportingASampleOfTheUsersOwnLabUpdatesItAndKeepsItsSyncIdentity(): void
    {
        $other = self::saved('C19-OTHER', self::OWN_LAB, 'Other patient');
        $id = self::saved('C19-4', self::OWN_LAB, 'Before');
        self::signIn(self::OWN_LAB);

        self::assertSame($id, self::import('C19-4', 'Lab ' . self::OWN_LAB));

        $untouched = LegacyAppHarness::db()->rawQueryOne(
            'SELECT patient_name, sample_tested_datetime FROM form_covid19 WHERE covid19_id = ?',
            [$other]
        );
        self::assertSame(
            ['patient_name' => 'Other patient', 'sample_tested_datetime' => null],
            $untouched,
            'the other sample of the lab is not changed'
        );

        $sample = self::sample($id);
        self::assertSame('Patient', $sample['patient_name'], 'the row updated the sample');
        self::assertSame(self::OWN_LAB, (int) $sample['lab_id']);
        self::assertSame('ULID-C19-4', $sample['unique_id'], 'the sync still matches its copy');
        self::assertSame(1, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM form_covid19 WHERE sample_code = 'C19-4'"
        )['n'], 'no second sample');
    }

    public function testARowWithTheCodeOfAnotherLabsSampleLeavesThatSampleAndItsTestsAlone(): void
    {
        $theirs = self::saved('C19-5', self::OTHER_LAB, 'Theirs');
        self::signIn(self::OWN_LAB);

        $ours = self::import('C19-5', 'Lab ' . self::OTHER_LAB);

        self::assertNotSame($theirs, $ours, 'saved as a sample of the user\'s own lab');
        self::assertSame(self::OWN_LAB, (int) self::sample($ours)['lab_id']);
        $sample = self::sample($theirs);
        self::assertSame(self::OTHER_LAB, (int) $sample['lab_id']);
        self::assertSame('Theirs', $sample['patient_name']);
        self::assertSame('ULID-C19-5', $sample['unique_id']);
        self::assertSame([['test_name' => 'Antigen', 'result' => 'positive']], self::testsOf($theirs));
    }

    private static function samplesWithCode(string $sampleCode): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT COUNT(*) AS n FROM form_covid19 WHERE sample_code = ?',
            [$sampleCode]
        )['n'];
    }

    /** Every test row saved under any sample of the code. */
    private static function testsWithCode(string $sampleCode): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT COUNT(*) AS n FROM covid19_tests t
               JOIN form_covid19 f ON f.covid19_id = t.covid19_id
              WHERE f.sample_code = ?',
            [$sampleCode]
        )['n'];
    }

    /** The row's one PCR test replaced the saved Antigen test: one set of tests, not two. */
    private static function assertRowsTestReplacedTheSavedOne(string $sampleCode, int $id): void
    {
        self::assertSame(1, self::testsWithCode($sampleCode), 'one set of tests');
        self::assertSame([['test_name' => 'PCR', 'result' => 'negative']], self::testsOf($id));
    }

    public function testOnStsReImportingASampleWithABlankLabUpdatesItAndKeepsItsLab(): void
    {
        $id = self::saved('C19-6', self::OWN_LAB, 'Before');
        self::signInToSts();

        self::assertSame($id, self::import('C19-6', ''));

        self::assertSame(1, self::samplesWithCode('C19-6'), 'no second sample');
        $sample = self::sample($id);
        self::assertSame('Patient', $sample['patient_name'], 'the row updated the sample');
        self::assertSame(self::OWN_LAB, (int) $sample['lab_id']);
        self::assertSame('ULID-C19-6', $sample['unique_id']);
        self::assertRowsTestReplacedTheSavedOne('C19-6', $id);
    }

    public function testReImportingASampleOnAManifestUnderAnotherLabKeepsTheManifestsLab(): void
    {
        $id = self::saved('C19-7', self::OTHER_LAB, 'Before', [
            'sample_package_id' => 9, 'sample_package_code' => 'PKG-9',
        ]);
        self::signInToSts();

        self::assertSame($id, self::import('C19-7', 'Lab ' . self::OWN_LAB));

        self::assertSame(1, self::samplesWithCode('C19-7'), 'no second sample');
        $sample = self::sample($id);
        self::assertSame('Patient', $sample['patient_name'], 'the row updated the sample');
        self::assertSame(self::OTHER_LAB, (int) $sample['lab_id'], 'kept the manifest\'s lab');
        self::assertRowsTestReplacedTheSavedOne('C19-7', $id);
        self::assertSame([self::OTHER_LAB], self::testLabsOf('C19-7'), 'the test carries the manifest\'s lab');
    }

    public function testInCloudLisReImportingASampleWithNoLabYetUpdatesItIntoTheUsersLab(): void
    {
        $id = self::saved('C19-8', null, 'Before');
        self::signIn(self::OWN_LAB);

        self::assertSame($id, self::import('C19-8', 'Lab ' . self::OWN_LAB));

        self::assertSame(1, self::samplesWithCode('C19-8'), 'no second sample');
        $sample = self::sample($id);
        self::assertSame('Patient', $sample['patient_name'], 'the row updated the sample');
        self::assertSame(self::OWN_LAB, (int) $sample['lab_id']);
        self::assertRowsTestReplacedTheSavedOne('C19-8', $id);
    }

    public function testAUserWithNoLabImportsNothing(): void
    {
        self::signIn(null);

        try {
            self::import('C19-3', 'Lab ' . self::OTHER_LAB);
            self::fail('a user with no lab saved a sample');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }
        self::assertNull(self::labOf('C19-3'), 'no sample saved');
    }
}
