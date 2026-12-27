<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\TabletSeenMiddleware;
use App\Registries\ContainerRegistry;
use App\Services\AppTabletService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * InteLIS notes which tablet calls the API, with which app version and user, and shows it on the Tablets page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TabletsPageTest extends TestCase
{
    private const DATABASE = 'intelis_tablets_page_test';

    private const TABLET = ['deviceId' => 'a1b2c3d4e5f60718', 'appVersion' => '3.0.0', 'osVersion' => '16'];

    private static ?ResponseInterface $answer = null;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details', 'roles', 'user_details', 'app_phones', 'app_devices',
            's_app_menu', 'track_api_requests', 'activity_log',
        ]);
        // On some servers the new table has another collation than the older ones.
        $db->rawQuery('ALTER TABLE app_devices CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'remoteuser']);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        foreach ([5, 6] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            $db->insert('user_details', [
                'user_id' => "user-$lab", 'user_name' => "User $lab", 'login_id' => "user$lab", 'status' => 'active',
                'role_id' => 2, 'testing_lab_id' => $lab, 'api_token' => "token-$lab",
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, string> $headers */
    private static function call(
        array $headers,
        string $token = 'token-5',
        string $path = '/api/v1.1/vl/fetch-results.php'
    ): int {
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path)
            ->withHeader('Authorization', "Bearer $token");
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $page = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(204);
            }
        };
        self::$answer = ContainerRegistry::get(TabletSeenMiddleware::class)->process($request, $page);
        return self::$answer->getStatusCode();
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, body: string}
     */
    private static function block(string $block, array $session = ['roleId' => 1], mixed $deviceId = null): array
    {
        return LegacyAppHarness::runPageInProcess(
            '/admin/monitoring/block-tablet.php',
            ['deviceId' => $deviceId ?? self::TABLET['deviceId'], 'block' => $block],
            $session + ['userId' => 'admin', 'userName' => 'Admin']
        );
    }

    private static function blockedAt(): ?string
    {
        return self::saved()[0]['blocked_datetime'];
    }

    /** @return list<array<string, mixed>> */
    private static function saved(): array
    {
        return LegacyAppHarness::db()->rawQuery('SELECT * FROM app_devices ORDER BY device_id');
    }

    private static function seenAt(string $time): void
    {
        LegacyAppHarness::db()->rawQuery(
            'UPDATE app_devices SET first_seen_datetime = ?, last_seen_datetime = ?',
            [$time, $time]
        );
    }

    #[RunInSeparateProcess]
    public function testACallOfTheAppIsNotedWithItsVersionAndUser(): void
    {
        self::assertSame(204, self::call(self::TABLET + ['deviceModel' => 'Samsung A14']));

        [$tablet] = self::saved();
        self::assertSame(
            ['a1b2c3d4e5f60718', '3.0.0', '16', 'Samsung A14', 'user-5'],
            [
                $tablet['device_id'], $tablet['app_version'], $tablet['os_version'],
                $tablet['model'], $tablet['last_user_id'],
            ]
        );
        self::assertEqualsWithDelta(time(), strtotime((string) $tablet['last_seen_datetime']), 5);
    }

    #[RunInSeparateProcess]
    public function testAnUpdateOrAnotherUserIsNotedAtOnceAndTheFirstConnectionStays(): void
    {
        self::call(self::TABLET);
        $recent = date('Y-m-d H:i:s', time() - 60);
        self::seenAt($recent);

        self::call(self::TABLET);
        self::assertSame($recent, self::saved()[0]['last_seen_datetime'], 'One write in five minutes is enough');

        foreach ([['3.0.1', 5], ['3.0.1', 6]] as [$version, $user]) {
            self::seenAt($recent);
            self::call(['appVersion' => $version] + self::TABLET, "token-$user");
            [$tablet] = self::saved();
            self::assertSame([$version, "user-$user", $recent], [
                $tablet['app_version'], $tablet['last_user_id'], $tablet['first_seen_datetime'],
            ]);
            self::assertNotSame($recent, $tablet['last_seen_datetime']);
        }
    }

    #[RunInSeparateProcess]
    public function testACallThatSaysLessKeepsWhatIsKnown(): void
    {
        self::call(self::TABLET + ['deviceModel' => 'Samsung A14']);
        self::seenAt(date('Y-m-d H:i:s', time() - 301));

        self::call(['deviceId' => self::TABLET['deviceId']], 'token-6');

        [$tablet] = self::saved();
        self::assertSame(
            ['3.0.0', '16', 'Samsung A14', 'user-6'],
            [$tablet['app_version'], $tablet['os_version'], $tablet['model'], $tablet['last_user_id']]
        );
    }

    #[RunInSeparateProcess]
    public function testTheLastConnectionMovesOnAfterFiveMinutes(): void
    {
        self::call(self::TABLET);
        $before = date('Y-m-d H:i:s', time() - 301);
        self::seenAt($before);

        self::call(self::TABLET);

        self::assertNotSame($before, self::saved()[0]['last_seen_datetime']);
    }

    #[RunInSeparateProcess]
    public function testOnlyASignedInTabletIsNoted(): void
    {
        self::call([]);
        self::call(['deviceId' => ''] + self::TABLET);
        self::call(['deviceId' => "x' OR 1=1 --"] + self::TABLET);
        self::call(['deviceId' => str_repeat('a', 101)] + self::TABLET);
        self::call(self::TABLET, 'wrong-token');
        // The page checks the password first, and then notes the tablet itself.
        self::call(self::TABLET, 'token-5', '/api/v1.1/user/login.php');

        self::assertSame([], self::saved());
    }

    /** The code of a server can be newer than its database for a short time. */
    #[RunInSeparateProcess]
    public function testAMissingTableDoesNotStopTheCall(): void
    {
        LegacyAppHarness::db()->rawQuery('DROP TABLE app_devices');

        self::assertSame(204, self::call(self::TABLET));
    }

    #[RunInSeparateProcess]
    public function testThePageListsTheTabletsAndEscapesWhatTheySend(): void
    {
        self::call(['deviceModel' => '<script>alert(1)</script>', 'appVersion' => '10.0.0'] + self::TABLET);
        self::call(['deviceId' => 'second-tablet', 'appVersion' => '2.1.3'], 'token-6');
        foreach ([[7, 'old-installation'], [23, 'new-installation']] as [$number, $installation]) {
            LegacyAppHarness::db()->insert('app_phones', [
                'phone_id' => $number, 'installation_id' => $installation, 'device_id' => self::TABLET['deviceId'],
            ]);
        }

        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $page = LegacyAppHarness::runPageInProcess(
            '/admin/monitoring/tablets.php',
            [],
            ['userId' => 'admin', 'roleId' => 1, 'userName' => 'Admin']
        );

        self::assertSame(200, $page['status'], $page['body']);
        $parts = [
            '10.0.0 &times; 1', '2.1.3 &times; 1', '<td>023</td>', '<td>2.1.3</td>', 'User 5', 'Lab 6',
            '&lt;script&gt;alert(1)',
        ];
        foreach ($parts as $part) {
            self::assertStringContainsString($part, $page['body']);
        }
        self::assertStringNotContainsString('<script>alert(1)', $page['body']);
        self::assertStringNotContainsString('<td>007</td>', $page['body'], 'The newest installation counts');
        self::assertLessThan(
            strpos($page['body'], '2.1.3 &times; 1'),
            strpos($page['body'], '10.0.0 &times; 1'),
            'The newest version comes first'
        );
    }

    #[RunInSeparateProcess]
    public function testALabOnASharedServerSeesTheTabletsOfItsOwnUsers(): void
    {
        self::call(self::TABLET);
        self::call(['deviceId' => 'second-tablet'], 'token-6');
        $list = static fn(): array => array_column(
            ContainerRegistry::get(AppTabletService::class)->tablets(),
            'device_id'
        );

        LegacyAppHarness::withSession(['roleId' => 1]);
        self::assertCount(2, $list());

        LegacyAppHarness::withSession(['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => 6]);
        self::assertSame(['second-tablet'], $list());
    }

    #[RunInSeparateProcess]
    public function testABlockedTabletIsToldAndCanOnlySendItsSamples(): void
    {
        self::call(self::TABLET);
        self::assertSame(200, self::block('yes')['status']);

        self::assertSame(403, self::call(self::TABLET));
        $answer = json_decode((string) self::$answer?->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($answer['deviceBlocked'], 'The app looks for exactly this');
        self::assertSame('failed', $answer['status']);

        foreach (['vl', 'eid', 'generic-tests'] as $test) {
            self::assertSame(204, self::call(self::TABLET, 'token-5', "/api/v1.1/$test/save-request.php"));
        }
        self::assertSame(204, self::call(self::TABLET, 'token-5', '/api/v1.1/covid-19/add-request.php'));
        $others = [
            '/api/v1.1/init.php',
            '/api/v1.1/vl/fetch-results.php/save-request.php',
            '/api/v1.1/save-request.php',
        ];
        foreach ($others as $path) {
            self::assertSame(403, self::call(self::TABLET, 'token-5', $path), $path);
        }
        // Another user on the same tablet, then the same user on another tablet.
        self::assertSame(403, self::call(self::TABLET, 'token-6'));
        self::assertSame('user-5', self::saved()[0]['last_user_id'], 'The lab of user-6 must not get the tablet');
        self::assertSame(204, self::call(['deviceId' => 'second-tablet'] + self::TABLET));

        self::assertSame(200, self::block('no')['status']);
        self::assertSame(204, self::call(self::TABLET));
        self::assertSame(['block-tablet', 'unblock-tablet'], array_column(
            LegacyAppHarness::db()->rawQuery('SELECT event_type FROM activity_log ORDER BY log_id'),
            'event_type'
        ));
    }

    #[RunInSeparateProcess]
    public function testTheFirstCallAfterABlockIsNotedAtOnce(): void
    {
        self::call(self::TABLET);
        $seen = date('Y-m-d H:i:s', time() - 60);
        self::seenAt($seen);
        LegacyAppHarness::db()->rawQuery(
            'UPDATE app_devices SET blocked_datetime = ?',
            [date('Y-m-d H:i:s', time() - 30)]
        );

        self::call(self::TABLET);

        self::assertNotSame($seen, self::saved()[0]['last_seen_datetime']);
    }

    #[RunInSeparateProcess]
    public function testASecondBlockKeepsTheTimeOfTheFirst(): void
    {
        self::call(self::TABLET);
        LegacyAppHarness::db()->rawQuery("UPDATE app_devices SET blocked_datetime = '2026-12-01 10:00:00'");

        self::assertSame(200, self::block('yes')['status']);

        self::assertSame('2026-12-01 10:00:00', self::blockedAt());
    }

    #[RunInSeparateProcess]
    public function testOnlyAUserWithThePermissionBlocksATabletTheySee(): void
    {
        self::call(self::TABLET);
        $page = ['/admin/monitoring/tablets.php' => '/admin/monitoring/tablets.php'];
        $lab = ['roleId' => 2, 'accessType' => 'testing-lab'];
        self::assertSame(403, self::block('yes', $lab + ['labId' => 5, 'privileges' => $page])['status']);

        $page['/admin/monitoring/block-tablet.php'] = '/admin/monitoring/block-tablet.php';
        self::assertSame(404, self::block('yes', $lab + ['labId' => 6, 'privileges' => $page])['status']);
        self::assertSame(404, self::block('yes', deviceId: 'unknown-tablet')['status']);
        self::assertSame(400, self::block('maybe')['status']);
        self::assertSame(400, self::block('yes', deviceId: ['a'])['status']);
        self::assertNull(self::blockedAt());

        self::assertSame(200, self::block('yes', $lab + ['labId' => 5, 'privileges' => $page])['status']);
        self::assertNotNull(self::blockedAt());
    }
}
