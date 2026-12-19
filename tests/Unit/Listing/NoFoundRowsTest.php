<?php

declare(strict_types=1);

namespace Tests\Unit\Listing;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * List pages count through DatabaseService::getDataAndCount(). MySQL deprecates
 * SQL_CALC_FOUND_ROWS and FOUND_ROWS(), and a page that counts with them skips
 * the count's join pruning and its cache. Only the query builder, which lists
 * the option among those it accepts, may name it.
 */
final class NoFoundRowsTest extends TestCase
{
    private const QUERY_BUILDER = 'app/classes/Services/Database/MysqliDb.php';

    public function testNoPageCountsWithFoundRows(): void
    {
        $root = dirname(__DIR__, 3);
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/app"));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $path = substr($file->getPathname(), strlen($root) + 1);
            if ($path === self::QUERY_BUILDER) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (preg_match('/SQL_CALC_FOUND_ROWS|FOUND_ROWS\s*\(/i', $source)) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found, 'count these through getDataAndCount()');
    }
}
