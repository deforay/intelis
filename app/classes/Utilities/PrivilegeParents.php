<?php

declare(strict_types=1);

namespace App\Utilities;

use InvalidArgumentException;

/**
 * The parent of every privilege: the rules in PrivilegeTree::parentsByName(),
 * then the exceptions set by hand in sys/privileges/parents.json.
 *
 * The file maps a child privilege_name to its parent's privilege_name, or to
 * null for no parent, with a short reason for reviewers:
 *
 *     { "/vl/reference/add-vl-results.php": { "parent": "/vl/reference/vl-results.php", "why": "" } }
 *
 * bin/setup/update-privileges.php stores the result in privileges.parent_privilege.
 * Developers edit the file with composer dev-ui, or by hand.
 */
final class PrivilegeParents
{
    public const RELATIVE_FILE = 'sys/privileges/parents.json';
    private const MAX_ENTRIES = 2000;
    private const MAX_LENGTH = 255;

    public static function defaultFile(): string
    {
        return ROOT_PATH . '/' . self::RELATIVE_FILE;
    }

    /**
     * Reads the exceptions file. A missing file means no exceptions.
     *
     * @return array<string, array{parent: string|null, why: string}>
     * @throws InvalidArgumentException when the file is not the expected shape
     */
    public static function load(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            throw new InvalidArgumentException("$file is not a JSON object.");
        }
        return self::normalize($data);
    }

    /**
     * Checks the shape of an exceptions map and returns it in canonical form.
     *
     * @param array<mixed> $data
     * @return array<string, array{parent: string|null, why: string}>
     * @throws InvalidArgumentException naming the first bad entry
     */
    public static function normalize(array $data): array
    {
        if (count($data) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('Too many exceptions.');
        }
        $out = [];
        foreach ($data as $child => $entry) {
            $child = (string) $child;
            if ($child === '' || mb_strlen($child) > self::MAX_LENGTH || !is_array($entry)) {
                throw new InvalidArgumentException("The entry for \"$child\" is not {\"parent\": ..., \"why\": ...}.");
            }
            $parent = $entry['parent'] ?? null;
            $why = $entry['why'] ?? '';
            $parentOk = $parent === null
                || (is_string($parent) && $parent !== '' && mb_strlen($parent) <= self::MAX_LENGTH);
            $whyOk = is_string($why) && mb_strlen($why) <= 500;
            if (!$parentOk || !$whyOk || array_diff(array_keys($entry), ['parent', 'why'])) {
                throw new InvalidArgumentException("The entry for \"$child\" is not {\"parent\": ..., \"why\": ...}.");
            }
            $out[$child] = ['parent' => $parent, 'why' => trim($why)];
        }
        return $out;
    }

    /**
     * The file's text for an exceptions map: sorted, so a change is a small diff.
     *
     * @param array<string, array{parent: string|null, why: string}> $exceptions
     */
    public static function encode(array $exceptions): string
    {
        ksort($exceptions, SORT_STRING);
        $json = json_encode(
            $exceptions === [] ? new \stdClass() : $exceptions,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
        return $json . "\n";
    }

    /**
     * Parents by the rules alone.
     *
     * @param list<array<string, mixed>> $rows every privilege, in display order, with
     *        privilege_id, resource_id, privilege_name and display_name
     * @return array<int, int|null> privilege_id => parent privilege_id
     */
    public static function ruleParents(array $rows): array
    {
        $byResource = [];
        foreach ($rows as $row) {
            $byResource[(string) $row['resource_id']][] = $row;
        }
        $parents = [];
        foreach ($byResource as $resourceRows) {
            $parents += PrivilegeTree::parentsByName($resourceRows);
        }
        return $parents;
    }

    /**
     * Parents by the rules, then the exceptions. An exception is left out, and
     * its privilege keeps the rule's parent, when its parent is not in the
     * child's resource or would make a loop. problems() reports both.
     *
     * @param list<array<string, mixed>> $rows as for ruleParents()
     * @param array<string, array{parent: string|null, why: string}> $exceptions
     * @return array<int, int|null> privilege_id => parent privilege_id
     */
    public static function resolve(array $rows, array $exceptions): array
    {
        return self::apply($rows, $exceptions, true);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, array{parent: string|null, why: string}> $exceptions
     * @param bool $skipLoops false to keep loops, so problems() can name them
     * @return array<int, int|null>
     */
    private static function apply(array $rows, array $exceptions, bool $skipLoops): array
    {
        $parents = self::ruleParents($rows);
        $idIn = self::idsByResourceAndName($rows);
        foreach ($rows as $row) {
            $name = (string) $row['privilege_name'];
            if (!array_key_exists($name, $exceptions)) {
                continue;
            }
            $parentName = $exceptions[$name]['parent'];
            if ($parentName === null) {
                $parents[(int) $row['privilege_id']] = null;
                continue;
            }
            $id = (int) $row['privilege_id'];
            $parentId = $idIn[(string) $row['resource_id']][$parentName] ?? null;
            if ($parentId === null || $parentId === $id) {
                continue;
            }
            $parents[$id] = $parentId;
        }
        return $skipLoops ? self::breakLoops($parents, self::ruleParents($rows)) : $parents;
    }

    /**
     * What is wrong with an exceptions map, in words for the developer.
     *
     * @param list<array<string, mixed>> $rows as for ruleParents()
     * @param array<string, array{parent: string|null, why: string}> $exceptions
     * @return list<string> empty when every exception can be used
     */
    public static function problems(array $rows, array $exceptions): array
    {
        $idIn = self::idsByResourceAndName($rows);
        $known = [];
        foreach ($rows as $row) {
            $known[(string) $row['privilege_name']][] = $row;
        }

        $problems = [];
        foreach ($exceptions as $child => $entry) {
            if (!isset($known[$child])) {
                $problems[] = "No privilege is named $child.";
                continue;
            }
            $parent = $entry['parent'];
            if ($parent === null) {
                continue;
            }
            if ($parent === $child) {
                $problems[] = "$child cannot be its own parent.";
                continue;
            }
            foreach ($known[$child] as $row) {
                if (!isset($idIn[(string) $row['resource_id']][$parent])) {
                    $problems[] = "$parent is not in the same resource as $child ({$row['resource_id']}).";
                }
            }
        }

        $parents = self::apply($rows, $exceptions, false);
        $nameOf = [];
        foreach ($rows as $row) {
            $nameOf[(int) $row['privilege_id']] = (string) $row['privilege_name'];
        }
        foreach (self::loops($parents) as $loop) {
            $problems[] = 'These privileges are each other\'s parents: '
                . implode(' > ', array_map(fn($i) => $nameOf[$i], $loop)) . '.';
        }
        return array_values(array_unique($problems));
    }

    /**
     * Every privilege in a loop goes back to the rule's parent, until no loop
     * is left: going back can close a new loop through other exceptions. The
     * rules make no loops, so each round undoes at least one exception, and
     * this ends.
     *
     * @param array<int, int|null> $parents with every exception applied
     * @param array<int, int|null> $rule
     * @return array<int, int|null>
     */
    private static function breakLoops(array $parents, array $rule): array
    {
        while ($loops = self::loops($parents)) {
            foreach ($loops as $loop) {
                foreach ($loop as $id) {
                    $parents[$id] = $rule[$id] ?? null;
                }
            }
        }
        return $parents;
    }

    /**
     * @param array<int, int|null> $parents
     * @return list<list<int>> each loop once, from its lowest id
     */
    private static function loops(array $parents): array
    {
        $loops = [];
        foreach (array_keys($parents) as $start) {
            $seen = [];
            for ($id = $start; $id !== null && !isset($seen[$id]); $id = $parents[$id] ?? null) {
                $seen[$id] = true;
            }
            if ($id === $start && $start === min(array_keys($seen))) {
                $loops[] = array_keys($seen);
            }
        }
        return $loops;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, int>> resource_id => privilege_name => first privilege_id
     */
    private static function idsByResourceAndName(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            $ids[(string) $row['resource_id']][(string) $row['privilege_name']] ??= (int) $row['privilege_id'];
        }
        return $ids;
    }
}
