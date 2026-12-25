<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;

/**
 * A sample on an edit form has its Sample ID already. The edit pages do not load
 * generateSampleCode(), so a field that calls it stops there, and the check of the
 * collection date that follows never runs.
 */
final class EditFormSampleIdTest extends TestCase
{
    public function testNoEditFormAsksForANewSampleId(): void
    {
        $forms = glob(dirname(__DIR__, 3) . '/app/*/requests/forms/edit-*.php') ?: [];
        self::assertGreaterThan(20, count($forms));
        foreach ($forms as $form) {
            self::assertStringNotContainsString('generateSampleCode(', (string) file_get_contents($form), $form);
        }
    }

    public function testTheCollectionDateOfATbEditFormIsChecked(): void
    {
        $forms = glob(dirname(__DIR__, 3) . '/app/tb/requests/forms/edit-*.php') ?: [];
        self::assertNotEmpty($forms);
        foreach ($forms as $form) {
            self::assertMatchesRegularExpression(
                '/id="sampleCollectionDate"(?:(?!\/>).)*onchange="checkCollectionDate\(this\.value\);"/s',
                (string) file_get_contents($form),
                $form
            );
        }
    }
}
