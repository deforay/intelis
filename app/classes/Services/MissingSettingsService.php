<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\FileCacheUtility;
use RuntimeException;

/**
 * Adds the global_config rows that a server lacks. The General Configuration page changes
 * existing rows only, so without its row a setting can never be saved.
 *
 * It never changes or deletes a row that is there. sys/settings/missing-settings.php
 * has the value for each setting.
 */
final readonly class MissingSettingsService
{
    /** The order of the values in sql/init.sql. An upgraded server can have the columns in another order. */
    public const array SEED_COLUMNS = [
        'display_name', 'name', 'value', 'instance_id', 'category',
        'remote_sync_needed', 'updated_datetime', 'updated_by', 'status',
    ];

    public function __construct(private DatabaseService $db, private FileCacheUtility $fileCache)
    {
    }

    /**
     * @return array<string, string|null> the value of each setting that was added, by name
     */
    public function addMissing(): array
    {
        $rules = self::rules();
        $repairable = [...$rules['same_as_new_installation'], ...array_keys($rules['other_value'])];

        // MySQL compares the names without their case, so "Logo" is "logo" here too.
        $present = array_map(
            strtolower(...),
            array_column($this->db->rawQuery('SELECT name FROM global_config') ?: [], 'name')
        );
        $missing = array_diff($repairable, $present);
        if ($missing === []) {
            return [];
        }

        $added = [];
        foreach ($this->newInstallationRows($missing) as $row) {
            $name = (string) $row['name'];
            $value = array_key_exists($name, $rules['other_value']) ? $rules['other_value'][$name] : $row['value'];
            // With no date, an STS does not send the row to its labs, where it could replace what
            // a lab chose. The date comes when somebody saves the setting.
            $this->db->rawQuery(
                'INSERT IGNORE INTO global_config
                    (display_name, name, value, category, remote_sync_needed, updated_datetime, updated_by, status)
                    VALUES (?, ?, ?, ?, ?, NULL, NULL, ?)',
                [$row['display_name'], $name, $value, $row['category'], $row['remote_sync_needed'], $row['status']]
            );
            // Another run, or a sync, can have added the row since we looked. Its value stays.
            if ($this->db->count > 0) {
                $added[$name] = $value;
            }
        }
        $this->fileCache->delete('app_global_config');

        return $added;
    }

    /**
     * @return array{same_as_new_installation: list<string>, other_value: array<string, string>,
     *               needs_a_person: array<string, string>, never_added: list<string>,
     *               not_on_the_page: list<string>}
     */
    public static function rules(): array
    {
        return require ROOT_PATH . '/sys/settings/missing-settings.php';
    }

    /**
     * The rows of sql/init.sql with these names. MySQL reads the INSERT into a temporary
     * table, so quotes and brackets in a value need no parser here.
     *
     * @param array<string> $names
     * @return list<array<string, mixed>>
     */
    private function newInstallationRows(array $names): array
    {
        $insert = 'INSERT INTO `global_config` VALUES ';
        $seeds = [];
        foreach (file(ROOT_PATH . '/sql/init.sql') ?: [] as $line) {
            if (str_starts_with($line, $insert)) {
                $seeds[] = 'INSERT INTO `new_installation_settings` (`' . implode('`, `', self::SEED_COLUMNS) . '`) VALUES '
                    . rtrim(substr($line, strlen($insert)), ";\r\n");
            }
        }
        if ($seeds === []) {
            throw new RuntimeException('sql/init.sql has no settings.');
        }

        $this->db->rawQuery('DROP TEMPORARY TABLE IF EXISTS `new_installation_settings`');
        $this->db->rawQuery('CREATE TEMPORARY TABLE `new_installation_settings` LIKE `global_config`');
        try {
            foreach ($seeds as $seed) {
                $this->db->rawQuery($seed);
            }
            return $this->db->rawQuery(
                'SELECT * FROM `new_installation_settings` WHERE name IN ('
                    . implode(', ', array_fill(0, count($names), '?')) . ') ORDER BY name',
                array_values($names)
            ) ?: [];
        } finally {
            $this->db->rawQuery('DROP TEMPORARY TABLE IF EXISTS `new_installation_settings`');
        }
    }
}
