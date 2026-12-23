<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * `sudo intelis interface setup` and `migrate`, through bash with stub commands.
 *
 * The wizard used to run as root, from the installation the web server's
 * account can write. It now runs as that account. Root does the few steps that
 * need it, and only those it can check: read access to a tool database it
 * found itself, and a firewall rule with a checked address and port.
 */
final class IntelisInterfaceSetupTest extends TestCase
{
    private string $dir;
    private string $app;
    private string $toolDb;

    protected function setUp(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'intelis-iface');
        self::assertIsString($base);
        unlink($base);
        mkdir($base);
        $this->dir = (string) realpath($base);
        $this->app = $this->dir . '/app';
        mkdir($this->app);
        mkdir($this->dir . '/home/op/.config/vlsm-interfacing', 0777, true);
        $this->toolDb = $this->dir . '/home/op/.config/vlsm-interfacing/interface.db';
        touch($this->toolDb);
        mkdir($this->dir . '/stub');
        $log = escapeshellarg($this->dir . '/log');
        // `sudo -u <account> sh -c` asks whether the account can use the database:
        // no, until both the file and its folder were shared for writing.
        $this->stub('sudo', "echo \"sudo: \$*\" >> {$log}\n"
            . 'if [ "$3" = sh ]; then [ "$(grep -cE "^setfacl: .*:rwx?," ' . $log . ')" -ge 2 ]; exit $?; fi');
        $this->stub('setfacl', 'exit 1');
        $this->stub('stat', 'echo operator');
        $this->stub('ufw', "echo \"ufw: \$*\" >> {$log}");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheWizardRunsAsTheWebServerAccount(): void
    {
        $this->asRoot('cmd_interface_setup');

        $sudo = preg_grep('/^sudo: -u www-data env /', $this->log());
        $this->assertCount(1, $sudo);
        $line = (string) reset($sudo);
        $this->assertStringContainsString('INTELIS_PRIVILEGED_REQUESTS=', $line);
        $this->assertStringContainsString('INTELIS_INTERFACE_DB_FOUND=' . $this->toolDb, $line);
        $this->assertStringEndsWith('composer interface-setup', $line);
    }

    public function testMigrateRunsAsTheWebServerAccount(): void
    {
        $intelis = $this->intelis();

        $this->assertMatchesRegularExpression(
            '/migrate\)\s+shift; run_passthrough interface-migrate "\$@" ;;/',
            $intelis
        );
        $this->assertMatchesRegularExpression('/configure\) shift; cmd_interface_setup "\$@" ;;/', $intelis);
    }

    public function testAccessIsGrantedOnAFileRootFound(): void
    {
        touch($this->toolDb . '-wal');
        $output = $this->apply("grant-read\t{$this->toolDb}\n");

        $log = $this->log();
        $this->assertContains("setfacl: {$this->dir}/home/op/.config u:www-data:x", $log);
        $this->assertContains("setfacl: {$this->dir} u:www-data:x", $log);
        // SQLite writes next to the file even to read it. The tool keeps its own access.
        $owner = 'operator';
        $folder = dirname($this->toolDb);
        $this->assertSame([
            "setfacl: {$this->toolDb} u:www-data:rw,u:{$owner}:rw",
            "setfacl: {$this->toolDb}-wal u:www-data:rw,u:{$owner}:rw",
            "setfacl: {$folder} u:www-data:rwx,d:u:www-data:rw,d:u:{$owner}:rw",
        ], array_slice(array_values(preg_grep('/^setfacl: /', $log) ?: []), 0, 3));
        $this->assertStringContainsString('ok: www-data can use', $output);
    }

