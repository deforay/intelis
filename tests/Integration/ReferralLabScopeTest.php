<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REFERRED;

/**
 * Referring TB samples to another lab (tb/results/save-tb-referral-helper.php),
 * on a cloud-LIS where one database holds every lab. A lab refers only its own
 * samples, in its user's facilities, the ones the sample picker lists. The page
 * takes sample and manifest ids from the browser, so a crafted post must not
 * refer another lab's sample or take over another lab's referral manifest.
 *
 * One drive per test: the handler uses require_once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ReferralLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_referral_lab_scope_test';

    private const LAB = 5;

    private const OTHER_LAB = 6;

    private const RECEIVING_LAB = 7;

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
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'roles', 'user_details',
            'facility_details', 'geographical_divisions', 'r_sample_status', 'form_tb', 'tb_tests',
            'r_tb_sample_type', 'specimen_manifests', 'form_generic', 'r_test_types',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.80', ['specimen_manifests']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $statuses = [RECEIVED_AT_TESTING_LAB => 'Received', REFERRED => 'Referred', CANCELLED => 'Cancelled'];
        foreach ($statuses as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name, 'status' => 'active']);
        }
        foreach ([self::LAB, self::OTHER_LAB, self::RECEIVING_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        foreach ([11 => 'Mapped clinic', 12 => 'Unmapped clinic'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_type' => 1, 'status' => 'active',
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Lab user', 'roleId' => 2, 'accessType' => 'testing-lab',
            'labId' => self::LAB, 'facilityMap' => '11', 'instance' => ['type' => 'remoteuser'],
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function sample(string $code, int $lab, int $facility = 11): int
    {
        LegacyAppHarness::db()->insert('form_tb', [
            'unique_id' => "u-$code", 'sample_code' => $code, 'facility_id' => $facility, 'lab_id' => $lab,
            'vlsm_instance_id' => 'sts', 'result_status' => RECEIVED_AT_TESTING_LAB,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @return array<string, mixed> */
    private static function row(int $tbId): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_status, referred_by_lab_id, referred_to_lab_id, referral_manifest_code
                FROM form_tb WHERE tb_id = ?',
            [$tbId]
        );
    }

    /** @return list<array<string, mixed>> */
    private static function manifests(string $code): array
    {
        return LegacyAppHarness::db()->rawQuery(
            'SELECT manifest_id, module, lab_id, number_of_samples, manifest_status
                FROM specimen_manifests WHERE manifest_code = ?',
            [$code]
        );
    }

    /**
     * @param list<int> $samples
     * @param array<string, string> $extra
     */
    private static function refer(
        array $samples,
        string $packageCode = 'REF-1',
        string $page = '/tb/results/save-tb-referral-helper.php',
        array $extra = []
    ): void {
        $post = $extra + [
            'referralToLabId' => (string) self::RECEIVING_LAB, 'referralSamples' => array_map('strval', $samples),
            'packageCode' => $packageCode, 'referralReason' => 'second opinion',
        ];
        $request = LegacyAppHarness::withPost($post, $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
            self::fail('the page ends in a redirect');
        } catch (\Throwable $e) {
            $redirect = $e instanceof RedirectException ? $e : $e->getPrevious();
            self::assertInstanceOf(RedirectException::class, $redirect, $e->getMessage());
        }
    }

    /**
     * Posts a referral the user may not save. Returns the refusal's code.
     *
     * @param list<int> $samples
     */
    private static function referRefused(
        array $samples,
        string $packageCode = 'REF-1',
        string $page = '/tb/results/save-tb-referral-helper.php'
    ): int {
        $request = LegacyAppHarness::withPost([
            'referralToLabId' => (string) self::RECEIVING_LAB, 'referralSamples' => array_map('strval', $samples),
            'packageCode' => $packageCode, 'referralReason' => 'second opinion',
        ], $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (SystemException $e) {
            return (int) $e->getCode();
        }
        self::fail('the referral was not refused');
    }

    #[RunInSeparateProcess]
    public function testALabRefersItsOwnSample(): void
    {
        $own = self::sample('OWN', self::LAB);

        self::refer([$own]);

        $row = self::row($own);
        self::assertSame(REFERRED, (int) $row['result_status']);
        self::assertSame(self::LAB, (int) $row['referred_by_lab_id']);
        self::assertSame(self::RECEIVING_LAB, (int) $row['referred_to_lab_id']);
        self::assertSame('REF-1', $row['referral_manifest_code']);
    }

    /** One sample of another lab refuses the whole post: nothing is half done. */
    #[RunInSeparateProcess]
    public function testAnotherLabsSampleIsNotReferred(): void
    {
        $own = self::sample('OWN', self::LAB);
        $other = self::sample('OTHER', self::OTHER_LAB);

        self::assertSame(403, self::referRefused([$own, $other]));

        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) self::row($own)['result_status']);
        self::assertSame([], self::manifests('REF-1'));
        $row = self::row($other);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status'], "another lab's sample is untouched");
        self::assertNull($row['referred_by_lab_id']);
    }

    #[RunInSeparateProcess]
    public function testASampleFromAFacilityOutsideTheMapIsNotReferred(): void
    {
        $unmapped = self::sample('UNMAPPED', self::LAB, 12);

        self::assertSame(403, self::referRefused([$unmapped]));

        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) self::row($unmapped)['result_status']);
    }

    /** The page takes the module from its own path, never from the post. */
    #[RunInSeparateProcess]
    public function testAnotherLabsReferralManifestIsNotTakenOverByNamingAnotherModule(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('specimen_manifests', [
            'manifest_code' => 'REF-6', 'module' => 'tb', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB,
            'number_of_samples' => 1, 'manifest_status' => 'pending', 'added_by' => 'u6',
        ]);
        $theirs = self::sample('THEIRS', self::OTHER_LAB);
        $db->rawQuery(
            "UPDATE form_tb SET result_status = ?, referred_by_lab_id = ?, referred_to_lab_id = 7,
                referral_manifest_code = 'REF-6' WHERE tb_id = ?",
            [REFERRED, self::OTHER_LAB, $theirs]
        );

        // A Custom Tests sample of this lab with the same id as the posted one: read
        // as form_generic, the post would refer it and change the TB manifest.
        $own = self::sample('OWN', self::LAB);
        $db->insert('form_generic', [
            'sample_id' => $own, 'unique_id' => 'g-collide', 'sample_code' => 'G-OWN', 'facility_id' => 11,
            'lab_id' => self::LAB, 'vlsm_instance_id' => 'sts', 'request_created_by' => 'u1',
            'result_status' => RECEIVED_AT_TESTING_LAB,
        ]);

        self::refer([$own], 'REF-6', extra: ['type' => 'generic-tests']);

        self::assertSame(1, (int) self::manifests('REF-6')[0]['number_of_samples'], "lab 6's manifest is unchanged");
        self::assertSame(
            RECEIVED_AT_TESTING_LAB,
            (int) self::row($own)['result_status'],
            'nothing is referred onto it'
        );
        $generic = $db->rawQueryOne('SELECT result_status FROM form_generic WHERE sample_id = ?', [$own]);
        self::assertSame(
            RECEIVED_AT_TESTING_LAB,
            (int) $generic['result_status'],
            'the Custom Tests sample is untouched'
        );
    }

    /** Earlier edits added a manifest row each time. Every row for the code follows the edit. */
    #[RunInSeparateProcess]
    public function testEveryRowOfADuplicatedManifestIsUpdated(): void
    {
        foreach ([4, 9] as $staleCount) {
            LegacyAppHarness::db()->insert('specimen_manifests', [
                'manifest_code' => 'REF-DUP', 'module' => 'tb', 'manifest_type' => 'referral',
                'lab_id' => self::RECEIVING_LAB, 'number_of_samples' => $staleCount, 'manifest_status' => 'pending',
                'added_by' => 'u1',
            ]);
        }

        self::refer([self::sample('OWN', self::LAB)], 'REF-DUP');

        self::assertSame([1, 1], array_map('intval', array_column(self::manifests('REF-DUP'), 'number_of_samples')));
    }

    #[RunInSeparateProcess]
    public function testAManifestIsNotWrittenWhenNoSampleIsReferred(): void
    {
        $cancelled = self::sample('CANCELLED', self::LAB);
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_tb SET result_status = ? WHERE tb_id = ?',
            [CANCELLED, $cancelled]
        );

        self::refer([$cancelled], 'REF-NONE');

        self::assertSame([], self::manifests('REF-NONE'), 'no manifest for a referral that referred nothing');
    }

    #[RunInSeparateProcess]
    public function testCustomTestsRefuseAnotherLabsReferralManifest(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('specimen_manifests', [
            'manifest_code' => 'GREF-6', 'module' => 'generic-tests', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB,
            'number_of_samples' => 1, 'manifest_status' => 'pending', 'added_by' => 'u6',
        ]);
        $db->insert('form_generic', [
            'unique_id' => 'g-theirs', 'sample_code' => 'THEIRS', 'facility_id' => 11, 'lab_id' => self::OTHER_LAB,
            'vlsm_instance_id' => 'sts', 'request_created_by' => 'u6', 'result_status' => REFERRED,
            'referred_by_lab_id' => self::OTHER_LAB, 'referred_to_lab_id' => self::RECEIVING_LAB,
            'referral_manifest_code' => 'GREF-6',
        ]);
        $db->insert('form_generic', [
            'unique_id' => 'g-own', 'sample_code' => 'OWN', 'facility_id' => 11, 'lab_id' => self::LAB,
            'vlsm_instance_id' => 'sts', 'request_created_by' => 'u1', 'result_status' => RECEIVED_AT_TESTING_LAB,
        ]);
        $own = (int) $db->getInsertId();

        self::refer([$own], 'GREF-6', '/generic-tests/results/save-generic-referral-helper.php');

        self::assertSame(1, (int) self::manifests('GREF-6')[0]['number_of_samples'], "lab 6's manifest is unchanged");
        $row = $db->rawQueryOne('SELECT result_status FROM form_generic WHERE sample_id = ?', [$own]);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status'], 'nothing is referred onto it');
        self::assertStringContainsString('belongs to another lab', (string) ($_SESSION['alertMsg'] ?? ''));
    }

    #[RunInSeparateProcess]
    public function testALabAddsToItsOwnReferralManifestWithoutADuplicate(): void
    {
        // Lab 5 referred FIRST and EARLIER on REF-5, and lab 7 has received it.
        $db = LegacyAppHarness::db();
        $db->insert('specimen_manifests', [
            'manifest_code' => 'REF-5', 'module' => 'tb', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB, 'number_of_samples' => 2, 'manifest_status' => 'received',
            'added_by' => 'u1',
        ]);
        foreach (['FIRST', 'EARLIER'] as $code) {
            $db->rawQuery(
                "UPDATE form_tb SET result_status = ?, referred_by_lab_id = ?, referred_to_lab_id = ?,
                    referral_manifest_code = 'REF-5' WHERE tb_id = ?",
                [REFERRED, self::LAB, self::RECEIVING_LAB, self::sample($code, self::LAB)]
            );
        }
        $second = self::sample('SECOND', self::LAB);

        // The edit page sends the same code again, with one more sample.
        self::refer([$second], 'REF-5');

        $manifests = self::manifests('REF-5');
        self::assertCount(1, $manifests, 'one manifest for the code');
        self::assertSame(3, (int) $manifests[0]['number_of_samples'], 'every sample on the code is counted');
        self::assertSame('received', $manifests[0]['manifest_status'], 'adding a sample does not undo the receipt');
        self::assertSame(REFERRED, (int) self::row($second)['result_status']);
        self::assertStringNotContainsString('another lab', (string) ($_SESSION['alertMsg'] ?? ''));
    }

    /** Lab 5 referred FIRST on REF-D to lab 7, and the manifest has the given status. */
    private static function referredOnce(string $status): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('specimen_manifests', [
            'manifest_code' => 'REF-D', 'module' => 'tb', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB, 'number_of_samples' => 1, 'manifest_status' => $status,
            'added_by' => 'u1',
        ]);
        $first = self::sample('FIRST', self::LAB);
        $db->rawQuery(
            "UPDATE form_tb SET result_status = ?, referred_by_lab_id = ?, referred_to_lab_id = ?,
                referral_manifest_code = 'REF-D' WHERE tb_id = ?",
            [REFERRED, self::LAB, self::RECEIVING_LAB, $first]
        );
        return $first;
    }

    /** @return iterable<string, array{string}> */
    public static function manifestStatuses(): iterable
    {
        yield 'pending' => ['pending'];
        yield 'received' => ['received'];
    }

    /** A manifest goes to one lab: a sample for another lab needs a new manifest. */
    #[DataProvider('manifestStatuses')]
    #[RunInSeparateProcess]
    public function testAnExistingManifestIsNotSentToAnotherLab(string $status): void
    {
        $first = self::referredOnce($status);
        $second = self::sample('SECOND', self::LAB);

        self::refer([$second], 'REF-D', extra: ['referralToLabId' => (string) self::OTHER_LAB]);

        self::assertSame(self::RECEIVING_LAB, (int) self::manifests('REF-D')[0]['lab_id']);
        self::assertSame(
            self::RECEIVING_LAB,
            (int) self::row($first)['referred_to_lab_id'],
            'the earlier sample stays'
        );
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) self::row($second)['result_status'], 'nothing is added');
        self::assertStringContainsString('Start a new manifest', (string) ($_SESSION['alertMsg'] ?? ''));
    }

    /** A manifest that cannot be saved leaves no sample referred under its code. */
    #[RunInSeparateProcess]
    public function testSamplesAreNotReferredWhenTheirManifestCannotBeSaved(): void
    {
        $own = self::sample('OWN', self::LAB);
        LegacyAppHarness::db()->rawQuery(
            "ALTER TABLE specimen_manifests ADD CONSTRAINT refuse_manifest CHECK (manifest_code <> 'REF-FAIL')"
        );

        self::refer([$own], 'REF-FAIL');

        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) self::row($own)['result_status'], 'the referral is undone');
        self::assertNull(self::row($own)['referral_manifest_code']);
    }

    #[RunInSeparateProcess]
    public function testAnotherModulesManifestWithTheSameCodeIsLeftAlone(): void
    {
        LegacyAppHarness::db()->insert('specimen_manifests', [
            'manifest_code' => 'REF-X', 'module' => 'generic-tests', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB,
            'number_of_samples' => 3, 'manifest_status' => 'pending', 'added_by' => 'u9',
        ]);
        $own = self::sample('OWN', self::LAB);

        self::refer([$own], 'REF-X');

        $byModule = array_column(self::manifests('REF-X'), null, 'module');
        self::assertSame(self::RECEIVING_LAB, (int) $byModule['generic-tests']['lab_id']);
        self::assertSame(3, (int) $byModule['generic-tests']['number_of_samples']);
        self::assertSame(self::RECEIVING_LAB, (int) $byModule['tb']['lab_id'], 'the TB referral has its own');
    }

    #[RunInSeparateProcess]
    public function testACancelledSampleIsNotReferred(): void
    {
        $cancelled = self::sample('CANCELLED', self::LAB);
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_tb SET result_status = ? WHERE tb_id = ?',
            [CANCELLED, $cancelled]
        );

        self::refer([$cancelled]);

        self::assertSame(CANCELLED, (int) self::row($cancelled)['result_status']);
        self::assertStringContainsString(
            '1 cancelled sample(s) were not referred',
            (string) ($_SESSION['alertMsg'] ?? '')
        );
    }

    /**
     * The Custom Tests referral save is a copy of the TB one. A post with a
     * sample of another lab, or of an unmapped facility, is refused whole.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReferOnlyTheirOwnLabsSample(): void
    {
        $db = LegacyAppHarness::db();
        $ids = [];
        $samples = ['OWN' => [self::LAB, 11], 'OTHER' => [self::OTHER_LAB, 11], 'UNMAPPED' => [self::LAB, 12]];
        foreach ($samples as $code => [$lab, $facility]) {
            $db->insert('form_generic', [
                'unique_id' => "g-$code", 'sample_code' => $code, 'facility_id' => $facility, 'lab_id' => $lab,
                'vlsm_instance_id' => 'sts', 'request_created_by' => 'u1', 'result_status' => RECEIVED_AT_TESTING_LAB,
            ]);
            $ids[$code] = (int) $db->getInsertId();
        }
        $request = LegacyAppHarness::withPost([
            'referralToLabId' => (string) self::RECEIVING_LAB, 'referralSamples' => array_map('strval', $ids),
            'packageCode' => 'GREF-1', 'referralReason' => 'second opinion',
        ], '/generic-tests/results/save-generic-referral-helper.php');
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
            self::fail('the referral was not refused');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }

        $status = static fn(int $id): int => (int) $db->rawQueryOne(
            'SELECT result_status FROM form_generic WHERE sample_id = ?',
            [$id]
        )['result_status'];
        self::assertSame(RECEIVED_AT_TESTING_LAB, $status($ids['OWN']), 'nothing is half done');
        self::assertSame(RECEIVED_AT_TESTING_LAB, $status($ids['OTHER']), "another lab's sample is untouched");
        self::assertSame(RECEIVED_AT_TESTING_LAB, $status($ids['UNMAPPED']), 'an unmapped facility is untouched');
    }

    #[RunInSeparateProcess]
    public function testAnotherLabsReferralManifestIsNotTakenOver(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('specimen_manifests', [
            'manifest_code' => 'REF-6', 'module' => 'tb', 'manifest_type' => 'referral',
            'lab_id' => self::RECEIVING_LAB,
            'number_of_samples' => 1, 'manifest_status' => 'pending', 'added_by' => 'u6',
        ]);
        $manifestId = (int) $db->getInsertId();
        $theirs = self::sample('THEIRS', self::OTHER_LAB);
        $db->rawQuery(
            "UPDATE form_tb SET result_status = ?, referred_by_lab_id = ?, referred_to_lab_id = 7,
                referral_manifest_code = 'REF-6' WHERE tb_id = ?",
            [REFERRED, self::OTHER_LAB, $theirs]
        );
        $own = self::sample('OWN', self::LAB);

        self::refer([$own], 'REF-6');

        $manifest = $db->rawQueryOne(
            'SELECT lab_id, number_of_samples FROM specimen_manifests WHERE manifest_id = ?',
            [$manifestId]
        );
        self::assertSame(1, (int) $manifest['number_of_samples'], "lab 6's manifest is unchanged");
        self::assertSame(
            RECEIVED_AT_TESTING_LAB,
            (int) self::row($own)['result_status'],
            'nothing is referred onto it'
        );
    }
}
