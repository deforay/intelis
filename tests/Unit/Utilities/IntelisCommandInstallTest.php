<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * install_intelis_command in scripts/shared-functions.sh, run through bash,
 * and the run-once step of scripts/upgrade.sh.
 *
 * /usr/local/bin/intelis was a symlink into the installation, and the web
 * server's account can write the installation. Anyone running code as that
 * account could change what the next `sudo intelis` ran as root. The upgrade
 * also ran the run-once scripts from the installation as root.
 */
final class IntelisCommandInstallTest extends TestCase
{
    private string $dir;
    private string $install;
    private string $target;

    protected function setUp(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'intelis-cmd');
        self::assertIsString($base);
        unlink($base);
        mkdir($base);
        $this->dir = (string) realpath($base);
        $this->install = $this->dir . '/www/lab';
        $this->target = $this->dir . '/bin/intelis';
        mkdir($this->install . '/public', 0777, true);
        mkdir($this->install . '/configs');
        mkdir($this->dir . '/bin');
        mkdir($this->dir . '/stub');
        file_put_contents($this->install . '/composer.json', '{}');
        touch($this->install . '/configs/config.production.php');
        copy(dirname(__DIR__, 3) . '/intelis', $this->install . '/intelis');
        file_put_contents(
            $this->dir . '/stub/composer',
            "#!/bin/bash\necho \"composer ran in \$(pwd): \$*\"\n"
        );
        chmod($this->dir . '/stub/composer', 0755);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheCommandIsACopyNotALinkIntoTheInstall(): void
    {
        symlink($this->install . '/intelis', $this->target);
        $before = (string) file_get_contents($this->install . '/intelis');

        $this->assertSame('rc=0', $this->installCommand($this->install));

        $this->assertFalse(is_link($this->target), 'The command is no longer a symlink.');
        $this->assertTrue(is_file($this->target));
        $this->assertSame(
            $before,
            file_get_contents($this->install . '/intelis'),
            'Installing never writes through the old symlink into the installation.'
        );
        $this->assertStringContainsString(
            "\nINSTALLED_APP_DIR=\"{$this->install}\"\n",
            (string) file_get_contents($this->target)
        );
        clearstatcache();
        $this->assertSame(0755, fileperms($this->target) & 0777, 'Only the owner can write the command.');
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->assertSame(0, fileowner($this->target));
        }
    }

    /**
     * The installation is writable by the web server's account by the time
     * the command is installed, so the copy comes from the download.
     */
    public function testTheCopyComesFromTheSourceGiven(): void
    {
        $trusted = $this->dir . '/download-intelis';
        copy($this->install . '/intelis', $trusted);
        file_put_contents($this->install . '/intelis', "#!/bin/bash\necho planted\n");

        $this->assertSame('rc=0', $this->installCommand($this->install, $trusted));

        $this->assertStringNotContainsString('planted', (string) file_get_contents($this->target));
        $this->assertStringContainsString(
            "\nINSTALLED_APP_DIR=\"{$this->install}\"\n",
            (string) file_get_contents($this->target)
        );
    }

    /** sed would read & in the path as the whole match. */
    public function testAPathWithAnAmpersandIsKeptAsItIs(): void
    {
        $path = $this->dir . '/www/lab&clinic';
        mkdir($path);
        copy($this->install . '/intelis', $path . '/intelis');

        $this->assertSame('rc=0', $this->installCommand($path));
        $this->assertStringContainsString(
            "\nINSTALLED_APP_DIR=\"{$path}\"\n",
            (string) file_get_contents($this->target)
        );
    }

    /**
     * A release from before the INSTALLED_APP_DIR line searches /var/www for
     * its installation and can pick another one, so it keeps its symlink.
     */
    public function testAnOlderScriptKeepsItsLink(): void
    {
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\necho older\n");

        $this->assertSame('rc=0', $this->installCommand($this->install));

        $this->assertTrue(is_link($this->target));
        $this->assertSame($this->install . '/intelis', readlink($this->target));
    }

    /**
     * An older release cannot pin the installation, so it must not swap a
     * root-owned copy back to a link the web server's account can change.
     */
    public function testAnOlderScriptKeepsARootOwnedCopy(): void
    {
        file_put_contents($this->target, "#!/bin/bash\necho protected\n");
        chmod($this->target, 0755);
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\necho older\n");

        $this->assertSame('rc=0', $this->installCommand($this->install));

        $this->assertFalse(is_link($this->target));
        $this->assertSame("#!/bin/bash\necho protected\n", file_get_contents($this->target));
    }

    /** A short copy that still parses runs and does nothing, so it is refused. */
    public function testAnOlderScriptCutShortInTheInstallIsNotLinked(): void
    {
        symlink('/nonexistent/old', $this->target);
        $download = $this->dir . '/download-intelis';
        file_put_contents($download, "#!/usr/bin/env bash\necho older\n");
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\n");

        $this->assertSame('rc=1', $this->installCommand($this->install, $download));
        $this->assertSame('/nonexistent/old', readlink($this->target));
    }

    /** @return array<string, array{string, int}> */
    public static function unusableCommands(): array
    {
        return [
            'empty, can run'          => ['', 0755],
            'has a script, cannot run' => ["#!/bin/bash\necho protected\n", 0644],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableCommands')]
    public function testAnUnusableRootOwnedFileIsKeptButReported(string $content, int $mode): void
    {
        file_put_contents($this->target, $content);
        chmod($this->target, $mode);
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\necho older\n");

        $this->assertSame('rc=1', $this->installCommand($this->install));
        $this->assertFalse(is_link($this->target));
        $this->assertSame($content, file_get_contents($this->target));
    }

    public function testAnUnfinishedOlderScriptIsNotLinked(): void
    {
        symlink('/nonexistent/old', $this->target);
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\nif true; then\n");

        $this->assertSame('rc=1', $this->installCommand($this->install));
        $this->assertSame('/nonexistent/old', readlink($this->target));
    }

    /** awk finished, but its copy is short: the command that was there stays. */
    public function testAShortCopyLeavesTheCommandAsItWas(): void
    {
        $this->stubAwk("printf '#!/usr/bin/env bash\\nINSTALLED_APP_DIR=\"%s\"\\n' \"\$INTELIS_APP_PATH\"\nexit 0");
        $this->assertCommandKeptAfterFailedCopy();
    }

    /** awk failed, though its copy looks whole: the command that was there stays. */
    public function testAFailedAwkLeavesTheCommandAsItWas(): void
    {
        $this->stubAwk('PATH="${PATH#*:}" awk "$@"' . "\nexit 1");
        $this->assertCommandKeptAfterFailedCopy();
    }

    /** Both callers copy the downloaded script, never the installation's. */
    public function testSetupAndUpgradeInstallFromTheDownload(): void
    {
        $root = dirname(__DIR__, 3) . '/scripts/';
        $this->assertSame(1, preg_match_all(
            '/^if install_intelis_command "\$\{lis_path\}" "\$\{temp_dir\}\/intelis-command"; then$/m',
            (string) file_get_contents($root . 'setup.sh')
        ));
        $this->assertSame(1, preg_match_all(
            '/^cp "\$temp_dir\/intelis-master\/intelis" "\$temp_dir\/intelis-command"'
                . ' \|\| rm -f "\$temp_dir\/intelis-command"\n'
                . 'rm -rf "\$temp_dir\/intelis-master\/"$/m',
            (string) file_get_contents($root . 'setup.sh')
        ), 'Setup keeps the downloaded script before it deletes the download.');
        $this->assertSame(1, preg_match_all(
            '/^\s+install_intelis_command "\$\{lis_path\}" "\$\{temp_dir\}\/intelis-master\/intelis" \|\| true$/m',
            (string) file_get_contents($root . 'upgrade.sh')
        ));
        $both = file_get_contents($root . 'setup.sh') . file_get_contents($root . 'upgrade.sh');
        $this->assertSame(2, preg_match_all('/install_intelis_command "/', $both));
    }

    /**
     * The copy lives outside the installation, so it cannot find it from its
     * own folder. On a machine with more than one installation it keeps
     * acting on the one it was installed for.
     */
    public function testTheCopyActsOnTheInstallItWasMadeFor(): void
    {
        $this->assertSame('rc=0', $this->installCommand($this->install));

        $command = 'cd ' . escapeshellarg($this->dir)
            . ' && PATH=' . escapeshellarg($this->dir . '/stub') . ':"$PATH"'
            . ' INTELIS_SCRIPTS_REF=' . str_repeat('a', 40)
            . ' ' . escapeshellarg($this->target) . ' something-else 2>&1';
        $output = (string) shell_exec($command);

        $this->assertStringContainsString("composer ran in {$this->install}: something-else", $output);
    }

    public function testAPathTheCommandCannotHoldIsRefused(): void
    {
        $path = $this->dir . '/www/lab$(id)';
        mkdir($path);
        copy($this->install . '/intelis', $path . '/intelis');

        $this->assertSame('rc=1', $this->installCommand($path));
        $this->assertFileDoesNotExist($this->target);
    }

    public function testUpgradeRunsTheRunOnceScriptsAsTheWebServerAccount(): void
    {
        $upgrade = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');

        $pending = '"\$\{lis_path\}\/bin\/run-once-pending\.php"';

        $this->assertDoesNotMatchRegularExpression('/^\s*(?:nohup\s+)?php\s+"\$script_path"/m', $upgrade);
        $this->assertDoesNotMatchRegularExpression('/\$\(php\s+' . $pending . '/', $upgrade);
        $this->assertSame(2, preg_match_all('/sudo -u www-data php "\$script_path"/', $upgrade));
        $this->assertSame(1, preg_match_all('/sudo -u www-data php ' . $pending . '/', $upgrade));
    }

    private function stubAwk(string $body): void
    {
        file_put_contents($this->dir . '/stub/awk', "#!/bin/bash\n" . $body . "\n");
        chmod($this->dir . '/stub/awk', 0755);
    }

    private function assertCommandKeptAfterFailedCopy(): void
    {
        file_put_contents($this->target, "#!/bin/bash\necho working\n");

        $this->assertSame('rc=1', $this->installCommand($this->install, '', $this->dir . '/stub'));
        $this->assertSame("#!/bin/bash\necho working\n", file_get_contents($this->target));
    }

    private function installCommand(string $path, string $source = '', string $pathPrefix = ''): string
    {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        self::assertSame(
            1,
            preg_match('/^install_intelis_command\(\) \{\n.*?^\}\n/ms', $shared, $match),
            'install_intelis_command is defined in shared-functions.sh.'
        );
        $script = ($pathPrefix === '' ? '' : 'PATH=' . escapeshellarg($pathPrefix) . ':"$PATH"' . "\n")
            . 'print() { :; }' . "\n" . $match[0]
            . 'INTELIS_COMMAND_TARGET=' . escapeshellarg($this->target)
            . ' install_intelis_command ' . escapeshellarg($path)
            . ($source === '' ? '' : ' ' . escapeshellarg($source)) . '; echo "rc=$?"';
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return (string) end($output);
    }
}
