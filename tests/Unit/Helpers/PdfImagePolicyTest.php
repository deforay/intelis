<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use App\Helpers\PdfImagePolicy;
use PHPUnit\Framework\TestCase;

/**
 * A PDF embeds only raster files inside WEB_ROOT. The file's content and its
 * extension are checked apart: either one alone can send it to a vector parser.
 */
final class PdfImagePolicyTest extends TestCase
{
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10">'
        . '<rect width="10" height="10"/></svg>';

    private string $dir;
    private string $png;

    protected function setUp(): void
    {
        $this->dir = WEB_ROOT . DIRECTORY_SEPARATOR . 'pdf-image-policy-test-' . getmypid();
        mkdir($this->dir, 0777, true);
        $this->png = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/img/cross.png');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testARasterFileInsideWebRootIsAllowed(): void
    {
        $file = $this->write('cross.png', $this->png);

        self::assertSame(realpath($file), PdfImagePolicy::rasterFile($file));
    }

    public function testSvgContentUnderARasterNameIsRefused(): void
    {
        self::assertNull(PdfImagePolicy::rasterFile($this->write('logo.png', self::SVG)));
    }

    public function testRasterContentUnderAVectorNameIsRefused(): void
    {
        self::assertNull(PdfImagePolicy::rasterFile($this->write('logo.svg', $this->png)));
        self::assertNull(PdfImagePolicy::rasterFile($this->write('logo.eps', $this->png)));
    }

    public function testAFileOutsideWebRootIsRefused(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'outside') . '.png';
        file_put_contents($outside, $this->png);
        try {
            self::assertNull(PdfImagePolicy::rasterFile($outside));
        } finally {
            unlink($outside);
        }
    }

    public function testAPathThatEscapesWebRootIsRefused(): void
    {
        $this->write('cross.png', $this->png);
        $outside = tempnam(sys_get_temp_dir(), 'outside') . '.png';
        file_put_contents($outside, $this->png);
        try {
            $escape = $this->dir . str_repeat('/..', 20) . $outside;
            self::assertNull(PdfImagePolicy::rasterFile($escape));
        } finally {
            unlink($outside);
        }
    }

    public function testAnEmptyPathIsRefused(): void
    {
        self::assertNull(PdfImagePolicy::rasterFile(''));
    }

    private function write(string $name, string $bytes): string
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($file, $bytes);
        return $file;
    }
}
