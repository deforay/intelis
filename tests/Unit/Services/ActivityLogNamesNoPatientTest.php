<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;

/**
 * An activity log entry names the sample, and never the patient. Patient
 * details may be encrypted, and the log is not.
 */
final class ActivityLogNamesNoPatientTest extends TestCase
{
    public function testNoPageLogsAPatientOrChildId(): void
    {
        $patient = '/patient_?id|patient_art_no|child_?id|art_?no/i';
        $found = [];
        $pages = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APPLICATION_PATH));
        foreach ($pages as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // A log line's text is built in $action, or goes straight to the print recorder.
            preg_match_all(
                '/\$action\s*=(?!=)[^;]*;|\$printRecorder->printed\([^;]*;/',
                (string) file_get_contents($file->getPathname()),
                $lines
            );
            foreach (preg_grep($patient, $lines[0]) ?: [] as $line) {
                $found[] = substr($file->getPathname(), strlen(APPLICATION_PATH)) . ': ' . $line;
            }
        }
        self::assertSame([], $found);
    }
}
