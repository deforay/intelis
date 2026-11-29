<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\TestResultsService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Email Results send path (TestResultsService::canEmailResults()). It queues
 * a mail only when every posted sample is approved or rejected, and is one the
 * user may open: in their facilities, and on cloud-LIS in their lab. The page
 * offers only those, but the sample list comes back from the browser.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EmailResultsScopeTest extends TestCase
{
    private const DATABASE = 'intelis_email_results_scope_test';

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
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'r_sample_status',
            'batch_details', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
            'r_vl_art_regimen', 'r_funding_sources', 'r_implementation_partners', 'form_vl', 'temp_sample_import',
        ]);
        foreach ([4 => 'Rejected', 6 => 'Received at lab', 7 => 'Accepted'] as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name]);
        }
        // id => [facility, lab, status, form attributes]
        $samples = [
            1 => [1, 11, 7, '{"storage":"A1"}'],
            2 => [1, 11, 4, null],
            3 => [1, 11, 6, null],
            4 => [1, 12, 7, null],
            5 => [2, 11, 7, '"not an object"'],
        ];
        foreach ($samples as $id => [$facility, $lab, $status, $attributes]) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'vlsm_instance_id' => 'test', 'sample_code' => "VL$id",
                'facility_id' => $facility, 'lab_id' => $lab, 'result_status' => $status,
                'is_result_mail_sent' => 'no', 'form_attributes' => $attributes,
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function service(): TestResultsService
    {
        return ContainerRegistry::get(TestResultsService::class);
    }

    /** A cloud-LIS operator of lab 11: a testing-lab user on the STS, mapped to facility 1. */
    private static function signInAsCloudLisOperator(): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        LegacyAppHarness::withSession([
            'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => 11, 'facilityMap' => '1',
            'instance' => ['type' => 'remoteuser'],
        ]);
    }

    public function testApprovedAndRejectedResultsMayBeEmailed(): void
    {
        LegacyAppHarness::withSession();

        self::assertTrue(self::service()->canEmailResults('vl', '1,2'));
        self::assertTrue(self::service()->canEmailResults('vl', ['1', '2', '1']), 'a repeated id counts once');
    }

    public function testAResultNotYetApprovedOrAMissingSampleStopsTheMail(): void
    {
        LegacyAppHarness::withSession();

        self::assertFalse(self::service()->canEmailResults('vl', '1,3'), 'sample 3 is only received');
        self::assertFalse(self::service()->canEmailResults('vl', '1,99'), 'sample 99 does not exist');
        self::assertFalse(self::service()->canEmailResults('vl', '1) OR (1=1'));
        self::assertFalse(
            self::service()->canEmailResults('vl', '1,3e0'),
            'MySQL reads 3e0 as sample 3, so the list is refused whole'
        );
    }

    public function testACloudLisOperatorEmailsOnlyTheirOwnLabsAndFacilitiesResults(): void
    {
        self::signInAsCloudLisOperator();

        self::assertTrue(self::service()->canEmailResults('vl', '1,2'));
        self::assertFalse(self::service()->canEmailResults('vl', '1,4'), "sample 4 is another lab's");
        self::assertFalse(self::service()->canEmailResults('vl', '1,5'), 'sample 5 is at an unmapped facility');
    }

    public function testMarkingASampleWhoseAttributesAreNotAnObjectStillMarksIt(): void
    {
        self::service()->updateEmailTestResultsInfo('vl', ['samples' => '1,5', 'to_mail' => 'lab@example.org']);

        $rows = array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT vl_sample_id, is_result_mail_sent, form_attributes FROM form_vl WHERE vl_sample_id IN (1, 5)'
        ), null, 'vl_sample_id');
        self::assertSame(
            ['storage' => 'A1', 'email_sent_to' => 'lab@example.org'],
            json_decode($rows[1]['form_attributes'], true)
        );
        self::assertSame(['email_sent_to' => 'lab@example.org'], json_decode($rows[5]['form_attributes'], true));
        self::assertSame('yes', $rows[5]['is_result_mail_sent']);
    }

    public function testClearingImportsWithoutAUserClearsNothing(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('temp_sample_import', ['sample_code' => 'S1', 'imported_by' => 'u1', 'module' => 'vl']);
        LegacyAppHarness::withSession(['userId' => null]);

        self::service()->clearPreviousImportsByUser(null, 'vl');
        self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM temp_sample_import')['n']);

        self::service()->clearPreviousImportsByUser('u1', 'vl');
        self::assertSame(0, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM temp_sample_import')['n']);
    }
}
