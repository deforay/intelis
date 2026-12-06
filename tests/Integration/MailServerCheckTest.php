<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\MailService;
use PHPUnit\Framework\TestCase;

/**
 * Tests MailService::check() against tests/Support/smtp-stub.php, an SMTP server
 * that accepts one password and records every command it receives. The stub
 * belongs to this test alone, so its record shows exactly what the check sent.
 */
final class MailServerCheckTest extends TestCase
{
    private const string PASSWORD = 'right-password';

    /** @var resource|null */
    private $stub = null;
    private int $port = 0;
    private string $log = '';

    protected function setUp(): void
    {
        $this->log = sys_get_temp_dir() . '/intelis-smtp-stub-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.log';
        touch($this->log);
        $pipes = [];
        $this->stub = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/smtp-stub.php', $this->log, self::PASSWORD],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($this->stub);
        $this->port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $this->port, 'the stub prints its port');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->stub)) {
            proc_terminate($this->stub);
            proc_close($this->stub);
        }
        @unlink($this->log);
    }

    private function check(string $password): ?string
    {
        return (new MailService([
            'host' => '127.0.0.1', 'port' => $this->port, 'encryption' => '',
            'username' => 'lab@example.org', 'password' => $password, 'timeout' => 5,
        ]))->check();
    }

    /** @return list<string> the commands the stub received */
    private function received(): array
    {
        return file($this->log, FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function testTheRightPasswordPassesAndNoEmailIsSent(): void
    {
        self::assertNull($this->check(self::PASSWORD));

        $received = $this->received();
        self::assertContains('LOGIN ACCEPTED', $received, 'the check logs in');
        self::assertSame('QUIT', end($received), 'and disconnects');
        foreach (['MAIL', 'RCPT', 'DATA'] as $sending) {
            self::assertNotContains($sending, $received, 'a check sends no email');
        }
    }

    public function testAWrongPasswordFailsAndSaysWhy(): void
    {
        $failure = $this->check('wrong-password');

        self::assertNotNull($failure);
        self::assertContains('LOGIN REFUSED', $this->received());
        self::assertStringNotContainsString("\n", $failure, 'the reason is one line');
    }

    public function testAServerThatCannotBeReachedSaysWhy(): void
    {
        $failure = (new MailService(['host' => '127.0.0.1', 'port' => 1, 'encryption' => '', 'timeout' => 2]))->check();

        self::assertNotNull($failure);
        self::assertStringContainsString('Connection could not be established', $failure);
    }
}
