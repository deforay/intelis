<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsSigners;
use Tests\Support\PrintsVlResults;

use const COUNTRY\SIERRA_LEONE;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * The VL result PDFs of the Sierra Leone form, printed from their HTML with
 * TCPDF's layout (see KeepsTcpdfLayout). In the layout file, the age has its
 * unit, which TCPDF's print left out.
 */
#[Group('poppler')]
final class PdfVlSierraLeoneTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsSigners;
    use PrintsVlResults;

    private const string TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/vl-result-sierra-leone-tcpdf.json';

    public static function pdfProvider(): array
    {
        return ['VL result, Sierra Leone form' => ['vl-result-sierra-leone']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->formReady();
        $pdf = $this->vlPdf();
        $this->assertKeepsTcpdfLayout($pdf, self::TCPDF_LAYOUT);
        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
    }

    /** @return array<string, array{string, string}> the stored result, and what prints */
    public static function results(): array
    {
        return [
            'a number' => ['1250', '1250'], 'with a fraction' => ['28.6', '29'],
            'below 40, as filtered' => ['&lt;40', '<40'], 'zero' => ['0', '0'],
            'not detected' => ['Target Not Detected', 'Target Not Detected'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('results')]
    public function testTheResultPrints(string $result, string $expected): void
    {
        $this->formReady(['result' => $result]);

        self::assertMatchesRegularExpression(
            "/copies.mL\) +: +$expected\s+TEST PLATFORM/",
            self::pageText($this->vlPdf('1'), 1)
        );
    }

    /** @return array<string, array{?string, int, ?string}> the rejected flag, the status, and the result still held */
    public static function rejections(): array
    {
        return [
            'both' => ['yes', REJECTED, null], 'the flag alone' => ['yes', ACCEPTED, null],
            'the status alone' => [null, REJECTED, null], 'with a result' => ['yes', REJECTED, '1250'],
        ];
    }

    /** A rejected sample says so, and why, with no tester. One with no result has no page. */
    #[RunInSeparateProcess]
    #[DataProvider('rejections')]
    public function testRejectedSamplePrintsItsRejection(?string $flag, int $status, ?string $result): void
    {
        $this->formReady([
            'result' => $result, 'result_value_log' => '3.1', 'is_sample_rejected' => $flag, 'result_status' => $status,
            'reason_for_sample_rejection' => '1', 'recommended_corrective_action' => '1',
        ]);
        $db = LegacyAppHarness::db();
        $db->insert('r_recommended_corrective_actions', [
            'recommended_corrective_action_id' => 1, 'recommended_corrective_action_name' => 'Collect <2 tubes again',
            'test_type' => 'vl', 'status' => 'active',
        ]);
        $db->whereEq('vl_sample_id', 2);
        $db->update('form_vl', ['result' => null]);
        $pdf = $this->vlPdf();
        $text = self::pageText($pdf, 1);

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertStringNotContainsString('1250', $text);
        self::assertMatchesRegularExpression('/copies.mL\) +: +Rejected\s+'
            . 'Rejection Reason +: +Volume <1ml\s+'
            . 'Recommended Corrective Action +: +Collect <2 tubes again/', $text);
        self::assertMatchesRegularExpression('/SAMPLE REJECTION STATUS.*\n+\s*Rejected /', $text);
        self::assertStringNotContainsString('TESTED BY', $text);
    }

    /** The face and the key follow the limit the country sets. */
    #[RunInSeparateProcess]
    public function testTheFaceAndKeyFollowTheCountrysLimit(): void
    {
        $this->formReady(['result' => '400'], [
            'viral_load_threshold_limit' => '400', 'show_smiley' => 'yes',
        ]);
        $this->withFaces(function (): void {
            // With the frown alone, the result's own face and its line in the key print one.
            unlink(WEB_ROOT . '/assets/img/smiley_smile.png');
            unlink(WEB_ROOT . '/assets/img/cross.png');
            $pdf = $this->vlPdf('1');
            $text = self::pageText($pdf, 1);

            self::assertStringContainsString('VL < 400 copies/mL: Good!!', $text);
            self::assertStringContainsString('VL >= 400 copies/mL: Engage', $text);
            self::assertSame(2, self::faces($pdf));
        });
    }

    /** The range comes from the instrument, not from its make. An Abbott machine always printed 839 to 10 million. */
    #[RunInSeparateProcess]
    public function testTheDetectionRangeComesFromTheInstrument(): void
    {
        $this->formReady();
        $db = LegacyAppHarness::db();
        $db->insert('instruments', [
            'instrument_id' => 'range-1', 'machine_name' => 'Abbott R', 'lower_limit' => 20,
            'higher_limit' => 10000000, 'status' => 'active',
        ]);
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', ['instrument_id' => 'range-1']);
        $db->whereEq('vl_sample_id', 2);
        $db->update('form_vl', ['vl_test_platform' => 'Abbott m2000']);
        $pdf = $this->vlPdf();

        self::assertMatchesRegularExpression(
            '/TEST PLATFORM +: +Abbott R\s+LINEAR DETECTION RANGE +: +20 - 10000000 copies.mL/',
            self::pageText($pdf, 1)
        );
        self::assertStringContainsString('Abbott m2000', self::pageText($pdf, 2));
        self::assertStringNotContainsStringIgnoringCase('Detection Range', self::pageText($pdf, 2));
    }

    /** @return array<string, array{string, bool}> */
    public static function trainingModes(): array
    {
        return ['on' => ['yes', true], 'off' => ['no', false]];
    }

    #[RunInSeparateProcess]
    #[DataProvider('trainingModes')]
    public function testTrainingModePrintsItsText(string $mode, bool $prints): void
    {
        $this->formReady([], ['training_mode' => $mode, 'training_mode_text' => 'Training <only>']);

        self::assertSame($prints, str_contains(self::pageText($this->vlPdf('1'), 1), 'TRAINING <ONLY>'));
    }

    /** Four signers, each with their own signature, fit on the page. A date nobody recorded prints blank. */
    #[RunInSeparateProcess]
    public function testSignersSignWithTheirOwnSignatures(): void
    {
        $this->formReady([
            'tested_by' => '5', 'result' => '1250',
            'result_reviewed_by' => '2', 'result_reviewed_datetime' => null,
            'revised_by' => '3', 'revised_on' => '2026-10-01 09:00:00',
            'result_approved_by' => '4', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ]);
        $signatures = [];
        $signers = ['5' => 'A Tester', '2' => 'First Reviewer', '3' => 'A Reviser', '4' => 'An Approver'];
        foreach ($signers as $id => $name) {
            $signatures[] = $this->addSigner((string) $id, $name);
        }
        $pdf = $this->vlPdf();

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertSame($signatures, array_values(array_intersect($this->imageHashes($pdf, 1), $signatures)));
        self::assertMatchesRegularExpression(
            '/\sTESTED BY\s+SIGNATURE\s+DATE\s+A Tester\s+30-Sep-2026 11:00\s+'
                . 'REVIEWED BY\s+SIGNATURE\s+DATE\s+First Reviewer\s+'
                . 'REPORT REVISED BY\s+SIGNATURE\s+DATE\s+'
                . 'A Reviser\s+01-Oct-2026\s+APPROVED BY\s+SIGNATURE\s+DATE\s+An Approver\s+30-Sep-2026 15:00/',
            self::pageText($pdf, 1)
        );
    }

    /** @return array<string, array{?string, ?string, bool}> a signer, a date, and if the two sign */
    public static function instrumentSigners(): array
    {
        return [
            'with a date' => [null, '2026-09-30 15:00:00', true], 'with no date' => [null, null, false],
            'in place of a signer nobody here knows' => ['99', '2026-09-30 15:00:00', false],
        ];
    }

    /** The instrument's signers sign only a review and an approval that have a date and no signer. */
    #[RunInSeparateProcess]
    #[DataProvider('instrumentSigners')]
    public function testTheInstrumentsSignersNeedADate(?string $recorded, ?string $date, bool $sign): void
    {
        $this->formReady([
            'instrument_id' => 'signers-1',
            'result_reviewed_by' => $recorded, 'result_reviewed_datetime' => $date,
            'result_approved_by' => $recorded, 'result_approved_datetime' => $date,
        ]);
        $signatures = [$this->addSigner('2', 'Usual Reviewer'), $this->addSigner('3', 'Usual Approver')];
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'signers-1', 'machine_name' => 'Platform S', 'status' => 'active',
            'reviewed_by' => '{"vl": "2"}', 'approved_by' => '{"vl": "3"}',
        ]);
        $pdf = $this->vlPdf('1');
        $text = self::pageText($pdf, 1);

        $printed = array_values(array_intersect($this->imageHashes($pdf, 1), $signatures));
        self::assertSame($sign ? $signatures : [], $printed);
        self::assertStringContainsString('Platform S', $text);
        self::assertSame($sign ? 1 : 0, substr_count($text, 'Usual Reviewer'));
        self::assertSame($sign ? 1 : 0, substr_count($text, 'Usual Approver'));
    }

    /** Encrypted details print decrypted, a stored value prints as text, and the age is the one at collection. */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsTheTextTheyHold(): void
    {
        // Sample 1 is collected on 20 September 2026, and prints on 1 October.
        $this->formReady(['lab_tech_comments' => '<b>B</b> <title>hidden?', 'patient_dob' => '1990-09-25']);
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', [
            'is_encrypted' => 'yes', 'patient_art_no' => CommonService::encrypt('ART-9', $key),
        ]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertMatchesRegularExpression('/\sART-9\s.*35 years +25-Sep-1990/', $text);
        self::assertStringContainsString('<b>B</b> <title>hidden?', $text);
        self::assertStringContainsString('Printed on', $text, 'nothing after the value goes missing');
    }

    /** Sample 1 holds every value the form prints but a reviser. */
    private function formReady(array $first = [], array $config = []): void
    {
        $this->resultReady('vl', ['vl_form' => (string) SIERRA_LEONE] + $config, [1 => $first + [
            'request_clinician_name' => 'Dr Example', 'request_clinician_phone_number' => '555 0111',
            'vl_test_platform' => 'Platform A', 'is_sample_rejected' => 'no', 'result_value_log' => '3.10',
            'is_patient_breastfeeding' => 'no', 'is_patient_pregnant' => 'yes', 'lab_tech_comments' => 'Seen twice',
        ]]);
        $db = LegacyAppHarness::db();
        $db->whereEq('facility_name', 'Hillside Clinic');
        $db->update('facility_details', [
            'facility_code' => 'HC-01', 'facility_state' => 'North', 'facility_emails' => 'clinic@example.org',
        ]);
    }
}
