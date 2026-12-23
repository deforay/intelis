<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * www-data can write the installation, so it can replace a folder or file there
 * with a link to one of the system's. The hourly permission pass and the remote
 * command runner work there as root: neither may follow such a link.
 *
 * Linux only: the scripts read /proc, and no other system runs them.
 */
final class RootStaysInsideInstallTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('The scripts under test run on Linux only.');
        }
        $this->dir = sys_get_temp_dir() . '/stays-inside-' . bin2hex(random_bytes(6));
        foreach (['bin', 'log', 'app/bin', 'app/public', 'app/var/cache', 'app/var/logs', 'system/cache'] as $folder) {
            mkdir("$this->dir/$folder", 0755, true);
        }
        foreach (['app/bin/migrate.php', 'app/public/index.php', 'app/var/cache/entry', 'system/file'] as $file) {
            file_put_contents("$this->dir/$file", 'as it was');
        }
        // Writes down the real files it is given, as the kernel sees them
        $this->stub('setfacl', 'shift 2; for f; do readlink "$f" >> "$DIR/changed"; done');
        // The runner's account changes: the test cannot be root
        $this->stub('runuser', '[ "$1 $2 $3" = "-u www-data --" ] || exit 1; shift 3; '
            . 'echo "$*" >> "$DIR/as-web"; exec "$@"');
        $this->stub('chown', 'echo "$(readlink /proc/self/cwd) $*" >> "$DIR/owners"');
        $this->stub('intelis-refresh', 'echo "refreshed $2"');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    private function stub(string $command, string $body): void
    {
        file_put_contents("$this->dir/bin/$command", "#!/bin/bash\n$body\n");
        chmod("$this->dir/bin/$command", 0755);
    }

    private static function script(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . "/scripts/$name");
    }

    private function bash(string $code): string
    {
        file_put_contents("$this->dir/run.sh", 'export DIR=' . escapeshellarg($this->dir)
            . '; export PATH="$DIR/bin:$PATH"' . "\n$code");
        return (string) shell_exec('bash ' . escapeshellarg("$this->dir/run.sh") . ' 2>&1');
    }

    /** @param list<string> $paths */
    private function onlyInside(array $paths, string $action): string
    {
        self::assertSame(1, preg_match('/^only_inside\(\) \{.*?^\}/ms', self::script('shared-functions.sh'), $match));
        $list = implode(' ', array_map(fn(string $path): string => escapeshellarg("$this->dir/$path"), $paths));
        return $this->bash($match[0] . "\nprintf '%s\\0' $list | only_inside \"\$DIR/app\" $action; echo \"exit \$?\"");
    }

    /** @return list<string> */
    private function changed(): array
    {
        $changed = is_file("$this->dir/changed") ? (array) file("$this->dir/changed", FILE_IGNORE_NEW_LINES) : [];
        sort($changed);
        return array_map(fn(string $path): string => str_replace($this->dir . '/', '', $path), $changed);
    }

    public function testThePassChangesWhatIsInTheInstallation(): void
    {
        $said = $this->onlyInside(['app', 'app/var/cache', 'app/var/cache/entry', 'app/gone'], 'acl u:www-data:rwx');

        self::assertSame(['app', 'app/var/cache', 'app/var/cache/entry'], $this->changed());
        self::assertSame("exit 0\n", $said, 'a file deleted meanwhile is no failure');
    }

    /** As when a folder is replaced after find listed what is in it. */
    public function testThePassLeavesWhatALinkLeadsTo(): void
    {
        rename("$this->dir/app/var", "$this->dir/app/moved");
        symlink("$this->dir/system", "$this->dir/app/var");
        symlink("$this->dir/system/file", "$this->dir/app/link");

        $said = $this->onlyInside(['app/var', 'app/var/cache', 'app/var/file', 'app/link'], 'acl u:www-data:rwx');

        self::assertSame([], $this->changed());
        self::assertSame(2, substr_count($said, 'is a link, left as it is'), $said);
        self::assertSame(2, substr_count($said, 'leads out of'), $said);
    }

    public function testAnOwnerIsGivenInsideOnly(): void
    {
        $before = stat("$this->dir/system/cache")['ctime'];
        rename("$this->dir/app/var", "$this->dir/app/moved");
        symlink("$this->dir/system", "$this->dir/app/var");
        sleep(1);

        $said = $this->onlyInside(['app/moved/cache', 'app/var/cache'], 'own "$(id -un)"');

        clearstatcache();
        self::assertStringContainsString('app/var/cache: leads out of', $said);
        self::assertStringEndsWith("exit 0\n", $said);
        self::assertSame($before, stat("$this->dir/system/cache")['ctime']);
        self::assertGreaterThan($before, stat("$this->dir/app/moved/cache")['ctime']);
    }

    /** A chown or setfacl added back to the pass would follow links again. */
    public function testThePassHasNoOtherWayToChangeOwnersOrAcls(): void
    {
        $code = (string) preg_replace('/^\s*#.*$/m', '', self::script('refresh.sh'));
        self::assertDoesNotMatchRegularExpression('/\b(chown|chmod|setfacl)\b.*lis_path/', $code);

        $shared = self::script('shared-functions.sh');
        self::assertSame(1, preg_match('/^set_permissions\(\) \{.*?^\}/ms', $shared, $pass));
        self::assertStringNotContainsString('xargs', $pass[0]);
        self::assertSame(9, substr_count($pass[0], '| only_inside "$inside" acl '));
        self::assertDoesNotMatchRegularExpression('/^\s*(setfacl|chown|chmod)\b|! setfacl\b/m', $pass[0]);
    }

    /** Without ACLs the pass changes owner and mode, inside only as well. */
    public function testWithoutAclsThePassStaysInsideToo(): void
    {
        $shared = self::script('shared-functions.sh');
        $functions = '';
        foreach (['only_inside', 'share_inside', 'set_permissions'] as $name) {
            self::assertSame(1, preg_match("/^$name\\(\\) \\{.*?^\\}/ms", $shared, $match));
            $functions .= $match[0] . "\n";
        }
        // The group the account is in stands for www-data: the test is not root
        $functions = str_replace('getgrnam("www-data")', '$)+0', $functions);
        $functions .= 'print() { :; }; SUDO_USER="$(id -un)"; ';
        $this->stub('setfacl', 'exit 1');
        $modes = fn(string $path): int => fileperms("$this->dir/$path") & 0777;
        mkdir("$this->dir/system/logs", 0700);
        $files = ['app/var/logs/data' => 0600, 'app/var/logs/tool' => 0700, 'system/logs/data' => 0600];
        foreach ($files as $file => $mode) {
            touch("$this->dir/$file");
            chmod("$this->dir/$file", $mode);
        }

        $this->bash($functions . 'set_permissions "$DIR/app/var/logs" full sync "$DIR/app"');
        clearstatcache();
        self::assertSame([0660, 0770], [$modes('app/var/logs/data'), $modes('app/var/logs/tool')]);

        rename("$this->dir/app/var", "$this->dir/app/moved");
        symlink("$this->dir/system", "$this->dir/app/var");
        $this->bash($functions . 'set_permissions "$DIR/app/var/logs" full sync "$DIR/app"');
        // As if the folder was replaced after the first check
        $this->bash($functions . 'share_inside "$DIR/app" "$DIR/app/var/logs" "$SUDO_USER"');
        clearstatcache();
        self::assertSame([0700, 0600], [$modes('system/logs'), $modes('system/logs/data')]);
    }

    public function testRefreshGivesTheWrittenFoldersToTheWebAccount(): void
    {
        $refresh = self::script('refresh.sh');
        self::assertSame(1, preg_match('/^depth=once$.*^own_inside [^\n]* backups$/ms', $refresh, $part));
        $given = fn(string $mode): string => $this->bash('own_inside() { shift; echo "$*"; }
            lis_path=/x mode=' . $mode . "\n" . $part[0]);

        $always = "recursive var/logs var/temporary public/temporary\n";
        self::assertSame(
            $always . "once var/cache var/track-api public/uploads\nonce backups\n",
            $given('quick')
        );
        self::assertSame(
            $always . "recursive var/cache var/track-api public/uploads\nrecursive backups\n",
            $given('deep')
        );
    }

    /** upgrade.sh runs the pass on var/logs alone, which www-data can replace. */
    public function testAPassOnOneFolderIsMeasuredAgainstTheInstallation(): void
    {
        $shared = self::script('shared-functions.sh');
        $functions = '';
        foreach (['only_inside', 'app_heavy_dirs', 'set_permissions'] as $name) {
            self::assertSame(1, preg_match("/^$name\(\) \{.*?^\}/ms", $shared, $match));
            $functions .= $match[0] . "\n";
        }
        $upgrade = self::script('upgrade.sh');
        self::assertSame(1, preg_match('/^    (set_permissions "\$p\/var\/logs".*)$/m', $upgrade, $call));
        $functions .= 'print() { :; }; io_walk_jobs() { echo 1; }; p="$DIR/app"' . "\n";

        $this->bash("$functions$call[1]\nwait");
        self::assertContains('app/var/logs', $this->changed());

        unlink("$this->dir/changed");
        rmdir("$this->dir/app/var/logs");
        rename("$this->dir/app/var", "$this->dir/app/moved");
        mkdir("$this->dir/system/logs");
        symlink("$this->dir/system", "$this->dir/app/var");
        $this->bash("$functions$call[1]\nwait");
        self::assertSame([], $this->changed());
    }

    /**
     * A folder swapped for a link and back: the shell remembers the name it
     * entered, and only the system knows which folder it is in.
     */
    public function testAFolderSwappedBackIsStillNoticed(): void
    {
        self::assertSame(1, preg_match('/^own_queue\(\) \(.*?^\)/ms', self::script('intelis-runner.sh'), $queue));
        // Does the swap right after own_queue enters var
        $said = $this->bash('log() { echo "$*"; }
            cd() { builtin cd "$@" || return; [ "${*: -1}" = var ] || return 0
                rm "$DIR/app/var"; mv "$DIR/app/real" "$DIR/app/var"
                mv "$DIR/system" "$DIR/elsewhere"; ln -s "$DIR/app/var" "$DIR/system"; }
            mv "$DIR/app/var" "$DIR/app/real"; ln -s "$DIR/system" "$DIR/app/var"
            ' . $queue[0] . '
            own_queue "$DIR/app"; echo "exit $?"');

        self::assertStringEndsWith("exit 1\n", $said);
        self::assertDirectoryDoesNotExist("$this->dir/elsewhere/remote-commands");
    }

    /** @param array<string, string> $marker */
    private function runner(array $marker): void
    {
        if (trim((string) shell_exec('command -v jq')) === '') {
            self::markTestSkipped('The runner needs jq.');
        }
        $pending = "$this->dir/app/var/remote-commands/pending";
        is_dir($pending) || mkdir($pending, 0755, true);
        file_put_contents("$pending/marker.json", json_encode($marker));
        $this->bash(strtr(self::script('intelis-runner.sh'), [
            '"${INTELIS_SEARCH_DIR:-/var/www}"' => '"$DIR"',
            '"/var/log/intelis-runner"' => '"$DIR/log"',
            '"/var/lib/intelis-runner"' => '"$DIR/state"',
            '"/var/lock/intelis-runner.lock"' => '"$DIR/lock"',
        ]));
    }

    public function testTheRunnerRunsACommandOnce(): void
    {
        $marker = ['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1'];
        $this->runner($marker);

        $result = "$this->dir/app/var/remote-commands/results/C1.json";
        $answer = json_decode((string) file_get_contents($result), true);
        self::assertSame(['C1', 'N1', 'completed', 0], [
            $answer['commandId'], $answer['nonce'], $answer['status'], $answer['result']['exitCode'],
        ]);
        self::assertSame("refreshed $this->dir/app\n", file_get_contents("$this->dir/app/var/logs/runner-C1.log"));
        self::assertFileExists("$this->dir/app/var/remote-commands/runner.heartbeat");
        self::assertSame([], glob("$this->dir/app/var/remote-commands/pending/*"));

        $asWeb = (string) file_get_contents("$this->dir/as-web");
        foreach (['pending/marker.json', 'results/C1.json', 'runner.heartbeat', 'logs/runner-C1.log'] as $path) {
            self::assertStringContainsString($path, $asWeb, 'written as www-data');
        }

        unlink($result);
        $this->runner($marker);
        self::assertFileDoesNotExist($result, 'the same nonce again');
    }

    /** A folder left read-only would lose the answer of a command that ran. */
    public function testTheRunnerMakesItsFoldersWritableAgain(): void
    {
        mkdir("$this->dir/app/var/remote-commands/results", 0755, true);
        chmod("$this->dir/app/var/remote-commands/results", 0555);
        $this->runner(['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1']);

        self::assertFileExists("$this->dir/app/var/remote-commands/results/C1.json");
        $queue = "$this->dir/app/var/remote-commands";
        self::assertSame(
            "$queue -h www-data:www-data .\n$queue -R -h -P www-data:www-data pending results\n",
            file_get_contents("$this->dir/owners")
        );
    }

    /** Older runners kept the nonces where www-data could change them. */
    public function testTheRunnerKnowsTheNoncesOfAnOlderOne(): void
    {
        mkdir("$this->dir/app/var/remote-commands/processed-nonces", 0755, true);
        touch("$this->dir/app/var/remote-commands/processed-nonces/N1");
        $this->runner(['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1']);

        self::assertSame([], glob("$this->dir/app/var/remote-commands/results/*"));
    }

    public function testAMarkerThatCannotBeReadWaitsForTheNextRun(): void
    {
        $this->stub('head', 'exit 1');
        $this->runner(['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1']);

        self::assertFileExists("$this->dir/app/var/remote-commands/pending/marker.json");
        self::assertSame([], glob("$this->dir/app/var/remote-commands/results/*"));
    }

    /** @return array<string, array{string, bool}> */
    public static function staged(): array
    {
        return [
            'a release root staged' => ['/var/intelis-staging/r1', true],
            'a folder elsewhere' => ['/var/www/intelis/evil', false],
            'a way out of the staging folder' => ['/var/intelis-staging/..', false],
        ];
    }

    #[DataProvider('staged')]
    public function testAReleaseStagedByAnOlderRunnerCanStillBeInstalled(string $folder, bool $kept): void
    {
        $this->stub('stat', 'echo 0');
        mkdir("$this->dir/app/var/remote-commands/prepared", 0755, true);
        file_put_contents(
            "$this->dir/app/var/remote-commands/prepared/P1.json",
            json_encode(['stagingDir' => $folder, 'version' => '9'])
        );
        $this->runner(['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1']);

        $records = (array) glob("$this->dir/state/*/prepared/P1.json");
        self::assertCount($kept ? 1 : 0, $records);
        if ($kept) {
            self::assertSame(['stagingDir' => $folder], json_decode((string) file_get_contents($records[0]), true));
        }
    }

    /** @return array<string, array{string, string}> */
    public static function ids(): array
    {
        return [
            'command id' => ['x/../../../../system/new', 'N1'],
            'nonce' => ['C1', '../../../system/new'],
        ];
    }

    #[DataProvider('ids')]
    public function testTheRunnerRefusesAnIdWithAPath(string $id, string $nonce): void
    {
        mkdir("$this->dir/log/runner-x");
        mkdir("$this->dir/app/var/logs/runner-x");
        $this->runner(['commandId' => $id, 'command' => 'refresh-perms', 'nonce' => $nonce]);

        self::assertSame([], glob("$this->dir/app/var/remote-commands/{pending,results}/*", GLOB_BRACE));
        $log = (string) shell_exec('cat ' . escapeshellarg($this->dir) . '/log/*.log');
        self::assertStringContainsString('discarding', $log);
    }

    public function testTheRunnerLeavesAnInstallationWhoseQueueIsALink(): void
    {
        symlink("$this->dir/system", "$this->dir/app/var/remote-commands");
        mkdir("$this->dir/system/pending");
        $this->runner(['commandId' => 'C1', 'command' => 'refresh-perms', 'nonce' => 'N1']);

        self::assertSame(['cache', 'file', 'pending'], array_map(basename(...), (array) glob("$this->dir/system/*")));
        self::assertFileExists("$this->dir/system/pending/marker.json");
    }

    /** Root writes no file in the installation: only as_web does, as www-data. */
    public function testTheRunnerWritesInTheInstallationAsTheWebAccountOnly(): void
    {
        $code = (string) preg_replace('/^\s*#.*$/m', '', self::script('intelis-runner.sh'));
        self::assertDoesNotMatchRegularExpression('/>\s*"\$(lp|results_dir|marker|tmp|root)\b/', $code);
        preg_match_all('/^.*\b(?:rm -f|mv -\S+|mkdir -p) "\$(?:lp|results_dir|marker|tmp|root)\b.*$/m', $code, $lines);
        self::assertNotEmpty($lines[0]);
        self::assertSame([], preg_grep('/as_web/', $lines[0], PREG_GREP_INVERT));
    }
}
