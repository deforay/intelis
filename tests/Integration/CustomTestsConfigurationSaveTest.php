<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The Custom Tests configuration pages change only the row they were posted:
 * a reference list entry by its id, and a test type's mapping rows by the test
 * type's id. Another entry, and another test type's mappings, stay as they were.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class CustomTestsConfigurationSaveTest extends TestCase
{
    private const DATABASE = 'intelis_custom_tests_configuration_save';

    /** Test type => its mapping table and the mapped id column, with the posted field. */
    private const MAPS = [
        'generic_test_sample_type_map' => ['sample_type_id', 'sampleType'],
        'generic_test_reason_map' => ['test_reason_id', 'testingReason'],
        'generic_test_symptoms_map' => ['symptom_id', 'symptoms'],
        'generic_test_failure_reason_map' => ['test_failure_reason_id', 'testFailureReason'],
        'generic_sample_rejection_reason_map' => ['rejection_reason_id', 'rejectionReason'],
        'generic_test_result_units_map' => ['unit_id', null],
        'generic_test_methods_map' => ['test_method_id', null],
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
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), array_merge([
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log',
            'r_test_types', 'r_generic_sample_types', 'r_generic_symptoms', 'r_generic_test_categories',
            'r_generic_test_failure_reasons', 'r_generic_test_methods', 'r_generic_test_result_units',
            'r_generic_test_reasons', 'r_generic_sample_rejection_reasons',
        ], array_keys(self::MAPS)));
        LegacyAppHarness::withSession();
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Runs a page that saves and leaves by a redirect. */
    private static function drive(string $path, array $post): void
    {
        // The pages error_log() on every save. On stderr that fails an isolated test.
        ini_set('error_log', '/dev/null');
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return;
                }
            }
            throw $e;
        }
    }

    /**
     * Page => [table, id column, name column, posted id field, the post that renames
     * the entry to 'Renamed'].
     *
     * @return iterable<string, array{string, string, string, string, string, array<string, string>}>
     */
    public static function referenceLists(): iterable
    {
        $base = '/generic-tests/configuration/';
        yield 'sample type' => [
            $base . 'sample-types/save-sample-type-helper.php', 'r_generic_sample_types', 'sample_type_id',
            'sample_type_name', 'sampleTypeId',
            ['sampleTypeName' => 'Renamed', 'sampleTypeCode' => 'RN', 'sampleTypeStatus' => 'active'],
        ];
        yield 'symptom' => [
            $base . 'symptoms/save-symptoms-helper.php', 'r_generic_symptoms', 'symptom_id',
            'symptom_name', 'symptomId',
            ['symptomName' => 'Renamed', 'symptomCode' => 'RN', 'status' => 'active'],
        ];
        yield 'test category' => [
            $base . 'test-categories/save-test-categories-helper.php', 'r_generic_test_categories', 'test_category_id',
            'test_category_name', 'testCategoryId',
            ['testCategory' => 'Renamed', 'testCategoryStatus' => 'active'],
        ];
        yield 'test failure reason' => [
            $base . 'test-failure-reasons/save-test-failure-reason-helper.php', 'r_generic_test_failure_reasons',
            'test_failure_reason_id', 'test_failure_reason', 'testFailureReasonId',
            ['testFailureReason' => 'Renamed', 'testFailureReasonCode' => 'RN', 'testFailureReasonStatus' => 'active'],
        ];
        yield 'test method' => [
            $base . 'test-methods/save-test-methods-helper.php', 'r_generic_test_methods', 'test_method_id',
            'test_method_name', 'testMethodId',
            ['testMethod' => 'Renamed', 'testMethodStatus' => 'active'],
        ];
        yield 'result unit' => [
            $base . 'test-result-units/save-test-result-units-helper.php', 'r_generic_test_result_units', 'unit_id',
            'unit_name', 'unitId',
            ['unitName' => 'Renamed', 'status' => 'active'],
        ];
        yield 'testing reason' => [
            $base . 'testing-reasons/save-testing-reason-helper.php', 'r_generic_test_reasons', 'test_reason_id',
            'test_reason', 'testReasonId',
            ['testReason' => 'Renamed', 'testReasonCode' => 'RN', 'testReasonStatus' => 'active'],
        ];
        yield 'sample rejection reason' => [
            $base . 'sample-rejection-reasons/save-generic-sample-rejection-reasons-helper.php',
            'r_generic_sample_rejection_reasons', 'rejection_reason_id', 'rejection_reason_name', 'rejectionReasonId',
            ['rejectionReasonName' => 'Renamed', 'rejectionReasonCode' => 'RN', 'rejectionReasonStatus' => 'active'],
        ];
    }

    /** @param array<string, string> $post */
    #[DataProvider('referenceLists')]
    #[RunInSeparateProcess]
    public function testAReferenceListSaveRenamesOnlyThePostedEntry(
        string $page,
        string $table,
        string $idColumn,
        string $nameColumn,
        string $idField,
        array $post
    ): void {
        $db = LegacyAppHarness::db();
        $extra = $table === 'r_generic_test_failure_reasons' ? ['test_failure_reason_code' => 'X'] : [];
        foreach (['First', 'Second'] as $name) {
            self::assertNotFalse($db->insert($table, [$nameColumn => $name] + $extra), $db->getLastError());
        }
        $ids = array_map('intval', array_column(
            $db->rawQuery("SELECT $idColumn FROM $table ORDER BY $idColumn"),
            $idColumn
        ));

        self::drive($page, [$idField => base64_encode((string) $ids[0])] + $post);

        $names = array_column($db->rawQuery("SELECT $nameColumn FROM $table ORDER BY $idColumn"), $nameColumn);
        self::assertSame(['Renamed', 'Second'], $names, 'only the posted entry is renamed');
    }

    #[RunInSeparateProcess]
    public function testARejectionReasonStatusChangeTouchesOnlyTheListedReasons(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['First', 'Second', 'Third'] as $name) {
            $db->insert('r_generic_sample_rejection_reasons', [
                'rejection_reason_name' => $name, 'rejection_reason_status' => 'active',
            ]);
        }

        self::drive('/generic-tests/configuration/sample-rejection-reasons/update-vl-rejection-status.php', [
            'id' => '1,3', 'status' => 'inactive',
        ]);

        self::assertSame(
            ['inactive', 'active', 'inactive'],
            array_column($db->rawQuery(
                'SELECT rejection_reason_status FROM r_generic_sample_rejection_reasons ORDER BY rejection_reason_id'
            ), 'rejection_reason_status')
        );
    }

    /**
     * A test type's save deletes its mapping rows and writes the ones posted.
     * Another test type's mapping rows stay.
     */
    #[RunInSeparateProcess]
    public function testATestTypeSaveReplacesOnlyItsOwnMappings(): void
    {
        $db = LegacyAppHarness::db();
        // The mappings point at reference rows this test does not need. The page
        // also saves with the checks off.
        $db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        foreach ([1 => 'Saved', 2 => 'Other'] as $testTypeId => $name) {
            $db->insert('r_test_types', [
                'test_type_id' => $testTypeId, 'test_standard_name' => $name, 'test_generic_name' => $name,
                'test_short_code' => strtoupper($name), 'test_status' => 'active',
            ]);
            foreach (array_keys(self::MAPS) as $map) {
                self::assertNotFalse($db->insert($map, [
                    self::MAPS[$map][0] => 1, 'test_type_id' => $testTypeId,
                ]), $db->getLastError());
            }
        }

        self::drive('/generic-tests/configuration/edit-test-type-helper.php', [
            'testTypeId' => base64_encode('1'),
            'testStandardName' => 'Saved',
            'testGenericName' => 'Saved again',
            'testShortCode' => 'SAVED',
            'testLoincCode' => '',
            'testCategory' => '1',
            'status' => 'active',
            'fieldName' => [], 'fieldOrder' => [], 'fdropDown' => [],
            'resultType' => 'qualitative',
            'qualitativeResult' => 'Positive,Negative',
            'resultConfig' => ['test_result_unit' => ['2'], 'methods' => [['2']]],
            'sampleType' => ['2'],
            'testingReason' => ['2'],
            'symptoms' => ['2'],
            'testFailureReason' => ['2'],
            'rejectionReason' => ['2'],
        ]);

        self::assertSame(
            ['Saved', 'Other'],
            array_column(
                $db->rawQuery('SELECT test_standard_name FROM r_test_types ORDER BY test_type_id'),
                'test_standard_name'
            ),
            "the other test type's own row stays"
        );
        foreach (self::MAPS as $map => [$column]) {
            $mapped = static fn(int $testTypeId): array => array_map('intval', array_column($db->rawQuery(
                "SELECT $column FROM $map WHERE test_type_id = ? ORDER BY $column",
                [$testTypeId]
            ), $column));
            self::assertSame([2], $mapped(1), "$map: the saved test type has the posted mapping");
            self::assertSame([1], $mapped(2), "$map: the other test type's mapping stays");
        }
    }
}
