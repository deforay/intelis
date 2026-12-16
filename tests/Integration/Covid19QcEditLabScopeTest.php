<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The COVID-19 QC edit page (covid-19/results/edit-covid-19-qc-data.php)
 * opens a cloud-LIS operator's own lab's QC record only. Another lab's record
 * is refused before the page draws, so none of it is printed.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19QcEditLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_qc_edit_scope_test';

    private const LAB = 5;

    private const OTHER_LAB = 6;

    /** A user of a LIS install, which holds one lab */
    private const LIS = ['roleId' => 2, 'instance' => ['type' => 'vluser']];

    /** The id of the QC record with no lab */
    private const NO_LAB = 7;

    /**
     * Each lab's QC record id. Lab 5's record has lab 6's number and the
     * other way round, so a query on the wrong column is caught.
     */
    private const RECORD_OF = [self::LAB => 6, self::OTHER_LAB => 5, self::NO_LAB => 7];

    private const PAGE = '/covid-19/results/edit-covid-19-qc-data.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details', 'roles', 'user_details', 's_app_menu',
            'geographical_divisions', 'testing_labs', 'track_api_requests',
            'qc_covid19', 'qc_covid19_tests', 's_vlsm_instance', 'r_covid19_qc_testkits', 'r_covid19_results',
        ], ['modules' => ['covid19' => true]]);
        // The page draws the full layout, whose footer reads the shared scripts
        if (!is_dir(WEB_ROOT . '/assets')) {
            mkdir(WEB_ROOT . '/assets', 0777, true);
        }
        if (!file_exists(WEB_ROOT . '/assets/js')) {
            symlink(ROOT_PATH . '/public/assets/js', WEB_ROOT . '/assets/js');
        }
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            $db->insert('testing_labs', ['test_type' => 'covid19', 'facility_id' => $lab]);
        }
        // A record the QC save stored with no lab: lab_id 0
        foreach ([self::LAB, self::OTHER_LAB, self::NO_LAB] as $lab) {
            $db->insert('qc_covid19', [
                'qc_id' => self::RECORD_OF[$lab], 'unique_id' => "qc-$lab",
                'qc_code' => "QC-CODE-$lab", 'qc_code_key' => $lab,
                'testkit' => 1, 'lot_no' => 'L1', 'expiry_date' => '2030-01-01',
                'lab_id' => $lab === self::NO_LAB ? 0 : $lab,
                'testing_point' => "Point of lab $lab", 'tested_by' => 'a-user',
                'qc_tested_datetime' => '2026-01-01 10:00:00',
            ]);
        }
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('qc_covid19_tests', [
                'qc_id' => self::RECORD_OF[$lab], 'test_label' => "Row of lab $lab", 'test_result' => 'Result',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array{status: int, body: string} */
    private static function open(int $lab, array $session): array
    {
        return self::openId(self::RECORD_OF[$lab], $session);
    }

    /** @return array{status: int, body: string} */
    private static function openId(int $qcId, array $session): array
    {
        return LegacyAppHarness::runPageInProcess(
            self::PAGE,
            [],
            $session + ['userId' => 'a-user', 'userName' => 'User', 'facilityMap' => ''],
            ['id' => base64_encode((string) $qcId)]
        );
    }

    public function testAnotherLabsQcRecordIsRefusedAndNotPrinted(): void
    {
        $session = ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB];
        $answer = self::open(self::OTHER_LAB, $session);

        // Answered as a record that does not exist, so its existence is not told
        self::assertSame(404, $answer['status'], $answer['body']);
        self::assertSame(self::openId(404040, $session)['body'], $answer['body']);
        self::assertStringNotContainsString('QC-CODE-' . self::OTHER_LAB, $answer['body']);
        self::assertStringNotContainsString('Point of lab', $answer['body']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function anyone(): array
    {
        $cloudLab = ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB];
        return ['a cloud-LIS operator' => [$cloudLab], 'a cloud-LIS admin' => [['roleId' => 1] + $cloudLab]];
    }

    /** The QC record's test rows are read only after the record passed both checks. */
    public function testTheTestRowsAreReadOnlyAfterTheChecks(): void
    {
        $page = (string) file_get_contents(APPLICATION_PATH . self::PAGE);
        $read = strpos($page, 'FROM qc_covid19_tests');
        $refused = strpos($page, "_translate('This QC record was not found'), 404");
        self::assertIsInt($read, 'the page reads its test rows');
        self::assertIsInt($refused, 'the page refuses a record it did not find');
        self::assertGreaterThan($refused, $read);
        self::assertSame(1, substr_count($page, 'qc_covid19_tests'));
    }

    /**
     * The lab is part of the record's query, so another lab's record is never read.
     * A page that read it and then refused it answers the same 404.
     */
    public function testTheRecordQueryCarriesTheLab(): void
    {
        $page = (string) file_get_contents(APPLICATION_PATH . self::PAGE);
        self::assertSame(1, substr_count($page, 'FROM qc_covid19 WHERE'));
        self::assertStringContainsString('"SELECT * FROM qc_covid19 WHERE qc_id = ?$inLab LIMIT 1"', $page);
        self::assertStringContainsString(
            '$inLab = $labScoped ? ($ownLab > 0 ? " AND lab_id = $ownLab" : \' AND 1=0\') : \'\';',
            $page
        );
    }

    /** Test rows whose QC record is gone belong to no lab, so they are not shown. */
    #[DataProvider('anyone')]
    public function testTheTestRowsOfAMissingQcRecordAreNotShown(array $session): void
    {
        LegacyAppHarness::db()->insert('qc_covid19_tests', [
            'qc_id' => 99, 'test_label' => 'Orphan label', 'test_result' => 'Orphan result',
        ]);

        $answer = self::openId(99, $session);

        self::assertSame(404, $answer['status'], $answer['body']);
        self::assertStringNotContainsString('Orphan', $answer['body']);
    }

    public function testALisUserIsRefusedAnotherLabsQcRecord(): void
    {
        $answer = self::open(self::OTHER_LAB, self::LIS + ['labId' => self::LAB]);

        self::assertSame(404, $answer['status'], $answer['body']);
        self::assertStringNotContainsString('Point of lab', $answer['body']);
    }

    public function testAQcRecordWithNoLabIsRefused(): void
    {
        $answer = self::open(self::NO_LAB, ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB]);

        self::assertSame(404, $answer['status'], $answer['body']);
    }

    /** @return array<string, array{int}> the lab whose record is opened */
    public static function anyRecord(): array
    {
        return ["a lab's record" => [self::LAB], 'a record with no lab' => [self::NO_LAB]];
    }

    /** An operator with no lab works as no lab: no QC record is theirs. */
    #[DataProvider('anyRecord')]
    public function testAnOperatorWithNoLabIsRefused(int $lab): void
    {
        $answer = self::open($lab, ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => null]);

        self::assertSame(404, $answer['status'], $answer['body']);
    }

    /** @return array<string, array{array<string, mixed>, int}> session, the lab whose record is opened */
    public static function allowed(): array
    {
        $cloudLab = ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB];
        return [
            "cloud-LIS operator, own lab's record" => [$cloudLab, self::LAB],
            'cloud-LIS admin' => [['roleId' => 1] + $cloudLab, self::OTHER_LAB],
            'STS user who is not a lab' => [['accessType' => 'collection-site'] + $cloudLab, self::OTHER_LAB],
            "LIS user, own lab's record" => [self::LIS + ['labId' => self::LAB], self::LAB],
            'LIS user with no lab set' => [self::LIS, self::OTHER_LAB],
        ];
    }

    /** A record whose lab is no longer active still opens on that lab, with its point */
    public function testARecordOfALabNoLongerActiveOpensOnThatLab(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE facility_details SET status = 'inactive' WHERE facility_id = ?", [self::LAB]);
        $db->rawQuery('DELETE FROM testing_labs WHERE facility_id = ?', [self::LAB]);

        $answer = self::open(self::LAB, ['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => self::LAB]);

        self::assertSame(200, $answer['status'], $answer['body']);
        $chosen = "<option value='" . self::LAB . "' selected='selected'>Lab " . self::LAB . '</option>';
        self::assertStringContainsString($chosen, $answer['body']);
    }

    /** @param array<string, mixed> $session */
    #[DataProvider('allowed')]
    public function testTheLabCheckLetsOthersThrough(array $session, int $lab): void
    {
        $answer = self::open($lab, $session);

        // The page draws, with the record it opened and its lab chosen
        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString("Point of lab $lab", $answer['body']);
        $chosen = "<option value='$lab' selected='selected'>Lab $lab</option>";
        self::assertStringContainsString($chosen, $answer['body']);
        self::assertStringNotContainsString('was not found', $answer['body']);
        // Only the opened record's test rows
        $other = $lab === self::LAB ? self::OTHER_LAB : self::LAB;
        self::assertStringContainsString("Row of lab $lab", $answer['body']);
        self::assertStringNotContainsString("Row of lab $other", $answer['body']);
    }

    /**
     * The QC save stores the point through the input purifier, as the request forms
     * do. The edit page then sends it back as the plain text the options carry.
     */
    public function testTheQcSaveStoresThePointAsTheRequestFormsDo(): void
    {
        $qcId = self::RECORD_OF[self::LAB];
        LegacyAppHarness::runPageInProcess('/covid-19/results/save-covid-19-qc-data.php', [
            'qcDataId' => base64_encode((string) $qcId),
            'qcCode' => 'QC-CODE-' . self::LAB,
            'testKit' => base64_encode('1'),
            'lotNo' => 'L1',
            'expiryDate' => '2030-01-01',
            'labName' => (string) self::LAB,
            'testingPoint' => 'A & B',
            'testerName' => 'a-user',
            'receivedOn' => '2026-01-01 09:00',
            'testedOn' => '2026-01-01 10:00',
            'testLabel' => [],
        ], ['userId' => 'a-user', 'userName' => 'User', 'roleId' => 1, 'accessType' => 'testing-lab']);

        $saved = LegacyAppHarness::db()->rawQueryOne(
            'SELECT testing_point FROM qc_covid19 WHERE qc_id = ?',
            [$qcId]
        );
        self::assertSame('A &amp; B', $saved['testing_point']);

        $page = self::open(self::LAB, ['roleId' => 1, 'accessType' => 'testing-lab'])['body'];
        // The script escape writes "&" as \u0026, which the browser reads as "&"
        self::assertStringContainsString("var savedPoint = 'A \\u0026 B';", $page);
    }
}
