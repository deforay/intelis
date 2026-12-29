<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers\Pdf;

use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\PackagedMpdfFonts;

/**
 * mPDF prints a PrintDocument as written: a value keeps mPDF's own markers as
 * text, the document's page markers number the pages, a tall header pushes the
 * body down, no file is ever attached, and nothing is loaded from the web. The pdf CI shard runs the
 * "poppler" group, since only it installs poppler.
 */
#[Group('poppler')]
final class MpdfRendererTest extends TestCase
{
    use PackagedMpdfFonts;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('Install poppler (pdftotext) to read the PDF.');
        }
    }

    public function testAValueKeepsMpdfsMarkersAsTextAndTheFooterNumbersPages(): void
    {
        $pdf = (new MpdfRenderer())->render(new PrintDocument(
            body: '<p>AB{PAGENO}-{nbpg}-{nb} {DATE Y} {colsum} {iteration x}</p><p>ART AB{12} AB{abc} AB{nbx}</p>'
                // A brace written as an entity is a brace: mPDF decodes it first.
                . '<p>ENT X&#123;PAGENO} Y&#x7B;nbpg} Z&lbrace;nb} A{PAGENO&#125; B{&#80;AGENO} C{nb&#125;'
                . ' D&lt;b&gt;x&amp;y</p>'
                // The renderer's own page-number characters, written as entities, are no marker.
                . '<p>PUA X&#57344;page&#57345;Y&#xE000;pages&#xE001;Z</p>'
                // mPDF fills in {colsum} only inside a table, and {iteration ...} only there and with its
                // iterationCounter setting on. With it off, it is no marker and gets no joiner.
                . '<table><thead><tr><td>H{iteration page}</td></tr></thead><tfoot><tr><td>F{colsum}</td></tr></tfoot>'
                . '<tbody><tr><td>5</td></tr></tbody></table>'
                . '<div style="page-break-before:always;">second</div>',
            // mPDF fills in {DATE ...} only in a header or footer.
            header: '<p>HQ{PAGENO} {DATE Y}</p><p style="text-transform:uppercase;">lab{pageno}</p>',
            footer: '<p>Page ' . PrintDocument::PAGE_NUMBER . ' of ' . PrintDocument::PAGE_COUNT . '</p>',
        ));
        $text = $this->text($pdf);

        self::assertStringContainsString('AB{PAGENO}-{nbpg}-{nb} {DATE Y} {colsum} {iteration x}', $text);
        self::assertStringContainsString('LAB{PAGENO}', $text, 'a marker made by capitals is text too');
        self::assertStringContainsString('PUA XYZ', $text, 'a page marker from an entity prints nothing');
        self::assertStringContainsString('ENT X{PAGENO} Y{nbpg} Z{nb} A{PAGENO} B{PAGENO} C{nb} D<b>x&y', $text);
        // Any other brace is no marker: it prints as typed, with nothing added.
        $typed = $this->text($pdf, keepJoiners: true);
        self::assertStringContainsString('ART AB{12} AB{abc} AB{nbx}', $typed);
        self::assertStringContainsString('H{iteration page}', $typed);

        self::assertStringContainsString('F{colsum}', $text);
        self::assertStringContainsString('HQ{PAGENO} {DATE Y}', $text);
        self::assertStringContainsString('Page 1 of 2', $text);
        self::assertStringContainsString('Page 2 of 2', $text);
    }

    /** With only the fonts the vendor package keeps, a page prints in every style the reports use. */
    public function testThePackagedFontsPrintEveryStyle(): void
    {
        $text = $this->text((new MpdfRenderer(['fontDir' => [self::packagedFonts()]]))->render(new PrintDocument(
            body: '<p>plain <b>bold</b> <i>italic</i> <b><i>both</i></b></p>',
            watermark: 'DRAFT',
        )));

        self::assertStringContainsString('plain bold italic both', $text);
    }

    /** "fi" and "ffi" print as their letters, in a table cell too, so the text reads as typed. */
    public function testLettersAreNeverJoinedIntoOneGlyph(): void
    {
        $text = $this->text((new MpdfRenderer())->render(new PrintDocument(
            body: '<p>first fluid</p><table><tr><td>confirmed office</td><td><b>fixed</b></td></tr></table>',
            header: '<p>filled</p>',
        )), keepJoiners: true);

        foreach (['first fluid', 'confirmed office', 'fixed', 'filled'] as $words) {
            self::assertStringContainsString($words, $text);
        }
    }

    /** A brace in an image's file name is part of the name, not a marker. */
    public function testAnImageWithABraceInItsFileNamePrints(): void
    {
        $dir = WEB_ROOT . DIRECTORY_SEPARATOR . 'mpdf-renderer-test-' . getmypid();
        mkdir($dir, 0777, true);
        $file = $dir . '/sign{1}.png';
        copy(dirname(__DIR__, 4) . '/public/assets/img/cross.png', $file);
        try {
            $pdf = (new MpdfRenderer())->render(new PrintDocument(body: '<p><img src="' . $file . '"></p>'));
        } finally {
            unlink($file);
            rmdir($dir);
        }
        $list = $this->file($pdf);
        $images = (string) shell_exec('pdfimages -list ' . escapeshellarg($list));
        unlink($list);

        // mPDF prints a placeholder for a file it cannot find: the image must be the file's own size.
        [$width, $height] = getimagesize(dirname(__DIR__, 4) . '/public/assets/img/cross.png') ?: [0, 0];
        self::assertMatchesRegularExpression(
            '/^\s*1\s+\d+\s+image\s+' . $width . '\s+' . $height . '\s/m',
            $images,
            'the image is on the page'
        );
    }

    public function testATallHeaderPushesTheBodyDown(): void
    {
        $pdf = (new MpdfRenderer())->render(new PrintDocument(
            body: '<p>BODYSTART</p>',
            header: '<p style="font-size:30pt;">ONE<br>TWO<br>THREE<br>HEADEREND</p>',
            marginTop: 10,
        ));

        self::assertGreaterThan($this->top($pdf, 'HEADEREND'), $this->top($pdf, 'BODYSTART'));
    }

    public function testAnAnnotationTagAttachesNoFile(): void
    {
        $pdf = (new MpdfRenderer())->render(new PrintDocument(
            body: '<p>x<annotation content="note" file="' . __FILE__ . '" /></p>',
        ));

        self::assertStringNotContainsString('/EmbeddedFile', $pdf);
        self::assertStringNotContainsString('/FileAttachment', $pdf);
        // Off by the renderer's own setting, not only by mPDF's default today.
        self::assertFalse(MpdfRenderer::settings(new PrintDocument(body: ''))['allowAnnotationFiles']);
    }

    /** @return iterable<string, array{string, string, string}> the scheme, and the body and CSS that name %s */
    public static function webAddresses(): iterable
    {
        foreach (['http', 'https', 'ftp', 'gopher', 'dict'] as $scheme) {
            yield "$scheme image" => [$scheme, '<img src="%s/x.png">', ''];
            yield "$scheme background" => [$scheme, '<div style="background: url(%s/x.png)">a</div>', ''];
            // mPDF loads a style sheet only if its address ends in .css.
            yield "$scheme style sheet" => [$scheme, '', '@import url(%s/x.css);'];
        }
    }

    #[DataProvider('webAddresses')]
    public function testAReportNeverLoadsAnythingFromTheWeb(string $scheme, string $body, string $css): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        $address = $scheme . '://' . stream_socket_get_name($server, false);

        // Without the block, mPDF waits for an answer that never comes. The limit lets the test fail.
        $pdf = (new MpdfRenderer(['curlExecutionTimeout' => 1]))->render(new PrintDocument(
            body: '<p>Sample 12</p>' . str_replace('%s', $address, $body),
            css: str_replace('%s', $address, $css),
        ));

        // mPDF's own client connects here: its request then waits in the queue of $server.
        $request = @stream_socket_accept($server, 0);
        fclose($server);
        self::assertFalse($request, "the server sent a $scheme request");
        self::assertStringContainsString('Sample 12', $this->text($pdf));
    }

    public function testTheTitleAndPageSizeAreTheDocuments(): void
    {
        $pdf = (new MpdfRenderer())->render(new PrintDocument(body: '<p>x</p>', title: 'CD4 Test Result'));
        $file = $this->file($pdf);
        $info = (string) shell_exec('pdfinfo ' . escapeshellarg($file));
        unlink($file);

        self::assertMatchesRegularExpression('/^Title:\s+CD4 Test Result$/m', $info);
        self::assertMatchesRegularExpression('/^Page size:\s+595\.2\d* x 841\.8\d* pts \(A4\)$/m', $info);
    }

    /** The PDF's text. The word joiners that keep markers as text are left out unless asked for. */
    private function text(string $pdf, bool $keepJoiners = false): string
    {
        $file = $this->file($pdf);
        $text = (string) shell_exec('pdftotext ' . escapeshellarg($file) . ' -');
        unlink($file);
        return $keepJoiners ? $text : str_replace("\u{2060}", '', $text);
    }

    /** Where the word's top edge is, in pt from the top of the page. */
    private function top(string $pdf, string $word): float
    {
        $file = $this->file($pdf);
        $boxes = (string) shell_exec('pdftotext -bbox ' . escapeshellarg($file) . ' -');
        unlink($file);
        self::assertSame(1, preg_match('/yMin="([\d.]+)"[^>]*>' . $word . '</', $boxes, $m), "$word is printed");
        return (float) $m[1];
    }

    private function file(string $pdf): string
    {
        $file = tempnam(sys_get_temp_dir(), 'mpdf-renderer-test');
        file_put_contents($file, $pdf);
        return $file;
    }
}
