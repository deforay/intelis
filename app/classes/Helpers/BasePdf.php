<?php

namespace App\Helpers;

use Override;
use App\Utilities\LoggerUtility;
use TCPDF_IMAGES;
use setasign\Fpdi\Tcpdf\Fpdi;

/**
 * Base class for every PDF the app builds.
 *
 * PDF HTML carries text from the database, such as patient and facility names,
 * and TCPDF 6 receives no security fixes. Two hooks keep that HTML from
 * fetching URLs, embedding server files, adding scripts or script links, or
 * stopping a print run (TCPDF throws on a <form> without an action):
 *
 * getHtmlDomArray() runs before TCPDF parses the HTML:
 *  - it removes <link> tags, because TCPDF fetches a linked stylesheet while
 *    it parses
 *  - it escapes a "<" that cannot start a tag, such as the one in "Volume
 *    <1ml". TCPDF reads everything from a "<" to the next ">" as a tag, so the
 *    text after it was lost up to the end of the next tag.
 *
 * openHTMLTagHandler() sees each tag after TCPDF has parsed it:
 *  - an image must be raster data, or a raster file inside WEB_ROOT. An
 *    approved file is passed to TCPDF as its real path, with DOCUMENT_ROOT
 *    hidden, so TCPDF loads exactly the file that was checked.
 *  - a list may not use an image as its bullet
 *  - a link may only be #... or http(s)://
 *  - form fields, forms and <tcpdf> tags render as plain text
 *  - on* attributes are removed
 * Anything else is dropped and logged.
 *
 * Image(), ImageSVG() and ImageEps() load only image data ('@...') or a local
 * file that exists. TCPDF 6 fetches a URL, or a "*" external stream, and
 * follows redirects while it does (GHSA-w76r-cf73-c2vx). This also covers the
 * images an SVG references, because TCPDF loads them through Image().
 *
 * It extends FPDI's TCPDF class, which itself extends TCPDF, so classes that
 * import pages and classes that do not share this one parent.
 */
class BasePdf extends Fpdi
{
    private const INERT_TAGS = ['form', 'input', 'textarea', 'select', 'tcpdf'];

    /** @var array<string, string|false> real path of an approved image file, or false when refused */
    private static array $imageSources = [];

    // phpcs:disable PSR1.Methods.CamelCapsMethodName -- TCPDF names these methods
    #[Override]
    public function Image($file, $x = null, $y = null, $w = 0, $h = 0, $type = '', $link = '', $align = '', $resize = false, $dpi = 300, $palign = '', $ismask = false, $imgmask = false, $border = 0, $fitbox = false, $hidden = false, $fitonpage = false, $alt = false, $altimgs = []) // phpcs:ignore Generic.Files.LineLength
    {
        return self::isLocalImage($file, 'image') ? parent::Image(...func_get_args()) : false;
    }

    #[Override]
    public function ImageSVG($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $align = '', $palign = '', $border = 0, $fitonpage = false) // phpcs:ignore Generic.Files.LineLength
    {
        return self::isLocalImage($file, 'svg image') ? parent::ImageSVG(...func_get_args()) : false;
    }

    #[Override]
    public function ImageEps($file, $x = null, $y = null, $w = 0, $h = 0, $link = '', $useBoundingBox = true, $align = '', $palign = '', $border = 0, $fitonpage = false, $fixoutvals = false) // phpcs:ignore Generic.Files.LineLength
    {
        return self::isLocalImage($file, 'eps image') ? parent::ImageEps(...func_get_args()) : false;
    }

    /**
     * A file or sound annotation embeds the file named in $opt['FS'], and a
     * form field draws the icons named in $opt['mk']['i'], ['ri'] and ['ix'].
     * TCPDF sends an http(s) request to check that a URL in any of them exists.
     */
    #[Override]
    public function Annotation($x, $y, $w, $h, $text, $opt = ['Subtype' => 'Text'], $spaces = 0)
    {
        if (!self::isLocalAttachment($opt, 'annotation')) {
            return;
        }
        foreach (['i', 'ri', 'ix'] as $icon) {
            if (!self::isLocalAttachment(['FS' => $opt['mk'][$icon] ?? ''], 'annotation icon')) {
                return;
            }
        }
        parent::Annotation(...func_get_args());
    }

