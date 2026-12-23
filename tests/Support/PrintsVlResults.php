<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Utilities\DownloadTokenUtility;
use App\Utilities\MiscUtility;

/** Prints VL results for a PdfOutputTestCase, and finds the smiley and rejected faces on them. */
trait PrintsVlResults
{
    protected function vlPdf(string $ids = '1,2'): string
    {
        $file = DownloadTokenUtility::resolve($this->resultPrint('vl', ids: $ids), $reason);
        self::assertNotNull($file, "the print answered with a token ($reason)");
        $pdf = (string) file_get_contents($file);
        unlink($file);
        return $pdf;
    }

    /** Runs $check with the faces where the app keeps them. The test's web folder has none. */
    protected function withFaces(callable $check): void
    {
        $folder = WEB_ROOT . '/assets/img';
        MiscUtility::makeDirectory($folder, 0777, true);
        $faces = ['smiley_frown.png', 'smiley_smile.png', 'cross.png'];
        foreach ($faces as $name) {
            copy(ROOT_PATH . "/public/assets/img/$name", "$folder/$name");
        }
        try {
            $check();
        } finally {
            foreach ($faces as $name) {
                if (is_file("$folder/$name")) {
                    unlink("$folder/$name");
                }
            }
        }
    }

    /** How many times the PDF prints a picture as wide as a face file. The test's logo and signature differ. */
    protected static function faces(string $pdf): int
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'faces');
        file_put_contents($file, $pdf);
        $list = (string) shell_exec('pdfimages -list ' . escapeshellarg($file));
        unlink($file);
        $widths = [];
        foreach (['smiley_frown.png', 'smiley_smile.png', 'cross.png'] as $name) {
            $widths[] = (getimagesize(ROOT_PATH . "/public/assets/img/$name") ?: [0])[0];
        }
        preg_match_all('/^\s*\d+\s+\d+\s+image\s+(\d+)\s/m', $list, $found);
        return count(array_filter($found[1], static fn(string $width): bool => in_array((int) $width, $widths, true)));
    }
}
