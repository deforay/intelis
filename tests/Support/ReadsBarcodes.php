<?php

declare(strict_types=1);

namespace Tests\Support;

/** Reads a printed PDF's barcodes as a scanner does. For a PHPUnit test case. */
trait ReadsBarcodes
{
    /** @return list<string> what a scanner reads on the page, row by row, each from left to right */
    private static function barcodes(string $pdf, int $page, string $type = 'code39'): array
    {
        if (trim((string) shell_exec('command -v zbarimg')) === '') {
            self::markTestSkipped('Install zbar (zbarimg) to read the barcodes.');
        }
        $file = tempnam(sys_get_temp_dir(), 'barcodes');
        file_put_contents($file, $pdf);
        // At the resolution of an office printer
        shell_exec("pdftoppm -singlefile -f $page -l $page -r 300 -png " . escapeshellarg($file) . ' '
            . escapeshellarg($file));
        $read = shell_exec('zbarimg --raw --polygon -q -Sdisable '
            . escapeshellarg("-S$type.enable") . ' ' . escapeshellarg("$file.png"));
        unlink($file);
        unlink("$file.png");
        // "+1771,+1884 +1773,+2238 ...:R-VL-TEST-0001"
        preg_match_all('/^\+?(-?\d+),\+?(-?\d+)[^:]*:(.+)$/m', (string) $read, $found, PREG_SET_ORDER);
        // Codes less than 5 mm apart in height are on one row
        usort($found, static fn(array $a, array $b): int => abs((int) $a[2] - (int) $b[2]) < 60
            ? (int) $a[1] <=> (int) $b[1]
            : (int) $a[2] <=> (int) $b[2]);
        return array_column($found, 3);
    }
}
