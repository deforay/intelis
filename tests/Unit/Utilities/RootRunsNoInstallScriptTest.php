<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * Root never runs a script from an installation. An installation belongs to
 * the web server's account, so a script root ran from it could be changed by
 * anything that runs as the web app: the next upgrade, repair or restore would
 * then run that change as root.
 *
 * The upgrade, the intelis command and the doctor ran install-runner.sh,
 * remote-backup.sh, upgrade.sh, mysql-doctor.sh and default-host-setup.sh from
 * an installation's scripts/ folder. They now run the release staged for the
 * upgrade, root's installed copies, or a download.
 */
final class RootRunsNoInstallScriptTest extends TestCase
{
    private const SCRIPTS = [
        'intelis', 'scripts/upgrade.sh', 'scripts/intelis-doctor.sh', 'scripts/setup.sh',
        'scripts/shared-functions.sh', 'scripts/refresh.sh', 'scripts/intelis-runner.sh',
        'scripts/move-lab.sh',
    ];

    private string $dir;

    private int $umask = 022;

    protected function setUp(): void
    {
        // /tmp is writable by all, but sticky, which root_only_tree accepts above
        $this->dir = sys_get_temp_dir() . '/root-only-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755);
        chmod($this->dir, 0755);
        // Fixtures meant to be trusted are made as root makes them, whatever
        // the umask of the account running the tests
        $this->umask = umask(022);
    }

    protected function tearDown(): void
    {
        umask($this->umask);
        exec('chmod -R u+w ' . escapeshellarg($this->dir) . ' 2>/dev/null; rm -rf ' . escapeshellarg($this->dir));
    }

