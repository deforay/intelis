<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * The VL ART codes list, sent a sort with a huge column count.
 *
 * The page built ORDER BY in its own loop, which already skipped a column it does
 * not have, but ran once for every column the request claimed: iSortingCols had
 * no upper limit. DataTableUtility::buildOrder() caps the count at the number of
 * columns the list has, so the page answers at once with its normal list.
 *
 * testEveryListPageAnswersASort() sends every list page of the module a sort it
 * cannot do and a sort on its first column, and expects its normal JSON for both.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_vl_listing_sort_test';

    private const PAGE = '/vl/reference/get-vl-art-code-details-helper.php';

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

    #[RunInSeparateProcess]
    public function testASortWithAHugeColumnCountListsTheRows(): void
    {
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'activity_log', 'system_config', 'global_config',
            'r_vl_art_regimen', 'r_vl_art_regimen_alias',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery(
            "INSERT INTO r_vl_art_regimen (art_code, parent_art, headings, art_status)
             VALUES ('SORTPROBE', 0, 'Adult', 'active')"
        );

        [$json, $body] = ListingSortProbe::post(self::PAGE, ['iSortingCols' => 5000000]);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(1, (int) $json['iTotalRecords'], $body);
        self::assertSame('SORTPROBE', $json['aaData'][0][0], $body);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function listPages(): iterable
    {
        return ListingSortProbe::cases(
            [
                '/vl/reference/get-vl-art-code-details-helper.php',
            ],
            [
                '/vl/reference/get-vl-art-code-details-helper.php',
            ]
        );
    }

    /**
     * Every list page of the module, with no rows: a sort it cannot do lists
     * nothing instead of failing, and a sort it can do still works.
     */
    #[RunInSeparateProcess]
    #[DataProvider('listPages')]
    public function testEveryListPageAnswersASort(string $page, array $post): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), ListingSortProbe::tablesFor($page));
        LegacyAppHarness::withSession(['roleId' => 1]);

        [$json, $body] = ListingSortProbe::post($page, $post);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertArrayHasKey('aaData', $json, $body);
    }
}
