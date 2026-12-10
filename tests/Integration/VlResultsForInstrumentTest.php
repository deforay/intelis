<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\VlService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The VL result picker on the request and result forms
 * (/vl/requests/get-vl-results.php, VlService::getVlResults()). For an instrument
 * it lists the active results made available on that instrument, and the active
 * results with no instrument list.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlResultsForInstrumentTest extends TestCase
{
    private const DATABASE = 'intelis_vl_results_for_instrument_test';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'r_vl_results', 'r_vl_test_failure_reasons',
        ]);
        // result => [status, instruments]
        $results = [
            'on-this' => ['active', '["inst-a", "inst-b"]'],
            'on-every' => ['active', null],
            'empty-list' => ['active', '[]'],
            'on-other' => ['active', '["inst-b"]'],
            'off-on-this' => ['inactive', '["inst-a"]'],
            'off-on-every' => ['inactive', null],
        ];
        foreach ($results as $result => [$status, $instruments]) {
            $db->insert('r_vl_results', [
                'result' => $result, 'status' => $status, 'available_for_instruments' => $instruments,
                'interpretation' => 'suppressed',
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return list<string> */
    private static function results(?string $instrumentId): array
    {
        $results = array_column(ContainerRegistry::get(VlService::class)->getVlResults($instrumentId), 'result');
        sort($results);

        return $results;
    }

    public function testAnInstrumentGetsItsOwnActiveResultsAndTheSharedOnes(): void
    {
        self::assertSame(['empty-list', 'on-every', 'on-this'], self::results('inst-a'));
    }

    public function testWithoutAnInstrumentEveryActiveResultShows(): void
    {
        self::assertSame(['empty-list', 'on-every', 'on-other', 'on-this'], self::results(null));
    }

    public function testTheFailureReasonsHoldActiveReasonsUpdatedSinceTheDate(): void
    {
        $db = LegacyAppHarness::db();
        $reasons = [
            ['old', 'active', '2026-01-01'], ['new', 'active', '2026-11-01'], ['off', 'inactive', '2026-11-01'],
        ];
        foreach ($reasons as $r) {
            $db->insert('r_vl_test_failure_reasons', [
                'failure_reason' => $r[0], 'status' => $r[1], 'updated_datetime' => "$r[2] 00:00:00",
            ]);
        }

        $reasons = ContainerRegistry::get(VlService::class)->getReasonForFailure(true, '2026-06-01');

        self::assertSame(['new'], array_values($reasons));
    }

    #[RunInSeparateProcess]
    public function testAResultNameCannotBreakItsOption(): void
    {
        LegacyAppHarness::db()->insert('r_vl_results', [
            'result' => "it's <40", 'status' => 'active', 'interpretation' => 'suppressed',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u', 'userName' => 'User', 'roleId' => 1]);
        $request = LegacyAppHarness::withPost(['instrumentId' => 'inst-a'], '/vl/requests/get-vl-results.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $page = (string) $handler->handle($request)->getBody();

        self::assertStringContainsString("<option value='it&#039;s &lt;40'>it&#039;s &lt;40</option>", $page);
    }
}
