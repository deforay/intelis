<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * A lab can link a folder of the installation to another disk. The update put a
 * real folder in place of backups, var/audit-trail and other large folders that
 * were links: it skipped those folders when it looked for links to keep. The
 * app then wrote to the main disk and no longer saw the older files.
 */
final class UpgradeKeepsLinkedFoldersTest extends TestCase
{
    private const LINKED = ['backups', 'public/uploads', 'var/audit-trail', 'var/track-api/requests', 'docs [1]'];

    /** tar on a Mac lacks two of the options. */
    private const STUBS = 'print() { echo "$2"; }; log_action() { :; }
        runuser() { echo "as $2" >> "$here/accounts"; shift 3; "$@"; }
        lis_path="$here/install"; own_inside() { :; }; as_web_user() { "$@"; }
        tar() {
            local a; for a in "$@"; do shift
                case "$a" in --no-overwrite-dir | --keep-directory-symlink) ;; *) set -- "$@" "$a" ;; esac
            done; command tar "$@"
        }
    ';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/keep-links-' . bin2hex(random_bytes(6));
        foreach ([...self::LINKED, 'app/new'] as $folder) {
            mkdir("$this->dir/release/$folder", 0755, true);
            touch("$this->dir/release/$folder/.gitkeep");
        }
        mkdir("$this->dir/install/public", 0755, true);
        mkdir("$this->dir/install/var/track-api", 0755, true);
        foreach (self::LINKED as $number => $folder) {
            mkdir("$this->dir/disk/$number", 0755, true);
            file_put_contents("$this->dir/disk/$number/older", 'data');
            symlink("$this->dir/disk/$number", "$this->dir/install/$folder");
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function upgrade(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/upgrade.sh');
    }

    /** The code from the search for links up to rsync, as the update runs it. */
    private function sync(): string
    {
        $upgrade = self::upgrade();
        self::assertSame(1, preg_match('/^links_the_release_would_replace\(\) \{.*?^\}/ms', $upgrade, $function));
        self::assertSame(1, preg_match('/^    local link\n    local -a keep_links.*?^    fi$/ms', $upgrade, $search));
        self::assertSame(1, preg_match('/^    [^#\n]*rsync -a --no-owner.*?&$/ms', $upgrade, $rsync));
        self::assertSame(1, preg_match('/^add_release_files_to_link\(\) \{.*?^\}/ms', $upgrade, $add));
        self::assertSame(1, preg_match('/^    for link in "\$\{keep_links.*?^    done$/ms', $upgrade, $copies));
        $code = "$function[0]\n$add[0]\n" . self::STUBS . "sync_code() {\n$search[0]\n"
            . str_replace(' --info=progress2', '', $rsync[0]) . "\nwait \$!\n$copies[0]\n}\n"
            . 'temp_dir="$1"; lis_path="$2"; mv "$1/release" "$1/intelis-master"; cd "$1"; sync_code';
        exec(sprintf(
            'here=' . escapeshellarg($this->dir) . ' bash -c %s sh %s %s 2>&1',
            escapeshellarg($code),
            escapeshellarg($this->dir),
            escapeshellarg("$this->dir/install")
        ), $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        return implode("\n", $output);
    }

    public function testALinkedFolderStaysLinked(): void
    {
        self::assertStringContainsString('Preserving 5 symlinks.', $this->sync());

        foreach (self::LINKED as $folder) {
            self::assertTrue(is_link("$this->dir/install/$folder"), $folder);
            self::assertFileExists("$this->dir/install/$folder/older");
            self::assertFileExists("$this->dir/install/$folder/.gitkeep", "the release's own file is added");
        }
        self::assertFileExists("$this->dir/install/app/new/.gitkeep", 'the rest is copied');
        self::assertSame(str_repeat("as www-data\n", 5), file_get_contents("$this->dir/accounts"));
    }

    /** www-data chooses where a link leads, so only www-data writes through it. */
    public function testRootDoesNotMoveAFolderThroughALink(): void
    {
        self::assertSame(1, preg_match('/^move_dir_fully\(\) \{.*?^\}/ms', self::upgrade(), $function));
        mkdir("$this->dir/install/logs");
        touch("$this->dir/install/logs/one.log");
        symlink("$this->dir/disk/0", "$this->dir/install/var/logs");
        $code = "$function[0]\n" . self::STUBS . 'chown() { echo "root chown $*"; }; chmod() { echo "root chmod $*"; }
            move_dir_fully "$here/install/logs" "$here/install/var/logs"';
        exec(sprintf('here=%s bash -c %s 2>&1', escapeshellarg($this->dir), escapeshellarg($code)), $output);

        self::assertSame([], $output);
        self::assertSame("as www-data\n", file_get_contents("$this->dir/accounts"));
        self::assertTrue(is_link("$this->dir/install/var/logs"));
        self::assertFileExists("$this->dir/disk/0/one.log");
        self::assertDirectoryDoesNotExist("$this->dir/install/logs");
    }

    /** There is one copy of the files, under two names. */
    public function testAFolderThatTheNewNameLeadsBackToIsKept(): void
    {
        self::assertSame(1, preg_match('/^move_dir_fully\(\) \{.*?^\}/ms', self::upgrade(), $function));
        mkdir("$this->dir/install/logs");
        touch("$this->dir/install/logs/one.log");
        symlink('../logs', "$this->dir/install/var/logs");
        $code = "$function[0]\n" . self::STUBS . 'move_dir_fully "$here/install/logs" "$here/install/var/logs"';
        exec(sprintf('here=%s bash -c %s 2>&1', escapeshellarg($this->dir), escapeshellarg($code)));

        self::assertFileExists("$this->dir/install/var/logs/one.log");
    }

    /** The other disk is full or read-only: the only copy stays where it is. */
    public function testAFolderThatCannotBeMovedIsKept(): void
    {
        self::assertSame(1, preg_match('/^move_dir_fully\(\) \{.*?^\}/ms', self::upgrade(), $function));
        $code = "$function[0]\nprint() { echo \"\$2\"; }\nlog_action() { :; }\nrsync() { return 11; }\n"
            . 'move_dir_fully "$1/disk/0" "$1/disk/1"';
        exec(sprintf('bash -c %s sh %s 2>&1', escapeshellarg($code), escapeshellarg($this->dir)), $output);

        self::assertFileExists("$this->dir/disk/0/older");
        self::assertStringContainsString('Nothing was lost', implode("\n", $output));
    }

    /** Only the linked folder itself is left out, not others with the same name. */
    public function testAFolderWithTheSameNameElsewhereIsCopied(): void
    {
        mkdir("$this->dir/release/app/backups");
        touch("$this->dir/release/app/backups/code.php");

        $this->sync();
        self::assertFileExists("$this->dir/install/app/backups/code.php");
    }

    /** www-data can create a link with any name, and root runs the update. */
    public function testTheNameOfALinkIsNeverRun(): void
    {
        $name = "a';touch evil;'";
        mkdir("$this->dir/release/$name");
        symlink("$this->dir/disk/0", "$this->dir/install/$name");

        $this->sync();
        self::assertFileDoesNotExist("$this->dir/evil");
        self::assertTrue(is_link("$this->dir/install/$name"));
        self::assertDoesNotMatchRegularExpression('/\beval rsync\b/', self::upgrade());
    }
}
