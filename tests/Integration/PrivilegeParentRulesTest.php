<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\PrivilegeParents;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Saving a role also grants the parent of every ticked privilege
 * (PrivilegeTree::grantParents() in add-role-helper.php and edit-role-helper.php).
 * The parents come from PrivilegeParents::resolve(): the name rules, then
 * sys/privileges/parents.json. Two kinds of parent break that save:
 *
 * - A hidden parent. A parent shown only on STS or only on LIS, with a child
 *   shown elsewhere, is dropped by the save on the instance type that hides it,
 *   and the child is left without its parent.
 * - A sensitive parent. Ticking a harmless child also grants its parent, so a
 *   role would get a users, roles or result approval privilege nobody ticked.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PrivilegeParentRulesTest extends TestCase
{
    private const DATABASE = 'intelis_privilege_parent_rules_test';

    /**
     * Every privilege of these resources is sensitive: they create users and set
     * what every user may do, so a role must get them only when someone ticks them.
     */
    private const SENSITIVE_RESOURCES = ['users', 'roles'];

    /**
     * The result approval pages are sensitive: approving a result releases it to
     * the clinician, so a role must get them only when someone ticks them.
     */
    private const SENSITIVE_PAGES = [
        '/vl/results/vl-result-approval.php',
        '/eid/results/eid-result-status.php',
        '/covid-19/results/covid-19-result-status.php',
        '/hepatitis/results/hepatitis-result-status.php',
        '/tb/results/tb-result-status.php',
        '/cd4/results/cd4-result-status.php',
        '/generic-tests/results/generic-result-approval.php',
    ];

    /**
     * The one sensitive parent allowed: a users or roles privilege may have its
     * own resource's Access page, the list, as parent. The name rules give it, and
     * whoever may add or edit users or roles is already trusted with the list.
     */
    private const OWN_ACCESS_PAGES = ['users' => '/users/users.php', 'roles' => '/roles/roles.php'];

    /** @var array<int, array<string, mixed>> privilege_id => row */
    private array $privileges = [];

    /** @var array<int, int|null> privilege_id => parent privilege_id */
    private array $parents = [];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['privileges', 'resources']);
        LegacyAppHarness::seedDefaults('resources');
        LegacyAppHarness::seedDefaults('privileges');
        $rows = $db->rawQuery("SELECT privilege_id, resource_id, privilege_name, display_name, show_mode
                               FROM privileges
                               ORDER BY display_order IS NULL, display_order, privilege_id");
        self::assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->privileges[(int) $row['privilege_id']] = $row;
        }
        $this->parents = PrivilegeParents::resolve($rows, PrivilegeParents::load(PrivilegeParents::defaultFile()));
        self::assertNotEmpty(array_filter($this->parents), 'No privilege has a parent.');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testNoParentIsHiddenWhereItsChildShows(): void
    {
        $problems = [];
        foreach ($this->pairs() as [$child, $parent]) {
            $parentMode = self::showMode($parent);
            if ($parentMode !== 'always' && $parentMode !== self::showMode($child)) {
                $problems[] = sprintf(
                    '%s (%s) has the parent %s, shown only on %s',
                    $child['privilege_name'],
                    self::showMode($child),
                    $parent['privilege_name'],
                    $parentMode
                );
            }
        }

        self::assertSame([], $problems, 'Change these entries in sys/privileges/parents.json.');
    }

    public function testNoPrivilegeHasASensitiveParent(): void
    {
        $problems = [];
        foreach ($this->pairs() as [$child, $parent]) {
            if (self::isSensitive($parent) && !self::isOwnAccessPage($child, $parent)) {
                $problems[] = sprintf(
                    '%s has the sensitive parent %s',
                    $child['privilege_name'],
                    $parent['privilege_name']
                );
            }
        }

        self::assertSame([], $problems, 'Change these entries in sys/privileges/parents.json.');
    }

    /** @return list<array{0: array<string, mixed>, 1: array<string, mixed>}> [child, parent] */
    private function pairs(): array
    {
        $pairs = [];
        foreach ($this->parents as $childId => $parentId) {
            if ($parentId !== null) {
                $pairs[] = [$this->privileges[$childId], $this->privileges[$parentId]];
            }
        }
        return $pairs;
    }

    /** @param array<string, mixed> $privilege */
    private static function showMode(array $privilege): string
    {
        return (string) ($privilege['show_mode'] ?? 'always') ?: 'always';
    }

    /**
     * @param array<string, mixed> $child
     * @param array<string, mixed> $parent
     */
    private static function isOwnAccessPage(array $child, array $parent): bool
    {
        $resource = (string) $child['resource_id'];
        return $resource === $parent['resource_id']
            && (self::OWN_ACCESS_PAGES[$resource] ?? null) === $parent['privilege_name'];
    }

    /** @param array<string, mixed> $privilege */
    private static function isSensitive(array $privilege): bool
    {
        return in_array($privilege['resource_id'], self::SENSITIVE_RESOURCES, true)
            || in_array($privilege['privilege_name'], self::SENSITIVE_PAGES, true);
    }
}
