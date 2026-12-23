<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers\ResultPDFHelpers;

use App\Helpers\ResultPDFHelpers\LogoReportHeader;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The CD4 report's header prints what the TCPDF header draws: the logo found
 * where TCPDF looks for it, the second logo when the lab has one, then the
 * header text and the lab's name in capitals.
 *
 * Each test runs in its own process: UPLOAD_PATH is a constant, and another
 * test may have set it outside WEB_ROOT, where no image is allowed.
 */
#[RunTestsInSeparateProcesses]
final class LogoReportHeaderTest extends TestCase
{
    private const LAB = '7';

    protected function setUp(): void
    {
        define('UPLOAD_PATH', WEB_ROOT . DIRECTORY_SEPARATOR . 'cd4-header-test-' . getmypid());
        foreach (['logo', 'facility-logo/' . self::LAB] as $dir) {
            mkdir(UPLOAD_PATH . '/' . $dir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        foreach (['facility-logo/' . self::LAB, 'facility-logo', 'logo'] as $dir) {
            array_map('unlink', glob(UPLOAD_PATH . '/' . $dir . '/*.png') ?: []);
            rmdir(UPLOAD_PATH . '/' . $dir);
        }
        rmdir(UPLOAD_PATH);
    }

    public function testTheLabsOwnLogoComesBeforeTheSharedOne(): void
    {
        $lab = $this->image('facility-logo/' . self::LAB . '/lab.png');
        $this->image('logo/lab.png');

        $html = LogoReportHeader::html('lab.png', 'Header', 'Lab', self::LAB);
        self::assertSame([realpath($lab)], $this->images($html));
    }

    public function testTheSharedLogoPrintsWhenTheLabHasNone(): void
    {
        $shared = $this->image('logo/shared.png');

        $html = LogoReportHeader::html('shared.png', null, 'Lab', self::LAB);

        self::assertSame([realpath($shared)], $this->images($html));
    }

    public function testALogoGivenByItsPathPrintsAsIs(): void
    {
        $file = $this->image('logo/full-path.png');

        self::assertSame([realpath($file)], $this->images(LogoReportHeader::html($file, null, 'Lab', self::LAB)));
    }

    public function testNoLogoPrintsWhenNoneIsSetOrFound(): void
    {
        self::assertSame([], $this->images(LogoReportHeader::html(null, 'Header', 'Lab', self::LAB)));
        self::assertSame([], $this->images(LogoReportHeader::html('missing.png', 'Header', 'Lab', self::LAB)));
    }

    public function testASecondLogoPrintsOnTheRightWhenTheFormGivesOne(): void
    {
        $left = $this->image('logo/left.png');
        $right = $this->image('logo/right.png');

        self::assertSame([realpath($left)], $this->images(LogoReportHeader::html('left.png', null, null, null)));
        $html = LogoReportHeader::html('left.png', null, null, null, $right);
        self::assertSame([realpath($left), realpath($right)], $this->images($html));
    }

    /**
     * The header text keeps its line breaks and drops any other tag. The lab's
     * name is text, tags and all. An entity already stored stays as it is.
     */
    public function testTheHeaderTextIsTextWithLineBreaks(): void
    {
        $text = '<b>Ministry</b> &amp; <i onclick="x()">Health</i><br/>R&D <img src="x.png"><title>Lab';
        $html = LogoReportHeader::html(null, $text, 'A &lt;B&gt; <i>Lab</i>', self::LAB);
        $rows = $this->parse($html)->querySelectorAll('tr');

        self::assertSame('Ministry & HealthR&D Lab', trim($rows[0]->textContent));
        self::assertCount(1, $rows[0]->querySelectorAll('br'));
        self::assertCount(0, $rows[0]->querySelectorAll('b, i, img, title'));
        self::assertSame('A <B> <i>Lab</i>', trim($rows[1]->textContent), "the lab's name is text");
    }

    public function testTheHeaderTextAndLabPrintInCapitalsOnTheirOwnLines(): void
    {
        $document = $this->parse(LogoReportHeader::html(null, 'Ministry<br>of Health', 'Central Lab', self::LAB));
        $rows = $document->querySelectorAll('tr');

        self::assertCount(2, $rows, 'the header text and the lab each have a row');
        self::assertSame('Ministryof Health', trim($rows[0]->textContent));
        self::assertCount(1, $rows[0]->querySelectorAll('br'), "the header's own line break stays");
        self::assertSame('Central Lab', trim($rows[1]->textContent));
        foreach ($rows as $row) {
            self::assertStringContainsString('text-transform:uppercase', $this->textStyle($row));
        }
        self::assertStringContainsString('font-size:16pt', $this->textStyle($rows[0]));
        self::assertStringContainsString('font-size:10pt', $this->textStyle($rows[1]));
    }

    public function testWithNoHeaderTextTheLabIsTheFirstLine(): void
    {
        $rows = $this->parse(LogoReportHeader::html(null, '', 'Central Lab', self::LAB))->querySelectorAll('tr');

        self::assertCount(1, $rows);
        self::assertStringNotContainsString('padding-top', $this->textStyle($rows[0]));
    }

    /** The style of the row's text cell: the one that is not a logo's. */
    private function textStyle(\Dom\Element $row): string
    {
        return (string) $row->querySelector('td:not([rowspan])')?->getAttribute('style');
    }

    private function image(string $path): string
    {
        $file = UPLOAD_PATH . '/' . $path;
        copy(dirname(__DIR__, 4) . '/public/assets/img/cross.png', $file);
        return $file;
    }

    /** @return list<string> each image's file, left to right */
    private function images(string $html): array
    {
        return array_map(
            static fn($image): string => (string) $image->getAttribute('src'),
            iterator_to_array($this->parse($html)->querySelectorAll('img'))
        );
    }

    private function parse(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', LIBXML_NOERROR);
    }
}
