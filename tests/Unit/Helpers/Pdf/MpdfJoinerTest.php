<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers\Pdf;

use App\Helpers\Pdf\MpdfJoiner;
use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PackagedMpdfFonts;

/**
 * The joiner keeps every page of every file, in order, at its own size, also
 * past the 50 files it joins in one part, and leaves no part behind. The pdf
 * CI shard runs the "poppler" group, since only it installs poppler.
 */
#[Group('poppler')]
final class MpdfJoinerTest extends TestCase
{
    use PackagedMpdfFonts;

    private string $dir;

    protected function setUp(): void
    {
        if (trim((string) shell_exec('command -v pdftotext')) === '') {
            self::markTestSkipped('Install poppler (pdftotext) to read the PDF.');
        }
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf-joiner-test-' . getmypid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir);
        }
    }

    public function testEveryPageOfEveryFileIsKeptInOrder(): void
    {
        $first = $this->pdf('<p>first-a</p><div style="page-break-before:always;">first-b</div>');
        $second = $this->pdf('<p>second</p>', 'A5', 'L');
        $output = $this->dir . '/joined.pdf';

        // With only the fonts the vendor package keeps.
        (new MpdfJoiner(['fontDir' => [self::packagedFonts()]]))->joinFiles([$first, $second], $output);

        self::assertSame(['first-a', 'first-b', 'second'], $this->pageWords($output));
        $info = (string) shell_exec('pdfinfo -f 1 -l 3 ' . escapeshellarg($output));
        self::assertMatchesRegularExpression('/^Page\s+1 size:\s+595\.\d+ x 841\.\d+ pts/m', $info, 'A4 stays A4');
        $landscape = '/^Page\s+3 size:\s+595\.\d+ x 419\.\d+ pts/m';
        self::assertMatchesRegularExpression($landscape, $info, 'A5 landscape stays so');
    }

    public function testALongListIsJoinedInPartsAndNoPartIsLeft(): void
    {
        $files = [];
        for ($n = 1; $n <= 51; $n++) {
            $files[] = $this->pdf("<p>sample-$n</p>");
        }
        $output = $this->dir . '/joined.pdf';

        (new MpdfJoiner())->joinFiles($files, $output);

        self::assertSame(array_map(static fn(int $n): string => "sample-$n", range(1, 51)), $this->pageWords($output));
        self::assertSame([], glob($output . '.part*') ?: [], 'no part is left behind');
    }

    /**
     * Past 50 files the parts are joined too, and still hold each font and image once.
     * Two images that differ only in their transparency both stay.
     */
    public function testFontsAndImagesAreHeldOnce(): void
    {
        $images = [];
        foreach ([0, 60] as $alpha) {
            $picture = imagecreatetruecolor(30, 30);
            imagesavealpha($picture, true);
            imagealphablending($picture, false);
            imagefill($picture, 0, 0, (int) imagecolorallocatealpha($picture, 200, 30, 30, $alpha));
            imagesetpixel($picture, 1, 1, (int) imagecolorallocatealpha($picture, 200, 30, 30, 100));
            imagepng($picture, $images[] = $this->dir . "/logo-$alpha.png");
        }
        $files = [];
        for ($n = 1; $n <= 53; $n++) {
            $files[] = $this->pdf("<p>sample-$n <b>bold</b></p><img src=\"{$images[$n % 2]}\">");
        }
        $output = $this->dir . '/joined.pdf';

        (new MpdfJoiner())->joinFiles($files, $output);

        $bytes = (string) file_get_contents($output);
        self::assertSame(2, substr_count($bytes, '/Length1'), 'the regular and the bold font');
        $list = (string) shell_exec('pdfimages -list ' . escapeshellarg($output) . ' | tail -n +3');
        preg_match_all('/^\s+(\d+)\s+\d+\s+(image|smask)\s.*?(\d+)\s+0\s+\d+\s+\d+\s+\S+\s+\S+$/m', $list, $rows);
        self::assertSame(range(1, 53), array_values(array_unique(array_map(intval(...), $rows[1]))), $list);
        $objects = array_combine($rows[1], $rows[3]);
        self::assertCount(2, array_unique($objects), 'each image once');
        self::assertNotSame($objects['1'], $objects['2'], 'each page keeps its own image');
        self::assertSame($objects['1'], $objects['53']);
        self::assertSame('', trim((string) shell_exec('pdftotext ' . escapeshellarg($output) . ' - 2>&1 >/dev/null')));
    }

    /**
     * A part closes the files it read before the next part opens its own, so a
     * print of many samples stays within the open-file limit. Here the joining
     * process may hold 80 files open, and joins 130.
     */
    public function testEachPartClosesItsFilesBeforeTheNext(): void
    {
        $one = $this->pdf('<p>sample</p>');
        $files = [];
        for ($n = 1; $n <= 130; $n++) {
            $files[] = $file = $this->dir . "/many-$n.pdf";
            copy($one, $file);
        }
        $list = $this->dir . '/files.json';
        file_put_contents($list, json_encode($files));
        $script = sprintf(
            'require %s; (new App\Helpers\Pdf\MpdfJoiner(["tempDir" => %s]))'
                . '->joinFiles(json_decode(file_get_contents(%s), true), %s); echo "joined";',
            var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true),
            var_export($this->dir, true),
            var_export($list, true),
            var_export($this->dir . '/joined.pdf', true)
        );
        $php = escapeshellarg(PHP_BINARY);
        $out = (string) shell_exec("ulimit -n 80 && $php -r " . escapeshellarg($script) . ' 2>&1');

        self::assertSame('joined', trim($out));
        self::assertCount(130, $this->pageWords($this->dir . '/joined.pdf'));
    }

    public function testAFileThatIsNoPdfIsRefused(): void
    {
        $broken = $this->dir . '/broken.pdf';
        file_put_contents($broken, 'not a pdf');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('broken.pdf');
        (new MpdfJoiner())->joinFiles([$this->pdf('<p>fine</p>'), $broken], $this->dir . '/joined.pdf');
    }

    public function testNoFilesIsRefused(): void
    {
        $this->expectException(RuntimeException::class);
        (new MpdfJoiner())->joinFiles([], $this->dir . '/joined.pdf');
    }

    private function pdf(string $body, string $format = 'A4', string $orientation = 'P'): string
    {
        static $count = 0;
        $file = $this->dir . '/in-' . ++$count . '.pdf';
        file_put_contents($file, (new MpdfRenderer())->render(
            new PrintDocument(body: $body, format: $format, orientation: $orientation)
        ));
        return $file;
    }

    /** @return list<string> each page's text, trimmed */
    private function pageWords(string $file): array
    {
        $pages = explode("\f", (string) shell_exec('pdftotext ' . escapeshellarg($file) . ' -'));
        array_pop($pages);
        return array_map('trim', $pages);
    }
}
