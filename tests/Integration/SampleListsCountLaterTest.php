<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\ListTotal;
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
 * Every list of samples shows its rows before its total is counted: its table asks for
 * it, and its answer allows it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleListsCountLaterTest extends TestCase
{
    private const string APP = __DIR__ . '/../../app';

    /** Lists of one import, which are short. */
    private const array SHORT_LISTS = ['/import-result/get-imported-results.php'];

    /** Fields a list's screen always sends. */
    private const array FIELDS = [
        '/batch/get-batches.php' => ['type' => 'vl'],
        '/manifests/get-manifests.php' => ['module' => 'vl'],
        '/vl/program-management/get-storage-report-details.php' => ['reportType' => 'storageData', 'freezerId' => '1'],
    ];

    /** @return iterable<string, array{string}> */
    public static function lists(): iterable
    {
        foreach (self::sources() as $page => $source) {
            if (
                str_contains($source, 'getDataAndCount(')
                && preg_match('/form_(vl|eid|tb|cd4|covid19|hepatitis|generic)\b|getTestTableName/', $source) === 1
                && !str_starts_with($page, '/classes/') && !str_contains($page, '/reference/')
                && !in_array($page, self::SHORT_LISTS, true)
            ) {
                yield $page => [$page];
            }
        }
    }

    public function testTheTableOfEveryListAsksForItsTotalLater(): void
    {
        $sources = self::sources();
        $lists = array_column(iterator_to_array(self::lists()), 0);
        self::assertGreaterThan(70, count($lists));

        $checked = [];
        foreach ($sources as $page => $source) {
            // listRequest('get-samples.php', ...), or a list that sends its own $.ajax()
            $request = '/(?|listRequest\(\s*["\']([^"\'?]+)|listFields\(request\).*?"url":\s*["\']([^"\'?]+))/s';
            preg_match_all($request, $source, $urls, PREG_OFFSET_CAPTURE);
            foreach ($urls[1] as [$url, $at]) {
                $url = str_starts_with($url, '/') ? $url : dirname($page) . "/$url";
                if (!in_array($url, $lists, true)) {
                    continue;
                }
                preg_match_all('/\$\(["\']#(\w+)["\']\)\s*\.dataTable\(/i', substr($source, 0, $at), $tables);
                $id = end($tables[1]);
                $checked[$url] = true;
                self::assertMatchesRegularExpression(
                    '/<table\b(?=[^>]*\bid="' . $id . '")(?=[^>]*\bdt-count-later\b)/',
                    $source,
                    "$page: #$id lists $url"
                );
            }
        }
        // The referral lists share one table, whose address each page sets.
        $referrals = $sources['/manifests/_referral-list-body.php'];
        self::assertMatchesRegularExpression('/<table\b[^>]*\bdt-count-later\b/', $referrals);
        $shared = array_filter($lists, static fn(string $list): bool => str_contains($list, 'referral-details'));
        self::assertSame([], array_values(array_diff($lists, array_keys($checked), $shared)));
    }

    #[RunInSeparateProcess]
    #[DataProvider('lists')]
    public function testAPagePastTheRowsComesWithoutItsTotal(string $page): void
    {
        self::assertTrue($this->totalComesLater($page, '10'), 'the rows did not wait for the count');
    }

    #[RunInSeparateProcess]
    #[DataProvider('lists')]
    public function testAPageThatIsNotFullNeedsNoCount(string $page): void
    {
        self::assertFalse($this->totalComesLater($page, '0'), 'the server knows the total');
    }

    private function totalComesLater(string $page, string $firstRow): bool
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once __DIR__ . '/../Support/SentListHeaders.php';
        LegacyAppHarness::boot(
            TestRun::database('intelis_lists_count_later_test'),
            array_values(array_unique([
                'r_sample_status',
                ...ListingSortProbe::tablesFor($page),
                'form_vl', 'batch_details', 'instruments', 'lab_storage', 'lab_storage_history', 'specimen_manifests',
                'r_vl_sample_rejection_reasons',
            ]))
        );
        try {
            LegacyAppHarness::withSession(['roleId' => 1]);
            [$json, $body] = ListingSortProbe::post(
                $page,
                ['countLater' => '1', 'iDisplayStart' => $firstRow]
                    + (self::FIELDS[$page] ?? []) + ListingSortProbe::FIRST_COLUMN_SORT
            );
            self::assertIsArray($json, "Page did not return JSON: $body");
            self::assertSame([], $json['aaData']);
            self::assertSame(0, (int) $json['iTotalDisplayRecords']);
            return in_array(ListTotal::HEADER . ': later', $GLOBALS['sentListHeaders'] ?? [], true);
        } finally {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, string> the code of every page, by its path under app/ */
    private static function sources(): array
    {
        $folder = new RecursiveDirectoryIterator(self::APP, FilesystemIterator::SKIP_DOTS);
        $sources = [];
        foreach (new RecursiveIteratorIterator($folder) as $file) {
            if ($file->getExtension() === 'php') {
                $path = $file->getPathname();
                $sources[substr($path, strlen(self::APP))] = (string) file_get_contents($path);
            }
        }
        ksort($sources);
        return $sources;
    }
}
