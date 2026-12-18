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
            . ' bash ' . escapeshellarg($this->target) . ' something-else 2>&1';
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

    private function installCommand(string $path): string
    {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        self::assertSame(
            1,
            preg_match('/^install_intelis_command\(\) \{\n.*?^\}\n/ms', $shared, $match),
            'install_intelis_command is defined in shared-functions.sh.'
        );
        $script = 'print() { :; }' . "\n" . $match[0]
            . 'INTELIS_COMMAND_TARGET=' . escapeshellarg($this->target)
            . ' install_intelis_command ' . escapeshellarg($path) . '; echo "rc=$?"';
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return (string) end($output);
    }
}
