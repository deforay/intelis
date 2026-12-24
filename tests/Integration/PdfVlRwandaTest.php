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
use Tests\Support\PrintsVlResults;

use const SAMPLE_STATUS\REJECTED;

/**
 * The VL result PDF of the Rwanda form, printed from its HTML with TCPDF's
 * layout (see KeepsTcpdfLayout). The layout file's ages and sexes are edited to
 * what the form prints now: "36 years" and "Female", for "36" and "female".
 * Sample 1 has 1250 copies.
 */
#[Group('poppler')]
final class PdfVlRwandaTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsVlResults;

    private const string TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/vl-result-rwanda-tcpdf.json';

    public static function pdfProvider(): array
    {
        return ['VL result, Rwanda form' => ['vl-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->resultReady('vl', [
            'patient_name_pdf' => 'fullname', 'show_smiley' => 'yes',
            'l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message',
        ], [1 => [
            'lab_tech_comments' => 'Checked twice', 'request_clinician_name' => 'Dr Example',
            'patient_mobile_number' => '0780000000', 'vl_test_platform' => 'Platform A',
            'last_viral_load_date' => '2025-09-01', 'last_viral_load_result' => '450',
        ]]);
        $pdf = $this->vlPdf();
        $this->assertKeepsTcpdfLayout($pdf, self::TCPDF_LAYOUT);
    }

    /** Each page prints its own sample. */
    #[RunInSeparateProcess]
    public function testEachPagePrintsItsOwnSample(): void
    {
        $this->resultReady('vl', sampleChanges: [1 => ['result' => '1250'], 2 => ['result' => '54321.6']]);
        $pdf = $this->vlPdf('2,1');

        self::assertSame(2, PdfFingerprint::of($pdf)['pages']);
        self::assertMatchesRegularExpression('/VL-TEST-0002.*PT-0002.*:\s+54322\s/s', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/VL-TEST-0001.*PT-0001.*:\s+1250\s/s', self::pageText($pdf, 2));
    }

    /** A rejected sample says so, and why, with no advice. A sample with no result and no rejection has no page. */
    #[RunInSeparateProcess]
    public function testRejectedSamplePrintsItsRejection(): void
    {
        $this->resultReady('vl', ['l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message'], [
            2 => ['result' => null],
        ]);
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_vl_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', [
            'result' => null, 'is_sample_rejected' => 'yes', 'result_status' => REJECTED,
            'reason_for_sample_rejection' => $reason,
        ]);
        $pdf = $this->vlPdf();

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertMatchesRegularExpression('/:\s+Rejected \(Volume <1ml\)/', self::pageText($pdf, 1));
        self::assertStringNotContainsString('message', self::pageText($pdf, 1));
    }

    /** @return array<string, array{string, string, string}> the result, the message and the picture it prints */
    public static function categories(): array
    {
        return [
            'below the limit' => ['300', 'Low message', 'smiley_smile.png'],
            'at the limit' => ['400', 'High message', 'smiley_frown.png'],
            'zero' => ['0', 'Low message', 'smiley_smile.png'],
        ];
    }

    /** The message, the face and the key all follow the limit the country sets. */
    #[RunInSeparateProcess]
    #[DataProvider('categories')]
    public function testTheMessageAndFaceFollowTheCountrysLimit(string $value, string $message, string $face): void
    {
        $this->resultReady('vl', [
            'viral_load_threshold_limit' => '400', 'show_smiley' => 'yes',
            'l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message',
        ], [1 => ['result' => $value]]);
        $this->withFaces(function () use ($message, $face): void {
            // Without the other face, only the result's own and its line in the key print one.
            $other = $face === 'smiley_smile.png' ? 'smiley_frown.png' : 'smiley_smile.png';
            unlink(WEB_ROOT . "/assets/img/$other");
            $pdf = $this->vlPdf('1');
            $text = self::pageText($pdf, 1);

            self::assertStringContainsString($message, $text);
            self::assertMatchesRegularExpression('/VL < 400 copies.mL: Continue on current regimen/', $text);
            self::assertMatchesRegularExpression('/VL >= 400 copies.mL: Clinical and counselling/', $text);
            self::assertSame(2, self::faces($pdf));
        });
    }

    /** @return array<string, array{array<string, string>, string, string}> the saved fields, the date and the result */
    public static function previousTests(): array
    {
        $none = ['last_viral_load_date' => null, 'last_viral_load_result' => null];
        return [
            'saved by the API' => [
                ['last_viral_load_date' => '2025-09-01', 'last_viral_load_result' => '450',
                    'last_vl_date_routine' => '2026-01-05', 'last_vl_result_routine' => '900'],
                '01-Sep-2025', '450',
            ],
            'a routine test' => [
                ['last_vl_date_routine' => '2026-01-05', 'last_vl_result_routine' => '900'] + $none,
                '05-Jan-2026', '900',
            ],
            'a repeat after adherence counselling' => [
                ['last_vl_date_failure_ac' => '2026-02-06', 'last_vl_result_failure_ac' => '<20'] + $none,
                '06-Feb-2026', '<20',
            ],
            'a suspected failure' => [
                ['last_vl_date_failure' => '2026-03-07', 'last_vl_result_failure' => 'tnd'] + $none,
                '07-Mar-2026', 'Target Not Detected',
            ],
            'a recency test' => [
                ['last_vl_date_recency' => '2026-04-08', 'last_vl_result_recency' => '77'] + $none,
                '08-Apr-2026', '77',
            ],
            'two reasons, the latest first' => [
                ['last_vl_date_routine' => '2026-05-09', 'last_vl_result_routine' => '11',
                    'last_vl_date_recency' => '2025-05-09', 'last_vl_result_recency' => '22'] + $none,
                '09-May-2026', '11',
            ],
            'two reasons, the latest last' => [
                ['last_vl_date_routine' => '2025-05-09', 'last_vl_result_routine' => '11',
                    'last_vl_date_recency' => '2026-05-09', 'last_vl_result_recency' => '22'] + $none,
                '09-May-2026', '22',
            ],
            'every reason filled in, the chosen one corrected' => [
                ['reason' => 'failure', 'last_vl_date_routine' => '2026-05-09', 'last_vl_result_routine' => '900',
                    'last_vl_date_failure_ac' => '2026-05-08', 'last_vl_result_failure_ac' => '450',
                    'last_vl_date_recency' => '2026-05-09', 'last_vl_result_recency' => '900'] + $none,
                '08-May-2026', '450',
            ],
            'the chosen reason holds nothing' => [
                ['reason' => 'Routine', 'last_vl_date_failure' => '2026-05-09', 'last_vl_result_failure' => '33']
                    + $none,
                '09-May-2026', '33',
            ],
            'a result with no date' => [['last_vl_result_failure' => '3100'] + $none, '', '3100'],
            'no previous test' => [$none, '', ''],
        ];
    }

    /** The request form saves the previous test under the reason for the new one. The report printed it blank. */
    #[RunInSeparateProcess]
    #[DataProvider('previousTests')]
    public function testThePreviousTestPrints(array $saved, string $date, string $value): void
    {
        $reason = $saved['reason'] ?? null;
        unset($saved['reason']);
        $this->resultReady('vl');
        $db = LegacyAppHarness::db();
        if ($reason !== null) {
            $saved['reason_for_vl_testing'] = $db->insert('r_vl_test_reasons', ['test_reason_name' => $reason]);
        }
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', $saved);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertMatchesRegularExpression(
            '/Date of Last VL Test\s+:[ \xC2\xA0]*' . preg_quote($date, '/') . '\s*\n/',
            $text
        );
        self::assertMatchesRegularExpression(
            '/previous viral load\(copies.mL\)\s+:[ \xC2\xA0]*' . preg_quote($value, '/') . '\s*\n/',
            $text
        );
    }

    /** With faces turned off, only the key prints them. */
    #[RunInSeparateProcess]
    public function testNoFacePrintsWhenTurnedOff(): void
    {
        $this->resultReady('vl', ['show_smiley' => 'no']);
        $this->withFaces(fn() => self::assertSame(2, self::faces($this->vlPdf('1'))));
    }

    /** @return array<string, array{string, string, ?string}> the setting, what prints, and what does not */
    public static function nameFormats(): array
    {
        return [
            'full name' => ['fullname', '/PATIENT NAME.*Hidden Person/s', null],
            'first name' => ['flname', '/PATIENT FIRST NAME.*Hidden/s', 'Person'],
            'no name' => ['hidename', '/MOBILE NO/', 'Hidden'],
        ];
    }

    /** An encrypted patient prints as the values they hold, in every name format. */
    #[RunInSeparateProcess]
    #[DataProvider('nameFormats')]
    public function testEncryptedPatientPrintsDecrypted(string $format, string $prints, ?string $hides): void
    {
        $this->resultReady('vl', ['patient_name_pdf' => $format]);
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
        self::assertMatchesRegularExpression($prints, $text);
        if ($hides !== null) {
            self::assertStringNotContainsString($hides, $text);
        }
    }

    /** A stored value prints as the text it holds, and nothing after it goes missing. */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsText(): void
    {
        $this->resultReady('vl', ['patient_name_pdf' => 'fullname'], [1 => [
            'patient_first_name' => '<b>B</b> {PAGENO}', 'result' => '&lt; 20',
            'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]]);
        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($this->vlPdf('1'), 1));

        self::assertStringContainsString('<b>B</b> {PAGENO}', $text);
        self::assertMatchesRegularExpression('/:\s+< 20\s/', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertStringContainsString('Printed on', $text);
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    public function testDraftMarkFollowsEachSample(): void
    {
        $this->resultReady('vl', ['r_mandatory_fields' => 'sample_code,lab_tech_comments'], [
            2 => ['lab_tech_comments' => 'Checked twice'],
        ]);
        $pdf = $this->vlPdf();

        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 1));
        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 2));
    }

    /** The QR code opens each page's own sample. A sample with no unique ID prints without one. */
    #[RunInSeparateProcess]
    public function testQrCodeOpensThePagesOwnSample(): void
    {
        $this->resultReady('vl', ['vl_report_qr_code' => 'yes'], [2 => ['unique_id' => null]]);
        $codes = self::qrCodes($this->vlPdf());

        $prefix = 'https://sts.example.org/vl/results/view.php?q=';
        self::assertStringStartsWith($prefix, $codes[1]);
        self::assertSame(
            'pdf-output-1&&&qr',
            CommonService::decryptViewQRCode(urldecode(substr($codes[1], strlen($prefix))))
        );
        self::assertSame('', $codes[2]);
    }

    /** A result with no approver prints the one its instrument names, and their signature. */
    #[RunInSeparateProcess]
    public function testReportPrintsTheInstrumentsApprover(): void
    {
        $this->resultReady('vl', sampleChanges: [
            1 => ['result_approved_by' => null, 'vl_test_platform' => 'Platform A'],
        ]);
        $signature = UPLOAD_PATH . '/users-signature/approver-signature.png';
        MiscUtility::makeDirectory(dirname($signature), 0777, true);
        copy(ROOT_PATH . '/public/assets/img/smiley_frown.png', $signature);
        $db = LegacyAppHarness::db();
        $db->insert('user_details', [
            'user_id' => '2', 'user_name' => 'Second Approver', 'login_id' => 'second', 'status' => 'inactive',
            'role_id' => 1, 'user_signature' => basename($signature),
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'vl-instrument', 'machine_name' => 'Platform A', 'approved_by' => '{"vl": "2"}',
        ]);
        try {
            $pdf = $this->vlPdf('1');
        } finally {
            unlink($signature);
        }

        self::assertMatchesRegularExpression('/APPROVED BY\s+:\s+Second Approver/', self::pageText($pdf, 1));
        self::assertSame(1, self::faces($pdf), 'the signature prints');
    }
}
