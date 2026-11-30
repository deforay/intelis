<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\ResultEmailService;
use App\Services\TestResultsService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Result emails end to end: Email Results queues an email
 * (TestResultsService::queueResultEmail()), and bin/send-email.php sends it
 * (ResultEmailService::sendQueued()) through a real SMTP server, Mailpit.
 *
 * Needs the test database and a Mailpit server. INTELIS_TEST_MAILPIT_SMTP
 * (default localhost:1025) and INTELIS_TEST_MAILPIT_API (default
 * http://localhost:8025) point at it. Skipped when either is missing. The test
 * leaves the mailbox's other messages alone: each run finds its own by a token
 * in the subject.
 */
final class ResultEmailSendTest extends TestCase
{
    private const DATABASE = 'intelis_result_email_send_test';

    private string $token;
    private string $pdf;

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

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'r_sample_status',
            'batch_details', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
            'r_vl_art_regimen', 'r_funding_sources', 'r_implementation_partners', 'form_vl', 'form_cd4',
            'temp_mail', 'other_config', 's_vlsm_instance', 'activity_log',
        ]);
        LegacyAppHarness::addMigrationColumns('5.9.1', ['activity_log']);
        LegacyAppHarness::addMigrationColumns('5.9.2', ['temp_mail']);
        $db->insert('other_config', ['type' => 'result', 'name' => 'rs_email', 'value' => 'lab@example.org']);
        foreach ([4 => 'Rejected', 6 => 'Received at lab', 7 => 'Accepted'] as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name]);
        }
        foreach ([1 => 7, 2 => 4, 3 => 6] as $id => $status) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "vl$id", 'vlsm_instance_id' => 'test', 'sample_code' => "VL$id",
                'facility_id' => 1, 'result_status' => $status, 'is_result_mail_sent' => 'no',
            ]);
        }
        $db->insert('form_cd4', [
            'cd4_id' => 1, 'unique_id' => 'cd4-1', 'vlsm_instance_id' => 'test', 'sample_code' => 'CD41',
            'facility_id' => 1, 'result_status' => 7, 'is_result_mail_sent' => 'no',
        ]);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession(['userId' => 'u1', 'userName' => 'Lab User']);

        $this->token = bin2hex(random_bytes(6));
        $this->pdf = TEMP_PATH . DIRECTORY_SEPARATOR . "results-{$this->token}.pdf";
        file_put_contents($this->pdf, "%PDF-1.4\n% test {$this->token}\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->pdf) && is_file($this->pdf)) {
            unlink($this->pdf);
        }
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    private function sender(): ResultEmailService
    {
        [$host, $port] = self::smtp();
        return new ResultEmailService(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class), [
            'host' => $host, 'port' => $port, 'encryption' => '', 'username' => '', 'password' => '',
        ]);
    }

    /** @param array<string, mixed> $post */
    private function queue(string $testType, string $samples, array $post = []): bool
    {
        return ContainerRegistry::get(TestResultsService::class)->queueResultEmail($testType, $post + [
            'toEmail' => 'clinic@example.org', 'reportEmail' => 'district@example.org',
            'subject' => "Results {$this->token}", 'message' => "Two results.\nA & B <b>bold</b>",
            'pdfFile1' => _downloadToken($this->pdf), 'sample' => $samples,
        ]);
    }

    /** @return list<array<string, mixed>> this run's messages in Mailpit, newest first */
    private function delivered(): array
    {
        $found = json_decode((string) file_get_contents(
            self::api() . '/api/v1/search?query=' . rawurlencode("subject:{$this->token}")
        ), true);
        return $found['messages'] ?? [];
    }

    /** @return array<string, mixed> */
    private function message(string $id): array
    {
        return json_decode((string) file_get_contents(self::api() . "/api/v1/message/$id"), true);
    }

    private function mailStatus(int $id): string
    {
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT status FROM temp_mail WHERE id = ?', [$id]);
        return (string) $row['status'];
    }

    public function testAQueuedEmailIsSentWithItsPdfAndMarksItsSamples(): void
    {
        self::assertTrue($this->queue('vl', '1,2'));
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM temp_mail');
        self::assertSame('u1', $row['queued_by']);
        self::assertSame('1,2', $row['samples']);

        $summary = $this->sender()->sendQueued();

        self::assertSame(['sent' => 1, 'held' => 0, 'failed' => 0, 'deferred' => 0], $summary);
        $messages = $this->delivered();
        self::assertCount(1, $messages);
        $message = $this->message($messages[0]['ID']);
        self::assertSame('lab@example.org', $message['From']['Address']);
        self::assertSame(['clinic@example.org'], array_column($message['To'], 'Address'));
        self::assertSame(['district@example.org'], array_column($message['Cc'], 'Address'));
        self::assertSame(["results-{$this->token}.pdf"], array_column($message['Attachments'], 'FileName'));
        self::assertStringContainsString('A &amp; B &lt;b&gt;bold&lt;/b&gt;', $message['HTML'], 'the message is text');
        self::assertSame(ResultEmailService::COMPLETED, $this->mailStatus((int) $row['id']));
        $sent = LegacyAppHarness::db()->rawQuery(
            'SELECT vl_sample_id, is_result_mail_sent, result_mail_datetime FROM form_vl ORDER BY vl_sample_id'
        );
        self::assertSame(['yes', 'yes', 'no'], array_column($sent, 'is_result_mail_sent'));
        self::assertNotNull($sent[0]['result_mail_datetime']);
    }

    /**
     * The Email Results page stores the subject sanitized, & as &amp;. The
     * subject is a plain-text header, so it goes out as the user typed it.
     */
    public function testTheSubjectGoesOutAsTyped(): void
    {
        $typed = "Results & reports <LDL {$this->token}";
        self::assertTrue($this->queue('vl', '1', ['subject' => _sanitizeInput($typed)]));

        $this->sender()->sendQueued();

        $messages = $this->delivered();
        self::assertCount(1, $messages);
        self::assertSame($typed, $messages[0]['Subject']);
    }

    public function testACd4EmailMarksItsSample(): void
    {
        self::assertTrue($this->queue('cd4', '1'));

        self::assertSame(1, $this->sender()->sendQueued()['sent']);

        $row = LegacyAppHarness::db()->rawQueryOne('SELECT result_mail_datetime FROM form_cd4 WHERE cd4_id = 1');
        self::assertNotNull($row['result_mail_datetime']);
    }

    public function testAnEmailQueuedBeforeSendersWereRecordedIsHeldUntilReleased(): void
    {
        LegacyAppHarness::db()->insert('temp_mail', [
            'test_type' => 'vl', 'samples' => '1', 'to_mail' => 'clinic@example.org',
            'subject' => "Old {$this->token}", 'attachment' => base64_encode($this->pdf), 'status' => 'pending',
        ]);
        $id = (int) LegacyAppHarness::db()->getInsertId();

        self::assertSame(1, $this->sender()->sendQueued()['held']);
        self::assertSame(ResultEmailService::HELD, $this->mailStatus($id));
        self::assertSame([], $this->delivered(), 'nothing is sent');
        self::assertSame(0, $this->sender()->sendQueued()['sent'], 'a held email stays held');

        self::assertSame(1, $this->sender()->sendQueued(releaseHeld: true)['sent']);
        self::assertSame(ResultEmailService::COMPLETED, $this->mailStatus($id));
        self::assertCount(1, $this->delivered());
    }

    public function testAnEmailWhoseSampleIsNoLongerApprovedFailsUnsent(): void
    {
        self::assertTrue($this->queue('vl', '1'));
        LegacyAppHarness::db()->rawQuery('UPDATE form_vl SET result_status = 6 WHERE vl_sample_id = 1');

        self::assertSame(1, $this->sender()->sendQueued()['failed']);
        self::assertSame([], $this->delivered());
    }

    public function testAnEmailWithABadSampleListFailsUnsent(): void
    {
        LegacyAppHarness::db()->insert('temp_mail', [
            'test_type' => 'vl', 'samples' => '1,3e0', 'to_mail' => 'clinic@example.org', 'queued_by' => 'u1',
            'subject' => "Bad {$this->token}", 'attachment' => base64_encode($this->pdf), 'status' => 'pending',
        ]);

        self::assertSame(1, $this->sender()->sendQueued()['failed']);
        self::assertSame([], $this->delivered());
    }

    public function testAnAccentedAddressIsSent(): void
    {
        self::assertTrue($this->queue('vl', '1', ['toEmail' => 'équipe@example.org', 'reportEmail' => '']));

        self::assertSame(1, $this->sender()->sendQueued()['sent']);
        $message = $this->message($this->delivered()[0]['ID']);
        self::assertSame(['équipe@example.org'], array_column($message['To'], 'Address'));
    }

    public function testAnEmailWithAMistypedAddressFailsUnsent(): void
    {
        self::assertTrue($this->queue('vl', '1', ['toEmail' => 'clinic@example.org,second-clinic@']));
        self::assertTrue($this->queue('vl', '2', ['reportEmail' => 'district@example']));

        self::assertSame(2, $this->sender()->sendQueued()['failed'], 'no clinic is left out of a sent email');
        self::assertSame([], $this->delivered());
    }

    public function testAnEmailTheServerCannotTakeStaysPendingAndTheRestGoOut(): void
    {
        self::assertTrue($this->queue('vl', '1'));
        self::assertTrue($this->queue('vl', '2'));
        $down = new ResultEmailService(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class), [
            'host' => '127.0.0.1', 'port' => 1, 'encryption' => '', 'username' => '', 'password' => '',
        ]);

        self::assertSame(2, $down->sendQueued()['deferred']);
        self::assertSame(['pending', 'pending'], array_column(
            LegacyAppHarness::db()->rawQuery('SELECT status FROM temp_mail ORDER BY id'),
            'status'
        ));

        self::assertSame(2, $this->sender()->sendQueued()['sent'], 'the next run sends both');
    }

    public function testNothingIsQueuedWithoutASignedInUser(): void
    {
        LegacyAppHarness::withSession(['userId' => null]);

        self::assertFalse($this->queue('vl', '1'));
        self::assertNull(LegacyAppHarness::db()->rawQueryOne('SELECT id FROM temp_mail'));
    }
}
