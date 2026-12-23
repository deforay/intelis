<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scheduled tasks run as www-data. They ran as root before, so an update
 * hands over what root left in the folders they write to, and gives www-data the
 * Interface Tool's database when the lab reads results from it.
 */
final class ScheduledTasksAsWebUserTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tasks-web-' . bin2hex(random_bytes(6));
        $folders = ['var/logs', 'var/audit-trail/vl', 'configs', 'public/temporary', 'backups/config'];
        foreach (['bin', ...array_map(fn(string $folder): string => "app/$folder", $folders)] as $folder) {
            mkdir("$this->dir/$folder", 0755, true);
        }
        foreach (['var/.cron_heartbeat', 'var/audit-trail/vl/one', 'configs/key', 'backups/config/a.tgz'] as $file) {
            touch("$this->dir/app/$file");
        }
        $this->stub('runuser', '[ "$1 $2 $3" = "-u www-data --" ] || exit 1; shift 3; exec "$@"');
        // Not every machine has a www-data account, and find refuses an unknown one.
        // The tests may run as nobody.
        $this->stub('find', '
            for a in "$@"; do shift; [ "$a" = -ignore_readdir_race ] || set -- "$@" "${a/#www-data/daemon}"; done
            /usr/bin/find "$@" && [ ! -e "$DIR/unreadable" ]');
    }

    protected function tearDown(): void
    {
        exec('chmod -R u+rwX ' . escapeshellarg($this->dir) . '; rm -rf ' . escapeshellarg($this->dir));
    }

    private function stub(string $command, string $body): void
    {
        file_put_contents("$this->dir/bin/$command", "#!/bin/bash\n$body\n");
        chmod("$this->dir/bin/$command", 0755);
    }

    /** Runs $call with these shared functions. only_inside prints what it is asked to change. */
    private function shared(array $functions, string $call): string
    {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $code = 'export DIR=' . escapeshellarg($this->dir) . '; export PATH="$DIR/bin:$PATH"' . "\n"
            . 'print() { echo "$2"; }; log_action() { :; }' . "\n"
            . 'only_inside() { tr "\0" "\n" | while read -r f; do echo "$2 $3 $f"; done; }' . "\n";
        foreach ($functions as $name) {
            self::assertSame(1, preg_match("/^$name\\(\\) \\{.*?^\\}/ms", $shared, $match), $name);
            $code .= $match[0] . "\n";
        }
        file_put_contents("$this->dir/run.sh", $code . $call);
        $said = (string) shell_exec('bash ' . escapeshellarg("$this->dir/run.sh") . ' 2>&1');
        return str_replace([(string) realpath($this->dir), $this->dir], 'DIR', $said);
    }

    public function testWhatRootLeftIsHandedOver(): void
    {
        $asked = explode("\n", trim($this->shared(['hand_over_task_files'], 'hand_over_task_files "$DIR/app"')));

        $written = ['var/logs', 'public/temporary', 'var/.cron_heartbeat', 'configs/key', 'backups/config/a.tgz'];
        foreach ($written as $path) {
            self::assertContains("own www-data DIR/app/$path", $asked);
        }
        self::assertSame([], preg_grep('/audit-trail/', $asked), 'millions of files: done in the background');

        $hourly = $this->shared(['hand_over_task_files'], 'hand_over_task_files "$DIR/app" quick');
        self::assertStringContainsString('own www-data DIR/app/var/.cron_heartbeat', $hourly);
        self::assertStringNotContainsString('backups', $hourly, 'slow to walk every hour');
    }

    public function testTheLargeFoldersAreHandedOverOnce(): void
    {
        // Only root can write the real folder
        $call = 'eval "$(declare -f hand_over_large_trees | sed "s#/var/lib/intelis-refresh#$DIR/state#")"
            sha256sum() { shasum -a 256; }
            hand_over_large_trees "$DIR/app"';

        touch("$this->dir/unreadable");
        self::assertNotSame('', $this->shared(['hand_over_large_trees'], $call));
        unlink("$this->dir/unreadable");

        $first = $this->shared(['hand_over_large_trees'], $call);
        self::assertStringContainsString('own www-data DIR/app/var/audit-trail/vl/one', $first);
        self::assertSame('', $this->shared(['hand_over_large_trees'], $call));
    }

    /** A link to another disk is left alone, so the operator has to hear about it. */
    public function testAFolderTheTasksCannotWriteToIsNamed(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can write to every folder.');
        }
        $call = 'task_folders_writable "$DIR/app" || echo "not ready"';
        self::assertSame('', $this->shared(['task_folders_writable'], $call));

        rename("$this->dir/app/backups", "$this->dir/disk");
        chmod("$this->dir/disk/config", 0555);
        symlink("$this->dir/disk", "$this->dir/app/backups");
        $said = $this->shared(['task_folders_writable'], $call);
        self::assertStringContainsString('www-data cannot write to DIR/app/backups/config.', $said);
        self::assertStringContainsString('not ready', $said);
        self::assertStringNotContainsString('chown', $said, 'the link is not root\'s, so its target is not trusted');

        $this->stub('stat', 'echo root');
        self::assertStringContainsString(
            'Run: sudo chown -R www-data:www-data DIR/disk',
            $this->shared(['task_folders_writable'], $call)
        );
    }

    /** @return array<string, array{0: string, 1: bool, 2?: string, 3?: string}> */
    public static function databases(): array
    {
        return [
            "the tool's own" => ['/home/op/.config/vlsm-interfacing/interface.db', true],
            "a link in the tool's place" => ['/home/op/.config/vlsm-interfacing/interface.db', false, '/etc/shadow'],
            'of a tool that runs as root' => ['/root/.config/vlsm-interfacing/interface.db', false],
            "root's file" => ['/home/op/.config/vlsm-interfacing/interface.db', false, '', 'root op'],
            "root's folder" => ['/home/op/.config/vlsm-interfacing/interface.db', false, '', 'op root'],
            'straight in the home folder' => ['/home/op/interface.db', false],
            'a way out' => ['/home/op/.config/vlsm-interfacing/../../../../etc/interface.db', false],
            'another file' => ['/home/op/.config/vlsm-interfacing/config.json', false],
            'elsewhere' => ['/etc/shadow', false],
        ];
    }

    /** The path comes from a file www-data can write, so root checks it. */
    #[DataProvider('databases')]
    public function testOnlyTheToolsOwnDatabaseIsShared(
        string $path,
        bool $shared,
        string $real = '',
        string $owner = 'op'
    ): void {
        file_put_contents("$this->dir/app/configs/config.production.php", '<?php return '
            . var_export(['interfacing' => ['enabled' => true, 'sqlite3Path' => $path]], true) . ';');
        $this->stub('setfacl', 'exit 0');
        $this->stub('timeout', 'shift; exec "$@"');
        $this->stub('readlink', 'echo ' . escapeshellarg($real ?: $path));
        // Its file, its folder, then the home folder
        [$file, $folder] = [...explode(' ', $owner), $owner];
        $this->stub('stat', 'shift 2; for f in "$@"; do case "$f" in'
            . " *.db) echo $file ;; */vlsm-interfacing) echo $folder ;; *) echo op ;; esac; done");
        // The file is there, and www-data cannot use it
        $call = '[() { case "$1" in -f | -e) return 0 ;; esac; builtin [ "$@"; }
            interface_db_usable() { return 1; }
            share_interface_db "$DIR/app"';
        $said = $this->shared(['share_interface_db', 'share_interface_db_of'], $call . ' || echo "not ready"');

        self::assertStringContainsString("cannot use the Interface Tool's database at $path", $said);
        self::assertStringContainsString('not ready', $said);
        self::assertSame($shared ? [
            "acl u:www-data:rw,u:op:rw $path",
            "acl u:www-data:rw,u:op:rw $path-wal",
            "acl u:www-data:rw,u:op:rw $path-shm",
            'acl u:www-data:rwx,d:u:www-data:rw,d:u:op:rw ' . dirname($path),
            'acl u:www-data:x /home/op',
            'acl u:www-data:x /home/op/.config',
        ] : [], array_values(preg_grep('/^acl /', explode("\n", $said)) ?: []));
    }

    /** SQLite needs the folder and its two extra files as well. */
    public function testEveryPartOfTheDatabaseIsChecked(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can use every file.');
        }
        $folder = "$this->dir/tool";
        mkdir($folder);
        $parts = ["$folder/interface.db", "$folder/interface.db-wal", "$folder/interface.db-shm"];
        array_map(touch(...), $parts);
        $call = 'interface_db_usable "$DIR/tool/interface.db" && echo usable';

        self::assertSame("usable\n", $this->shared(['interface_db_usable'], $call));
        foreach ([[$folder, 0555], ...array_map(fn(string $file): array => [$file, 0444], $parts)] as [$part, $mode]) {
            chmod($part, $mode);
            self::assertSame('', $this->shared(['interface_db_usable'], $call), "$part cannot be written");
            chmod($part, 0755);
        }
        chmod($parts[0], 0200);
        self::assertSame('', $this->shared(['interface_db_usable'], $call), 'cannot be read');
    }

    /** Then nobody knows which database the import uses. */
    public function testAConfigurationTheWebAccountCannotReadIsNotReady(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Root can read every file.');
        }
        $config = "$this->dir/app/configs/config.production.php";
        file_put_contents($config, "<?php return ['interfacing' => ['sqlite3Path' => '']];");
        $this->stub('timeout', 'shift; exec "$@"');
        $functions = ['share_interface_db', 'share_interface_db_of'];
        $call = 'grep() { return 0; }; share_interface_db "$DIR/app" && echo ready';

        self::assertSame("ready\n", $this->shared($functions, $call));
        chmod($config, 0);
        self::assertStringContainsString('cannot read', $this->shared($functions, $call));
    }

    /** Results would stop without a word. */
    public function testWithoutAclToolsTheOperatorIsTold(): void
    {
        file_put_contents("$this->dir/app/configs/config.production.php", '<?php return '
            . "['interfacing' => ['enabled' => true, 'sqlite3Path' => '/home/op/interface.db']];");
        $this->stub('timeout', 'shift; exec "$@"');
        $call = '[() { case "$1" in -e) return 0 ;; esac; builtin [ "$@"; }
            command() { [ "$2" != setfacl ]; }; interface_db_usable() { return 1; }
            share_interface_db "$DIR/app"';

        $said = $this->shared(['share_interface_db', 'share_interface_db_of'], $call . ' || echo "not ready"');
        self::assertStringContainsString('cannot use', $said);
    }

    /** The container runs them the same way. */
    public function testDockerRunsTheTasksAsTheWebAccountToo(): void
    {
        $crontab = (string) file_get_contents(dirname(__DIR__, 3) . '/docker/php-apache/crontab');
        preg_match_all('/^[^#\n].*cron\.sh.*$/m', $crontab, $lines);
        self::assertSame(
            ['* * * * * cd /var/www/html/ && /usr/sbin/runuser -u www-data -- ./cron.sh'],
            $lines[0]
        );
    }
}
