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
use Tests\Support\PrintsVlResults;

use const COUNTRY\DRC;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * The VL result PDFs of the DRC form, printed from their HTML with TCPDF's layout
 * (see KeepsTcpdfLayout). In the layout file, spelling mistakes in the labels are
 * corrected, the key's line breaks are the new ones, and sample 2 has no log
 * value: TCPDF's print showed 0.0 for "Target Not Detected". So its result is in
 * the middle of the box.
 */
#[Group('poppler')]
final class PdfVlDrcTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;
    use PrintsVlResults;

    private const string TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/vl-result-drc-tcpdf.json';

    public static function pdfProvider(): array
    {
        return ['VL result, DRC form' => ['vl-result-drc']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->drcReady([1 => [
            'request_clinician_name' => 'Dr Example', 'vl_test_platform' => 'Platform A',
            'result_value_log' => '3.10', 'last_viral_load_date' => '2025-09-01', 'last_viral_load_result' => '450',
        ]], ['show_smiley' => 'yes', 'l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message']);
        $this->assertKeepsTcpdfLayout($this->vlPdf(), self::TCPDF_LAYOUT);
        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
    }

    /** @return array<string, array{array<string, ?string>, string}> what sample 1 holds, and what prints */
    public static function results(): array
    {
        return [
            'the stored log' => [['result' => '1250', 'result_value_log' => '3.1'], '/: +1250.*Log Value +: +3\.1\s/s'],
            'the log of the number' => [['result' => '1250', 'result_value_log' => null], '/Log Value +: +3\.10\s/'],
            'below 40, as entered' => [
                ['result' => '< 40', 'result_value_log' => null], '/: +< 40.*Value +: +1\.60\s/s',
            ],
            'below 40, as filtered' => [
                ['result' => '&lt;40', 'result_value_log' => null], '/: +<40.*Value +: +1\.60\s/s',
            ],
            'below 20' => [['result' => '< 20', 'result_value_log' => null], '/: +< 20.*Value +: +1\.30\s/s'],
        ];
    }

    /** @param array<string, ?string> $sample */
    #[RunInSeparateProcess]
    #[DataProvider('results')]
    public function testTheResultPrintsWithItsLog(array $sample, string $expected): void
    {
        $this->drcReady([1 => $sample]);

        self::assertMatchesRegularExpression($expected, self::pageText($this->vlPdf('1'), 1));
    }

    /** @return array<string, array{string}> */
    public static function resultsWithNoLog(): array
    {
        return ['not detected' => ['Target Not Detected'], 'zero' => ['0'], 'perhaps a log itself' => ['6.51']];
    }

    /** A result whose log is not known prints none. It printed 0.0. */
    #[RunInSeparateProcess]
    #[DataProvider('resultsWithNoLog')]
    public function testAnUnknownLogIsNotPrinted(string $value): void
    {
        $this->drcReady([1 => ['result' => $value, 'result_value_log' => null]]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertMatchesRegularExpression('/Résultat\(copies.mL\) +: +' . $value . '\s/', $text);
        self::assertStringNotContainsString('Log Value', $text);
    }

    /** @return array<string, array{?string, int, ?string}> the rejected flag, the status, and the result still held */
    public static function rejections(): array
    {
        return [
            'both' => ['yes', REJECTED, null], 'the flag alone' => ['yes', ACCEPTED, null],
            'the status alone' => [null, REJECTED, null], 'with a result' => ['yes', REJECTED, '1250'],
        ];
    }

    /** A rejected sample says so, and why, with no log and no advice. One with no result has no page. */
    #[RunInSeparateProcess]
    #[DataProvider('rejections')]
    public function testRejectedSamplePrintsItsRejection(?string $flag, int $status, ?string $result): void
    {
        $this->drcReady([2 => ['result' => null]], ['l_vl_msg' => 'Low message', 'h_vl_msg' => 'High message']);
        $db = LegacyAppHarness::db();
        $reason = (int) $db->insert('r_vl_sample_rejection_reasons', [
            'rejection_reason_name' => 'Volume <1ml', 'rejection_reason_status' => 'active',
        ]);
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', [
            'result' => $result, 'result_value_log' => '3.1', 'is_sample_rejected' => $flag, 'result_status' => $status,
            'reason_for_sample_rejection' => $reason,
        ]);
        $pdf = $this->vlPdf();
        $text = self::pageText($pdf, 1);

        self::assertSame(1, PdfFingerprint::of($pdf)['pages']);
        self::assertStringNotContainsString('1250', $text);
        self::assertMatchesRegularExpression('/: +Rejected \(Volume <1ml\)/', $text);
        self::assertStringNotContainsString('Log Value', $text);
        self::assertStringNotContainsString('message', $text);
    }

    /** The message, the face and the key all follow the limit the country sets. */
    #[RunInSeparateProcess]
    public function testTheMessageAndFaceFollowTheCountrysLimit(): void
    {
        $this->drcReady([1 => ['result' => '400']], [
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
            self::assertStringContainsString('VL < 400 copies/mL: Continuer', $text);
            self::assertStringContainsString('VL >= 400 copies/mL: Action clinique', $text);
            self::assertSame(2, self::faces($pdf));
        });
    }

    /** A birthday between the collection and the print does not change the age. */
    #[RunInSeparateProcess]
    public function testAgeIsTheAgeAtCollection(): void
    {
        // Sample 1 is collected on 20 September 2026, and prints on 1 October.
        $this->drcReady([1 => ['patient_dob' => '1990-09-25']]);

        self::assertStringContainsString('35 years', self::pageText($this->vlPdf('1'), 1));
    }

    /** An encrypted patient code prints decrypted, and a stored value prints as text. */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsTheTextTheyHold(): void
    {
        $this->drcReady([1 => ['request_clinician_name' => '<b>B</b> <title>hidden?']]);
        $db = LegacyAppHarness::db();
        $key = $db->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'")['value'];
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', ['is_encrypted' => 'yes', 'patient_art_no' => CommonService::encrypt('ART-9', $key)]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringContainsString('ART-9', $text);
        self::assertStringContainsString('<b>B</b> <title>hidden?', $text);
        self::assertStringContainsString('Imprimé le', $text, 'nothing after the value goes missing');
    }

    /**
     * @param array<int, array<string, ?string>> $samples
     * @param array<string, string> $config
     */
    private function drcReady(array $samples, array $config = []): void
    {
        $this->resultReady('vl', ['vl_form' => (string) DRC] + $config, $samples);
    }
}
