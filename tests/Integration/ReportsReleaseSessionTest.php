<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SessionHandler;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The reports keep no other page of their user waiting. PHP gives a session to one request at
 * a time, and these held it through their slow queries.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ReportsReleaseSessionTest extends TestCase
{
    private const DATABASE = 'intelis_reports_release_session';
    private const TABLES = [
        'r_sample_status', 'roles', 'user_details', 'form_vl', 'form_eid', 'form_tb', 'form_cd4',
        'form_hepatitis', 'form_covid19', 'form_generic', 'facility_details', 'testing_labs',
        'geographical_divisions', 'system_config', 'global_config', 's_vlsm_instance', 'resources',
        'privileges', 'batch_details', 'test_result_attempts', 'r_recommended_corrective_actions',
        'r_eid_results', 'r_tb_sample_type', 'r_implementation_partners', 'r_funding_sources',
        'r_vl_test_reasons', 'r_vl_test_failure_reasons', 'instruments', 'activity_log', 'user_page_usage',
        's_lis_remote_commands', 'r_vl_sample_rejection_reasons', 'r_eid_sample_rejection_reasons',
        'r_tb_sample_rejection_reasons', 'r_cd4_sample_rejection_reasons',
        'r_hepatitis_sample_rejection_reasons', 'r_covid19_sample_rejection_reasons',
        'r_generic_sample_rejection_reasons', 'r_vl_sample_type', 'r_eid_sample_type', 'r_test_types',
        'track_api_requests',
    ];
    private const DATES = '01-Sep-2026 to 30-Sep-2026';

    /** One row of a longer list, so its total is counted and kept for the next page. */
    private const ONE_AT_LAB = ['section' => 'samples', 'testType' => 'eid', 'iDisplayLength' => 1];

    private string $sessions = '';

    /** @var list<int> how many queries had run each time the page let its session go */
    private array $closedAt = [];

    /** What another request does the first time the page lets the session go. */
    private ?Closure $whileFree = null;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        // Every test runs in a process of its own.
        define('SYSTEM_CONFIG', ['modules' => ['vl' => true, 'eid' => true]]);
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        $db->insert('r_sample_status', [
            'status_id' => RECEIVED_AT_TESTING_LAB, 'status_name' => 'Received', 'status' => 'active',
        ]);
        $db->insert('facility_details', ['facility_id' => 10, 'facility_name' => 'Lab', 'status' => 'active']);
        foreach (['E1', 'E2'] as $code) {
            $db->insert('form_eid', [
                'unique_id' => $code, 'vlsm_instance_id' => 'test', 'sample_code' => $code,
                'facility_id' => 10, 'lab_id' => 10, 'result_status' => RECEIVED_AT_TESTING_LAB,
                'sample_collection_date' => '2026-09-02 09:00:00',
                'sample_received_at_lab_datetime' => '2026-09-03 09:00:00',
            ]);
        }
        $this->sessions = VAR_PATH . '/report-sessions-' . bin2hex(random_bytes(6));
        mkdir($this->sessions, 0700, true);
        ini_set('session.save_path', $this->sessions);
    }

    protected function tearDown(): void
    {
        if ($this->sessions !== '') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            LegacyAppHarness::shutdown();
            array_map('unlink', glob($this->sessions . '/*') ?: []);
            rmdir($this->sessions);
        }
        $_SESSION = [];
    }

    private static function queries(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
    }

    private function sessionClosed(): void
    {
        $this->closedAt[] = self::queries();
        $other = $this->whileFree;
        $this->whileFree = null;
        $other?->__invoke();
    }

    /** @return array<string, mixed> the session as the next request of the user reads it */
    private function saved(): array
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $_SESSION = [];
        session_start();
        return $_SESSION;
    }

    private function answer(string $page, array $post): string
    {
        session_set_save_handler(new class ($this->sessionClosed(...)) extends SessionHandler {
            public function __construct(private readonly Closure $closing)
            {
            }

            public function close(): bool
            {
                $closed = parent::close();
                ($this->closing)();
                return $closed;
            }
        });
        session_start();
        LegacyAppHarness::withSession([
            'roleId' => 1,
            'instance' => ['type' => 'remoteuser'],
            'modules' => ['vl' => 'vl', 'eid' => 'eid'],
        ]);
        $request = LegacyAppHarness::withPost($post, $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    /** @return array<string, array{string, array<string, mixed>}> page, and what it is sent */
    public static function pages(): array
    {
        $dates = ['dateRange' => self::DATES, 'sampleCollectionDate' => self::DATES, 'clinicName' => ''];
        $vl = $dates + ['testKey' => 'vl', 'testType' => 'vl'];

        return [
            'ageing' => ['/reports/get-sample-ageing.php', $vl + ['section' => 'flow']],
            'indicators' => ['/reports/get-lab-performance-indicators.php', $vl + ['section' => 'overview']],
            'repeated tests' => ['/reports/get-repeated-tests.php', $vl],
            'instruments' => ['/reports/get-instrument-test-volumes.php', $vl],
            'referral map' => ['/reports/get-referral-map-data.php', $dates + ['refresh' => 'true']],
            'referral summary' => ['/reports/get-referral-summary.php', $dates + ['testType' => ['eid']]],
            'data quality' => ['/reports/get-data-quality.php', $vl + ['action' => 'summary']],
            'EID quality' => ['/eid/qa/get-qa-monitoring-data.php', $dates + ['section' => 'summary']],
            'VL rejections' => ['/vl/program-management/get-rejection-result.php', $dates],
            'EID rejections' => ['/eid/management/get-rejected-samples.php', $dates],
            'TB rejections' => ['/tb/management/get-rejected-samples.php', $dates],
            'CD4 rejections' => ['/cd4/management/get-rejected-samples.php', $dates],
            'hepatitis rejections' => ['/hepatitis/management/get-rejected-samples.php', $dates],
            'COVID-19 rejections' => ['/covid-19/management/get-rejected-samples.php', $dates],
            'Custom Test rejections' => ['/generic-tests/program-management/get-rejection-result.php', $dates],
            'page usage' => ['/admin/monitoring/get-page-usage.php', $dates],
            'activity log' => ['/admin/monitoring/get-activity-log.php', $dates],
            'sources' => ['/admin/monitoring/get-sources-of-requests-breakdown.php', $vl + ['view' => 'clinic']],
            'sync status' => ['/admin/monitoring/get-sync-status.php', $dates],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('pages')]
    public function testTheReportQueriesAfterItLetTheSessionGo(string $page, array $post): void
    {
        $body = $this->answer($page, $post);

        self::assertNotSame('', $body);
        self::assertDoesNotMatchRegularExpression('/Unable to load|Failed to/', $body);

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertGreaterThan($this->closedAt[0], self::queries(), 'the report queries with the session free');
    }

    /**
     * The export of a page runs the search the page saved, with its filters.
     *
     * @param array<string, mixed> $post
     */
    #[RunInSeparateProcess]
    #[TestWith(['/cd4/management/get-rejected-samples.php', 'cd4RejectedSamples'])]
    #[TestWith(['/covid-19/management/get-rejected-samples.php', 'covid19RejectedSamples'])]
    #[TestWith(['/eid/management/get-rejected-samples.php', 'eidRejectedSamples'])]
    #[TestWith(['/generic-tests/program-management/get-rejection-result.php', 'genericTestsRejectedSamples'])]
    #[TestWith(['/hepatitis/management/get-rejected-samples.php', 'hepatitisRejectedSamples'])]
    #[TestWith(['/tb/management/get-rejected-samples.php', 'tbRejectedSamples'])]
    #[TestWith(['/vl/program-management/get-rejection-result.php', 'vlRejectedSamplesQuery'])]
    #[TestWith(['/vl/program-management/get-sample-testing-report.php', 'sampleTestingReport_vl'])]
    #[TestWith(['/admin/monitoring/get-sync-status.php', 'labSyncStatus', ['province' => '77'], '77',
        'labSyncStatusParams'])]
    public function testTheSearchIsKeptForTheExport(
        string $page,
        string $key,
        array $post = [],
        string $filter = '2026-09-01',
        ?string $filterKey = null
    ): void {
        $this->answer($page, $post + ['sampleCollectionDate' => self::DATES, 'clinicName' => '']);

        $saved = $this->saved();
        self::assertStringContainsString('SELECT', strtoupper((string) json_encode($saved[$key] ?? null)));
        self::assertStringContainsString($filter, (string) json_encode($saved[$filterKey ?? $key] ?? null));
    }

    /** Two tabs: the search that started last is the one to export, also when it finishes first. */
    #[RunInSeparateProcess]
    public function testAnOlderSearchLeavesTheNewerOneAlone(): void
    {
        $this->whileFree = function (): void {
            $newer = 'SELECT 1 AS newer';
            file_put_contents(
                $this->sessions . '/sess_' . session_id(),
                'sampleTestingReport_vl|' . serialize($newer) . 'sampleTestingReport_vlCount|' . serialize(7),
                FILE_APPEND
            );
        };
        $this->answer('/vl/program-management/get-sample-testing-report.php', ['sampleCollectionDate' => self::DATES]);

        $saved = $this->saved();
        self::assertSame('SELECT 1 AS newer', $saved['sampleTestingReport_vl']);
        self::assertSame(7, $saved['sampleTestingReport_vlCount']);
    }

    /** These save a count after their query. */
    #[RunInSeparateProcess]
    #[TestWith(['/reports/get-data-quality.php', ['action' => 'samples', 'testType' => 'vl'], 'dataQualityListing'])]
    #[TestWith(['/reports/get-patient-timeline.php', ['action' => 'timeline', 'patientId' => 'P1'],
        'patientTimelineCounts'])]
    #[TestWith(['/vl/program-management/get-sample-testing-report.php', [], 'sampleTestingReport_vlCount'])]
    #[TestWith(['/reports/get-sample-ageing.php', self::ONE_AT_LAB + ['stage' => 'atLab'], 'queryCounters'])]
    #[TestWith(['/eid/qa/get-qa-monitoring-data.php', self::ONE_AT_LAB + ['node' => 'atLab'], 'queryCounters'])]
    public function testWhatTheReportSavesIsKept(string $page, array $post, string $key): void
    {
        $body = $this->answer($page, $post + ['sampleCollectionDate' => self::DATES, 'dateRange' => self::DATES]);
        self::assertDoesNotMatchRegularExpression('/Unable to load|Failed to/', $body);
        self::assertGreaterThan($this->closedAt[0], self::queries(), 'the report queries with the session free');
        self::assertArrayHasKey($key, $this->saved());
    }
}
