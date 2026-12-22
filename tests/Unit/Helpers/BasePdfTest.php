<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use App\Helpers\BasePdf;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * BasePdf drops HTML that would make TCPDF 6 fetch URLs, embed server files,
 * add form fields or script links, or throw. Each case renders real HTML and
 * reads the PDF TCPDF produced, so a case passes only if TCPDF itself never
 * acted on the tag.
 */
final class BasePdfTest extends TestCase
{
    // A 1x1 RGB PNG
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC';

    private string $documentRoot;
    private string $insideFile;
    private string $outsideFile;

    protected function setUp(): void
    {
        // TCPDF adds a slash to DOCUMENT_ROOT when it loads: load it before a test sets one
        class_exists(BasePdf::class);
        $this->documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');

        $folder = WEB_ROOT . '/uploads/base-pdf-test';
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $this->insideFile = $folder . '/signature.png';
        file_put_contents($this->insideFile, base64_decode(self::PNG));

        $this->outsideFile = VAR_PATH . '/base-pdf-test-outside.png';
        file_put_contents($this->outsideFile, base64_decode(self::PNG));

        $link = $folder . '/link-to-outside.png';
        if (!is_link($link)) {
            symlink($this->outsideFile, $link);
        }
    }

    protected function tearDown(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $this->documentRoot;
    }

    private static function render(string $html): string
    {
        $pdf = new BasePdf();
        $pdf->setCompression(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        $pdf->writeHTML($html);
        return $pdf->Output('', 'S');
    }

    private static function imageCount(string $pdf): int
    {
        // Count placements, since TCPDF stores identical image data once
        return preg_match_all('#/I\d+ Do#', $pdf);
    }

    public static function documentRootProvider(): array
    {
        return [
            'on the web' => [WEB_ROOT],
            'on the command line, with no DOCUMENT_ROOT' => [''],
            'with DOCUMENT_ROOT outside WEB_ROOT' => [VAR_PATH],
        ];
    }

    #[DataProvider('documentRootProvider')]
    public function testImagesTheResultPdfsUseStillRender(string $documentRoot): void
    {
        $_SERVER['DOCUMENT_ROOT'] = $documentRoot;

        $pdf = self::render(
            '<img src="/uploads/base-pdf-test/signature.png"/>'
            . '<img src="' . $this->insideFile . '"/>'
            . '<img src="data:image/png;base64,' . self::PNG . '"/>'
            . '<img src="@' . self::PNG . '"/>'
        );

        $this->assertSame(4, self::imageCount($pdf));
    }

    public static function blockedImageProvider(): array
    {
        // An SVG that embeds a server file outside WEB_ROOT
        $svg = fn (self $test): string => base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">'
            . '<image xlink:href="' . $test->outsideFile . '" x="0" y="0" width="10" height="10"/></svg>'
        );

        return [
            'a server file outside WEB_ROOT' => [fn (self $test): string => $test->outsideFile],
            'a link inside WEB_ROOT to a file outside it' => [
                fn (): string => WEB_ROOT . '/uploads/base-pdf-test/link-to-outside.png',
            ],
            'an SVG data image' => [fn (self $test): string => 'data:image/svg+xml;base64,' . $svg($test)],
            'an SVG data stream' => [fn (self $test): string => '@' . $svg($test)],
            'a file inside WEB_ROOT that is not an image' => [fn (): string => WEB_ROOT . '/uploads/base-pdf-test'],
        ];
    }

    #[DataProvider('blockedImageProvider')]
    public function testBlockedImageIsDropped(callable $src): void
    {
        $pdf = self::render('<p>before</p><img src="' . $src($this) . '"/><p>after</p>');

        $this->assertSame(0, self::imageCount($pdf));
    }

    public static function svgTextInPngProvider(): array
    {
        return [
            'as a file' => ['file'],
            'as a data image' => ['data'],
            'as a data stream' => ['stream'],
        ];
    }

    #[DataProvider('svgTextInPngProvider')]
    public function testPngWithSvgTextRendersAsPng(string $form): void
    {
        // TCPDF reads an '@' stream holding "<svg ...>...</svg>" anywhere as SVG,
        // and the SVG parser throws on PNG bytes, stopping the print
        $png = base64_decode(self::PNG) . '<svg width="1" height="1"><rect/></svg>';
        $file = WEB_ROOT . '/uploads/base-pdf-test/svg-text.png';
        file_put_contents($file, $png);
        $src = match ($form) {
            'file' => $file,
            'data' => 'data:image/png;base64,' . base64_encode($png),
            'stream' => '@' . base64_encode($png),
        };

        $pdf = self::render('<img src="' . $src . '"/>');

        $this->assertSame(1, self::imageCount($pdf));
    }

