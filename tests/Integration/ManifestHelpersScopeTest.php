<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The referral-lab move changes only the posted referrals that this lab sent
 * and that are not cancelled. The manifest code lookup lists only codes that
 * match the search, the test type and the manifest type. Each test keeps a
 * neighbour that a missing condition would reach.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class ManifestHelpersScopeTest extends TestCase
{
    private const DATABASE = 'intelis_manifest_helpers_scope_test';

    private const LAB = 5;

    private const REFERRAL_LAB = 6;

    private const NEW_REFERRAL_LAB = 7;

    private const CLINIC = 11;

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
            'r_sample_status', 'facility_details', 'testing_labs', 'form_tb', 'tb_tests', 'specimen_manifests',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Received at lab'), (12, 'Cancelled')"
        );
        foreach ([self::LAB, self::REFERRAL_LAB, self::NEW_REFERRAL_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            $db->insert('testing_labs', ['test_type' => 'tb', 'facility_id' => $lab]);
        }
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Admin', 'roleId' => 1, 'labId' => self::LAB,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Runs a helper and returns what it printed. */
    private static function drive(string $path, array $post): string
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return '';
                }
            }
            throw $e;
        }
        return (string) $response->getBody();
    }

    /** @param array<string, mixed> $row */
    private static function referral(array $row = []): int
    {
        $db = LegacyAppHarness::db();
        $saved = $db->insert('form_tb', $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'facility_id' => self::CLINIC,
            'lab_id' => self::LAB,
            'result_status' => RECEIVED_AT_TESTING_LAB,
            'referred_by_lab_id' => self::LAB,
            'referred_to_lab_id' => self::REFERRAL_LAB,
        ]);
        self::assertNotFalse($saved, 'a form_tb row is seeded: ' . $db->getLastError());
        return (int) $db->getInsertId();
    }

    private static function referredTo(int $id): ?int
    {
        $lab = LegacyAppHarness::db()->rawQueryOne('SELECT referred_to_lab_id FROM form_tb WHERE tb_id = ?', [$id]);
        return $lab['referred_to_lab_id'] === null ? null : (int) $lab['referred_to_lab_id'];
    }

    #[RunInSeparateProcess]
    public function testMovingAReferralChangesOnlyThePostedReferralsThisLabSent(): void
    {
        $moved = self::referral();
        $notPosted = self::referral();
        // Sent by this lab but with no receiving lab, so only the receiving-lab check skips it
        $notReferred = self::referral(['referred_to_lab_id' => null]);
        $cancelled = self::referral(['result_status' => CANCELLED]);
        $sentByAnotherLab = self::referral(['referred_by_lab_id' => self::REFERRAL_LAB]);

        $body = self::drive('/tb/results/update-tb-referral-helper.php', [
            'newReferralLabId' => (string) self::NEW_REFERRAL_LAB,
            'sampleIds' => array_map('strval', [$moved, $notReferred, $cancelled, $sentByAnotherLab]),
            'reasonForReferralLabChange' => 'Analyzer down',
        ]);

        self::assertSame('success', json_decode($body, true)['status'] ?? null, $body);
        self::assertSame(self::NEW_REFERRAL_LAB, self::referredTo($moved));
        self::assertSame(self::REFERRAL_LAB, self::referredTo($notPosted));
        self::assertNull(self::referredTo($notReferred));
        self::assertSame(self::REFERRAL_LAB, self::referredTo($cancelled));
        self::assertSame(self::REFERRAL_LAB, self::referredTo($sentByAnotherLab));
    }

    #[RunInSeparateProcess]
    public function testTheManifestCodeLookupMatchesSearchTestTypeAndManifestType(): void
    {
        $db = LegacyAppHarness::db();
        $manifests = [
            ['ABC-TB-REF', 'tb', 'referral'],
            ['ABC-VL-REF', 'vl', 'referral'],
            ['ABC-TB-COL', 'tb', 'collection'],
            ['XYZ-TB-REF', 'tb', 'referral'],
        ];
        foreach ($manifests as [$code, $module, $type]) {
            $db->insert('specimen_manifests', [
                'manifest_code' => $code, 'added_by' => 'u1', 'module' => $module, 'manifest_type' => $type,
            ]);
            // The lookup offers a referral manifest by the samples sent under it.
            self::referral(['lab_id' => self::LAB, 'referral_manifest_code' => $code]);
        }

        $body = self::drive('/manifests/get-manifest-code.php', [
            'search' => 'ABC',
            'module' => 'tb',
            'manifestType' => 'referral',
        ]);

        self::assertSame(['ABC-TB-REF'], json_decode($body, true), $body);
    }
}
