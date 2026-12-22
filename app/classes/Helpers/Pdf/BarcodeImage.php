<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use Mpdf\Barcode;
use Mpdf\Barcode\BarcodeException;

/**
 * A barcode as an SVG image, for a PrintDocument. Every PdfRenderer prints an
 * image, so no report needs a library's own barcode markup.
 *
 * The types are those of the Barcode Format setting: C39, C39+, C128 and
 * QRCODE.
 */
final class BarcodeImage
{
    /**
     * An <img> of $text's barcode, $widthMm by $heightMm. A QR code is a square
     * of $heightMm. Returns '' when the type cannot hold the text: Code 39 has
     * no underscore, for one. The report prints the text itself too. Code 39 has
     * capital letters only, so "ab-1" reads as "AB-1": a sample search ignores case.
     */
    public static function html(string $text, string $type, float $widthMm, float $heightMm): string
    {
        if ($text === '') {
            return '';
        }
        if ($type === 'QRCODE') {
            return self::img(QrCodeImage::dataUri($text), $heightMm, $heightMm);
        }
        // mPDF works out a Code 39 check character before it looks for unknown ones.
        if (str_starts_with($type, 'C39') && preg_match('~^[0-9A-Z. $/+%-]+$~iD', $text) !== 1) {
            return '';
        }
        try {
            // Code 128 B holds every printable ASCII character.
            $code = (new Barcode())->getBarcodeArray($text, $type === 'C128' ? 'C128B' : $type);
        } catch (BarcodeException) {
            return '';
        }
        if ($code === false) {
            return '';
        }

        // The drawing has the image's own proportions, so nothing stretches it.
        $height = $code['maxw'] * $heightMm / $widthMm;
        $path = '';
        $x = 0;
        foreach ($code['bcode'] as ['t' => $dark, 'w' => $width]) {
            if ($dark) {
                $path .= "M{$x} 0h{$width}v{$height}h-{$width}z";
            }
            $x += $width;
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $code['maxw'] . ' ' . $height . '">'
            . '<path d="' . $path . '" fill="#000"/></svg>';
        return self::img('data:image/svg+xml;base64,' . base64_encode($svg), $widthMm, $heightMm);
    }

    private static function img(string $src, float $widthMm, float $heightMm): string
    {
        return '<img src="' . $src . '" style="width:' . $widthMm . 'mm;height:' . $heightMm . 'mm;" alt="">';
    }
}
