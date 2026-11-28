<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The testing platforms offered on request, result and batch pages.
 *
 * getTestingPlatforms() offers active instruments only, and on batch pages only
 * the user's own lab's instruments and those bound to no lab. Its test-type
 * condition once had no parentheses, so every instrument that listed the test
 * type showed, inactive or in another lab.
 *
 * withSavedPlatforms() adds back a platform a saved record uses, so an edit page
 * keeps it selected after the instrument is deactivated.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TestingPlatformsTest extends TestCase
{
    private const DATABASE = 'intelis_testing_platforms_test';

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

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details', 'instruments',
        ]);

        $db->rawQuery(
            "INSERT INTO instruments
                    (instrument_id, machine_name, supported_tests, status, lab_id, max_no_of_samples_in_a_batch)
             VALUES ('vl-lab-1', 'A VL lab 1', '[\"vl\"]', 'active', 1, 96),
                    ('vl-no-lab', 'B VL no lab', '[\"vl\"]', 'active', NULL, 96),
                    ('vl-lab-2', 'C VL lab 2', '[\"vl\"]', 'active', 2, 96),
                    ('vl-inactive', 'D VL inactive', '[\"vl\"]', 'inactive', 1, 96),
                    ('legacy-null', 'E No supported tests', NULL, 'active', 1, 96),
                    ('legacy-inactive', 'F No supported tests inactive', NULL, 'inactive', 1, 96),
                    ('eid-only', 'G EID only', '[\"eid\"]', 'active', 1, 96)"
        );
        // getTestingPlatforms() caches across requests. Start each test cold.
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return list<string> */
    private function platforms(?string $testType, bool $scopeToLab = false): array
    {
        $general = ContainerRegistry::get(CommonService::class);
        return array_column($general->getTestingPlatforms($testType, $scopeToLab), 'instrument_id');
    }

    #[RunInSeparateProcess]
    public function testATestTypeOffersOnlyActiveInstruments(): void
    {
        self::assertSame(['vl-lab-1', 'vl-no-lab', 'vl-lab-2', 'legacy-null'], $this->platforms('vl'));
    }

    #[RunInSeparateProcess]
    public function testNoTestTypeOffersEveryActiveInstrument(): void
    {
        self::assertSame(
            ['vl-lab-1', 'vl-no-lab', 'vl-lab-2', 'legacy-null', 'eid-only'],
            $this->platforms(null)
        );
    }

    #[RunInSeparateProcess]
    public function testBatchPagesOfferOnlyTheUsersLabAndUnboundInstruments(): void
    {
        $_SESSION['labId'] = 1;

        self::assertSame(['vl-lab-1', 'vl-no-lab', 'legacy-null'], $this->platforms('vl', true));
    }

    #[RunInSeparateProcess]
    public function testASavedPlatformMissingFromTheListIsAddedAsInactive(): void
    {
        $general = ContainerRegistry::get(CommonService::class);
        $list = ['A VL lab 1##vl-lab-1' => 'A VL lab 1'];

        self::assertSame(
            [
                'A VL lab 1##vl-lab-1' => 'A VL lab 1',
                'D VL inactive##vl-inactive' => 'D VL inactive (Inactive)',
                'Old name' => 'Old name (Inactive)',
            ],
            $general->withSavedPlatforms(
                $list,
                ['A VL lab 1##vl-lab-1', 'D VL inactive##vl-inactive', 'Old name', 'No id##', '', null]
            )
        );
    }
}
