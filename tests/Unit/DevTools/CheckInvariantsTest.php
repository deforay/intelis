<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-invariants.php runs the invariant checks side by side and
 * prints their output in list order.
 */
final class CheckInvariantsTest extends TestCase
{
    private const string SCRIPT = __DIR__ . '/../../../bin/build/check-invariants.php';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/check-invariants-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    /** @param array<string, string> $checks script name => PHP source run by that script */
    private function project(array $checks, array $extraScripts = []): void
    {
        $scripts = $extraScripts;
        foreach ($checks as $name => $source) {
            file_put_contents("$this->root/$name.php", "<?php\n$source\n");
            $scripts[$name] = "@php $name.php";
        }
        file_put_contents("$this->root/composer.json", json_encode(['scripts' => $scripts]));
    }

    /** @return array{int, string, string} exit status, stdout, stderr */
    private function runChecks(string $only, string $phpOptions = ''): array
    {
        $command = escapeshellarg(PHP_BINARY) . " $phpOptions " . escapeshellarg(self::SCRIPT)
            . ' ' . escapeshellarg("--root=$this->root") . ' ' . escapeshellarg("--only=$only");
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        return [proc_close($process), $out, $err];
    }

    public function testOutputFollowsTheListAndAFailureIsNamed(): void
    {
        // "slow" finishes last but is listed first, so its output still comes first.
        $this->project([
            'slow' => 'usleep(300000); echo "S\n";',
            'broken' => 'echo "B\n"; exit(3);',
            'fine' => 'echo "F\n";',
        ]);

        [$status, $out, $err] = $this->runChecks('slow,broken,fine');

        self::assertSame(1, $status);
        self::assertSame("> slow\nS\n> broken\nB\n> fine\nF\n", $out);
        self::assertStringContainsString('1 check(s) failed: broken (exit 3)', $err);
    }

    public function testEveryCheckPassingExitsZero(): void
    {
        $this->project(['one' => 'echo "1\n";', 'two' => 'echo "2\n";']);

        [$status] = $this->runChecks('one,two');

        self::assertSame(0, $status);
    }

    public function testTheChecksRunSideBySide(): void
    {
        $this->project(['a' => 'sleep(1);', 'b' => 'sleep(1);', 'c' => 'sleep(1);']);

        $started = microtime(true);
        [$status] = $this->runChecks('a,b,c');
        $seconds = microtime(true) - $started;

        self::assertSame(0, $status);
        self::assertLessThan(2.0, $seconds, 'three 1-second checks one after another take 3 seconds');
    }

    public function testEachCheckGetsTheRunnersMemoryLimit(): void
    {
        $this->project(['limit' => 'echo ini_get("memory_limit"), "\n";']);

        [, $out] = $this->runChecks('limit', '-d memory_limit=345M');

        self::assertSame("> limit\n345M\n", $out);
    }

    public function testAScriptThatIsNotAPhpScriptIsRefused(): void
    {
        $this->project([], ['shell' => 'bash something.sh']);

        [$status, , $err] = $this->runChecks('shell');

        self::assertSame(1, $status);
        self::assertStringContainsString("'shell' is not a \"@php ...\" script", $err);
    }

    public function testAnUnknownScriptIsRefused(): void
    {
        $this->project(['known' => '']);

        [$status, , $err] = $this->runChecks('known,missing');

        self::assertSame(1, $status);
        self::assertStringContainsString("'missing' is not a \"@php ...\" script", $err);
    }

    public function testEveryListedCheckIsAPhpScriptInComposerJson(): void
    {
        $source = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, preg_match('/const CHECKS = \[(.*?)\];/s', $source, $list));
        preg_match_all("/'([\\w-]+)'/", $list[1], $names);
        $scripts = json_decode((string) file_get_contents(__DIR__ . '/../../../composer.json'), true)['scripts'];

        // The eleven composer used to run one after another, and those added since,
        // each exactly once.
        self::assertSame([
            'check-counts', 'check-sync-ownership', 'check-sql-value-safety', 'check-repository-boundaries',
            'check-request-output-escaping', 'check-query-builder', 'check-sample-links', 'check-asset-links',
            'check-minified-assets',
            'check-page-rethrows', 'check-spreadsheet-cells',
            'check-shell-loaders', 'check-versions', 'check-page-callers',
        ], $names[1]);
        foreach ($names[1] as $name) {
            self::assertStringStartsWith('@php ', $scripts[$name] ?? '', $name);
        }
        self::assertSame('@php bin/build/check-invariants.php', $scripts['check-invariants']);
    }
}
