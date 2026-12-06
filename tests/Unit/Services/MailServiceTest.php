<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\MailService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class MailServiceTest extends TestCase
{
    public function testSslConnectsWithTlsFromTheStart(): void
    {
        $transport = $this->transport(['encryption' => 'ssl', 'port' => 465]);

        self::assertTrue($this->stream($transport)->isTLS());
        self::assertFalse($transport->isTlsRequired());
    }

    public function testTlsUpgradesWithStarttlsAndRefusesAServerThatCannot(): void
    {
        $transport = $this->transport(['encryption' => 'tls', 'port' => 587]);

        self::assertFalse($this->stream($transport)->isTLS());
        self::assertTrue($transport->isAutoTls());
        self::assertTrue($transport->isTlsRequired());
    }

    public function testNoEncryptionNeverTriesStarttls(): void
    {
        $transport = $this->transport(['encryption' => '', 'port' => 25]);

        self::assertFalse($this->stream($transport)->isTLS());
        self::assertFalse($transport->isAutoTls());
        self::assertFalse($transport->isTlsRequired());
    }

    public function testSelfSignedCertificatesAreAccepted(): void
    {
        $ssl = $this->stream($this->transport(['encryption' => 'tls']))->getStreamOptions()['ssl'] ?? [];

        self::assertFalse($ssl['verify_peer'] ?? true);
        self::assertFalse($ssl['verify_peer_name'] ?? true);
        self::assertTrue($ssl['allow_self_signed'] ?? false);
    }

    public function testATimeoutIsSetSoADeadServerDoesNotHoldTheRun(): void
    {
        self::assertSame(
            (float) MailService::DEFAULT_TIMEOUT,
            $this->stream($this->transport([]))->getTimeout()
        );
        self::assertSame(5.0, $this->stream($this->transport(['timeout' => 5]))->getTimeout());
    }

    public function testCredentialsAreSentOnlyWhenAUsernameIsSet(): void
    {
        self::assertSame('', $this->transport([])->getUsername());

        $transport = $this->transport(['username' => 'lab@example.org', 'password' => 'secret']);
        self::assertSame('lab@example.org', $transport->getUsername());
        self::assertSame('secret', $transport->getPassword());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function addresses(): iterable
    {
        yield 'plain' => ['clinic@example.org', true];
        yield 'accented name and domain' => ["jos\u{e9}@ex\u{e4}mple.org", true];
        yield 'missing domain' => ['clinic@', false];
        yield 'space' => ['clinic lab@example.org', false];
        yield 'double dot' => ['clinic@example..org', false];
        yield 'undotted domain' => ['clinic@localhost', false];
        yield 'accented, undotted domain' => ["jos\u{e9}@ex\u{e4}mple", false];
    }

    #[DataProvider('addresses')]
    public function testAddressCheck(string $address, bool $valid): void
    {
        self::assertSame($valid, MailService::isValidAddress($address));
    }

    /** @param array<string, mixed> $smtp */
    private function transport(array $smtp): EsmtpTransport
    {
        $transport = (new MailService($smtp + ['host' => 'mail.example.org', 'port' => 25]))->transport();
        self::assertInstanceOf(EsmtpTransport::class, $transport);

        return $transport;
    }

    private function stream(EsmtpTransport $transport): SocketStream
    {
        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);

        return $stream;
    }
}