    /** @return array<string, array{string}> */
    public static function refusedRequests(): array
    {
        return [
            'a file root did not find' => ["grant-read\tOTHER\n"],
            'an extra field'           => ["grant-read\tTOOLDB\textra\n"],
            'a command as the address' => ["ufw-allow\tany;id\t3306\n"],
            'an octet over 255'        => ["ufw-allow\t10.0.0.256\t3306\n"],
            'a network too wide'       => ["ufw-allow\t10.0.0.0/33\t3306\n"],
            'a port too high'          => ["ufw-allow\t10.0.0.5\t70000\n"],
            'port zero'                => ["ufw-allow\t10.0.0.5\t0\n"],
            'an extra field on a rule' => ["ufw-allow\t10.0.0.5\t3306\tx\n"],
            'something else'           => ["run\trm -rf /\n"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedRequests')]
    public function testARequestThatDoesNotCheckOutChangesNothing(string $requests): void
    {
        $other = $this->dir . '/other.db';
        touch($other);
        $output = $this->apply(str_replace(['TOOLDB', 'OTHER'], [$this->toolDb, $other], $requests));

        $this->assertSame([], preg_grep('/^(setfacl|ufw): /', $this->log()));
        $this->assertStringContainsString('Nothing was changed', $output);
    }

    /** Whoever can write the folder of a tool that runs as root can become root. */
    #[TestWith(['*.db'])]
    #[TestWith(['*'])]
    public function testTheFolderOfAToolThatRunsAsRootIsNotShared(string $ofRoot): void
    {
        $others = $ofRoot === '*' ? '*.db) echo operator ;; ' : '';
        $this->stub('stat', 'case "${!#}" in ' . $others . $ofRoot . ') echo root ;; *) echo operator ;; esac');
        $output = $this->apply("grant-read\t{$this->toolDb}\n");

        $this->assertSame([], preg_grep('/^setfacl: /', $this->log()));
        $this->assertStringContainsString('Nothing was changed', $output);
    }

    /** A symlink at the path the wizard names is not the file root found. */
    public function testASymlinkInPlaceOfTheFileIsRefused(): void
    {
        unlink($this->toolDb);
        symlink('/etc/passwd', $this->toolDb);

        $this->apply("grant-read\t{$this->toolDb}\n", $this->toolDb);

        $this->assertSame([], preg_grep('/^setfacl: /', $this->log()));
    }

    /** @return array<string, array{string}> */
    public static function firewallSources(): array
    {
        return ['any address' => ['any'], 'one address' => ['10.0.0.5'], 'a network' => ['10.0.0.0/24']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('firewallSources')]
    public function testAFirewallRuleIsAddedAsChecked(string $from): void
    {
        $this->apply("ufw-allow\t{$from}\t3306\n");

        $this->assertSame(["ufw: allow from {$from} to any port 3306 proto tcp"], $this->log());
    }

    /** @return array<string, array{string}> */
    public static function operatorAnswers(): array
    {
        return ['no to both' => ["n\nn\n"], 'nothing typed' => [''], 'Enter, the default' => ["\n\n"]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('operatorAnswers')]
    public function testNothingHappensUnlessTheOperatorSaysYes(string $answers): void
    {
        $this->apply("grant-read\t{$this->toolDb}\nufw-allow\t10.0.0.5\t3306\n", null, $answers);

        $this->assertSame([], preg_grep('/^(setfacl|ufw): /', $this->log()));
    }

    /** The wizard writes the requests. It must not be what answers yes to them. */
    public function testTheRequestFileCannotAnswerItsOwnQuestions(): void
    {
        $this->apply("ufw-allow\t10.0.0.5\t3306\ny\ny\ny\n", null, '');

        $this->assertSame([], preg_grep('/^ufw: /', $this->log()));
    }

    public function testEachRequestGetsItsOwnAnswer(): void
    {
        $this->apply("ufw-allow\t10.0.0.5\t3306\nufw-allow\t10.0.0.6\t3306\n", null, "n\ny\n");

        $this->assertSame(['ufw: allow from 10.0.0.6 to any port 3306 proto tcp'], $this->log());
    }

    private function stub(string $name, string $body): void
    {
        file_put_contents("{$this->dir}/stub/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/stub/{$name}", 0755);
    }

    /** @return list<string> */
    private function log(): array
    {
        $file = $this->dir . '/log';
        return is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    private function intelis(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/intelis');
    }

    /**
     * Run apply_interface_requests on $requests, with the tool database as
     * what root found, and $answers as what the operator types.
     */
    private function apply(string $requests, ?string $found = null, string $answers = "y\ny\ny\n"): string
    {
        $file = $this->dir . '/requests';
        file_put_contents($file, $requests);
        return $this->asRoot(
            'apply_interface_requests www-data ' . escapeshellarg($file) . ' '
                . escapeshellarg($found ?? $this->toolDb),
            $answers
        );
    }

    private function asRoot(string $calls, string $answers = ''): string
    {
        $intelis = $this->intelis();
        $functions = '';
        foreach (
            ['cmd_interface_setup', 'apply_interface_requests', 'valid_ufw_source', 'root_runner',
                'run_composer', 'reclaim_runtime_ownership', 'confirm', 'interface_db_usable'] as $name
        ) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}\n/ms', $intelis, $match), $name);
            $functions .= $match[0];
        }

        $script = 'PATH=' . escapeshellarg($this->dir . '/stub') . ':"$PATH"' . "\n"
            . 'id() { if [ "$*" = "-u" ]; then echo 0; else command id "$@"; fi; }' . "\n"
            . 'chown() { :; }' . "\n"
            . 'web_user() { printf www-data; }; runtime_owner() { printf www-data; }' . "\n"
            . 'interface_db_candidates() { printf "%s\n" ' . escapeshellarg($this->toolDb) . '; }' . "\n"
            . 'warning() { echo "warning: $*"; }; success() { echo "ok: $*"; }; notice_sudo() { :; }' . "\n"
            . 'APP_DIR=' . escapeshellarg($this->app) . "\n"
            . $functions
            // The real one opens the path through /proc, which Linux alone has
            . 'acl_on_real_path() { echo "setfacl: $*" >> ' . escapeshellarg($this->dir . '/log') . '; }' . "\n"
            . 'cd / && ' . $calls . "\n";
        exec(
            'printf %s ' . escapeshellarg($answers) . ' | bash -c ' . escapeshellarg($script) . ' 2>&1',
            $output
        );
        return implode("\n", $output);
    }
}
