<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Services\CommonService;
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
use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;
use const COUNTRY\PNG;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\REJECTED;

/**
 * The EID result PDF. The Rwanda form is printed from its HTML, with TCPDF's
 * layout (see KeepsTcpdfLayout). On every form, a print is saved only for the
 * samples it printed. Sample 1 is positive, and sample 2 is negative.
 */
#[Group('poppler')]
final class PdfEidResultTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;

    private const TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/eid-result-rwanda-tcpdf.json';

    /** The EID report still matches its snapshot. */
    public static function pdfProvider(): array
    {
        return ['EID result, Rwanda form' => ['eid-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->resultReady('eid', sampleChanges: [
            1 => ['lab_tech_comments' => 'Checked twice', 'eid_test_platform' => 'Platform A'],
        ]);
        $this->assertKeepsTcpdfLayout($this->eidPdf(), self::TCPDF_LAYOUT);
    }

    /** Each page prints its own sample, and TCPDF is never loaded. */
    #[RunInSeparateProcess]
    public function testEachPagePrintsItsOwnSamplesResult(): void
    {
        $this->resultReady('eid');
        $pdf = $this->eidPdf();

        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertMatchesRegularExpression(
            '/INF-0001.*EID-TEST-0001.*Result\s+:\s+Positive/s',
            self::pageText($pdf, 1)
        );
        self::assertMatchesRegularExpression(
            '/INF-0002.*EID-TEST-0002.*Result\s+:\s+Negative/s',
            self::pageText($pdf, 2)
        );
    }

    /** A rejected sample says so, and why. One that keeps a result says so too. */
    #[RunInSeparateProcess]
    public function testRejectedSamplePrintsItsRejection(): void
    {
        $this->resultReady('eid');
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_eid_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $rejection = [
            'is_sample_rejected' => 'yes', 'result_status' => REJECTED, 'reason_for_sample_rejection' => $reason,
        ];
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', ['result' => null] + $rejection);
        $db->whereEq('eid_id', 2);
        $db->update('form_eid', $rejection);
        $pdf = $this->eidPdf();

        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression('/Result\s+:\s+Rejected\s/', $text);
        self::assertMatchesRegularExpression('/Rejection Reason\s+:\s+Volume <1ml/', $text);
        self::assertStringNotContainsString('TESTED BY', $text, 'a rejected sample was not tested');
        self::assertMatchesRegularExpression('/Result\s+:\s+Negative \(Rejected\)/', self::pageText($pdf, 2));
    }

    /** A reason left behind by a rejection since undone does not print. */
    #[RunInSeparateProcess]
    public function testAReasonPrintsOnlyOnARejectedSample(): void
    {
        $this->resultReady('eid');
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_eid_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', ['is_sample_rejected' => 'no', 'reason_for_sample_rejection' => $reason]);

        self::assertStringNotContainsString('Volume', self::pageText($this->eidPdf(), 1));
    }

    /** @return array<string, array{array<string, ?string>, string}> what sample 1 holds, and the age printed */
    public static function ages(): array
    {
        // Sample 1 is collected on 20 September 2026, and the test's clock is at 1 October.
        return [
            'born months before' => [['child_dob' => '2026-03-25', 'child_age' => '2'], '5 Months'],
            'born over a year before' => [['child_dob' => '2025-08-15'], '13 Months'],
            'born days before' => [['child_dob' => '2026-09-08'], '12 Days'],
            'an age and no birth date' => [['child_dob' => null, 'child_age' => '4'], '4 Months'],
            'a birth date after the collection' => [['child_dob' => '2026-09-25', 'child_age' => '3'], '3 Months'],
            'no collection date' => [
                ['child_dob' => '2026-03-25', 'child_age' => '2', 'sample_collection_date' => null], '2 Months',
            ],
            'no birth date, days recorded' => [
                ['child_dob' => null, 'child_age' => '0', 'child_age_in_days' => '12'], '12 Days',
            ],
            'no birth date, weeks recorded' => [
                ['child_dob' => null, 'child_age' => '0', 'child_age_in_weeks' => '3'], '3 Weeks',
            ],
            'neither' => [['child_dob' => null, 'child_age' => null], 'Unknown'],
        ];
    }

    /** An infant's age when the sample was collected prints in months, or in days before the first month. */
    #[RunInSeparateProcess]
    #[DataProvider('ages')]
    public function testAgePrintsInMonthsOrDays(array $sample, string $expected): void
    {
        $this->resultReady('eid', sampleChanges: [1 => $sample]);

        self::assertMatchesRegularExpression(
            '/INF-0001\s+' . $expected . '\s+Male/',
            self::pageText($this->eidPdf(), 1)
        );
    }

    /** The report names who tested the sample, and when. */
    #[RunInSeparateProcess]
    public function testReportNamesTheTester(): void
    {
        $this->resultReady('eid', sampleChanges: [
            1 => ['tested_by' => '2', 'sample_tested_datetime' => '2026-09-28 09:00:00'], 2 => ['tested_by' => null],
        ]);
        $this->addUser('Lab Tester');
        $pdf = $this->eidPdf();

        $signers = '/TESTED BY\s+SIGNATURE\s+DATE\s+%s\s+APPROVED BY/';
        self::assertMatchesRegularExpression(sprintf($signers, 'Lab Tester\s+28-Sep-2026'), self::pageText($pdf, 1));
        self::assertMatchesRegularExpression(sprintf($signers, '30-Sep-2026'), self::pageText($pdf, 2));
    }

    /** An encrypted child ID and name print as the values they hold. The activity log names no child. */
    #[RunInSeparateProcess]
    public function testEncryptedChildPrintsDecrypted(): void
    {
        $this->resultReady('eid');
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('eid_id', 1);
        $db->update('form_eid', [
            'is_encrypted' => 'yes', 'child_id' => CommonService::encrypt('INF-9', $key),
            'child_name' => CommonService::encrypt('Hidden', $key),
        ]);

        self::assertMatchesRegularExpression('/Hidden\s+INF-9\s/', self::pageText($this->eidPdf(), 1));
        self::assertSame(
            'Test User printed the EID result of sample EID-TEST-0001 / R-EID-TEST-0001',
            self::printEvents()[0]
        );
    }

    /**
     * A stored value prints as the text it holds: markup is text, an mPDF
     * marker prints as typed, and nothing after the value goes missing.
     */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsText(): void
    {
        $this->resultReady('eid', sampleChanges: [1 => [
            'child_name' => '<b>B</b> {PAGENO}', 'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]]);
        $pdf = $this->eidPdf();

        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($pdf, 1));
        self::assertStringContainsString('<b>B</b> {PAGENO}', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertStringContainsString('Printed on', $text, 'nothing after the comment goes missing');
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    public function testDraftMarkFollowsEachSample(): void
    {
        $this->resultReady('eid', ['r_mandatory_fields' => 'sample_code,lab_tech_comments'], [
            2 => ['lab_tech_comments' => 'Checked twice'],
        ]);
        $pdf = $this->eidPdf();

        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 lacks a comment');
        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 has every field');
    }

    /** Long lab comments push the code down the page. They never print over it: see qrCodes(). */
    #[RunInSeparateProcess]
    public function testLongCommentsStayClearOfTheQrCode(): void
    {
        $this->resultReady('eid', ['eid_report_qr_code' => 'yes'], [
            1 => ['lab_tech_comments' => str_repeat('A long comment that takes many lines on the report. ', 40)],
        ]);
        $pdf = $this->eidPdf();

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertStringContainsString('/eid/results/view.php', self::qrCodes($pdf)[1]);
    }

    /** The QR code opens each page's own sample. A sample with no unique ID prints without one. */
    #[RunInSeparateProcess]
    public function testQrCodeOpensThePagesOwnSample(): void
    {
        $this->resultReady('eid', ['eid_report_qr_code' => 'yes'], [2 => ['unique_id' => null]]);
        $codes = self::qrCodes($this->eidPdf());

        $prefix = 'https://sts.example.org/eid/results/view.php?q=';
        self::assertStringStartsWith($prefix, $codes[1]);
        self::assertSame(
            'pdf-output-eid-1&&&qr',
            CommonService::decryptViewQRCode(urldecode(substr($codes[1], strlen($prefix))))
        );
        self::assertSame('', $codes[2]);
    }

    /** With the QR code turned off, no page prints one. */
    #[RunInSeparateProcess]
    public function testQrCodePrintsOnlyWhenTurnedOn(): void
    {
        $this->resultReady('eid', ['eid_report_qr_code' => 'no']);

        self::assertSame([1 => '', 2 => ''], self::qrCodes($this->eidPdf()));
    }

    /**
     * The report prints the lab's own logo, and its approver's own name and
     * signature, though they have since left. A result with no approver prints
     * the one its instrument names.
     */
    #[RunInSeparateProcess]
    public function testReportPrintsTheLabsLogoAndTheApproversSignature(): void
    {
        $this->resultReady('eid', sampleChanges: [
            1 => ['result_approved_by' => '2'],
            2 => ['result_approved_by' => null, 'eid_test_platform' => 'Platform A'],
        ]);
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
        $this->addUser('Second Approver', 'approver-signature.png');
        $db->insert('instruments', [
            'instrument_id' => 'eid-instrument', 'machine_name' => 'Platform A', 'approved_by' => '{"eid": "2"}',
        ]);
        try {
            $pdf = $this->eidPdf();
        } finally {
            array_map(unlink(...), $files);
        }

        $images = PdfFingerprint::of($pdf)['images'];
        foreach ([1, 2] as $page) {
            $onPage = array_filter($images, static fn(string $image): bool => (int) $image === $page);
            self::assertSame($hashes, array_map(
                static fn(string $image): string => explode(' ', $image)[5],
                array_values($onPage)
            ), "page $page");
            self::assertStringContainsString('Second Approver', self::pageText($pdf, $page));
        }
    }

    /** With no sample picked, the print page's whole list prints, in the list's order. */
    #[RunInSeparateProcess]
    public function testPrintOfTheWholeListPrintsInItsOrder(): void
    {
        $this->resultReady('eid');
        $_SESSION['eidPrintQuery'] = 'SELECT vl.eid_id FROM form_eid AS vl ORDER BY vl.eid_id DESC';
        $pdf = $this->eidPdf(ids: '');

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertStringContainsString('EID-TEST-0002', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/EID-TEST-0001.*Test User/s', self::pageText($pdf, 2));
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return [
            'Rwanda' => [RWANDA], 'South Sudan' => [SOUTH_SUDAN], 'Sierra Leone' => [SIERRA_LEONE],
            'Burkina Faso' => [BURKINA_FASO], 'Cameroon' => [CAMEROON], 'DRC' => [DRC],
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
        $this->resultReady('eid', sampleChanges: [2 => ['result' => null]]);
        $this->useForm($form);
        self::assertSame(1, PdfFingerprint::of($this->eidPdf())['pages']);

        self::assertSame([1 => true, 2 => false], self::printed());
        self::assertCount(1, self::printEvents());
        self::assertSame(
            'Test User printed the EID result of sample EID-TEST-0001 / R-EID-TEST-0001',
            self::printEvents()[0]
        );
    }

    /**
     * A standalone install's first print sets the dispatch date, and keeps one
     * already set, such as when the API sent the result.
     */
    #[RunInSeparateProcess]
    public function testFirstPrintKeepsADispatchDateAlreadySet(): void
    {
        $this->resultReady('eid', sampleChanges: [1 => ['result_dispatched_datetime' => '2026-09-30 17:00:00']]);
        $_SESSION['instance']['type'] = 'standalone';
        $this->resultPrint('eid');

        self::assertSame([1 => true, 2 => true], self::printed());
        self::assertSame(['2026-09-30 17:00:00', '2026-10-01 12:00:00'], array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT result_dispatched_datetime AS d FROM form_eid ORDER BY eid_id'
        ), 'd'));
    }

    /** A country with no EID form of its own still prints its results. */
    #[RunInSeparateProcess]
    public function testACountryWithNoFormOfItsOwnStillPrints(): void
    {
        $this->resultReady('eid');
        $this->useForm(PNG);

        self::assertStringContainsString('INF-0001', self::pageText($this->eidPdf(), 1));
    }

    /** With nothing to print, the page answers with nothing, and the print page says so. */
    #[RunInSeparateProcess]
    public function testPrintWithNoPageAnswersNothing(): void
    {
        self::assertSame('', $this->resultPrint('eid', [1 => ['result' => null], 2 => ['result' => null]]));
        self::assertSame([1 => false, 2 => false], self::printed());
    }

    /** A form that prints a copy number counts the prints before this one. */
    #[RunInSeparateProcess]
    public function testReprintPrintsItsCopyNumber(): void
    {
        $this->resultReady('eid', sampleChanges: [1 => [
            'result_printed_on_lis_datetime' => '2026-09-30 16:00:00',
            'form_attributes' => '{"result_printed_lis_count": 2}',
        ]]);
        $this->useForm(CAMEROON);
        $_SESSION['instance']['type'] = 'vluser';
        $pdf = $this->eidPdf();

        self::assertMatchesRegularExpression('/Duplicata\s*:\s*3\)/', self::pageText($pdf, 1));
        self::assertStringNotContainsString('Duplicata', self::pageText($pdf, 2), 'a first print is no copy');
    }

    /** A result, or its comments, changed while the print ran is not the one printed. */
    #[RunInSeparateProcess]
    public function testPrintLeavesAResultChangedMeanwhileUnprinted(): void
    {
        $this->resultReady('eid');
        $this->whileJoining(
            "UPDATE form_eid SET result = 'negative' WHERE eid_id = 1",
            "UPDATE form_eid SET lab_tech_comments = 'Repeat the test' WHERE eid_id = 2"
        );
        $this->resultPrint('eid');

        self::assertSame([1 => false, 2 => false], self::printed());
    }

    /** A print that fails leaves no report and no pages, and records nothing. */
    #[RunInSeparateProcess]
    public function testPrintThatFailsLeavesNothing(): void
    {
        $this->resultReady('eid');
        $leftovers = static fn(): array => glob(TEMP_PATH . '/{InteLIS-EID-Test-result-*,[0-9]*-*}', GLOB_BRACE) ?: [];
        $before = $leftovers();
        // The first sample's save goes through, and the second one's fails.
        $this->whileJoining("CREATE TRIGGER print_test_fail BEFORE UPDATE ON form_eid FOR EACH ROW BEGIN
            SET @print_saves = COALESCE(@print_saves, 0) + 1;
            IF @print_saves = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'save failed'; END IF;
            END");
        try {
            $this->resultPrint('eid');
            self::fail('the print reports the failed save');
        } catch (SystemException $e) {
            self::assertStringContainsString('save failed', $e->getMessage());
        } finally {
            LegacyAppHarness::db()->mysqli()->query('DROP TRIGGER IF EXISTS print_test_fail');
        }

        self::assertSame([1 => false, 2 => false], self::printed());
        self::assertSame([], self::printEvents());
        self::assertSame($before, $leftovers());
    }

    /** Prints the samples resultReady() set up. */
    private function eidPdf(?string $ids = null): string
    {
        $file = DownloadTokenUtility::resolve($this->resultPrint('eid', ids: $ids), $reason);
        self::assertNotNull($file, "the print answered with a token ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }

    private function useForm(int $form): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
    }

    /** Adds user 2, of no lab, who has left. */
    private function addUser(string $name, ?string $signature = null): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => '2', 'user_name' => $name, 'login_id' => 'second', 'status' => 'inactive',
            'role_id' => 1, 'user_signature' => $signature,
        ]);
    }

    /** @return array<int, bool> by eid_id: whether the sample has a print date */
    private static function printed(): array
    {
        return array_map(
            static fn(?string $date): bool => $date !== null,
            array_column(LegacyAppHarness::db()->rawQuery(
                'SELECT eid_id, result_printed_datetime FROM form_eid ORDER BY eid_id'
            ), 'result_printed_datetime', 'eid_id')
        );
    }

    /** @return list<string> each print event's text */
    private static function printEvents(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT action FROM activity_log WHERE event_type = 'print-result' ORDER BY log_id"
        ), 'action');
    }
}
