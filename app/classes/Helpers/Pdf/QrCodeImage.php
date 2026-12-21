<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;

/**
 * A QR code as an SVG image, for a PrintDocument. Every PdfRenderer prints an
 * image, so no report needs a library's own barcode markup.
 *
 * BaconQrCode works out the modules. The SVG draws only the dark ones, as
 * vector shapes: text the code overlaps still shows between them, and the
 * code stays sharp at any size.
 */
final class QrCodeImage
{
    /**
     * An <img> of the QR code for $text, $sizeMm square, placed on the page
     * $leftMm and $topMm from its top left corner. Error correction H, as the
     * reports have always printed it.
     */
    public static function html(string $text, float $leftMm, float $topMm, float $sizeMm): string
    {
        $size = $sizeMm . 'mm';
        return '<div style="position:absolute;left:' . $leftMm . 'mm;top:' . $topMm . 'mm;width:' . $size
            . ';height:' . $size . ';"><img src="' . self::dataUri($text) . '" style="width:' . $size
            . ';height:' . $size . ';" alt="" /></div>';
    }

    /** The SVG as a data: URI. */
    public static function dataUri(string $text): string
    {
        // No ECI prefix: some readers cannot read a code that starts with one.
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::H(), Encoder::DEFAULT_BYTE_MODE_ENCODING, null, false)
            ->getMatrix();
        $rows = [];
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                $rows[$y][$x] = $matrix->get($x, $y) === 1 ? 1 : 0;
            }
        }
        return 'data:image/svg+xml;base64,' . base64_encode(
            self::svg(['num_rows' => $matrix->getHeight(), 'num_cols' => $matrix->getWidth(), 'bcode' => $rows])
        );
    }

    /**
     * Draws a QR code's modules, row by row, 1 for a dark one: one
     * rectangle, in one path, for each run of dark modules along a row, and
     * nothing for a light one. A square per module would leave faint seams
     * where a viewer smooths its edges, and a reader may then miss the code.
     *
     * @param array{num_rows?: int, num_cols?: int, bcode?: array<int, array<int, int>>} $code
     */
    public static function svg(array $code): string
    {
        $rows = (int) ($code['num_rows'] ?? 0);
        $cols = (int) ($code['num_cols'] ?? 0);
        if ($rows === 0 || $cols === 0) {
            throw new RuntimeException('Could not make a QR code');
        }
        $path = '';
        foreach ($code['bcode'] ?? [] as $y => $row) {
            $start = null;
            foreach ([...array_values($row), 0] as $x => $dark) {
                if ($dark && $start === null) {
                    $start = $x;
                } elseif (!$dark && $start !== null) {
                    $length = $x - $start;
                    $path .= 'M' . $start . ' ' . (int) $y . 'h' . $length . 'v1h-' . $length . 'z';
                    $start = null;
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $cols . ' ' . $rows . '">'
            . '<path d="' . $path . '" fill="#000"/></svg>';
    }
}
