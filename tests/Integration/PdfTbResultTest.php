<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Utilities\DownloadTokenUtility;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\REJECTED;

/**
 * The TB result PDF on the Rwanda form: printed from its HTML, with TCPDF's
 * layout (see KeepsTcpdfLayout), and saved as printed only for the samples it
 * printed. Each sample has one test, and tbReady() gives sample 2 a second.
 */
#[Group('poppler')]
final class PdfTbResultTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;

    private const TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/tb-result-rwanda-tcpdf.json';

    /** The TB report still matches its snapshot. */
    public static function pdfProvider(): array
    {
        return ['TB result, Rwanda form' => ['tb-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->tbReady();
        $this->assertKeepsTcpdfLayout($this->tbPdf(), self::TCPDF_LAYOUT);
    }

    /** Each page prints its own sample, and TCPDF is never loaded. */
    #[RunInSeparateProcess]
    public function testEachPagePrintsItsOwnSamplesResult(): void
    {
        $this->tbReady();
        $pdf = $this->tbPdf();

        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
        self::assertMatchesRegularExpression(
            '/TB-TEST-0001.*Final Interpretation : positive/s',
            self::pageText($pdf, 1)
        );
        self::assertMatchesRegularExpression(
            '/TB-TEST-0002.*Final Interpretation : negative/s',
            self::pageText($pdf, 2)
        );
        self::assertMatchesRegularExpression(
            '/TB-TEST-0003.*Final Interpretation : negative/s',
            self::pageText($pdf, 4)
        );
    }

    /**
     * A rejected sample says so, and why. One that keeps a result, or has no
     * test, says so too.
     */
    #[RunInSeparateProcess]
    public function testRejectedSamplePrintsItsRejection(): void
    {
        $this->tbReady();
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_tb_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $rejection = ['is_sample_rejected' => 'yes', 'result_status' => REJECTED,
            'reason_for_sample_rejection' => $reason, 'rejection_on' => '2026-09-29'];
        $db->whereEq('tb_id', 1);
        $db->update('form_tb', ['result' => null] + $rejection);
        $db->whereEq('tb_id', 1);
        $db->delete('tb_tests');
        $db->whereEq('tb_id', 3);
        $db->update('form_tb', $rejection);
        $pdf = $this->tbPdf();

        $text = self::pageText($pdf, 1);
        self::assertStringContainsString('TB-TEST-0001', $text);
        self::assertStringNotContainsString('LABORATORY RESULT', $text);
        self::assertMatchesRegularExpression('/Final Interpretation : Rejected\s/', $text);
        self::assertMatchesRegularExpression('/Reason for sample\s+Volume <1ml\s+Rejection Date\s+29-Sep-2026/', $text);
        self::assertStringContainsString('Final Interpretation : negative (Rejected)', self::pageText($pdf, 4));
    }

    /** A result stored as its id prints its name, and an age given without a birth date prints. */
    #[RunInSeparateProcess]
    public function testAResultIdPrintsItsNameAndAnAgePrintsWithoutABirthDate(): void
    {
        $this->tbReady(sampleChanges: [1 => ['result' => '1', 'patient_dob' => null, 'patient_age' => '42']]);
        $text = self::pageText($this->tbPdf(), 1);

        self::assertStringContainsString('Final Interpretation : Positive', $text);
        self::assertMatchesRegularExpression('/Age:\s+42\b/', $text);
    }

    /** The report prints each sample's own funding source, and none for a sample without one. */
    #[RunInSeparateProcess]
    public function testReportPrintsTheSamplesOwnFundingSource(): void
    {
        $this->tbReady();
        $db = LegacyAppHarness::db();
        $funding = $db->insert('r_funding_sources', ['funding_source_name' => 'Global Health Fund']);
        $db->rawQuery('UPDATE form_tb SET funding_source = IF(tb_id = 1, ?, NULL)', [$funding]);
        $pdf = $this->tbPdf();

        self::assertMatchesRegularExpression('/Source of Funding:\s+Global Health Fund/', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/Source of Funding:\s+Facility Type:/', self::pageText($pdf, 2));
    }

    /**
     * A stored value prints as the text it holds: markup is text, an mPDF
     * marker prints as typed, and nothing after the value goes missing.
     */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsText(): void
    {
        $this->tbReady(sampleChanges: [1 => ['etb_tracker_number' => '<b>E</b> {PAGENO}']]);
        $db = LegacyAppHarness::db();
        $db->whereEq('tb_id', 1);
        $db->update('tb_tests', ['comments' => 'Below &lt;LDL <title>hidden?']);

        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($this->tbPdf(), 1));
        self::assertStringContainsString('<b>E</b> {PAGENO}', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertStringContainsString('Print Time', $text, 'nothing after the comment goes missing');
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    public function testDraftMarkFollowsEachSample(): void
    {
        $this->tbReady(['r_mandatory_fields' => 'sample_code,etb_tracker_number']);
        $pdf = $this->tbPdf();

        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 has every field');
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 lacks its tracker number');
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 3), 'its second page too');
    }

    /** @return array<string, array{string, list<string>}> the format, and what pages 1, 2 and 4 read as */
    public static function barcodeFormats(): array
    {
        // A reader shows Code 39's check character as part of the text.
        return [
            'Code 39' => ['C39', ['CODE-39:TB-TEST-0001', 'CODE-39:TB-TEST-0002', '']],
            'Code 39 with a checksum' => ['C39+', ['CODE-39:TB-TEST-0001+', 'CODE-39:TB-TEST-0002%', '']],
            'Code 128' => ['C128', ['CODE-128:TB-TEST-0001', 'CODE-128:tb-test-0002', '']],
            'QR' => ['QRCODE', ['QR-Code:TB-TEST-0001', 'QR-Code:tb-test-0002', 'QR-Code:TB_é3']],
        ];
    }

    /**
     * The barcode reads as the page's own sample, in each format the setting
     * offers. A code the format cannot hold prints as text, without a barcode.
     */
    #[RunInSeparateProcess]
    #[DataProvider('barcodeFormats')]
    public function testBarcodeReadsAsThePagesOwnSample(string $format, array $expected): void
    {
        $this->tbReady(['barcode_format' => $format], [
            2 => ['sample_code' => 'tb-test-0002'], 3 => ['sample_code' => 'TB_é3'],
        ]);
        $pdf = $this->tbPdf();
        $codes = self::barcodes($pdf);

        self::assertSame($expected, [$codes[1], $codes[2], $codes[4]]);
        self::assertStringContainsString('SAMPLE ID: TB_é3', self::pageText($pdf, 4));
    }

    /**
     * What a barcode reader finds on each page, read at print resolution.
     *
     * @return array<int, string> by page
     */
    private static function barcodes(string $pdf): array
    {
        if (trim((string) shell_exec('command -v zbarimg')) === '') {
            self::markTestSkipped('Install zbar (zbarimg) to read the barcodes.');
        }
        $file = tempnam(sys_get_temp_dir(), 'tb-barcode');
        file_put_contents($file, $pdf);
        $codes = [];
        for ($page = 1; $page <= PdfFingerprint::of($pdf)['pages']; $page++) {
            $render = "pdftoppm -f $page -l $page -r 300 -singlefile -png ";
            shell_exec($render . escapeshellarg($file) . ' ' . escapeshellarg($file));
            $codes[$page] = trim((string) shell_exec('zbarimg -q ' . escapeshellarg("$file.png")));
        }
        array_map(unlink(...), [$file, "$file.png"]);
        return $codes;
    }

    /** A sample code the input filter stored with an entity reads as the code the report prints. */
    #[RunInSeparateProcess]
    public function testBarcodeReadsAsThePrintedCode(): void
    {
        $this->tbReady(['barcode_format' => 'C128'], [1 => ['sample_code' => 'TB&amp;1']]);
        $pdf = $this->tbPdf();

        self::assertStringContainsString('SAMPLE ID: TB&1', self::pageText($pdf, 1));
        self::assertSame('CODE-128:TB&1', self::barcodes($pdf)[1]);
    }

    /** @return array<string, array{string, bool}> */
    public static function letterheads(): array
    {
        return [
            "the lab's own for TB" => ['tb/5', true],
            "the lab's own for every test" => ['default/5', true],
            "the country's for TB" => ['tb', false],
        ];
    }

    /**
     * A letterhead prints behind every page, in place of the report's own
     * header, and the report starts below the top margin set with it.
     */
    #[RunInSeparateProcess]
    #[DataProvider('letterheads')]
    public function testLetterheadTakesTheHeadersPlace(string $folder, bool $labs): void
    {
        $test = explode('/', $folder)[0];
        $format = (string) json_encode([$test => ['file' => 'letterhead.pdf', 'mtop' => '40']]);
        $this->tbReady($labs ? [] : ['report_format' => $format]);
        if ($labs) {
            LegacyAppHarness::db()->rawQuery(
                'UPDATE facility_details SET report_format = ? WHERE facility_id = 5',
                [$format]
            );
        }
        $file = UPLOAD_PATH . "/labs/report-template/$folder/letterhead.pdf";
        MiscUtility::makeDirectory(dirname($file), 0777, true);
        file_put_contents($file, (new MpdfRenderer())->render(new PrintDocument(body: 'OWN LETTERHEAD')));
        try {
            $pdf = $this->tbPdf();
        } finally {
            unlink($file);
        }

        foreach ([1, 2, 3, 4] as $page) {
            $text = self::pageText($pdf, $page);
            self::assertSame(1, substr_count($text, 'OWN LETTERHEAD'), "page $page has the letterhead");
            self::assertStringNotContainsString('PATIENT REPORT FOR TB TEST', $text, "page $page has no other header");
        }
        // 27 + 40 mm: the 40 set, on top of the space every report keeps
        self::assertSame(1, preg_match('/yMin="([\d.]+)"[^>]*>SAMPLE</', self::wordBoxes($pdf), $m));
        self::assertEqualsWithDelta(67 * 72 / 25.4, (float) $m[1], 12);
    }

    private static function wordBoxes(string $pdf): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tb-words');
        file_put_contents($file, $pdf);
        $boxes = (string) shell_exec('pdftotext -bbox -l 1 ' . escapeshellarg($file) . ' -');
        unlink($file);
        return $boxes;
    }

    /** The report prints the lab's own logo, and its approver's own signature. */
    #[RunInSeparateProcess]
    public function testReportPrintsTheLabsLogoAndTheApproversSignature(): void
    {
        $this->tbReady();
        $files = [
            'logo' => UPLOAD_PATH . '/facility-logo/5/own-logo.png',
            'signature' => UPLOAD_PATH . '/users-signature/approver-signature.png',
        ];
        $hashes = [];
        foreach ($files as $name => $file) {
            MiscUtility::makeDirectory(dirname($file), 0777, true);
            $picture = imagecreatetruecolor(40, 40);
            for ($i = 0; $i < 1600; $i++) {
                $colour = [($i * 3) % 256, intdiv($i, 7), $name === 'logo' ? 10 : 200];
                imagesetpixel($picture, $i % 40, intdiv($i, 40), (int) imagecolorallocate($picture, ...$colour));
            }
            imagepng($picture, $file);
            $hashes[] = PdfFingerprint::pixelHash($file);
        }
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE facility_details SET facility_logo = 'own-logo.png' WHERE facility_id = 5");
        $db->insert('user_details', [
            'user_id' => '2', 'user_name' => 'Second Approver', 'login_id' => 'approver', 'status' => 'inactive',
            'role_id' => 1, 'user_signature' => 'approver-signature.png',
        ]);
        $db->whereEq('tb_id', 1);
        $db->update('form_tb', ['result_approved_by' => '2']);
        try {
            $images = PdfFingerprint::of($this->tbPdf())['images'];
        } finally {
            array_map(unlink(...), $files);
        }

        $pageOne = array_filter($images, static fn(string $image): bool => str_starts_with($image, '1 '));
        self::assertSame($hashes, array_map(
            static fn(string $image): string => explode(' ', $image)[5],
            array_values($pageOne)
        ));
    }

    /**
     * With no sample picked, the print page's whole list prints, in the list's
     * order, with all that a picked sample prints.
     */
    #[RunInSeparateProcess]
    public function testPrintOfTheWholeListPrintsWhatAPickedSamplePrints(): void
    {
        $this->tbReady();
        $_SESSION['tbPrintQuery'] = 'SELECT vl.* FROM form_tb AS vl WHERE vl.tb_id IN (1, 3) ORDER BY vl.tb_id DESC';
        $pdf = $this->tbPdf('');

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertStringContainsString('TB-TEST-0003', self::pageText($pdf, 1));
        $text = self::pageText($pdf, 2);
        self::assertStringContainsString('TB-TEST-0001', $text);
        self::assertMatchesRegularExpression('/Registered By:\s+Test User/', $text);
        self::assertStringContainsString('0780000111', $text);
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return [
            'Rwanda' => [RWANDA], 'South Sudan' => [SOUTH_SUDAN], 'Sierra Leone' => [SIERRA_LEONE],
            'Burkina Faso' => [BURKINA_FASO],
        ];
    }

    /**
     * On every country's form, a print saves each sample it printed, with one
     * event each. A sample with no result prints no page and saves nothing.
     */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testPrintRecordsEachSampleItPrinted(int $form): void
    {
        $this->tbReady(sampleChanges: [2 => ['result' => null]]);
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
        $this->tbPdf();

        self::assertSame([1 => true, 2 => false, 3 => true], self::printed());
        $events = array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT action FROM activity_log WHERE event_type = 'print-result' ORDER BY log_id"
        ), 'action');
        self::assertCount(2, $events);
        self::assertSame('Test User printed the TB result of sample TB-TEST-0001 / R-TB-TEST-0001', $events[0]);
        self::assertStringNotContainsString('TBP-0003', $events[1], 'the log names no patient');
    }

    /** A result, or one of its tests, changed while the print ran is not the one printed. */
    #[RunInSeparateProcess]
    public function testPrintLeavesAResultChangedMeanwhileUnprinted(): void
    {
        $this->tbReady();
        $this->whileJoining(
            "UPDATE form_tb SET result = 'negative' WHERE tb_id = 1",
            "UPDATE form_tb SET last_modified_datetime = '2026-10-01 12:00:01' WHERE tb_id = 2"
        );
        $this->resultPrint('tb');

        self::assertSame([1 => false, 2 => false, 3 => true], self::printed());
    }

    /**
     * Two operators who first print a sample on the STS at once both count: the
     * first save moves last_modified_datetime, and is no change to the result.
     */
    #[RunInSeparateProcess]
    public function testPrintOnTheStsCountsWhenAnotherPrintWasSavedMeanwhile(): void
    {
        $this->tbReady();
        $_SESSION['instance']['type'] = 'remoteuser';
        $_SESSION['accessType'] = 'collection-site';
        $this->whileJoining("UPDATE form_tb SET result_printed_on_sts_datetime = '2026-10-01 11:59:59',
            last_modified_datetime = '2026-10-01 11:59:59', form_attributes = '{\"result_printed_sts_count\": 1}'
            WHERE tb_id = 1");
        $this->resultPrint('tb');

        self::assertSame(2, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT JSON_EXTRACT(form_attributes, '$.result_printed_sts_count') AS n FROM form_tb WHERE tb_id = 1"
        )['n']);
    }

    /** A country with no TB form of its own still prints its results. */
    #[RunInSeparateProcess]
    public function testACountryWithNoFormOfItsOwnStillPrints(): void
    {
        $this->tbReady();
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [PNG]);

        self::assertStringContainsString('TBP-0001', self::pageText($this->tbPdf(), 1));
    }

    /** A print that fails leaves no report and no pages, and records nothing. */
    #[RunInSeparateProcess]
    public function testPrintThatFailsLeavesNothing(): void
    {
        $this->tbReady();
        $leftovers = static fn(): array => glob(TEMP_PATH . '/{InteLIS-TB-Test-result-*,[0-9]*-*}', GLOB_BRACE) ?: [];
        $before = $leftovers();
        // The first sample's save goes through, and the second one's fails.
        $this->whileJoining("CREATE TRIGGER print_test_fail BEFORE UPDATE ON form_tb FOR EACH ROW BEGIN
            SET @print_saves = COALESCE(@print_saves, 0) + 1;
            IF @print_saves = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'save failed'; END IF;
            END");
        try {
            $this->resultPrint('tb');
            self::fail('the print reports the failed save');
        } catch (SystemException $e) {
            self::assertStringContainsString('save failed', $e->getMessage());
        } finally {
            LegacyAppHarness::db()->mysqli()->query('DROP TRIGGER IF EXISTS print_test_fail');
        }

        self::assertSame([1 => false, 2 => false, 3 => false], self::printed());
        self::assertSame($before, $leftovers());
    }

    /** @return array<int, bool> by tb_id: whether the sample has a print date */
    private static function printed(): array
    {
        return array_map(
            static fn(?string $date): bool => $date !== null,
            array_column(LegacyAppHarness::db()->rawQuery(
                'SELECT tb_id, result_printed_datetime FROM form_tb WHERE tb_id IN (1, 2, 3) ORDER BY tb_id'
            ), 'result_printed_datetime', 'tb_id')
        );
    }

    /**
     * Boots the app for a TB print, with $config and $sampleChanges made. The
     * testing lab has a phone number, each sample a funding source, sample 1
     * every request field, and sample 2 a second, reviewed test.
     *
     * @param array<string, string> $config
     * @param array<int, array<string, ?string>> $sampleChanges
     */
    private function tbReady(array $config = [], array $sampleChanges = []): void
    {
        $sampleChanges[1] = ($sampleChanges[1] ?? []) + [
            'etb_tracker_number' => 'ETB-77', 'reason_for_tb_test' => '["Initial diagnosis","Follow up"]',
            'request_created_by' => '1', 'request_created_datetime' => '2026-09-20 09:15:00',
        ];
        $this->resultReady('tb', $config, $sampleChanges);
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE facility_details SET facility_mobile_numbers = '0780000111' WHERE facility_id = 5");
        $funding = $db->insert('r_funding_sources', ['funding_source_name' => 'CDC']);
        $db->rawQuery('UPDATE form_tb SET funding_source = ?', [$funding]);
        $db->insert('tb_tests', [
            'tb_id' => 2, 'lab_id' => 5, 'test_type' => 'Culture', 'test_result' => 'No growth',
            'sample_received_at_lab_datetime' => '2026-09-28 08:00:00',
            'sample_tested_datetime' => '2026-09-30 10:00:00', 'tested_by' => '1',
            'result_reviewed_by' => '1', 'result_reviewed_datetime' => '2026-09-30 14:00:00',
            'comments' => 'Repeat in two weeks',
        ]);
    }

    /** Prints the samples tbReady() made, or those in $ids, and returns the PDF. */
    private function tbPdf(?string $ids = null): string
    {
        $answer = $this->resultPrint('tb', ids: $ids);
        $file = DownloadTokenUtility::resolve($answer, $reason);
        self::assertNotNull($file, "the print answered '$answer' ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }
}
