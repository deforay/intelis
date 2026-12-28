<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use Closure;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SessionHandler;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The data requests of the dashboard keep no other page of their user waiting. PHP gives a
 * session to one request at a time, and these held it through their slow queries.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class DashboardReleasesSessionTest extends TestCase
{
    private const DATABASE = 'intelis_dashboard_releases_session';
    private const RANGE = ['sampleCollectionDate' => '01-Sep-2026 to 30-Sep-2026', 'type' => 'vl'];

    private string $sessions = '';

    /** How many queries had run when the page let its session go. */
    private ?int $queriesBefore = null;

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_vl', 'testing_labs', 'facility_details', 'system_config', 'global_config',
            'r_vl_sample_rejection_reasons', 'geographical_divisions',
        ]);
        $db->insert('r_sample_status', [
            'status_id' => RECEIVED_AT_TESTING_LAB, 'status_name' => 'Received', 'status' => 'active',
        ]);
        foreach ([[101, 'Clinic One'], [102, 'Clinic Two']] as [$id, $name]) {
            $db->insert('facility_details', ['facility_id' => $id, 'facility_name' => $name, 'status' => 'active']);
            $db->insert('form_vl', [
                'unique_id' => "u-$id", 'facility_id' => $id, 'lab_id' => 10,
                'sample_code' => "VL-$id", 'result_status' => RECEIVED_AT_TESTING_LAB,
                'sample_collection_date' => '2026-09-02 09:00:00',
                'request_created_datetime' => '2026-09-02 10:00:00',
            ]);
        }
        $this->sessions = VAR_PATH . '/dashboard-sessions-' . bin2hex(random_bytes(6));
        mkdir($this->sessions, 0700, true);
        ini_set('session.save_path', $this->sessions);
    }

    protected function tearDown(): void
    {
        if ($this->sessions !== '') {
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

    /** What the page answers a user of Clinic One, on an STS. */
    private function answer(string $page, array $post, array $session = []): string
    {
        session_set_save_handler(new class (fn() => $this->queriesBefore ??= self::queries()) extends SessionHandler {
            public function __construct(private readonly Closure $closing)
            {
            }

            public function close(): bool
            {
                ($this->closing)();
                return parent::close();
            }
        });
        session_start();
        LegacyAppHarness::withSession($session + [
            'roleId' => 1, 'accessType' => 'collection-site', 'facilityMap' => '101',
            'instance' => ['type' => 'remoteuser'],
        ]);
        $request = LegacyAppHarness::withPost($post, $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    #[RunInSeparateProcess]
    #[TestWith(['/dashboard/get-sample-result.php', self::RANGE])]
    #[TestWith(['/dashboard/get-sample-count.php', self::RANGE])]
    #[TestWith(['/dashboard/get-collection-samples.php', ['table' => 'form_vl', 'facilityId' => ['Clinic One']]])]
    #[TestWith(['/vl/program-management/get-vl-monthly-threshold-report.php', ['labsBelowTarget' => 'yes']])]
    public function testThePageLetsTheSessionGo(string $page, array $post): void
    {
        self::assertNotSame('', $this->answer($page, $post));

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertNotNull($this->queriesBefore);
        self::assertGreaterThan($this->queriesBefore, self::queries(), 'the page queries after it let the session go');
    }

    /** The facilities of the user come from the session, so they must still apply. */
    #[RunInSeparateProcess]
    #[TestWith(['/dashboard/get-sample-count.php', self::RANGE])]
    #[TestWith(['/dashboard/get-collection-samples.php', ['table' => 'form_vl'] + self::RANGE])]
    public function testTheCountsKeepTheFacilitiesOfTheUser(string $page, array $post): void
    {
        $body = $this->answer($page, $post);

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertStringContainsString('Clinic One', $body);
        self::assertStringNotContainsString('Clinic Two', $body);
    }

    /** Both clinics sent their sample to lab 10. A user of lab 11 has none. */
    #[RunInSeparateProcess]
    #[TestWith([10, 2])]
    #[TestWith([11, 0])]
    public function testTheSearchByFacilityCountsTheSamplesOfTheUsersLab(int $labId, int $clinics): void
    {
        $body = $this->answer('/dashboard/get-collection-samples.php', ['table' => 'form_vl'] + self::RANGE, [
            'roleId' => 4, 'accessType' => 'testing-lab', 'labId' => $labId, 'facilityMap' => '',
        ]);

        self::assertSame($clinics, preg_match_all('/Clinic (One|Two)/', $body));
    }
}
