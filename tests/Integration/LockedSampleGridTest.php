<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A grid shows "Locked" in place of the edit link of a locked sample, unless
 * the user holds the test type's "Edit Locked Samples" privilege.
 *
 * A sample locks when it is Accepted, Rejected or Expired. The grids used to
 * check the lock only on Accepted samples, so a locked Rejected sample kept an
 * Edit link that the edit page then refused. The Custom Tests request list did
 * not check the lock at all.
 *
 * LegacyRequestHandler requires a page with require_once, so every test runs
 * in its own process and drives one grid once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LockedSampleGridTest extends TestCase
{
    private const DATABASE = 'intelis_locked_sample_grid_test';

    private const FACILITY_ID = 11;

    private const TEST_TYPE_ID = 3;

    /** Grid => [test type, table, the page its edit link opens, "Edit Locked Samples"]. */
    private const GRIDS = [
        '/vl/requests/get-request-list.php' => [
            'vl', 'form_vl', '/vl/requests/edit-vl-request.php', '/vl/requests/edit-locked-vl-samples',
        ],
        '/generic-tests/requests/get-request-list.php' => [
            'generic-tests', 'form_generic', '/generic-tests/requests/edit-request.php',
            '/generic-tests/requests/edit-locked-generic-tests-samples',
        ],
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
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'geographical_divisions',
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons', 'r_vl_art_regimen',
            'r_generic_sample_types', 'r_generic_sample_rejection_reasons', 'r_generic_test_reasons',
            'r_test_types', 'r_funding_sources', 'r_implementation_partners',
            'form_vl', 'form_generic', 'activity_log', 'system_config', 'global_config',
            'queue_sample_code_generation',
        ]);
        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_state_id, facility_district,
                 facility_district_id, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 21, 'Capital', 31, 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (4, 'Rejected'), (7, 'Accepted'), (11, 'Expired')"
        );
        $db->rawQuery(
            "INSERT INTO r_test_types
                (test_type_id, test_standard_name, test_generic_name, test_short_code, test_status)
             VALUES (" . self::TEST_TYPE_ID . ", 'Hepatitis E', 'HEV', 'HEV', 'active')"
        );
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function seed(string $grid, string $code, string $locked, int $status): void
    {
        [$testType, $table] = self::GRIDS[$grid];
        $row = [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'sample_code' => $code,
            'facility_id' => self::FACILITY_ID,
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result_status' => $status,
            'locked' => $locked,
        ];
        if ($testType === 'generic-tests') {
            $row['test_type'] = self::TEST_TYPE_ID;
        }
        $db = LegacyAppHarness::db();
        self::assertNotFalse($db->insert($table, $row), "a $table row is seeded: " . $db->getLastError());
    }

    /**
     * The grid's row for each sample code, as one string of its cells.
     *
     * @param list<string> $privileges
     * @return array<string, string>
     */
    private static function rows(string $grid, array $privileges): array
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test',
            'privileges' => array_combine($privileges, $privileges) ?: [],
        ]);
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '', 'hidesrcofreq' => '',
        ], $grid);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "The grid did not return JSON: $body");

        $rows = [];
        foreach ($json['aaData'] ?? [] as $cells) {
            $html = implode(' ', array_map('strval', $cells));
            if (preg_match('/\b(LOCK|OPEN)-\d\b/', strip_tags($html), $m) === 1) {
                $rows[$m[0]] = $html;
            }
        }
        return $rows;
    }

    /** @return iterable<string, array{string, int}> */
    public static function lockedStatuses(): iterable
    {
        foreach (array_keys(self::GRIDS) as $grid) {
            yield "$grid rejected" => [$grid, 4];
            yield "$grid accepted" => [$grid, 7];
            yield "$grid expired" => [$grid, 11];
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('lockedStatuses')]
    public function testALockedSampleShowsLockedInPlaceOfTheEditLink(string $grid, int $status): void
    {
        [, , $editPage] = self::GRIDS[$grid];
        self::seed($grid, 'LOCK-1', 'yes', $status);
        self::seed($grid, 'OPEN-1', 'no', $status);

        $rows = self::rows($grid, [$grid, $editPage]);

        self::assertArrayHasKey('LOCK-1', $rows, 'the locked sample is listed');
        self::assertArrayHasKey('OPEN-1', $rows, 'the open sample is listed');
        self::assertStringNotContainsString($editPage, $rows['LOCK-1'], 'no edit link for the locked sample');
        self::assertStringContainsString('fa-lock', $rows['LOCK-1']);
        self::assertStringContainsString($editPage, $rows['OPEN-1'], 'the open sample keeps its edit link');
    }

    #[RunInSeparateProcess]
    #[DataProvider('lockedStatuses')]
    public function testTheEditLockedPrivilegeKeepsTheEditLink(string $grid, int $status): void
    {
        [, , $editPage, $editLocked] = self::GRIDS[$grid];
        self::seed($grid, 'LOCK-1', 'yes', $status);

        $rows = self::rows($grid, [$grid, $editPage, $editLocked]);

        self::assertArrayHasKey('LOCK-1', $rows);
        self::assertStringContainsString($editPage, $rows['LOCK-1']);
    }
}
