<?php

declare(strict_types=1);

namespace App\Utilities;

use App\Services\DatabaseService;

/**
 * Which privilege each privilege needs first, and the tree that makes.
 *
 * A role cannot hold a privilege without its parent: "Edit" without the list
 * page is no use, since the list is how people reach the edit page. The
 * parent of each privilege is stored in privileges.parent_privilege (by
 * privilege_name). bin/setup/update-privileges.php fills it with
 * parentsByName() on every update, then applies the exceptions in
 * sys/privileges/parents.json (see PrivilegeParents).
 *
 * The rules, within one resource:
 * - The list page, named "Access" or "View", is the root. Every other
 *   privilege of the resource sits under it.
 * - "Add X", "Edit X" and the like sit under "Manage X", "View X" or a
 *   privilege named just "X", when the resource has one ("View VL Manifests"
 *   holds "Add VL Manifests"). Plurals match singulars, so "Add Batch" finds
 *   "View Batches".
 * - A resource with no list page, such as a set of reports, stays flat.
 */
final class PrivilegeTree
{
    private const ROOT_NAMES = ['access', 'view'];
    private const GROUP_VERBS = ['manage', 'view'];

    /**
     * Parents by the rules above.
     *
     * @param list<array<string, mixed>> $privileges one resource's rows, in display order,
     *        each with privilege_id and display_name
     * @return array<int, int|null> privilege_id => parent privilege_id (null for none)
     */
    public static function parentsByName(array $privileges): array
    {
        $rootId = null;
        $groups = [];
        $named = [];
        foreach ($privileges as $p) {
            $name = self::words((string) ($p['display_name'] ?? ''));
            if ($rootId === null && in_array($name, self::ROOT_NAMES, true)) {
                $rootId = (int) $p['privilege_id'];
                continue;
            }
            [$verb, $object] = self::split($name);
            if (in_array($verb, self::GROUP_VERBS, true) && $object !== '') {
                $groups[$object] ??= (int) $p['privilege_id'];
            }
            $whole = self::singular($name);
            if ($whole !== '' && !in_array($verb, self::GROUP_VERBS, true)) {
                $named[$whole] ??= (int) $p['privilege_id'];
            }
        }

        $parents = [];
        foreach ($privileges as $p) {
            $id = (int) $p['privilege_id'];
            if ($id === $rootId) {
                $parents[$id] = null;
                continue;
            }
            [, $object] = self::split(self::words((string) ($p['display_name'] ?? '')));
            $group = $groups[$object] ?? $named[$object] ?? null;
            $parents[$id] = ($group !== null && $group !== $id) ? $group : $rootId;
        }
        return $parents;
    }

    /**
     * One resource's privileges in tree order.
     *
     * @param list<array<string, mixed>> $privileges one resource's rows, in display order
     * @param array<int, int|null>|null $parentOf privilege_id => parent id; null to use the rules.
     *        A parent outside these rows, or one that would make a loop, puts the row at the top.
     * @return list<array<string, mixed>> the same rows, each with depth (0 = top),
     *         parent_id (int|null), is_last (last of its siblings) and guides: per
     *         level above the row, whether that level's line carries on below it
     */
    public static function order(array $privileges, ?array $parentOf = null): array
    {
        $parentOf ??= self::parentsByName($privileges);
        $ids = array_flip(array_map(fn($p) => (int) $p['privilege_id'], $privileges));

        $children = [];
        foreach ($privileges as $p) {
            $id = (int) $p['privilege_id'];
            $parent = $parentOf[$id] ?? null;
            $children[($parent !== null && isset($ids[$parent]) && $parent !== $id) ? $parent : 0][] = $p;
        }

        $ordered = [];
        $placed = [];
        $walk = function (int $key, array $guides, ?int $parentId) use (&$walk, &$ordered, &$placed, $children): void {
            $siblings = $children[$key] ?? [];
            $last = array_key_last($siblings);
            foreach ($siblings as $i => $p) {
                $id = (int) $p['privilege_id'];
                $placed[$id] = true;
                $ordered[] = $p + [
                    'depth' => count($guides),
                    'parent_id' => $parentId,
                    'is_last' => $i === $last,
                    'guides' => $guides,
                ];
                $walk($id, [...$guides, $i !== $last], $id);
            }
        };
        $walk(0, [], null);

        // Rows caught in a loop never hang from the top: show them there anyway.
        foreach ($privileges as $p) {
            if (!isset($placed[(int) $p['privilege_id']])) {
                $ordered[] = $p + ['depth' => 0, 'parent_id' => null, 'is_last' => true, 'guides' => []];
            }
        }
        return $ordered;
    }

    /**
     * The stored parents: privilege_id => parent privilege_id. A parent name
     * found in the same resource wins over the same name elsewhere.
     *
     * @return array<int, int>
     */
    public static function storedParents(DatabaseService $db): array
    {
        // Before the 5.9.8 migration there is nothing stored.
        if (empty($db->rawQuery("SHOW COLUMNS FROM `privileges` LIKE 'parent_privilege'"))) {
            return [];
        }
        $rows = $db->rawQuery(
            "SELECT c.privilege_id AS child, p.privilege_id AS parent
               FROM privileges c
               JOIN privileges p ON p.privilege_name = c.parent_privilege AND p.privilege_id <> c.privilege_id
              ORDER BY c.privilege_id, (p.resource_id = c.resource_id) DESC, p.privilege_id"
        ) ?: [];
        $parentOf = [];
        foreach ($rows as $row) {
            $parentOf[(int) $row['child']] ??= (int) $row['parent'];
        }
        return $parentOf;
    }

    /**
     * Grants every parent of a granted privilege, up the chain: a role saved
     * with "Edit" also gets the list page.
     *
     * @param array<int|string, string> $resource the form's resource[<id>] => allow|deny
     * @param array<int, int> $parentOf privilege_id => parent privilege_id
     * @return array<int|string, string>
     */
    public static function grantParents(array $resource, array $parentOf): array
    {
        foreach (array_keys($resource) as $id) {
            if ($resource[$id] !== 'allow') {
                continue;
            }
            $seen = [];
            $current = (int) $id;
            while (isset($parentOf[$current]) && !isset($seen[$current])) {
                $seen[$current] = true;
                $current = $parentOf[$current];
                $resource[$current] = 'allow';
            }
        }
        return $resource;
    }

    private static function words(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower($name)));
    }

    /** @return array{0: string, 1: string} first word, and the rest made singular */
    private static function split(string $name): array
    {
        $parts = explode(' ', $name, 2);
        return [$parts[0], self::singular($parts[1] ?? '')];
    }

    /** The last word singular: reasons -> reason, batches -> batch, comorbidities -> comorbidity. */
    private static function singular(string $text): string
    {
        return (string) preg_replace(
            ['/ies$/', '/(ch|sh|x|ss)es$/', '/(?<!s)s$/'],
            ['y', '$1', ''],
            $text,
            1
        );
    }
}
