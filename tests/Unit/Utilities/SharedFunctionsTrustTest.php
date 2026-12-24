<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * Root sources /usr/local/lib/intelis/shared-functions.sh in every operator
 * script, so the loader loads only a copy no other account could have changed.
 * The tests run as an ordinary account: root's user id is swapped for the test
 * account's, which owns what the test makes the way root owns root's copy.
 */
final class SharedFunctionsTrustTest extends TestCase
{
    private string $dir;

    private int $umask = 022;

    protected function setUp(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Run as root, the ids swapped in are root\'s own.');
        }
        $this->umask = umask(022);
        $this->dir = sys_get_temp_dir() . '/shared-fn-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/lib', 0755, true);
        file_put_contents($this->dir . '/lib/shared-functions.sh', "ask_choice() { :; }\n");
        chmod($this->dir . '/lib/shared-functions.sh', 0644);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        if (isset($this->dir) && is_dir($this->dir)) {
            exec('chmod -R u+w ' . escapeshellarg($this->dir) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private static function loaderFunction(string $name): string
    {
        $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
        $upgrade = escapeshellarg(dirname(__DIR__, 3) . '/scripts/upgrade.sh');
        $function = (string) shell_exec('awk ' . $range . ' ' . $upgrade);
        self::assertNotEmpty($function, "the loader block has no $name.");
        return $function . "\n";
    }

    /**
     * intelis_shared_fn_trusted on $file, as root sees it: the test account in
     * root's place, except where $strangerOwns ('file' or 'folder') names the
     * one another account owns.
     */
    private function trusted(string $file, string $strangerOwns = ''): int
    {
        $function = self::loaderFunction('intelis_shared_fn_trusted');
        $me = (string) posix_geteuid();
        $swaps = [
            '[ "${EUID:-$(id -u)}" -eq 0 ] || return 0' => ':',
            'find "$f" -maxdepth 0 \( ! -user 0' => 'find "$f" -maxdepth 0 \( ! -user '
                . ($strangerOwns === 'file' ? '99999' : $me),
            'find "$dir" -maxdepth 0 \( ! -user 0' => 'find "$dir" -maxdepth 0 \( ! -user '
                . ($strangerOwns === 'folder' ? '99999' : $me),
        ];
        foreach ($swaps as $from => $to) {
            $this->assertSame(1, substr_count($function, $from), $from);
            $function = str_replace($from, $to, $function);
        }
        return self::statusOf($function, $file);
    }

    /** The exit status of intelis_shared_fn_trusted, as $function defines it, on $file. */
    private static function statusOf(string $function, string $file): int
    {
        $script = $function . 'intelis_shared_fn_trusted ' . escapeshellarg($file);
        exec('bash -c ' . escapeshellarg($script), $out, $status);
        return $status;
    }

    private function file(): string
    {
        return $this->dir . '/lib/shared-functions.sh';
    }

    private function mode(string $path): string
    {
        clearstatcache();
        return substr(sprintf('%o', fileperms($path)), -4);
    }

    public function testRootsOwnCopyIsLoaded(): void
    {
        $this->assertSame(0, $this->trusted($this->file()));
    }

    public function testAMissingCopyIsNot(): void
    {
        $this->assertSame(1, $this->trusted($this->dir . '/lib/absent.sh'));
    }

    public function testACopyAnotherAccountOwnsIsNot(): void
    {
        $this->assertSame(1, $this->trusted($this->file(), 'file'));
    }

    /** Whoever owns the folder can swap the copy in it for their own. */
    public function testACopyInAFolderAnotherAccountOwnsIsNot(): void
    {
        $this->assertSame(2, $this->trusted($this->file(), 'folder'));
    }

    public function testALinkIsNotEvenToRootsOwnCopy(): void
    {
        symlink($this->file(), $this->dir . '/lib/linked.sh');

        $this->assertSame(1, $this->trusted($this->dir . '/lib/linked.sh'));
    }

    public function testACopyInALinkedFolderIsNot(): void
    {
        symlink($this->dir . '/lib', $this->dir . '/linked-lib');

        $this->assertSame(2, $this->trusted($this->dir . '/linked-lib/shared-functions.sh'));
    }

    public function testACopyAnyAccountCanWriteIsNot(): void
    {
        chmod($this->file(), 0646);

        $this->assertSame(1, $this->trusted($this->file()));
        $this->assertSame('0646', $this->mode($this->file()), 'refused, not repaired');
    }

    /** Refused, not repaired: tightening it now cannot undo what was written while it was open. */
    public function testACopyItsGroupCanWriteIsNot(): void
    {
        chmod($this->file(), 0664);

        $this->assertSame(1, $this->trusted($this->file()));
        $this->assertSame('0664', $this->mode($this->file()), 'the check only looks');
    }

    public function testAFolderAnyAccountCanWriteIsNot(): void
    {
        chmod($this->dir . '/lib', 0777);

        $this->assertSame(2, $this->trusted($this->file()));
    }

    public function testAFolderItsGroupCanWriteIsNot(): void
    {
        chmod($this->dir . '/lib', 0775);

        $this->assertSame(2, $this->trusted($this->file()));
    }

    /** The doctor's check mode loads a fresh copy from /tmp: nobody else can replace a file there. */
    public function testAStickyFolderIsAccepted(): void
    {
        chmod($this->dir . '/lib', 01777);

        $this->assertSame(0, $this->trusted($this->file()));
        $this->assertSame('1777', $this->mode($this->dir . '/lib'), 'a shared folder is not changed');
    }

    /** Run as another account, a script has only that account's rights: nothing is refused. */
    public function testAnyCopyIsLoadedWhenNotRunAsRoot(): void
    {
        chmod($this->file(), 0666);
        $function = self::loaderFunction('intelis_shared_fn_trusted');
        $this->assertSame(0, self::statusOf($function, $this->file()));
    }

    /**
     * intelis_require_trusted_shared_fn on $file, as root runs it.
     *
     * @return array{status: int, output: string}
     */
    private function require(string $file): array
    {
        $function = str_replace(
            '[ "${EUID:-$(id -u)}" -eq 0 ] || return 0',
            ':',
            self::loaderFunction('intelis_shared_fn_trusted')
        );
        $function = str_replace('! -user 0', '! -user ' . posix_geteuid(), $function);
        $script = $function . self::loaderFunction('intelis_require_trusted_shared_fn')
            . 'intelis_require_trusted_shared_fn ' . escapeshellarg($file) . "\necho NEXT-LINE-RAN\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        return ['status' => $status, 'output' => implode("\n", $output)];
    }

    /** The gated scripts stop before the source line, and say how to recover. */
    public function testAScriptStopsBeforeLoadingARefusedCopy(): void
    {
        chmod($this->file(), 0666);

        $run = $this->require($this->file());

        $this->assertSame(1, $run['status']);
        $this->assertStringNotContainsString('NEXT-LINE-RAN', $run['output']);
        $this->assertStringContainsString('sudo rm -f ' . $this->file(), $run['output']);
    }

    public function testAScriptLoadsRootsOwnCopy(): void
    {
        $run = $this->require($this->file());

        $this->assertSame(0, $run['status']);
        $this->assertSame('NEXT-LINE-RAN', $run['output']);
    }

    /** Removing the copy would not help: the next one is written into the same folder. */
    public function testAFolderOthersCanChangeIsWhatTheAdviceFixes(): void
    {
        chmod($this->dir . '/lib', 0775);

        $run = $this->require($this->file());

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString(
            'sudo chown root:root ' . $this->dir . '/lib && sudo chmod 0755 ' . $this->dir . '/lib',
            $run['output']
        );
        $this->assertStringNotContainsString('rm -f', $run['output']);
    }

    /** Removing the copy through a link would remove the file it points at. */
    public function testALinkedFolderIsReplacedNotEmptied(): void
    {
        symlink($this->dir . '/lib', $this->dir . '/linked-lib');

        $run = $this->require($this->dir . '/linked-lib/shared-functions.sh');

        $this->assertSame(1, $run['status']);
        $this->assertStringContainsString(
            'sudo rm ' . $this->dir . '/linked-lib && sudo mkdir -m 0755 ' . $this->dir . '/linked-lib',
            $run['output']
        );
        $this->assertStringNotContainsString('rm -f', $run['output']);
    }

    /**
     * The command restore_audit_trail prints for resuming a restore, made to
     * load the test's copy of the library instead of /usr/local/lib/intelis.
     */
    private function resumeCommand(string $dumpDir, string $lisPath): string
    {
        mkdir(dirname($dumpDir) . '/audit-trail', 0755, true);
        file_put_contents(dirname($dumpDir) . '/audit-trail/2026-12.csv', "row\n");
        mkdir($dumpDir, 0755, true);
        mkdir($lisPath . '/var', 0755, true);
        $shared = dirname(__DIR__, 3) . '/scripts/shared-functions.sh';
        $range = escapeshellarg('/^restore_audit_trail\(\) \{/,/^}/');
        $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg($shared));
        $this->assertNotEmpty($function);
        // No room for the copy, so it stops and says how to resume
        $script = "print() { echo \"\$1: \$2\"; }\n"
            . "as_web_user() { \"\$@\"; }\nown_inside() { :; }\nweb_user_controls() { return 1; }\n"
            . "df() { printf 'Filesystem 1024-blocks Used Available\\nx 1 1 0\\n'; }\n"
            . $function . "\nrestore_audit_trail " . escapeshellarg($dumpDir) . ' ' . escapeshellarg($lisPath) . "\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(2, $status, implode("\n", $output));
        $advice = array_values(preg_grep('/Free up space, then run: /', $output) ?: []);
        $this->assertCount(1, $advice, implode("\n", $output));
        $command = substr($advice[0], (int) strpos($advice[0], 'then run: ') + strlen('then run: '));
        $this->assertStringStartsWith("sudo bash -c '", $command);

        $swaps = [
            "sudo bash -c '" => "bash -c '",
            'f=/usr/local/lib/intelis/shared-functions.sh' => 'f=' . $this->file(),
            '! -user 0' => '! -user ' . posix_geteuid(),
        ];
        foreach ($swaps as $from => $to) {
            $this->assertSame(1, substr_count($command, $from), $from);
            $command = str_replace($from, $to, $command);
        }
        file_put_contents($this->file(), "restore_audit_trail() { echo \"resumed [\$1] [\$2]\"; }\n");
        chmod($this->file(), 0644);
        return $command;
    }

    /** Paths with spaces arrive whole. */
    public function testTheResumeCommandLoadsRootsOwnCopy(): void
    {
        $dump = $this->dir . '/my backup/dump';
        $lis = $this->dir . '/lis path';
        $command = $this->resumeCommand($dump, $lis);

        exec($command . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame(["resumed [$dump] [$lis]"], $output);
    }

    public function testTheResumeCommandRunsNothingFromACopyOthersCouldChange(): void
    {
        $command = $this->resumeCommand($this->dir . '/backup/dump', $this->dir . '/lis');
        chmod($this->file(), 0664);

        exec($command . ' 2>&1', $output, $status);

        $this->assertSame(1, $status);
        $this->assertStringNotContainsString('resumed', implode("\n", $output));
        $this->assertStringContainsString('so nothing was run', implode("\n", $output));
    }

    public function testTheResumeCommandRunsNothingFromAFolderOthersCouldChange(): void
    {
        $command = $this->resumeCommand($this->dir . '/backup/dump', $this->dir . '/lis');
        chmod($this->dir . '/lib', 0777);

        exec($command . ' 2>&1', $output, $status);

        $this->assertSame(1, $status);
        $this->assertStringNotContainsString('resumed', implode("\n", $output));
    }

    /** A check that cannot run is not a check passed. */
    public function testTheResumeCommandRunsNothingWhenTheCheckCannotRun(): void
    {
        $command = $this->resumeCommand($this->dir . '/backup/dump', $this->dir . '/lis');
        mkdir($this->dir . '/broken-bin');
        file_put_contents($this->dir . '/broken-bin/find', "#!/bin/sh\nexit 1\n");
        chmod($this->dir . '/broken-bin/find', 0755);

        exec('PATH=' . escapeshellarg($this->dir . '/broken-bin') . ':"$PATH" ' . $command . ' 2>&1', $output, $status);

        $this->assertSame(1, $status, implode("\n", $output));
        $this->assertStringNotContainsString('resumed', implode("\n", $output));
    }
}
