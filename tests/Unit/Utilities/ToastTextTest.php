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

    /**
     * The HTML template interpolates only the toast type, its generated id and its
     * icon. A title or message pasted back in (${i}, ${s}) would be read as markup.
     */
    public function testTheToastTemplateInterpolatesOnlyTypeIdAndIcon(): void
    {
        $toast = self::source('public/assets/js/toastify.js');
        $start = strpos($toast, '<div class="toast ');
        $this->assertNotFalse($start);
        $end = strpos($toast, '`', $start);
        $this->assertNotFalse($end);
        preg_match_all('/\$\{([^}]*)\}/', substr($toast, $start, $end - $start), $m);
        $toastJs = substr($toast, 0, $start);
        // The names are minified: read which variable holds the type, id and icon.
        $this->assertSame(1, preg_match('/show\((\w)="info",(\w)="",(\w)="",\w=4e3\)/', $toastJs, $args));
        [, $type, $title, $message] = $args;
        $this->assertSame(1, preg_match('/let (\w)="toast-"/', $toastJs, $id));
        $this->assertSame(1, preg_match('/,(\w)=this\.icons\[/', $toastJs, $icon));
        $this->assertSame(1, preg_match('/,(\w)=' . $title . '\|\|this\.defaultTitles/', $toastJs, $shownTitle));

        $allowed = [$type, $id[1], $icon[1]];
        foreach ($m[1] as $expr) {
            $this->assertContains(trim($expr), $allowed, "The toast template interpolates \${{$expr}}.");
        }
        $this->assertNotContains($message, $m[1]);
        $this->assertNotContains($shownTitle[1], $m[1]);
    }

    public function testDefaultTitlesAreTranslated(): void
    {
        $main = self::source('public/assets/js/main.js.php');
        $titles = ['success' => 'Success', 'error' => 'Error', 'warning' => 'Warning', 'info' => 'Info'];
        foreach ($titles as $kind => $key) {
            $this->assertStringContainsString("$kind: \"<?= _jsTranslate('$key'); ?>\"", $main);
        }
        $this->assertLessThan(
            strpos($main, 'toast.defaultTitles'),
            strpos($main, '/assets/js/toastify.js'),
            'Set the titles after toastify.js creates the toast.'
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
