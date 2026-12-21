<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * A font folder with only the fonts the vendor package keeps: DejaVu Sans,
 * as .github/workflows/vendor-package.yml strips mPDF's ttfonts. A test passes
 * it as mPDF's fontDir to print as a lab server does.
 */
trait PackagedMpdfFonts
{
    private static function packagedFonts(): string
    {
        $dir = self::packagedFontsDir();
        if (!is_dir($dir)) {
            mkdir($dir);
            foreach (glob(dirname(__DIR__, 2) . '/vendor/mpdf/mpdf/ttfonts/DejaVuSans*') ?: [] as $font) {
                copy($font, $dir . '/' . basename($font));
            }
        }
        return $dir;
    }

    public static function tearDownAfterClass(): void
    {
        $dir = self::packagedFontsDir();
        if (is_dir($dir)) {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    private static function packagedFontsDir(): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mpdf-packaged-fonts-' . getmypid();
    }
}
