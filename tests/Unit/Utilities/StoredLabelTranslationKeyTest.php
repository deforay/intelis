<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every menu and privilege name a database stores is a translation key in the code.
 *
 * The menu prints _translate($menu['display_text']) and the privilege matrix prints
 * _translate($privilege['display_name']). The catalogs are built from the keys
 * the code names, so a stored name that the code does not name is never
 * translated. When the code renamed "E-mail Test Result" to "Email Test Results",
 * seven module menus kept the old name and showed in English to French users.
 *
 * The names checked are the rows in sql/init.sql, with each rename made by a
 * migration a fresh install still runs (UPDATE ... SET display_text/display_name
 * = 'new' WHERE ... = 'old'). A fresh install runs only the migrations above the
 * seed's sc_version, so a rename at or below it must already be in the seed.
 */
final class StoredLabelTranslationKeyTest extends TestCase
{
    /** table => [column, position of the column in the INSERT row] */
    private const LABELS = [
        's_app_menu' => ['display_text', 4],
        'privileges' => ['display_name', 5],
    ];

    public function testEveryStoredMenuAndPrivilegeNameIsATranslationKey(): void
    {
        $root = dirname(__DIR__, 3);
        $keys = self::translationKeys("$root/app");
        $init = (string) file_get_contents("$root/sql/init.sql");
        $this->assertSame(1, preg_match("/'sc_version','([0-9.]+)'/", $init, $seed), 'sql/init.sql has no sc_version.');
        $renames = self::renames("$root/sys/migrations", $seed[1]);

        $missing = [];
        foreach (self::LABELS as $table => [$column, $position]) {
            $names = self::storedNames($init, $table, $position);
            $this->assertGreaterThan(100, count($names), "Read too few $table rows from sql/init.sql.");
            foreach ($names as $name) {
                $name = $renames[$table][$name] ?? $name;
                if (!isset($keys[$name])) {
                    $missing[] = "$table.$column: $name";
                }
            }
        }

        $this->assertSame(
            [],
            array_values(array_unique($missing)),
            'Rename the stored name in a migration, or name it with _translate() in the code.'
        );
    }

    public function testARenameInAMigrationIsFollowed(): void
    {
        $renames = self::renames(dirname(__DIR__, 3) . '/sys/migrations', '0');

        $this->assertSame('Email Test Results', $renames['s_app_menu']['E-mail Test Result'] ?? null);
        $this->assertSame('Add Geographical Division', $renames['privileges']['Add Geographical Divisions'] ?? null);
    }

    /** @return array<string, true> */
    private static function translationKeys(string $dir): array
    {
        $keys = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/_(?:translate|jsTranslate|htmlTranslate)\(\s*"((?:[^"\\\\]|\\\\.)*)"/', $source, $m);
            foreach ($m[1] as $key) {
                $keys[stripcslashes($key)] = true;
            }
            preg_match_all("/_(?:translate|jsTranslate|htmlTranslate)\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $m);
            foreach ($m[1] as $key) {
                $keys[str_replace("\\'", "'", $key)] = true;
            }
        }
        return $keys;
    }

    /**
     * Renames made by the migrations above $after, in version order, so a name
     * renamed twice ends at its last name.
     *
     * @return array<string, array<string, string>> table => old name => new name
     */
    private static function renames(string $dir, string $after): array
    {
        $files = array_filter(
            glob("$dir/*.sql") ?: [],
            static fn (string $file): bool => version_compare(basename($file, '.sql'), $after, '>')
        );
        usort(
            $files,
            static fn (string $a, string $b): int => version_compare(basename($a, '.sql'), basename($b, '.sql'))
        );

        $renames = [];
        foreach ($files as $file) {
            $sql = (string) file_get_contents($file);
            foreach (self::LABELS as $table => [$column]) {
                $pattern = '/UPDATE\s+`?' . $table . '`?\s+SET\s+`?' . $column . "`?\\s*=\\s*'((?:[^'\\\\]|\\\\.)*)'"
                    . '\s+WHERE\s+`?' . $column . "`?\\s*=\\s*'((?:[^'\\\\]|\\\\.)*)'\\s*;/i";
                preg_match_all($pattern, $sql, $m, PREG_SET_ORDER);
                foreach ($m as [, $new, $old]) {
                    foreach ($renames[$table] ?? [] as $original => $current) {
                        if ($current === $old) {
                            $renames[$table][$original] = $new;
                        }
                    }
                    $renames[$table][$old] = $new;
                }
            }
        }
        return $renames;
    }

    /** @return list<string> */
    private static function storedNames(string $init, string $table, int $position): array
    {
        $prefix = 'INSERT INTO `' . $table . '` VALUES ';
        foreach (explode("\n", $init) as $line) {
            if (!str_starts_with($line, $prefix)) {
                continue;
            }
            preg_match_all("/\\(((?:'(?:[^'\\\\]|\\\\.)*'|[^()'])*)\\)/", substr($line, strlen($prefix)), $rows);
            $names = [];
            foreach ($rows[1] as $row) {
                preg_match_all("/'(?:[^'\\\\]|\\\\.)*'|NULL|[^,]+/", $row, $fields);
                $value = $fields[0][$position] ?? 'NULL';
                if ($value !== 'NULL' && $value !== "''") {
                    $names[] = stripcslashes(substr($value, 1, -1));
                }
            }
            return $names;
        }
        self::fail("sql/init.sql has no rows for $table.");
    }
}
