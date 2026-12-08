<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * A toast shows its title and message as text.
 *
 * The toast was an HTML template with the message pasted in, and the sync
 * status and imported results pages had their own pop-ups built the same way.
 * Each showed a server's error message (res.error) as markup, so an error that
 * repeated what was sent could run script. The toast now sets title and message
 * as text; a caller that needs markup passes DOM nodes it built.
 */
final class ToastTextTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function testTheToastTemplateHasNoTitleOrMessageInIt(): void
    {
        $toast = self::source('public/assets/js/toastify.js');
        $this->assertStringContainsString('<div class="toast-body"></div>', $toast);
        $this->assertStringContainsString('<span class="toast-title-text"></span>', $toast);
        $this->assertStringContainsString('.textContent=String(i)', $toast);
        $this->assertStringContainsString('b.textContent=', $toast);
    }

    /** @return iterable<string, array{string, string}> */
    public static function pagePopups(): iterable
    {
        yield 'sync status' => ['app/admin/monitoring/sync-status.php', 'function showNotification('];
        yield 'imported results' => ['app/import-result/imported-results.php', 'function showTemporaryMessage('];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pagePopups')]
    public function testPagePopupsGoThroughTheToast(string $path, string $function): void
    {
        $source = self::source($path);
        $start = strpos($source, $function);
        $this->assertNotFalse($start);
        $body = substr($source, $start, 400);
        $this->assertStringContainsString('toast[', $body);
        $this->assertStringNotContainsString('alert-dismissible', $body);
    }
}
