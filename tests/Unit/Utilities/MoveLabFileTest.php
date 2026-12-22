<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The file and code that carry a lab from one machine to another, through bash.
 *
 * `intelis move` writes the file on the old machine and setup.sh --move-file
 * opens it on the new one. A damaged file must never be taken as a whole lab,
 * a code copied from paper must work however it was typed, and a lab closed for
 * a move must stay closed when somebody runs an update.
 */
final class MoveLabFileTest extends TestCase
{
    private const FUNCTIONS = [
        'move_lock_file', 'lab_is_moving', 'move_code_new', 'move_code_clean', '_move_gpg',
        'move_encrypt', 'move_code_opens', 'move_file_verify', 'move_file_unpack', 'move_note',
        'move_url_is_plain',
    ];
    private const CODE = '7392046188575310';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/move-lab-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/lab/backups/db', 0700, true);
        file_put_contents($this->dir . '/lab/move.txt', "format=1\nsts_url=https://sts.example.org\nrows.form_vl=12\n");
        file_put_contents($this->dir . '/lab/backups/db/vlsm-1.sql.zst', random_bytes(600000));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testNewCodesAreReadableAndDiffer(): void
    {
        [$status, $out] = $this->bash('for i in 1 2 3 4 5 6 7 8; do move_code_new; echo; done');

        $this->assertSame(0, $status);
        $codes = explode("\n", trim($out));
        $this->assertCount(8, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^\d{4}-\d{4}-\d{4}-\d{4}$/', $code);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function typedCodes(): array
    {
        return [
            'as shown' => ['7392-0461-8857-5310', self::CODE],
            'no dashes' => ['7392046188575310', self::CODE],
            'spaces for dashes' => [' 7392 0461 8857 5310 ', self::CODE],
            'letters that look like digits' => ['OIl0-0000-0000-0000', '0110000000000000'],
            'a digit short' => ['7392-0461-8857-531', ''],
            'a digit too many' => ['7392-0461-8857-53101', ''],
            'the second version, 12 digits' => ['7392-0461-8857', '739204618857'],
            'the second version, with a letter' => ['7392-0461-885A', ''],
            'the first version, 16 letters and digits' => ['7k3m-9xrp-qtdw-hv2c', '7K3M9XRPQTDWHV2C'],
            'the first version, one short' => ['7K3M-9XRP-QTDW-HV2', ''],
            'nothing' => ['', ''],
        ];
    }

    #[DataProvider('typedCodes')]
    public function testATypedCodeIsReadAsItWasMeant(string $typed, string $expected): void
    {
        [$status, $out] = $this->bash('move_code_clean ' . escapeshellarg($typed));

        $this->assertSame($expected, $out);
        $this->assertSame($expected === '' ? 1 : 0, $status);
    }

    public function testTheRightCodeRestoresEveryByte(): void
    {
        $file = $this->moveFile();

        $this->assertTrue($this->opens($file, self::CODE));
        $this->assertTrue($this->verifies($file, self::CODE));
        $this->assertTrue($this->unpacks($file, self::CODE));
        $this->assertFileEquals(
            $this->dir . '/lab/backups/db/vlsm-1.sql.zst',
            $this->dir . '/open/backups/db/vlsm-1.sql.zst'
        );
        $this->assertSame('700', substr(sprintf('%o', fileperms($this->dir . '/open')), -3));
        $this->assertSame('https://sts.example.org', $this->bash('move_note "$1" sts_url', $this->dir . '/open')[1]);
    }

    public function testAWrongCodeOpensNothing(): void
    {
        $file = $this->moveFile();
        $wrong = '7K3M9XRPQTDWHV2D';

        $this->assertFalse($this->opens($file, $wrong));
        $this->assertFalse($this->unpacks($file, $wrong));
        $this->assertDirectoryDoesNotExist($this->dir . '/open');
    }

    public function testADamagedOrShortFileIsRefusedThoughItsCodeIsRight(): void
    {
        $file = $this->moveFile();
        $whole = (string) file_get_contents($file);
        $middle = intdiv(strlen($whole), 2);
        $damaged = $whole;
        $damaged[$middle] = chr(ord($damaged[$middle]) ^ 1);

        foreach (['short' => substr($whole, 0, -20000), 'damaged' => $damaged] as $case => $bytes) {
            file_put_contents($file, $bytes);
            $this->assertTrue($this->opens($file, self::CODE), $case);
            $this->assertFalse($this->verifies($file, self::CODE), $case);
            $this->assertFalse($this->unpacks($file, self::CODE), $case);
            $this->assertDirectoryDoesNotExist($this->dir . '/open', $case);
        }
    }

    public function testAFileHoldingALinkIsRefused(): void
    {
        symlink('/etc/passwd', $this->dir . '/lab/backups/db/link');
        $file = $this->moveFile();

        $this->assertFalse($this->unpacks($file, self::CODE));
        $this->assertDirectoryDoesNotExist($this->dir . '/open');
    }

    /** The old machine's web account could write the address, and root reads it on the new one. */
    public function testOnlyAPlainStsAddressIsTakenFromAMoveFile(): void
    {
        $plain = ['https://sts.example.org', 'http://sts.example.org:8080/sts/', 'https://my_sts.example.org/a-b'];
        foreach ($plain as $url) {
            $this->assertSame(0, $this->bash('move_url_is_plain "$1"', $url)[0], $url);
        }
        $hostile = [
            "https://a';id;'", 'https://a$(id)', 'https://a`id`', "https://a\nid", 'https://a b', 'ftp://a', '-o x',
        ];
        foreach ($hostile as $url) {
            $this->assertNotSame(0, $this->bash('move_url_is_plain "$1"', $url)[0], $url);
        }
    }

    /** The check above, where setup uses it: before anything is asked or saved. */
    public function testSetupStopsAtAHostileStsAddressUnlessOneIsGiven(): void
    {
        $setup = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/setup.sh');
        $this->assertSame(1, preg_match('/^open_move_file\(\) \{.*?^\}$/ms', $setup, $m));
        $script = "ui_interactive() { return 1; }\nrelease_move_drive() { :; }\ndu() { echo '10 f'; }\n"
            . "df() { printf 'h\\nd 1 1 99999999 1 /\\n'; }\n" . $m[0] . "\n"
            . 'MOVE_WORK="$1"; intelis_move_file="$2"; export INTELIS_MOVE_CODE="$3"; intelis_sts_url_flag="$4"' . "\n"
            . 'DB_STRATEGY_FLAG=use; open_move_file; echo "address: $intelis_sts_url_flag, $DB_STRATEGY_FLAG"';
        $open = fn(string $file, string $given): array
            => $this->bash($script, $this->dir . '/work', $file, self::CODE, $given);

        [$status, $out] = $open($this->moveFile(), '');
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('address: https://sts.example.org, rename', $out);

        file_put_contents($this->dir . '/lab/move.txt', "format=1\nsts_url=https://a'; touch /pwned; '\n");
        $hostile = $this->moveFile();
        [$status, $out] = $open($hostile, '');
        $this->assertSame(1, $status, $out);
        $this->assertStringNotContainsString('address:', $out);

        [$status, $out] = $open($hostile, 'https://sts.example.org');
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('address: https://sts.example.org, rename', $out);
    }

    /** Setup deletes the file it opened, and never another one now at its place. */
    public function testOnlyTheFileSetupOpenedIsDeleted(): void
    {
        $setup = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/setup.sh');
        $script = "release_move_drive() { :; }\nsync() { :; }\nsha256sum() { openssl dgst -sha256 -r; }\n";
        foreach (['move_file_mark', 'delete_move_file'] as $name) {
            $this->assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}$/ms', $setup, $m), $name);
            $script .= $m[0] . "\n";
        }
        $script .= 'move_drive_uuid=""; intelis_move_file="$1"; move_file_opened="$2"; '
            . '[ "$2" != same ] || move_file_opened="$(move_file_mark "$1")"; '
            . '[ -z "$3" ] || cat "$3" > "$1"; delete_move_file';

        $file = $this->moveFile();
        $this->assertNotSame(0, $this->bash($script, $file, '', '')[0], 'setup never opened it');
        $this->assertFileExists($file);

        $another = $this->dir . '/another';
        copy($file, $another);
        $file = $this->moveFile();
        $this->assertNotSame(0, $this->bash($script, $file, 'same', $another)[0], 'another file at its place');
        $this->assertFileExists($file);

        $this->assertSame(0, $this->bash($script, $file, 'same', '')[0]);
        $this->assertFileDoesNotExist($file);
        $this->assertNotSame(0, $this->bash($script, $file, 'same', '')[0], 'the drive is gone');
    }

    /** Values from the settings go into files MySQL reads as root's options. */
    public function testASettingWithALineBreakAddsNoLines(): void
    {
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $script = "runuser() { shift 3; \"\$@\"; }\nCONFIG_FILE=\"\$1\"\n";
        $functions = ['config_value' => $move, 'write_db_login' => $move, 'mysql_cnf_quote' => $shared];
        foreach ($functions as $name => $source) {
            $this->assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}$/ms', $source, $m), $name);
            $script .= $m[0] . "\n";
        }
        $config = [
            'database' => [
                'host' => 'localhost', 'username' => 'root',
                'password' => "a#b\nplugin-dir=/tmp", 'port' => "3306\nx=1",
            ],
            'fine' => ['password' => 'a#b"c', 'port' => 3307],
        ];
        file_put_contents($this->dir . '/config.php', '<?php return ' . var_export($config, true) . ';');

        $script .= 'write_db_login "$2" database; cat "$2"; write_db_login "$2" fine; cat "$2"';
        [$status, $out] = $this->bash($script, $this->dir . '/config.php', $this->dir . '/login.cnf');

        $this->assertSame(0, $status, $out);
        $this->assertSame(
            "[client]\nhost=\"localhost\"\nuser=\"root\"\npassword=\"\"\n"
            . "[client]\nhost=\"\"\nuser=\"\"\npassword='a#b\"c'\nport=3307",
            $out
        );
    }

