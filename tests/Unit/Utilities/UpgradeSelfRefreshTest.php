<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * refresh_installed_intelis_update in scripts/upgrade.sh, run through bash.
 *
 * The installed intelis-update was a one-time copy. Nothing refreshed it when
 * it ran directly or from intelis-runner, so servers kept copies months old.
 * Each case runs under set -eE and an ERR trap, as the upgrade does, so a step
 * that fails without a guard fails the test.
 */
final class UpgradeSelfRefreshTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/self-refresh-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        @chmod($this->dir, 0700);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testADifferentCopyReplacesTheInstalledOneWithMode755(): void
    {
        $src = $this->file('new', self::copy('new'));
        $dest = $this->file('intelis-update', self::copy('old'), 0644);

        $out = $this->refresh($src, $dest);

        $this->assertSame(self::copy('new'), file_get_contents($dest));
        $this->assertSame('755', substr(sprintf('%o', fileperms($dest)), -3));
        $this->assertStringContainsString('It is used from the next run', $out);
        $this->assertSame([], glob($dest . '.new.*'), 'no temporary file is left');
    }

    public function testAnIdenticalCopyLeavesTheInstalledOneUntouched(): void
    {
        $src = $this->file('new', self::copy('same'));
        $dest = $this->file('intelis-update', self::copy('same'));
        touch($dest, 1_000_000_000);
        clearstatcache();

        $out = $this->refresh($src, $dest);

        clearstatcache();
        $this->assertSame(1_000_000_000, filemtime($dest));
        $this->assertSame('', $out);
    }

    public function testACopyThatDoesNotParseIsRefused(): void
    {
        $src = $this->file('new', "#!/bin/bash\n" . self::function() . "if then fi\n# intelis-update ends here\n");
        $dest = $this->file('intelis-update', self::copy('old'));

        $out = $this->refresh($src, $dest);

        $this->assertSame(self::copy('old'), file_get_contents($dest));
        $this->assertStringContainsString('not a working script', $out);
    }

    /** An error page or a cut-off download parses, but is not upgrade.sh. */
    public function testACopyWithoutTheRefreshIsRefused(): void
    {
        $src = $this->file('new', "#!/bin/bash\necho 'Not Found'\n# intelis-update ends here\n");
        $dest = $this->file('intelis-update', self::copy('old'));

        $this->refresh($src, $dest);

        $this->assertSame(self::copy('old'), file_get_contents($dest));
    }

    public function testAMissingCommandIsNotCreated(): void
    {
        $src = $this->file('new', self::copy('new'));
        $dest = $this->dir . '/intelis-update';

        $this->refresh($src, $dest);

        $this->assertFileDoesNotExist($dest);
    }

    public function testASymlinkedCommandIsKept(): void
    {
        $src = $this->file('new', self::copy('new'));
        $target = $this->file('admins-own', self::copy('old'));
        $dest = $this->dir . '/intelis-update';
        symlink($target, $dest);

        $this->refresh($src, $dest);

        $this->assertTrue(is_link($dest));
        $this->assertSame(self::copy('old'), file_get_contents($target));
    }

    public function testAFolderThatCannotBeWrittenLeavesTheCommandAndTheUpgradeAlone(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('root writes to a read-only folder.');
        }
        $src = $this->file('new', self::copy('new'));
        $dest = $this->file('intelis-update', self::copy('old'));
        chmod($this->dir, 0555);

        $out = $this->refresh($src, $dest);

        $this->assertSame(self::copy('old'), file_get_contents($dest));
        $this->assertStringContainsString('left as it was', $out);
    }

    /**
     * The upgrade replaces the very file bash is reading. Its remaining lines
     * still run from the old copy. Written over in place, bash went on reading
     * the new file from the old offset.
     */
    public function testAScriptThatReplacesItselfStillRunsItsRemainingLines(): void
    {
        $running = $this->dir . '/intelis-update';
        $tail = 'refresh_installed_intelis_update ' . escapeshellarg($this->dir . '/new') . ' "$0"'
            . "\necho old-copy-finished\n";
        file_put_contents($running, "#!/bin/bash\nset -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\n"
            . self::stubs() . self::function() . $tail);
        // The new copy is longer before the same point, and ends differently
        $this->file('new', "#!/bin/bash\n" . str_repeat("# padding\n", 400) . self::stubs()
            . self::function() . "echo new-copy-ran\n# intelis-update ends here\n");

        exec('bash ' . escapeshellarg($running) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertContains('old-copy-finished', $output);
        $this->assertNotContains('new-copy-ran', $output);
        $this->assertStringContainsString('echo new-copy-ran', (string) file_get_contents($running));
    }

    /**
     * self_refresh_intelis_update, with a download that copies $download, or
     * fails when it is null. Each download leaves a mark in $this->dir.
     */
    private function afterUpgrade(int $updated, ?string $download, string $dest): string
    {
        $stub = $download === null
            ? 'download_intelis_update() { touch ' . escapeshellarg($this->dir . '/downloaded') . '; return 1; }'
            : 'download_intelis_update() { touch ' . escapeshellarg($this->dir . '/downloaded') . '; cp '
                . escapeshellarg($download) . ' "$1"; }';
        $script = "set -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\n" . self::stubs() . $stub . "\n" . self::function()
            . self::function('self_refresh_intelis_update')
            . "self_refresh_intelis_update $updated " . escapeshellarg($dest) . "\necho \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('rc=0', array_pop($output));
        return implode("\n", $output);
    }

    private function refresh(string $src, string $dest): string
    {
        $script = "set -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\n" . self::stubs() . self::function()
            . 'refresh_installed_intelis_update ' . escapeshellarg($src) . ' ' . escapeshellarg($dest)
            . "\necho \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('rc=0', array_pop($output));
        return implode("\n", $output);
    }

    private function file(string $name, string $content, int $mode = 0755): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $content);
        chmod($path, $mode);
        return $path;
    }

    /** A copy of upgrade.sh as the refresh judges one: it parses and has the function. */
    private static function copy(string $marker): string
    {
        return "#!/bin/bash\n" . self::function() . "echo $marker\n# intelis-update ends here\n";
    }

    private static function stubs(): string
    {
        return "print() { shift; echo \"\$*\"; }\nlog_action() { :; }\n";
    }

    private static function function(string $name = 'refresh_installed_intelis_update'): string
    {
        $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
        $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg(self::script()));
        self::assertNotEmpty($function, "scripts/upgrade.sh has no $name.");
        return $function . "\n";
    }

    private static function script(): string
    {
        return dirname(__DIR__, 3) . '/scripts/upgrade.sh';
    }

    public function testAnUpgradeThatUpdatedAnInstanceRefreshesTheCommand(): void
    {
        $download = $this->file('github', self::copy('new'));
        $dest = $this->file('intelis-update', self::copy('old'));

        $this->afterUpgrade(1, $download, $dest);

        $this->assertSame(self::copy('new'), file_get_contents($dest));
    }

    public function testAnUpgradeThatUpdatedNothingDownloadsNothing(): void
    {
        $download = $this->file('github', self::copy('new'));
        $dest = $this->file('intelis-update', self::copy('old'));

        $this->afterUpgrade(0, $download, $dest);

        $this->assertSame(self::copy('old'), file_get_contents($dest));
        $this->assertFileDoesNotExist($this->dir . '/downloaded');
    }

    public function testAFailedDownloadKeepsTheCommandAndTheUpgradeSucceeds(): void
    {
        $dest = $this->file('intelis-update', self::copy('old'));

        $out = $this->afterUpgrade(1, null, $dest);

        $this->assertFileExists($this->dir . '/downloaded');
        $this->assertSame(self::copy('old'), file_get_contents($dest));
        $this->assertStringContainsString('the installed one was kept', $out);
    }

    /** The upgrade itself calls the refresh, with the count of instances updated, after its summary. */
    public function testTheUpgradeRefreshesTheCommandAtItsEnd(): void
    {
        $source = (string) file_get_contents(self::script());

        $call = "\nself_refresh_intelis_update \"\${#updated_instances[@]}\"\n";
        $this->assertSame(1, substr_count($source, $call));
        $this->assertGreaterThan(
            strrpos($source, 'log_action "Upgrade complete.'),
            strpos($source, $call),
            'after the instances are updated'
        );
    }

    /** Cut off after the function, a download still parses and has it. */
    public function testACopyCutShortIsRefused(): void
    {
        $src = $this->file('new', "#!/bin/bash\n" . self::function() . "echo new\n");
        $dest = $this->file('intelis-update', self::copy('old'));

        $out = $this->refresh($src, $dest);

        $this->assertSame(self::copy('old'), file_get_contents($dest));
        $this->assertStringContainsString('not a working script', $out);
    }

    public function testTheScriptEndsWithTheLineTheRefreshLooksFor(): void
    {
        $lines = file(self::script(), FILE_IGNORE_NEW_LINES) ?: [];

        $this->assertSame('# intelis-update ends here', end($lines));
    }

    /**
     * download_intelis_update with only the tools given on PATH. Each fake tool
     * writes its arguments to the file it is asked to download to, which
     * follows -O for wget and -o for curl.
     *
     * @param list<string> $tools
     * @return list<string> the arguments the tool was run with
     */
    private function download(array $tools): array
    {
        $bin = $this->dir . '/bin';
        mkdir($bin);
        foreach ($tools as $tool) {
            file_put_contents("$bin/$tool", <<<'BASH'
                #!/bin/bash
                args=("$@")
                for ((i = 0; i < ${#args[@]}; i++)); do
                    case "${args[i]}" in -O | -o) out="${args[i + 1]}" ;; esac
                done
                printf '%s\n' "${args[@]}" >"$out"
                BASH);
            chmod("$bin/$tool", 0755);
        }
        // Notes its time limit, then runs the tool
        file_put_contents("$bin/timeout", <<<'BASH'
            #!/bin/bash
            printf '%s\n' "$1" >"${0%/*}/../deadline"
            shift
            exec "$@"
            BASH);
        chmod("$bin/timeout", 0755);
        $script = self::function('download_intelis_update')
            . 'download_intelis_update ' . escapeshellarg($this->dir . '/got') . "\necho \"rc=\$?\"\n";
        $bash = escapeshellarg(trim((string) shell_exec('command -v bash')));
        $env = 'INTELIS_SCRIPTS_REF=0123abc PATH=' . escapeshellarg($bin);
        exec("$env $bash -c " . escapeshellarg($script) . ' 2>&1', $output);
        $this->assertSame(['rc=0'], $output);
        return file($this->dir . '/got', FILE_IGNORE_NEW_LINES) ?: [];
    }

    public function testTheDownloadComesFromGitHubOverHttpsWithoutRedirects(): void
    {
        $args = $this->download(['wget', 'curl']);

        $this->assertContains('https://raw.githubusercontent.com/deforay/intelis/0123abc/scripts/upgrade.sh', $args);
        $this->assertContains('--https-only', $args);
        $this->assertContains('--max-redirect=0', $args);
        $this->assertSame("60\n", file_get_contents($this->dir . '/deadline'), 'a limit on the whole download');
    }

    public function testWithoutWgetCurlDownloadsWithTheSameLimits(): void
    {
        $args = $this->download(['curl']);

        $this->assertContains('https://raw.githubusercontent.com/deforay/intelis/0123abc/scripts/upgrade.sh', $args);
        $this->assertContains('=https', $args);
        $this->assertSame('0', $args[array_search('--max-redirs', $args, true) + 1] ?? null);
        $this->assertSame("60\n", file_get_contents($this->dir . '/deadline'), 'a limit on the whole download');
        foreach ($args as $arg) {
            $this->assertDoesNotMatchRegularExpression('/^(-[a-zA-Z]*L|--location)/', $arg, 'follows redirects');
        }
    }
}