    #[Override]
    public function EmbedFile($opt)
    {
        if (self::isLocalAttachment($opt, 'embedded file')) {
            parent::EmbedFile($opt);
        }
    }
    // phpcs:enable PSR1.Methods.CamelCapsMethodName

    /**
     * True when $opt names no file in 'FS', or names a local file.
     */
    private static function isLocalAttachment(mixed $opt, string $kind): bool
    {
        $file = is_array($opt) ? ($opt['FS'] ?? '') : '';
        if ($file === '' || (is_string($file) && self::isLocalPath($file) && is_file($file))) {
            return true;
        }
        self::logDropped($kind, is_string($file) ? $file : get_debug_type($file));
        return false;
    }

    /**
     * False for a URL, a "//host" path and a "*" external stream. Checked
     * before is_file(), which would connect for ftp://.
     */
    private static function isLocalPath(string $file): bool
    {
        return !str_contains($file, '://') && !str_starts_with($file, '//') && !str_starts_with($file, '*');
    }

    /**
     * TCPDF reads every image, embedded file and stylesheet here. Its own
     * reader treats a failed read, and a file whose content is "0", as
     * missing, then retries the path under DOCUMENT_ROOT and as a URL on the
     * SCRIPT_URI host. This reads a local file only: its contents, or false.
     * A URL, a "//host" path and a "*" external stream give false.
     */
    #[Override]
    protected function getCachedFileContents($file)
    {
        if (!is_string($file) || $file === '') {
            return false;
        }
        if (!array_key_exists($file, $this->fileContentCache)) {
            $readable = self::isLocalPath($file) && is_file($file) && is_readable($file);
            $this->fileContentCache[$file] = $readable ? @file_get_contents($file) : false;
        }
        return $this->fileContentCache[$file];
    }

    /**
     * True for image data ('@...') or a local file that exists and is not
     * empty. A "scheme://" path is refused before is_file(), which would
     * connect for ftp://. is_file() is false for http://, for a "*" external
     * stream and for a path that names no file. TCPDF reads an empty file as
     * unreadable and then tries a URL on the SCRIPT_URI host.
     */
    private static function isLocalImage(mixed $file, string $kind): bool
    {
        if (!is_string($file) || $file === '' || $file[0] === '@') {
            // TCPDF returns false for an empty file name itself
            return true;
        }
        $local = !str_contains($file, '://') && is_file($file) && filesize($file) > 0;
        if (!$local) {
            self::logDropped($kind, $file);
        }
        return $local;
    }

    #[Override]
    protected function getHtmlDomArray($html)
    {
        $html = preg_replace_callback('/<link([^\>]*?)>/is', function (array $match): string {
            self::logDropped('link', $match[1]);
            return '';
        }, (string) $html);

        // A tag starts with a letter, "/" (closing tag), "!" (comment) or "?"
        $html = preg_replace('~<(?![a-zA-Z/!?])~', '&lt;', $html);

        return parent::getHtmlDomArray($html);
    }