    public function testAnUpdateLeavesALabClosedForAMoveAlone(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');
        $from = strpos($source, "declare -a open_paths=()\n");
        $to = strpos($source, "# For single-instance mode, set lis_path");
        $this->assertIsInt($from);
        $this->assertIsInt($to);
        $block = substr($source, $from, $to - $from);
        foreach (['a', 'b'] as $lab) {
            mkdir($this->dir . '/' . $lab);
        }
        $close = 'mkdir -p "$INTELIS_MOVE_STATE_DIR"; touch "$(move_lock_file "$1")"' . "\n";

        $report = $block . 'echo "updates: ${lis_paths[*]}"';
        $both = $close . "lis_paths=(\"\$1\" \"\$2\")\n" . $report;
        [$status, $out] = $this->bash($both, $this->dir . '/a', $this->dir . '/b');
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('updates: ' . $this->dir . '/b', $out);
        $this->assertStringContainsString('intelis move --cancel', $out);

        [$status, $out] = $this->bash($close . "lis_paths=(\"\$1\")\n" . $report, $this->dir . '/a');
        $this->assertSame(1, $status);
        $this->assertStringNotContainsString('updates:', $out);
    }

    /** What intelis move really collects: the key files and the history, wherever an older version kept it. */
    public function testTheFileHoldsTheKeysAndTheWholeHistory(): void
    {
        if (!str_contains((string) shell_exec('tar --version'), 'GNU')) {
            $this->markTestSkipped('Needs GNU tar, which every lab machine has.');
        }
        $lab = $this->dir . '/install';
        mkdir($lab . '/var/audit-trail/form_vl', 0700, true);
        file_put_contents($lab . '/var/key.storage', 'instance');
        file_put_contents($lab . '/var/backup-key.storage', 'backup');
        file_put_contents($lab . '/var/error.log', 'log');
        file_put_contents($lab . '/var/audit-trail/form_vl/a b.log', 'history');
        mkdir($lab . '/audit-trail/form_eid', 0700, true);
        file_put_contents($lab . '/audit-trail/form_eid/old.log', 'older history');
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $this->assertSame(1, preg_match('/^write_move_file\(\) \{.*?^\}$/ms', $move, $m));
        $file = $this->dir . '/lab-move-test-20260101-100000.intelis';
        $script = "set -o pipefail\nsync() { :; }\n" . $m[0] . "\n"
            . 'LIS_PATH="$1"; WORK="$2"; STAGE="$2/lab"; CLEAN_CODE="$3"; PART_FILE="$4"; STAMP=1; write_move_file';

        [$status, $out] = $this->bash($script, $lab, $this->dir, self::CODE, $file);
        $this->assertSame(0, $status, $out);
        $this->assertTrue($this->unpacks($file, self::CODE));
        $open = $this->dir . '/open';
        $this->assertStringEqualsFile($open . '/var/key.storage', 'instance');
        $this->assertStringEqualsFile($open . '/var/backup-key.storage', 'backup');
        $this->assertStringEqualsFile($open . '/var/audit-trail/form_vl/a b.log', 'history');
        $older = $open . '/var/audit-trail-older-copy-1';
        $this->assertStringEqualsFile($older . '/form_eid/old.log', 'older history');
        $this->assertFileExists($open . '/backups/db/vlsm-1.sql.zst');
        $this->assertFileDoesNotExist($open . '/var/error.log');

        // With nothing in the new place, the old folder is the history
        unlink($lab . '/var/audit-trail/form_vl/a b.log');
        [$status, $out] = $this->bash($script, $lab, $this->dir, self::CODE, $file);
        $this->assertSame(0, $status, $out);
        $this->assertTrue($this->unpacks($file, self::CODE));
        $this->assertStringEqualsFile($open . '/var/audit-trail/form_eid/old.log', 'older history');
    }

