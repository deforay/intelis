<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Generated files share one folder. A name made of a title and the time to the
 * second is the same for two users who export in the same second: one gets the
 * other's file, or a broken one. Each name needs a random part.
 */
final class GeneratedFileNamesTest extends TestCase
{
    private const string DATED = '/\$\w+\s*=\s*[^;]*?(?:\bdate\(\s*[\'"]|getCurrentDateTime\()[^;]*;/';
    private const string A_FILE = '/TEMP_PATH|\.(xlsx|csv|pdf|zip|json)\b|InteLIS-/';
    private const string RANDOM = '/generateRandom(String|Number)|random_bytes|uniqid'
        . '|generateULID|generateUUID|tempnam/';

    /** @return list<string> */
    private static function sharedNames(string $code): array
    {
        preg_match_all(self::DATED, $code, $found);
        return array_values(array_filter(
            $found[0],
            static fn(string $name): bool => preg_match(self::A_FILE, $name) === 1
                && preg_match(self::RANDOM, $name) === 0
        ));
    }

    public function testEveryDatedFileNameHasARandomPart(): void
    {
        $root = dirname(__DIR__, 3) . '/app';
        $shared = [];
        $read = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (!str_contains($code, 'TEMP_PATH')) {
                continue;
            }
            $read++;
            foreach (self::sharedNames($code) as $name) {
                $shared[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $name;
            }
        }

        self::assertGreaterThan(50, $read);
        self::assertSame([], $shared, 'add bin2hex(random_bytes(4)) to these names');
    }

    /** @return iterable<string, array{string, int}> */
    public static function names(): iterable
    {
        yield 'time only' => ["\$f = TEMP_PATH . 'InteLIS-A' . date('d-M-Y-H-i-s') . '.xlsx';", 1];
        yield 'over two lines' => ["\$f = 'InteLIS-A-'\n    . date('d-M-Y-H-i-s') . '.csv';", 1];
        yield 'time from the helper' => ["\$f = 'data-' . DateUtility::getCurrentDateTime() . '.json';", 1];
        yield 'random part' => ["\$f = 'A-' . date('H-i-s') . '-' . bin2hex(random_bytes(4)) . '.csv';", 0];
        yield 'not a file' => ["\$today = date('Y-m-d');", 0];
    }

    #[DataProvider('names')]
    public function testTheCheckFindsASharedName(string $code, int $expected): void
    {
        self::assertCount($expected, self::sharedNames($code));
    }
}
