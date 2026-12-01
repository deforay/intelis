<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\EidService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * EID bulk import saves a sample under a lab the user may use, not whichever
 * lab the spreadsheet names (EidService::saveBulkImportRow). A cloud-LIS user
 * of one lab typed another lab's name and created samples in that lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EidBulkImportLabTest extends TestCase
{
    private const DATABASE = 'intelis_eid_bulk_import_lab_test';

    private const OWN_LAB = 5;

    private const OTHER_LAB = 6;

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'geographical_divisions',
        'form_eid', 'r_eid_sample_type', 'r_eid_sample_rejection_reasons', 'r_eid_results',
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

    /** One spreadsheet row, by column letter, naming $labName as the testing lab (column AA). */
    private static function import(string $sampleCode, string $labName): int
    {
        return ContainerRegistry::get(EidService::class)->saveBulkImportRow([
            'B' => $sampleCode, 'E' => 'Clinic', 'G' => 'Child', 'I' => 'F',
            'W' => '2026-11-01 10:00:00', 'AA' => $labName,
        ]);
    }

    private static function labOf(string $sampleCode): ?int
    {
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT lab_id FROM form_eid WHERE sample_code = ?', [$sampleCode]);
        return $row === null ? null : (int) $row['lab_id'];
    }

    public function testARowNamingAnotherLabIsSavedInTheUsersOwnLab(): void
    {
        self::signIn(self::OWN_LAB);

        self::import('EID-1', 'Lab ' . self::OTHER_LAB);

        self::assertSame(self::OWN_LAB, self::labOf('EID-1'));
    }

    public function testARowNamingTheUsersOwnLabKeepsIt(): void
    {
        self::signIn(self::OWN_LAB);

        self::import('EID-2', 'Lab ' . self::OWN_LAB);

        self::assertSame(self::OWN_LAB, self::labOf('EID-2'));
    }

    /** A sample already saved, as an earlier import or the request form left it. */
    private static function saved(string $sampleCode, int $labId, string $childName): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_eid', [
            'sample_code' => $sampleCode, 'lab_id' => $labId, 'facility_id' => 11,
            'child_name' => $childName, 'request_created_by' => 'u0',
            'request_created_datetime' => '2026-01-02 03:04:05',
        ]);
        return (int) $db->getInsertId();
    }

    /** @return array<string, mixed> */
    private static function sample(int $eidId): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT lab_id, child_name, request_created_by, request_created_datetime FROM form_eid WHERE eid_id = ?',
            [$eidId]
        );
    }

    public function testReImportingASampleOfTheUsersOwnLabUpdatesItAndKeepsWhenItWasCreated(): void
    {
        $eidId = self::saved('EID-4', self::OWN_LAB, 'Before');
        self::signIn(self::OWN_LAB);

        self::assertSame($eidId, self::import('EID-4', 'Lab ' . self::OWN_LAB));

        $sample = self::sample($eidId);
        self::assertSame('Child', $sample['child_name'], 'the row updated the sample');
        self::assertSame(self::OWN_LAB, (int) $sample['lab_id']);
        self::assertSame('u0', $sample['request_created_by']);
        self::assertSame('2026-01-02 03:04:05', $sample['request_created_datetime']);
        self::assertSame(1, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM form_eid WHERE sample_code = 'EID-4'"
        )['n'], 'no second sample');
    }

    public function testARowWithTheCodeOfAnotherLabsSampleLeavesThatSampleAlone(): void
    {
        $theirs = self::saved('EID-5', self::OTHER_LAB, 'Theirs');
        self::signIn(self::OWN_LAB);

        $ours = self::import('EID-5', 'Lab ' . self::OTHER_LAB);

        self::assertNotSame($theirs, $ours, 'saved as a sample of the user\'s own lab');
        self::assertSame(self::OWN_LAB, (int) self::sample($ours)['lab_id']);
        $sample = self::sample($theirs);
        self::assertSame(self::OTHER_LAB, (int) $sample['lab_id']);
        self::assertSame('Theirs', $sample['child_name']);
        self::assertSame('2026-01-02 03:04:05', $sample['request_created_datetime']);
    }

    public function testAUserWithNoLabImportsNothing(): void
    {
        self::signIn(null);

        try {
            self::import('EID-3', 'Lab ' . self::OTHER_LAB);
            self::fail('a user with no lab saved a sample');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }
        self::assertNull(self::labOf('EID-3'), 'no sample saved');
    }
}
