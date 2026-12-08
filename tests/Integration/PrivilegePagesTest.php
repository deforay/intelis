<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Every privilege in a fresh install names a page that exists, and every
 * privilege name the code checks with _isAllowed() is one a role can hold.
 *
 * A privilege left behind by a renamed page keeps its grants but opens
 * nothing, and the role editor shows it next to the right one under the same
 * name. A misspelt name in _isAllowed() is true for the superadmin only, so
 * the button or link it guards disappears for everyone else. A shared page
 * whose owner is not a privilege opens for the superadmin only too.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PrivilegePagesTest extends TestCase
{
    private const DATABASE = 'intelis_privilege_pages_test';

    /** Checked in code to unlock locked samples. They are not pages. */
    private const LOCKED_SAMPLES_FLAG = '#^/[a-z0-9-]+/requests/edit-locked-[a-z0-9-]+-samples$#';

    /**
     * Checked by name, but no role holds them, by design.
     * download.php has no privilege. It accepts a signed grant or the page that
     * linked to it (DownloadTokenUtility, AclMiddleware::refererAccessAllowed).
     */
    private const NOT_PRIVILEGES = ['/download.php'];

    /** @var list<array<string, mixed>> */
    private array $privileges = [];

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['resources', 'privileges']);
        LegacyAppHarness::seedDefaults('resources');
        LegacyAppHarness::seedDefaults('privileges');
        $this->privileges = $db->rawQuery("SELECT resource_id, privilege_name, display_name FROM privileges") ?: [];
        self::assertNotEmpty($this->privileges);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testEveryPrivilegeNamesAPageThatExists(): void
    {
        $missing = [];
        foreach ($this->privileges as $p) {
            $name = (string) $p['privilege_name'];
            if (preg_match(self::LOCKED_SAMPLES_FLAG, $name) === 1) {
                continue;
            }
            $path = (string) strtok($name, '?');
            if (!str_starts_with($path, '/') || !is_file(self::app() . $path)) {
                $missing[] = "{$p['resource_id']}: $name";
            }
        }
        self::assertSame([], $missing, 'These privileges name no page under app/.');
    }

    public function testNoResourceShowsTwoPrivilegesWithTheSameName(): void
    {
        $seen = [];
        $twice = [];
        foreach ($this->privileges as $p) {
            $key = $p['resource_id'] . ': ' . mb_strtolower(trim((string) $p['display_name']));
            if (isset($seen[$key])) {
                $twice[] = $key;
            }
            $seen[$key] = true;
        }
        self::assertSame([], $twice);
    }

    public function testEveryNameTheCodeChecksIsOneARoleCanHold(): void
    {
        $names = array_flip(array_map(fn($p) => (string) $p['privilege_name'], $this->privileges));
        $baseNames = [];
        foreach (array_keys($names) as $name) {
            $baseNames[basename((string) $name)] = true;
        }

        $unknown = [];
        foreach (self::isAllowedCalls() as [$where, $name]) {
            if (isset($names[$name]) || in_array($name, self::NOT_PRIVILEGES, true)) {
                continue;
            }
            if (str_starts_with($name, '/')) {
                // A full name must be a privilege, or a page shared with one.
                if (isset(self::sharedPages()[$name])) {
                    continue;
                }
            } elseif (isset($baseNames[$name]) || self::someFileIsNamed($name)) {
                // Pages are also matched by file name, so a bare name works while a page has it.
                continue;
            }
            $unknown[] = "$where: $name";
        }
        self::assertSame([], $unknown, 'No privilege or page has these names, so only the superadmin passes.');
    }

    public function testEverySharedPageExistsAndOpensForAPrivilege(): void
    {
        $names = array_flip(array_map(fn($p) => (string) $p['privilege_name'], $this->privileges));
        $wrong = [];
        foreach (self::sharedPages() as $page => $owners) {
            if (!is_file(self::app() . strtok($page, '?'))) {
                $wrong[] = "$page: no such page";
            }
            foreach ((array) $owners as $owner) {
                if (!isset($names[$owner])) {
                    $wrong[] = "$page: $owner is not a privilege";
                }
            }
        }
        self::assertSame([], $wrong, 'Fix these in sys/privileges/shared-pages.php.');
    }

    /** @return array<string, string|list<string>> page => the privilege, or privileges, that open it */
    private static function sharedPages(): array
    {
        static $pages = null;
        return $pages ??= (static fn() => require dirname(__DIR__, 2) . '/sys/privileges/shared-pages.php')();
    }

    /** @return list<array{0: string, 1: string}> "file:line" and the literal name, for every _isAllowed() call */
    private static function isAllowedCalls(): array
    {
        $calls = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::app()));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (!str_ends_with($path, '.php') || str_contains($path, '/locales/')) {
                continue;
            }
            foreach (file($path) ?: [] as $i => $line) {
                // Code left in a comment is not checked.
                if (preg_match('#^\s*(//|\*|\#|<!--)#', $line) === 1) {
                    continue;
                }
                if (preg_match_all('/_isAllowed\(\s*["\']([^"\'$]+)["\']\s*\)/', $line, $m) > 0) {
                    foreach ($m[1] as $name) {
                        $calls[] = [substr($path, strlen(self::app()) + 1) . ':' . ($i + 1), $name];
                    }
                }
            }
        }
        return $calls;
    }

    private static function someFileIsNamed(string $name): bool
    {
        static $found = null;
        if ($found === null) {
            $found = [];
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::app())) as $file) {
                $found[$file->getFilename()] = true;
            }
        }
        return isset($found[$name]);
    }

    private static function app(): string
    {
        return dirname(__DIR__, 2) . '/app';
    }
}