    /** The updater overwrote the current history with older files of the same name, then deleted the rest. */
    public function testAnUpdateKeepsBothVersionsOfTheHistory(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Needs the rsync and mv every lab machine has.');
        }
        $old = $this->dir . '/audit-trail';
        $new = $this->dir . '/var/audit-trail';
        mkdir($old . '/form_vl', 0700, true);
        mkdir($new . '/form_vl', 0700, true);
        file_put_contents($new . '/form_vl/same.csv.gz', 'current');
        file_put_contents($old . '/form_vl/same.csv.gz', 'older');
        file_put_contents($new . '/form_vl/other.csv.gz', 'current');
        // The reader takes .zst first, so this one would hide the current copy
        file_put_contents($old . '/form_vl/other.csv.zst', 'older');
        file_put_contents($old . '/form_vl/only.csv.gz', 'only here');
        $upgrade = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');
        $this->assertSame(1, preg_match('/^move_dir_fully\(\) \{.*?^\}$/ms', $upgrade, $m));

        $shared = escapeshellarg(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $script = "source {$shared}\nset +eu\n" . $m[0] . "\nmove_dir_fully \"\$1\" \"\$2\"";
        [, $out] = $this->bash($script, $old, $new);

        $this->assertStringEqualsFile($new . '/form_vl/same.csv.gz', 'current', $out);
        $this->assertFileDoesNotExist($new . '/form_vl/other.csv.zst');
        $this->assertStringEqualsFile($new . '/form_vl/only.csv.gz', 'only here', $out);
        $kept = glob($new . '-older-copy-*/form_vl/*') ?: [];
        $contents = array_combine(array_map(basename(...), $kept), array_map(file_get_contents(...), $kept));
        $this->assertSame(
            ['only.csv.gz' => 'only here', 'other.csv.zst' => 'older', 'same.csv.gz' => 'older'],
            $contents
        );
        $this->assertDirectoryDoesNotExist($old);
    }

