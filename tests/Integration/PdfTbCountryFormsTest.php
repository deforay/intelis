<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\DownloadTokenUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\REJECTED;

/**
 * The TB result PDF on the South Sudan, Sierra Leone and Burkina Faso forms:
 * printed from its HTML, with TCPDF's layout (see KeepsTcpdfLayout). The
 * Rwanda form, and what every form shares, are in PdfTbResultTest.
 */
#[Group('poppler')]
final class PdfTbCountryFormsTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;

    /** The forms still match their snapshots. */
    public static function pdfProvider(): array
    {
        return [
            'TB result, South Sudan form' => ['tb-result-south-sudan'],
            'TB result, Sierra Leone form' => ['tb-result-sierra-leone'],
            'TB result, Burkina Faso form' => ['tb-result-burkina-faso'],
        ];
    }

    /** @return array<string, array{int}> */
    public static function forms(): array
    {
        return [
            'South Sudan' => [SOUTH_SUDAN],
            'Sierra Leone' => [SIERRA_LEONE],
            'Burkina Faso' => [BURKINA_FASO],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(int $form): void
    {
        $name = [
            SOUTH_SUDAN => 'south-sudan', SIERRA_LEONE => 'sierra-leone', BURKINA_FASO => 'burkina-faso',
        ][$form];
        $this->formReady($form);
        $this->assertKeepsTcpdfLayout(
            $this->tbPdf(),
            __DIR__ . "/../Fixtures/pdf-layout/tb-result-$name-tcpdf.json"
        );
    }

    /** Each page prints its own sample, the encrypted one decrypted, and TCPDF is never loaded. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testEachPagePrintsItsOwnSample(int $form): void
    {
        $this->formReady($form);
        $pdf = $this->tbPdf();

        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
        foreach ([1 => 'TBP-0001', 2 => 'TBP-0002', 3 => 'TBP-0003'] as $page => $patient) {
            preg_match_all('/TBP-\d{4}/', self::pageText($pdf, $page), $found);
            self::assertSame([$patient], $found[0], "page $page prints its patient ID once");
        }
        self::assertMatchesRegularExpression('/Scanty\s+3\b/', self::pageText($pdf, 2));
        self::assertDoesNotMatchRegularExpression('/Scanty\s+3\b/', self::pageText($pdf, 1));
        self::assertStringContainsString('Okafor', self::pageText($pdf, 3));
    }

    /** A rejected sample says so, and why, with or without a result. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testRejectedSamplePrintsItsRejection(int $form): void
    {
        $this->formReady($form);
        $db = LegacyAppHarness::db();
        $reason = $db->insert('r_tb_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $db->rawQuery(
            "UPDATE form_tb SET is_sample_rejected = 'yes', result_status = ?, reason_for_sample_rejection = ?,
                result = IF(tb_id = 1, NULL, result) WHERE tb_id IN (1, 2)",
            [REJECTED, $reason]
        );
        $pdf = $this->tbPdf();

        self::assertMatchesRegularExpression('/Final Interpretation\s+:\s+Rejected\s/i', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/Rejection Reason\s+:\s+Volume <1ml/i', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression(
            '/Final Interpretation\s+:\s+negative \(Rejected\)/i',
            self::pageText($pdf, 2)
        );
        self::assertDoesNotMatchRegularExpression('/Rejection Reason/i', self::pageText($pdf, 3));
    }

    /** A stored value prints as the text it holds, and nothing after it goes missing. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testStoredValuesPrintAsText(int $form): void
    {
        $this->formReady($form, [
            'patient_name' => '<b>A</b> {PAGENO}', 'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]);
        LegacyAppHarness::db()->rawQuery("UPDATE tb_tests SET test_result = '<i>1+' WHERE tb_id = 1");

        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($this->tbPdf(), 1));
        self::assertStringContainsString('<b>A</b> {PAGENO}', $text);
        self::assertStringContainsString('<i>1+', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertMatchesRegularExpression('/Print(ed on| Time)/', $text, 'nothing after the comment goes missing');
    }

    /**
     * A result with no approval date prints no approver, signature or approval
     * date, and one with no review date prints none. An age given without a birth date prints.
     */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testAnUnapprovedResultPrintsNoApproval(int $form): void
    {
        $this->formReady($form, [
            'result_approved_datetime' => null, 'result_reviewed_datetime' => null,
            'patient_dob' => null, 'patient_age' => '57',
        ]);
        $pdf = $this->tbPdf();
        $text = self::pageText($pdf, 1);
        $images = array_filter(
            PdfFingerprint::of($pdf)['images'],
            static fn(string $image): bool => str_starts_with($image, '1 ')
        );

        self::assertMatchesRegularExpression('/\b57\b/', $text);
        // The logo, and on the Burkina Faso form the tester's and the reviewer's signatures
        self::assertCount($form === BURKINA_FASO ? 3 : 1, $images);
        if ($form === BURKINA_FASO) {
            self::assertStringNotContainsString('APPROVED BY', $text);
            self::assertSame(1, preg_match('/REVIEWED BY.*?Test User(.*?)Lab Comments/s', $text, $m));
            self::assertDoesNotMatchRegularExpression('/\d{4}/', $m[1], 'no review date');
            return;
        }
        self::assertMatchesRegularExpression('/Result Approved :\s+Date :\s+NP = /', $text);
    }

    /** @return array<string, array{int}> */
    public static function formsWithLam(): array
    {
        return ['South Sudan' => [SOUTH_SUDAN], 'Sierra Leone' => [SIERRA_LEONE]];
    }

    /**
     * The TB LAM result prints from its own column, beside the final
     * interpretation. A sample saved before that column existed holds the LAM
     * result's id as its result, and still prints it as the LAM result.
     */
    #[RunInSeparateProcess]
    #[DataProvider('formsWithLam')]
    public function testTheLamResultPrints(int $form): void
    {
        $this->formReady($form);
        LegacyAppHarness::db()->rawQuery("UPDATE form_tb SET result = '3' WHERE tb_id = 2");
        $pdf = $this->tbPdf();

        self::assertMatchesRegularExpression(
            '/TB LAM RESULT : Positive\s+FINAL INTERPRETATION : positive/',
            self::pageText($pdf, 1)
        );
        self::assertStringContainsString('TB LAM RESULT : Negative', self::pageText($pdf, 2));
        self::assertStringNotContainsString('FINAL INTERPRETATION', self::pageText($pdf, 2));
    }

    /** The facility's own state and county, and the lab's own phone number, or none. */
    #[RunInSeparateProcess]
    #[DataProvider('formsWithLam')]
    public function testPlacesAndPhoneAreTheSamplesOwn(int $form): void
    {
        $this->formReady($form);
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE facility_details SET facility_state = 'Lakes', facility_district = 'Cueibet'
            WHERE facility_id IN (SELECT facility_id FROM form_tb)");
        $db->rawQuery('UPDATE facility_details SET facility_mobile_numbers = NULL WHERE facility_id = 5');
        $text = self::pageText($this->tbPdf(), 1);

        self::assertMatchesRegularExpression('/Lakes\s+Cueibet/', $text);
        self::assertStringNotContainsString('EQUATORIA', $text);
        self::assertStringNotContainsString('Telephone', $text);
    }

    /** On the STS, the print log names a sample by the code the STS gave it, too. */
    #[RunInSeparateProcess]
    public function testThePrintLogNamesTheSampleByItsStsCode(): void
    {
        $this->formReady(BURKINA_FASO, ['remote_sample' => 'yes']);
        $_SESSION['instance']['type'] = 'remoteuser';
        $_SESSION['accessType'] = 'collection-site';
        $this->tbPdf();

        $events = array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT action FROM activity_log WHERE event_type = 'print-result' ORDER BY log_id"
        ), 'action');
        self::assertSame('Test User printed the TB result of sample TB-TEST-0001 / R-TB-TEST-0001', $events[0]);
        self::assertSame('Test User printed the TB result of sample TB-TEST-0002 / R-TB-TEST-0002', $events[1]);
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testDraftMarkFollowsEachSample(int $form): void
    {
        $this->formReady($form);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = 'sample_code,patient_address' WHERE name = 'r_mandatory_fields'"
        );
        $pdf = $this->tbPdf();

        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 has every field');
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 lacks its address');
    }

    /**
     * Boots the app for a print on $form. The testing lab has a phone number,
     * and sample 1 has every field a form prints.
     *
     * @param array<string, ?string> $first changes to sample 1
     */
    private function formReady(int $form, array $first = []): void
    {
        $this->resultReady('tb', ['vl_form' => (string) $form], [1 => $first + [
            'reason_for_tb_test' => $form === SIERRA_LEONE
                ? '{"reason":{"follow-up":"yes"},"elaboration":{"follow-up":{"patient-mdr-no":"MDR-42"}}}'
                : '{"reason":{"diagnosis":"yes"},"elaboration":{"diagnosis":{"MDR-TB":"yes"}}}',
            'request_created_by' => '1', 'tb_lam_result' => '4', 'patient_address' => '12 River Road',
            'requesting_clinician' => 'Dr Deng', 'lab_tech_comments' => 'Repeat in two weeks',
            'patient_weight' => '61.5', 'is_displaced_population' => 'no', 'is_referred_by_community_actor' => 'yes',
        ]]);
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE facility_details SET facility_mobile_numbers = '0780000111' WHERE facility_id = 5");
        $db->rawQuery("UPDATE tb_tests SET actual_no = '7' WHERE tb_id = 1");
        $db->insert('tb_tests', ['tb_id' => 2, 'lab_id' => 5, 'test_result' => 'Scanty', 'actual_no' => '3']);
    }

    /** Prints the samples formReady() made, and returns the PDF. */
    private function tbPdf(): string
    {
        $answer = $this->resultPrint('tb');
        $file = DownloadTokenUtility::resolve($answer, $reason);
        self::assertNotNull($file, "the print answered '$answer' ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }
}
