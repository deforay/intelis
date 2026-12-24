<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** main.js.php loads a large library only on a page that names it in $pageLibraries. */
final class PageLibrariesTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function libraries(): iterable
    {
        yield 'selectize' => ['selectize', '/\.selectize\(/'];
        yield 'sqids' => ['sqids', '/new Sqids\(/'];
        yield 'table buttons' => ['table-buttons', '/\bextend["\']?\s*:/'];
        yield 'Excel button' => ['excel-button', '/\bextend["\']?\s*:\s*["\']excel/'];
        yield 'charts' => ['charts', '/Highcharts\.|\.highcharts\(|clinic-reports\.js/'];
    }

    #[DataProvider('libraries')]
    public function testAPageNamesTheLibraryItUses(string $library, string $use): void
    {
        $sources = self::sources();
        $parts = [];
        $users = [];
        foreach ($sources as $path => $source) {
            // The setup and system configuration pages load selectize themselves.
            if (!preg_match($use, $source) || str_contains($source, '/assets/js/selectize')) {
                continue;
            }
            if (self::hasFooter($source)) {
                $users[] = $path;
            } else {
                $parts[] = $path;
            }
        }
        // A part has no footer. The page that includes it, or fetches it, names the library.
        foreach ($sources as $path => $source) {
            foreach ($parts as $part) {
                if (self::hasFooter($source) && str_contains($source, $part)) {
                    $users[] = $path;
                }
            }
        }

        $missing = array_filter(
            array_unique($users),
            static fn(string $path): bool
                => !preg_match(
                    '/\$pageLibraries = \[[^\]]*\'' . $library . '\'.*\/footer\.php\'/s',
                    $sources[$path]
                )
        );

        self::assertNotEmpty($users);
        self::assertSame([], array_values($missing), "Add '$library' to \$pageLibraries before the footer.");
    }

    private static function hasFooter(string $source): bool
    {
        return str_contains($source, "APPLICATION_PATH . '/footer.php'");
    }

    /** @return array<string, string> the source of each page, by its path under app/ */
    private static function sources(): array
    {
        $app = dirname(__DIR__, 3) . '/app';
        $sources = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($app, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            $path = substr((string) $file, strlen($app));
            if ($file->getExtension() === 'php' && !preg_match('#^/(classes|system)/#', $path)) {
                $sources[$path] = (string) file_get_contents((string) $file);
            }
        }

        return $sources;
    }
}
