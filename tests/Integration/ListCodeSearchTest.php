<?php

declare(strict_types=1);

namespace Tests\Integration;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * Every list that uses SampleCodeSearch answers a search for a code, and the quick
 * lookup accepts the list's own conditions. A lookup MySQL refuses is logged and
 * the slow search answers, so no one would notice.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ListCodeSearchTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        $app = dirname(__DIR__, 2) . '/app';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
        $pages = [];
        foreach ($files as $file) {
            if (
                $file->getExtension() === 'php'
                && str_contains((string) file_get_contents($file->getPathname()), 'get(SampleCodeSearch::class)')
            ) {
                $pages[] = substr($file->getPathname(), strlen($app));
            }
        }
        sort($pages);
        foreach ($pages as $page) {
            yield $page => [$page];
        }
    }

    /** A new list joins them, and one that leaves is slow again. */
    public function testEverySampleListLooksForCodesFirst(): void
    {
        $lists = iterator_to_array(self::lists());

        self::assertCount(49, $lists);
        foreach ($lists as [$page]) {
            $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app' . $page);
            self::assertStringContainsString("\$sWhere['search'] = ", $source, $page);
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('lists')]
    public function testTheListAcceptsASearchForACodeAndForAWord(string $page): void
    {
        LegacyAppHarness::boot(
            TestRun::database('intelis_list_code_search_test'),
            array_values(array_unique([...ListingSortProbe::tablesFor($page), 'batch_details']))
        );
        LegacyAppHarness::withSession(['roleId' => 1]);

        $failures = self::failedLookups();

        foreach (['VL0001', 'Hill'] as $text) {
            [$json, $body] = ListingSortProbe::post(
                $page,
                ['sSearch' => $text, 'sampleType' => '1'] + ListingSortProbe::FIRST_COLUMN_SORT
            );
            self::assertIsArray($json, "Page did not return JSON: $body");
        }
        self::assertSame($failures, self::failedLookups(), 'MySQL accepts the quick lookup of this list');
    }

    private static function failedLookups(): int
    {
        $log = implode('', array_map(file_get_contents(...), glob(LOG_PATH . '/*') ?: []));
        return substr_count($log, 'Quick search failed');
    }
}
