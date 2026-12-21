<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers\Pdf;

use App\Helpers\Pdf\QrCodeImage;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use PHPUnit\Framework\TestCase;

/**
 * The QR code image draws exactly the dark modules of the code, and nothing
 * for a light one, at error correction H, and sits where the report places it.
 * Tests\Integration\PdfOtherResultOutputTest reads the printed codes back.
 */
final class QrCodeImageTest extends TestCase
{
    private const LINK = 'https://sts.example.org/cd4/results/view.php?q=abc%2B123';

    public function testTheImageDrawsEachDarkModuleAndNothingElse(): void
    {
        $svg = QrCodeImage::svg(['num_rows' => 3, 'num_cols' => 4, 'bcode' => [
            [1, 1, 0, 1],
            [0, 0, 0, 0],
            [1, 0, 1, 1],
        ]]);

        self::assertSame(['0 0', '1 0', '3 0', '0 2', '2 2', '3 2'], $this->squares($svg));
        self::assertStringContainsString('viewBox="0 0 4 3"', $svg);
        self::assertStringNotContainsString('<rect', $svg, 'no background hides what the code overlaps');
    }

    public function testAnEmptyCodeIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        QrCodeImage::svg(['num_rows' => 0, 'num_cols' => 0, 'bcode' => []]);
    }

    public function testTheLinkIsEncodedAtTheHighestErrorCorrection(): void
    {
        $encoding = Encoder::DEFAULT_BYTE_MODE_ENCODING;
        $expected = Encoder::encode(self::LINK, ErrorCorrectionLevel::H(), $encoding, null, false)->getMatrix();
        $dark = [];
        for ($y = 0; $y < $expected->getHeight(); $y++) {
            for ($x = 0; $x < $expected->getWidth(); $x++) {
                if ($expected->get($x, $y) === 1) {
                    $dark[] = "$x $y";
                }
            }
        }
        $svg = $this->svg(QrCodeImage::dataUri(self::LINK));

        self::assertSame($dark, $this->squares($svg));
        // Level H takes more modules than level L for the same link.
        $low = Encoder::encode(self::LINK, ErrorCorrectionLevel::L(), $encoding, null, false);
        self::assertGreaterThan($low->getMatrix()->getWidth(), $expected->getWidth());
    }

    public function testTheCodeSitsWhereThePageSays(): void
    {
        $html = QrCodeImage::html(self::LINK, 150, 170, 30);

        self::assertStringStartsWith(
            '<div style="position:absolute;left:150mm;top:170mm;width:30mm;height:30mm;">',
            $html
        );
        self::assertStringContainsString('style="width:30mm;height:30mm;"', $html);
        self::assertSame(1, preg_match('/src="(data:image\/svg\+xml;base64,[^"]+)"/', $html, $m));
        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $this->svg($m[1]));
    }

    /** @return list<string> "x y" of each module the path's rectangles cover, in order */
    private function squares(string $svg): array
    {
        self::assertSame(1, preg_match('/<path d="([^"]*)"/', $svg, $m));
        preg_match_all('/M(\d+) (\d+)h(\d+)v1h-(\d+)z/', $m[1], $runs, PREG_SET_ORDER);
        $drawn = array_sum(array_map(static fn(array $r): int => strlen($r[0]), $runs));
        self::assertSame(strlen($m[1]), $drawn, 'the path draws only one-module-high rectangles');
        $squares = [];
        foreach ($runs as [, $x, $y, $length, $back]) {
            self::assertSame($length, $back, 'each rectangle closes on itself');
            for ($i = 0; $i < (int) $length; $i++) {
                $squares[] = ((int) $x + $i) . " $y";
            }
        }
        return $squares;
    }

    private function svg(string $uri): string
    {
        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        return (string) base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
    }
}
