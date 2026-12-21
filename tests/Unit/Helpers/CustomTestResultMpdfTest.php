<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use App\Helpers\ResultPDFHelpers\CustomTestResultMpdf;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The mPDF renderer prints report data as written: page markers inside a
 * value stay text, HTML-looking values such as "<20" are not lost, a
 * rejected sample is marked as rejected, and header lines stay apart.
 */
#[Group('poppler')]
final class CustomTestResultMpdfTest extends TestCase
{
    private const LABELS = [
        'page' => 'Page', 'of' => 'of', 'comment' => 'Lab Comment', 'finalResult' => 'Result',
        'critical' => 'Critical', 'rejectionReason' => 'Rejection Reason', 'interpretation' => 'Interpretation',
        'labComments' => 'Lab Comments', 'printedOn' => 'Printed on', 'endOfReport' => 'End of report',
        'signature' => 'Signature', 'date' => 'Date', 'rejected' => 'Rejected',
    ];

    public function testValuesPrintAsWrittenAndTheFooterStillNumbersPages(): void
    {
        $text = $this->printedText([
            'headerText' => 'HQ{DATE Y}',
            'sections' => [['title' => 'Sample Information', 'fields' => [
                ['label' => 'Patient ID', 'value' => 'AB{PAGENO}-{nbpg}-{nb}'],
                ['label' => 'Viral Load', 'value' => '<20 copies/ml'],
            ]]],
        ]);

        self::assertStringContainsString('AB{PAGENO}-{nbpg}-{nb}', $text, 'a value keeps its page markers as text');
        self::assertStringContainsString('HQ{DATE Y}', $text, 'a header keeps a date marker as text');
        self::assertStringContainsString('<20 copies/ml', $text);
        self::assertStringContainsString('Page 1 of 1', $text, 'the footer still numbers the pages');
    }

    /**
     * The report prints bold where the TCPDF report did: the header text, the
     * section titles, the labels, a notice's title, the card's result, the final
     * result and the end line. Values and the printed-on line stay regular.
     */
    public function testTheReportPrintsBoldWhereTcpdfDid(): void
    {
        $bold = $this->boldByWord([
            'headerText' => 'Ministry',
            'notices' => [['title' => 'Preliminary', 'text' => 'Pending review']],
            'sections' => [['title' => 'Sample Information', 'fields' => [
                ['label' => 'Donor', 'value' => 'Amina'],
                ['label' => 'Outcome', 'value' => 'Detected', 'strong' => true],
            ]]],
            'finalResult' => 'Positive',
            'signatures' => [['role' => 'Approver', 'name' => 'Okoro', 'date' => '15-Dec-2026']],
        ]);

        foreach (
            ['Ministry' => true, 'PRELIMINARY' => true, 'SAMPLE' => true, 'DONOR' => true, 'OUTCOME' => true,
            'Detected' => true, 'Positive' => true, 'APPROVER' => true, 'End' => true,
            'Amina' => false, 'Pending' => false, 'Okoro' => false, 'Printed' => false] as $word => $isBold
        ) {
            self::assertArrayHasKey($word, $bold, "'$word' prints");
            self::assertSame($isBold, $bold[$word], "'$word' prints " . ($isBold ? 'bold' : 'regular'));
        }
    }

    public function testARejectedSampleSaysSoNextToItsStoredResult(): void
    {
        $text = $this->printedText(['finalResult' => 'Negative', 'rejected' => true]);

        self::assertStringContainsString('Negative (Rejected)', $text);
    }

    public function testEachHeaderLinePrintsOnItsOwnLine(): void
    {
        $text = $this->printedText(['headerText' => "MINISTRY OF HEALTH\nREFERENCE LABORATORY"]);

        self::assertMatchesRegularExpression('/MINISTRY OF HEALTH\s*\n\s*REFERENCE LABORATORY/', $text);
    }

    /**
     * mPDF's <annotation file="..."> tag attaches a server file to the PDF. A
     * stored value that holds one prints as text and attaches nothing.
     */
    public function testAStoredAnnotationTagPrintsAsTextAndAttachesNoFile(): void
    {
        $tag = '<annotation file="' . __FILE__ . '" content="x" icon="Paperclip" />';
        $report = [
            'headerText' => 'HQ ' . $tag,
            'finalResult' => 'Negative ' . $tag,
            'sections' => [['title' => 'Sample Information', 'fields' => [
                ['label' => 'Patient ID', 'value' => 'P1 ' . $tag],
            ]]],
        ];

        $pdf = $this->render($report);
        self::assertStringNotContainsString('/EmbeddedFile', $pdf, 'no file is attached');
        self::assertStringNotContainsString('/FileAttachment', $pdf, 'no attachment annotation is drawn');
        // The value may wrap after the tag's name.
        self::assertMatchesRegularExpression('/P1 <annotation\s+file=/', $this->printedText($report));
    }

