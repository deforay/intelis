<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\DateUtility;
use PHPUnit\Framework\TestCase;

/**
 * Dates a request or result form posts back as they were printed.
 */
final class RequestFormDatesTest extends TestCase
{
    /** An <input> tag, with any PHP inside it read as part of the tag. */
    private const INPUT_TAG = '/<input\b(?:<\?.*?\?>|[^>])*>/s';

    /** A date-time column printed for a form, and the rest of the call. */
    private const DATETIME_PRINT = '/humanReadableDateFormat\(\s*\$\w+\[[\'"]\w*datetime[\'"]\]\s*(?:,([^)]*))?\)/';

    /** @return array<string, list<string>> form path under app/ => its <input> tags */
    private static function inputTags(string ...$patterns): array
    {
        $forms = [];
        foreach ($patterns as $pattern) {
            $forms = [...$forms, ...(glob(APPLICATION_PATH . '/' . $pattern) ?: [])];
        }
        $tags = [];
        foreach ($forms as $form) {
            // A commented-out field is not in the page.
            $source = (string) preg_replace('/<!--.*?-->/s', '', (string) file_get_contents($form));
            preg_match_all(self::INPUT_TAG, $source, $found);
            $tags[substr($form, strlen(APPLICATION_PATH) + 1)] = $found[0];
        }
        return $tags;
    }

    /**
     * An add-request form saves its "Approved On" field as the result's
     * approval time, whether or not a result was entered. If the field
     * arrives filled, every new request is saved as approved at the moment it
     * was added.
     */
    public function testEveryAddFormStartsWithApprovedOnEmpty(): void
    {
        $checked = [];
        $filled = [];
        foreach (self::inputTags('*/requests/forms/add-*.php') as $form => $tags) {
            foreach ($tags as $tag) {
                if (!preg_match('/(?<![\w-])id=["\']approvedOnDateTime["\']/', $tag)) {
                    continue;
                }
                $checked[] = $form;
                // Absent or empty, nothing else: a date written in counts too.
                $hasValue = (bool) preg_match('/(?<![\w-])value\s*=/i', $tag);
                if ($hasValue && !preg_match('/(?<![\w-])value\s*=\s*(""|\'\')/i', $tag)) {
                    $filled[] = $form;
                }
            }
        }

        // The forms that once filled it are among those read, so a pattern
        // that stops matching cannot pass this test by reading nothing.
        foreach (['add-burkina-faso', 'add-sierraleone', 'add-southsudan'] as $form) {
            self::assertContains("eid/requests/forms/$form.php", $checked);
        }
        self::assertSame([], $filled, 'These add forms fill "Approved On" before anyone approves a result');
    }

    /**
     * A hidden copy of a date-time field is posted in place of the field, so
     * printed without its time it resets the saved time to 00:00 on every
     * save.
     */
    public function testAHiddenCopyOfADateTimeKeepsItsTime(): void
    {
        $checked = [];
        $dateOnly = [];
        foreach (self::inputTags('*/requests/forms/*.php', '*/results/forms/*.php') as $form => $tags) {
            foreach ($tags as $tag) {
                if (
                    !preg_match('/(?<![\w-])type=["\']hidden["\']/i', $tag)
                    || !preg_match(self::DATETIME_PRINT, $tag, $call)
                ) {
                    continue;
                }
                $checked[] = $form;
                // true keeps the time; later arguments (seconds) may follow.
                if (strtolower(trim(explode(',', $call[1] ?? '')[0])) !== 'true') {
                    $dateOnly[] = $form;
                }
            }
        }

        foreach (['burkina-faso', 'sierraleone', 'southsudan'] as $form) {
            self::assertContains("eid/results/forms/update-$form-result.php", $checked);
        }
        self::assertSame([], $dateOnly, 'These forms post a date-time back without its time');
    }

    /**
     * The result save writes the posted sampleReceivedDate over the received
     * time. On these forms only the hidden copy is posted, so it must carry
     * the saved time to the second: nobody types into it.
     */
    public function testTheHiddenReceivedDateCarriesTheSavedTimeToTheSecond(): void
    {
        // Printed into the value, not only called.
        $printed = '/(?<![\w-])value="<\?(?:php\s+echo|=)\s*DateUtility::humanReadableDateFormat\('
            . '\$eidInfo\[\'sample_received_at_lab_datetime\'\],\s*true,\s*null,\s*true\)\s*;?\s*\?>"/';
        foreach (['burkina-faso', 'sierraleone', 'southsudan'] as $form) {
            $name = "eid/results/forms/update-$form-result.php";
            $hidden = array_values(array_filter(
                self::inputTags($name)[$name] ?? [],
                static fn(string $tag): bool => (bool) preg_match('/(?<![\w-])type=["\']hidden["\']/i', $tag)
                    && (bool) preg_match('/(?<![\w-])name=["\']sampleReceivedDate["\']/', $tag)
            ));
            self::assertCount(1, $hidden, $name);
            self::assertMatchesRegularExpression($printed, $hidden[0], $name);
            $disabled = "$name: a disabled field is not posted";
            self::assertDoesNotMatchRegularExpression('/\bdisabled\b/i', $hidden[0], $disabled);
            // Posted only from inside the form: after its <form>, before its </form>.
            $source = (string) file_get_contents(APPLICATION_PATH . '/' . $name);
            $at = strpos($source, $hidden[0]);
            $opened = strrpos(substr($source, 0, (int) $at), '<form');
            $closed = strrpos(substr($source, 0, (int) $at), '</form>');
            self::assertNotFalse($opened, "$name: the field is inside a form");
            self::assertTrue($closed === false || $closed < $opened, "$name: the field is inside a form");
        }

        // What that prints, the save reads back to the same second.
        $saved = '2026-12-15 14:37:52';
        $posted = DateUtility::humanReadableDateFormat($saved, true, 'd-M-Y', true);
        self::assertSame($saved, DateUtility::isoDateFormat($posted, true));
    }
}
