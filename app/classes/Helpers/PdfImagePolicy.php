<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * The image files a PDF may embed: raster files inside WEB_ROOT, nothing else.
 *
 * SVG can make a PDF library fetch the files it references. A path outside
 * WEB_ROOT can embed any file the server can read. BasePdf (TCPDF) and the
 * mPDF renderers both check here, so the two engines keep one rule.
 */
final class PdfImagePolicy
{
    /** PDF libraries send these extensions to a vector parser, whatever the file holds. */
    private const VECTOR_EXTENSIONS = ['svg', 'svgz', 'ai', 'eps'];

    /**
     * The real path of $src when it names a raster file inside WEB_ROOT, else null.
     */
    public static function rasterFile(string $src): ?string
    {
        $file = self::fileInsideWebRoot($src);
        if ($file === null) {
            return null;
        }
        if (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::VECTOR_EXTENSIONS, true)) {
            return null;
        }
        return self::isRaster(@getimagesize($file)) ? $file : null;
    }

    /**
     * Raster only. From PHP 8.5, getimagesize() recognises SVG, so a size
     * alone no longer proves a raster image.
     *
     * @param array<int|string, mixed>|false $size from getimagesize()
     */
    public static function isRaster(array|false $size): bool
    {
        return $size !== false && $size['mime'] !== 'image/svg+xml';
    }

    /**
     * Result PDFs use root-relative paths such as /assets/img/cross.png and
     * absolute paths such as UPLOAD_PATH signatures. Both resolve inside
     * WEB_ROOT, on the web and on the command line alike.
     */
    public static function fileInsideWebRoot(string $src): ?string
    {
        $root = realpath(WEB_ROOT);
        if ($root === false || $src === '') {
            return null;
        }
        $candidates = [$src];
        if ($src[0] === '/') {
            $candidates[] = $root . urldecode($src);
        }
        foreach ($candidates as $candidate) {
            $path = realpath($candidate);
            if ($path !== false && is_file($path) && str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                return $path;
            }
        }
        return null;
    }
}
