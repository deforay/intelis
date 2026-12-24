<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A save-request call whose body cannot be read is refused, and recorded as a
 * call with no samples. The page used to read variables it had not set yet, and
 * PHP warned about each.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiSaveUnreadableBodyTest extends TestCase
{
    private const string DATABASE = 'intelis_api_unreadable_body_test';
    private const string TOKEN = 'unreadable-body-token';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        require_once ROOT_PATH . '/app/system/version.php';
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'track_api_requests', 'roles', 'user_details',
            'user_facility_map', 'facility_details', 'testing_labs', 'health_facilities',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => '7']);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'caller', 'user_name' => 'Caller', 'login_id' => 'caller', 'status' => 'active',
            'role_id' => 2, 'app_access' => 'yes', 'api_token' => self::TOKEN,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string, string}> the API folder, and its name in the recorded call */
    public static function pages(): iterable
    {
        yield 'VL' => ['vl', 'vl'];
        yield 'EID' => ['eid', 'eid'];
        yield 'COVID-19' => ['covid-19', 'covid19'];
        yield 'TB' => ['tb', 'tb'];
        yield 'Custom Tests' => ['generic-tests', 'generic-tests'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('pages')]
    public function testAnUnreadableBodyIsRefusedWithNoWarning(string $folder, string $testType): void
    {
        $path = "/api/v1.1/$folder/save-request.php";
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = $path;
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{"appVersion": "1", "data": [{"appSam'));
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $warnings = [];
        set_error_handler(static function (int $level, string $message, string $file) use (&$warnings): bool {
            if (str_ends_with($file, 'save-request.php')) {
                $warnings[] = $message;
            }
            return true;
        });
        try {
            $body = (string) $handler->handle($request)->getBody();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);
        self::assertSame(400, http_response_code());
        $answer = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('failed', $answer['status']);
        self::assertSame([], $answer['data']);
        $calls = LegacyAppHarness::db()->rawQuery(
            'SELECT number_of_records, request_type, test_type FROM track_api_requests'
        );
        self::assertSame(
            [['number_of_records' => '0', 'request_type' => 'save-request', 'test_type' => $testType]],
            $calls
        );
    }
}
