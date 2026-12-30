<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A facility, lab or province name, a lab's contact, or a rejection reason can arrive from another system, so a page
 * escapes it wherever it prints it: _escapeRequestValue() in HTML.
 */
final class PlaceNamesPrintedAsTextTest extends TestCase
{
    /** An echo that starts with the bare column, with or without brackets round it. */
    private const string RAW = '/(?:<\?=|\becho)\s*\(?\s*\$\w+(?:\[\w+\])?\[[\'"]'
        . '(?:facility_name|facility_code|labname|lab_name|geo_name|contact_person|facility_mobile_numbers'
        . '|rejection_reason_name|recommended_corrective_action_name)[\'"]\]/i';

    public function testNoPagePrintsANameAsItIs(): void
    {
        self::assertMatchesRegularExpression(self::RAW, "<?php echo (\$row['facility_name']); ?>");
        self::assertDoesNotMatchRegularExpression(self::RAW, "<?= _escapeRequestValue(\$row['facility_name']); ?>");

        $root = dirname(__DIR__, 3) . '/app';
        $raw = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                // "< ?php" is code that a page has commented out
                if (!str_contains($line, '< ?php') && preg_match(self::RAW, $line) === 1) {
                    $raw[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
                }
            }
        }
        self::assertSame([], $raw);
    }
}
