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
        $setup = (string) file_get_contents($root . 'setup.sh');
        $kept = strpos(
            $setup,
            "\ncp \"\$temp_dir/intelis-master/intelis\" \"\$temp_dir/intelis-command\""
                . " || rm -f \"\$temp_dir/intelis-command\"\n"
        );
        $this->assertIsInt($kept);
        $this->assertSame(1, substr_count($setup, "\nrm -rf \"\$temp_dir/intelis-master/\"\n"));
        $this->assertLessThan(
            strpos($setup, "\nrm -rf \"\$temp_dir/intelis-master/\"\n"),
            $kept,
            'Setup keeps the downloaded script before it deletes the download.'
        );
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
        $this->assertSame(1, preg_match_all('/^\s*sudo -u www-data php "\$script_path"/m', $upgrade));
        // Root opens no log in the installation either: www-data could have put a link there
        $this->assertStringContainsString(
            'nohup sudo -u www-data sh -c \'exec php "$1" >>"$2" 2>&1\' sh "$script_path" "$bg_log"',
            $upgrade
        );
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

    public function testTheSameInstallIsChosenWhicheverIsUpdated(): void
    {
        $training = $this->makeInstall('lab-training');
        $vlsm = $this->makeInstall('vlsm');
        $env = ['INTELIS_WWW_ROOT' => $this->dir . '/www'];

        foreach ([$training, $this->install, $vlsm, $training] as $updated) {
            $this->assertSame('rc=0', $this->installCommand($updated, '', '', $env));
            $this->assertSame($vlsm, $this->pinnedTo(), "Updating $updated leaves the command on vlsm.");
        }
    }

    public function testIntelisComesBeforeVlsm(): void
    {
        $this->makeInstall('vlsm');
        $intelis = $this->makeInstall('intelis');

        $this->installCommand($this->install, '', '', ['INTELIS_WWW_ROOT' => $this->dir . '/www']);

        $this->assertSame($intelis, $this->pinnedTo());
    }

    public function testTrainingCopiesAndKeptCopiesComeLast(): void
    {
        $env = ['INTELIS_WWW_ROOT' => $this->dir . '/www'];
        exec('rm -rf ' . escapeshellarg($this->install));
        $training = $this->makeInstall('a-Training');
        $this->makeInstall('b-20261201-101010');
        $this->makeInstall('c_DEMO');
        $this->makeInstall('test');

        $this->installCommand($training, '', '', $env);
        $this->assertSame($training, $this->pinnedTo(), 'With only spares, the first spare.');

        $main = $this->makeInstall('mainlab');
        $this->installCommand($training, '', '', $env);
        $this->assertSame($main, $this->pinnedTo(), 'Any other installation comes first.');

        $this->makeInstall('mainlab-backup');
        $this->installCommand($training, '', '', $env);
        $this->assertSame($main, $this->pinnedTo(), 'Then in name order.');
    }

    public function testTheSavedChoiceComesFirst(): void
    {
        $training = $this->makeInstall('lab-training');
        $this->makeInstall('vlsm');
        $choice = $this->dir . '/primary';
        file_put_contents($choice, $training . "\n");
        $env = ['INTELIS_WWW_ROOT' => $this->dir . '/www', 'INTELIS_PRIMARY_FILE' => $choice];

        $this->installCommand($this->install, '', '', $env);

        $this->assertSame($training, $this->pinnedTo());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableChoices(): iterable
    {
        yield 'a folder that is not an installation' => ['/var/empty'];
        yield 'an empty file' => [''];
        yield 'a link to a file naming an installation' => ['link'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableChoices')]
    public function testAnUnusableSavedChoiceFallsBackToTheDefault(string $content): void
    {
        $vlsm = $this->makeInstall('vlsm');
        $choice = $this->dir . '/primary';
        if ($content === 'link') {
            file_put_contents($this->dir . '/elsewhere', $this->install . "\n");
            symlink($this->dir . '/elsewhere', $choice);
        } else {
            file_put_contents($choice, $content);
        }
        $env = ['INTELIS_WWW_ROOT' => $this->dir . '/www', 'INTELIS_PRIMARY_FILE' => $choice];

        $this->assertSame('rc=0', $this->installCommand($this->install, '', '', $env));

        $this->assertSame($vlsm, $this->pinnedTo());
    }

    /**
     * An older release cannot pin, so updating another installation must
     * not move the primary's link onto that installation.
     */
    public function testAnOlderScriptLeavesTheLinkOfAnotherPrimary(): void
    {
        $vlsm = $this->makeInstall('vlsm');
        copy(dirname(__DIR__, 3) . '/intelis', $vlsm . '/intelis');
        symlink($vlsm . '/intelis', $this->target);
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\necho older\n");

        $this->assertSame(
            'rc=0',
            $this->installCommand($this->install, '', '', ['INTELIS_WWW_ROOT' => $this->dir . '/www'])
        );

        $this->assertSame($vlsm . '/intelis', readlink($this->target));
    }

    public function testAnOlderScriptReplacesALinkThatLeadsNowhere(): void
    {
        $this->makeInstall('vlsm');
        symlink($this->dir . '/www/gone/intelis', $this->target);
        file_put_contents($this->install . '/intelis', "#!/usr/bin/env bash\necho older\n");

        $this->assertSame(
            'rc=0',
            $this->installCommand($this->install, '', '', ['INTELIS_WWW_ROOT' => $this->dir . '/www'])
        );

        $this->assertSame($this->install . '/intelis', readlink($this->target));
    }

    public function testPrimaryRepinsTheCommandAndSavesTheChoice(): void
    {
        $vlsm = $this->makeInstall('vlsm');
        $this->installCommand($this->install);
        $script = (string) file_get_contents($this->target);
        symlink($vlsm, $this->dir . '/www/current');

        $out = $this->runPrimary($this->dir . '/www/current');

        $this->assertStringContainsString('rc=0', $out);
        $this->assertSame($vlsm, $this->pinnedTo(), 'The link is resolved to the installation.');
        $this->assertSame($vlsm . "\n", file_get_contents($this->dir . '/primary'));
        $this->assertSame(
            str_replace("INSTALLED_APP_DIR=\"{$this->install}\"", "INSTALLED_APP_DIR=\"$vlsm\"", $script),
            file_get_contents($this->target),
            'Only the pinned line changes.'
        );
        clearstatcache();
        $this->assertSame(0755, fileperms($this->target) & 0777);
        $this->assertSame(0644, fileperms($this->dir . '/primary') & 0777);

        $this->installCommand($this->install, '', '', [
            'INTELIS_WWW_ROOT' => $this->dir . '/www',
            'INTELIS_PRIMARY_FILE' => $this->dir . '/primary',
        ]);
        $this->assertSame($vlsm, $this->pinnedTo(), 'The next update keeps the choice.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedPrimaries(): iterable
    {
        yield 'not an installation' => ['/var/empty'];
        yield 'missing' => ['/no/such/folder'];
        yield 'a quote in the path' => ['www/la"b'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedPrimaries')]
    public function testPrimaryRefusesWhatIsNotAnInstallation(string $path): void
    {
        if (str_starts_with($path, 'www/')) {
            $path = $this->makeInstall(substr($path, 4));
        }
        $this->installCommand($this->install);
        $before = (string) file_get_contents($this->target);

        $out = $this->runPrimary($path);

        $this->assertStringContainsString('rc=1', $out);
        $this->assertSame($before, file_get_contents($this->target));
        $this->assertFileDoesNotExist($this->dir . '/primary');
    }

    public function testPrimaryWithoutAFolderShowsTheInstallation(): void
    {
        $this->installCommand($this->install);

        $out = $this->runPrimary('');

        $this->assertStringContainsString("intelis acts on {$this->install}", $out);
        $this->assertStringNotContainsString('no longer', $out);
        $this->assertStringContainsString('rc=0', $out);
    }

    public function testPrimaryReportsAnInstallationThatIsGone(): void
    {
        $this->installCommand($this->install);
        exec('rm -rf ' . escapeshellarg($this->install));
        $other = $this->makeInstall('other');

        $out = $this->runPrimary('');

        $this->assertStringContainsString("{$this->install}, which is no longer an installation", $out);
        $this->assertStringContainsString("intelis acts on $other\n", $out);
        $this->assertStringEndsWith('rc=0', $out);
    }

    public function testPrimaryRunsWhenNoInstallationIsLeft(): void
    {
        $this->installCommand($this->install);
        exec('rm -rf ' . escapeshellarg($this->install));

        $out = $this->runPrimary('');

        $this->assertStringContainsString("{$this->install}, which is no longer an installation", $out);
        $this->assertStringContainsString("No InteLIS installation found under {$this->dir}/www", $out);

        // An installation outside the folder searched, so nothing is found
        // until the command is set to it.
        $elsewhere = $this->dir . '/srv/lab';
        mkdir($elsewhere . '/public', 0777, true);
        mkdir($elsewhere . '/configs');
        file_put_contents($elsewhere . '/composer.json', '{}');
        touch($elsewhere . '/configs/config.production.php');
        $this->assertStringEndsWith('rc=0', $this->runPrimary($elsewhere));
        $this->assertSame($elsewhere, $this->pinnedTo());
        $this->assertStringContainsString("intelis acts on $elsewhere", $this->runPrimary(''));
    }

    private function makeInstall(string $name): string
    {
        $path = $this->dir . '/www/' . $name;
        mkdir($path . '/public', 0777, true);
        mkdir($path . '/configs');
        file_put_contents($path . '/composer.json', '{}');
        touch($path . '/configs/config.production.php');
        return $path;
    }

    private function pinnedTo(): string
    {
        $found = preg_match('/^INSTALLED_APP_DIR="(.*)"$/m', (string) file_get_contents($this->target), $match);
        self::assertSame(1, $found, 'The command holds an INSTALLED_APP_DIR line.');
        return $match[1];
    }

    /**
     * Run `intelis primary` from the installed command as root, through its
     * dispatcher, from a folder that is not an installation.
     */
    private function runPrimary(string $path): string
    {
        if (!is_file($this->dir . '/stub/id')) {
            file_put_contents(
                $this->dir . '/stub/id',
                "#!/bin/bash\nif [ \"\$1\" = -u ]; then echo 0; else /usr/bin/id \"\$@\"; fi\n"
            );
            chmod($this->dir . '/stub/id', 0755);
        }
        $command = 'cd ' . escapeshellarg($this->dir)
            . ' && PATH=' . escapeshellarg($this->dir . '/stub') . ':"$PATH"'
            . ' INTELIS_PRIMARY_FILE=' . escapeshellarg($this->dir . '/primary')
            . ' INTELIS_COMMAND_TARGET=' . escapeshellarg($this->target)
            . ' INTELIS_WWW_ROOT=' . escapeshellarg($this->dir . '/www')
            . ' bash ' . escapeshellarg($this->target) . ' primary'
            . ($path === '' ? '' : ' ' . escapeshellarg($path)) . '; echo "rc=$?"';
        exec('bash -c ' . escapeshellarg($command) . ' 2>&1', $output);
        return implode("\n", $output);
    }

    /**
     * Run install_intelis_command. $env sets INTELIS_WWW_ROOT and
     * INTELIS_PRIMARY_FILE: by default an empty folder and no saved choice, so
     * the primary is the installation being installed.
     *
     * @param array<string, string> $env
     */
    private function installCommand(
        string $path,
        string $source = '',
        string $pathPrefix = '',
        array $env = []
    ): string {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $functions = '';
        foreach (
            ['intelis_looks_like_install', 'intelis_chosen_primary', 'intelis_choose_primary',
                'install_intelis_command'] as $name
        ) {
            self::assertSame(
                1,
                preg_match('/^' . $name . '\(\) \{\n.*?^\}\n/ms', $shared, $match),
                "$name is defined in shared-functions.sh."
            );
            $functions .= $match[0];
        }
        if ($source === '' && !is_file($path . '/intelis')) {
            $source = dirname(__DIR__, 3) . '/intelis';
        }
        $env += [
            'INTELIS_WWW_ROOT' => $this->dir . '/no-installs',
            'INTELIS_PRIMARY_FILE' => $this->dir . '/no-choice',
        ];
        $assignments = '';
        foreach ($env as $name => $value) {
            $assignments .= $name . '=' . escapeshellarg($value) . ' ';
        }
        $script = ($pathPrefix === '' ? '' : 'PATH=' . escapeshellarg($pathPrefix) . ':"$PATH"' . "\n")
            . 'print() { :; }' . "\n" . $functions
            . $assignments . 'INTELIS_COMMAND_TARGET=' . escapeshellarg($this->target)
            . ' install_intelis_command ' . escapeshellarg($path)
            . ($source === '' ? '' : ' ' . escapeshellarg($source)) . '; echo "rc=$?"';
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return (string) end($output);
    }
}
