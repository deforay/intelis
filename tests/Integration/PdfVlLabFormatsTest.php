<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsSigners;
use Tests\Support\PrintsVlResults;

use const COUNTRY\CAMEROON;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/** The VL result PDFs of the Cameroon and PNG forms, and of the CRESAR report format a lab can pick. */
#[Group('poppler')]
final class PdfVlLabFormatsTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsSigners;
    use PrintsVlResults;

    private const string CRESAR = 'CRESAR';
    private const string TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/vl-result-cameroon-cresar-tcpdf.json';

    public static function pdfProvider(): array
    {
        return ['VL result, Cameroon CRESAR report format' => ['vl-result-cameroon-cresar']];
    }

    /** @return array<string, array{int|string}> */
    public static function forms(): array
    {
        return ['Cameroon' => [CAMEROON], 'CRESAR' => [self::CRESAR], 'PNG' => [PNG]];
    }

    /** The code and names print decrypted, each stored value prints as text, and the age is the one the form prints. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testStoredValuesPrintAsTheTextTheyHold(int|string $form): void
    {
        // Sample 1 is collected on 20 September 2026, and prints on 1 October. CRESAR
        // prints the age on the day of the print, the others the age at collection.
        $age = $form === self::CRESAR ? '36 years' : '35 years';
        $this->formReady($form, ['lab_tech_comments' => '<b>B</b> <title>hidden?', 'patient_dob' => '1990-09-25']);
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', [
            'is_encrypted' => 'yes', 'patient_art_no' => CommonService::encrypt('ART-9', $key),
            'patient_first_name' => CommonService::encrypt('Hidden', $key),
            'patient_last_name' => CommonService::encrypt('Person', $key),
        ]);
        $pdf = $this->vlPdf('1');
        $text = self::pageText($pdf, 1);

        foreach (['ART-9', 'Hidden', 'Person', $age, '<b>B</b> <title>hidden?', 'An Approver'] as $value) {
            self::assertStringContainsString($value, $text);
        }
        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
    }

    /**
     * The form, the fields a report must have, and if it prints as a draft.
     *
     * @return iterable<string, array{int|string, string, bool}>
     */
    public static function mandatoryFields(): iterable
    {
        foreach (self::forms() as $name => [$form]) {
            yield "$name, all there" => [$form, 'patient_art_no,sample_code', false];
            yield "$name, one missing" => [$form, 'sample_code,patient_mobile_number', true];
        }
    }

    /** A report without a field the country asks for prints as a draft. */
    #[RunInSeparateProcess]
    #[DataProvider('mandatoryFields')]
    public function testAMissingMandatoryFieldMakesADraft(int|string $form, string $fields, bool $draft): void
    {
        $this->formReady($form, ['patient_mobile_number' => null], ['r_mandatory_fields' => $fields]);
        $pdf = $this->vlPdf('1');

        self::assertStringContainsString('PT-0001', self::pageText($pdf, 1));
        self::assertSame($draft, str_contains(self::watermarkText($pdf, 1), 'DRAFT'));
    }

    /** @return array<string, array{string, string}> how the country prints a name, and the row that prints */
    public static function nameSettings(): array
    {
        return [
            'whole' => ['fullname', '/PATIENT NAME +MOBILE NO\. +AGE\s+Hidden Person +555 0100 +36 years/'],
            'hidden' => ['hidename', '/MOBILE NO\. +AGE +SEX\s+555 0100 +36 years +Female/'],
            'in two parts' => ['flname', '/FIRST NAME +PATIENT LAST NAME +MOBILE NO\.\s+Hidden +Person +555 0100/'],
        ];
    }

    /** The code prints decrypted in each name setting. A hidden name never prints. */
    #[RunInSeparateProcess]
    #[DataProvider('nameSettings')]
    public function testEachNameSettingPrintsTheCodeDecrypted(string $setting, string $row): void
    {
        $this->formReady(PNG, ['patient_mobile_number' => '555 0100'], ['patient_name_pdf' => $setting]);
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', [
            'is_encrypted' => 'yes', 'patient_art_no' => CommonService::encrypt('ART-9', $key),
            'patient_first_name' => CommonService::encrypt('Hidden', $key),
            'patient_last_name' => CommonService::encrypt('Person', $key),
        ]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringContainsString('ART-9', $text);
        self::assertMatchesRegularExpression($row, $text);
        self::assertSame($setting !== 'hidename', str_contains($text, 'Person'));
    }

    /** @return iterable<string, array{int|string, ?string, int}> the form, the rejected flag and the status */
    public static function rejections(): iterable
    {
        foreach (self::forms() as $name => [$form]) {
            yield "$name, the flag alone" => [$form, 'yes', ACCEPTED];
            yield "$name, the status alone" => [$form, null, REJECTED];
        }
    }

    /** A rejected sample says so, and why, and never prints a result it still holds. One with no result has no page. */
    #[RunInSeparateProcess]
    #[DataProvider('rejections')]
    public function testRejectedSamplePrintsItsRejection(int|string $form, ?string $flag, int $status): void
    {
        $this->formReady($form, [
            'result' => '98765', 'result_value_log' => '4.99', 'is_sample_rejected' => $flag,
            'result_status' => $status, 'reason_for_sample_rejection' => '1',
        ], ['vl_display_log_result' => 'yes']);
        $db = LegacyAppHarness::db();
        $db->whereEq('vl_sample_id', 2);
        $db->update('form_vl', ['result' => null]);
        $pdf = $this->vlPdf();
        $text = self::pageText($pdf, 1);

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertStringNotContainsString('98765', $text);
        self::assertStringNotContainsString('4.99', $text);
        // CRESAR leaves the result's box empty
        self::assertSame($form !== self::CRESAR, preg_match('/copies.mL\) +: +Rejected/', $text) === 1);
        self::assertStringContainsString('Volume <1ml', $text);
    }

    /** With no reason recorded, the report still says the sample is rejected. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testARejectionWithNoReasonStillPrints(int|string $form): void
    {
        $this->formReady($form, [
            'result' => null, 'is_sample_rejected' => 'yes', 'result_status' => REJECTED,
            'reason_for_sample_rejection' => null,
        ]);

        self::assertMatchesRegularExpression('/: +Rejected\s/', self::pageText($this->vlPdf('1'), 1));
    }

    /**
     * The form, the result, its stored log, and the log that prints.
     *
     * @return iterable<string, array{int|string, string, ?string, string}>
     */
    public static function logs(): iterable
    {
        foreach (['Cameroon' => CAMEROON, 'CRESAR' => self::CRESAR] as $name => $form) {
            yield "$name, of the result, as measured" => [$form, '1250', '3.24', '3.24'];
            yield "$name, of another result" => [$form, '1250', '5.90', '3.1'];
            yield "$name, not stored" => [$form, '1250', null, '3.1'];
            yield "$name, of a result with a fraction" => [$form, '11.4', null, '1.06'];
            yield "$name, of words" => [$form, 'Target Not Detected', '1.30', ''];
        }
    }

    /** The log is the result's own. One stored for another result never prints. */
    #[RunInSeparateProcess]
    #[DataProvider('logs')]
    public function testTheLogIsTheResultsOwn(int|string $form, string $result, ?string $log, string $expected): void
    {
        $this->formReady(
            $form,
            ['result' => $result, 'result_value_log' => $log],
            ['vl_display_log_result' => 'yes']
        );
        $text = self::pageText($this->vlPdf('1'), 1);

        $label = $form === CAMEROON ? 'Log Value' : 'Results \(log\)';
        if ($expected === '') {
            self::assertStringNotContainsString('1.3', $text);
            // CRESAR keeps the label of an empty box
            self::assertSame($form === self::CRESAR, preg_match("/$label/", $text) === 1);
        } else {
            self::assertMatchesRegularExpression("/$label +: +" . preg_quote($expected, '/') . '0?\s/', $text);
        }
    }

    /** The key follows the limit the country sets. */
    #[RunInSeparateProcess]
    #[DataProvider('formsWithAKey')]
    public function testTheKeyFollowsTheCountrysLimit(int $form): void
    {
        $this->formReady($form, [], ['viral_load_threshold_limit' => '400']);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringContainsString('VL < 400 copies/mL: Continue', $text);
        self::assertStringContainsString('VL >= 400 copies/mL: Clinical', $text);
    }

    /** @return array<string, array{int}> */
    public static function formsWithAKey(): array
    {
        return ['Cameroon' => [CAMEROON], 'PNG' => [PNG]];
    }

    /** The instrument's own text takes the note's place. It keeps its formatting, and loads no picture. */
    #[RunInSeparateProcess]
    public function testTheInstrumentsTextTakesTheNotesPlace(): void
    {
        $this->formReady(CAMEROON, ['instrument_id' => 'text-1']);
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'text-1', 'machine_name' => 'Platform T', 'status' => 'active',
            'additional_text' => '<p>Limit <b>20</b> copies<img src="/uploads/logo/test-logo.png"></p>',
        ]);
        $pdf = $this->vlPdf('1');
        $text = self::pageText($pdf, 1);

        self::assertStringContainsString('Limit 20 copies', $text);
        self::assertStringNotContainsString('Detection Limit', $text);
        // The header's logo, and the approver's signature
        self::assertCount(2, $this->imageHashes($pdf, 1));
    }

    #[RunInSeparateProcess]
    public function testCameroonPrintsThePageNumberAndTheApproval(): void
    {
        $this->formReady(CAMEROON);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringContainsString('Page 1 of 1', $text);
        self::assertMatchesRegularExpression('/\sAPPROVED BY\s+SIGNATURE\s+DATE\s+An Approver\s/', $text);
    }

    /** A lab turns off the page number and the approval. */
    #[RunInSeparateProcess]
    public function testCameroonFollowsTheLabsSettings(): void
    {
        $this->formReady(CAMEROON);
        $this->labSettings(['display_page_number_in_footer' => 'no', 'display_signature_table' => 'no']);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringNotContainsString('Page 1', $text);
        self::assertStringNotContainsString('An Approver', $text);
        self::assertStringContainsString('A Reviewer', $text);
    }

    /** @return array<string, array{int|string}> */
    public static function formsOnALetterhead(): array
    {
        return ['Cameroon' => [CAMEROON], 'CRESAR' => [self::CRESAR]];
    }

    /** The lab's letterhead takes the header's place. */
    #[RunInSeparateProcess]
    #[DataProvider('formsOnALetterhead')]
    public function testTheReportPrintsOnTheLabsLetterhead(int|string $form): void
    {
        $this->formReady($form);
        $this->labSettings(['report_template' => 'letterhead.pdf']);
        $file = UPLOAD_PATH . '/labs/5/report-template/letterhead.pdf';
        MiscUtility::makeDirectory(dirname($file), 0777, true);
        file_put_contents($file, (new MpdfRenderer())->render(new PrintDocument(body: 'OWN LETTERHEAD')));
        $this->files[] = $file;
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertSame(1, substr_count($text, 'OWN LETTERHEAD'));
        self::assertStringNotContainsString('PATIENT REPORT', $text, 'no other header');
        self::assertStringContainsString('PT-0001', $text);
    }

    /** One person who reviewed and approved a result signs once. */
    #[RunInSeparateProcess]
    #[DataProvider('forms')]
    public function testOnePersonSignsOnce(int|string $form): void
    {
        $this->formReady($form, ['result_reviewed_by' => '3', 'tested_by' => null]);

        self::assertSame(1, substr_count(self::pageText($this->vlPdf('1'), 1), 'An Approver'));
    }

    /**
     * The lab keeps this format as it is: each line and cell stays where the
     * TCPDF print put it. Sample 1 holds every value, 2 and 4 few, and 5 is rejected.
     */
    #[RunInSeparateProcess]
    public function testCresarKeepsItsFormat(): void
    {
        $this->formReady(self::CRESAR, [
            'health_insurance_code' => 'HI-7', 'patient_mobile_number' => '555 0100', 'cv_number' => 'CV-12',
            'request_clinician_name' => 'Dr Example', 'request_clinician_phone_number' => '555 0111',
            'treatment_initiated_date' => '2020-02-03', 'vl_test_platform' => 'Platform A',
            'result_modified' => 'yes', 'last_modified_datetime' => '2026-10-01 09:00:00',
            'result_value_log' => '3.10', 'lab_tech_comments' => 'Seen twice',
        ]);
        $db = LegacyAppHarness::db();
        $db->whereEq('facility_name', 'Hillside Clinic');
        $db->update('facility_details', ['facility_state' => 'North']);
        $pdf = $this->vlPdf('1,2,4,5');

        $this->assertKeepsTcpdfLayout($pdf, self::TCPDF_LAYOUT);
        self::assertGreaterThan(20, substr_count(self::pageText($pdf, 1), ' : '));
    }

    /** @param array<string, string> $settings what the lab set for its own reports */
    private function labSettings(array $settings): void
    {
        LegacyAppHarness::db()->rawQuery(
            'UPDATE facility_details SET facility_attributes = ? WHERE facility_id = 5',
            [json_encode($settings)]
        );
    }

    /**
     * Sample 1, reviewed and approved by two people with signatures.
     *
     * @param array<string, mixed> $first
     * @param array<string, string> $config
     */
    private function formReady(int|string $form, array $first = [], array $config = []): void
    {
        $country = $form === self::CRESAR ? CAMEROON : $form;
        $this->resultReady('vl', ['vl_form' => (string) $country] + $config, [1 => $first + [
            'result_reviewed_by' => '2', 'result_approved_by' => '3',
        ]]);
        $this->addSigner('2', 'A Reviewer');
        $this->addSigner('3', 'An Approver');
        if ($form === self::CRESAR) {
            LegacyAppHarness::db()->rawQuery(
                'UPDATE facility_details SET report_format = ?',
                [json_encode(['vl' => 'pdf/result-pdf-cameroon-cresar.php'])]
            );
        }
    }
}