    /** du prints the folder's name too, and bash runs what it finds in an index while calculating. */
    public function testAFolderNameNeverReachesTheSizeSum(): void
    {
        $folder = $this->dir . "/audit-trail\na[\$(touch pwned)]";
        mkdir($folder);
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $this->assertSame(1, preg_match('/^size_of\(\) .*$/m', $move, $m));
        [$status, $out] = $this->bash($m[0] . "\nsize_of \"\$1\"", $folder);
        $this->assertSame(0, $status, $out);
        $this->assertMatchesRegularExpression('/^\d+$/', trim($out));
    }

    /** A run whose questions went to a file updated the lab without asking, and would never have shown the code. */
    public function testItStopsWhenItsQuestionsCannotBeSeen(): void
    {
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $this->assertSame(1, preg_match('/^if \[ -t 0 \] && ! \[ -t 1 \].*?^fi$/ms', $move, $m));
        file_put_contents(
            $this->dir . '/guard.sh',
            "print() { echo \"\$2\"; }\nui_unattended() { [ -n \"\${INTELIS_UNATTENDED:-}\" ]; }\n"
            . $m[0] . "\necho went-on >&2\n"
        );
        // A real terminal as the keyboard, and the output where the case sends it
        $terminal = 'import os, pty, sys; sys.exit(os.waitstatus_to_exitcode('
            . 'pty.spawn(["bash", "-c", sys.argv[1]], lambda fd: os.read(fd, 1024), lambda fd: b"")))';
        $run = function (string $command) use ($terminal): array {
            $output = [];
            exec('env -u INTELIS_UNATTENDED python3 -c ' . escapeshellarg($terminal) . ' '
                . escapeshellarg($command) . ' 2>&1 </dev/null', $output, $status);

            return [$status, implode("\n", $output)];
        };
        $guard = 'bash ' . escapeshellarg($this->dir . '/guard.sh');

        foreach ([$guard . ' > /dev/null', '`' . $guard . '`'] as $command) {
            [$status, $out] = $run($command);
            $this->assertSame(1, $status, $out);
            $this->assertStringContainsString('cannot be shown on this screen', $out);
            $this->assertStringNotContainsString('went-on', $out);
        }

        $this->assertStringContainsString('went-on', $run($guard)[1]);
        $this->assertStringContainsString('went-on', $run('INTELIS_UNATTENDED=1 ' . $guard . ' > /dev/null')[1]);
        $this->assertStringContainsString('went-on', $run($guard . ' < /dev/null > /dev/null')[1]);
    }

