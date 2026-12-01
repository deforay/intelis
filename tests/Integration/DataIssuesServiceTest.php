<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\DataIssuesService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The nightly data-issues scan (DataIssuesService::refresh()), for the check
 * that a VL result holds the log value while the copies figure says otherwise.
 * The suppression category is worked out from the result, so such a row files
 * an unsuppressed patient as suppressed.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class DataIssuesServiceTest extends TestCase
{
    private const DATABASE = 'intelis_data_issues_test';

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'r_sample_status',
            'batch_details', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
            'r_vl_art_regimen', 'r_funding_sources', 'r_implementation_partners', 'form_vl',
            's_data_issues', 's_data_issues_scan',
        ]);
        $db->insert('r_sample_status', ['status_id' => 7, 'status_name' => 'Accepted']);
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

    private static function seed(string $uniqueId, string $result, ?string $log, ?string $copies): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => $uniqueId,
            'vlsm_instance_id' => 'test',
            'sample_code' => $uniqueId,
            'result_status' => 7,
            'result' => $result,
            'result_value_log' => $log,
            'result_value_absolute_decimal' => $copies,
            'sample_collection_date' => date('Y-m-d H:i:s'),
            'last_modified_datetime' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return array<string, string[]> sample code => issue keys */
    private static function flags(): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT sample_code, issue_key FROM ' . DataIssuesService::TABLE . " WHERE test_type = 'vl'"
        ) ?: [];
        $flags = [];
        foreach ($rows as $row) {
            $flags[(string) $row['sample_code']][] = (string) $row['issue_key'];
        }
        return $flags;
    }

    public function testAResultHoldingTheLogValueIsFlagged(): void
    {
        self::seed('log-as-result', '6.51', '6.51', '3235936.57');

        ContainerRegistry::get(DataIssuesService::class)->refresh('vl', true);

        self::assertContains('logAsResult', self::flags()['log-as-result'] ?? []);
    }

    /** @return array<string, array{string, ?string, ?string}> result, log, copies */
    public static function rowsThatAreNotFlagged(): array
    {
        return [
            'copies as the result' => ['3235937', '6.51', '3235936.57'],
            'a low decimal with no log' => ['2.5', '', '2.5'],
            'below the detection limit' => ['< 40', '1.6', '40'],
        ];
    }

    #[DataProvider('rowsThatAreNotFlagged')]
    public function testOtherResultsAreNotFlagged(string $result, ?string $log, ?string $copies): void
    {
        self::seed('sample', $result, $log, $copies);

        ContainerRegistry::get(DataIssuesService::class)->refresh('vl', true);

        self::assertNotContains('logAsResult', self::flags()['sample'] ?? []);
    }

    public function testTheCheckIsForVlOnly(): void
    {
        self::assertArrayHasKey('logAsResult', DataIssuesService::predicates('vl'));
        self::assertArrayNotHasKey('logAsResult', DataIssuesService::predicates('eid'));
    }
}