    #[Override]
    protected function openHTMLTagHandler($dom, $key, $cell)
    {
        $tag = (string) ($dom[$key]['value'] ?? '');
        $attributes = $dom[$key]['attribute'] ?? [];

        if (is_array($attributes)) {
            foreach (array_keys($attributes) as $name) {
                if (str_starts_with(strtolower((string) $name), 'on')) {
                    unset($dom[$key]['attribute'][$name]);
                }
            }
        }

        // A list item takes its bullet from its parent list. An image bullet
        // ("img|type|width|height|file") would load that file unchecked.
        foreach ([$key, $dom[$key]['parent'] ?? null] as $listKey) {
            if ($listKey === null || !isset($dom[$listKey])) {
                continue;
            }
            foreach (['type', 'listtype'] as $field) {
                $value = $field === 'type'
                    ? ($dom[$listKey]['attribute']['type'] ?? null)
                    : ($dom[$listKey]['listtype'] ?? null);
                if (is_string($value) && str_starts_with(strtolower(trim($value)), 'img|')) {
                    self::logDropped('list image', $value);
                    if ($field === 'type') {
                        unset($dom[$listKey]['attribute']['type']);
                    } else {
                        $dom[$listKey]['listtype'] = '';
                    }
                }
            }
        }

        if (in_array($tag, self::INERT_TAGS, true)) {
            self::logDropped($tag, (string) ($attributes['type'] ?? ''));
            $dom[$key]['value'] = 'span';
        } elseif ($tag === 'img' && isset($attributes['src'])) {
            $src = (string) $attributes['src'];
            if ($src !== '') {
                $source = self::imageSource($src);
                if ($source === false) {
                    self::logDropped('img', $src);
                    $source = '';
                }
                $dom[$key]['attribute']['src'] = $source;
            }
        } elseif ($tag === 'a' && isset($attributes['href'])) {
            $href = trim((string) $attributes['href']);
            if (!preg_match('~^(#|https?://)~i', $href)) {
                self::logDropped('a', $href);
                unset($dom[$key]['attribute']['href']);
            }
        }

        if ($tag !== 'img') {
            return parent::openHTMLTagHandler($dom, $key, $cell);
        }

        // An approved file src is already the real path. TCPDF prefixes
        // DOCUMENT_ROOT to a path that does not contain it, and then tries other
        // locations and URLs for a file it cannot find, so it reads no
        // DOCUMENT_ROOT while it loads the image.
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = '';
        try {
            return parent::openHTMLTagHandler($dom, $key, $cell);
        } finally {
            $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
        }
    }

    /**
     * The src TCPDF should load for an image, or false to drop it.
     *
     * A data image becomes data:image/<type>, with the type read from its
     * bytes, because TCPDF treats an '@' stream that contains "<svg" anywhere
     * as SVG, even a PNG with that text in its metadata. A file becomes its
     * real path, so TCPDF stores an image used many times only once.
     */
    private static function imageSource(string $src): string|false
    {
        $data = null;
        if ($src[0] === '@') {
            $data = base64_decode(substr($src, 1), true);
        } elseif (preg_match('@^data:image/[^;]*;base64,(.*)@s', $src, $match)) {
            $data = base64_decode($match[1], true);
        }

        if ($data !== null) {
            $size = $data === false ? false : @getimagesizefromstring($data);
            return self::isRaster($size) ? 'data:' . $size['mime'] . ';base64,' . base64_encode($data) : false;
        }

        // Data images are large and rarely repeat, so only files are cached
        if (!array_key_exists($src, self::$imageSources)) {
            $file = self::imageFileInsideWebRoot($src);
            // TCPDF picks its parser for a file from the extension: .svg, .ai
            // and .eps go to the vector parsers whatever the file holds.
            $vector = $file !== null
                && in_array(TCPDF_IMAGES::getImageFileType($file), ['svg', 'ai', 'eps'], true);
            self::$imageSources[$src] = $file !== null && !$vector && self::isRaster(@getimagesize($file))
                ? $file
                : false;
        }
        return self::$imageSources[$src];
    }

    /**
     * Raster only. SVG can make TCPDF fetch the files it references. From PHP
     * 8.5, getimagesize() recognises SVG, so a size alone no longer proves a
     * raster image.
     *
     * @param array<int|string, mixed>|false $size from getimagesize()
     */
    private static function isRaster(array|false $size): bool
    {
        return $size !== false && $size['mime'] !== 'image/svg+xml';
    }

    /**
     * Result PDFs use root-relative paths such as /assets/img/cross.png and
     * absolute paths such as UPLOAD_PATH signatures. Both resolve inside
     * WEB_ROOT, on the web and on the command line alike.
     */
    private static function imageFileInsideWebRoot(string $src): ?string
    {
        $root = realpath(WEB_ROOT);
        if ($root === false) {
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

    private static function logDropped(string $tag, string $value): void
    {
        LoggerUtility::logWarning('PDF HTML: dropped a disallowed <' . $tag . '> tag or attribute', [
            'value' => mb_substr($value, 0, 200),
        ]);
    }
}
