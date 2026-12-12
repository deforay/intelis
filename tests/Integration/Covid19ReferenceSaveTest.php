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
 * The COVID-19 reference and QC pages change only the rows they were posted:
 * a status change only the listed entries, a save only the posted entry, and a
 * QC data save only its own QC record and test rows.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19ReferenceSaveTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_reference_save';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log',
            'r_covid19_symptoms', 'r_covid19_comorbidities', 'r_covid19_results', 'r_covid19_qc_testkits',
            'qc_covid19', 'qc_covid19_tests',
        ]);
        LegacyAppHarness::withSession();
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Runs a page that saves and leaves by a redirect or a plain reply. */
    private static function drive(string $path, array $post): void
    {
        // A page that error_log()s on stderr fails an isolated test.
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
     * Page => [table, id column, status column, the ids seeded].
     *
     * @return iterable<string, array{string, string, string, string, list<int|string>}>
     */
    public static function statusPages(): iterable
    {
        yield 'symptom' => [
            '/covid-19/reference/update-covid19-symptoms-status.php', 'r_covid19_symptoms', 'symptom_id',
            'symptom_status', [1, 2, 3],
        ];
        yield 'comorbidity' => [
            '/covid-19/reference/update-covid19-comorbidities-status.php', 'r_covid19_comorbidities',
            'comorbidity_id', 'comorbidity_status', [1, 2, 3],
        ];
        // The result list is keyed by text
        yield 'result' => [
            '/covid-19/reference/update-covid19-result-status.php', 'r_covid19_results', 'result_id',
            'status', ['indeterminate', 'negative', 'positive'],
        ];
    }

    /** @param list<int|string> $ids */
    #[DataProvider('statusPages')]
    #[RunInSeparateProcess]
    public function testAStatusChangeTouchesOnlyTheListedEntries(
        string $page,
        string $table,
        string $idColumn,
        string $statusColumn,
        array $ids
    ): void {
        $db = LegacyAppHarness::db();
        foreach ($ids as $id) {
            $row = [$idColumn => $id, $statusColumn => 'active'];
            if ($table === 'r_covid19_results') {
                $row['result'] = (string) $id;
            }
            self::assertNotFalse($db->insert($table, $row), $db->getLastError());
        }

        self::drive($page, ['id' => "{$ids[0]},{$ids[2]}", 'status' => 'inactive']);

        self::assertSame(
            ['inactive', 'active', 'inactive'],
            array_column($db->rawQuery("SELECT $statusColumn FROM $table ORDER BY $idColumn"), $statusColumn)
        );
    }

    #[RunInSeparateProcess]
    public function testAQcTestKitSaveRenamesOnlyThePostedKit(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['First', 'Second'] as $name) {
            $db->insert('r_covid19_qc_testkits', ['testkit_name' => $name, 'status' => 'active']);
        }

        self::drive('/covid-19/reference/save-covid19-qc-test-kits-helper.php', [
            'qcTestId' => base64_encode('1'),
            'testKitName' => 'Renamed',
            'testKitStatus' => 'active',
            'qcTestLable' => ['Label'],
            'expectedResult' => ['positive'],
        ]);

        self::assertSame(
            ['Renamed', 'Second'],
            array_column(
                $db->rawQuery('SELECT testkit_name FROM r_covid19_qc_testkits ORDER BY testkit_id'),
                'testkit_name'
            )
        );
    }

    #[RunInSeparateProcess]
    public function testAResultSaveRenamesOnlyThePostedResult(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['negative', 'positive'] as $id) {
            $db->insert('r_covid19_results', ['result_id' => $id, 'result' => ucfirst($id), 'status' => 'active']);
        }

        self::drive('/covid-19/reference/save-covid19-results-helper.php', [
            'resultId' => base64_encode('negative'),
            'resultName' => 'Renamed',
            'resultStatus' => 'active',
        ]);

        self::assertSame(
            ['Renamed', 'Positive'],
            array_column($db->rawQuery('SELECT result FROM r_covid19_results ORDER BY result_id'), 'result')
        );
    }

    /**
     * A QC data edit deletes the record's test rows and writes the ones posted.
     * Another QC record keeps its row and its test rows.
     */
    #[RunInSeparateProcess]
    public function testAQcDataEditReplacesOnlyItsOwnRecord(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['QC-1', 'QC-2'] as $key => $code) {
            $db->insert('qc_covid19', [
                'unique_id' => "U-$code", 'qc_code' => $code, 'qc_code_key' => $key + 1, 'testkit' => 1,
                'lot_no' => 'LOT-OLD', 'expiry_date' => '2027-01-01', 'lab_id' => 1, 'tested_by' => '1',
                'qc_tested_datetime' => '2026-09-01 10:00:00',
            ]);
            $db->insert('qc_covid19_tests', [
                'qc_id' => $key + 1, 'test_label' => 'Old', 'test_result' => 'negative',
            ]);
        }

        self::drive('/covid-19/results/save-covid-19-qc-data.php', [
            'qcDataId' => base64_encode('1'),
            'qcCode' => 'QC-1',
            'testKit' => base64_encode('1'),
            'lotNo' => 'LOT-NEW',
            'expiryDate' => '01-Jan-2028',
            'labName' => '1',
            'testingPoint' => '',
            'testerName' => '1',
            'receivedOn' => '2026-09-02 09:00',
            'testedOn' => '2026-09-02 10:00',
            'testLabel' => ['New'],
            'testResults' => ['positive'],
        ]);

        self::assertSame(
            ['LOT-NEW', 'LOT-OLD'],
            array_column($db->rawQuery('SELECT lot_no FROM qc_covid19 ORDER BY qc_id'), 'lot_no'),
            'only the posted QC record is changed'
        );
        self::assertSame(
            [['qc_id' => 1, 'test_label' => 'New'], ['qc_id' => 2, 'test_label' => 'Old']],
            $db->rawQuery('SELECT qc_id, test_label FROM qc_covid19_tests ORDER BY qc_id, qc_test_id')
        );
    }
}
