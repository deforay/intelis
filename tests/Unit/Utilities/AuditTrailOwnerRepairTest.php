<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;

/**
 * own_audit_trail_files, which an upgrade runs as root so the web server can
 * read audit-trail files an earlier release wrote for root alone.
 *
 * only_inside, which makes the change without following a link out of the
 * installation, has its own test (RootStaysInsideInstallTest). Here a stand-in
 * writes down what it is asked to do.
 */
final class AuditTrailOwnerRepairTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/audit-owner-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/app/var/audit-trail/vl', 0777, true);
        mkdir($this->dir . '/outside');
        touch($this->dir . '/app/var/audit-trail/vl/sample.csv.zst');
        touch($this->dir . '/outside/secret');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /**
     * @param string $owner an account id that stands in for www-data
     * @return list<string> what only_inside was asked: its arguments, then the files
     */
    private function asked(string $call, string $owner = '99999'): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/shared-functions.sh');
        $functions = '';
        foreach (['own_audit_trail_files', 'chown_app_tree', 'app_heavy_dirs', 'io_walk_jobs'] as $name) {
            self::assertSame(1, preg_match('/^' . $name . '\(\) \{.*?^\}\n/ms', $source, $match), $name);
            $functions .= $match[0];
        }
        self::assertSame(1, substr_count($functions, '! -user www-data'));
        $functions = str_replace('! -user www-data', '! -user ' . $owner, $functions);

        $app = escapeshellarg($this->dir . '/app');
        $script = 'mapfile() { :; }; chown() { :; }; xargs() { cat >/dev/null; }; ' . $functions
            . 'only_inside() { echo "$*"; tr "\\0" "\\n"; }; ' . "$call $app";
        exec('bash -c ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));

        return array_map(fn(string $line): string => str_replace($this->dir . '/', '', $line), $output);
    }

    public function testAFileTheWebServerDoesNotOwnIsHandedOver(): void
    {
        self::assertSame(
            ['app own www-data', 'app/var/audit-trail/vl/sample.csv.zst'],
            $this->asked('own_audit_trail_files')
        );
    }

    /** An updater that was not refreshed calls chown_app_tree and nothing newer. */
    public function testTheUpgradesOwnershipPassIncludesIt(): void
    {
        self::assertContains('app/var/audit-trail/vl/sample.csv.zst', $this->asked('chown_app_tree'));
    }

    public function testFilesItAlreadyOwnsAreLeftAlone(): void
    {
        self::assertSame(['app own www-data'], $this->asked('own_audit_trail_files', (string) getmyuid()));
    }

    public function testLinksAreNotHandedOver(): void
    {
        $trail = $this->dir . '/app/var/audit-trail';
        symlink($this->dir . '/outside', $trail . '/eid');
        symlink($this->dir . '/outside/secret', $trail . '/vl/linked.csv');
        link($this->dir . '/outside/secret', $trail . '/vl/hard.csv');

        self::assertSame(
            ['app own www-data', 'app/var/audit-trail/vl/sample.csv.zst'],
            $this->asked('own_audit_trail_files')
        );
    }

    public function testAnInstallationWithNoTrailYetIsNoFailure(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir . '/app/var'));

        self::assertSame([], $this->asked('own_audit_trail_files'));
    }
}
