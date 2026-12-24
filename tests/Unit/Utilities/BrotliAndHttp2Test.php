<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * enable_brotli_and_http2 in scripts/shared-functions.sh, run through bash with
 * stand-ins for Apache's commands.
 */
final class BrotliAndHttp2Test extends TestCase
{
    /** Stand-ins: $ON lists the modules that are on, $BAD the ones Apache refuses. */
    private const string APACHE = <<<'BASH'
        ON="${ON:-}" BAD="${BAD:-}" OFF_BY_ADMIN="${OFF_BY_ADMIN:-}" TRIED=
        print() { :; }
        log_action() { :; }
        a2query() {
            if [ "$1" = -M ]; then echo "$MPM"; return 0; fi
            [[ " $ON " == *" $2 "* ]] && return 0
            [[ " $OFF_BY_ADMIN " == *" $2 "* ]] && echo "No module matches $2 (disabled by site administrator)"
            return 1
        }
        a2enmod() { ON="$ON $2"; TRIED="$TRIED $2"; }
        a2dismod() { ON="${ON/ $3/}"; }
        apache2ctl() { local m; for m in $BAD; do [[ " $ON " == *" $m "* ]] && return 1; done; return 0; }
        BASH;

    /** @return iterable<string, array{0: array<string, string>, 1: string, 2?: string}> the modules on, and those tried */
    public static function servers(): iterable
    {
        yield 'PHP-FPM' => [['MPM' => 'event'], 'brotli http2'];
        yield 'the worker MPM' => [['MPM' => 'worker'], 'brotli http2'];
        yield 'mod_php has no HTTP/2' => [['MPM' => 'prefork'], 'brotli'];
        yield 'on already' => [['MPM' => 'event', 'ON' => 'brotli http2'], 'brotli http2', ''];
        yield 'turned off by an administrator' => [['MPM' => 'event', 'OFF_BY_ADMIN' => 'http2'], 'brotli'];
        yield 'HTTP/2 fails the test' => [['MPM' => 'event', 'BAD' => 'http2'], 'brotli', 'brotli http2'];
        yield 'Brotli fails the test' => [['MPM' => 'event', 'BAD' => 'brotli'], 'http2', 'brotli http2'];
        yield 'Apache was broken before' => [['MPM' => 'event', 'ON' => 'ssl', 'BAD' => 'ssl'], 'ssl', ''];
    }

    /** @param array<string, string> $server */
    #[DataProvider('servers')]
    public function testEachServerGetsWhatItCanUse(array $server, string $on, ?string $tried = null): void
    {
        $script = 'set -euo pipefail; ' . "\n" . self::APACHE . "\n"
            . 'eval "$(awk \'/^enable_brotli_and_http2\(\)/,/^}/\' "$1")"' . "\n"
            . 'enable_brotli_and_http2; echo $ON; echo $TRIED';
        $process = proc_open(
            ['bash', '-c', $script, 'test', ROOT_PATH . '/scripts/shared-functions.sh'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $server + ['PATH' => (string) getenv('PATH')]
        );
        self::assertIsResource($process);
        $output = explode("\n", (string) stream_get_contents($pipes[1]));
        $errors = (string) stream_get_contents($pipes[2]);

        self::assertSame(0, proc_close($process), $errors);
        self::assertSame([$on, $tried ?? $on], array_slice($output, 0, 2), $errors);
    }

    public function testSetupAndUpgradeCallItBeforeApacheReadsItsConfiguration(): void
    {
        $next = ['setup' => 'restart_service apache || {', 'upgrade' => 'if apache2ctl -t; then'];
        foreach ($next as $script => $line) {
            $code = (string) file_get_contents(ROOT_PATH . "/scripts/$script.sh");
            self::assertMatchesRegularExpression(
                '/^configure_apache_compression\n(?:\s*#.*\n|\n)*'
                . 'enable_brotli_and_http2\n(?:\s*#.*\n|\n)*' . preg_quote($line, '/') . '/m',
                $code,
                $script
            );
        }
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function requests(): iterable
    {
        $browser = 'gzip, deflate, br, zstd';
        yield 'a script' => ['/assets/js/dates.min.js', $browser, true];
        yield 'a stylesheet' => ['/assets/css/style.min.css', $browser, true];
        yield 'Brotli alone' => ['/a.css', 'br', true];
        yield 'Brotli with a weight' => ['/a.css', 'gzip;q=0.5, br;q=0.8', true];
        yield 'Brotli with the full weight' => ['/a.css', 'br;q=1.0, gzip', true];
        yield 'a page' => ['/dashboard/index.php', $browser, false];
        yield 'JSON' => ['/api/v1.1/list.json', $browser, false];
        yield 'gzip only' => ['/a.css', 'gzip, deflate', false];
        yield 'Brotli refused' => ['/a.css', 'gzip, br;q=0, identity;q=0', false];
        yield 'Brotli refused with decimals' => ['/a.css', 'gzip, br;q=0.000', false];
        yield 'another name with br in it' => ['/a.css', 'gzip, x-br', false];
        yield 'no compression' => ['/a.css', '', false];
    }

    /**
     * Apache runs gzip first, and Brotli leaves a compressed file alone, so a request
     * that gets Brotli must skip gzip, and no other may.
     */
    #[DataProvider('requests')]
    public function testOnlyABrotliBrowserSkipsGzip(string $path, string $accepts, bool $skips): void
    {
        $rules = (string) file_get_contents(ROOT_PATH . '/public/.htaccess');
        self::assertMatchesRegularExpression(
            '~\n<IfModule mod_filter\.c>\n  <IfModule mod_deflate\.c>\n(?:    #.*\n)*    AddOutputFilterByType DEFLATE '
                . 'application/json text/plain text/html text/css text/javascript application/javascript\n~',
            $rules,
            'gzip for everyone else'
        );
        // The filter must be there too, or such a file goes out with no compression. Without
        // the guards, a server with one of these modules off answers 500 to everything.
        $rule = '~\n<IfModule mod_filter\.c>\n(?: .*\n|\n)*  <IfModule mod_brotli\.c>\n'
            . '    AddOutputFilterByType BROTLI_COMPRESS text/css text/javascript application/javascript\n'
            . '(?:    #.*\n)*    <IfModule mod_setenvif\.c>\n'
            . '      SetEnvIfExpr "%\{REQUEST_URI\} =\~ m(#.+?#)'
            . ' && %\{HTTP:Accept-Encoding\} =\~ m(#.+?#)" no-gzip=1\n    </IfModule>\n  </IfModule>\n</IfModule>~';
        self::assertSame(1, preg_match($rule, $rules, $patterns));

        self::assertSame($skips, preg_match($patterns[1], $path) === 1 && preg_match($patterns[2], $accepts) === 1);
    }
}
