<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Excel exports of the two detail lists of the API dashboard hold every row
 * that the list finds, in the order of the list.
 *
 * LegacyRequestHandler requires a page with require_once, so every test runs in
 * its own process and opens one page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiDashboardExportsTest extends TestCase
{
    private const DATABASE = 'intelis_api_dashboard_exports_test';

    private const PAGE = '/admin/api-dashboard/api-dashboard.php';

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
            'roles', 'facility_details', 'r_sample_status', 'user_details', 'form_vl', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 2, 'privileges' => [self::PAGE => self::PAGE]]);
        $db->insert('r_sample_status', ['status_id' => 9, 'status_name' => 'Received at Clinic']);
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Riverside &amp; Sons', 'facility_type' => 1,
            'vlsm_instance_id' => 'test', 'status' => 'active',
        ]);
        // More rows than a page of the list, so an export of one page fails here.
        foreach (range(1, 30) as $n) {
            self::sample($n, "P-$n", "-$n days", 'Patient');
        }
        self::sample(31, 'P-TWICE', '-40 days 09:00', '=Amina');
        self::sample(32, 'P-TWICE', '-40 days 10:00', '=Amina');
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function sample(int $n, string $patient, string $when, string $name): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test', 'unique_id' => "u$n", 'facility_id' => 11, 'result_status' => 9,
            'source_of_request' => 'api', 'sample_code' => sprintf('VL%03d', $n),
            'patient_art_no' => $patient, 'patient_first_name' => $name,
            'request_created_datetime' => date('Y-m-d H:i:s', (int) strtotime($when)),
            'sample_collection_date' => date('Y-m-d H:i:s', (int) strtotime($when)),
        ]);
    }

    /** @param array<string, mixed> $post */
    private static function open(string $page, array $post): string
    {
        $request = LegacyAppHarness::withPost($post + ['testType' => 'vl'], "/admin/api-dashboard/$page.php");
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    /**
     * @param array<string, mixed> $post
     * @return list<list<mixed>>
     */
    private static function export(string $page, string $name, array $post): array
    {
        $pattern = TEMP_PATH . "/InteLIS-$name-*.xlsx";
        $before = glob($pattern) ?: [];
        self::assertNotSame('', self::open($page, $post));
        $files = array_values(array_diff(glob($pattern) ?: [], $before));
        self::assertCount(1, $files);
        $reader = new Reader();
        $reader->open($files[0]);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($files[0]);

        return $rows;
    }

    #[RunInSeparateProcess]
    public function testTheMissingSamplesExportHoldsEveryRowInOrder(): void
    {
        $rows = self::export('export-missing-samples', 'Missing-Samples', [
            'order' => [['column' => 6, 'dir' => 'asc']],
        ]);

        self::assertCount(33, $rows);
        self::assertSame(['Low Priority', 'VL001'], array_slice($rows[1], 0, 2));
        self::assertSame('Riverside & Sons', $rows[1][5]);
        self::assertSame(['High Priority', 'VL031', '', 'P-TWICE', '=Amina'], array_slice($rows[32], 0, 5));
        self::assertSame([40, 'API'], [$rows[32][7], $rows[32][8]]);
    }

    #[RunInSeparateProcess]
    public function testTheMissingSamplesExportFollowsTheSearch(): void
    {
        $rows = self::export('export-missing-samples', 'Missing-Samples', ['search' => ['value' => 'P-TWICE']]);

        self::assertSame(['VL032', 'VL031'], array_column(array_slice($rows, 1), 1));
    }

    /** @return iterable<string, array{string, int}> */
    public static function searches(): iterable
    {
        yield 'no search' => ['', 2];
        yield 'one sample of the group' => ['VL031', 1];
        yield 'the patient' => ['P-TWICE', 1];
        yield '_ is a plain character' => ['P_TWICE', 0];
        yield '% is a plain character' => ['P%E', 0];
        yield '0 is a search' => ['0', 1];
        yield 'a group with no API request' => ['P-MANUAL', 0];
    }

    #[DataProvider('searches')]
    #[RunInSeparateProcess]
    public function testTheDuplicatesListFindsTheTypedText(string $search, int $groups): void
    {
        // A group with no 0 in what the search looks at, and one that no API request is in.
        foreach ([111 => 'P-OTHER', 112 => 'P-OTHER', 113 => 'P-MANUAL', 114 => 'P-MANUAL'] as $n => $patient) {
            self::sample($n, $patient, "-50 days 09:00", 'Patient');
        }
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET source_of_request = 'manual' WHERE patient_art_no = 'P-MANUAL'"
        );
        $list = json_decode(self::open('get-duplicates-detail', [
            'draw' => 1, 'start' => 0, 'length' => 10, 'search' => ['value' => $search],
        ]), true);

        self::assertCount($groups, $list['data']);
        self::assertSame($groups, (int) $list['recordsFiltered']);
        if ($groups > 0) {
            $samples = array_column($list['data'], 3);
            self::assertContains('VL031, VL032', array_map(strip_tags(...), $samples), 'It keeps all its samples');
        }
    }

    #[RunInSeparateProcess]
    public function testTheDuplicatesExportNamesEverySampleOfALargeGroup(): void
    {
        foreach (range(200, 449) as $n) {
            self::sample($n, 'P-MANY', '-50 days 09:00', 'Patient');
        }
        $rows = self::export('export-duplicates', 'Potential-Duplicates', ['search' => ['value' => 'P-MANY']]);

        self::assertCount(250, explode(', ', $rows[1][3]));
    }

    #[RunInSeparateProcess]
    public function testTheMissingSamplesTotalsFollowTheFacilityOfTheDashboard(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET facility_id = NULL WHERE sample_code < 'VL021'");
        $counts = json_decode(self::open('get-missing-samples-priority-counts', ['facilityId' => '11']), true);

        self::assertSame(12, (int) $counts['total']);
    }

    #[RunInSeparateProcess]
    public function testTheMissingSamplesExportFollowsTheFacilityOfTheDashboard(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET facility_id = NULL WHERE sample_code < 'VL021'");
        $rows = self::export('export-missing-samples', 'Missing-Samples', ['facilityId' => '11']);

        self::assertCount(13, $rows);
    }

    #[RunInSeparateProcess]
    public function testTheMissingSamplesListSearchesAndSorts(): void
    {
        $list = json_decode(self::open('get-missing-samples-detail', [
            'draw' => 1, 'start' => 0, 'length' => 2,
            'search' => ['value' => 'P-2'], 'order' => [['column' => 1, 'dir' => 'desc']],
        ]), true);

        self::assertSame(11, (int) $list['recordsFiltered'], 'P-2 and P-20 to P-29');
        self::assertSame(['VL029', 'VL028'], array_column($list['data'], 'sample_code'));
    }

    #[RunInSeparateProcess]
    public function testTheDuplicatesExportHoldsPlainText(): void
    {
        // The first of the two has no source, the second came through the API.
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET source_of_request = NULL WHERE sample_code = 'VL031'");
        $rows = self::export('export-duplicates', 'Potential-Duplicates', []);

        self::assertCount(2, $rows);
        self::assertSame(['High Risk', 'P-TWICE', '=Amina', 'VL031, VL032'], array_slice($rows[1], 0, 4));
        self::assertSame(['Not Recorded, API', 2, '0 days', 'Riverside & Sons'], array_slice($rows[1], 5));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function labLists(): iterable
    {
        yield 'missing samples' => ['get-missing-samples-detail', '"sample_code":"VL029"', 'VL031'];
        yield 'duplicates' => ['get-duplicates-detail', 'P-OWN', 'P-TWICE'];
        yield 'missing samples card' => ['get-missing-samples', '"missing_count":30,', '"missing_count":32,'];
        yield 'duplicates card' => [
            'get-duplicate-suspects',
            '"duplicate_groups_count":1,',
            '"duplicate_groups_count":2,',
        ];
    }

    /** A testing-lab user on STS sees no sample of another lab. */
    #[DataProvider('labLists')]
    #[RunInSeparateProcess]
    public function testALabSeesNoSampleOfAnotherLab(string $page, string $shown, string $hidden): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => 12, 'facility_name' => 'Other Lab', 'facility_type' => 2,
            'vlsm_instance_id' => 'test', 'status' => 'active',
        ]);
        $db->rawQuery("UPDATE form_vl SET lab_id = 12 WHERE patient_art_no = 'P-TWICE'");
        // Two of its own, so the duplicates lists have a row as well.
        $db->rawQuery(
            "UPDATE form_vl SET patient_art_no = 'P-OWN', sample_collection_date = NOW(), lab_id = 11
                WHERE sample_code IN ('VL029', 'VL030')"
        );
        LegacyAppHarness::withSession([
            'roleId' => 2, 'labId' => 11, 'privileges' => [self::PAGE => self::PAGE],
            'instance' => ['type' => 'remoteuser'], 'accessType' => 'testing-lab',
        ]);

        $body = self::open($page, ['draw' => 1, 'start' => 0, 'length' => 100]);

        self::assertStringContainsString($shown, $body);
        self::assertStringNotContainsString($hidden, $body);
    }

    /** @return iterable<string, array{string}> */
    public static function exports(): iterable
    {
        yield 'duplicates' => ['export-duplicates'];
        yield 'missing samples' => ['export-missing-samples'];
    }

    #[DataProvider('exports')]
    #[RunInSeparateProcess]
    public function testAnExportNeedsAccessToTheDashboard(string $page): void
    {
        LegacyAppHarness::withSession(['roleId' => 2, 'privileges' => []]);
        $this->expectException(SystemException::class);

        self::open($page, ['async' => 'yes']);
    }
}
