<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The support form (app/support/save-screenshot.php) sends its email through
 * the mail server in the config file (adminEmail*), from the result-email
 * address (other_config rs_email), as result emails do.
 *
 * Needs the test database and a Mailpit server, like ResultEmailSendTest.
 * Each test runs in its own process because the page reads SYSTEM_CONFIG, a
 * constant, for the mail server.
 */
final class SupportEmailSendTest extends TestCase
{
    private const DATABASE = 'intelis_support_email_send_test';

    private string $token = '';

    /** @return array{0: string, 1: int} */
    private static function smtp(): array
    {
        $server = (string) (getenv('INTELIS_TEST_MAILPIT_SMTP') ?: 'localhost:1025');
        [$host, $port] = explode(':', $server) + [1 => '1025'];
        return [$host, (int) $port];
    }

    private static function api(): string
    {
        return rtrim((string) (getenv('INTELIS_TEST_MAILPIT_API') ?: 'http://localhost:8025'), '/');
    }

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        [$host, $port] = self::smtp();
        $socket = @fsockopen($host, $port, $errno, $error, 2);
        if ($socket === false || @file_get_contents(self::api() . '/api/v1/info') === false) {
            self::markTestSkipped("No Mailpit at $host:$port and " . self::api() . '.');
        }
        fclose($socket);

        if (!defined('UPLOAD_PATH')) {
            // The app's bootstrap defines it, the test bootstrap does not. No file is written here.
            define('UPLOAD_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intelis-support-test-uploads');
        }
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'recency' => ['crosslogin' => false],
                'system' => ['debug_mode' => false],
                'adminEmailHost' => $host,
                'adminEmailPort' => $port,
                'adminEmailEncryption' => '',
                'adminEmailUserName' => '',
                'adminEmailPassword' => '',
            ]);
        }

        $db = LegacyAppHarness::boot(
            TestRun::database(self::DATABASE),
            ['global_config', 'system_config', 'other_config', 'support']
        );
        $db->rawQuery(
            "INSERT INTO global_config (display_name, name, value, category, status)
             VALUES ('Support Email', 'support_email', 'help@example.org, desk@example.org', 'general', 'active')"
        );
        LegacyAppHarness::withSession(['userId' => 'u1', 'userName' => 'Lab User']);

        $this->token = bin2hex(random_bytes(6));
        $db->insert('support', [
            'support_id' => 1,
            'feedback' => "Printer jams {$this->token}",
            'feedback_url' => "https://lab.example.org/vl/requests/?q='x'",
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, mixed> the page's JSON reply */
    private function submit(): array
    {
        $request = LegacyAppHarness::withPost(['supportId' => base64_encode('1')], '/support/save-screenshot.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        ob_start();
        try {
            $response = $handler->handle($request);
        } finally {
            $echoed = (string) ob_get_clean();
        }
        $body = $echoed . (string) $response->getBody();

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> this test's messages in Mailpit */
    private function delivered(): array
    {
        $found = json_decode((string) file_get_contents(
            self::api() . '/api/v1/search?query=' . rawurlencode($this->token)
        ), true);
        return $found['messages'] ?? [];
    }

    private function storedStatus(): string
    {
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT status FROM support WHERE support_id = 1');

        return (string) $row['status'];
    }

    #[RunInSeparateProcess]
    public function testItIsSentThroughTheResultEmailServerFromTheResultEmailAddress(): void
    {
        LegacyAppHarness::db()->insert('other_config', [
            'type' => 'result', 'name' => 'rs_email', 'value' => 'lab@example.org',
        ]);

        $reply = $this->submit();

        self::assertSame(1, $reply['status']);
        self::assertSame('sent', $this->storedStatus());
        $messages = $this->delivered();
        self::assertCount(1, $messages);
        $message = json_decode((string) file_get_contents(
            self::api() . '/api/v1/message/' . $messages[0]['ID']
        ), true);
        self::assertSame('lab@example.org', $message['From']['Address']);
        self::assertSame(['help@example.org', 'desk@example.org'], array_column($message['To'], 'Address'));
        self::assertSame('Support', $message['Subject']);
        self::assertStringContainsString(
            "href='https://lab.example.org/vl/requests/?q=&#039;x&#039;'",
            $message['HTML'],
            'the feedback link is escaped'
        );
    }

    #[RunInSeparateProcess]
    public function testWithoutAResultEmailAddressNothingIsSent(): void
    {
        $reply = $this->submit();

        self::assertSame(0, $reply['status']);
        self::assertSame('active', $this->storedStatus());
        self::assertSame([], $this->delivered());
    }
}
