<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use PHPMailer\PHPMailer\PHPMailer;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\MailAttachmentUtility;
use App\Utilities\OutputEscapeUtility;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * Sends the result emails that Email Results queued in temp_mail
 * (bin/send-email.php).
 *
 * A row is sent only when it records who queued it (queued_by). Email Results
 * checks the samples against that user's facilities and lab before it queues a
 * row. A row queued before that check existed has no queued_by. It is marked
 * held, not sent, until site staff check its recipients and release it.
 *
 * Before sending, each row is checked again: a known test, a sample list of
 * whole ids, every sample still approved or rejected, and an attachment inside
 * the allowed folders. A row that fails is marked failed. A row the mail server
 * refuses stays pending for the next run, and the other rows still go out.
 */
final class ResultEmailService
{
    public const string PENDING = 'pending';
    public const string HELD = 'held';
    public const string FAILED = 'failed';
    public const string COMPLETED = 'completed';

    /**
     * @param array<string, mixed>|null $smtp the mail server: host, port,
     *        encryption ('ssl', 'tls' or ''), username, password. Null reads
     *        the adminEmail* settings from the config file.
     */
    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
        private readonly ?array $smtp = null,
    ) {
    }

    /**
     * Send the queued result emails.
     *
     * @param bool $releaseHeld also send the held rows, after staff have
     *                          checked their recipients
     * @return array{sent: int, held: int, failed: int, deferred: int}
     */
    public function sendQueued(bool $releaseHeld = false): array
    {
        $summary = ['sent' => 0, 'held' => 0, 'failed' => 0, 'deferred' => 0];

        $this->db->whereIn('status', $releaseHeld ? [self::PENDING, self::HELD] : [self::PENDING]);
        $this->db->orderBy('id', 'ASC');
        $rows = $this->db->get('temp_mail') ?: [];
        if ($rows === []) {
            return $summary;
        }

        $from = $this->senderAddress();
        $reference = $this->reference();

        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if (!$releaseHeld && trim((string) ($row['queued_by'] ?? '')) === '') {
                LoggerUtility::logWarning("Result email $id held: it was queued before senders were recorded");
                $this->setStatus($id, self::HELD);
                $summary['held']++;
                continue;
            }

            $testType = TestsService::getTestTypes()[(string) ($row['test_type'] ?? '')] ?? null;
            $sampleIds = TestResultsService::sampleIds($row['samples'] ?? '');
            $attachment = MailAttachmentUtility::resolveQueued($row['attachment'] ?? null);
            $to = $this->recipients((string) ($row['to_mail'] ?? ''));
            $cc = $this->recipients((string) ($row['report_email'] ?? ''));
            $reason = match (true) {
                $testType === null => 'its test type is not known',
                $sampleIds === [] => 'its sample list is not valid',
                !$this->allReleasable($testType, $sampleIds) => 'not every sample is approved or rejected',
                $attachment === null => 'its attachment is missing or outside the allowed folders',
                $to === null, $cc === null => 'an address is not valid',
                $to === [] => 'it has no recipient',
                default => null,
            };
            if ($reason !== null) {
                LoggerUtility::logError("Result email $id not sent: $reason");
                $this->setStatus($id, self::FAILED);
                $summary['failed']++;
                continue;
            }

            try {
                $mail = $this->mailer();
                $mail->setFrom($from);
                // Stored sanitized (& as &amp;). A subject is plain text, so send it as typed.
                $mail->Subject = trim((string) OutputEscapeUtility::plainText($row['subject'] ?? ''));
                foreach ($to as $address) {
                    $mail->addAddress($address);
                }
                foreach ($cc as $address) {
                    $mail->addCC($address);
                }
                $mail->addAttachment($attachment);
                $message = trim((string) ($row['text_message'] ?? ''));
                $mail->msgHTML(
                    htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '<br><br>'
                        // Email Results stores the message sanitized, & as &amp;.
                        . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8', false))
                );
                $mail->send();
            } catch (Throwable $e) {
                // The mail server may be down or refuse this one message. Try it
                // again on the next run, and go on with the others.
                LoggerUtility::logError("Result email $id not sent, kept for the next run: " . $e->getMessage());
                $summary['deferred']++;
                continue;
            }

            $this->db->whereIn($testType['primaryKey'], $sampleIds);
            $this->db->update($testType['tableName'], [
                'is_result_mail_sent' => 'yes',
                'result_mail_datetime' => DateUtility::getCurrentDateTime(),
            ]);
            $this->general->activityLog(
                'email-results',
                'Sent a test results email to ' . $row['to_mail'],
                $row['test_type'] . '-results'
            );
            $this->setStatus($id, self::COMPLETED);
            $summary['sent']++;
        }

        return $summary;
    }

    /** @param list<int> $sampleIds */
    private function allReleasable(array $testType, array $sampleIds): bool
    {
        $this->db->whereIn($testType['primaryKey'], $sampleIds);
        $this->db->whereIn('result_status', [ACCEPTED, REJECTED]);
        return (int) $this->db->getValue($testType['tableName'], 'COUNT(*)') === count($sampleIds);
    }

    /**
     * The addresses in a comma-separated list, or null when one is not valid.
     * An email is sent to every address it names or to none, so a mistyped
     * address is not left out of an email marked as sent.
     *
     * @return list<string>|null
     */
    private function recipients(string $list): ?array
    {
        $addresses = [];
        foreach (explode(',', $list) as $address) {
            $address = trim($address);
            if ($address === '') {
                continue;
            }
            // An address with non-ASCII characters is checked as an
            // internationalised one, as PHPMailer does when it adds one. The
            // pattern is always named: adding such an address switches
            // PHPMailer's default for the rest of the run.
            $pattern = preg_match('/[\x80-\xFF]/', $address) === 1 ? 'eai' : 'php';
            if (!PHPMailer::validateAddress($address, $pattern)) {
                return null;
            }
            $addresses[] = $address;
        }
        return $addresses;
    }

    private function setStatus(int $id, string $status): void
    {
        $this->db->whereEq('id', $id);
        $this->db->update('temp_mail', ['status' => $status]);
    }

    private function mailer(): PHPMailer
    {
        $smtp = $this->smtp ?? [
            'host' => SYSTEM_CONFIG['adminEmailHost'] ?? 'smtp.gmail.com',
            'port' => SYSTEM_CONFIG['adminEmailPort'] ?? 465,
            'encryption' => SYSTEM_CONFIG['adminEmailEncryption'] ?? 'ssl',
            'username' => SYSTEM_CONFIG['adminEmailUserName'] ?? '',
            'password' => SYSTEM_CONFIG['adminEmailPassword'] ?? '',
        ];

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->SMTPDebug = 0;
        $mail->Host = (string) $smtp['host'];
        $mail->Port = (int) $smtp['port'];
        // PHPMailer waits 300 seconds by default. A mail server that stops
        // answering would hold the run that long for every email.
        $mail->Timeout = (int) ($smtp['timeout'] ?? 30);
        $mail->SMTPSecure = match ((string) ($smtp['encryption'] ?? '')) {
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            default => '',
        };
        $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
        $mail->SMTPAuth = (string) ($smtp['username'] ?? '') !== '';
        $mail->Username = (string) ($smtp['username'] ?? '');
        $mail->Password = (string) ($smtp['password'] ?? '');
        // As before: lab mail servers often use self-signed certificates.
        $mail->SMTPOptions = [
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
        ];
        return $mail;
    }

    private function senderAddress(): string
    {
        $from = $this->db->rawQueryOne("SELECT `value` FROM other_config WHERE type = 'result' AND name = 'rs_email'");
        return trim((string) ($from['value'] ?? ''));
    }

    /** The reference line at the top of each email: Ref : vlsm/results/<year>/<month>[/<code>]/<nn>. */
    private function reference(): string
    {
        $sentThisMonth = $this->db->rawQueryOne(
            'SELECT COUNT(*) AS n FROM form_vl WHERE MONTH(result_mail_datetime) = MONTH(CURRENT_DATE())'
        );
        $instance = $this->db->rawQueryOne('SELECT instance_facility_code FROM s_vlsm_instance LIMIT 1');
        $code = trim((string) ($instance['instance_facility_code'] ?? ''));

        return 'Ref : vlsm/results/' . date('Y') . '/' . strtolower(date('M'))
            . ($code !== '' ? "/$code" : '') . '/' . sprintf('%02d', (int) ($sentThisMonth['n'] ?? 0) + 1);
    }
}