    public function testRepeatedFileImageIsStoredOnce(): void
    {
        $pdf = self::render(str_repeat('<img src="' . $this->insideFile . '"/>', 20));

        $this->assertSame(20, self::imageCount($pdf));
        $this->assertSame(1, substr_count($pdf, '/Subtype /Image'));
    }

    public function testRasterFileWithVectorExtensionIsDropped(): void
    {
        // TCPDF sends a .svg file to its SVG parser whatever the file holds
        $file = WEB_ROOT . '/uploads/base-pdf-test/raster.svg';
        file_put_contents($file, base64_decode(self::PNG));

        $pdf = self::render('<img src="' . $file . '"/>');

        $this->assertSame(0, self::imageCount($pdf));
    }

    public function testDocumentRootIsRestoredAfterAnImage(): void
    {
        $_SERVER['DOCUMENT_ROOT'] = WEB_ROOT;

        self::render('<img src="/uploads/base-pdf-test/signature.png"/>');

        $this->assertSame(WEB_ROOT, $_SERVER['DOCUMENT_ROOT']);
    }

    public function testRootRelativePathResolvesOnlyInsideWebRoot(): void
    {
        // TCPDF would prefix DOCUMENT_ROOT and load the file outside WEB_ROOT
        $_SERVER['DOCUMENT_ROOT'] = VAR_PATH;

        $pdf = self::render('<img src="/' . basename($this->outsideFile) . '"/>');

        $this->assertSame(0, self::imageCount($pdf));
    }

    public static function listBulletProvider(): array
    {
        return [
            'the type attribute' => ['<ul type="img|png|10|10|%s"><li>item</li></ul>'],
            'the list-style-type style' => ['<ul style="list-style-type:img|png|10|10|%s"><li>item</li></ul>'],
        ];
    }

    #[DataProvider('listBulletProvider')]
    public function testListImageBulletIsDropped(string $html): void
    {
        $pdf = self::render(sprintf($html, $this->outsideFile));

        $this->assertSame(0, self::imageCount($pdf));
    }

    public static function remoteFetchProvider(): array
    {
        return [
            'an image' => ['<img src="http://%s/image.png"/>'],
            'a stylesheet' => ['<link type="text/css" href="http://%s/style.css"/><p>text</p>'],
        ];
    }

    #[DataProvider('remoteFetchProvider')]
    public function testRemoteUrlIsNeverFetched(string $html): void
    {
        // TCPDF connects to an http(s) URL. A listener that never answers
        // records the connection without the test reaching the network.
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = stream_socket_get_name($server, false);

        $pdf = self::render(sprintf($html, $address));
        $connection = @stream_socket_accept($server, 0);
        fclose($server);

        $this->assertFalse($connection, 'TCPDF tried to fetch the remote URL');
        $this->assertSame(0, self::imageCount($pdf));
    }

    public static function directRemoteImageProvider(): array
    {
        $svg = fn (string $address): string => '@<svg xmlns="http://www.w3.org/2000/svg"'
            . ' xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10">'
            . '<image xlink:href="http://' . $address . '/image.png" x="0" y="0" width="10" height="10"/></svg>';

        return [
            'Image() with a URL' => [fn (BasePdf $pdf, string $a) => $pdf->Image("http://$a/logo.png", 10, 10, 15)],
            'Image() with an external stream' => [
                fn (BasePdf $pdf, string $a) => $pdf->Image("*http://$a/logo.png", 10, 10, 15),
            ],
            'Image() with an FTP URL' => [fn (BasePdf $pdf, string $a) => $pdf->Image("ftp://$a/logo.png", 10, 10, 15)],
            'Image() with a scheme-relative URL' => [
                fn (BasePdf $pdf, string $a) => $pdf->Image("//$a/logo.png", 10, 10, 15),
            ],
            'ImageSVG() with a URL' => [fn (BasePdf $pdf, string $a) => $pdf->ImageSVG("http://$a/logo.svg", 10, 10)],
            'ImageSVG() with SVG that references a URL' => [fn (BasePdf $pdf, string $a) => $pdf->ImageSVG($svg($a))],
            'ImageEps() with a URL' => [fn (BasePdf $pdf, string $a) => $pdf->ImageEps("http://$a/logo.eps", 10, 10)],
        ];
    }

    /**
     * Result PDFs draw logos and stamps with Image(). TCPDF 6 fetches a URL
     * given there and follows its redirects (GHSA-w76r-cf73-c2vx).
     */
    #[DataProvider('directRemoteImageProvider')]
    public function testDirectImageCallNeverFetchesAUrl(callable $draw): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = stream_socket_get_name($server, false);

