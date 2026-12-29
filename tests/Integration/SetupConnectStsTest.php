<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\ConfigService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The web setup's connect page (app/setup/connect-sts.php), against a stand-in
 * STS. An STS takes a setup key once. The page used the key, then could not
 * save the STS address and did not notice: the lab needed another key.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SetupConnectStsTest extends TestCase
{
    private const DATABASE = 'intelis_setup_connect_sts_test';
    private const GOOD_KEY = '4821-0937-5562-1048';
    private const WRONG_KEY = '1111-1111-1111-1111';
    private const OLD_STS = 'https://old-sts.example.org';

    private string $folder = '';
    /** @var resource|null */
    private $sts;
    private string $stsUrl = '';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details', 'roles', 'user_details',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Testing Lab ID', 'name' => 'sc_testing_lab_id', 'value' => '7',
        ]);
        $db->insert('system_config', ['display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => 'vluser']);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'lis-instance', 'sts_token' => 'old-token']);

        $this->folder = VAR_PATH . '/setup-connect-' . bin2hex(random_bytes(6));
        mkdir($this->folder);
        $this->saveConfig(self::OLD_STS);
        putenv('INTELIS_PAGE_TEST_CONFIG_PATH=' . $this->folder);
    }

    protected function tearDown(): void
    {
        putenv('INTELIS_PAGE_TEST_CONFIG_PATH');
        if (is_resource($this->sts)) {
            proc_terminate($this->sts);
            proc_close($this->sts);
        }
        if ($this->folder !== '') {
            array_map(unlink(...), glob($this->folder . '/*') ?: []);
            rmdir($this->folder);
        }
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function configFile(): string
    {
        return $this->folder . '/config.production.php';
    }

    private function saveConfig(string $stsUrl): void
    {
        file_put_contents(
            $this->configFile(),
            '<?php return ' . var_export(['remoteURL' => $stsUrl, 'sts' => ['api_key' => '']], true) . ';'
        );
    }

    private function makeConfigReadOnly(): void
    {
        chmod($this->configFile(), 0444);
        clearstatcache();
        if (is_writable($this->configFile())) {
            self::markTestSkipped('This user can write a read-only file.');
        }
    }

    private function savedUrl(): string
    {
        return (string) (include $this->configFile())['remoteURL'];
    }

    /** @return array{token: ?string, labId: string} */
    private static function saved(): array
    {
        $db = LegacyAppHarness::db();
        $token = $db->getValue('s_vlsm_instance', 'sts_token');
        $db->whereEq('name', 'sc_testing_lab_id');
        return ['token' => $token, 'labId' => (string) $db->getValue('system_config', 'value')];
    }

    /** An STS that takes the good key once, and notes the address the LIS had saved at each call. */
    private function startSts(): void
    {
        $router = $this->folder . '/sts.php';
        file_put_contents($router, '<?php
            if ($_SERVER["REQUEST_URI"] === "/") { echo "up"; return; }
            $config = include __DIR__ . "/config.production.php";
            file_put_contents(__DIR__ . "/calls", $config["remoteURL"] . "\n", FILE_APPEND);
            $key = json_decode(file_get_contents("php://input"), true)["setupKey"] ?? "";
            header("Content-Type: application/json");
            if ($key !== "' . str_replace('-', '', self::GOOD_KEY) . '" || file_exists(__DIR__ . "/used")) {
                http_response_code(401);
                echo "{}";
                return;
            }
            touch(__DIR__ . "/used");
            if (file_exists(__DIR__ . "/lock-config")) { chmod(__DIR__ . "/config.production.php", 0444); }
            echo json_encode(["status" => "success", "labId" => 11, "labName" => "Lab Eleven", "token" => "new-token"]);
        ');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $null = ['file', '/dev/null', 'w'];
        $this->sts = proc_open([PHP_BINARY, '-S', $address, $router], [$null, $null, $null], $pipes);
        $this->stsUrl = "http://$address";
        for ($i = 0; $i < 100; $i++) {
            if (@file_get_contents($this->stsUrl . '/') === 'up') {
                return;
            }
            usleep(50000);
        }
        self::fail('the stand-in STS did not start');
    }

    /** @return list<string> */
    private function stsCalls(): array
    {
        return file_exists($this->folder . '/calls') ? file($this->folder . '/calls', FILE_IGNORE_NEW_LINES) : [];
    }

    private function connect(string $key): ?string
    {
        $page = LegacyAppHarness::runPageInProcess(
            '/setup/connect-sts.php',
            ['remoteURL' => $this->stsUrl, 'setupKey' => $key],
            []
        );
        self::assertSame(200, $page['status'], $page['body']);
        // The test process prints PHP's warnings, which the app logs: the answer is the last line.
        $lines = explode("\n", trim($page['body']));
        return json_decode((string) end($lines), true)['result'] ?? $page['body'];
    }

    public function testAKeyIsNotUsedWhenTheAddressCannotBeSavedAndWorksAfterwards(): void
    {
        $this->startSts();
        $this->makeConfigReadOnly();

        self::assertSame('failed', $this->connect(self::GOOD_KEY));
        self::assertSame([], $this->stsCalls(), 'the key never reached the STS');
        self::assertSame(self::OLD_STS, $this->savedUrl());
        self::assertSame(['token' => 'old-token', 'labId' => '7'], self::saved());

        chmod($this->configFile(), 0644);
        self::assertSame('connected', $this->connect(self::GOOD_KEY), 'the same key still works');
        self::assertSame([self::OLD_STS], $this->stsCalls(), 'no sync sees the new STS before it took the key');
        self::assertSame($this->stsUrl, $this->savedUrl());
        self::assertSame(['token' => 'new-token', 'labId' => '11'], self::saved());
    }

    public function testAWrongKeyForAnotherStsKeepsTheEarlierConnection(): void
    {
        $this->startSts();

        self::assertSame('refused', $this->connect(self::WRONG_KEY));
        self::assertSame([self::OLD_STS], $this->stsCalls());
        self::assertSame(self::OLD_STS, $this->savedUrl(), "the old token is still with its own STS's address");
        self::assertSame(['token' => 'old-token', 'labId' => '7'], self::saved());
    }

    public function testAWrongKeyForTheSameStsKeepsItsToken(): void
    {
        $this->startSts();
        $this->saveConfig($this->stsUrl . '/');

        self::assertSame('refused', $this->connect(self::WRONG_KEY));
        self::assertSame('old-token', self::saved()['token']);
    }

    /** sts-setup saved the address, and the web server cannot write the file: nothing needs saving. */
    public function testAnAddressAlreadySavedConnectsWithAReadOnlyFile(): void
    {
        $this->startSts();
        $this->saveConfig($this->stsUrl);
        $this->makeConfigReadOnly();

        self::assertSame('connected', $this->connect(self::GOOD_KEY));
        self::assertSame(['token' => 'new-token', 'labId' => '11'], self::saved());
    }

    public function testAnAddressThatCannotBeSavedAfterAllLeavesTheEarlierConnection(): void
    {
        $this->startSts();
        $this->makeConfigReadOnly();
        chmod($this->configFile(), 0644);
        touch($this->folder . '/lock-config');

        self::assertSame('failed', $this->connect(self::GOOD_KEY));
        self::assertCount(1, $this->stsCalls());
        self::assertSame(self::OLD_STS, $this->savedUrl());
        self::assertSame(['token' => 'old-token', 'labId' => '7'], self::saved());
    }

    /** @return array<string, string> the details that work, as the forms post them */
    private static function databaseFields(): array
    {
        return [
            'dbHostName' => (string) getenv('INTELIS_TEST_DB_HOST'),
            'dbUserName' => (string) getenv('INTELIS_TEST_DB_USER'),
            'dbPassword' => (string) getenv('INTELIS_TEST_DB_PASS'),
            'dbName' => TestRun::database(self::DATABASE),
            'dbPort' => (string) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
        ];
    }

    public function testFinishingSetupWithAReadOnlyFileChangesNothing(): void
    {
        $this->makeConfigReadOnly();
        $page = LegacyAppHarness::runPageInProcess('/setup/register-process.php', self::databaseFields() + [
            'loginId' => 'admin', 'userName' => 'Admin', 'email' => 'admin@example.org',
            'password' => 'Example-Pass1', 'vl_form' => '1', 'default_time_zone' => 'UTC',
            'app_locale' => 'en_US', 'remoteURL' => '', 'enabledModules' => ['vl'],
            'instanceType' => 'standalone',
        ], []);

        self::assertStringContainsString('Redirect to /setup/index.php', $page['body']);
        self::assertSame('lis-instance', LegacyAppHarness::db()->getValue('s_vlsm_instance', 'vlsm_instance_id'));
        self::assertSame('vluser', self::instanceType());
    }

    public function testTheSystemConfigurationPageWithAReadOnlyFileChangesNothing(): void
    {
        $this->makeConfigReadOnly();
        $page = LegacyAppHarness::runPageInProcess(
            '/system-admin/edit-config/system-config-helper.php',
            self::databaseFields() + [
                'sc_user_type' => 'stsmode', 'enabledModules' => ['vl'], 'remoteURL' => '',
                'vl_form' => '1', 'default_time_zone' => 'UTC',
            ],
            ['_systemAdmin' => ['userId' => 1]]
        );

        self::assertStringContainsString('Redirect to /system-admin/edit-config/index.php', $page['body']);
        self::assertSame('vluser', self::instanceType());
    }

    private static function instanceType(): string
    {
        LegacyAppHarness::db()->whereEq('name', 'sc_user_type');
        return (string) LegacyAppHarness::db()->getValue('system_config', 'value');
    }

    /** Labs ask for tokens with this key: a file that cannot be written must not stop them. */
    #[RunInSeparateProcess]
    public function testTheStsApiKeyIsStillGivenWhenItCannotBeSaved(): void
    {
        define('CONFIG_PATH', $this->folder);
        define('APPLICATION_ENV', 'testing');
        defined('SYSTEM_CONFIG') || define('SYSTEM_CONFIG', ['sts' => ['api_key' => '']]);
        $_SERVER['HTTP_HOST'] = 'sts.example.org';
        $_SERVER['HTTPS'] = 'on';
        $this->makeConfigReadOnly();

        self::assertSame(
            ConfigService::generateAPIKeyForSTS('https://sts.example.org'),
            @ContainerRegistry::get(CommonService::class)->getIntelisSyncAPIKey()
        );
    }
}
