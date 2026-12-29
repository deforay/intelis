<?php

declare(strict_types=1);

namespace App\Utilities;

use Gettext\Loader\MoLoader;
use ParseError;
use Throwable;

/**
 * A locale's translations, as an array of original text => translation.
 *
 * The .mo file is read once and written out as a PHP file that returns the array.
 * OPcache keeps that file in shared memory, so a request loads the whole catalogue
 * for about the cost of an include, and the session holds only the locale code.
 *
 * The translations used to be parsed from the .mo on every request and stored in
 * the session: about 4 MB a French-speaking user, read and written back on every
 * page and AJAX call while the session lock was held.
 *
 * The cache file is named after the .mo file's size and modification time, so an
 * updated catalogue gets a new file, which OPcache compiles fresh even when it does
 * not check timestamps. Older files for the locale are removed. A damaged cache file
 * is deleted and built again. If the cache cannot be written, the request uses the
 * .mo file directly, as before. A command-line run always does.
 */
final class TranslationCatalog
{
    private const string DOMAIN = 'messages';

    /** @var array<string, array<string, string>> locale => catalogue, this request */
    private static array $loaded = [];

    /** For tests: whether to behave as a command-line run; null asks PHP. */
    private static ?bool $cli = null;

    /** @return array<string, string> original text => translation; empty if there is none */
    public static function get(string $locale): array
    {
        if (isset(self::$loaded[$locale])) {
            return self::$loaded[$locale];
        }
        return self::$loaded[$locale] = self::load($locale);
    }

    /** For tests: forget what this request loaded, and choose command line or web. */
    public static function reset(?bool $cli = null): void
    {
        self::$loaded = [];
        self::$cli = $cli;
    }

    /** @return array<string, string> */
    private static function load(string $locale): array
    {
        // A locale names a directory and a file: letters and an underscore only.
        if (preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $locale) !== 1) {
            return [];
        }
        $moFile = APPLICATION_PATH . "/locales/$locale/LC_MESSAGES/" . self::DOMAIN . '.mo';
        $stat = @stat($moFile);
        if ($stat === false) {
            return [];
        }

        // A command-line run reads the .mo file: it has no OPcache to keep the cache
        // in, and it often runs as root, whose files the web server could not replace.
        if (self::$cli ?? PHP_SAPI === 'cli') {
            return self::parse($moFile) ?? [];
        }

        $cacheDir = CACHE_PATH . '/translations';
        $fingerprint = hash('xxh128', $stat['size'] . '|' . $stat['mtime']);
        $cacheFile = "$cacheDir/$locale-$fingerprint.php";

        if (is_file($cacheFile)) {
            try {
                $catalogue = include $cacheFile;
            } catch (ParseError) {
                $catalogue = null;
            }
            if (is_array($catalogue)) {
                return $catalogue;
            }
            LoggerUtility::logWarning('Rebuilding a damaged translation cache file', ['file' => $cacheFile]);
            self::discard($cacheFile);
        }

        $catalogue = self::parse($moFile);
        // A file that could not be read is not cached: the next request tries again.
        if ($catalogue !== null) {
            self::write($cacheDir, $cacheFile, $locale, $catalogue);
        }
        return $catalogue ?? [];
    }

    /** The rebuilt file has the same name, so OPcache must forget the damaged one. */
    private static function discard(string $cacheFile): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($cacheFile, true);
        }
        @unlink($cacheFile);
    }

    /** @return array<string, string>|null null if the file could not be read */
    private static function parse(string $moFile): ?array
    {
        try {
            $translations = (new MoLoader())->loadFile($moFile);
        } catch (Throwable $e) {
            LoggerUtility::logError('Could not read translations', ['file' => $moFile, 'error' => $e->getMessage()]);
            return null;
        }

        $catalogue = [];
        foreach ($translations as $translation) {
            // Only what translate() looked up: no context, and a translation to give.
            if ($translation->getContext() !== null) {
                continue;
            }
            $text = (string) $translation->getTranslation();
            if ($text !== '') {
                $catalogue[$translation->getOriginal()] = $text;
            }
        }
        return $catalogue;
    }

    /** @param array<string, string> $catalogue */
    private static function write(string $cacheDir, string $cacheFile, string $locale, array $catalogue): void
    {
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0775, true) && !is_dir($cacheDir)) {
            return;
        }
        // Written aside and renamed, so a request never includes a half-written file.
        $temporary = $cacheFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $php = "<?php\n\n// Built from the $locale catalogue by TranslationCatalog. Do not edit.\n\nreturn "
            . var_export($catalogue, true) . ";\n";
        if (@file_put_contents($temporary, $php, LOCK_EX) === false) {
            return;
        }
        if (!@rename($temporary, $cacheFile)) {
            @unlink($temporary);
            return;
        }
        foreach (glob("$cacheDir/$locale-*.php") ?: [] as $older) {
            if ($older !== $cacheFile) {
                @unlink($older);
            }
        }
    }
}
