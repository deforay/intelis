<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The COVID-19 confirmation manifest add and edit saves take sample ids from
 * the posted form. They now change only samples the user may change, and a
 * sample unticked on the edit page leaves the manifest. The edit save used to
 * clear the old samples by matching the manifest id against the manifest
 * code, so it cleared nothing.
 *
 * The edit takes every sample off the manifest, so it is refused unless the
 * user may change every sample now on it. It writes the stored manifest code,
 * and a posted sample already on another manifest stays there.
 *
 * Each test runs in its own process: the handler requires the page with
 * require_once, so a second save in one process would not run it again.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19ConfirmationManifestTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_confirmation_manifest_test';

    private const LAB = 5;

    private const CLINIC = 11;

    private const OTHER_CLINIC = 12;

    private const ADD = '/covid-19/results/covid-19-add-confirmation-manifest-helper.php';

    private const EDIT = '/covid-19/results/covid-19-edit-confirmation-manifest-helper.php';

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
            'facility_details', 'form_covid19', 'covid19_positive_confirmation_manifest',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Lab', 'facility_type' => 2, 'status' => 'active',
        ]);
        foreach ([self::CLINIC, self::OTHER_CLINIC] as $clinic) {
            $db->insert('facility_details', [
                'facility_id' => $clinic, 'facility_name' => "Clinic $clinic",
                'facility_type' => 1, 'status' => 'active',
            ]);
        }
        // An STS clinic user mapped to one clinic only. Not a testing-lab user,
        // so only the facility check applies, not the cloud-LIS lab check.
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'collection-site', 'facilityMap' => (string) self::CLINIC,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $row */
    private static function seedSample(int $facilityId, array $row = []): int
    {
        $db = LegacyAppHarness::db();
        $saved = $db->insert('form_covid19', $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-11-25 09:00:00',
            'facility_id' => $facilityId,
            'lab_id' => self::LAB,
            'result_status' => 7,
            'result' => 'positive',
        ]);
        self::assertNotFalse($saved, 'a form_covid19 row is seeded: ' . $db->getLastError());
        return (int) $db->getInsertId();
    }

    private static function seedManifest(string $code): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('covid19_positive_confirmation_manifest', [
            'manifest_code' => $code, 'added_by' => 'u1', 'manifest_status' => 'pending', 'module' => 'C19',
            'request_created_datetime' => '2026-11-26 10:00:00',
        ]);
        return (int) $db->getInsertId();
    }

    /** @return array{int|null, string|null} the sample's manifest id and code */
    private static function manifestOf(int $sampleId): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT positive_test_manifest_id, positive_test_manifest_code FROM form_covid19 WHERE covid19_id = ?',
            [$sampleId]
        );
        $id = $row['positive_test_manifest_id'] ?? null;
        return [$id === null ? null : (int) $id, $row['positive_test_manifest_code'] ?? null];
    }

    private static function manifestCount(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT COUNT(*) AS n FROM covid19_positive_confirmation_manifest'
        )['n'];
    }

    private static function manifestStatus(int $manifestId): ?string
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT manifest_status FROM covid19_positive_confirmation_manifest WHERE manifest_id = ?',
            [$manifestId]
        )['manifest_status'] ?? null;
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
                if ($cause instanceof SystemException && in_array((int) $cause->getCode(), [403, 404], true)) {
                    return $cause;
                }
            }
            throw $e;
        }
        return null;
    }

    #[RunInSeparateProcess]
    public function testASampleFromAnUnmappedFacilityIsRefusedAndNothingChanges(): void
    {
        $own = self::seedSample(self::CLINIC);
        $other = self::seedSample(self::OTHER_CLINIC);

        $refusal = self::drive(self::ADD, ['packageCode' => 'CPM-1', 'sampleCode' => [(string) $own, (string) $other]]);

        self::assertNotNull($refusal, 'the save is refused');
        self::assertSame(403, (int) $refusal->getCode());
        self::assertSame(0, self::manifestCount(), 'no manifest is made');
        self::assertSame([null, null], self::manifestOf($own));
        self::assertSame([null, null], self::manifestOf($other));
    }

    #[RunInSeparateProcess]
    public function testAnAddPutsBothPostedSamplesOnTheManifest(): void
    {
        $first = self::seedSample(self::CLINIC);
        $second = self::seedSample(self::CLINIC);
        $notPosted = self::seedSample(self::CLINIC);

        self::assertNull(self::drive(self::ADD, [
            'packageCode' => 'CPM-2', 'sampleCode' => json_encode([(string) $first, (string) $second]),
        ]));

        $manifestId = (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT manifest_id FROM covid19_positive_confirmation_manifest WHERE manifest_code = 'CPM-2'"
        )['manifest_id'];
        self::assertGreaterThan(0, $manifestId, 'the manifest is made');
        self::assertSame([$manifestId, 'CPM-2'], self::manifestOf($first));
        self::assertSame([$manifestId, 'CPM-2'], self::manifestOf($second));
        self::assertSame([null, null], self::manifestOf($notPosted), 'a sample not posted stays off the manifest');
    }

    #[RunInSeparateProcess]
    public function testAnEditThatUnticksASampleTakesItOffTheManifest(): void
    {
        $manifestId = self::seedManifest('CPM-3');
        $kept = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $manifestId, 'positive_test_manifest_code' => 'CPM-3',
        ]);
        $unticked = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $manifestId, 'positive_test_manifest_code' => 'CPM-3',
        ]);

        self::assertNull(self::drive(self::EDIT, [
            'manifestId' => (string) $manifestId, 'manifestCode' => 'CPM-3',
            'manifestStatus' => 'pending', 'sampleCode' => [(string) $kept],
        ]));

        self::assertSame([$manifestId, 'CPM-3'], self::manifestOf($kept));
        self::assertSame([null, null], self::manifestOf($unticked), 'the unticked sample leaves the manifest');
    }

    #[RunInSeparateProcess]
    public function testAnEditOfAManifestThatDoesNotExistIsRefused(): void
    {
        $sample = self::seedSample(self::CLINIC);

        $refusal = self::drive(self::EDIT, [
            'manifestId' => '999', 'manifestCode' => 'CPM-X',
            'manifestStatus' => 'pending', 'sampleCode' => [(string) $sample],
        ]);

        self::assertNotNull($refusal, 'the save is refused');
        self::assertSame([null, null], self::manifestOf($sample));
    }

    #[RunInSeparateProcess]
    public function testAnEditOfAManifestHoldingASampleOfAnUnmappedFacilityIsRefused(): void
    {
        $manifestId = self::seedManifest('CPM-4');
        $own = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $manifestId, 'positive_test_manifest_code' => 'CPM-4',
        ]);
        $other = self::seedSample(self::OTHER_CLINIC, [
            'positive_test_manifest_id' => $manifestId, 'positive_test_manifest_code' => 'CPM-4',
        ]);

        // Only the user's own sample is posted: the other clinic's sample is
        // never on the form, but the save would take it off the manifest.
        $refusal = self::drive(self::EDIT, [
            'manifestId' => (string) $manifestId, 'manifestCode' => 'CPM-4',
            'manifestStatus' => 'dispatched', 'sampleCode' => json_encode([(string) $own]),
        ]);

        self::assertNotNull($refusal, 'the save is refused');
        self::assertSame(403, (int) $refusal->getCode());
        self::assertSame(
            [$manifestId, 'CPM-4'],
            self::manifestOf($other),
            'the other clinic\'s sample stays on the manifest'
        );
        self::assertSame([$manifestId, 'CPM-4'], self::manifestOf($own));
        self::assertSame('pending', self::manifestStatus($manifestId), 'the status does not change');
    }

    #[RunInSeparateProcess]
    public function testAnEditWritesTheStoredManifestCodeNotThePostedOne(): void
    {
        $manifestId = self::seedManifest('CPM-5');
        $sample = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $manifestId, 'positive_test_manifest_code' => 'CPM-5',
        ]);

        self::assertNull(self::drive(self::EDIT, [
            'manifestId' => (string) $manifestId, 'manifestCode' => 'MADE-UP',
            'manifestStatus' => 'pending', 'sampleCode' => [(string) $sample],
        ]));

        self::assertSame([$manifestId, 'CPM-5'], self::manifestOf($sample));
    }

    #[RunInSeparateProcess]
    public function testAnEditDoesNotMoveASampleOffAnotherManifest(): void
    {
        $edited = self::seedManifest('CPM-6');
        $another = self::seedManifest('CPM-7');
        $kept = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $edited, 'positive_test_manifest_code' => 'CPM-6',
        ]);
        $elsewhere = self::seedSample(self::CLINIC, [
            'positive_test_manifest_id' => $another, 'positive_test_manifest_code' => 'CPM-7',
        ]);

        self::assertNull(self::drive(self::EDIT, [
            'manifestId' => (string) $edited, 'manifestCode' => 'CPM-6',
            'manifestStatus' => 'pending', 'sampleCode' => [(string) $kept, (string) $elsewhere],
        ]));

        self::assertSame([$edited, 'CPM-6'], self::manifestOf($kept));
        self::assertSame([$another, 'CPM-7'], self::manifestOf($elsewhere), 'the sample stays on its own manifest');
    }
}
