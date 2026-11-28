<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The manifest hash the STS and the lab compare before activation.
 *
 * getManifestHash() hashes the sorted unique ids of a manifest's samples. A TB or
 * Custom Tests sample is on a manifest by its sample_package_code or by its
 * referral_manifest_code. Samples on other manifests stay out.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ManifestHashTest extends TestCase
{
    private const DATABASE = 'intelis_manifest_hash_test';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'form_tb', 'form_generic', 'specimen_manifests', 'system_config', 'global_config', 'facility_details',
        ]);
        LegacyAppHarness::withSession(['labId' => 5]);
        // getManifestHash() caches across requests. Start each test cold.
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string}> */
    public static function referralModules(): array
    {
        return ['TB' => ['form_tb'], 'Custom Tests' => ['form_generic']];
    }

    private static function testType(string $table): string
    {
        return $table === 'form_tb' ? 'tb' : 'generic-tests';
    }

    private function seed(string $table, string $uniqueId, ?string $packageCode, ?string $referralCode): int
    {
        $db = LegacyAppHarness::db();
        $db->insert($table, [
            'sample_code' => $uniqueId,
            'unique_id' => $uniqueId,
            'sample_collection_date' => '2026-09-01 10:00:00',
            'sample_package_code' => $packageCode,
            'referral_manifest_code' => $referralCode,
            'data_sync' => 1,
        ]);

        return (int) $db->getInsertId();
    }

    /** @param list<string> $uniqueIds */
    private static function hashOf(array $uniqueIds): string
    {
        sort($uniqueIds, SORT_STRING);
        return hash('sha256', json_encode($uniqueIds, JSON_UNESCAPED_UNICODE));
    }

    private function service(): TestRequestsService
    {
        return ContainerRegistry::get(TestRequestsService::class);
    }

    #[DataProvider('referralModules')]
    public function testAManifestCoversItsPackageAndItsReferralSamples(string $table): void
    {
        $this->seed($table, 'U-PACKAGE', 'M-1', null);
        $this->seed($table, 'U-REFERRAL', null, 'M-1');
        $this->seed($table, 'U-OTHER', 'M-2', 'M-3');

        self::assertSame(
            self::hashOf(['U-PACKAGE', 'U-REFERRAL']),
            $this->service()->getManifestHash([], self::testType($table), ' M-1 ')
        );
    }

    #[DataProvider('referralModules')]
    public function testAnUnknownManifestHasNoHash(string $table): void
    {
        $this->seed($table, 'U-PACKAGE', 'M-1', null);

        self::assertSame('', $this->service()->getManifestHash([], self::testType($table), 'NO-SUCH'));
    }

    #[DataProvider('referralModules')]
    public function testSelectedSamplesAreHashedByTheirUniqueIds(string $table): void
    {
        $first = $this->seed($table, 'U-FIRST', 'M-1', null);
        $this->seed($table, 'U-SECOND', 'M-1', null);
        $third = $this->seed($table, 'U-THIRD', null, null);

        self::assertSame(
            self::hashOf(['U-FIRST', 'U-THIRD']),
            $this->service()->getManifestHash([$third, $first], self::testType($table))
        );
    }
}