        $pdf = self::pdfWithPage();
        $draw($pdf, $address);
        $connection = @stream_socket_accept($server, 0);
        fclose($server);

        $this->assertFalse($connection, 'TCPDF tried to fetch the remote URL');
        $this->assertSame(0, self::imageCount($pdf->Output('', 'S')));
    }

    public function testEmptyLocalImageFileIsNotRetriedAsAUrl(): void
    {
        // TCPDF reads an empty file as unreadable, then tries a URL on the
        // SCRIPT_URI host, port 80. Its reader stores every file it tries in
        // fileContentCache, so an empty cache shows it never reached the URL.
        $empty = WEB_ROOT . '/uploads/base-pdf-test/empty.png';
        file_put_contents($empty, '');

        $pdf = self::pdfWithPage();
        $drawn = $pdf->Image($empty, 10, 10, 15, 15);

        $this->assertFalse($drawn);
        $cache = new \ReflectionProperty(\TCPDF::class, 'fileContentCache');
        $this->assertSame([], $cache->getValue($pdf));
    }

    public static function unreadableAsFalseProvider(): array
    {
        return [
            'a file whose content is "0"' => ['0', 0644],
            'a file PHP cannot read' => [base64_decode(self::PNG), 0],
        ];
    }

    /**
     * TCPDF's reader takes "0" and a failed read as a missing file, and then
     * retries the path under DOCUMENT_ROOT and on the SCRIPT_URI host. A test
     * cannot listen on port 80, so a decoy under DOCUMENT_ROOT shows the retry.
     */
    #[DataProvider('unreadableAsFalseProvider')]
    public function testLocalFileReadIsNeverRetriedElsewhere(string $content, int $mode): void
    {
        $file = VAR_PATH . '/base-pdf-test-read.png';
        $decoyRoot = VAR_PATH . '/base-pdf-test-decoy';
        $decoy = $decoyRoot . $file;
        if (!is_dir(dirname($decoy))) {
            mkdir(dirname($decoy), 0777, true);
        }
        file_put_contents($decoy, 'DECOY');
        file_put_contents($file, $content);
        chmod($file, $mode);
        $_SERVER['DOCUMENT_ROOT'] = $decoyRoot;

        try {
            if ($mode === 0 && is_readable($file)) {
                $this->markTestSkipped('This user can read a file with mode 0');
            }
            $this->assertSame('DECOY', \TCPDF_STATIC::fileGetContents($file), 'TCPDF no longer retries the path');

            $read = new \ReflectionMethod(BasePdf::class, 'getCachedFileContents');

            $this->assertSame($mode === 0 ? false : $content, $read->invoke(self::pdfWithPage(), $file));
        } finally {
            chmod($file, 0644);
            unlink($file);
            unlink($decoy);
        }
    }

    public function testFileReaderRefusesUrlsAndStreams(): void
    {
        $read = new \ReflectionMethod(BasePdf::class, 'getCachedFileContents');
        $pdf = self::pdfWithPage();

        $urls = ['http://127.0.0.1:9/a.png', '//127.0.0.1:9/a.png', '*http://127.0.0.1:9/a.png', 'ftp://x/a'];
        foreach ($urls as $url) {
            $this->assertFalse($read->invoke($pdf, $url), $url);
        }
        $this->assertSame(base64_decode(self::PNG), $read->invoke($pdf, $this->insideFile));
    }

    public static function attachmentProvider(): array
    {
        $file = fn (string $fs): array => ['Subtype' => 'FileAttachment', 'FS' => $fs];

        return [
            'Annotation()' => [fn (BasePdf $pdf, string $fs) => $pdf->Annotation(10, 10, 5, 5, 'file', $file($fs))],
            'EmbedFile()' => [fn (BasePdf $pdf, string $fs) => $pdf->EmbedFile($file($fs))],
        ];
    }

    /**
     * TCPDF sends a request to check that an http(s) attachment exists, and
     * later reads it.
     */
    #[DataProvider('attachmentProvider')]
    public function testAttachmentNeverFetchesAUrl(callable $attach): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = stream_socket_get_name($server, false);

        $pdf = self::pdfWithPage();
        $attach($pdf, "http://$address/report.pdf");
        $output = $pdf->Output('', 'S');
        $connection = @stream_socket_accept($server, 0);
        fclose($server);

        $this->assertFalse($connection, 'TCPDF tried to fetch the remote URL');
        $this->assertStringNotContainsString('/EmbeddedFile', $output);
    }

    public static function annotationIconProvider(): array
    {
        return [['i'], ['ri'], ['ix']];
    }

    /**
     * A form field draws its icons from $opt['mk'], and TCPDF sends a
     * request to check that a URL there exists.
     */
    #[DataProvider('annotationIconProvider')]
    public function testAnnotationIconNeverFetchesAUrl(string $icon): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($server);
        $address = stream_socket_get_name($server, false);

        $pdf = self::pdfWithPage();
        $pdf->Annotation(10, 10, 5, 5, 'icon', ['Subtype' => 'Widget', 'mk' => [$icon => "http://$address/i.png"]]);
        $connection = @stream_socket_accept($server, 0);
        fclose($server);

        $this->assertFalse($connection, 'TCPDF tried to fetch the remote URL');
    }

    #[DataProvider('attachmentProvider')]
    public function testAttachmentStillEmbedsALocalFile(callable $attach): void
    {
        $pdf = self::pdfWithPage();
        $attach($pdf, $this->insideFile);

        $this->assertStringContainsString('/Type /EmbeddedFile', $pdf->Output('', 'S'));
    }

    public function testDirectImageCallStillDrawsALocalFileAndData(): void
    {
        $pdf = self::pdfWithPage();
        $pdf->Image($this->insideFile, 10, 10, 15);
        $pdf->Image($this->outsideFile, 30, 10, 15);
        $pdf->Image('@' . base64_decode(self::PNG), 50, 10, 15);

        $this->assertSame(3, self::imageCount($pdf->Output('', 'S')));
    }

    public function testTcpdfFollowsNoRedirects(): void
    {
        $this->assertTrue(defined('K_CURLOPTS'));
        $this->assertFalse(K_CURLOPTS[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(0, K_CURLOPTS[CURLOPT_MAXREDIRS]);
    }

    private static function pdfWithPage(): BasePdf
    {
        $pdf = new BasePdf();
        $pdf->setCompression(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->AddPage();
        return $pdf;
    }

    public function testFormWithoutActionRendersAsText(): void
    {
        // TCPDF throws on a <form> without an action, which stops the whole print run
        $pdf = self::render('<form><input type="text" name="n" value="x"/><select name="s"></select></form>');

        $this->assertStringNotContainsString('/Widget', $pdf);
    }

    public function testCheckboxIsNotAFormField(): void
    {
        $pdf = self::render('<input type="checkbox" name="c" value="1" onclick="app.alert(1)"/>');

        $this->assertStringNotContainsString('/Widget', $pdf);
        $this->assertStringNotContainsString('app.alert', $pdf);
    }

    public function testScriptLinkIsDroppedAndWebLinkKept(): void
    {
        $pdf = self::render(
            '<a href="javascript:app.alert(1)">script</a> <a href="mailto:lab@example.org">mail</a>'
            . ' <a href="https://example.org/report">web</a>'
        );

        $this->assertStringNotContainsString('app.alert', $pdf);
        $this->assertStringNotContainsString('mailto:', $pdf);
        $this->assertStringContainsString('https://example.org/report', $pdf);
    }

    public static function lessThanProvider(): array
    {
        return [
            'before a digit' => ['<td>Volume <1ml</td><td>Haemolysed</td>', ['Volume <1ml', 'Haemolysed']],
            'before a space' => ['<p>Result < 40 copies/mL, see note</p>', ['Result < 40 copies/mL, see note']],
            'before "="' => ['<p>Ct <=35 means detected</p>', ['Ct <=35 means detected']],
            'at the end' => ['<p>Count <</p><p>Next line</p>', ['Count <', 'Next line']],
        ];
    }

    /**
     * A "<" in text that cannot start a tag prints as text, along with the text
     * after it. TCPDF would read it as the start of a tag and drop both.
     *
     * @param list<string> $expected
     */
    #[DataProvider('lessThanProvider')]
    public function testLessThanInTextPrints(string $html, array $expected): void
    {
        $html = str_starts_with($html, '<td>') ? "<table><tr>$html</tr></table>" : $html;
        $pdf = self::render($html);
        foreach ($expected as $text) {
            $this->assertStringContainsString('(' . $text . ')', $pdf);
        }
    }

    public function testEveryPdfClassExtendsBasePdf(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(ROOT_PATH . '/app'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'BasePdf.php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $parent = '\\\\?(?:TCPDF|Fpdi|setasign\\\\Fpdi\\\\Tcpdf\\\\Fpdi)';
            if (preg_match('/\bclass\s+\w+\s+extends\s+' . $parent . '\b/i', $code)) {
                $offenders[] = substr($file->getPathname(), strlen(ROOT_PATH) + 1);
            }
        }

        $this->assertSame([], $offenders, 'A PDF class must extend App\Helpers\BasePdf');
    }
}
