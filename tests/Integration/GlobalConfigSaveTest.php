<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Saving the general settings page (global-config/global-config-helper.php).
 *
 * Each setting is written by its own name. A save never touches a setting the
 * form did not send, and a stamped write records who changed the setting.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GlobalConfigSaveTest extends TestCase
{
    private const DATABASE = 'intelis_global_config_save_test';
    private const OLD_STAMP = '2020-01-01 00:00:00';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'roles', 'user_details',
            'activity_log',
        ]);
        LegacyAppHarness::seedDefaults('global_config');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE global_config SET updated_datetime = ?, updated_by = ?',
            [self::OLD_STAMP, 'nobody']
        );
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = 'old-logo.png' WHERE name = 'logo'");
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testASaveWritesOnlyTheSettingsTheFormSent(): void
    {
        $this->save([
            'vl_monthly_target' => ' 250 ',
            'r_mandatory_fields' => ['art_no', 'sample_code'],
        ]);

        self::assertSame(['250', 'saver'], $this->setting('vl_monthly_target'));
        self::assertSame(['art_no,sample_code', 'saver'], $this->setting('r_mandatory_fields'));
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
        self::assertSame('nobody', $this->setting('eid_sample_code')[1]);
    }

    #[RunInSeparateProcess]
    public function testTheCovidConfirmatorySettingStampsItselfAndNotTheLogo(): void
    {
        $this->save(['covid19PositiveConfirmatoryTestsRequiredByCentralLab' => ' yes ']);

        self::assertSame(
            ['yes', 'saver'],
            $this->setting('covid19_positive_confirmatory_tests_required_by_central_lab')
        );
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
    }

    #[RunInSeparateProcess]
    public function testRemovingTheLogoClearsOnlyTheLogo(): void
    {
        $logo = $this->logoFile('logo-to-remove.png');

        $this->save(['removedLogoImage' => 'logo-to-remove.png']);

        self::assertFileDoesNotExist($logo);
        self::assertSame([null, 'saver'], $this->setting('logo'));
        self::assertSame('nobody', $this->setting('instance_type')[1]);
    }

    #[RunInSeparateProcess]
    public function testReportTemplatesSaveOnlyTheReportFormat(): void
    {
        $this->save(['reportFormat' => [
            'test_type' => ['vl'],
            'old_template' => ['default.pdf'],
            'header_margin' => ['20'],
        ]]);

        self::assertSame(
            ['vl' => ['file' => 'default.pdf', 'mtop' => '20']],
            json_decode((string) $this->setting('report_format')[0], true)
        );
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function save(array $post): void
    {
        // The page privilege the helper checks (_requirePrivilege)
        LegacyAppHarness::withSession([
            'userId' => 'saver',
            'privileges' => ['/global-config/edit-global-config.php' => '/global-config/edit-global-config.php'],
        ]);
        $request = LegacyAppHarness::withPost($post, '/global-config/global-config-helper.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);
    }

    private function logoFile(string $name): string
    {
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'png');
        $this->files[] = $path;
        return $path;
    }

    /**
     * @return array{0: ?string, 1: ?string} the value and who last changed it
     */
    private function setting(string $name): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT value, updated_by FROM global_config WHERE name = ?',
            [$name]
        );
        self::assertIsArray($row, "No $name setting");
        return [$row['value'], $row['updated_by']];
    }
}
