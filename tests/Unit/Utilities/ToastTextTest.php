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

    /** tests/Smoke/controls.cjs opens toasts in a browser. This check runs with every change. */
    public function testTheToastIsBuiltWithoutMarkup(): void
    {
        $toast = self::source('public/assets/js/toasts.js');
        $this->assertStringContainsString("add(header, 'span', 'toast-title', String(title", $toast);
        $this->assertStringContainsString('body.textContent = ', $toast);
        $this->assertDoesNotMatchRegularExpression(
            '/innerHTML|outerHTML|insertAdjacentHTML|\.html\(|\$\(|document\.write|createContextualFragment/',
            $toast
        );
    }

    public function testDefaultTitlesAreTranslated(): void
    {
        $settings = self::source('public/assets/js/settings.js.php');
        $titles = ['success' => 'Success', 'error' => 'Error', 'warning' => 'Warning', 'info' => 'Info'];
        foreach ($titles as $kind => $title) {
            $this->assertStringContainsString("'$kind' => _translate('$title')", $settings);
        }
        $this->assertStringContainsString('toast.defaultTitles = ', self::source('public/assets/js/main.js'));
        // main.js sets the titles, so toasts.js loads first.
        $this->assertMatchesRegularExpression(
            '#/assets/js/toasts\.js.*/assets/js/main\.js\'#s',
            self::source('public/assets/js/main.js.php')
        );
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
