<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Orders one resource's privileges as a tree for the role privilege editor.
 *
 * The tree comes from the privilege names until privileges record what they
 * need themselves:
 *
 * - The resource's list page, named "Access" or "View", is the root. Every
 *   other privilege of the resource sits under it.
 * - "Add X", "Edit X" and the like sit under "Manage X" or "View X" when the
 *   resource has one ("View VL Manifests" holds "Add VL Manifests"). A final
 *   "s" is ignored, so "Add Sample Rejection Reason" finds
 *   "Manage Sample Rejection Reasons".
 * - A resource with no list page, such as a set of reports, stays flat.
 */
final class PrivilegeTree
{
    private const ROOT_NAMES = ['access', 'view'];
    private const GROUP_VERBS = ['manage', 'view'];

    /**
     * @param list<array<string, mixed>> $privileges one resource's rows, in display order,
     *        each with privilege_id and display_name
     * @return list<array<string, mixed>> the same rows in tree order, each with
     *         depth (0, 1, 2), parent_id (int|null) and is_last (last of its siblings)
     */
    public static function order(array $privileges): array
    {
        $rootId = null;
        $groups = [];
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
        }

        $parents = [];
        foreach ($privileges as $p) {
            $id = (int) $p['privilege_id'];
            if ($id === $rootId) {
                $parents[$id] = null;
                continue;
            }
            [, $object] = self::split(self::words((string) ($p['display_name'] ?? '')));
            $group = $groups[$object] ?? null;
            $parents[$id] = ($group !== null && $group !== $id) ? $group : $rootId;
        }

        $children = [];
        foreach ($privileges as $p) {
            $children[$parents[(int) $p['privilege_id']] ?? 0][] = $p;
        }

        $ordered = [];
        $walk = function (int $parentKey, int $depth, ?int $parentId) use (&$walk, &$ordered, $children): void {
            $siblings = $children[$parentKey] ?? [];
            foreach ($siblings as $i => $p) {
                $id = (int) $p['privilege_id'];
                $ordered[] = $p + [
                    'depth' => $depth,
                    'parent_id' => $parentId,
                    'is_last' => $i === array_key_last($siblings),
                ];
                $walk($id, $depth + 1, $id);
            }
        };
        $walk(0, 0, null);
        return $ordered;
    }

    private static function words(string $name): string
    {
        return trim((string) preg_replace('/\s+/', ' ', mb_strtolower($name)));
    }

    /** @return array{0: string, 1: string} first word, and the rest without a final "s" */
    private static function split(string $name): array
    {
        $parts = explode(' ', $name, 2);
        return [$parts[0], rtrim($parts[1] ?? '', 's')];
    }
}
