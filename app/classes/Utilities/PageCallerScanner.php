<?php

declare(strict_types=1);

namespace App\Utilities;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Lists, for each page under app/, the files whose source names it.
 *
 * A file "names" a page when it holds a quoted string ending in .php that
 * resolves to that page: an AJAX URL, a form action, a link or an include.
 * Relative names resolve against the naming file's folder, as the browser and
 * PHP resolve them. Scripts under public/assets/js count too, as callers named
 * by the pages that load them.
 *
 * The result feeds the ACL: a helper with no privilege of its own may be
 * called by a user who may open one of its callers. A string that only looks
 * like a call (a comment, a translation) adds a caller, so the map errs
 * towards allowing, never towards refusing.
 */
final class PageCallerScanner
{
    private const SKIPPED_FOLDERS = ['/classes/', '/system/', '/locales/'];

    /** A quoted path ending in .php or .js, with an optional query string */
    private const NAME_PATTERN = '#["\']((?:\.{0,2}/)?[A-Za-z0-9_./-]+\.(?:php|js))(?:\?[^"\']*)?["\']#';

    public function __construct(private readonly string $appDir, private readonly ?string $jsDir = null)
    {
    }

    /**
     * @return array<string, list<string>> page path => sorted caller paths
     */
    public function scan(): array
    {
        $sources = $this->sources();
        $callers = [];
        foreach ($sources as $callerPath => $file) {
            $source = (string) file_get_contents($file);
            if (!preg_match_all(self::NAME_PATTERN, $source, $matches)) {
                continue;
            }
            foreach (array_unique($matches[1]) as $name) {
                $target = self::resolve(dirname($callerPath), $name);
                if ($target === null || $target === $callerPath || !isset($sources[$target])) {
                    continue;
                }
                $callers[$target][$callerPath] = true;
            }
        }

        $map = [];
        foreach ($callers as $target => $set) {
            $list = array_keys($set);
            sort($list);
            $map[$target] = $list;
        }
        ksort($map);
        return $map;
    }

    /**
     * Every PHP page under the app folder and every script under the JS
     * folder, by the path the browser requests.
     *
     * @return array<string, string> request path => file on disk
     */
    public function sources(): array
    {
        $sources = [];
        foreach (self::files($this->appDir, '.php') as $file) {
            $path = substr($file, strlen($this->appDir));
            if (!self::isSkipped($path)) {
                $sources[$path] = $file;
            }
        }
        if ($this->jsDir !== null) {
            foreach ([...self::files($this->jsDir, '.js'), ...self::files($this->jsDir, '.js.php')] as $file) {
                $sources['/assets/js' . substr($file, strlen($this->jsDir))] = $file;
            }
        }
        ksort($sources);
        return $sources;
    }

    /** The request path a name in a file in $folder points to, or null for a name that is not a path. */
    public static function resolve(string $folder, string $name): ?string
    {
        $path = str_starts_with($name, '/') ? $name : rtrim($folder, '/') . '/' . $name;
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }
        return $parts === [] ? null : '/' . implode('/', $parts);
    }

    private static function isSkipped(string $path): bool
    {
        foreach (self::SKIPPED_FOLDERS as $folder) {
            if (str_starts_with($path, $folder)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> files under $dir ending in $suffix, with forward slashes */
    private static function files(string $dir, string $suffix): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $name = str_replace('\\', '/', (string) $file->getPathname());
            // A small copy (x.min.js) names the same pages as its readable file.
            if (str_ends_with($name, $suffix) && !str_ends_with($name, '.min.js')) {
                $files[] = $name;
            }
        }
        sort($files);
        return $files;
    }
}
