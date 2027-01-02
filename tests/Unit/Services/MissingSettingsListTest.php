<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\MissingSettingsService;
use App\Services\STS\MetadataTokenGate;
use PHPUnit\Framework\TestCase;

/** sys/settings/missing-settings.php decides about every setting of sql/init.sql. */
final class MissingSettingsListTest extends TestCase
{
    public function testEverySettingOfANewInstallationIsOnExactlyOneList(): void
    {
        $rules = MissingSettingsService::rules();
        $listed = [
            ...$rules['same_as_new_installation'],
            ...array_keys($rules['other_value']),
            ...array_keys($rules['needs_a_person']),
            ...$rules['never_added'],
        ];
        $seeded = $this->seededSettings();
        self::assertGreaterThan(100, count($seeded));

        $notListed = array_values(array_diff($seeded, $listed));
        self::assertSame([], $notListed, 'Add the new setting to sys/settings/missing-settings.php.');
        self::assertSame([], array_values(array_diff($listed, $seeded)), 'These are not in sql/init.sql.');
        self::assertSame([], array_keys(array_filter(array_count_values($listed), static fn(int $n): bool => $n > 1)));
    }

    public function testTheColumnsAreThoseOfInitSqlInTheSameOrder(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/sql/init.sql');
        self::assertSame(1, preg_match('/CREATE TABLE `global_config` \((.*?)\n\)/s', $sql, $table));
        preg_match_all('/^  `(\w+)`/m', $table[1], $columns);

        self::assertSame($columns[1], MissingSettingsService::SEED_COLUMNS);
    }

    /** As the web account: another user may not be able to clear the saved copy of the settings. */
    public function testTheCommandThatTheCheckNamesRunsAsTheWebAccount(): void
    {
        $root = dirname(__DIR__, 3);
        $check = (string) file_get_contents("$root/bin/preflight.php");
        self::assertStringContainsString('run: intelis fix-settings', $check);
        self::assertMatchesRegularExpression(
            '/^    [\w:|-]*\|fix-settings\|[\w:|-]*\)\n\s+run_app_composer "\$command" "\$@" ;;/m',
            (string) file_get_contents("$root/intelis")
        );
    }

    /** An STS sends these whatever their date, so an empty row could replace the key of a lab. */
    public function testASharedSecretIsNeverAdded(): void
    {
        $rules = MissingSettingsService::rules();
        $repairable = [...$rules['same_as_new_installation'], ...array_keys($rules['other_value'])];

        self::assertSame([], array_values(array_intersect(MetadataTokenGate::SECRET_CONFIG, $repairable)));
    }

    public function testTheListKnowsWhichSettingsThePageShows(): void
    {
        $rules = MissingSettingsService::rules();
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/app/global-config/edit-global-config.php');
        // The page names these two fields in its own way, and global-config-helper.php saves them.
        $ownName = [
            'covid19_positive_confirmatory_tests_required_by_central_lab'
                => 'covid19PositiveConfirmatoryTestsRequiredByCentralLab',
            'report_format' => 'reportFormat[report_template][]',
        ];
        $hidden = [];
        foreach ([...$rules['same_as_new_installation'], ...array_keys($rules['other_value'])] as $name) {
            $field = $ownName[$name] ?? $name;
            $test = preg_match('/^(\w*?)sample_code(?:_prefix)?$/D', $name, $parts) === 1 ? $parts[1] : 'no test';
            $isField = '/name="' . preg_quote($field, '/') . '"'
                . '|\$show(?:YesNo|Days|Number|Text|LongText|Choice)\(\s*\'' . $name . '\''
                . '|\$showSampleId\(\'' . $test . '\'/';
            if (preg_match($isField, $page) !== 1) {
                $hidden[] = $name;
            }
        }
        sort($hidden);

        self::assertSame($hidden, $rules['not_on_the_page']);
    }

    /** @return list<string> */
    private function seededSettings(): array
    {
        $value = "(?:NULL|'(?:[^'\\\\]|\\\\.|'')*+')";
        $names = [];
        foreach (file(dirname(__DIR__, 3) . '/sql/init.sql') ?: [] as $line) {
            if (str_starts_with($line, 'INSERT INTO `global_config` VALUES ')) {
                preg_match_all("/\\({$value},'([^']+)'(?:,{$value})*+\\)[,;]/", $line, $rows);
                array_push($names, ...$rows[1]);
            }
        }
        return $names;
    }
}
