<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A range filter shows a range the page got from a cookie or a link. Written with
 * val(), the picker stays on its default dates, and puts those in the field when
 * it closes. showSavedRange() in dates.js moves the picker too.
 */
final class SavedDateRangeTest extends TestCase
{
    public function testAPageMovesThePickerToTheRangeItShows(): void
    {
        $wrong = [];
        $pages = 0;
        foreach ((new Finder())->files()->in(ROOT_PATH . '/app')->name('*.php') as $file) {
            $code = $file->getContents();
            if (!str_contains($code, 'initDateRangeFilter(')) {
                continue;
            }
            if (preg_match('/_COOKIE\[\'collectionDate\'\]|_GET\[\'daterange\'\]/', $code) !== 1) {
                continue;
            }
            $shown = '/showSavedRange\(\'#sampleCollectionDate\', <\?=[^>]*(?:_COOKIE|_GET)\[/';
            if (preg_match($shown, $code) !== 1 || preg_match('/\.val\(\s*<\?=[^>]*(?:_COOKIE|_GET)\[/', $code) === 1) {
                $wrong[] = $file->getRelativePathname();
            }
            $pages++;
        }

        self::assertGreaterThanOrEqual(6, $pages);
        self::assertSame([], $wrong, 'Use showSavedRange() in these pages');
    }
}
