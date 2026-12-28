<?php

declare(strict_types=1);

namespace Tests\Integration;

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

use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * The VL result PDFs of the South Sudan form, printed from their HTML with
 * TCPDF's layout (see KeepsTcpdfLayout). The layout file differs from TCPDF's
 * print where the report changed on purpose: the clinic's email prints below its
 * label, an unknown detection range does not print, the age has its unit, and
 * stored codes start with a capital.
 */
#[Group('poppler')]
final class PdfVlSouthSudanTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsSigners;
    use PrintsVlResults;

    private const string TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/vl-result-south-sudan-tcpdf.json';

    public static function pdfProvider(): array
    {
        return ['VL result, South Sudan form' => ['vl-result-south-sudan']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->formReady();
        $pdf = $this->vlPdf();
        $this->assertKeepsTcpdfLayout($pdf, self::TCPDF_LAYOUT);
    }

    /** @return array<string, array{array<string, ?string>, string}> what sample 1 holds, and what prints */
    public static function results(): array
    {
        $high = 'Clinical Interpretation +: +High Viral Load';
        $low = 'Clinical Interpretation +: +Low Viral Load';
        return [
            'the stored log' => [
                ['result' => '1250', 'result_value_log' => '3.1'], "/: +1250\s+Log Value +: +3\.1\s+$high/",
            ],
            'the log of the number' => [
                ['result' => '1250', 'result_value_log' => null], "/: +1250\s+Log Value +: +3\.10\s+$high/",
            ],
            'below 40, as filtered' => [
                ['result' => '&lt;40', 'result_value_log' => null], "/: +<40\s+Log Value +: +1\.60\s+$low/",
            ],
            'not detected, with no log row' => [
                ['result' => 'Target Not Detected', 'result_value_log' => null], "/: +Target Not Detected\s+$low/",
            ],
            'zero, with no log row' => [['result' => '0', 'result_value_log' => '0.0'], "/: +0\s+$low/"],
        ];
    }

    /** @param array<string, ?string> $sample */
    #[RunInSeparateProcess]
    #[DataProvider('results')]
    public function testTheResultPrintsWithItsLogAndMeaning(array $sample, string $expected): void
    {
        $this->formReady($sample);

        self::assertMatchesRegularExpression($expected, self::pageText($this->vlPdf('1'), 1));
    }

    /** @return array<string, array<int, ?string>> the platform, stored log, result, print, import file and instrument ID */
    public static function alinityResults(): array
    {
        $below = '/: +Below Detection Level\s+Log Value +: +0\s+Clinical Interpretation +: +Low Viral Load/';
        return [
            'not detected' => ['Abbott Alinity M', null, 'Target Not Detected', $below],
            'below detection level' => ['Abbott Alinity M', null, 'Below Detection Level', $below],
            'below the limit, as filtered' => ['Abbott Alinity M', '2.6', '&lt; 400', $below],
            'a count below the limit' => ['Abbott Alinity M', '2.54', '350', $below],
            'an Alinity named Abbott' => [
                'Abbott', null, 'HIV-1 Not Detected', $below, 'abbott-alinity-m.php',
            ],
            'an instrument matched by name alone' => [
                'Abbott', null, 'Target Not Detected', '/: +Target Not Detected\s+Clinical Interpretation/',
                'abbott-alinity-m.php', null,
            ],
            'the limit itself' => ['Abbott Alinity M', '2.6', '400', '/: +400\s+Log Value +: +2\.6\s/'],
            'another platform' => [
                'Platform B', null, 'Target Not Detected', '/: +Target Not Detected\s+Clinical Interpretation/',
            ],
        ];
    }

    /** An Alinity result below its range prints in the country's words, with a log of 0. */
    #[RunInSeparateProcess]
    #[DataProvider('alinityResults')]
    public function testAnAlinityResultBelowItsRange(
        string $platform,
        ?string $log,
        string $result,
        string $expected,
        ?string $importFile = null,
        ?string $instrumentId = 'range-2'
    ): void {
        $this->formReady([
            'result' => $result, 'result_value_log' => $log, 'instrument_id' => $instrumentId,
            'vl_test_platform' => $platform,
        ]);
        LegacyAppHarness::db()->insert('instruments', [
            'instrument_id' => 'range-2', 'machine_name' => $platform, 'lower_limit' => 400,
            'higher_limit' => 10000000, 'status' => 'active', 'import_machine_file_name' => $importFile,
        ]);

        self::assertMatchesRegularExpression($expected, self::pageText($this->vlPdf('1'), 1));
    }

    /** @return array<string, array{?string, int, ?string}> the rejected flag, the status, and the result still held */
    public static function rejections(): array
    {
        return [
            'both' => ['yes', REJECTED, null], 'the flag alone' => ['yes', ACCEPTED, null],
            'the status alone' => [null, REJECTED, null], 'with a result' => ['yes', REJECTED, '1250'],
        ];
    }

    /** A rejected sample says so, and why, with no log, meaning or tester. One with no result has no page. */
    #[RunInSeparateProcess]
    #[DataProvider('rejections')]
    public function testRejectedSamplePrintsItsRejection(?string $flag, int $status, ?string $result): void
    {
        $this->formReady([
            'result' => $result, 'result_value_log' => '3.1', 'is_sample_rejected' => $flag, 'result_status' => $status,
            'reason_for_sample_rejection' => '1',
        ], ['h_vl_msg' => 'High message', 'l_vl_msg' => 'Low message']);
        $db = LegacyAppHarness::db();
        $db->whereEq('vl_sample_id', 2);
        $db->update('form_vl', ['result' => null]);
        $pdf = $this->vlPdf();
        $text = self::pageText($pdf, 1);

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertStringNotContainsString('1250', $text);
        self::assertMatchesRegularExpression('/copies.mL\) +: +Rejected\s+Rejection Reason +: +Volume <1ml/', $text);
        self::assertMatchesRegularExpression('/SAMPLE REJECTION STATUS.*\n+\s*Rejected /', $text);
        foreach (['Log Value', 'Clinical Interpretation', 'message', 'TESTED BY'] as $absent) {
            self::assertStringNotContainsString($absent, $text);
        }
    }

    /** The message, the face and the key all follow the limit the country sets. */
    #[RunInSeparateProcess]
    public function testTheMessageAndFaceFollowTheCountrysLimit(): void
    {
        $this->formReady(['result' => '400'], [
            'viral_load_threshold_limit' => '400', 'show_smiley' => 'yes',
            'l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message',
        ]);
        $this->withFaces(function (): void {
            // With the frown alone, the result's own face and its line in the key print one.
            unlink(WEB_ROOT . '/assets/img/smiley_smile.png');
            unlink(WEB_ROOT . '/assets/img/cross.png');
            $pdf = $this->vlPdf('1');
            $text = self::pageText($pdf, 1);

            self::assertStringContainsString('High message', $text);
            self::assertStringContainsString('VL < 400 copies/mL: Continue', $text);
            self::assertStringContainsString('VL >= 400 copies/mL: Clinical', $text);
            self::assertSame(2, self::faces($pdf));
        });
    }

    /** The instrument's detection range prints when the instrument has one. */
    #[RunInSeparateProcess]
    public function testTheDetectionRangeComesFromTheInstrument(): void
    {
        $this->formReady();
        $db = LegacyAppHarness::db();
        $db->insert('instruments', [
            'instrument_id' => 'range-1', 'machine_name' => 'Platform R', 'lower_limit' => 20,
            'higher_limit' => 10000000, 'status' => 'active',
        ]);
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', ['instrument_id' => 'range-1']);
        $pdf = $this->vlPdf();

        self::assertMatchesRegularExpression(
            '/TEST PLATFORM +LINEAR DETECTION RANGE\s+Platform R +20 - 10000000 copies.mL/',
            self::pageText($pdf, 1)
        );
        self::assertStringNotContainsString('DETECTION RANGE', self::pageText($pdf, 2));
    }

    /** Four signers, each with their own signature, fit on the page. A date nobody recorded prints blank. */
    #[RunInSeparateProcess]
    public function testSignersSignWithTheirOwnSignatures(): void
    {
        $this->approvedStampReady();
        $this->formReady([
            'vl_test_platform' => 'Gene-Xpert', 'tested_by' => '5', 'result' => '1250',
            'result_reviewed_by' => '2', 'result_reviewed_datetime' => null,
            'revised_by' => '3', 'revised_on' => '2026-10-01 09:00:00',
            'result_approved_by' => '4', 'result_approved_datetime' => '2026-09-30 15:00:00',
        ], ['h_vl_msg' => 'High message']);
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
                . 'REVIEWED BY\s+SIGNATURE\s+DATE\s+First Reviewer\s+REPORT REVISED BY\s+SIGNATURE\s+DATE\s+'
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
        $this->approvedStampReady();
        $this->formReady([
            'vl_test_platform' => 'GeneXpert', 'instrument_id' => 'signers-1',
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

    /** @return array<string, array{array<string, ?string>, int, string}> the changes, the stamps, the last signer */
    public static function approvals(): array
    {
        $approved = 'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026 \d\d:\d\d\s+Lab Comments';
        return [
            'GeneXpert, approved' => [['vl_test_platform' => 'GeneXpert'], 1, $approved],
            'GeneXpert, no approval date' => [
                ['vl_test_platform' => 'GeneXpert', 'result_approved_datetime' => null], 0,
                'APPROVED BY\s+SIGNATURE\s+DATE\s+Test User\s+Lab Comments',
            ],
            'GeneXpert, no approver' => [
                ['vl_test_platform' => 'GeneXpert', 'result_approved_by' => null], 0,
                'REVIEWED BY\s+SIGNATURE\s+DATE\s+Test User\s+30-Sep-2026 \d\d:\d\d\s+Lab Comments',
            ],
            'another platform' => [[], 0, $approved],
        ];
    }

    /** The approved stamp needs an approver and a date. The date of the test does not stand in for it. */
    #[RunInSeparateProcess]
    #[DataProvider('approvals')]
    public function testAnApprovedResultIsStamped(array $sample, int $stamps, string $row): void
    {
        $this->approvedStampReady();
        $this->formReady($sample);
        $pdf = $this->vlPdf('1');

        self::assertMatchesRegularExpression("/$row/", self::pageText($pdf, 1));
        // The harness copies the stamp's picture for the logo and each signature.
        $signatures = substr_count(self::pageText($pdf, 1), 'SIGNATURE');
        self::assertSame(1 + $signatures + $stamps, max(array_count_values($this->imageHashes($pdf, 1))));
    }

    /** The laboratory's own stamp prints on each page, and moves nothing. */
    #[RunInSeparateProcess]
    public function testTheLaboratorysStampPrints(): void
    {
        $this->formReady();
        $stamp = $this->addSigner('9', 'Nobody');
        $file = UPLOAD_PATH . '/stamps/hrl-stamp.png';
        MiscUtility::makeDirectory(dirname($file), 0777);
        rename(array_pop($this->files), $file);
        $this->files[] = $file;
        $pdf = $this->vlPdf();

        self::assertContains($stamp, $this->imageHashes($pdf, 1));
        self::assertContains($stamp, $this->imageHashes($pdf, 2));
        $this->assertKeepsTcpdfLayout($pdf, self::TCPDF_LAYOUT);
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
            'patient_first_name' => CommonService::encrypt('Hidden', $key),
        ]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertMatchesRegularExpression('/Hidden +ART-9\s/', $text);
        self::assertStringContainsString('35 years', $text);
        self::assertStringContainsString('<b>B</b> <title>hidden?', $text);
        self::assertStringContainsString('Printed on', $text, 'nothing after the value goes missing');
    }

    /** Sample 1 holds every value the form prints but a reviser. */
    private function formReady(array $first = [], array $config = []): void
    {
        $this->resultReady('vl', ['vl_form' => (string) SOUTH_SUDAN] + $config, [1 => $first + [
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
