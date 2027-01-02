<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\MissingSettingsService;
use App\Services\STS\MetadataSyncScope;
use App\Services\STS\MetadataTokenGate;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * An update adds the settings that a server lacks, and leaves the saved ones alone.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class MissingSettingsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database('intelis_missing_settings_test'), ['global_config', 'system_config']);
        LegacyAppHarness::seedDefaults('global_config');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testMissingSettingsAreAddedAndASecondRunChangesNothing(): void
    {
        $before = $this->rows();
        $deleted = ['app_locale', 'barcode_format', 'remote_commands_enabled', 'default_csv_enclosure', 'logo'];
        $this->delete(...$deleted);

        self::assertSame([
            'app_locale' => 'en_US',
            'barcode_format' => 'C39',
            'default_csv_enclosure' => '"',
            'logo' => null,
            'remote_commands_enabled' => 'no',
        ], $this->service()->addMissing());

        $after = $this->rows();
        // The label, the category and the rest are those of a new installation.
        foreach ($deleted as $name) {
            self::assertNull($after[$name]['updated_datetime'], $name);
            self::assertSame(
                array_diff_key($before[$name], ['value' => 1, 'updated_datetime' => 1]),
                array_diff_key($after[$name], ['value' => 1, 'updated_datetime' => 1])
            );
            unset($before[$name]);
        }
        self::assertSame($before, array_intersect_key($after, $before));

        self::assertSame([], $this->service()->addMissing());
        self::assertSame($after, $this->rows());
    }

    public function testSavedSettingsStayAlsoWhenEmptyOrInOtherCase(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = '' WHERE name = 'app_locale'");
        $db->rawQuery("UPDATE global_config SET value = NULL WHERE name = 'barcode_format'");
        $db->rawQuery("UPDATE global_config SET value = 'yes' WHERE name = 'remote_commands_enabled'");
        $db->rawQuery("UPDATE global_config SET name = 'Logo', value = 'ours.png' WHERE name = 'logo'");
        $before = $this->rows();

        self::assertSame([], $this->service()->addMissing());
        self::assertSame($before, $this->rows());
    }

    public function testEverythingIsAddedExceptTheCountryFormAndTheSharedKeys(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM global_config');

        $added = $this->service()->addMissing();

        $rules = MissingSettingsService::rules();
        self::assertCount(count($rules['same_as_new_installation']) + count($rules['other_value']), $added);
        foreach (['vl_form', 'key', 'smart_connect_enrollment_key'] as $name) {
            self::assertArrayNotHasKey($name, $added);
        }
        $saved = array_column($this->rows(), 'value', 'name');
        foreach ($rules['other_value'] as $name => $value) {
            self::assertSame($value, $saved[$name], $name);
        }
        ksort($added);
        ksort($saved);
        self::assertSame($added, $saved, 'It reports what it saved.');
    }

    /** Migration 5.7.61 adds instance_id as the last column. sql/init.sql has it fourth. */
    public function testAnUpgradedServerWithAnotherColumnOrderGetsTheSameRows(): void
    {
        $db = LegacyAppHarness::db();
        $this->delete('app_locale', 'barcode_format');
        $this->service()->addMissing();
        $expected = $this->rows();

        $db->rawQuery('ALTER TABLE global_config MODIFY instance_id VARCHAR(50) NULL DEFAULT NULL AFTER status');
        try {
            $this->delete('app_locale', 'barcode_format');
            self::assertSame(
                ['app_locale' => 'en_US', 'barcode_format' => 'C39'],
                $this->service()->addMissing()
            );
            // assertEquals: the same values by column name, in any order.
            self::assertEquals($expected, $this->rows());
        } finally {
            $db->rawQuery('ALTER TABLE global_config MODIFY instance_id VARCHAR(50) NULL DEFAULT NULL AFTER value');
        }
    }

    /** MySQL takes this name for the same one, as it does a row that another run has just added. */
    public function testARowThatIsThereAfterAllIsNotReportedAsAdded(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET name = 'app_localé', value = 'fr_FR' WHERE name = 'app_locale'");

        self::assertSame([], $this->service()->addMissing());
        self::assertSame('fr_FR', $this->rows()['app_localé']['value']);
    }

    /** A lab that syncs for the first time asks for every setting. Even then the row stays on the STS. */
    public function testAnStsSendsAnAddedSettingToNoLabUntilSomebodySavesIt(): void
    {
        $this->delete('remote_commands_enabled');
        $this->service()->addMissing();

        foreach ([null, '1999-01-01 00:00:00'] as $labHas) {
            $sent = $this->sentToLab($labHas);
            self::assertNotContains('remote_commands_enabled', $sent);
            self::assertContains('allow_remote_upgrade', $sent, 'The other settings still go to the lab.');
        }

        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE global_config SET value = 'yes', updated_datetime = '2031-01-01 00:00:00'
                WHERE name = 'remote_commands_enabled'"
        );
        self::assertContains('remote_commands_enabled', $this->sentToLab(null));

        // A lab gets only what is newer than its own, and never a setting of this server alone.
        $db->rawQuery("UPDATE global_config SET updated_datetime = '2031-01-01 00:00:00' WHERE name = 'header'");
        // The shared keys always go, whatever their date.
        $sent = fn(string $labHas): array => array_values(
            array_diff($this->sentToLab($labHas), MetadataTokenGate::SECRET_CONFIG)
        );
        self::assertSame(['remote_commands_enabled'], $sent('2030-01-01 00:00:00'));
        self::assertSame([], $sent('2031-01-01 00:00:00'));
    }

    public function testTheNextPageReadsTheAddedSetting(): void
    {
        $general = ContainerRegistry::get(CommonService::class);
        $this->delete('app_locale');
        ContainerRegistry::get(FileCacheUtility::class)->delete('app_global_config');
        self::assertNull($general->getGlobalConfig('app_locale'));

        $this->service()->addMissing();

        self::assertSame('en_US', $general->getGlobalConfig('app_locale'));
    }

    public function testTheScriptSaysWhatItAddedAndWhereToChangeItAndIsSilentAfterThat(): void
    {
        $this->delete('app_locale', 'header', 'allow_remote_upgrade');

        $run = LegacyAppHarness::runCliInProcess('bin/setup/fix-settings.php');
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(<<<'TEXT'

            This update added 3 settings that were missing on this server:

              - allow_remote_upgrade was set to no
              - app_locale was set to en_US
              - header was left empty

            You do not need to do anything. Your other settings did not change.
            You can change settings in Admin > Settings > General Configuration.


            TEXT, $run['output']);

        $again = LegacyAppHarness::runCliInProcess('bin/setup/fix-settings.php');
        self::assertSame(['exit' => 0, 'output' => ''], $again);
    }

    public function testTheScriptDoesNotSendTheOperatorToAPageWithoutTheSetting(): void
    {
        $this->delete('allow_remote_upgrade');

        $run = LegacyAppHarness::runCliInProcess('bin/setup/fix-settings.php');

        self::assertStringContainsString('This update added 1 setting that was missing', $run['output']);
        self::assertStringContainsString('allow_remote_upgrade was set to no', $run['output']);
        self::assertStringNotContainsString('General Configuration', $run['output']);
    }

    /** The server works without the rows, so a failure must not stop the update. */
    public function testAFailureDoesNotStopTheUpdate(): void
    {
        LegacyAppHarness::db()->rawQuery('RENAME TABLE global_config TO global_config_gone');
        try {
            $run = LegacyAppHarness::runCliInProcess('bin/setup/fix-settings.php');
        } finally {
            LegacyAppHarness::db()->rawQuery('RENAME TABLE global_config_gone TO global_config');
        }
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertStringContainsString('Could not add the missing settings', $run['output']);
    }

    public function testTheMigrationCorrectsOnlyTheWrongLanguage(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['en_EN' => 'en_US', 'fr_FR' => 'fr_FR'] as $saved => $expected) {
            $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'app_locale'", [$saved]);
            $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.48.sql');
            $sql = (string) preg_replace('/^--.*$/m', '', $sql);
            foreach (array_filter(array_map(trim(...), explode(";\n", $sql))) as $statement) {
                $db->rawQuery($statement);
            }
            self::assertSame($expected, $this->rows()['app_locale']['value']);
        }
    }

    private function service(): MissingSettingsService
    {
        return ContainerRegistry::get(MissingSettingsService::class);
    }

    private function delete(string ...$names): void
    {
        foreach ($names as $name) {
            LegacyAppHarness::db()->rawQuery('DELETE FROM global_config WHERE name = ?', [$name]);
        }
    }

    /**
     * The settings that sts-metadata-sender.php selects for a lab whose newest setting has this date.
     *
     * @return list<string>
     */
    private function sentToLab(?string $labHas): array
    {
        $condition = MetadataTokenGate::globalConfigCondition(
            MetadataTokenGate::WITH_TOKEN,
            MetadataSyncScope::globalConfigCondition(['globalConfigLastModified' => $labHas])
        );
        // Not fetchDataFromTable(): that keeps its answer for some seconds.
        $rows = LegacyAppHarness::db()->rawQuery("SELECT name FROM global_config WHERE $condition");
        return array_column($rows, 'name');
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(): array
    {
        $rows = LegacyAppHarness::db()->rawQuery('SELECT * FROM global_config ORDER BY name');
        return array_column($rows, null, 'name');
    }
}
