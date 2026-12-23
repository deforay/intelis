<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\ListTotal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The VL print list gives its rows without counting, and its total in a second
 * request that reads no rows. Together they give what one request gives.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ListTotalLaterTest extends TestCase
{
    private const string PAGE = '/vl/results/get-results-for-print.php';

    /** @return array<string, array{array<string, string>, int, int, bool}> */
    public static function requests(): array
    {
        return [
            'the rows, without a count' => [['countLater' => '1'], 2, 0, true],
            // The table repeats its request, so "countLater" is still in it.
            'the total, without rows' => [['countLater' => '1', 'countOnly' => '1'], 0, 3, false],
            'both, as any other list' => [[], 2, 3, false],
        ];
    }

    /** @param array<string, string> $flags */
    #[RunInSeparateProcess]
    #[DataProvider('requests')]
    public function testTheRowsAndTheTotalComeApart(array $flags, int $rows, int $total, bool $later): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once __DIR__ . '/../Support/SentListHeaders.php';
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_list_total_later_test'),
            [...ListingSortProbe::tablesFor(self::PAGE), 'instruments']
        );
        LegacyAppHarness::seedDefaults('r_sample_status');
        LegacyAppHarness::withSession(['roleId' => 1]);
        for ($id = 1; $id <= 3; $id++) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL000$id", 'result' => '20',
                'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1, 'result_status' => ACCEPTED,
                'last_modified_datetime' => '2026-12-01 10:00:00',
            ]);
        }
        try {
            [$json, $body] = ListingSortProbe::post(
                self::PAGE,
                $flags + ['iDisplayLength' => '2'] + ListingSortProbe::FIRST_COLUMN_SORT
            );
            self::assertIsArray($json, "Page did not return JSON: $body");
            self::assertCount($rows, $json['aaData']);
            self::assertSame($total, (int) $json['iTotalDisplayRecords']);
            $said = in_array(ListTotal::HEADER . ': later', $GLOBALS['sentListHeaders'] ?? [], true);
            self::assertSame($later, $said, 'the answer says when its total is still to come');
        } finally {
            LegacyAppHarness::shutdown();
        }
    }
}
