<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\DownloadTokenUtility;
use App\Utilities\MailAttachmentUtility;
use PHPUnit\Framework\TestCase;

final class MailAttachmentUtilityTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $_SESSION['userId'] = '42';
        $this->file = TEMP_PATH . DIRECTORY_SEPARATOR . 'intelis-result-attachment-test.pdf';
        file_put_contents($this->file, '%PDF-1.4 test');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        $_SESSION = [];
    }

    public function testADownloadGrantResolvesToItsFile(): void
    {
        $token = DownloadTokenUtility::sign($this->file);
        $this->assertSame(realpath($this->file), MailAttachmentUtility::resolve($token));
    }

    public function testAGrantMadeForAnotherUserIsRefused(): void
    {
        $_SESSION['userId'] = '7';
        $token = DownloadTokenUtility::sign($this->file);
        $_SESSION['userId'] = '42';

        $this->assertNull(MailAttachmentUtility::resolve($token));
        $this->assertNull(MailAttachmentUtility::queueValue($token));
    }

    /**
     * A posted value is a grant or nothing. A path or a file name names any file in
     * the folders, such as another lab's result PDF, export or imported result file,
     * and the form then mails it to the address it names.
     */
    public function testAPostedPathOrFileNameIsNotAGrant(): void
    {
        // The app defines UPLOAD_PATH in its bootstrap. The test bootstrap does not, and
        // a temporary folder keeps every later test in this process out of the real one.
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intelis-uploads-' . getmypid());
        }
        if (!is_dir(UPLOAD_PATH)) {
            mkdir(UPLOAD_PATH, 0777, true);
        }
        $upload = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'intelis-mail-attachment-test.csv';
        self::assertNotFalse(file_put_contents($upload, 'patient,result'));
        try {
            $this->assertNull(MailAttachmentUtility::queueValue(base64_encode($upload)));
            $this->assertNull(MailAttachmentUtility::queueValue(base64_encode($this->file)));
            $this->assertNull(MailAttachmentUtility::queueValue(basename($this->file)));
            $this->assertNull(MailAttachmentUtility::resolve(base64_encode($upload)));
            $this->assertNull(MailAttachmentUtility::resolve(basename($this->file)));
        } finally {
            @unlink($upload);
        }
    }

    public function testAQueuedPathResolvesToItsFile(): void
    {
        $queued = MailAttachmentUtility::queueValue(DownloadTokenUtility::sign($this->file));
        $_SESSION = [];

        // The mail sender runs with no session: the queued value is read as stored.
        $this->assertSame(realpath($this->file), MailAttachmentUtility::resolveQueued($queued));
    }

    public function testAQueuedPathOutsideTheAllowedFoldersIsRefused(): void
    {
        $this->assertNull(MailAttachmentUtility::resolveQueued(base64_encode(ROOT_PATH . '/composer.json')));
        $this->assertNull(MailAttachmentUtility::resolveQueued(base64_encode(TEMP_PATH . '/../../composer.json')));
        $this->assertNull(MailAttachmentUtility::resolveQueued(base64_encode('/etc/passwd')));
    }

    public function testMissingAndEmptyValuesAttachNothing(): void
    {
        $this->assertNull(MailAttachmentUtility::resolve(null));
        $this->assertNull(MailAttachmentUtility::resolve(''));
        $this->assertNull(MailAttachmentUtility::resolve('no-such-file.pdf'));
        $this->assertNull(MailAttachmentUtility::queueValue('no-such-file.pdf'));
    }

    public function testTheQueueValueIsTheBase64PathTheMailSenderReads(): void
    {
        $queued = MailAttachmentUtility::queueValue(DownloadTokenUtility::sign($this->file));
        $this->assertSame(realpath($this->file), base64_decode((string) $queued));
    }
}
