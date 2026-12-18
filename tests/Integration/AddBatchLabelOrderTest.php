<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * An instrument's last batch can hold a label order that cannot be read. It
 * used to stop the Add Batch page from opening. The page also ran one query
 * for each instrument to read that order, and never used it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AddBatchLabelOrderTest extends TestCase
{
    private const DATABASE = 'intelis_add_batch_label_order_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database(self::DATABASE);
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'database' => ['db' => $database], 'modules' => ['vl' => true], 'instance-name' => 'Test',
            ]);
        }
        require_once APPLICATION_PATH . '/system/version.php';
        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $db = LegacyAppHarness::boot($database, [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'health_facilities',
            'roles', 'user_details', 'user_facility_map', 'instruments', 'batch_details',
            'r_test_types', 'r_vl_sample_type', 'r_funding_sources', 's_app_menu', 'activity_log',
        ]);
        foreach (['inst-bad' => 'Analyzer Bad', 'inst-good' => 'Analyzer Good'] as $id => $name) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $name, 'max_no_of_samples_in_a_batch' => 94,
                'status' => 'active',
            ]);
        }
        self::saveBatch('inst-good', '["s_1","no_of_in_house_controls_1","s_2"]');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function saveBatch(string $instrument, string $labelOrder): void
    {
        LegacyAppHarness::db()->insert('batch_details', [
            'machine' => $instrument, 'batch_code' => "B-$instrument", 'batch_code_key' => 1, 'test_type' => 'vl',
            'label_order' => $labelOrder, 'request_created_datetime' => '2026-12-01 10:00:00',
        ]);
    }

    /**
     * @return array{string, list<string>} the page, and the PHP warnings
     *     add-batch.php raised
     */
    private static function openPage(): array
    {
        LegacyAppHarness::withSession([
            'userId' => 'u', 'userName' => 'User', 'roleId' => 1, 'privileges' => [], 'menuItems' => [],
            'landingPage' => '/dashboard/index.php',
        ]);
        AppRegistry::set('request', (new ServerRequestFactory())
            ->createServerRequest('GET', '/batch/add-batch.php')
            ->withQueryParams(['type' => 'vl']));
        $warnings = [];
        set_error_handler(static function (int $level, string $message, string $file) use (&$warnings): bool {
            if (basename($file) === 'add-batch.php') {
                $warnings[] = $message;
            }
            return true;
        });
        ob_start();
        try {
            require APPLICATION_PATH . '/batch/add-batch.php';
        } finally {
            $page = (string) ob_get_clean();
            restore_error_handler();
        }
        return [$page, $warnings];
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableOrders(): iterable
    {
        yield 'not JSON' => ['{not json'];
        yield 'JSON, but not a list' => ['5'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('unreadableOrders')]
    public function testAnUnreadableLastOrderDoesNotStopThePage(string $labelOrder): void
    {
        self::saveBatch('inst-bad', $labelOrder);

        [$page, $warnings] = self::openPage();

        self::assertStringContainsString('Analyzer Bad', $page);
        self::assertStringContainsString('Analyzer Good', $page);
        self::assertStringContainsString('</html>', $page, 'the whole page is there');
        self::assertSame([], $warnings);
    }

    /** @return array{int, string} the queries one opening of the page ran, and the page */
    private static function queriesToOpen(): array
    {
        // A query with bound values is a prepared statement: MySQL counts it apart.
        $count = static fn(): int => array_sum(array_map(
            static fn(array $row): int => (int) $row['Value'],
            LegacyAppHarness::db()->rawQuery(
                "SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_stmt_execute')"
            )
        ));
        // Both counted openings start with empty caches, so they compare alike.
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $before = $count();
        [$page] = self::openPage();
        return [$count() - $before, $page];
    }

    #[RunInSeparateProcess]
    public function testThePageRunsNoQueryForEachInstrument(): void
    {
        // The first opening runs a few one-time queries. Count from the second.
        self::queriesToOpen();
        [$few] = self::queriesToOpen();
        foreach (range(1, 4) as $n) {
            LegacyAppHarness::db()->insert('instruments', [
                'instrument_id' => "inst-$n", 'machine_name' => "Analyzer $n", 'max_no_of_samples_in_a_batch' => 94,
                'status' => 'active',
            ]);
        }

        [$many, $page] = self::queriesToOpen();

        self::assertStringContainsString('Analyzer 4', $page, 'the page lists the new instruments');
        self::assertSame($few, $many, 'four more instruments add no query');
    }
}
