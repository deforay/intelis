<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\VlService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Cancelling a request through the API (AbstractTestService::cancelSample()).
 * A sample is cancelled only while it has no final result. A sample with a
 * result, already cancelled, or not found reports failure and is left as it is.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class CancelSampleTest extends TestCase
{
    private const DATABASE = 'intelis_cancel_sample_test';

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'r_sample_status',
            'batch_details', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
            'r_vl_art_regimen', 'r_funding_sources', 'r_implementation_partners', 'form_vl',
        ]);
        foreach ([4 => 'Rejected', 6 => 'Received at lab', 7 => 'Accepted', 12 => 'Cancelled'] as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name]);
        }
        foreach (['received' => 6, 'approved' => 7, 'rejected' => 4, 'cancelled' => 12] as $uniqueId => $status) {
            $db->insert('form_vl', [
                'unique_id' => $uniqueId, 'vlsm_instance_id' => 'test', 'sample_code' => $uniqueId,
                'result_status' => $status, 'data_sync' => 1,
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession(['userId' => 'u1']);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, mixed> */
    private static function sample(string $uniqueId): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl WHERE unique_id = ?', [$uniqueId]);
    }

    public function testASampleWithoutAResultIsCancelled(): void
    {
        self::assertTrue(ContainerRegistry::get(VlService::class)->cancelSample('received', 'api-user'));

        $sample = self::sample('received');
        self::assertSame(12, (int) $sample['result_status']);
        self::assertSame('api-user', $sample['last_modified_by']);
        self::assertSame(0, (int) $sample['data_sync'], 'the cancellation syncs');
    }

    public function testASampleWithAResultOrAlreadyCancelledIsLeftAlone(): void
    {
        $service = ContainerRegistry::get(VlService::class);
        foreach (['approved' => 7, 'rejected' => 4, 'cancelled' => 12] as $uniqueId => $status) {
            self::assertFalse($service->cancelSample($uniqueId), $uniqueId);
            self::assertSame($status, (int) self::sample($uniqueId)['result_status'], $uniqueId);
            self::assertSame(1, (int) self::sample($uniqueId)['data_sync'], $uniqueId);
        }
    }

    /**
     * A result approved after the sample was read must not be cancelled over.
     * That holds only when the status check is in the UPDATE itself, not in a
     * read before it, so the test looks at the statement that ran.
     */
    public function testTheStatusCheckIsPartOfTheUpdate(): void
    {
        ContainerRegistry::get(VlService::class)->cancelSample('received');

        $update = (string) LegacyAppHarness::db()->getLastQuery();
        self::assertStringStartsWith('UPDATE', ltrim($update));
        self::assertMatchesRegularExpression('/`?result_status`?\s+NOT IN\s*\(/i', $update);
    }

    public function testAnUnknownSampleReportsFailure(): void
    {
        self::assertFalse(ContainerRegistry::get(VlService::class)->cancelSample('no-such-sample'));
    }
}
