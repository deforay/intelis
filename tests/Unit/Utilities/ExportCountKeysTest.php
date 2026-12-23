<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * An export that hands ExportJobUtility a row-count key trusts that count: 0 answers
 * "no data" without running the query, and the size picks inline or background.
 *
 * An export whose own listing never writes the key reads whatever another module's
 * listing left behind. The VL high viral load export once did, and refused to export
 * after an EID search found nothing.
 *
 * Every key an export reads must also be written only by its own module: when the
 * EID, CD4, COVID-19 and Hepatitis listings all wrote highViralResult, the VL export
 * ran the EID query whenever the EID report was searched in another tab.
 */
final class ExportCountKeysTest extends TestCase
{
    /**
     * Keys that more than one listing in the same module still writes, so the
     * export runs whichever listing was opened last. Remove a key once its module
     * is fixed; testKnownSharedKeysAreStillShared fails until you do.
     */
    private const KNOWN_SHARED = [];

    /** @var array<string, string>|null app-relative path => source */
    private static ?array $sources = null;

    private static function appPath(): string
    {
        return dirname(__DIR__, 3) . '/app';
    }

    /** Whether a file stores this session key: assigned, or a count through WebSession::keepCount(). */
    private static function writes(string $source, string $key): bool
    {
        if (preg_match('/\$_SESSION\[\'' . preg_quote($key, '/') . '\'\]\s*=/', $source) === 1) {
            return true;
        }
        return str_ends_with($key, 'Count')
            && str_contains($source, "WebSession::keepCount('" . substr($key, 0, -strlen('Count')) . "',");
    }

    /** @return list<string> app-relative paths of the files that store $_SESSION[$key] */
    private static function writersOf(string $key): array
    {
        if (self::$sources === null) {
            self::$sources = [];
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
            foreach ($files as $file) {
                if ($file->getExtension() === 'php') {
                    $relative = substr($file->getPathname(), strlen(self::appPath()) + 1);
                    self::$sources[$relative] = (string) file_get_contents($file->getPathname());
                }
            }
            ksort(self::$sources);
        }

        $writers = [];
        foreach (self::$sources as $relative => $source) {
            if (self::writes($source, $key)) {
                $writers[] = $relative;
            }
        }
        return $writers;
    }

    /** @return array<string, array{string, string}> export file => [file, count key] */
    public static function exportsReadingACount(): array
    {
        $cases = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!preg_match('/queueRequested\(__FILE__[^)]*\)/', $source, $call)) {
                continue;
            }
            preg_match_all("/'([A-Za-z_]+Count)'/", $call[0], $keys);
            // A query key as the second argument is read with "Count" added
            // (see ExportJobUtility::queueRequested), even when not written out.
            if (preg_match("/^queueRequested\(__FILE__,\s*'([A-Za-z0-9_]+)'/", $call[0], $queryKey)) {
                $keys[1][] = $queryKey[1] . 'Count';
            }
            foreach (array_unique($keys[1]) as $key) {
                $relative = substr($file->getPathname(), strlen(self::appPath()) + 1);
                $cases["$relative reads $key"] = [$file->getPathname(), $key];
            }
        }
        ksort($cases);
        return $cases;
    }

    public function testThereAreExportsToCheck(): void
    {
        $this->assertGreaterThan(10, count(self::exportsReadingACount()));
    }

    #[DataProvider('exportsReadingACount')]
    public function testTheExportsOwnFolderWritesTheCount(string $export, string $key): void
    {
        $writers = [];
        foreach (glob(dirname($export) . '/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (self::writes($source, $key)) {
                $writers[] = basename($file);
            }
        }

        $this->assertNotEmpty(
            $writers,
            "Nothing beside " . basename($export) . " writes \$_SESSION['$key'], so it reads another listing's count"
        );
    }

    /** @return array<string, array{string, string}> export file => [file, session key] */
    public static function exportsReadingAKey(): array
    {
        $cases = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (!preg_match('/queueRequested\(__FILE__[^)]*\)/', $source, $call)) {
                continue;
            }
            // A string passed to a nested call, like sessionKey('vl'), is not a key.
            preg_match_all("/(?<!\\w\\()'([A-Za-z0-9_]+)'/", $call[0], $keys);
            foreach ($keys[1] as $key) {
                $relative = substr($file->getPathname(), strlen(self::appPath()) + 1);
                $cases["$relative reads $key"] = [$file->getPathname(), $key];
            }
        }
        ksort($cases);
        return $cases;
    }

    #[DataProvider('exportsReadingAKey')]
    public function testNoOtherFolderWritesTheKey(string $export, string $key): void
    {
        $module = static fn(string $path): string
            => explode('/', substr($path, strlen(self::appPath()) + 1))[0];
        $ownModule = $module($export);
        $elsewhere = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::appPath()));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $module($file->getPathname()) === $ownModule) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (self::writes($source, $key)) {
                $elsewhere[] = substr($file->getPathname(), strlen(self::appPath()) + 1);
            }
        }

        $this->assertSame(
            [],
            $elsewhere,
            basename($export) . " reads \$_SESSION['$key'], which another module's listing also writes"
        );
    }

    /**
     * Two listings in one module that write the same key: the export runs whichever
     * was opened last, in any tab. Enter Results and Print Results once both wrote
     * vlResultQuery, so VL Export Results exported their rows instead of its own.
     * The listing's row count, under the key plus "Count", must come from the same file.
     */
    #[DataProvider('exportsReadingAKey')]
    public function testOnlyOneFileWritesTheKey(string $export, string $key): void
    {
        if (in_array($key, self::KNOWN_SHARED, true)) {
            $this->markTestSkipped("$key is in KNOWN_SHARED");
        }

        $writers = self::writersOf($key);
        $this->assertCount(
            1,
            $writers,
            basename($export) . " reads \$_SESSION['$key'], which must be written by exactly one file; found: "
                . ($writers === [] ? 'none' : implode(', ', $writers))
        );

        $countWriters = self::writersOf($key . 'Count');
        if ($countWriters !== []) {
            $this->assertSame(
                $writers,
                $countWriters,
                "\$_SESSION['{$key}Count'] must be written only by the file that writes \$_SESSION['$key']"
            );
        }
    }

    public function testKnownSharedKeysAreStillShared(): void
    {
        foreach (self::KNOWN_SHARED as $key) {
            $this->assertGreaterThan(
                1,
                count(self::writersOf($key)),
                "Only one file writes \$_SESSION['$key'] now: remove it from KNOWN_SHARED"
            );
        }
        $this->addToAssertionCount(1);
    }
}
