<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The "CD4 Below 200" tab of the CD4 clinic report.
 *
 * The tab used to be "Positivity" and listed every result above zero, so it
 * showed almost every tested sample. A CD4 result is a count. The tab now lists
 * accepted results below 200 cells/mm3, the band the dashboard pie calls
 * "Below 200".
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Cd4Below200ResultsTest extends TestCase
{
    private const DATABASE = 'intelis_cd4_below_200_results_test';
    private const PAGE = '/cd4/management/get-cd4-below-200-results.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_cd4_sample_types', 'r_cd4_sample_rejection_reasons', 'r_cd4_test_reasons',
            'form_cd4', 'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (4, 'Rejected'), (6, 'Received at Testing Lab'), (7, 'Accepted')"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(array $columns): void
    {
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => 11,
            'lab_id' => 21,
            'sample_code' => 'CD4' . bin2hex(random_bytes(4)),
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result_status' => 7,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_cd4 (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /** @return list<string> the CD4 results the tab lists, sorted */
    private function listedResults(): array
    {
        $post = ['sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 100];
        $request = LegacyAppHarness::withPost($post, self::PAGE);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $output = json_decode($body, true);
        self::assertIsArray($output, $body);

        // The result is the column before the status, the last one.
        $results = array_map(fn(array $row) => (string) $row[count($row) - 2], $output['aaData']);
        sort($results);
        return $results;
    }

    #[RunInSeparateProcess]
    public function testOnlyAcceptedResultsBelow200AreListed(): void
    {
        // The form stores "<50" as "&lt;50".
        foreach (['150', '&lt;50', "199c/\u{00b5}L", '0'] as $result) {
            $this->seed(['cd4_result' => $result]);
        }
        foreach (['200', '350', '501 C/ml', '23%', 'Invalid', '<300'] as $result) {
            $this->seed(['cd4_result' => $result]);
        }
        // Below 200, but not an accepted result.
        $this->seed(['cd4_result' => '120', 'result_status' => 6]);
        $this->seed(['cd4_result' => '100', 'is_sample_rejected' => 'yes', 'result_status' => 4]);

        self::assertSame(['&lt;50', '0', '150', "199c/\u{00b5}L"], $this->listedResults());
    }
}
