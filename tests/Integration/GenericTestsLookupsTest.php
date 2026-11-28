<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\GenericTestsService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Custom Tests lookups that read one sample, one test type or the failure reasons.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GenericTestsLookupsTest extends TestCase
{
    private const DATABASE = 'intelis_generic_tests_lookups_test';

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
            'system_config', 'global_config', 'facility_details', 'r_test_types', 'form_generic',
            'generic_test_results', 'r_generic_test_failure_reasons',
        ]);
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        foreach ([1 => 'Malaria', 2 => 'Dengue'] as $id => $name) {
            $db->insert('r_test_types', [
                'test_type_id' => $id,
                'test_standard_name' => $name,
                'test_generic_name' => strtolower($name),
                'test_short_code' => strtoupper(substr($name, 0, 3)),
                'test_status' => 'active',
                'test_form_config' => json_encode([
                    'requestSection' => ["f_species$id" => ['field_name' => "Species $id", 'field_code' => "code$id"]],
                    'otherSection' => ['Travel' => ["f_area$id" => ['field_name' => "Area $id"]]],
                ]),
                'test_results_config' => json_encode([
                    'result_type' => [1 => 'qualitative'],
                    'result' => ['Positive', 'Negative'],
                    'result_interpretation' => ["Detected $id", "Not detected $id"],
                ]),
            ]);
        }
        foreach ([7, 8] as $id) {
            $db->insert('form_generic', [
                'sample_id' => $id,
                'unique_id' => "u$id",
                'vlsm_instance_id' => 'test',
                'test_type' => 2,
                'sample_code' => "DEN-$id",
                'test_type_form' => json_encode(['f_species2' => "serotype $id"]),
            ]);
        }
        foreach (['First', 'Second'] as $name) {
            $db->insert('generic_test_results', ['generic_id' => 7, 'test_name' => $name, 'result' => 'negative']);
        }
        $db->insert('generic_test_results', ['generic_id' => 8, 'test_name' => 'Other', 'result' => 'negative']);

        foreach (
            [
                ['F1', 'Old reason', 'active', '2026-01-01 00:00:00'],
                ['F2', 'New reason', 'active', '2026-06-01 00:00:00'],
                ['F3', 'Retired reason', 'inactive', '2026-06-01 00:00:00'],
            ] as [$code, $reason, $status, $updated]
        ) {
            $db->insert('r_generic_test_failure_reasons', [
                'test_failure_reason_code' => $code,
                'test_failure_reason' => $reason,
                'test_failure_reason_status' => $status,
                'updated_datetime' => $updated,
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function service(): GenericTestsService
    {
        return ContainerRegistry::get(GenericTestsService::class);
    }

    public function testDynamicFieldsComeFromTheSampleAndItsTestType(): void
    {
        foreach ([7, '7'] as $id) {
            $fields = $this->service()->getDynamicFields($id);

            self::assertSame(['f_species2' => 'serotype 7'], $fields['dynamicValue']);
            self::assertSame(['f_species2' => 'Species 2', 'f_area2' => 'Area 2'], $fields['dynamicLabel']);
            self::assertSame(2, (int) $fields['testDetails']['test_type_id']);
        }
    }

    public function testOneSampleListsOnlyItsOwnTests(): void
    {
        foreach ([7, '7'] as $id) {
            $tests = $this->service()->getTestsByGenericSampleIds($id);

            self::assertSame(['Second', 'First'], array_column($tests, 'test_name'));
        }
    }

    public function testFailureReasonsAreActiveAndCanBeLimitedToRecentChanges(): void
    {
        self::assertSame(['Old reason', 'New reason'], array_values($this->service()->getReasonForFailure()));
        self::assertSame(
            ['New reason'],
            array_values($this->service()->getReasonForFailure(true, '2026-03-01 00:00:00'))
        );
        self::assertSame([], $this->service()->getReasonForFailure(true, '2027-01-01'));
    }

    public function testInterpretationUsesTheGivenTestType(): void
    {
        self::assertSame('Detected 2', $this->service()->getInterpretationResults(2, 'Positive'));
        self::assertSame('Not detected 1', $this->service()->getInterpretationResults('1', 'Negative'));
        self::assertNull($this->service()->getInterpretationResults(99, 'Positive'));
    }
}
