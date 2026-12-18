<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * The intelis command run as root, through bash with stub commands.
 *
 * The installation is writable by the web server's account. Code from it run
 * as root gives whoever can write it root: `sudo intelis <anything>` used to
 * run composer, and with it the application, as root. Root's own work on the
 * installation, giving folders back to the web server's account, must not
 * follow a symlink that account put there.
 */
final class IntelisRootRunsNoAppCodeTest extends TestCase
{
    private const PROVISION_AS_WWW = '-u www-data env INTELIS_WEB_ACCOUNT=www-data composer provision';

    private string $dir;
    private string $app;

    protected function setUp(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'intelis-root');
        self::assertIsString($base);
        unlink($base);
        mkdir($base);
        $this->dir = (string) realpath($base);
        $this->app = $this->dir . '/app';
        mkdir($this->app . '/var/cache', 0777, true);
        mkdir($this->dir . '/outside/cache', 0777, true);
        mkdir($this->dir . '/stub');
        foreach (['sudo', 'chown', 'composer'] as $name) {
            file_put_contents(
                "{$this->dir}/stub/{$name}",
                "#!/bin/bash\necho \"{$name} in \$(pwd -P): \$*\" >> " . escapeshellarg($this->dir . '/log') . "\n"
            );
            chmod("{$this->dir}/stub/{$name}", 0755);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testThePassthroughRunsAsTheWebServerAccount(): void
    {
        $this->asRoot('run_passthrough sync-sts');

        $this->assertSame(["sudo in {$this->app}: -u www-data composer sync-sts"], $this->log());
    }

    /** Root gives the folders back, and only then does provision's PHP run, as the web server account. */
    public function testProvisionRunsItsPhpAsTheWebServerAccount(): void
    {
        $this->asRoot('cmd_provision');

        $log = $this->log();
        $this->assertSame("sudo in {$this->app}: " . self::PROVISION_AS_WWW, end($log));
        $this->assertContains("chown in {$this->app}: -h www-data:www-data -- var", $log);
        $this->assertContains("chown in {$this->app}/var: -R -h -P www-data:www-data -- cache", $log);
        $this->assertSame([], preg_grep('/^composer /', $log), 'Composer never runs as root.');
    }

    public function testADryRunChangesNoOwnership(): void
    {
        $this->asRoot('cmd_provision --dry-run');

        $this->assertSame(
            ["sudo in {$this->app}: " . self::PROVISION_AS_WWW . " --dry-run"],
            $this->log()
        );
    }

    /**
     * A root composer run leaves var/cache owned by root, and web_user reads
     * var/cache first. The account still comes from the rest of the tree.
     */
    public function testARootOwnedCacheStillFindsTheAccount(): void
    {
        $this->asRoot(
            'cmd_provision; run_passthrough sync-sts',
            'web_user() { return 1; }; runtime_owner() { printf apache; }'
        );

        $log = $this->log();
        $this->assertContains(
            "sudo in {$this->app}: -u apache env INTELIS_WEB_ACCOUNT=apache composer provision",
            $log
        );
        $this->assertContains("sudo in {$this->app}: -u apache composer sync-sts", $log);
        $this->assertSame([], preg_grep('/^composer /', $log), 'Composer never runs as root.');
    }

    /**
     * chown keeps the key's mode, and a key readable by others is refused.
     * provision deletes a key the account does not own, and the application
     * makes a new one with mode 0600.
     */
    public function testRootLeavesTheSigningKeyToProvision(): void
    {
        touch($this->app . '/var/download-signing.key');

        $this->asRoot('cmd_provision');

        $log = $this->log();
        $this->assertSame([], preg_grep('/download-signing\.key/', $log));
        $this->assertSame(
            [],
            preg_grep('#^chown in ' . preg_quote($this->app, '#') . ': -R .* -- var$#', $log),
            'No recursive chown covers var/, which holds the key.'
        );
    }

    /** @return array<string, array{string, string}> */
    public static function webAccounts(): array
    {
        return [
            'named by intelis' => ['apache', 'apache'],
            'not named'        => ['', 'www-data'],
            'not an account'   => ['root;id', 'www-data'],
            'trailing newline' => ["apache\n", 'www-data'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('webAccounts')]
    public function testProvisionUsesTheAccountIntelisFound(string $named, string $expected): void
    {
        // The code without its comments, so a line commented out does not count.
        $provision = '';
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/bin/provision.php')) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $provision .= is_array($token) ? $token[1] : $token;
        }
        $this->assertSame(
            ['$webGroup = provision_web_account();'],
            array_values(array_map('trim', preg_grep('/\$webGroup\s*=[^=]/', explode("\n", $provision)) ?: [])),
            'provision takes its web server account from provision_web_account() and nowhere else.'
        );
        // provision needs a database to start, so it cannot run here: check it
        // loads the function before it calls it.
        $loads = strpos($provision, "require_once __DIR__ . '/lib/web-account.php';");
        $this->assertIsInt($loads, 'provision loads bin/lib/web-account.php.');
        $this->assertLessThan(strpos($provision, '$webGroup = provision_web_account();'), $loads);
        require_once dirname(__DIR__, 3) . '/bin/lib/web-account.php';
        $before = getenv('INTELIS_WEB_ACCOUNT');
        putenv($named === '' ? 'INTELIS_WEB_ACCOUNT' : "INTELIS_WEB_ACCOUNT={$named}");
        try {
            $this->assertSame($expected, provision_web_account());
        } finally {
            putenv($before === false ? 'INTELIS_WEB_ACCOUNT' : "INTELIS_WEB_ACCOUNT={$before}");
        }
    }

    /** A symlinked parent would have root chown a folder outside the installation. */
    public function testASymlinkedParentFolderIsNotFollowed(): void
    {
        rename($this->app . '/var', $this->dir . '/var.real');
        symlink($this->dir . '/outside', $this->app . '/var');

        $output = $this->asRoot('own_runtime_path www-data recursive var/cache');

        $this->assertSame([], $this->log());
        $this->assertStringContainsString('Could not give var/cache to www-data', $output);
    }

    /** chown -h changes the symlink itself, never what it points at. */
    public function testASymlinkedFolderIsChangedAsALink(): void
    {
        exec('rm -rf ' . escapeshellarg($this->app . '/var/cache'));
        symlink($this->dir . '/outside/cache', $this->app . '/var/cache');

        $this->asRoot('own_runtime_path www-data recursive var/cache');

        $this->assertSame(["chown in {$this->app}/var: -h www-data:www-data -- cache"], $this->log());
    }

    public function testInterfaceSetupStillRunsAsRoot(): void
    {
        $intelis = (string) file_get_contents(dirname(__DIR__, 3) . '/intelis');

        $this->assertMatchesRegularExpression(
            '/setup\|--setup\|config\|configure\) shift; run_composer interface-setup/',
            $intelis
        );
        $this->assertMatchesRegularExpression('/\*\)\s+run_passthrough interface "\$@" ;;/', $intelis);
        $this->assertMatchesRegularExpression('/^    \*\)\s+run_passthrough "\$command" "\$@" ;;$/m', $intelis);
        $this->assertMatchesRegularExpression('/^    composer\)\s+run_passthrough "\$@" ;;$/m', $intelis);
    }

    /** @return list<string> */
    private function log(): array
    {
        $file = $this->dir . '/log';
        return is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /** Run $calls with the intelis functions, as if root, with www-data as the web server account. */
    private function asRoot(
        string $calls,
        string $accounts = 'web_user() { printf www-data; }; runtime_owner() { printf www-data; }'
    ): string {
        $intelis = (string) file_get_contents(dirname(__DIR__, 3) . '/intelis');
        $functions = '';
        foreach (
            ['own_runtime_path', 'root_runner', 'run_passthrough', 'run_composer', 'reclaim_runtime_ownership',
                'cmd_provision', 'run_app_composer'] as $name
        ) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}\n/ms', $intelis, $match), $name);
            $functions .= $match[0];
        }
        self::assertSame(1, preg_match('/^PROVISION_ONCE=.*\nPROVISION_RECURSIVE=.*\n/m', $intelis, $lists));

        $script = 'PATH=' . escapeshellarg($this->dir . '/stub') . ':"$PATH"' . "\n"
            . 'id() { if [ "$*" = "-u" ]; then echo 0; else command id "$@"; fi; }' . "\n"
            . $accounts . "\n"
            . 'warning() { echo "warning: $*"; }; info() { :; }; notice_sudo() { :; }' . "\n"
            . 'APP_DIR=' . escapeshellarg($this->app) . "\n"
            . $lists[0] . $functions
            . 'cd / && ' . $calls . "\n";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output);
        return implode("\n", $output);
    }
}