    /**
     * The logo and the signatures follow BasePdf's rule: a raster file inside
     * WEB_ROOT. An SVG, which can make mPDF fetch the files it names, or a file
     * outside WEB_ROOT, is left out. Each is checked on its own: the logo is
     * 500x203 and the signature 64x64, so the sizes say which one printed.
     */
    public function testOnlyRasterImagesInsideWebRootAreEmbedded(): void
    {
        if (trim((string) shell_exec('command -v pdfimages')) === '') {
            self::markTestSkipped('Install poppler (pdfimages) to list the images.');
        }
        $assets = dirname(__DIR__, 3) . '/public/assets/img/';
        $inside = WEB_ROOT . DIRECTORY_SEPARATOR . 'pdf-image-policy-' . getmypid();
        mkdir($inside, 0777, true);
        $logo = $inside . '/logo.png';
        copy($assets . 'approved.png', $logo);
        $signature = $inside . '/signature.png';
        copy($assets . 'cross.png', $signature);
        $svg = $inside . '/image.svg';
        file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
            . '<rect width="10" height="10"/></svg>');
        $outside = tempnam(sys_get_temp_dir(), 'outside') . '.png';
        copy($assets . 'approved.png', $outside);

        try {
            $printed = fn(string $logoPath, string $signaturePath): array => $this->imageSizes([
                'logoPath' => $logoPath,
                'signatures' => [
                    ['role' => 'Approved By', 'name' => 'A. Tester', 'date' => '', 'signaturePath' => $signaturePath],
                ],
            ]);
            self::assertSame(['500x203', '64x64'], $printed($logo, $signature), 'both print, each its own');
            self::assertSame(['64x64'], $printed($svg, $signature), 'an SVG logo is left out');
            self::assertSame(['500x203'], $printed($logo, $svg), 'an SVG signature is left out');
            self::assertSame(['64x64'], $printed($outside, $signature), 'a logo outside WEB_ROOT is left out');
            self::assertSame(['500x203'], $printed($logo, $outside), 'a signature outside WEB_ROOT is left out');
        } finally {
            array_map('unlink', [$outside, $logo, $signature, $svg]);
            rmdir($inside);
        }
    }

    /**
     * The width x height of each image in the PDF, in print order.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    private function imageSizes(array $report): array
    {
        $file = tempnam(sys_get_temp_dir(), 'mpdf-test');
        file_put_contents($file, $this->render($report));
        $list = (string) shell_exec('pdfimages -list ' . escapeshellarg($file));
        unlink($file);
        // One row per image after two header rows: page, num, type, width, height.
        // A PNG with alpha adds an "smask" row, which is not an image of its own.
        $sizes = [];
        foreach (array_slice(explode("\n", trim($list)), 2) as $row) {
            $columns = preg_split('/\s+/', trim($row)) ?: [];
            if (($columns[2] ?? '') === 'image') {
                $sizes[] = $columns[3] . 'x' . $columns[4];
            }
        }
        return $sizes;
    }

    /**
     * @param array<string, mixed> $report
     */
    /**
     * @param array<string, mixed> $report
     * @return array<string, bool>
     */
    private function boldByWord(array $report): array
    {
        return \Tests\Support\PdfFingerprint::boldWords($this->render($report));
    }

    /**
     * @param array<string, mixed> $report
     */
    private function render(array $report): string
    {
        return (new CustomTestResultMpdf())->render($report + [
        'title' => 'HPV Patient Report',
        'printedOn' => '16-Dec-2026 10:00:00',
        'sections' => [],
        'labels' => self::LABELS,
        ]);
    }

    /**
     * @param array<string, mixed> $report
     */
    private function printedText(array $report): string
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('Install poppler (pdftotext) to read the PDF.');
        }
        $pdf = $this->render($report);
        $file = tempnam(sys_get_temp_dir(), 'mpdf-test');
        file_put_contents($file, $pdf);
        $text = str_replace("\u{2060}", '', (string) shell_exec('pdftotext ' . escapeshellarg($file) . ' -'));
        unlink($file);
        return $text;
    }
}
