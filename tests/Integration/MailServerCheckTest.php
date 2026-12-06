<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\MailService;
use PHPUnit\Framework\TestCase;

/**
 * Tests MailService::check() against Mailpit, a real SMTP server. The check logs
 * in and disconnects, and sends no email. INTELIS_TEST_MAILPIT_SMTP and
 * INTELIS_TEST_MAILPIT_API point at Mailpit, as in ResultEmailSendTest.
 */
final class MailServerCheckTest extends TestCase
{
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

    private static function messageCount(): int
    {
        $info = json_decode((string) file_get_contents(self::api() . '/api/v1/messages?limit=1'), true);
        return (int) ($info['total'] ?? -1);
    }

    protected function setUp(): void
    {
        [$host, $port] = self::smtp();
        $socket = @fsockopen($host, $port, $errno, $error, 2);
        if ($socket === false || @file_get_contents(self::api() . '/api/v1/info') === false) {
            self::markTestSkipped("No Mailpit at $host:$port and " . self::api() . '.');
        }
        fclose($socket);
    }

    public function testAServerThatAcceptsTheLoginPassesAndReceivesNoEmail(): void
    {
        [$host, $port] = self::smtp();
        $before = self::messageCount();

        $failure = (new MailService(['host' => $host, 'port' => $port, 'encryption' => '']))->check();

        self::assertNull($failure);
        self::assertSame($before, self::messageCount(), 'a check sends nothing');
    }

    public function testAServerThatCannotBeReachedSaysWhy(): void
    {
        $failure = (new MailService(['host' => '127.0.0.1', 'port' => 1, 'encryption' => '', 'timeout' => 2]))->check();

        self::assertNotNull($failure);
        self::assertStringNotContainsString("\n", $failure, 'the reason is one line');
        self::assertStringContainsString('Connection could not be established', $failure);
    }
}
