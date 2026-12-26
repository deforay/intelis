<?php

declare(strict_types=1);

namespace Tests\Support;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REJECTED;

/**
 * Each PDF the app prints, rendered from fixed data through its real page and
 * compared with a snapshot of what a reader sees: pages, words and their
 * positions, and images. A refactor of the PDF code, or a change of PDF
 * engine, must leave every snapshot unchanged unless the change is intended.
 *
 * See Tests\Support\PdfFingerprint for what is compared and how to update a
 * snapshot.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test that drives a page runs in its own process.
 *
 * Each case takes about a second, so the cases are dealt out to several test
 * classes in tests/Integration, one per kind of PDF. Parallel workers run a
 * file at a time, and one class holding every case was the slowest file in the
 * suite. A subclass lists its cases in pdfProvider(); the names are the
 * snapshot names, and a name no subclass lists is never checked.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them, and
 * without poppler's pdfinfo, pdftotext and pdfimages.
 */
abstract class PdfOutputTestCase extends TestCase
{
    private const DATABASE = 'intelis_pdf_output_test';

    private const LAB = 5;
    protected const CLINIC = 11;
    private const BATCH_ID = 3;
    private const MANIFEST_ID = 4;
    private const COVID19_NOT_PRINTED = 3;

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'track_qr_code_page',
        'roles', 'user_details', 'facility_details', 'geographical_divisions', 'instruments',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
        'specimen_manifests', 'r_recommended_corrective_actions',
        'form_eid', 'r_eid_sample_rejection_reasons', 'r_eid_sample_type', 'r_eid_results',
        'form_tb', 'tb_tests', 'facility_type', 'lab_report_signatories', 'r_tb_results',
        'r_tb_sample_rejection_reasons', 'r_tb_sample_type', 'r_tb_test_reasons',
        'form_cd4', 'r_cd4_sample_rejection_reasons', 'r_cd4_sample_types', 'r_cd4_test_reasons',
        'form_hepatitis', 'r_countries', 'r_hepatitis_test_reasons', 'r_hepatitis_sample_rejection_reasons',
        'r_hepatitis_sample_type',
        'r_test_types', 'form_generic', 'generic_test_results', 'r_generic_test_reasons', 'r_generic_sample_types',
        'r_generic_sample_rejection_reasons', 'r_generic_test_methods', 'r_generic_test_result_units',
        'generic_test_result_units_map', 'generic_test_methods_map',
        'form_covid19', 'covid19_tests', 'r_covid19_results', 'r_covid19_test_reasons',
        'r_covid19_sample_rejection_reasons', 'r_covid19_sample_type', 'covid19_positive_confirmation_manifest',
        's_app_menu', 'track_api_requests', 'privileges', 'resources', 'roles_privileges_map', 'user_facility_map',
    ];

    /** The one Custom Test type: a malaria test with a qualitative result. */
    private const CUSTOM_TEST_RESULTS_CONFIG = [
        'result_type' => ['1' => 'qualitative'],
        'sub_test_name' => ['1' => 'Malaria'],
        'methods' => ['1' => ['RDT']],
        'qualitative' => [
            'expectedResult' => ['1' => ['1' => 'Positive', '2' => 'Negative']],
            'resultCode' => ['1' => ['1' => 'POS', '2' => 'NEG']],
            'sortOrder' => ['1' => ['1' => '1', '2' => '2']],
        ],
    ];

    /** The key a lab encrypts patient details with, 32 bytes for libsodium. */
    private const KEY = 'pdf-output-test-key-32-bytes-ok!';

    /**
     * Three TB samples: the result, the Xpert result id in r_tb_results, and the
     * result of the one test row. The third has its patient details encrypted,
     * and every form must print them decrypted.
     */
    private const TB_SAMPLES = [
        ['TB-TEST-0001', 'TBP-0001', 'Amina', 'Kamara', 'positive', '7', 'MTB detected', false],
        ['TB-TEST-0002', 'TBP-0002', 'Jean', 'Mukendi', 'negative', '6', 'MTB not detected', false],
        ['TB-TEST-0003', 'TBP-0003', 'Grace', 'Okafor', 'negative', '6', 'MTB not detected', true],
    ];

    /** Two EID samples: a positive and a negative result. */
    private const EID_SAMPLES = [
        ['EID-TEST-0001', 'INF-0001', 'Baby', 'Kamara', 'male', 'Positive'],
        ['EID-TEST-0002', 'INF-0002', 'Infant', 'Mukendi', 'female', 'Negative'],
    ];

    /**
     * The result form each country prints, by its vl_form setting, per module.
     * A third value is the form a lab picks with its report_format setting.
     */
    private const RESULT_FORMS = [
        'vl-result-south-sudan' => ['vl', SOUTH_SUDAN],
        'vl-result-sierra-leone' => ['vl', SIERRA_LEONE],
        'vl-result-drc' => ['vl', DRC],
        'vl-result-cameroon' => ['vl', CAMEROON],
        'vl-result-png' => ['vl', PNG],
        'vl-result-rwanda' => ['vl', RWANDA],
        'vl-result-burkina-faso' => ['vl', BURKINA_FASO],
        'vl-result-cameroon-cresar' => ['vl', CAMEROON, 'pdf/result-pdf-cameroon-cresar.php'],
        'eid-result-south-sudan' => ['eid', SOUTH_SUDAN],
        'eid-result-sierra-leone' => ['eid', SIERRA_LEONE],
        'eid-result-drc' => ['eid', DRC],
        'eid-result-cameroon' => ['eid', CAMEROON],
        'eid-result-rwanda' => ['eid', RWANDA],
        'eid-result-burkina-faso' => ['eid', BURKINA_FASO],
        'tb-result-south-sudan' => ['tb', SOUTH_SUDAN],
        'tb-result-sierra-leone' => ['tb', SIERRA_LEONE],
        'tb-result-rwanda' => ['tb', RWANDA],
        'tb-result-burkina-faso' => ['tb', BURKINA_FASO],
        'cd4-result-rwanda' => ['cd4', RWANDA],
        'hepatitis-result-rwanda' => ['hepatitis', RWANDA],
        'generic-tests-result' => ['generic-tests', RWANDA],
        'covid-19-result-south-sudan' => ['covid-19', SOUTH_SUDAN],
        'covid-19-result-drc-1' => ['covid-19', DRC, 'pdf/result-pdf-drc-1.php'],
        'covid-19-result-cameroon' => ['covid-19', CAMEROON],
        'covid-19-result-rwanda' => ['covid-19', RWANDA],
        'covid-19-result-drc' => ['covid-19', DRC],
        'covid-19-result-drc-3' => ['covid-19', DRC, 'pdf/result-pdf-drc-3.php'],
        'covid-19-result-drc-4' => ['covid-19', DRC, 'pdf/result-pdf-drc-4.php'],
        'covid-19-result-drc-5' => ['covid-19', DRC, 'pdf/result-pdf-drc-5.php'],
        'covid-19-result-drc-6' => ['covid-19', DRC, 'pdf/result-pdf-drc-6.php'],
        'covid-19-result-drc-7' => ['covid-19', DRC, 'pdf/result-pdf-drc-7.php'],
        'covid-19-result-drc-8' => ['covid-19', DRC, 'pdf/result-pdf-drc-8.php'],
        // A format that no longer exists: the lab gets the default
        'covid-19-result-removed-format' => ['covid-19', SOUTH_SUDAN, 'pdf/result-pdf-ssudan-default.php'],
    ];

    /**
     * The manifest each module prints: its id, the print script, the sample
     * table and its key, the samples on it, and the text each sample must print.
     * A referral manifest is printed by its code, and lists the samples a lab
     * sent to another lab. Not every form prints patient names, so the
     * encrypted TB sample is found by its decrypted patient ID. A referral
     * manifest names the lab the samples go to.
     */
    private const MANIFESTS = [
        'vl-manifest' => [4, 'manifests/generate-vl.php', null, null, [],
            ['R-VL-TEST-0001', 'R-VL-TEST-0002', 'R-VL-TEST-0003']],
        'eid-manifest' => [5, 'manifests/generate-eid.php', 'form_eid', 'eid_id', [1, 2],
            ['R-EID-TEST-0001', 'R-EID-TEST-0002']],
        'tb-manifest' => [6, 'manifests/generate-tb.php', 'form_tb', 'tb_id', [1, 2, 3],
            ['R-TB-TEST-0001', 'R-TB-TEST-0002', 'R-TB-TEST-0003', 'TBP-0003']],
        'cd4-manifest' => [7, 'manifests/generate-cd4.php', 'form_cd4', 'cd4_id', [1, 2],
            ['R-CD4-TEST-0001', 'R-CD4-TEST-0002']],
        'hepatitis-manifest' => [8, 'manifests/generate-hepatitis.php', 'form_hepatitis',
            'hepatitis_id', [1, 2, 3], ['R-HEP-TEST-0001', 'R-HEP-TEST-0002', 'R-HEP-TEST-0003']],
        'generic-tests-manifest' => [9, 'manifests/generate-generic.php', 'form_generic',
            'sample_id', [1, 2], ['R-GEN-TEST-0001', 'R-GEN-TEST-0002']],
        'covid-19-manifest' => [10, 'manifests/generate-covid19.php', 'form_covid19',
            'covid19_id', [1, 2], ['R-COV-TEST-0001', 'R-COV-TEST-0002']],
        'tb-referral-manifest' => [11, 'tb/results/pdf/generate-generic-manifest.php', 'form_tb', 'tb_id', [1, 2, 3],
            ['R-TB-TEST-0001', 'R-TB-TEST-0002', 'R-TB-TEST-0003', 'TBP-0003', 'MTB detected',
                'Reference Lab']],
        'generic-tests-referral-manifest' => [12, 'generic-tests/results/pdf/generate-generic-manifest.php',
            'form_generic', 'sample_id', [1, 2], ['R-GEN-TEST-0001', 'R-GEN-TEST-0002', 'Reference Lab']],
    ];

    /** The lab a referral manifest sends samples to. */
    private const REFERENCE_LAB = 6;

    /** Three VL samples: a numeric result, a target-not-detected result and no result yet. */
    private const SAMPLES = [
        ['VL-TEST-0001', 'PT-0001', 'Amina', 'Kamara', '1250', 'LAB-0001'],
        ['VL-TEST-0002', 'PT-0002', 'Jean', 'Mukendi', 'Target Not Detected', 'LAB-0002'],
        ['VL-TEST-0003', 'PT-0003', 'Grace', 'Okafor', null, null],
    ];

    /**
     * This class's cases, keyed by description, each holding a snapshot name.
     *
     * @return array<string, array{string}>
     */
    abstract public static function pdfProvider(): array;

    #[RunInSeparateProcess]
    #[DataProvider('pdfProvider')]
    public function testPdfMatchesItsSnapshot(string $name): void
    {
        $this->boot();

        $pdf = match ($name) {
            'vl-batch-worksheet' => $this->body($this->get(
                '/batch/generate-batch-pdf.php',
                ['type' => 'vl', 'id' => MiscUtility::sqid(self::BATCH_ID)]
            )),
            'vl-batch-worksheet-compact' => $this->body($this->get(
                '/batch/generate-compact-batch-pdf.php',
                ['type' => 'vl', 'id' => MiscUtility::sqid(self::BATCH_ID)]
            )),
            default => isset(self::MANIFESTS[$name])
                ? $this->manifestPdf($name)
                : $this->resultPdf(...self::RESULT_FORMS[$name]),
        };

        self::assertStringStartsWith('%PDF-', $pdf);
        PdfFingerprint::assertMatchesSnapshot($name, $pdf);
    }

    protected function boot(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!PdfFingerprint::available()) {
            self::markTestSkipped('Install poppler (pdfinfo, pdftotext, pdfimages) to compare PDFs.');
        }
        $poppler = PdfFingerprint::popplerVersion();
        if (version_compare($poppler, PdfFingerprint::OLDEST_POPPLER, '<')) {
            self::markTestSkipped(
                "poppler {$poppler} is older than " . PdfFingerprint::OLDEST_POPPLER
                    . ', the oldest version the PDF snapshots match. CI compares the PDFs.'
            );
        }

        // Every print date that goes through Carbon. Raw date() calls are masked.
        Carbon::setTestNow('2026-10-01 12:00:00');

        // A logo and a signature, so the result PDFs print the images a lab sees.
        // The app defines UPLOAD_PATH in its bootstrap; the test bootstrap does not.
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', WEB_ROOT . '/uploads');
        }
        $image = ROOT_PATH . '/public/assets/img/approved.png';
        foreach (['logo/test-logo.png', 'users-signature/test-signature.png'] as $file) {
            MiscUtility::makeDirectory(dirname(UPLOAD_PATH . '/' . $file));
            copy($image, UPLOAD_PATH . '/' . $file);
        }

        // Result PDFs print a QR code that links to the STS, encrypted with tryCrypt
        $db = LegacyAppHarness::boot(
            TestRun::database(self::DATABASE),
            self::TABLES,
            ['remoteURL' => 'https://sts.example.org', 'tryCrypt' => 'pdf-output-test-key', 'instance-name' => '']
        );
        // The app's bootstrap defines this from the same config
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ContainerRegistry::get('applicationConfig'));
        }
        LegacyAppHarness::addMigrationColumns('5.7.80', ['specimen_manifests']);
        LegacyAppHarness::seedDefaults('global_config');
        $config = ['logo' => 'test-logo.png', 'header' => 'Test Lab', 'vl_form' => '0', 'key' => self::KEY];
        foreach ($config as $name => $value) {
            $db->rawQuery('UPDATE global_config SET value = ? WHERE name = ?', [$value, $name]);
        }
        $statuses = [ACCEPTED => 'Accepted', RECEIVED_AT_CLINIC => 'Received at Clinic', REJECTED => 'Rejected'];
        foreach ($statuses as $id => $status) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $status, 'status' => 'active']);
        }
        $db->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Central Lab', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Hillside Clinic', 'facility_type' => 1,
            'facility_district' => 'Riverside District', 'status' => 'active',
        ]);
        // Some forms find the user through their role
        $db->insert('roles', ['role_id' => 1, 'role_name' => 'Admin', 'role_code' => 'AD', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => '1', 'user_name' => 'Test User', 'login_id' => 'test', 'status' => 'active', 'role_id' => 1,
            'user_signature' => 'test-signature.png',
        ]);
        $db->insert('batch_details', [
            'batch_id' => self::BATCH_ID, 'machine' => '1', 'batch_code' => 'BATCH-TEST-0003',
            'test_type' => 'vl', 'position_type' => 'numeric', 'created_by' => '1',
            'label_order' => json_encode(['s_1', 's_2', 's_3', 'no_of_in_house_controls_1']),
            'request_created_datetime' => '2026-09-30 09:00:00',
        ]);
        $db->insert('specimen_manifests', [
            'manifest_id' => self::MANIFEST_ID, 'manifest_code' => 'MANIFEST-TEST-0004',
            'manifest_status' => 'pending', 'manifest_type' => 'collection', 'module' => 'vl',
            'lab_id' => self::LAB, 'added_by' => '1',
        ]);
        foreach (self::SAMPLES as $index => [$code, $patient, $first, $last, $result, $labCode]) {
            $db->insert('form_vl', [
                'vl_sample_id' => $index + 1, 'unique_id' => 'pdf-output-' . ($index + 1),
                'sample_code' => $code, 'remote_sample_code' => 'R-' . $code, 'lab_assigned_code' => $labCode,
                'patient_art_no' => $patient, 'patient_first_name' => $first, 'patient_last_name' => $last,
                'patient_gender' => $index % 2 === 0 ? 'female' : 'male', 'patient_dob' => '1990-05-1' . $index,
                'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result' => $result,
                'result_status' => $result === null ? RECEIVED_AT_CLINIC : ACCEPTED,
                'sample_batch_id' => self::BATCH_ID,
                'sample_package_id' => self::MANIFEST_ID, 'sample_package_code' => 'MANIFEST-TEST-0004',
                'sample_collection_date' => '2026-09-2' . $index . ' 10:00:00',
                'sample_tested_datetime' => $result === null ? null : '2026-09-30 11:00:00',
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'tested_by' => $result === null ? null : '1',
                'result_reviewed_by' => $result === null ? null : '1',
                'result_reviewed_datetime' => $result === null ? null : '2026-09-30 14:00:00',
                'result_approved_by' => $result === null ? null : '1',
                'result_approved_datetime' => $result === null ? null : '2026-09-30 15:00:00',
            ]);
        }

        // A result of 0 with no stored log value. log10(0) is -INF, which the forms
        // must not print. Not in the batch or the manifest.
        $db->insert('form_vl', [
            'vl_sample_id' => 4, 'unique_id' => 'pdf-output-4', 'sample_code' => 'VL-TEST-0004',
            'remote_sample_code' => 'R-VL-TEST-0004', 'patient_art_no' => 'PT-0004',
            'patient_first_name' => 'Esther', 'patient_last_name' => 'Banda', 'patient_gender' => 'female',
            'patient_dob' => '1985-03-03', 'facility_id' => self::CLINIC, 'lab_id' => self::LAB,
            'result' => '0', 'result_value_log' => null, 'result_status' => ACCEPTED,
            'sample_collection_date' => '2026-09-23 10:00:00',
            'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
            'sample_tested_datetime' => '2026-09-30 11:00:00', 'tested_by' => '1',
            'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
            'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ]);

        // A rejected sample, with no result. Every form prints it, and its
        // reason. The "<" must print as text, not open a tag.
        $db->insert('r_vl_sample_rejection_reasons', [
            'rejection_reason_id' => 1, 'rejection_reason_name' => 'Volume <1ml',
            'rejection_type' => 'general', 'rejection_reason_status' => 'active', 'rejection_reason_code' => 'HAEM',
        ]);
        $db->insert('form_vl', [
            'vl_sample_id' => 5, 'unique_id' => 'pdf-output-5', 'sample_code' => 'VL-TEST-0005',
            'remote_sample_code' => 'R-VL-TEST-0005', 'patient_art_no' => 'PT-0005',
            'patient_first_name' => 'Joseph', 'patient_last_name' => 'Phiri', 'patient_gender' => 'male',
            'patient_dob' => '1979-07-07', 'facility_id' => self::CLINIC, 'lab_id' => self::LAB,
            'result' => null, 'result_status' => REJECTED, 'is_sample_rejected' => 'yes',
            'reason_for_sample_rejection' => 1, 'rejection_on' => '2026-09-29',
            'sample_collection_date' => '2026-09-24 10:00:00',
            'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
            'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ]);

        foreach (self::EID_SAMPLES as $index => [$code, $child, $first, $last, $sex, $result]) {
            $db->insert('form_eid', [
                'eid_id' => $index + 1, 'unique_id' => 'pdf-output-eid-' . ($index + 1),
                'sample_code' => $code, 'remote_sample_code' => 'R-' . $code,
                'child_id' => $child, 'child_name' => $first, 'child_surname' => $last, 'child_gender' => $sex,
                'child_dob' => '2026-0' . ($index + 3) . '-15', 'mother_name' => 'Mother ' . $last,
                'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result' => $result,
                'result_status' => ACCEPTED,
                'sample_collection_date' => '2026-09-2' . $index . ' 10:00:00',
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'sample_tested_datetime' => '2026-09-30 11:00:00',
                'tested_by' => '1', 'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
                'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
            ]);
        }

        foreach (self::TB_SAMPLES as $index => [$code, $patient, $first, $last, $result, $xpert, $test, $encrypted]) {
            $crypt = static fn(string $value): string
                => $encrypted ? CommonService::encrypt($value, self::KEY) : $value;
            $db->insert('form_tb', [
                'tb_id' => $index + 1, 'unique_id' => 'pdf-output-tb-' . ($index + 1),
                'sample_code' => $code, 'remote_sample_code' => 'R-' . $code,
                'is_encrypted' => $encrypted ? 'yes' : 'no', 'patient_id' => $crypt($patient),
                'patient_name' => $crypt($first), 'patient_surname' => $crypt($last),
                'patient_gender' => $index % 2 === 0 ? 'female' : 'male', 'patient_dob' => '1990-05-1' . $index,
                'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result' => $result,
                'xpert_mtb_result' => $xpert, 'result_status' => ACCEPTED,
                'patient_type' => $index === 0 ? '["new"]' : null,
                'tests_requested' => $index === 0 ? '["xpert"]' : null,
                'sample_collection_date' => '2026-09-2' . $index . ' 10:00:00',
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'sample_tested_datetime' => '2026-09-30 11:00:00',
                'tested_by' => '1', 'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
                'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
            ]);
            $db->insert('tb_tests', [
                'tb_id' => $index + 1, 'lab_id' => self::LAB, 'test_type' => 'xpert', 'test_result' => $test,
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'sample_tested_datetime' => '2026-09-30 11:00:00', 'tested_by' => '1',
                'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
                'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
            ]);
        }
        LegacyAppHarness::seedDefaults('r_tb_results');
        $this->seedCd4AndHepatitis();
        $this->seedCustomTests();
        $this->seedCovid19();
        $this->seedManifests();

        // A file cache shared by every test process holds global config for an hour
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        // SystemService sets APP_TIMEZONE on every app request
        LegacyAppHarness::withSession([
            'labId' => self::LAB, 'instance' => ['type' => 'vluser'], 'APP_TIMEZONE' => date_default_timezone_get(),
        ]);
    }

    /**
     * The result print merges a PDF per sample and answers with a download token
     * for the merged file. Prints every sample with a result or a rejection:
     * VL 1, 2, 4 and 5, TB and Hepatitis 1 to 3, and 1 and 2 of every other module.
     */
    /** @param array<string, string> $post more fields to post, such as source=print */
    private function resultPdf(string $module, int $form, ?string $reportFormat = null, array $post = []): string
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
        if ($reportFormat !== null) {
            $db->rawQuery('UPDATE facility_details SET report_format = ? WHERE facility_id = ?', [
                json_encode([str_replace('-', '', $module) => $reportFormat]), self::LAB,
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        // Sample ids, then the text each sample must print. Not every TB form
        // prints the sample code, so TB samples are found by patient ID. For the
        // encrypted sample that and the name are the decrypted values. The VL
        // CRESAR report format prints no sample code either, so its samples are
        // found by ART number.
        $samples = match ($module) {
            'vl' => ['1,2,4,5', $reportFormat === null
                ? ['VL-TEST-0001', 'VL-TEST-0002', 'VL-TEST-0004', 'VL-TEST-0005', 'Volume <1ml']
                : ['PT-0001', 'PT-0002', 'PT-0004', 'PT-0005', 'Volume <1ml', 'Amina Kamara']],
            'eid' => ['1,2', ['EID-TEST-0001', 'EID-TEST-0002']],
            'tb' => ['1,2,3', ['TBP-0001', 'TBP-0002', 'TBP-0003', 'Okafor']],
            'cd4' => ['1,2', ['CD4-TEST-0001', 'CD4-TEST-0002']],
            // The last id in each list exists only when lisStampOfSampleWithoutResult() adds it.
            'hepatitis' => ['1,2,3,4', ['HEP-TEST-0001', 'HEP-TEST-0002', 'HEP-TEST-0003', 'HBV VL RESULTS : 310',
                'TEST REQUESTED : HBV', 'Riverside District']],
            'generic-tests' => ['1,2,3', ['GEN-TEST-0001', 'GEN-TEST-0002']],
            'covid-19' => ['1,2', ['Kamara', 'Mukendi']],
        };
        $page = "/$module/results/generate-result-pdf.php";
        $request = LegacyAppHarness::withPost(['id' => $samples[0]] + $post, $page);
        $token = trim($this->body($request));
        $path = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($path, "The result print answered with '$token' ($reason)");
        $pdf = (string) file_get_contents($path);
        unlink($path);

        // A snapshot taken while a form drops a sample would accept the drop
        $text = PdfFingerprint::plainText($pdf);
        foreach ($samples[1] as $code) {
            self::assertStringContainsString($code, $text, "The $module result print left out '$code'");
        }
        if ($module === 'covid-19') {
            $stamps = $db->rawQueryOne(
                'SELECT result_printed_datetime, result_printed_on_lis_datetime, result_printed_on_sts_datetime
                   FROM form_covid19 WHERE covid19_id = ?',
                [self::COVID19_NOT_PRINTED]
            );
            self::assertSame(
                [null, null, null],
                array_values($stamps),
                'a sample the print left out is not stamped as printed'
            );
        }
        return $pdf;
    }

    /** Two CD4 samples, and three Hepatitis samples: an HCV, an HBV and a sample with both. */
    private function seedCd4AndHepatitis(): void
    {
        $db = LegacyAppHarness::db();
        $common = [
            'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result_status' => ACCEPTED,
            'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
            'sample_tested_datetime' => '2026-09-30 11:00:00', 'tested_by' => '1',
            'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
            'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ];
        foreach ([[1, 'Amina', 'Kamara', 'female', '350'], [2, 'Jean', 'Mukendi', 'male', '820']] as $sample) {
            [$id, $first, $last, $sex, $count] = $sample;
            $db->insert('form_cd4', $common + [
                'cd4_id' => $id, 'unique_id' => 'pdf-output-cd4-' . $id, 'sample_code' => 'CD4-TEST-000' . $id,
                'remote_sample_code' => 'R-CD4-TEST-000' . $id, 'patient_art_no' => 'CD4P-000' . $id,
                'patient_first_name' => $first, 'patient_last_name' => $last, 'patient_gender' => $sex,
                'patient_dob' => '1990-05-1' . $id, 'cd4_result' => $count,
                'sample_collection_date' => '2026-09-2' . $id . ' 10:00:00',
            ]);
        }
        $hepatitis = [
            [1, 'Grace', 'Okafor', 'female', ['hcv_vl_count' => '1500']],
            [2, 'Joseph', 'Phiri', 'male', ['hbv_vl_count' => '1500']],
            [3, 'Esther', 'Banda', 'female', ['hcv_vl_count' => '2400', 'hbv_vl_count' => '310']],
        ];
        foreach ($hepatitis as [$id, $first, $last, $sex, $counts]) {
            $db->insert('form_hepatitis', $common + $counts + [
                'hepatitis_id' => $id, 'unique_id' => 'pdf-output-hep-' . $id, 'sample_code' => 'HEP-TEST-000' . $id,
                'remote_sample_code' => 'R-HEP-TEST-000' . $id, 'patient_id' => 'HEPP-000' . $id,
                'patient_name' => $first, 'patient_surname' => $last, 'patient_gender' => $sex,
                'patient_dob' => '1985-03-0' . $id,
                'hepatitis_test_type' => isset($counts['hcv_vl_count']) ? 'HCV' : 'hbv',
                'sample_collection_date' => '2026-09-2' . $id . ' 10:00:00',
            ]);
        }
    }

    /**
     * Two Custom Tests samples of one test type. The first has one test, the
     * second has two, which prints the layout with a card per test. Its first test
     * is Positive and its final result Negative, so the two can be told apart.
     */
    private function seedCustomTests(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('r_test_types', [
            'test_type_id' => 1, 'test_standard_name' => 'Malaria', 'test_generic_name' => 'Malaria',
            'test_short_code' => 'MAL', 'test_status' => 'active', 'test_form_config' => '{}',
            'test_results_config' => json_encode(self::CUSTOM_TEST_RESULTS_CONFIG),
        ]);
        $tested = [
            'lab_id' => self::LAB, 'facility_id' => self::CLINIC, 'test_name' => 'Malaria', 'tested_by' => '1',
            'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
            'sample_tested_datetime' => '2026-09-30 11:00:00',
            'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
            'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ];
        $samples = [
            [1, 'Amina', 'Kamara', 'female', ['Positive']],
            [2, 'Jean', 'Mukendi', 'male', ['Positive', 'Negative']],
        ];
        foreach ($samples as [$id, $first, $last, $sex, $results]) {
            $db->insert('form_generic', [
                'sample_id' => $id, 'unique_id' => 'pdf-output-gen-' . $id, 'test_type' => 1,
                'sample_code' => 'GEN-TEST-000' . $id, 'remote_sample_code' => 'R-GEN-TEST-000' . $id,
                'patient_id' => 'GENP-000' . $id, 'patient_first_name' => $first, 'patient_last_name' => $last,
                'patient_gender' => $sex, 'patient_dob' => '1992-07-0' . $id,
                'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result_status' => ACCEPTED,
                'result' => end($results), 'sample_collection_date' => '2026-09-2' . $id . ' 10:00:00',
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'sample_tested_datetime' => '2026-09-30 11:00:00', 'tested_by' => '1',
                'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
                'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
            ]);
            foreach ($results as $result) {
                $db->insert('generic_test_results', $tested + [
                    'generic_id' => $id, 'result' => $result, 'final_result' => $result,
                ]);
            }
        }
    }

    /**
     * Prints Custom Tests samples 1 and 2 after changing the test type's result
     * config and the samples, and returns the text of each page: sample 1, then 2.
     *
     * @param array<string, mixed> $resultsConfig merged over the test's result config
     * @param array<int, array<string, mixed>> $sampleChanges form_generic columns, by sample id
     * @param array<int, string|array<string, mixed>> $testResult what every test row of a sample gets, by
     *     sample id: one result for both result columns, or the columns to change
     * @param list<array{0: int, 1: array<string, mixed>}> $addedTests as in customTestsTablePages()
     * @return list<string>
     */
    protected function customTestsPageTexts(
        array $resultsConfig,
        array $sampleChanges = [],
        array $testResult = [],
        array $addedTests = []
    ): array {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE r_test_types SET test_results_config = ? WHERE test_type_id = 1', [
            json_encode(array_replace_recursive(self::CUSTOM_TEST_RESULTS_CONFIG, $resultsConfig)),
        ]);
        foreach ($sampleChanges as $id => $columns) {
            $db->whereEq('sample_id', $id);
            $db->update('form_generic', $columns);
        }
        foreach ($testResult as $id => $result) {
            $db->whereEq('generic_id', $id);
            $db->update(
                'generic_test_results',
                is_array($result) ? $result : ['result' => $result, 'final_result' => $result]
            );
        }
        $this->addCustomTests($addedTests);
        $text = PdfFingerprint::plainText($this->resultPdf('generic-tests', RWANDA));
        return array_values(array_filter(explode("\f", $text), static fn(string $page): bool => trim($page) !== ''));
    }

    /**
     * Prints Custom Tests samples 1 and 2 with the results table on (the
     * generic_tests_table_in_results_pdf setting), each sample with one test:
     * sample 1 "Malaria RDT", sample 2 "Malaria PCR". Only the table prints a
     * test's name. Returns the text of each page.
     *
     * @param array<string, mixed> $resultsConfig merged over the test's result config
     * @param array<int, array<string, mixed>> $sampleChanges form_generic columns, by sample id
     * @param array<int, array<string, mixed>> $testChanges generic_test_results columns, by sample id
     * @param list<array{0: int, 1: array<string, mixed>}> $addedTests more test rows: a sample id and
     *     the columns that differ from that sample's test row, added after the changes above
     * @param array<string, list<array<string, mixed>>> $addedRows rows to add first, by table
     * @return list<string>
     */
    protected function customTestsTablePages(
        array $resultsConfig = [],
        array $sampleChanges = [],
        array $testChanges = [],
        array $addedTests = [],
        array $addedRows = []
    ): array {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE r_test_types SET test_results_config = ? WHERE test_type_id = 1', [
            json_encode(array_replace_recursive(self::CUSTOM_TEST_RESULTS_CONFIG, $resultsConfig)),
        ]);
        $db->rawQuery("DELETE FROM global_config WHERE name = 'generic_tests_table_in_results_pdf'");
        $db->insert('global_config', ['name' => 'generic_tests_table_in_results_pdf', 'value' => 'yes']);
        foreach ($addedRows as $table => $rows) {
            foreach ($rows as $row) {
                $db->insert($table, $row);
            }
        }
        // Sample 2 keeps only its Negative test, so it prints as one test, in the table.
        $db->rawQuery("DELETE FROM generic_test_results WHERE generic_id = 2 AND result = 'Positive'");
        $db->rawQuery("UPDATE form_generic SET result = 'Negative' WHERE sample_id = 2");
        $db->rawQuery("UPDATE generic_test_results SET test_name = 'Malaria RDT' WHERE generic_id = 1");
        $db->rawQuery("UPDATE generic_test_results SET test_name = 'Malaria PCR' WHERE generic_id = 2");
        foreach (['form_generic' => $sampleChanges, 'generic_test_results' => $testChanges] as $table => $changes) {
            foreach ($changes as $id => $columns) {
                $db->whereEq($table === 'form_generic' ? 'sample_id' : 'generic_id', $id);
                $db->update($table, $columns);
            }
        }
        $this->addCustomTests($addedTests);
        $text = PdfFingerprint::plainText($this->resultPdf('generic-tests', RWANDA));
        return array_values(array_filter(explode("\f", $text), static fn(string $page): bool => trim($page) !== ''));
    }

    /**
     * Adds test rows, each a copy of its sample's first one with some columns changed.
     *
     * @param list<array{0: int, 1: array<string, mixed>}> $addedTests a sample id and those columns
     */
    private function addCustomTests(array $addedTests): void
    {
        $db = LegacyAppHarness::db();
        foreach ($addedTests as [$id, $columns]) {
            $row = $db->rawQueryOne('SELECT * FROM generic_test_results WHERE generic_id = ? LIMIT 1', [$id]);
            unset($row['test_id']);
            $db->insert('generic_test_results', $columns + $row);
        }
    }

    /**
     * Adds a copy of sample 1 that has no result yet and a dispatch date, prints
     * the module's result PDF on a LIS as the Print button does (source=print),
     * and returns the new sample's print and dispatch dates.
     *
     * @param array<string, mixed> $noResult the columns that make the copy resultless
     * @return array<string, mixed>
     */
    protected function lisStampOfSampleWithoutResult(
        string $module,
        string $table,
        string $idColumn,
        int $newId,
        array $noResult
    ): array {
        $this->boot();
        $_SESSION['instance']['type'] = 'vluser';
        $_SESSION['userName'] = 'Test User';
        $db = LegacyAppHarness::db();
        $db->rawQuery("CREATE TEMPORARY TABLE pdf_copy AS SELECT * FROM $table WHERE $idColumn = 1");
        $patient = "COPY-PATIENT-$newId";
        $db->rawQuery("UPDATE pdf_copy SET $idColumn = ?, unique_id = ?, sample_code = ?, remote_sample_code = NULL,
            patient_id = ?", [
            $newId, "pdf-output-copy-$newId", "COPY-000$newId", $patient,
        ]);
        $db->update('pdf_copy', $noResult + [
            'result_status' => 6, 'result_printed_on_lis_datetime' => null, 'result_printed_datetime' => null,
            'result_dispatched_datetime' => '2026-09-30 17:00:00',
        ]);
        $db->rawQuery("INSERT INTO $table SELECT * FROM pdf_copy");
        // Sample 1 has a result and is printed in the same request: the control.
        $control = $db->rawQueryOne("SELECT sample_code FROM $table WHERE $idColumn = 1")['sample_code'];
        $pdf = $this->resultPdf($module, RWANDA, null, ['source' => 'print']);
        $stamps = $db->rawQueryOne(
            "SELECT result_printed_on_lis_datetime, result_printed_datetime, result_dispatched_datetime
               FROM $table WHERE $idColumn = ?",
            [$newId]
        );
        // The print event names the sample.
        $events = static fn(string $who): int => (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result' AND action LIKE ?",
            ["% of sample $who%"]
        )['n'];
        $stamps['print_events'] = $events("COPY-000$newId");
        $stamps['control_print_events'] = $events($control);
        $stamps['in_pdf'] = str_contains(PdfFingerprint::plainText($pdf), "COPY-000$newId");
        return $stamps;
    }

    /**
     * Prints a module's result PDF on a LIS after marking one sample as printed
     * three times before, first on $firstPrint, and returns that sample's print
     * stamps afterwards. Older rows can hold MySQL's zero date there.
     *
     * @return array<string, mixed>
     */
    protected function lisReprintStamps(
        string $module,
        string $table,
        string $idColumn,
        int $id,
        string $firstPrint = '2026-09-30 16:00:00'
    ): array {
        $this->boot();
        $_SESSION['instance']['type'] = 'vluser';
        $db = LegacyAppHarness::db();
        // Strict mode refuses a zero date, so relax it for this one write.
        $mode = $db->rawQueryOne('SELECT @@SESSION.sql_mode AS m')['m'];
        $db->rawQuery("SET SESSION sql_mode = ''");
        $db->rawQuery(
            "UPDATE $table SET result_printed_on_lis_datetime = ?, form_attributes = ?, data_sync = 1
              WHERE $idColumn = ?",
            [$firstPrint, json_encode(['result_printed_lis_count' => 3]), $id]
        );
        $db->rawQuery('SET SESSION sql_mode = ?', [$mode]);
        $this->resultPdf($module, RWANDA);
        return $db->rawQueryOne(
            "SELECT result_printed_on_lis_datetime, data_sync,
                    JSON_EXTRACT(form_attributes, '$.result_printed_lis_count') AS lis_count
               FROM $table WHERE $idColumn = ?",
            [$id]
        );
    }

    /**
     * The STS twin of lisReprintStamps(): prints on an STS after marking one sample
     * as printed there three times before, first on $firstPrint, and returns that
     * sample's STS print date, last-modified date and STS print count afterwards.
     *
     * @return array<string, mixed>
     */
    protected function stsReprintStamps(
        string $module,
        string $table,
        string $idColumn,
        int $id,
        string $firstPrint = '2026-09-30 16:00:00'
    ): array {
        $this->boot();
        $_SESSION['instance']['type'] = 'remoteuser';
        $_SESSION['accessType'] = 'collection-site';
        $db = LegacyAppHarness::db();
        // Strict mode refuses a zero date, so relax it for this one write.
        $mode = $db->rawQueryOne('SELECT @@SESSION.sql_mode AS m')['m'];
        $db->rawQuery("SET SESSION sql_mode = ''");
        $db->rawQuery(
            "UPDATE $table SET result_printed_on_sts_datetime = ?, form_attributes = ?,
                    last_modified_datetime = '2026-09-30 15:00:00'
              WHERE $idColumn = ?",
            [$firstPrint, json_encode(['result_printed_sts_count' => 3]), $id]
        );
        $db->rawQuery('SET SESSION sql_mode = ?', [$mode]);
        $this->resultPdf($module, RWANDA);
        $row = $db->rawQueryOne(
            "SELECT result_printed_on_sts_datetime, last_modified_datetime,
                    JSON_EXTRACT(form_attributes, '$.result_printed_sts_count') AS sts_count
               FROM $table WHERE $idColumn = ?",
            [$id]
        );
        return [
            'result_printed_on_sts_datetime' => (string) $row['result_printed_on_sts_datetime'],
            'last_modified_datetime' => (string) $row['last_modified_datetime'],
            'sts_count' => (int) $row['sts_count'],
        ];
    }

    /**
     * Prints Custom Tests samples 1 and 2, after the same changes
     * customTestsPageTexts() takes, and returns the PDF.
     *
     * @param array<string, mixed> $resultsConfig
     * @param array<int, array<string, mixed>> $sampleChanges
     */
    protected function customTestsPdf(array $resultsConfig = [], array $sampleChanges = []): string
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->rawQuery('UPDATE r_test_types SET test_results_config = ? WHERE test_type_id = 1', [
            json_encode(array_replace_recursive(self::CUSTOM_TEST_RESULTS_CONFIG, $resultsConfig)),
        ]);
        foreach ($sampleChanges as $id => $columns) {
            $db->whereEq('sample_id', $id);
            $db->update('form_generic', $columns);
        }
        return $this->resultPdf('generic-tests', RWANDA);
    }

    /** Prints the Custom Tests samples, fails on the second page, and returns what the print threw. */
    protected function customTestsPrintError(): \Throwable
    {
        $this->resultReady('generic-tests');
        $container = ContainerRegistry::getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $interface = \App\Helpers\Pdf\PdfRenderer::class;
        $renderer = $container->get($interface);
        $container->set($interface, new class ($renderer) implements \App\Helpers\Pdf\PdfRenderer {
            private int $page = 0;

            public function __construct(private \App\Helpers\Pdf\PdfRenderer $renderer)
            {
            }

            public function render(\App\Helpers\Pdf\PrintDocument $document): string
            {
                if (++$this->page === 2) {
                    throw new \RuntimeException('The second page failed');
                }
                return $this->renderer->render($document);
            }
        });
        try {
            $this->resultPrint('generic-tests');
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('The Custom Tests print did not fail');
    }

    /**
     * Prints CD4 samples 1 and 2 on the Rwanda form and returns the PDF. The
     * renderer draws it, mPDF today, and the joiner joins its pages.
     *
     * @param array<string, string> $config global_config values to set first
     * @param ?string $labLogo an image to set as the testing lab's own logo
     * @param array<int, array<string, ?string>> $sampleChanges form_cd4 values to set, by cd4_id
     */
    protected function cd4Pdf(array $config = [], ?string $labLogo = null, array $sampleChanges = []): string
    {
        return $this->printedPdf('cd4', $config, $labLogo, $sampleChanges);
    }

    /**
     * Prints a module's test samples on the Rwanda form and returns the PDF.
     * Every page must be the renderer's own.
     *
     * @param 'cd4'|'hepatitis'|'tb'|'eid'|'vl'|'covid-19'|'generic-tests' $module
     * @param array<string, string> $config global_config values to set first
     * @param ?string $labLogo an image to set as the testing lab's own logo
     * @param array<int, array<string, ?string>> $sampleChanges form values to set, by sample id
     */
    protected function printedPdf(
        string $module,
        array $config = [],
        ?string $labLogo = null,
        array $sampleChanges = []
    ): string {
        $this->resultReady($module, $config, $sampleChanges);
        $db = LegacyAppHarness::db();
        if ($labLogo !== null) {
            $file = UPLOAD_PATH . '/facility-logo/' . self::LAB . '/lab-logo.png';
            MiscUtility::makeDirectory(dirname($file));
            copy($labLogo, $file);
            $db->rawQuery(
                'UPDATE facility_details SET facility_logo = ? WHERE facility_id = ?',
                ['lab-logo.png', self::LAB]
            );
        }
        try {
            $pdf = $this->resultPdf($module, RWANDA);
            $pages = PdfFingerprint::of($pdf)['pages'];
            self::assertGreaterThan(0, $pages, 'the print has pages');
            for ($page = 1; $page <= $pages; $page++) {
                self::assertStringContainsString(
                    'DejaVuSansCondensed',
                    self::pageFonts($pdf, $page),
                    "page $page is drawn by the renderer"
                );
            }
            return $pdf;
        } finally {
            if ($labLogo !== null) {
                unlink(UPLOAD_PATH . '/facility-logo/' . self::LAB . '/lab-logo.png');
            }
        }
    }

    /**
     * What a QR reader finds on each page, read at print resolution. No text
     * may touch a code: it can make a reader miss the code, or misread it.
     *
     * @return array<int, string> by page
     */
    protected static function qrCodes(string $pdf): array
    {
        if (trim((string) shell_exec('command -v zbarimg')) === '') {
            self::markTestSkipped('Install zbar (zbarimg) to read the QR codes.');
        }
        $file = tempnam(sys_get_temp_dir(), 'result-qr');
        file_put_contents($file, $pdf);
        $codes = [];
        try {
            for ($page = 1; $page <= PdfFingerprint::of($pdf)['pages']; $page++) {
                $render = "pdftoppm -f $page -l $page -r 300 -png ";
                shell_exec($render . escapeshellarg($file) . ' ' . escapeshellarg("$file-p"));
                $images = glob("$file-p*.png") ?: [];
                $read = shell_exec('zbarimg --raw --polygon -q -Sdisable -Sqrcode.enable '
                    . escapeshellarg((string) end($images)));
                array_map('unlink', $images);
                // The code's corners, then what it holds: "+1771,+1884 +1773,+2238 ...:https://..."
                [$corners, $codes[$page]] = array_pad(explode(':', trim((string) $read), 2), 2, '');
                self::assertSame([], self::wordsTouching($file, $page, $corners), "page $page: no text on the code");
            }
        } finally {
            unlink($file);
        }
        return $codes;
    }

    /**
     * The words that touch the area with these corners, in pixels at 300 dpi.
     *
     * @return list<string>
     */
    private static function wordsTouching(string $file, int $page, string $corners): array
    {
        preg_match_all('/\+?(-?\d+),\+?(-?\d+)/', $corners, $points);
        if ($points[0] === []) {
            return [];
        }
        $pt = static fn(string $pixels): float => (int) $pixels * 72 / 300;
        [$xs, $ys] = [array_map($pt, $points[1]), array_map($pt, $points[2])];
        $html = (string) shell_exec("pdftotext -bbox -f $page -l $page " . escapeshellarg($file) . ' -');
        $word = '/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">([^<]*)</';
        preg_match_all($word, $html, $words, PREG_SET_ORDER);
        self::assertNotSame([], $words, 'pdftotext reads the page');
        $touching = array_filter($words, static fn(array $w): bool => $w[1] < max($xs) && $w[3] > min($xs)
            && $w[2] < max($ys) && $w[4] > min($ys));
        return array_values(array_column($touching, 5));
    }

    /**
     * One page's text with every space and line break taken out. The watermark
     * is printed at an angle, and pdftotext reads its letters as words of
     * their own.
     */
    protected static function watermarkText(string $pdf, int $page): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pdf-page');
        file_put_contents($file, $pdf);
        $text = (string) shell_exec("pdftotext -raw -f $page -l $page " . escapeshellarg($file) . ' -');
        unlink($file);
        return (string) preg_replace('/\s+/', '', $text);
    }

    /** The text one page of the PDF prints, in reading order. */
    protected static function pageText(string $pdf, int $page): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pdf-page');
        file_put_contents($file, $pdf);
        $text = (string) shell_exec("pdftotext -layout -f $page -l $page " . escapeshellarg($file) . ' -');
        unlink($file);
        return $text;
    }

    /** The fonts one page of the PDF uses, as pdffonts lists them. mPDF pages embed DejaVu Sans Condensed. */
    protected static function pageFonts(string $pdf, int $page): string
    {
        $file = tempnam(sys_get_temp_dir(), 'pdf-fonts');
        file_put_contents($file, $pdf);
        $list = (string) shell_exec("pdffonts -f $page -l $page " . escapeshellarg($file));
        unlink($file);
        return $list;
    }

    /**
     * Prints CD4 samples 1 and 2 with mPDF failing, here because a file is where
     * its temporary folder should be, and returns what the print threw.
     */
    protected function cd4PrintThatFails(): \Throwable
    {
        $this->resultReady('cd4');
        try {
            $this->withMpdfFailing(fn (): string => $this->cd4Print());
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('The CD4 print did not fail');
    }

    /**
     * Prints CD4 samples 1 and 2 as the print button does, and returns what the
     * page answers: a download token. Nothing is checked, so a test may change
     * the samples or the container first and look at what was saved after.
     *
     * @param array<int, array<string, ?string>> $sampleChanges form_cd4 values to set, by cd4_id
     */
    protected function cd4Print(array $sampleChanges = [], string $source = 'print'): string
    {
        return $this->resultPrint('cd4', $sampleChanges, $source);
    }

    /**
     * Prints a module's test samples as the print button does, and returns what
     * the page answers: a download token. Nothing is checked, so a test may
     * change the samples or the container first and look at what was saved after.
     *
     * @param 'cd4'|'hepatitis'|'tb'|'eid'|'vl'|'covid-19'|'generic-tests' $module
     * @param array<int, array<string, ?string>> $sampleChanges form values to set, by sample id
     * @param ?string $ids the samples to ask for, instead of the module's test samples
     * @param array<string, string> $post more values to send
     */
    protected function resultPrint(
        string $module,
        array $sampleChanges = [],
        string $source = 'print',
        ?string $ids = null,
        array $post = []
    ): string {
        if ($sampleChanges !== []) {
            $this->resultReady($module, [], $sampleChanges);
        }
        $ids ??= self::PRINTED_MODULES[$module][2];
        return trim($this->body(
            LegacyAppHarness::withPost(
                ['id' => $ids, 'source' => $source] + $post,
                "/$module/results/generate-result-pdf.php"
            )
        ));
    }

    /** Runs each statement while the print joins its pages: after every page printed, before anything is saved. */
    protected function whileJoining(string ...$statements): void
    {
        $container = ContainerRegistry::getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $joiner = $container->get(\App\Helpers\Pdf\PdfJoiner::class);
        $interface = \App\Helpers\Pdf\PdfJoiner::class;
        $container->set($interface, new class ($joiner, $statements) implements \App\Helpers\Pdf\PdfJoiner {
            /** @param list<string> $statements */
            public function __construct(private \App\Helpers\Pdf\PdfJoiner $joiner, private array $statements)
            {
            }

            public function joinFiles(array $files, string $output): void
            {
                // Not prepared: MySQL cannot prepare every statement, such as CREATE TRIGGER.
                foreach ($this->statements as $statement) {
                    LegacyAppHarness::db()->mysqli()->query($statement);
                }
                $this->joiner->joinFiles($files, $output);
            }
        });
    }

    /** Boots the app for a CD4 print, with $sampleChanges made. */
    protected function cd4Ready(array $sampleChanges = []): void
    {
        $this->resultReady('cd4', [], $sampleChanges);
    }

    /** Each module a test prints: its form table, its key and the samples a print asks for. */
    protected const PRINTED_MODULES = [
        'cd4' => ['form_cd4', 'cd4_id', '1,2'],
        'hepatitis' => ['form_hepatitis', 'hepatitis_id', '1,2,3'],
        'tb' => ['form_tb', 'tb_id', '1,2,3'],
        'eid' => ['form_eid', 'eid_id', '1,2'],
        'vl' => ['form_vl', 'vl_sample_id', '1,2'],
        'covid-19' => ['form_covid19', 'covid19_id', '1,2'],
        'generic-tests' => ['form_generic', 'sample_id', '1,2'],
    ];

    /**
     * Boots the app for a module's print on the Rwanda form, with $config and
     * $sampleChanges made.
     *
     * @param 'cd4'|'hepatitis'|'tb'|'eid'|'vl'|'covid-19'|'generic-tests' $module
     * @param array<string, string> $config
     * @param array<int, array<string, ?string>> $sampleChanges
     */
    protected function resultReady(string $module, array $config = [], array $sampleChanges = []): void
    {
        [$table, $key] = self::PRINTED_MODULES[$module];
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [RWANDA]);
        foreach ($config as $name => $value) {
            $db->rawQuery('UPDATE global_config SET value = ? WHERE name = ?', [$value, $name]);
        }
        foreach ($sampleChanges as $id => $values) {
            $db->whereEq($key, $id);
            $db->update($table, $values);
        }
    }

    /**
     * Runs $print with a file where mPDF wants its temporary folder. mPDF then
     * fails on its first page, after a mkdir() warning of its own. Only that
     * warning is caught.
     */
    private function withMpdfFailing(callable $print): string
    {
        $blocked = TEMP_PATH . DIRECTORY_SEPARATOR . 'mpdf';
        $aside = $blocked . '-aside-' . getmypid();
        if (file_exists($blocked)) {
            rename($blocked, $aside);
        }
        file_put_contents($blocked, '');
        set_error_handler(
            static fn(int $no, string $message, string $file): bool => str_contains($file, '/vendor/mpdf/'),
            E_WARNING
        );
        try {
            return $print();
        } finally {
            restore_error_handler();
            unlink($blocked);
            if (file_exists($aside)) {
                rename($aside, $blocked);
            }
        }
    }

    /** Two COVID-19 samples, a positive and a negative, with one test each. */
    private function seedCovid19(): void
    {
        $db = LegacyAppHarness::db();
        LegacyAppHarness::seedDefaults('r_covid19_results');
        $samples = [[1, 'Amina', 'Kamara', 'female', 'positive'], [2, 'Jean', 'Mukendi', 'male', 'negative']];
        foreach ($samples as [$id, $first, $last, $sex, $result]) {
            $db->insert('form_covid19', [
                'covid19_id' => $id, 'unique_id' => 'pdf-output-cov-' . $id, 'vlsm_instance_id' => 'pdf-output',
                'sample_code' => 'COV-TEST-000' . $id, 'remote_sample_code' => 'R-COV-TEST-000' . $id,
                'patient_id' => 'COVP-000' . $id, 'patient_name' => $first, 'patient_surname' => $last,
                'patient_gender' => $sex, 'patient_dob' => '1988-04-0' . $id,
                'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result' => $result,
                'result_status' => ACCEPTED, 'sample_collection_date' => '2026-09-2' . $id . ' 10:00:00',
                'sample_received_at_lab_datetime' => '2026-09-29 08:00:00',
                'sample_tested_datetime' => '2026-09-30 11:00:00', 'tested_by' => '1',
                'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
                'result_approved_by' => '1', 'result_approved_datetime' => '2026-09-30 15:00:00',
            ]);
            $db->insert('covid19_tests', [
                'covid19_id' => $id, 'facility_id' => self::LAB, 'test_name' => 'Real Time RT-PCR',
                'tested_by' => '1', 'sample_tested_datetime' => '2026-09-30 11:00:00',
                'testing_platform' => 'GeneXpert', 'result' => $result,
            ]);
        }
        // Never printed: a print stamps the samples it prints and no other.
        $db->insert('form_covid19', [
            'covid19_id' => self::COVID19_NOT_PRINTED, 'unique_id' => 'pdf-output-cov-3',
            'vlsm_instance_id' => 'pdf-output', 'sample_code' => 'COV-TEST-0003', 'facility_id' => self::CLINIC,
            'lab_id' => self::LAB, 'result' => 'negative', 'result_status' => ACCEPTED,
            'sample_collection_date' => '2026-09-23 10:00:00',
        ]);
    }

    /**
     * Puts the samples of each module on its manifest. A referral moves the
     * samples from this lab to the reference lab, and the manifest is bound
     * for the reference lab.
     */
    private function seedManifests(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => self::REFERENCE_LAB, 'facility_name' => 'Reference Lab', 'facility_type' => 2,
            'status' => 'active',
        ]);
        foreach (self::MANIFESTS as $name => [$id, , $table, $key, $samples]) {
            if ($table === null) {
                continue;
            }
            $referral = str_contains($name, 'referral');
            $code = sprintf($referral ? 'REFERRAL-TEST-%04d' : 'MANIFEST-TEST-%04d', $id);
            $module = explode('-manifest', str_replace('-referral', '', $name))[0];
            $db->insert('specimen_manifests', [
                'manifest_id' => $id, 'manifest_code' => $code, 'manifest_status' => 'pending',
                'manifest_type' => $referral ? 'referral' : 'collection', 'module' => $module,
                'lab_id' => $referral ? self::REFERENCE_LAB : self::LAB, 'number_of_samples' => count($samples),
                'added_by' => '1', 'request_created_datetime' => '2026-09-28 09:00:00',
            ]);
            $sample = $referral
                ? ['referral_manifest_code' => $code, 'referred_by_lab_id' => self::LAB,
                    'referred_to_lab_id' => self::REFERENCE_LAB]
                : ['sample_package_id' => $id, 'sample_package_code' => $code];
            $db->whereIn($key, $samples);
            $db->update($table, $sample);
        }
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        Carbon::setTestNow();
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * The manifest print saves the PDF and answers with its file name. A
     * referral manifest is printed by its code, every other one by its id.
     */
    protected function manifestPdf(string $name, bool $samplesPrint = true): string
    {
        [$id, $script, , , , $expected] = self::MANIFESTS[$name];
        $key = str_contains($name, 'referral') ? sprintf('REFERRAL-TEST-%04d', $id) : (string) $id;
        $request = LegacyAppHarness::withPost(['id' => base64_encode($key)], '/' . $script);
        $file = trim($this->body($request));
        $path = VAR_TEMP_PATH . '/sample-manifests/' . basename($file);
        self::assertFileExists($path, 'The manifest print answered with ' . $file);
        $pdf = (string) file_get_contents($path);
        unlink($path);

        $text = PdfFingerprint::plainText($pdf);
        foreach ($samplesPrint ? $expected : [] as $sample) {
            self::assertStringContainsString($sample, $text, "The $name print left out '$sample'");
        }
        return $pdf;
    }

    /** @param array<string, string> $query */
    protected function get(string $path, array $query): ServerRequestInterface
    {
        return (new ServerRequestFactory())
            ->createServerRequest('GET', $path)
            ->withQueryParams($query)
            ->withHeader('User-Agent', 'intelis-tests')
            ->withHeader('X-Forwarded-For', '127.0.0.1');
    }

    protected function body(ServerRequestInterface $request): string
    {
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }
}
