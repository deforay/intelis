<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * The one place that sends email, through Symfony Mailer.
 *
 * Symfony Mailer ships with every install already (the scheduler, Crunz,
 * depends on it), so sending mail needs no library of its own.
 *
 * The mail server is an array: host, port, encryption ('ssl', 'tls' or ''),
 * username, password and, optionally, timeout in seconds. 'ssl' connects with
 * TLS from the start (usually port 465). 'tls' upgrades with STARTTLS and
 * refuses a server that cannot (usually port 587). '' sends in clear text and
 * never tries STARTTLS.
 *
 * Certificates are not verified: lab mail servers often use self-signed ones,
 * and refusing them would stop result emails at those labs.
 */
final class MailService
{
    /** Seconds to wait for the mail server. PHP's default is 60, PHPMailer's was 300. */
    public const int DEFAULT_TIMEOUT = 30;

    /**
     * @param array<string, mixed> $smtp the mail server, as described above
     * @param TransportInterface|null $transport replaces the SMTP connection (tests)
     */
    public function __construct(
        private readonly array $smtp,
        private readonly ?TransportInterface $transport = null,
    ) {
    }

    /** The mail server in the adminEmail* settings of the config file. */
    public static function fromSystemConfig(): self
    {
        return new self([
            'host' => SYSTEM_CONFIG['adminEmailHost'] ?? 'smtp.gmail.com',
            'port' => SYSTEM_CONFIG['adminEmailPort'] ?? 465,
            'encryption' => SYSTEM_CONFIG['adminEmailEncryption'] ?? 'ssl',
            'username' => SYSTEM_CONFIG['adminEmailUserName'] ?? '',
            'password' => SYSTEM_CONFIG['adminEmailPassword'] ?? '',
        ]);
    }

    /**
     * The From address for email sent through the config-file mail server: the
     * address on the Test Result Email Config page (other_config rs_email).
     * The mail server already accepts it, because result emails use it.
     */
    public static function configuredSender(DatabaseService $db): string
    {
        $row = $db->rawQueryOne("SELECT `value` FROM other_config WHERE type = 'result' AND name = 'rs_email'");

        return trim((string) ($row['value'] ?? ''));
    }

    /**
     * Sends one email. The envelope sender is the From address.
     *
     * @throws TransportExceptionInterface when the mail server cannot be
     *         reached or refuses the email
     */
    public function send(Email $email): void
    {
        $this->transport()->send($email, Envelope::create($email));
    }

    /**
     * Connects to the mail server, logs in and disconnects. Sends no email.
     *
     * Returns null when the login works. Otherwise returns the mail server's
     * refusal or the connection error, on one line.
     */
    public function check(): ?string
    {
        $transport = $this->transport();
        if (!$transport instanceof EsmtpTransport) {
            return null;
        }
        try {
            $transport->start();
            $transport->stop();
        } catch (Throwable $e) {
            return trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
        }

        return null;
    }

    /**
     * Whether a mail server is set up: a host in the config file, and a From
     * address on Edit Test Result Email Configuration.
     */
    public static function isSetUp(DatabaseService $db): bool
    {
        return trim((string) (SYSTEM_CONFIG['adminEmailHost'] ?? '')) !== ''
            && self::configuredSender($db) !== '';
    }

    /** The connection to the mail server. Each call opens a new one. */
    public function transport(): TransportInterface
    {
        if ($this->transport !== null) {
            return $this->transport;
        }

        $encryption = (string) ($this->smtp['encryption'] ?? '');
        $transport = new EsmtpTransport(
            (string) ($this->smtp['host'] ?? ''),
            (int) ($this->smtp['port'] ?? 0),
            $encryption === 'ssl'
        );
        $transport->setAutoTls($encryption === 'tls');
        $transport->setRequireTls($encryption === 'tls');

        $username = (string) ($this->smtp['username'] ?? '');
        if ($username !== '') {
            $transport->setUsername($username);
            $transport->setPassword((string) ($this->smtp['password'] ?? ''));
        }

        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $stream->setTimeout((float) ($this->smtp['timeout'] ?? self::DEFAULT_TIMEOUT));
        $options = $stream->getStreamOptions();
        $options['ssl']['verify_peer'] = false;
        $options['ssl']['verify_peer_name'] = false;
        $options['ssl']['allow_self_signed'] = true;
        $stream->setStreamOptions($options);

        return $transport;
    }

    /**
     * Whether an address can be sent to. Plain addresses are checked with PHP's
     * own validator. One with non-ASCII characters (an accented name or domain)
     * must be valid under RFC 6531 and have a dotted domain. "a@b" is refused,
     * as PHPMailer refused it: it is almost always a typing mistake.
     */
    public static function isValidAddress(string $address): bool
    {
        if (preg_match('/[\x80-\xFF]/', $address) !== 1) {
            return filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
        }

        try {
            new Address($address);
        } catch (Throwable) {
            return false;
        }
        $domain = substr($address, (int) strrpos($address, '@') + 1);

        return str_contains($domain, '.');
    }
}