    /** Every account on the machine can read the arguments of a running command. */
    public function testTheCodeIsNeverAnArgumentOfAnotherProgram(): void
    {
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $start = strpos($move, 'part "Write down the move code"');
        $this->assertIsInt($start);
        $this->assertSame(1, preg_match('/^if ! \{ \[ "\$\(ui_renderer\)" = gum \].*?^fi$/ms', $move, $m, 0, $start));
        $gum = 'ui_renderer() { echo gum; }; CODE="$1"; gum() { echo "arguments: $*"; echo "input: $(cat)"; };' . "\n";

        [$status, $out] = $this->bash($gum . $m[0], '7392-0461-8857-5310');
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('input: Move code:  7392-0461-8857-5310', $out);
        $this->assertDoesNotMatchRegularExpression('/^arguments:.*7392/m', $out);

        // Shown nowhere else, so a gum that fails must not take it along
        $broken = 'set -Eeuo pipefail; ui_renderer() { echo gum; }; CODE="$1"; gum() { return 1; };' . "\n";
        [$status, $out] = $this->bash($broken . $m[0], '7392-0461-8857-5310');
        $this->assertSame(0, $status, $out);
        $this->assertStringContainsString('7392-0461-8857-5310', $out);
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function installedAndNewest(): array
    {
        $same = str_repeat('a1', 20);

        return [
            'same commit, database done' => [$same, $same, '5.10.0', false],
            'GitHub has a newer commit' => [$same, str_repeat('b2', 20), '5.10.0', true],
            'the last update failed at the database' => [$same, $same, '5.9.0', true],
            'the database does not answer' => [$same, $same, '', true],
            'GitHub cannot be reached' => [$same, '', '5.10.0', true],
            'an install that never recorded its commit' => ['', $same, '5.10.0', true],
            'neither commit is known' => ['', '', '5.10.0', true],
        ];
    }

    #[DataProvider('installedAndNewest')]
    public function testTheUpdateRunsOnlyWhenItIsNeeded(string $installed, string $github, string $db, bool $runs): void
    {
        $out = $this->updatePart($installed, $github, $db);

        $this->assertSame($runs, str_contains($out, 'asked: Update InteLIS now?'), $out);
        $this->assertSame($runs, str_contains($out, 'intelis-update -s -p ' . $this->dir), $out);
        $this->assertSame(!$runs, str_contains($out, 'already up to date'), $out);
    }

    public function testAMachineKeptOnOneReleaseIsComparedWithThatRelease(): void
    {
        $commit = str_repeat('a1', 20);

        $out = $this->updatePart($commit, $commit, '5.10.0', 'v5.10.0', 'refs/tags/v5.10.0');

        $this->assertStringContainsString('already up to date', $out);
    }

    /** On another disk, keeping the old code copies every file, which takes long. */
    public function testTheOldCodeIsNotKeptOnAnotherDisk(): void
    {
        mkdir($this->dir . '/other-disk');
        symlink($this->dir . '/other-disk', $this->dir . '/rollback');

        $out = $this->updatePart(str_repeat('a1', 20), str_repeat('b2', 20), '5.10.0');

        $this->assertStringContainsString('intelis-update -s -N -p ' . $this->dir, $out);
    }

    /** Runs the update part of the move, and returns what it asked and started. */
    private function updatePart(
        string $installed,
        string $github,
        string $db,
        string $track = '',
        string $ref = 'refs/heads/stable'
    ): string {
        $move = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/move-lab.sh');
        $from = strpos($move, '# With no update to offer');
        $to = strpos($move, '# --- 2. where the file goes');
        $this->assertIsInt($from);
        $this->assertIsInt($to);
        mkdir($this->dir . '/sys/migrations', 0700, true);
        touch($this->dir . '/sys/migrations/5.9.0.sql');
        touch($this->dir . '/sys/migrations/5.10.0.sql');
        file_put_contents($this->dir . '/VERSION.txt', $installed . "\n");
        $fakes = <<<'SH'
            set -Eeuo pipefail
            for name in ui_steps_total part ui_note read_settings chmod; do eval "$name() { :; }"; done
            timeout() { shift 3; "$@"; }
            git() { [ "$5" = "$REF" ] && [ -n "$GITHUB" ] || return 0
                # A tag with a message has an id of its own, and its commit under ^{}
                case "$5" in
                    refs/tags/*) echo "its-own-id $5"; [ "${6:-}" != "$5^{}" ] || echo "$GITHUB $6" ;;
                    *) echo "$GITHUB $5" ;;
                esac
            }
            db() { echo "$DATABASE"; }
            # Only -L looks at the disk a link points to
            stat() { if [ "$1" = -L ] && [ "${!#}" = "$LIS_PATH/rollback" ]; then echo 2; else echo 1; fi; }
            ask_yes_no() { echo "asked: $1"; }
            download_file() { :; }
            run_step() { echo "ran: $*"; }
            LIS_PATH="$1"; GITHUB="$2"; DATABASE="$3"; DB_NAME=vlsm; MASTER_GIT_URL=x
            _track_given="$4"; REF="$5"
            INTELIS_SCRIPTS_REF=master; SKIP_UPDATE=false; ALREADY_CLOSED=false
            SH;

        [$status, $out] = $this->bash(
            $fakes . "\n" . str_replace(
                '/var/intelis-rollback',
                $this->dir . '/rollback',
                substr($move, $from, $to - $from)
            ),
            $this->dir,
            $github,
            $db,
            $track,
            $ref
        );
        $this->assertSame(0, $status, $out);

        return $out;
    }

    private function opens(string $file, string $code): bool
    {
        return $this->bash('move_code_opens "$1" "$2"', $file, $code)[0] === 0;
    }

    private function verifies(string $file, string $code): bool
    {
        return $this->bash('move_file_verify "$1" "$2"', $file, $code)[0] === 0;
    }

    private function unpacks(string $file, string $code): bool
    {
        return $this->bash('move_file_unpack "$1" "$2" "$3"', $file, $code, $this->dir . '/open')[0] === 0;
    }

    private function moveFile(): string
    {
        $file = $this->dir . '/lab-move-test-20260101-100000.intelis';
        [$status, $out] = $this->bash(
            'tar -cf - -C "$1" move.txt backups | move_encrypt "$2" > "$3"',
            $this->dir . '/lab',
            self::CODE,
            $file
        );
        $this->assertSame(0, $status, $out);
        $this->assertStringNotContainsString('form_vl', (string) file_get_contents($file));

        return $file;
    }

    /** @return array{int, string} */
    private function bash(string $script, string ...$args): array
    {
        $shared = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $functions = "print() { echo \"\$2\"; }\nlog_action() { :; }\n";
        foreach (self::FUNCTIONS as $name) {
            $this->assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}$/ms', $shared, $m), $name);
            $functions .= $m[0] . "\n";
        }
        $command = 'INTELIS_MOVE_STATE_DIR=' . escapeshellarg($this->dir . '/state') . ' bash -c '
            . escapeshellarg($functions . $script) . ' test '
            . implode(' ', array_map(escapeshellarg(...), $args)) . ' 2>&1';
        exec($command, $output, $status);

        return [$status, implode("\n", $output)];
    }
}
