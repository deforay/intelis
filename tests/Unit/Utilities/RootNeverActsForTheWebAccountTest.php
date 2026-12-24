<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * www-data can change every file of the installation, and put a link in place of
 * any of them. The update ran the settings file as root, and gave www-data the
 * file a link named composer.json or var/cron-paused pointed to.
 */
final class RootNeverActsForTheWebAccountTest extends TestCase
{
    private const STUBS = 'print() { :; }; log_action() { :; }; id() { echo 0; }
        runuser() { echo "$2: ${4##*/}" >> "$DIR/as-web"; shift 3; AS_WEB=1 "$@"; }
        own_inside() { echo "own $2 ${*:3}" >> "$DIR/given"; }' . "\n";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/root-acts-' . bin2hex(random_bytes(6));
        mkdir("$this->dir/app/configs", 0755, true);
        mkdir("$this->dir/app/var");
        mkdir("$this->dir/app/public/uploads", 0755, true);
        file_put_contents("$this->dir/secret", 'root only');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function script(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . "/scripts/$name");
    }

    private function bash(string $script, array $functions, string $code): string
    {
        $all = '';
        foreach (['as_web_user' => 'shared-functions.sh'] + array_fill_keys($functions, $script) as $name => $file) {
            $body = "/^$name\\(\\) \\{.*?^\\}(?=\\n\\s*\\n)/ms";
            self::assertSame(1, preg_match($body, self::script($file), $match), $name);
            $all .= "$match[0]\n";
        }
        file_put_contents("$this->dir/run.sh", 'DIR=' . escapeshellarg($this->dir) . "\n" . $all . self::STUBS . $code);
        return (string) shell_exec('bash ' . escapeshellarg("$this->dir/run.sh") . ' 2>&1');
    }

    private function settings(string $body): string
    {
        file_put_contents("$this->dir/app/configs/config.production.php", "<?php\n"
            . "file_put_contents('$this->dir/ran-as', getenv('AS_WEB') ? 'web ' : 'root ', FILE_APPEND);\n$body");
        return '"$DIR/app/configs/config.production.php"';
    }

    public function testTheWebAccountReadsTheSettings(): void
    {
        $file = $this->settings("return ['database' => ['password' => ' a\"b ', 'port' => 3306]];");
        $said = $this->bash(
            'shared-functions.sh',
            ['extract_mysql_password_from_config', 'extract_config_value', 'hand_over_config'],
            "extract_mysql_password_from_config $file; echo; extract_config_value $file database.port; echo;
            extract_config_value $file database.none; extract_config_value $file database.port.none; echo end"
        );

        self::assertSame("a\"b\n3306\nend\n", $said);
        self::assertSame('web web web web ', file_get_contents("$this->dir/ran-as"));
        self::assertFileDoesNotExist("$this->dir/given", 'it can use the file already');
    }

    public function testASecondRestoreReplacesTheSettingsKeptByTheFirst(): void
    {
        $line = "\$systemConfig['database']['password'] = 'here';\n";
        $config = "$this->dir/app/configs/config.production.php";
        file_put_contents($config, "<?php\n$line// old\n");
        // Written by root in an earlier version, so www-data cannot change it
        file_put_contents("$config.pre-restore", 'first');
        chmod("$config.pre-restore", 0400);
        mkdir("$this->dir/backup");
        file_put_contents("$this->dir/backup/config.production.php", "<?php\n"
            . str_replace('here', 'there', $line) . "// restored\n");
        // A Mac's tar matches patterns without the option
        $tar = PHP_OS_FAMILY === 'Linux' ? '' : 'tar() { local a o=(); for a; do
            [ "$a" = --wildcards ] || o+=("$a"); done; command tar "${o[@]}"; }' . "\n";
        $said = $this->bash('shared-functions.sh', ['hand_over_config', 'restore_from_config_backup'], $tar
            . '(cd "$DIR/backup" && command tar -czf config-1.tgz config.production.php)
            restore_from_config_backup "$DIR/backup" "$DIR/app"; echo "$CONFIG_SETTINGS_RESTORED"');

        self::assertSame("true\n", $said);
        self::assertSame("<?php\n$line// restored\n", file_get_contents($config));
        self::assertSame("<?php\n$line// old\n", file_get_contents("$config.pre-restore"));
        // sh is the check whether www-data can use the file already
        self::assertSame(
            ['www-data: sh', 'www-data: rm', 'www-data: cp', 'www-data: chmod', 'www-data: tee'],
            file("$this->dir/as-web", FILE_IGNORE_NEW_LINES)
        );
    }

    /** @return array<string, array{string, string}> the folder www-data cannot write to, how the repair ends */
    public static function foldersAfterTheRepair(): array
    {
        return ['all writable' => ['none', '0'], 'linked to another disk' => ['var', '1']];
    }

    #[DataProvider('foldersAfterTheRepair')]
    public function testTheDoctorDoesNotCallAFolderRepairedThatStillCannotBeWritten(string $folder, string $ends): void
    {
        $said = $this->bash('intelis-doctor.sh', ['fix_permissions'], 'INSTALL_PATH="$DIR/app"; WEB_USER=www-data
            hand_over_config() { :; }
            sudo() { [[ "$*" == "-n -u www-data test -w $INSTALL_PATH/"* ]] &&
                [ "${*: -1}" != "$INSTALL_PATH/' . $folder . '" ]; }
            only_inside() { cat >/dev/null; echo "$2" >> "$DIR/repairs"; }
            fix_permissions; echo $?');

        self::assertSame("$ends\n", $said);
        self::assertSame("own\nown\nread\n", file_get_contents("$this->dir/repairs"), 'every repair is still tried');
    }

    public function testSettingsThatCouldNotBeWrittenWholeArePutBack(): void
    {
        $line = "\$systemConfig['database']['password'] = 'here';\n";
        $config = "$this->dir/app/configs/config.production.php";
        file_put_contents($config, "<?php\n$line");
        file_put_contents("$this->dir/config.production.php", "<?php\n$line// restored\n");
        $said = $this->bash('shared-functions.sh', ['hand_over_config', 'restore_from_config_backup'], '
            (cd "$DIR" && command tar -czf config-1.tgz config.production.php)
            tar() { local a o=(); for a; do [ "$a" = --wildcards ] || o+=("$a"); done; command tar "${o[@]}"; }
            tee() { printf "<?p" >"$1"; return 1; }
            restore_from_config_backup "$DIR" "$DIR/app"; echo "$CONFIG_SETTINGS_RESTORED"');

        self::assertSame("false\n", $said);
        self::assertSame("<?php\n$line", file_get_contents($config));
    }

    /** @return array<string, array{string, string}> can www-data change the backup, and who then reads it */
    public static function backups(): array
    {
        return ['only root can change it' => ['', 'root'], 'www-data can change part of it' => ['vl', 'web']];
    }

    /** The restore of the audit trail wrote its plan and the samples as root, through links. */
    #[DataProvider('backups')]
    public function testTheWebAccountWritesTheRestoredAuditTrail(string $changeable, string $reader): void
    {
        $lis = "$this->dir/app";
        mkdir("$this->dir/backup/audit-trail/vl", 0755, true);
        mkdir("$this->dir/backup/db");
        mkdir("$lis/var/audit-trail/vl", 0755, true);
        $zip = new \ZipArchive();
        $zip->open("$this->dir/backup/audit-trail/vl/2026-01.zip", \ZipArchive::CREATE);
        $zip->addFromString('a.csv.gz', 'older');
        $zip->addFromString('b.csv.gz', "missing \0 here");
        $zip->setMtimeName('b.csv.gz', 1767300000);
        $zip->close();
        // An unfinished restore: "a" was here before it, and "b" was not
        file_put_contents("$lis/var/audit-trail/vl/a.csv.zst", 'newer');
        touch("$lis/var/.audit-trail-restore-incomplete");
        file_put_contents("$lis/var/.audit-trail-restore-plan.held", 'vl/a');
        foreach (['', '.merge', '.held.tmp'] as $list) {
            symlink("$this->dir/secret", "$lis/var/.audit-trail-restore-plan$list");
        }
        symlink("$this->dir/secret", "$lis/var/audit-trail/vl/.b.csv.gz.part");
        // Each step prints its account. rsync has nothing to copy here.
        $code = 'source ' . escapeshellarg(dirname(__DIR__, 3) . '/scripts/shared-functions.sh') . "\n"
            . 'DIR=' . escapeshellarg($this->dir) . "\n" . self::STUBS . '
            web_user_controls() { return 1; }
            find() { case "$*" in
                *"-writable -o -user www-data"*) echo ' . $changeable . ' ;;
                *-readable*) ;;
                *) command find "$@" ;;
            esac; }
            php() { [ "$1" != -- ] || echo "root: $2" >> "$DIR/steps"; command php "$@"; }
            runuser() { [ "$4" != bash ] || echo "web: $8" >> "$DIR/steps"; shift 3; "$@"; }
            rsync() { printf "%s\n" "$*" >> "$DIR/rsync"; }
            restore_audit_trail "$DIR/backup/db" "$DIR/app"; echo $?';
        file_put_contents("$this->dir/restore.sh", $code);
        $said = (string) shell_exec('bash ' . escapeshellarg("$this->dir/restore.sh") . ' 2>&1');

        self::assertSame("0\n", $said);
        self::assertSame('newer', file_get_contents("$lis/var/audit-trail/vl/a.csv.zst"));
        self::assertSame("missing \0 here", file_get_contents("$lis/var/audit-trail/vl/b.csv.gz"));
        self::assertSame(1767300000, filemtime("$lis/var/audit-trail/vl/b.csv.gz"));
        // A Mac has no flock, and then there is no lock
        self::assertSame(['audit-trail'], array_values(
            array_diff(scandir("$lis/var") ?: [], ['.', '..', '.audit-trail.lock'])
        ));
        self::assertSame('root only', file_get_contents("$this->dir/secret"));
        $steps = file("$this->dir/steps", FILE_IGNORE_NEW_LINES) ?: [];
        sort($steps);
        self::assertSame(
            $reader === 'web' ? ['web: held', 'web: pick', 'web: plan', 'web: put']
                : ['root: pick', 'root: plan', 'web: held', 'web: put'],
            $steps
        );
        $rsync = (string) file_get_contents("$this->dir/rsync");
        self::assertSame($reader === 'root', str_contains($rsync, '-e runuser -u www-data -- env'), $rsync);
        self::assertSame($reader === 'root', str_contains($rsync, "to=web:$lis/var/audit-trail/"), $rsync);
        $function = strstr(self::script('shared-functions.sh'), "\nrestore_audit_trail() {");
        $function = substr((string) $function, 0, (int) strpos((string) $function, "\n}\n"));
        self::assertDoesNotMatchRegularExpression(
            '/^\s*(?:if )?(?:! )?(?:rm|mkdir|touch|mv|chown|chmod|rsync)\b.*\$\{?(?:marker|plan|target|lock)\b/m',
            $function
        );
        self::assertDoesNotMatchRegularExpression('/>\s*"\$\{?(?:marker|plan|target|lis_path|lock)\b/', $function);
    }

    public function testWhatTheWebAccountCouldHaveChangedIsReadAsTheWebAccount(): void
    {
        $said = $this->bash('shared-functions.sh', ['web_user_controls'], 'id() { echo 1000; }
            web_user_controls "$DIR/app/configs"; echo $?;
            mkdir -m 0555 "$DIR/closed"; web_user_controls "$DIR/closed"; echo $?;
            web_user_controls /usr/bin; echo $?');

        self::assertSame("0\n0\n1\n", $said);
    }

    public function testSettingsTheWebAccountCannotUseAreGivenToIt(): void
    {
        $file = $this->settings('return [];');
        $this->bash('shared-functions.sh', ['hand_over_config'], "runuser() { return 1; }; hand_over_config $file");

        self::assertSame("own once configs configs/config.production.php\n", file_get_contents("$this->dir/given"));
    }

    /** @return array<string, array{string, list<string>}> what the settings hold, what www-data then runs */
    public static function cacheSettings(): array
    {
        return [
            'off' => ["\$systemConfig['system']['cache_di'] = false;\nreturn \$systemConfig;\n", ['php', 'cp', 'sed']],
            'off, as in the shipped file' => [
                "\$systemConfig['system'] = [\n    'cache_di' => false, // note\n];\nreturn \$systemConfig;\n",
                ['php', 'cp', 'sed'],
            ],
            'missing' => ["\$systemConfig = ['a' => 1];\nreturn \$systemConfig;\n", ['php', 'cp', 'sh']],
            'on' => ["\$systemConfig['system']['cache_di'] = true;\nreturn \$systemConfig;\n", ['php']],
        ];
    }

    /** @param list<string> $commands */
    #[DataProvider('cacheSettings')]
    public function testTheUpdateTurnsTheCacheOnAsTheWebAccount(string $body, array $commands): void
    {
        $file = $this->settings($body);
        // A Mac's sed takes its options in another form
        $sed = 'sed() { perl -i -pe "s/false/true/ if /cache_di/" "${@: -1}"; }' . "\n";
        $this->bash('upgrade.sh', ['ensure_cache_di_true'], (PHP_OS_FAMILY === 'Linux' ? '' : $sed)
            . "ensure_cache_di_true $file");

        self::assertMatchesRegularExpression('/^(web )+$/', (string) file_get_contents("$this->dir/ran-as"));
        $settings = include "$this->dir/app/configs/config.production.php";
        self::assertTrue($settings['system']['cache_di']);
        self::assertSame(
            array_map(fn(string $command): string => "www-data: $command", $commands),
            file("$this->dir/as-web", FILE_IGNORE_NEW_LINES)
        );
        self::assertCount(count($commands) > 1 ? 1 : 0, (array) glob("$this->dir/app/configs/*.bak.*"));
    }

    /** The search never found the password, so the repair did nothing. */
    public function testTheRepairOfAnEncodedPasswordIsDoneByTheWebAccount(): void
    {
        copy(dirname(__DIR__, 3) . '/configs/config.production.dist.php', "$this->dir/app/configs/c.php");
        $file = "$this->dir/app/configs/c.php";
        $old = "'database']['password']   = '";
        $shipped = (string) file_get_contents($file);
        file_put_contents($file, str_replace("[{$old}';", "[{$old}a&amp;\\';b';", $shipped));
        $before = file($file);
        self::assertStringContainsString('a&amp;', implode((array) $before));
        $this->bash('mysql-doctor.sh', ['fix_app_password'], 'chown() { :; }; INSTALL_PATH="$DIR/app"
            APP_CONFIG="$DIR/app/configs/c.php"; APP_DECODED_PASSWORD="a&b\'c\\\\"; fix_app_password');

        $after = (array) file("$this->dir/app/configs/c.php");
        $changed = array_diff_assoc($after, (array) $before);
        self::assertCount(1, $changed);
        $systemConfig = [];
        eval(implode($changed));
        self::assertSame("a&b'c\\", $systemConfig['database']['password']);
        self::assertSame("www-data: cp\nwww-data: php\n", file_get_contents("$this->dir/as-web"));
    }

    /** Root made the marker, then gave away what it pointed to. */
    public function testPausingTheTasksLeavesWhatALinkPointsTo(): void
    {
        symlink("$this->dir/secret", "$this->dir/app/var/cron-paused");
        $this->bash('shared-functions.sh', ['pause_cron'], 'chown() { echo "$*" >> "$DIR/given"; }
            pause_cron "$DIR/app"');

        self::assertSame('root only', file_get_contents("$this->dir/secret"));
        self::assertFalse(is_link("$this->dir/app/var/cron-paused"));
        self::assertFileExists("$this->dir/app/var/cron-paused");
        self::assertSame("own once var\n", file_get_contents("$this->dir/given"));
        self::assertSame("www-data: sh\n", file_get_contents("$this->dir/as-web"));
    }

    public function testTheMaintenancePageReplacesALink(): void
    {
        symlink("$this->dir/secret", "$this->dir/app/public/.intelis-maintenance.html");
        $this->bash('upgrade.sh', ['enable_maintenance_mode'], 'command() { return 1; }
            maintenance_conf_path() { echo "$DIR/x.conf"; }; show_maintenance=true
            enable_maintenance_mode "$DIR/app"');

        self::assertSame('root only', file_get_contents("$this->dir/secret"));
        $page = "$this->dir/app/public/.intelis-maintenance.html";
        self::assertFalse(is_link($page));
        self::assertStringContainsString('</html>', (string) file_get_contents($page));
        self::assertFileExists("$this->dir/app/public/.maintenance");
        self::assertSame(
            "www-data: rm\nwww-data: tee\nwww-data: sed\nwww-data: touch\n",
            file_get_contents("$this->dir/as-web")
        );
    }

    /** The commands that follow a link, on a path in the installation, as root. */
    public function testRootChangesNothingInTheInstallationByName(): void
    {
        $path = '"\$\{?(?:lis_path|lp|config_file|file|maint_page|doc_root|dst|bg_log|first_lis_path)\b';
        foreach (['upgrade.sh', 'setup.sh', 'shared-functions.sh'] as $script) {
            // There, "file" is one of MySQL's
            $path = $script === 'shared-functions.sh' ? str_replace('|file|', '|', $path) : $path;
            $code = (string) preg_replace('/^\s*#.*$/m', '', self::script($script));
            foreach (preg_grep("/$path/", explode("\n", $code)) as $line) {
                self::assertDoesNotMatchRegularExpression(
                    "/^\\s*(?:sudo )?(?:chown (?!-R )(?!-h )|chmod |touch |sed -i |cp |php ).*$path/",
                    $line,
                    $script
                );
                self::assertDoesNotMatchRegularExpression("/>>?\\s*$path/", $line, $script);
            }
            self::assertDoesNotMatchRegularExpression('/php -r .*\b(?:include|require)\b/', $code, $script);
        }
        // With --delete, a link named vendor would empty the folder it leads to
        preg_match_all('/^.*rsync .*"\$\{lis_path\}\/vendor\/".*$/m', self::script('upgrade.sh'), $syncs);
        self::assertCount(1, $syncs[0]);
        self::assertStringStartsWith('as_web_user rsync ', trim($syncs[0][0]));
        self::assertStringNotContainsString('/tmp/acl_failures.log', self::script('shared-functions.sh'));
    }
}