    public function testNoScriptRunsOrPointsAtAnInstallationsScriptsFolder(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::SCRIPTS as $script) {
            foreach (file($root . '/' . $script) ?: [] as $n => $line) {
                if (preg_match('/^\s*#/', $line)) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression(
                    // $p/, ${p}/ and ${first_lis_path:-${lis_paths[0]}}/ alike
                    '#\$\{?(APP_DIR|INSTALL_PATH|lis_paths?|first_lis_path|lp|p)\b[^/\s"]*/scripts/#',
                    $line,
                    "$script:" . ($n + 1)
                );
            }
        }
    }

    /**
     * refresh_from_release over a staged release whose installers leave a mark,
     * with root_only_tree answering $trusted and noting the path it was given.
     *
     * @return array{output: string, marks: list<string>}
     */
    private function refreshFromRelease(bool $trusted, int $updated, ?string $staging = null): array
    {
        $staging ??= $this->dir . '/stage';
        $scripts = $this->dir . '/stage/intelis-master/scripts';
        @mkdir($scripts, 0755, true);
        $marks = $this->dir . '/marks.txt';
        foreach (['install-runner.sh' => 'runner', 'remote-backup.sh' => 'backup-runner'] as $file => $mark) {
            file_put_contents("$scripts/$file", "echo $mark >>" . escapeshellarg($marks) . "\n");
        }
        touch($this->dir . '/backup.conf');
        $script = "set -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\nprint() { shift; echo \"\$*\"; }\nlog_action() { :; }\n"
            . 'log_file=/dev/null' . "\n"
            . 'root_only_tree() { echo "checked $1" >>' . escapeshellarg($marks) . '; '
            . ($trusted ? 'return 0' : 'return 1') . "; }\n"
            . 'install_root_commands() { echo "commands $1" >>' . escapeshellarg($marks) . "; }\n"
            . self::function('scripts/upgrade.sh', 'refresh_from_release')
            . 'refresh_from_release ' . escapeshellarg($staging) . " $updated "
            . escapeshellarg($this->dir . '/backup.conf')
            . "\necho \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame('rc=0', array_pop($output));
        return ['output' => implode("\n", $output), 'marks' => file($marks, FILE_IGNORE_NEW_LINES) ?: []];
    }

    private function releaseScripts(): string
    {
        return (string) realpath($this->dir . '/stage/intelis-master/scripts');
    }

    public function testATrustedReleaseRefreshesBothRunnersAndTheCommands(): void
    {
        $run = $this->refreshFromRelease(true, 1);

        $scripts = $this->releaseScripts();
        $this->assertSame(
            ["checked $scripts", 'runner', 'backup-runner', "commands $scripts"],
            $run['marks']
        );
    }

    public function testAReleaseThatIsNotRootsAloneRunsNothing(): void
    {
        $run = $this->refreshFromRelease(false, 1);

        $this->assertSame(['checked ' . $this->releaseScripts()], $run['marks']);
        $this->assertStringContainsString('were not refreshed', $run['output']);
    }

    /** A failed instance was rolled back: the runners stay as they were. The commands are what recovers it. */
    public function testWhenNoInstanceTookTheReleaseOnlyTheCommandsAreInstalled(): void
    {
        $run = $this->refreshFromRelease(true, 0);

        $scripts = $this->releaseScripts();
        $this->assertSame(["checked $scripts", "commands $scripts"], $run['marks']);
    }

    /** Reached through a link, the release is checked and run at the path the link resolved to. */
    public function testTheResolvedPathIsTheOneCheckedAndRun(): void
    {
        mkdir($this->dir . '/stage', 0755);
        symlink($this->dir . '/stage', $this->dir . '/link');

        $run = $this->refreshFromRelease(true, 1, $this->dir . '/link');

        $this->assertSame('checked ' . $this->releaseScripts(), $run['marks'][0]);
        $this->assertStringNotContainsString($this->dir . '/link', implode("\n", $run['marks']));
    }

    public function testAReleaseWithNoScriptsFolderLeavesTheUpgradeAlone(): void
    {
        $marks = $this->dir . '/marks.txt';
        $script = "set -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\nprint() { shift; echo \"\$*\"; }\nlog_action() { :; }\n"
            . 'root_only_tree() { echo checked >>' . escapeshellarg($marks) . "; }\n"
            . self::function('scripts/upgrade.sh', 'refresh_from_release')
            . 'refresh_from_release ' . escapeshellarg($this->dir . '/nothing-here') . " 1\necho \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertContains('rc=0', $output);
        $this->assertFileDoesNotExist($marks);
    }

    public function testTheUpgradeRefreshesFromTheReleaseItStaged(): void
    {
        $upgrade = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');

        $call = "\nrefresh_from_release \"\$staging_dir\" \"\${#updated_instances[@]}\"\n";
        $this->assertSame(1, substr_count($upgrade, $call));
    }

    public function testGitIsNeverToldToTrustAMirrorRootDoesNotOwn(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (self::SCRIPTS as $script) {
            $source = (string) file_get_contents("$root/$script");
            $this->assertStringNotContainsString('safe.directory', $source, $script);
        }
    }

    public function testTheMirrorIsCheckedBeforeItIsUsed(): void
    {
        $fetch = self::function('scripts/shared-functions.sh', 'fetch_master_tree');

        $check = strpos($fetch, 'root_only_tree "$INTELIS_SRC_DIR"');
        $this->assertIsInt($check);
        $this->assertLessThan(strpos($fetch, 'fetch --depth 1'), $check);
        $this->assertStringContainsString('(umask 022 && tar --no-same-owner --no-same-permissions -xzf', $fetch);
        // gc rewrites the mirror too: under the umask, like the fetch before it
        $this->assertSame(0, preg_match('/^\s*git -C "\$INTELIS_SRC_DIR" gc/m', $fetch));
        $this->assertStringContainsString('(umask 022 && git -C "$INTELIS_SRC_DIR" gc --prune=now --quiet)', $fetch);
        $this->assertStringContainsString('rsync -a --chmod=go-w', $fetch);
    }

    public function testAFolderOnlyItsOwnerCanChangeIsRootOnly(): void
    {
        mkdir($this->dir . '/scripts/systemd', 0755, true);
        file_put_contents($this->dir . '/scripts/install-runner.sh', "#!/bin/bash\n");
        chmod($this->dir . '/scripts/install-runner.sh', 0755);

        $this->assertTrue($this->rootOnly($this->dir . '/scripts'));
    }

    public function testAFileAnotherAccountCanWriteIsNot(): void
    {
        mkdir($this->dir . '/scripts', 0755);
        file_put_contents($this->dir . '/scripts/install-runner.sh', "#!/bin/bash\n");
        chmod($this->dir . '/scripts/install-runner.sh', 0775);

        $this->assertFalse($this->rootOnly($this->dir . '/scripts'));
    }

    public function testAFolderAboveThatAnotherAccountCanWriteIsNot(): void
    {
        mkdir($this->dir . '/release/scripts', 0755, true);
        chmod($this->dir . '/release', 0777);

        $this->assertFalse($this->rootOnly($this->dir . '/release/scripts'));
    }

    public function testAStickyFolderAboveIsAccepted(): void
    {
        mkdir($this->dir . '/shared/release/scripts', 0755, true);
        chmod($this->dir . '/shared', 01777);

        $this->assertTrue($this->rootOnly($this->dir . '/shared/release/scripts'));
    }

    public function testAStickyFolderItselfIsNot(): void
    {
        mkdir($this->dir . '/scripts', 0755);
        chmod($this->dir . '/scripts', 01777);

        $this->assertFalse($this->rootOnly($this->dir . '/scripts'));
    }

    /** Through a link, find would look at the link and not at what it leads to. */
    public function testAFolderThatIsALinkIsNot(): void
    {
        mkdir($this->dir . '/real', 0755);
        file_put_contents($this->dir . '/real/install-runner.sh', "#!/bin/bash\n");
        chmod($this->dir . '/real/install-runner.sh', 0755);
        symlink($this->dir . '/real', $this->dir . '/scripts');

        $this->assertTrue($this->rootOnly($this->dir . '/real'), 'the folder it leads to passes');
        $this->assertFalse($this->rootOnly($this->dir . '/scripts'));
    }

    public function testALinkInsideIsNot(): void
    {
        mkdir($this->dir . '/scripts', 0755);
        symlink('/etc/hosts', $this->dir . '/scripts/install-runner.sh');

        $this->assertFalse($this->rootOnly($this->dir . '/scripts'));
    }

    public function testAMissingFolderIsNot(): void
    {
        $this->assertFalse($this->rootOnly($this->dir . '/nowhere'));
    }

    /** As root runs it: only root's own files pass. */
    public function testWithoutTheTestAccountOnlyRootsFilesPass(): void
    {
        self::skipAsRoot();
        mkdir($this->dir . '/scripts', 0755);

        $this->assertFalse($this->rootOnly($this->dir . '/scripts', '0'));
    }

    /** Owned by an accepted account, as root's files are, but writable by others. */
    public function testTheIntelisCommandRefusesAFileOthersCanWrite(): void
    {
        $functions = self::function('intelis', 'root_only_file');
        $ok = function (int $mode) use ($functions): bool {
            $file = $this->dir . '/cmd-' . decoct($mode);
            file_put_contents($file, "#!/bin/bash\n");
            chmod($file, $mode);
            $call = 'root_only_file ' . escapeshellarg($file) . ' ' . self::uid();
            exec('bash -c ' . escapeshellarg($functions . $call), $out, $status);
            return $status === 0;
        };

        $this->assertTrue($ok(0755));
        $this->assertFalse($ok(0775), 'group-writable');
        $this->assertFalse($ok(0757), 'writable by all');
    }

    public function testTheIntelisCommandRunsOnlyRootsOwnFiles(): void
    {
        self::skipAsRoot();
        $functions = self::function('intelis', 'root_only_file');
        // A root-owned regular file on every system. Not a command such as
        // /usr/bin/env: where coreutils is one program, each command is a link to it.
        $rootsOwn = '/etc/passwd';
        $this->assertFalse(is_link($rootsOwn));
        $this->assertSame(0, fileowner($rootsOwn));
        $link = $this->dir . '/link';
        symlink($rootsOwn, $link);
        file_put_contents($this->dir . '/mine', "#!/bin/bash\n");

        $ok = static function (string $file) use ($functions): bool {
            exec('bash -c ' . escapeshellarg($functions . 'root_only_file ' . escapeshellarg($file)), $out, $status);
            return $status === 0;
        };

        $this->assertTrue($ok($rootsOwn), 'a file root owns');
        $this->assertFalse($ok($this->dir . '/mine'), 'a file root does not own');
        $this->assertFalse($ok($link), 'a link, even to a root-owned file');
        $this->assertFalse($ok($this->dir . '/missing'));
    }

    public function testRootsCommandsAreInstalledFromTheRelease(): void
    {
        mkdir($this->dir . '/release', 0755);
        mkdir($this->dir . '/bin', 0755);
        file_put_contents($this->dir . '/release/restore-backup.sh', "#!/bin/bash\necho new\n");
        file_put_contents($this->dir . '/bin/intelis-restore', "#!/bin/bash\necho old\n");
        chmod($this->dir . '/bin/intelis-restore', 0644);
        file_put_contents($this->dir . '/release/mysql-doctor.sh', "#!/bin/bash\necho same\n");
        file_put_contents($this->dir . '/bin/intelis-fix-database', "#!/bin/bash\necho same\n");
        chmod($this->dir . '/bin/intelis-fix-database', 0755);
        touch($this->dir . '/bin/intelis-fix-database', 1_000_000_000);
        file_put_contents($this->dir . '/release/remote-backup.sh', "#!/bin/bash\necho new\n");
        file_put_contents($this->dir . '/admins-own', "#!/bin/bash\necho admin\n");
        symlink($this->dir . '/admins-own', $this->dir . '/bin/intelis-backup-setup');

        // root_only_tree as the test account sees it, which is how root sees root's own release
        $script = "set -eE\ntrap 'echo ERR-TRAP; exit 9' ERR\nprint() { shift; echo \"\$*\"; }\nlog_action() { :; }\n"
            . self::function('scripts/shared-functions.sh', 'install_root_command')
            . self::function('scripts/shared-functions.sh', 'install_root_commands')
            . 'root_only_tree() { [ "$1" = ' . escapeshellarg($this->dir . '/release') . ' ]; }' . "\n"
            . 'install_root_commands ' . escapeshellarg($this->dir . '/release')
            . ' ' . escapeshellarg($this->dir . '/bin') . ' ' . self::uid() . "\n";
        exec('bash -c ' . escapeshellarg($script . "echo done\n") . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame("#!/bin/bash\necho new\n", file_get_contents($this->dir . '/bin/intelis-restore'));
        $this->assertSame('755', substr(sprintf('%o', fileperms($this->dir . '/bin/intelis-restore')), -3));
        clearstatcache();
        $this->assertSame(1_000_000_000, filemtime($this->dir . '/bin/intelis-fix-database'), 'the same copy is left');
        $this->assertTrue(is_link($this->dir . '/bin/intelis-backup-setup'), 'a link is left');
        $this->assertSame("#!/bin/bash\necho admin\n", file_get_contents($this->dir . '/admins-own'));
        $this->assertFileDoesNotExist($this->dir . '/bin/intelis-doctor', 'nothing in the release, nothing installed');
        $this->assertSame([], glob($this->dir . '/bin/*.new.*'));
    }

    private function rootOnly(string $dir, ?string $uid = null): bool
    {
        $uid ??= (string) self::uid();
        $script = self::function('scripts/shared-functions.sh', 'root_only_tree')
            . 'root_only_tree ' . escapeshellarg($dir) . ' ' . escapeshellarg($uid);
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        return $status === 0;
    }

    private static function function(string $file, string $name): string
    {
        $range = escapeshellarg('/^' . $name . '\(\) \{/,/^}/');
        $function = (string) shell_exec('awk ' . $range . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/' . $file));
        self::assertNotEmpty($function, "$file has no $name.");
        return $function . "\n";
    }

    /** The intelis command refuses a copy another account can change, so it is replaced even when identical. */
    public function testAnIdenticalCopyAnotherAccountCanChangeIsReplaced(): void
    {
        mkdir($this->dir . '/bin', 0755);
        file_put_contents($this->dir . '/restore-backup.sh', "#!/bin/bash\necho same\n");
        file_put_contents($this->dir . '/bin/intelis-restore', "#!/bin/bash\necho same\n");
        chmod($this->dir . '/bin/intelis-restore', 0775);
        $script = "print() { :; }\nlog_action() { :; }\n"
            . self::function('scripts/shared-functions.sh', 'install_root_command')
            . 'install_root_command ' . escapeshellarg($this->dir . '/restore-backup.sh') . ' intelis-restore '
            . escapeshellarg($this->dir . '/bin') . ' ' . self::uid();
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        clearstatcache();
        $this->assertSame('755', substr(sprintf('%o', fileperms($this->dir . '/bin/intelis-restore')), -3));
    }

    public function testEveryCommandIsInstalledWhereNoneWas(): void
    {
        mkdir($this->dir . '/release', 0755);
        mkdir($this->dir . '/bin', 0755);
        $names = [
            'restore-backup.sh' => 'intelis-restore', 'remote-backup.sh' => 'intelis-backup-setup',
            'mysql-doctor.sh' => 'intelis-fix-database', 'intelis-doctor.sh' => 'intelis-doctor',
            'default-host-setup.sh' => 'intelis-host-setup', 'move-lab.sh' => 'intelis-move',
        ];
        foreach (array_keys($names) as $src) {
            file_put_contents($this->dir . "/release/$src", "#!/bin/bash\necho $src\n");
        }
        $script = "print() { :; }\nlog_action() { :; }\n"
            . self::function('scripts/shared-functions.sh', 'root_only_tree')
            . self::function('scripts/shared-functions.sh', 'install_root_command')
            . self::function('scripts/shared-functions.sh', 'install_root_commands')
            . 'install_root_commands ' . escapeshellarg($this->dir . '/release') . ' '
            . escapeshellarg($this->dir . '/bin') . ' ' . self::uid();
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        foreach ($names as $src => $name) {
            $this->assertSame("#!/bin/bash\necho $src\n", @file_get_contents($this->dir . "/bin/$name"), $name);
            $this->assertSame('755', substr(sprintf('%o', fileperms($this->dir . "/bin/$name")), -3), $name);
        }
    }

    /** The doctor runs only an installed copy it can execute. */
    public function testAnIdenticalCopyThatCannotRunIsReplaced(): void
    {
        mkdir($this->dir . '/bin', 0755);
        file_put_contents($this->dir . '/mysql-doctor.sh', "#!/bin/bash\necho same\n");
        file_put_contents($this->dir . '/bin/intelis-fix-database', "#!/bin/bash\necho same\n");
        chmod($this->dir . '/bin/intelis-fix-database', 0644);
        $script = "print() { :; }\nlog_action() { :; }\n"
            . self::function('scripts/shared-functions.sh', 'install_root_command')
            . 'install_root_command ' . escapeshellarg($this->dir . '/mysql-doctor.sh') . ' intelis-fix-database '
            . escapeshellarg($this->dir . '/bin') . ' ' . self::uid();
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        clearstatcache();
        $this->assertSame('755', substr(sprintf('%o', fileperms($this->dir . '/bin/intelis-fix-database')), -3));
    }

    public function testRootsCommandsAreNotInstalledFromAFolderThatIsNotRootOnly(): void
    {
        mkdir($this->dir . '/release', 0755);
        mkdir($this->dir . '/bin', 0755);
        file_put_contents($this->dir . '/release/restore-backup.sh', "#!/bin/bash\necho new\n");
        $script = "print() { :; }\nlog_action() { :; }\n"
            . self::function('scripts/shared-functions.sh', 'install_root_command')
            . self::function('scripts/shared-functions.sh', 'install_root_commands')
            . "root_only_tree() { return 1; }\n"
            . 'install_root_commands ' . escapeshellarg($this->dir . '/release')
            . ' ' . escapeshellarg($this->dir . '/bin');
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertFileDoesNotExist($this->dir . '/bin/intelis-restore');
    }

    public function testSetupAndTheUpgradeBothInstallRootsCommands(): void
    {
        $root = dirname(__DIR__, 3);
        $setup = (string) file_get_contents("$root/scripts/setup.sh");
        $upgrade = (string) file_get_contents("$root/scripts/upgrade.sh");

        $install = strpos($setup, 'install_root_commands "$temp_dir/intelis-master/scripts"');
        $this->assertIsInt($install);
        $removed = strpos($setup, 'rm -rf "$temp_dir/intelis-master/"');
        $this->assertLessThan($removed, $install, 'before the release goes');
        $this->assertStringContainsString('install_root_commands "$release_scripts"', $upgrade);
    }

    /**
     * --apply-prepared can apply a release older than the newest one staged.
     * Pruning removed it, so root's commands could not be refreshed from it.
     */
    public function testPruningKeepsTheReleaseBeingApplied(): void
    {
        $base = $this->prune('20261201-010000-11');

        $this->assertDirectoryExists("$base/20261201-010000-11", 'the one being applied');
        $this->assertDirectoryExists("$base/20261215-010000-33", 'the newest');
        $this->assertDirectoryDoesNotExist("$base/20261210-010000-22");
    }

    /** Applied and newest, it is the one release kept: each holds about 1.2 GB. */
    public function testTheReleaseBeingAppliedCountsTowardTheOnesKept(): void
    {
        $base = $this->prune('20261215-010000-33');

        $this->assertDirectoryExists("$base/20261215-010000-33");
        $this->assertDirectoryDoesNotExist("$base/20261210-010000-22");
        $this->assertDirectoryDoesNotExist("$base/20261201-010000-11");
    }

    /** prune_staging_dirs over three releases, with $active as the one applied. Returns the staging folder. */
    private function prune(string $active): string
    {
        $base = $this->dir . '/staging';
        foreach (['20261201-010000-11', '20261210-010000-22', '20261215-010000-33'] as $name) {
            mkdir("$base/$name", 0755, true);
        }
        $script = "print() { :; }\nlog_action() { :; }\nSTAGING_BASE_DIR=" . escapeshellarg($base)
            . "\nstaging_dir=" . escapeshellarg("$base/$active/") . "\n"
            . self::function('scripts/upgrade.sh', 'prune_staging_dirs') . 'prune_staging_dirs';
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        $this->assertSame(0, $status, implode("\n", $output));
        return $base;
    }

    public function testStagingIsCreatedWritableByRootAlone(): void
    {
        $upgrade = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');

        $this->assertStringContainsString('mkdir -p "$STAGING_BASE_DIR" && chmod 0755 "$STAGING_BASE_DIR"', $upgrade);
        $this->assertStringContainsString('mkdir -p "$staging_dir" && chmod 0755 "$staging_dir"', $upgrade);
    }

    private static function skipAsRoot(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            self::markTestSkipped('Run as root, every file the test makes is root\'s.');
        }
    }

    /**
     * fetch_master_tree with git and the download replaced. Each records its
     * call in calls.txt. $clone is the shell the clone stand-in runs.
     *
     * @return array{output: string, calls: string}
     */
    private function fetch(
        string $clone,
        string $download = 'return 1',
        string $ref = 'master',
        string $curl = 'return 1'
    ): array {
        $calls = escapeshellarg($this->dir . '/calls.txt');
        $script = "print() { :; }\nlog_action() { :; }\nsleep() { :; }\n"
            . "curl() { echo \"curl \${*: -1}\" >>$calls; $curl; }\n"
            . "run_git() { echo \"run_git \$*\" >>$calls; [ \"\$1\" = clone ] && { $clone; }; return 1; }\n"
            . "download_file() { echo download >>$calls; $download; }\n"
            . 'INTELIS_SRC_DIR=' . escapeshellarg($this->dir . '/mirror')
            . "\nINTELIS_REF=" . escapeshellarg($ref) . "\nMASTER_GIT_URL=https://example.invalid/intelis.git\n"
            . "MASTER_TARBALL_URL=https://example.invalid/master.tar.gz\n"
            . self::function('scripts/shared-functions.sh', 'root_only_tree')
            . self::function('scripts/shared-functions.sh', 'fetch_master_tree')
            . 'mkdir -p ' . escapeshellarg($this->dir . '/stage') . "\n"
            . 'fetch_master_tree ' . escapeshellarg($this->dir . '/stage/intelis-master') . "\necho \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return ['output' => implode("\n", $output), 'calls' => (string) @file_get_contents($this->dir . '/calls.txt')];
    }

    /** As root runs it, a mirror the test account owns is one another account could change. */
    public function testAMirrorRootDoesNotOwnAloneIsNeverFetchedOrStaged(): void
    {
        self::skipAsRoot();
        mkdir($this->dir . '/mirror/.git', 0755, true);
        file_put_contents($this->dir . '/mirror/composer.json', '{}');

        $run = $this->fetch('return 1');

        $this->assertDirectoryDoesNotExist($this->dir . '/mirror');
        $this->assertStringNotContainsString('run_git -C', $run['calls'], $run['output']);
        $this->assertStringContainsString('run_git clone', $run['calls']);
        $this->assertDirectoryDoesNotExist($this->dir . '/stage/intelis-master');
    }

    /** Cloning again does not make it root's: the tarball is used instead. */
    public function testAFreshCloneRootDoesNotOwnAloneIsNotStaged(): void
    {
        self::skipAsRoot();
        $mirror = escapeshellarg($this->dir . '/mirror');

        $run = $this->fetch("mkdir -p $mirror/.git && echo '{}' >$mirror/composer.json && return 0");

        $this->assertStringContainsString('using the tarball', $run['output']);
        $this->assertStringContainsString('download', $run['calls']);
        $this->assertDirectoryDoesNotExist($this->dir . '/mirror');
        $this->assertFileDoesNotExist($this->dir . '/stage/intelis-master/composer.json');
    }

    /** The stable track's archive holds intelis-stable/, not intelis-master/. */
    public function testATarballOfAnyRefIsStagedWhereTheUpgradeLooks(): void
    {
        mkdir($this->dir . '/archive/intelis-stable', 0775, true);
        file_put_contents($this->dir . '/archive/intelis-stable/composer.json', '{}');
        chmod($this->dir . '/archive/intelis-stable/composer.json', 0664);
        exec('tar -czf ' . escapeshellarg($this->dir . '/stable.tar.gz')
            . ' -C ' . escapeshellarg($this->dir . '/archive') . ' intelis-stable', $out, $status);
        $this->assertSame(0, $status);

        $run = $this->fetch('return 1', 'cp ' . escapeshellarg($this->dir . '/stable.tar.gz') . ' "$1"');

        $this->assertStringContainsString('rc=0', $run['output']);
        $this->assertFileExists($this->dir . '/stage/intelis-master/composer.json');
        $this->assertDirectoryDoesNotExist($this->dir . '/stage/.master-unpack');
        clearstatcache();
        $this->assertSame(
            '644',
            substr(sprintf('%o', fileperms($this->dir . '/stage/intelis-master/composer.json')), -3),
            'writable by its owner alone, whatever the archive says'
        );
    }

    /** The account the test runs as, which owns what it makes. */
    private static function uid(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : (int) trim((string) shell_exec('id -u'));
    }

    public function testAnEmptyFileIsNotACommand(): void
    {
        $functions = self::function('intelis', 'root_only_file');
        touch($this->dir . '/empty');
        chmod($this->dir . '/empty', 0755);

        exec('bash -c ' . escapeshellarg($functions . 'root_only_file ' . escapeshellarg($this->dir . '/empty') . ' '
            . self::uid()), $out, $status);

        $this->assertNotSame(0, $status);
    }

    /** A tarball install is stamped with the commit of the ref it staged, not master's. */
    public function testATarballIsStampedWithTheCommitOfTheRefStaged(): void
    {
        $sha = str_repeat('ab12', 10);
        mkdir($this->dir . '/archive/intelis-v5.9.30', 0755, true);
        file_put_contents($this->dir . '/archive/intelis-v5.9.30/composer.json', '{}');
        exec('tar -czf ' . escapeshellarg($this->dir . '/tag.tar.gz')
            . ' -C ' . escapeshellarg($this->dir . '/archive') . ' intelis-v5.9.30', $out, $status);
        $this->assertSame(0, $status);

        foreach (['refs/heads/stable' => 'stable', 'refs/tags/v5.9.30' => 'v5.9.30'] as $ref => $name) {
            @unlink($this->dir . '/calls.txt');
            exec('rm -rf ' . escapeshellarg($this->dir . '/stage'));
            $run = $this->fetch(
                'return 1',
                'cp ' . escapeshellarg($this->dir . '/tag.tar.gz') . ' "$1"',
                $ref,
                "printf '{\"sha\": \"%s\"}' $sha"
            );

            $this->assertStringContainsString('rc=0', $run['output'], $ref);
            $this->assertStringContainsString(
                "curl https://api.github.com/repos/deforay/intelis/commits/$name\n",
                $run['calls'],
                $ref
            );
            $this->assertSame("$sha\n", file_get_contents($this->dir . '/stage/intelis-master/VERSION.txt'), $ref);
        }
    }

    /**
     * When the installed database doctor is refused and the fresh copy cannot
     * take its place, the refused one is not handed back to be run.
     */
    public function testARefusedDatabaseDoctorThatCannotBeReplacedIsNotRun(): void
    {
        self::skipAsRoot();
        $installed = $this->dir . '/intelis-fix-database';
        file_put_contents($installed, "#!/bin/bash\necho refused-copy-ran\n");
        chmod($installed, 0777);
        $doctor = str_replace(
            '/usr/local/bin/intelis-fix-database',
            $installed,
            self::function('scripts/intelis-doctor.sh', 'locate_database_doctor')
        );
        $this->assertStringContainsString($installed, $doctor);
        $script = "set -e\nRAW_BASE=https://example.invalid\n"
            . "download_to() { printf '#!/bin/bash\\necho fresh\\n' >\"\$1\"; }\n"
            . "mv() { return 1; }\n"
            . $doctor
            . "if out=\"\$(locate_database_doctor)\"; then echo \"ran:\$out\"; else echo refused; fi\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);

        $this->assertSame(['refused'], $output);
        $this->assertSame([basename($installed)], array_values(array_diff(scandir($this->dir), ['.', '..'])));
    }

    /** The staged release is gone once the cleanup runs: the refresh has to come first. */
    public function testTheReleaseIsRefreshedFromBeforeItsStagingIsRemoved(): void
    {
        $upgrade = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');

        $refresh = strpos($upgrade, "\nrefresh_from_release \"\$staging_dir\"");
        $cleanup = strpos($upgrade, "\n        rm -rf \"\$staging_dir\"\n");
        $this->assertNotFalse($refresh);
        $this->assertNotFalse($cleanup);
        $this->assertLessThan($cleanup, $refresh);
        $this->assertSame(1, substr_count($upgrade, 'rm -rf "$staging_dir"'));
    }

    /**
     * locate_host_setup with no network, given the installed copy at $installed.
     *
     * @return list<string>
     */
    private function locateHostSetup(string $installed): array
    {
        $locate = str_replace(
            '/usr/local/bin/intelis-host-setup',
            $installed,
            self::function('scripts/intelis-doctor.sh', 'locate_host_setup')
        );
        $this->assertStringContainsString($installed, $locate);
        $script = "set -e\nRAW_BASE=https://example.invalid\ndownload_to() { return 1; }\n"
            . $locate
            . 'if out="$(locate_host_setup ' . escapeshellarg($this->dir . '/download') . ')"; '
            . "then echo \"ran:\$out\"; else echo \"refused:\$out\"; fi\n";
        touch($this->dir . '/download');
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return $output;
    }

    /** Offline, an installed host setup another account could change, or a link, is not run. */
    public function testOfflineTheDoctorRunsNoHostSetupAnotherAccountCouldChange(): void
    {
        self::skipAsRoot();
        $real = $this->dir . '/real-host-setup';
        file_put_contents($real, "#!/bin/bash\nassume_yes=true\n");
        symlink($real, $this->dir . '/linked-host-setup');

        $this->assertSame(['refused:'], $this->locateHostSetup($this->dir . '/linked-host-setup'), 'a link');
        // The test's own account is not root
        $this->assertSame(['refused:'], $this->locateHostSetup($real), 'not root\'s');
        $this->assertSame(['refused:'], $this->locateHostSetup($this->dir . '/absent'), 'none installed');
    }

    /** Root's own copy is the offline fallback. */
    public function testOfflineTheDoctorRunsRootsInstalledHostSetup(): void
    {
        $real = $this->dir . '/real-host-setup';
        file_put_contents($real, "#!/bin/bash\nassume_yes=true\n");
        $locate = str_replace(
            '! -user 0',
            '! -user ' . self::uid(),
            self::function('scripts/intelis-doctor.sh', 'locate_host_setup')
        );
        $this->assertStringContainsString('! -user ' . self::uid(), $locate);
        $locate = str_replace('/usr/local/bin/intelis-host-setup', $real, $locate);
        $script = "RAW_BASE=https://example.invalid\ndownload_to() { return 1; }\n" . $locate
            . 'locate_host_setup ' . escapeshellarg($this->dir . '/download') . "\n";
        touch($this->dir . '/download');
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);

        $this->assertSame(0, $status);
        $this->assertSame([$real], $output);
    }

    /** A shared folder left group-writable by an older run is closed before root clones into it. */
    public function testTheSharedFolderIsWritableByRootAlone(): void
    {
        $root = dirname(__DIR__, 3);
        // Straight after the folder is made, so before anything is downloaded into it
        $tightened = "\nmkdir -p \"\$(dirname \"\$SHARED_FN_PATH\")\"\n"
            . "# Root sources what is kept here: writable by root alone, whatever the umask\n"
            . "chmod go-w \"\$(dirname \"\$SHARED_FN_PATH\")\" 2>/dev/null || true\n";
        foreach (['default-host-setup', 'refresh', 'remote-backup', 'restore-backup', 'setup', 'upgrade'] as $name) {
            $source = str_replace("\r\n", "\n", (string) file_get_contents("$root/scripts/$name.sh"));
            $this->assertSame(1, substr_count($source, $tightened), $name);
            $this->assertSame(1, substr_count($source, 'mkdir -p "$(dirname "$SHARED_FN_PATH")"'), $name);
        }
        $fetch = self::function('scripts/shared-functions.sh', 'fetch_master_tree');
        $this->assertStringContainsString(
            "if [ \"\$(dirname \"\$INTELIS_SRC_DIR\")\" = /usr/local/lib/intelis ]; then\n"
                . "                chmod go-w /usr/local/lib/intelis 2>/dev/null || true\n",
            $fetch
        );
        $this->assertSame(1, substr_count($fetch, 'chmod go-w'), 'no other folder is changed');
    }

    /**
     * The doctor's run_update with the installed commands in the test folder.
     * With $asOwner, the test account stands in for root as the owner.
     *
     * @return list<string>
     */
    private function doctorUpdate(bool $asOwner): array
    {
        $update = $this->dir . '/bin/intelis-update';
        $functions = str_replace(
            '/usr/local/bin/intelis-update',
            $update,
            self::function('scripts/intelis-doctor.sh', 'root_only_command')
                . self::function('scripts/intelis-doctor.sh', 'run_update')
        );
        if ($asOwner) {
            $functions = str_replace('! -user 0', '! -user ' . self::uid(), $functions);
        }
        $script = 'PATH=' . escapeshellarg($this->dir . '/bin') . ":\$PATH\n"
            . 'INSTALL_PATH=' . escapeshellarg($this->dir) . "\n"
            . "print() { echo \"\$1\"; }\nhas_dispatcher() { [ -e \"\$(command -v intelis)\" ]; }\n"
            . $functions
            . "run_update; echo \"rc=\$?\"\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return $output;
    }

    private function installedCommand(string $name, bool $linked = false): void
    {
        @mkdir($this->dir . '/bin', 0755, true);
        $target = $linked ? $this->dir . "/in-the-install-$name" : $this->dir . "/bin/$name";
        file_put_contents($target, "#!/bin/bash\necho \"$name ran \$*\"\n");
        chmod($target, 0755);
        if ($linked) {
            symlink($target, $this->dir . "/bin/$name");
        }
    }

    public function testTheDoctorRunsNoUpdateCommandAnotherAccountCouldChange(): void
    {
        self::skipAsRoot();
        $this->installedCommand('intelis');
        $this->installedCommand('intelis-update');

        // The test account is not root, so both are another account's
        $this->assertSame(['error', 'plain', 'rc=1'], $this->doctorUpdate(false));
    }

    public function testTheDoctorRunsRootsOwnDispatcher(): void
    {
        $this->installedCommand('intelis');
        $this->installedCommand('intelis-update');

        $this->assertSame(['intelis ran update', 'rc=0'], $this->doctorUpdate(true));
    }

    /** On older machines intelis is a link into the install: the updater root owns is run instead. */
    public function testTheDoctorPassesOverALinkedDispatcher(): void
    {
        $this->installedCommand('intelis', true);
        $this->installedCommand('intelis-update');

        $this->assertSame(['intelis-update ran -p ' . $this->dir, 'rc=0'], $this->doctorUpdate(true));
    }

    public function testTheDoctorPassesOverAGroupWritableUpdater(): void
    {
        $this->installedCommand('intelis-update');
        chmod($this->dir . '/bin/intelis-update', 0775);

        $this->assertSame(['error', 'plain', 'rc=1'], $this->doctorUpdate(true));
    }

    /** bootstrap.sh gives a machine the same recovery commands setup and upgrade install. */
    public function testBootstrapInstallsTheSameRecoveryCommands(): void
    {
        $root = dirname(__DIR__, 3);
        preg_match_all(
            '/install_root_command "\$\{scripts\}\/([\w-]+\.sh)" ([\w-]+) /',
            self::function('scripts/shared-functions.sh', 'install_root_commands'),
            $installed,
            PREG_SET_ORDER
        );
        preg_match_all(
            '/^install_command scripts\/([\w-]+\.sh) ([\w-]+) \|\| true$/m',
            (string) file_get_contents("$root/scripts/bootstrap.sh"),
            $bootstrap,
            PREG_SET_ORDER
        );
        $pairs = static fn(array $m): array => array_map(static fn(array $x): string => "$x[1] $x[2]", $m);

        $this->assertCount(6, $installed);
        $this->assertSame($pairs($installed), $pairs($bootstrap));

        // With the library they load, from the same commit, ahead of them
        $source = (string) file_get_contents("$root/scripts/bootstrap.sh");
        $library = strpos(
            $source,
            "\ninstall_file scripts/shared-functions.sh /usr/local/lib/intelis/shared-functions.sh 0644 '^ask_choice()'"
        );
        $this->assertNotFalse($library);
        $this->assertLessThan(strpos($source, "\ninstall_command scripts/restore-backup.sh"), $library);
    }

    /**
     * bootstrap.sh's install_file, downloading $body, with $extra shell run first.
     *
     * @return array{output: list<string>, status: int}
     */
    private function bootstrapInstall(string $body, string $dest, string $marker = '', string $extra = ''): array
    {
        file_put_contents($this->dir . '/download', $body);
        $script = "RAW_BASE=https://example.invalid\n"
            . "print() { echo \"\$1: \$2\"; }\n"
            . 'fetch() { cp ' . escapeshellarg($this->dir . '/download') . " \"\$2\"; }\n"
            . $extra . "\n"
            . self::function('scripts/bootstrap.sh', 'install_file')
            . 'install_file scripts/x.sh ' . escapeshellarg($dest) . ' 0755 ' . escapeshellarg($marker) . "\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        return ['output' => $output, 'status' => $status];
    }

    /** @return list<string> */
    private function filesIn(string $dir): array
    {
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    public function testBootstrapReplacesALinkedCommandWithoutWritingThroughIt(): void
    {
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/in-the-install', "#!/bin/bash\necho install\n");
        symlink($this->dir . '/in-the-install', $this->dir . '/bin/intelis');

        $run = $this->bootstrapInstall("#!/bin/bash\necho new\n", $this->dir . '/bin/intelis');

        $this->assertSame(0, $run['status'], implode("\n", $run['output']));
        $this->assertFalse(is_link($this->dir . '/bin/intelis'));
        $this->assertSame("#!/bin/bash\necho new\n", file_get_contents($this->dir . '/bin/intelis'));
        $this->assertSame("#!/bin/bash\necho install\n", file_get_contents($this->dir . '/in-the-install'));
        clearstatcache();
        $this->assertSame('755', substr(sprintf('%o', fileperms($this->dir . '/bin/intelis')), -3));
        $this->assertSame(['intelis'], $this->filesIn($this->dir . '/bin'));
    }

    /** A copy that cannot be put in place leaves the working one, and nothing else, behind. */
    public function testBootstrapKeepsTheWorkingCommandWhenTheNewOneCannotBeInstalled(): void
    {
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/intelis-restore', "#!/bin/bash\necho working\n");

        foreach (
            [
                'the move fails' => ["#!/bin/bash\necho new\n", '', 'mv() { return 1; }'],
                'not a script' => ["<html>portal</html>\n", '', ''],
                'empty' => ['', '', ''],
                'not the file asked for' => ["#!/bin/bash\necho new\n", '^ask_choice()', ''],
            ] as $case => [$body, $marker, $extra]
        ) {
            $run = $this->bootstrapInstall($body, $this->dir . '/bin/intelis-restore', $marker, $extra);

            $this->assertSame(1, $run['status'], $case);
            $this->assertStringStartsWith('error: ', $run['output'][0] ?? '', $case);
            $this->assertSame(
                "#!/bin/bash\necho working\n",
                file_get_contents($this->dir . '/bin/intelis-restore'),
                $case
            );
            $this->assertSame(['intelis-restore'], $this->filesIn($this->dir . '/bin'), $case);
        }
    }

    /** The container's entrypoint runs as root: it loads root's copy, never the app's. */
    public function testTheContainerEntrypointLoadsRootsOwnCopy(): void
    {
        $root = dirname(__DIR__, 3);
        $entrypoint = (string) file_get_contents("$root/docker/entrypoint.sh");
        $dockerfile = (string) file_get_contents("$root/Dockerfile");

        // Every load in the code, standalone or inside another command
        $code = (string) preg_replace('/(^|\s)#.*$/m', '$1', $entrypoint);
        // A load names a path or a variable; "source" in a sentence does not
        preg_match_all('/(?<![\w\/.-])(?:source|\.)\s+["\']?([\/$][^\s;"\')]*)/', $code, $sources);
        $this->assertSame(['/usr/local/lib/intelis/shared-functions.sh'], $sources[1]);
        $this->assertStringContainsString(
            "COPY --chown=root:root ./scripts/shared-functions.sh /usr/local/lib/intelis/shared-functions.sh\n"
                . 'RUN chmod 0755 /usr/local/lib/intelis && chmod 0644 /usr/local/lib/intelis/shared-functions.sh',
            $dockerfile
        );
    }

    /** Every place that picks a file for root to run checks it first. */
    public function testEveryInstalledCopyRootRunsIsCheckedFirst(): void
    {
        $locate = self::function('intelis', 'locate_script');
        $this->assertStringContainsString('if root_only_file "/usr/local/bin/${installed}"; then', $locate);
        $update = self::function('intelis', 'cmd_update');
        $this->assertStringContainsString('if root_only_file "$updater"; then', $update);

        $ownerCheck = 'found="$(find "$installed" -maxdepth 0'
            . ' \( ! -user 0 -o -perm -g+w -o -perm -o+w \) -print 2>/dev/null)" || found=x';
        foreach (['locate_host_setup', 'locate_database_doctor'] as $name) {
            $doctor = self::function('scripts/intelis-doctor.sh', $name);
            $this->assertStringContainsString($ownerCheck, $doctor, $name);
            $this->assertStringContainsString('[ ! -L "$installed" ]', $doctor, $name);
            $this->assertStringContainsString('if [ -z "$found" ]; then', $doctor, $name);
        }
    }

    /** A rejected mirror that cannot be removed is not handed to git. */
    public function testAMirrorThatCannotBeRemovedIsNotUsed(): void
    {
        self::skipAsRoot();
        mkdir($this->dir . '/mirror/.git', 0755, true);
        file_put_contents($this->dir . '/mirror/composer.json', '{}');
        chmod($this->dir . '/mirror', 0555);

        try {
            $run = $this->fetch('return 1');
        } finally {
            chmod($this->dir . '/mirror', 0755);
        }

        $this->assertStringContainsString('using the tarball', $run['output']);
        $this->assertStringNotContainsString('run_git', $run['calls'], $run['output']);
        $this->assertStringContainsString('download', $run['calls']);
    }
}
