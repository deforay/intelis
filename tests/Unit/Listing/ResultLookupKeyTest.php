<?php

declare(strict_types=1);

namespace Tests\Unit\Listing;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The lists show a result through its test's list of result names, as in
 * $eidResults[$aRow['result']]. A sample with no result yet has a NULL result,
 * and since PHP 8.5 a NULL array key is deprecated: every such row logged a
 * warning. The lists look the result up as a string, so NULL becomes ''.
 */
final class ResultLookupKeyTest extends TestCase
{
    public function testNoListLooksAResultUpByNull(): void
    {
        $app = dirname(__DIR__, 3) . '/app';
        $found = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($app, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $lines = file($file->getPathname()) ?: [];
            foreach ($lines as $i => $line) {
                if (preg_match('/\$[A-Za-z0-9]+Results\[\$aRow\[\'result\'\]\]/', $line) === 1) {
                    $found[] = substr($file->getPathname(), strlen($app) + 1) . ':' . ($i + 1);
                }
            }
        }

        self::assertSame([], $found, 'look the result up as (string) $aRow[\'result\']');
    }
}
