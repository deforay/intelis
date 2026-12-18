<?php

declare(strict_types=1);

namespace Tests\Unit\STS;

use PHPUnit\Framework\TestCase;

/**
 * The pages and scripts around setup keys. They load the app bootstrap or ask
 * a person at a terminal, so the tests cannot drive them. These checks hold
 * each one to the flow: the integration tests StsSetupKeyTest,
 * StsConnectEndpointTest, StsGetTokenEndpointTest and LabConnectServiceTest
 * test what they call.
 */
final class SetupKeyWiringTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    private static function offset(string $source, string $pattern): int
    {
        self::assertSame(1, preg_match($pattern, $source, $match, PREG_OFFSET_CAPTURE), "no match for $pattern");
        return $match[0][1];
    }

    public function testGetTokenRefusesAConnectedLabBeforeItLooksAtTheApiKey(): void
    {
        $source = self::source('app/remote/v2/get-token.php');

        $shown = self::offset($source, '/\$stsTokensService->recordTokenShown\(\$labId\);/');
        $refuse = self::offset($source, '/if \(!\$authorized && \$stsTokensService->isConnected\(\$labId\)\) \{/');
        $apiKey = self::offset($source, '/if \(!\$authorized && \$apiKeyValid\) \{/');
        self::assertLessThan($refuse, $shown, 'a lab showing its own token is never refused');
        // The lab's row is locked before any check, until the token is handed out.
        $lock = self::offset($source, "/SELECT facility_id FROM facility_details WHERE facility_id = \\? FOR UPDATE/");
        self::assertLessThan(self::offset($source, '/tokenHeldByFacility\(/'), $lock);
        self::assertMatchesRegularExpression(
            "/\\\$db->beginTransaction\\(\\);\\s*\\\$locked = true;\\s*"
                . "\\\$db->rawQueryOne\\('SELECT facility_id FROM facility_details "
                . "WHERE facility_id = \\? FOR UPDATE'/",
            $source
        );
        self::assertMatchesRegularExpression(
            '/createToken\(\$labId\);\s*\$db->commitTransaction\(\);/',
            $source
        );
        self::assertLessThan($apiKey, $refuse);
        self::assertMatchesRegularExpression(
            '/isConnected\(\$labId\)\) \{.*?if \(\$apiKeyValid\) \{\s*\$stsTokensService->recordRefusal\(\$labId\);'
                . '\s*\}\s*\$db->commitTransaction\(\);\s*\$locked = false;'
                . '.*?throw new SystemException\([^;]*, 403\);/s',
            $source
        );
    }

    public function testTheConnectPageRefusesWith401AndNever404(): void
    {
        // The LIS reads 404 as an STS that has no setup keys, and shows its lab picker.
        $source = self::source('app/remote/v2/connect.php');

        self::assertMatchesRegularExpression(
            '/if \(\$lab === null\) \{[^}]*throw new SystemException\([^;]*, 401\);/s',
            $source
        );
        self::assertSame(1, substr_count($source, ', 404)'), 'only a server that is not an STS answers 404');
        self::assertLessThan(
            self::offset($source, '/->redeem\(/'),
            self::offset($source, '/RateLimitUtility::exceeded\(/'),
            'the rate limit comes before any key is tried'
        );
    }

    public function testOnlyAnStsAdminManagesSetupKeys(): void
    {
        $action = self::source('app/facilities/sts-setup-key-action.php');
        $guard = self::offset(
            $action,
            '/if \(!\$general->isSTSInstance\(\) \|\| \(int\) \(\$_SESSION\[\'roleId\'\] \?\? 0\) !== 1\) \{'
                . '\s*\$fail\(403,/'
        );
        self::assertLessThan(self::offset($action, '/switch \(\$action\)/'), $guard);
        self::assertStringContainsString("_requirePrivilege('/facilities/edit-facility.php');", $action);

        $page = self::source('app/facilities/edit-facility.php');
        self::assertMatchesRegularExpression(
            '/\$showSetupKey = \$general->isSTSInstance\(\) && \(int\) \(\$_SESSION\[\'roleId\'\] \?\? 0\) === 1\s*'
                . '&& \(int\) \(\$facilityInfo\[\'facility_type\'\] \?\? 0\) === 2;/',
            $page
        );
        self::assertMatchesRegularExpression(
            "/if \\(\\\$showSetupKey\\) \\{\\s*require APPLICATION_PATH \\. "
                . "'\\/facilities\\/partials\\/sts-setup-key\\.php';/",
            $page
        );
    }

    public function testTheCliSetupAsksForAKeyOnlyWhenTheLabGetsNoTokenOtherwise(): void
    {
        $source = self::source('bin/setup/setup-sts.php');

        // A lab that already gets its token is connected: nothing to ask.
        $renew = self::offset($source, "/escapeshellarg\\(ROOT_PATH \\. '\\/bin\\/token\\.php'\\) \\. ' --strict'/");
        self::assertMatchesRegularExpression('/\$connected = \$tokenExit === 0;/', $source);
        $ask = self::offset($source, "/\\\$io->ask\\(_translate\\('Setup key/");
        self::assertLessThan($ask, $renew);
        // A connected lab is asked only to confirm it; a wrong one connects again with a key.
        $confirm = self::offset(
            $source,
            "/\\\$connected = \\\$io->confirm\\(_translate\\('Is this the correct lab\\?'\\), true\\);/"
        );
        // An older STS cannot make a key: it is asked first, and then no key is asked for.
        $probe = self::offset(
            $source,
            '/if \(!\$connected && \$labConnect->probe\(\$effectiveRemoteURL\) === LabConnectService::UNSUPPORTED\) \{'
                . '\s*\$usePicker = true;/'
        );
        $gate = self::offset($source, '/if \(!\$connected && !\$usePicker\) \{/');
        self::assertLessThan($probe, $confirm);
        // Another STS never gets the old STS's token: it is dropped before token.php runs.
        $dropped = self::offset(
            $source,
            "/if \\("
                . "!LabConnectService::sameSts\\(\\\$currentRemoteURL, \\\$newRemoteURL\\)\\) \\{\\s*"
                . "\\\$oldToken = \\\$db->getValue\\('s_vlsm_instance', 'sts_token'\\);\\s*"
                . "\\\$db->update\\('s_vlsm_instance', \\['sts_token' => null\\]\\);/"
        );
        self::assertLessThan($renew, $dropped);
        // Before the address changes, so nothing pairs the new STS with the old token.
        $saved = self::offset($source, "/updateConfig\\(\\['remoteURL' => \\\$newRemoteURL\\]\\)/");
        self::assertLessThan($saved, $dropped);
        // An address that did not change keeps its token, also when the write only warned.
        self::assertMatchesRegularExpression(
            "/updateConfig\\(\\['remoteURL' => \\\$newRemoteURL\\]\\);\\s*\\/\\/[^\\n]*\\s*"
                . "if \\(function_exists\\('opcache_invalidate'\\)\\) \\{\\s*"
                . "opcache_invalidate\\(\\\$configService->getConfigFile\\(\\), true\\);\\s*\\}\\s*"
                . "if \\(\\(\\\$configService->getConfig\\(\\)\\['remoteURL'\\] \\?\\? null\\) "
                . "!== \\\$newRemoteURL\\) \\{"
                . "\\s*throw new RuntimeException\\(/",
            $source
        );
        self::assertMatchesRegularExpression(
            "/\\} catch \\(Throwable \\\$e\\) \\{\\s*\\/\\/[^\\n]*\\s*if \\(\\\$oldToken !== null\\) \\{\\s*"
                . "\\\$db->update\\('s_vlsm_instance', \\['sts_token' => \\\$oldToken\\]\\);/",
            $source
        );
        self::assertLessThan($gate, $probe);
        self::assertLessThan($ask, $gate);

        // A wrong key is asked again, a few times. Only an older STS shows the picker.
        self::assertStringContainsString(
            'for ($attempt = 1; $attempt <= 5 && !$connected && !$usePicker; $attempt++) {',
            $source
        );
        self::assertMatchesRegularExpression(
            '/case LabConnectService::UNSUPPORTED:\s*\$usePicker = true;/',
            $source
        );
        self::assertSame(2, substr_count($source, '$usePicker = true;'));
        $picker = self::offset($source, '/CliPickerUtility::pick\(/');
        self::assertGreaterThan(self::offset($source, '/if \(\$usePicker\) \{/'), $picker);
        // The metadata comes after the key, so it comes with the token.
        self::assertGreaterThan($ask, self::offset($source, '/passthru\(\$metadataCommand/'));
    }

    public function testTheWebSetupKeepsTheTokenASetupKeyGot(): void
    {
        $source = self::source('app/setup/register-process.php');

        $read = self::offset(
            $source,
            "/\\\$connectedToken = \\(string\\) \\(\\\$db->getValue\\('s_vlsm_instance', 'sts_token'\\)/"
        );
        $kept = self::offset(
            $source,
            "/if \\(\\\$connectedToken !== ''\\) \\{\\s*\\\$data\\['sts_token'\\] = \\\$connectedToken;\\s*\\}/"
        );
        $delete = self::offset($source, "/\\\$db->delete\\('s_vlsm_instance'\\);/");
        $insert = self::offset($source, "/\\\$db->insert\\('s_vlsm_instance', \\\$data\\);/");
        self::assertLessThan($delete, $read);
        self::assertLessThan($insert, $kept);
        // The key named the lab and the STS: nothing posted overrides them.
        self::assertStringContainsString(
            "if (\$connectedToken === '' && isset(\$_POST['testingLab']) && \$_POST['testingLab'] != \"\") {",
            $source
        );
        self::assertStringContainsString("'remoteURL' => \$connectedToken !== '' ? \$stsURL : \$remoteURL,", $source);
    }

    public function testTheWebSetupShowsThePickerOnlyForAnOlderSts(): void
    {
        $source = self::source('app/setup/index.php');

        self::assertSame(1, substr_count($source, "if (data.result == 'unsupported') {\n            showLabPicker();"));
        self::assertSame(2, substr_count($source, 'showLabPicker();'), 'only an older STS shows the picker');
        self::assertMatchesRegularExpression(
            "/function showLabPicker\\(\\) \\{[^}]*\\\$\\('\\.lis-picker'\\)\\.show\\(\\);[^}]*getTestingLabs\\(\\);/",
            $source
        );
        // showLabPicker() fills it, and so does a retry while it shows.
        self::assertSame(2, substr_count($source, 'getTestingLabs();'), 'nothing else loads the picker');
        self::assertMatchesRegularExpression('/class="input-group lis-picker"/', $source);
        self::assertMatchesRegularExpression(
            '/\$count != 0\) \{\s*header\("Location:\/login\/login\.php"\);\s*exit;/',
            $source
        );
        // A failed download leaves a way to run it again, not a blocked page.
        self::assertMatchesRegularExpression(
            "/\\.fail\\(function \\(\\) \\{\\s*"
                . "\\\$\\.unblockUI\\(\\);\\s*\\\$\\('#retryMetadataRow'\\)\\.show\\(\\);/",
            $source
        );

        // A retry with the picker showing fills it again. A probe answers only for its own address.
        self::assertMatchesRegularExpression(
            "/function retryMetadata\\(\\) \\{\\s*"
                . "if \\(\\\$\\('\\.lis-picker'\\)\\.is\\(':visible'\\)\\) \\{\\s*getTestingLabs\\(\\);/",
            $source
        );
        self::assertStringContainsString(
            "if (probedUrl == $('#remoteURL').val() && data.result == 'unsupported') {",
            $source
        );

        $connect = self::source('app/setup/connect-sts.php');
        $closed = self::offset(
            $connect,
            "/\\\$locked = \\\$usersService->lockLoginIds\\(\\);\\s*\\\$db->whereEq\\('role_id', 1\\);\\s*"
                . "if \\(!\\\$locked \\|\\| "
                . "\\(int\\) \\\$db->getValue\\('user_details', 'count\\(\\*\\)'\\) !== 0\\) \\{/"
        );
        self::assertLessThan(
            self::offset($connect, '/->connect\(/'),
            $closed,
            'once an admin exists the page does nothing'
        );
        self::assertLessThan(self::offset($connect, '/->probe\(/'), $closed);
        self::assertMatchesRegularExpression(
            "/if \\(\\\$connection\\['result'\\] === LabConnectService::CONNECTED\\) \\{.*?"
                . "updateConfig\\(\\['remoteURL' => \\\$stsUrl\\]\\);/s",
            $connect
        );
    }

    public function testTheWebSetupShowsALabTheCommandLineConnectedWithoutAskingForAKey(): void
    {
        $source = self::source('app/setup/index.php');

        // LabConnectServiceTest covers what counts as connected.
        self::assertStringContainsString(
            '$connection = ContainerRegistry::get(LabConnectService::class)->connectedLab();',
            $source
        );
        // setup-sts-url.test.cjs runs sameStsUrl() itself.
        // A connection holds for the STS its token is for. Any other address probes, and asks for a key.
        self::assertMatchesRegularExpression(
            "/function showStsConnection\\(\\) \\{\\s*"
                . "if \\(connectedLab !== null && "
                . "sameStsUrl\\(\\\$\\('#remoteURL'\\)\\.val\\(\\), connectedStsUrl\\)\\) \\{"
                . "[^}]*\\\$\\('#setupKey'\\)\\.closest\\('\\.input-group'\\)\\.hide\\(\\);"
                . "[^}]*\\\$\\('#stsConnected'\\)\\.text\\([^\\n]*\" \\+ connectedLab\\)\\.show\\(\\);\\s*"
                . "\\} else \\{\\s*\\\$\\('#stsConnected'\\)\\.hide\\(\\);\\s*probeSts\\(\\);\\s*\\}/",
            $source
        );
        self::assertSame(1, substr_count($source, 'probeSts();'), 'only showStsConnection() probes');
        // Connected, the way to download the lists again stays, also after a download.
        self::assertMatchesRegularExpression(
            "/\\.done\\(function \\(\\) \\{\\s*if \\(onDone\\) \\{\\s*onDone\\(\\);\\s*\\} else \\{\\s*"
                . "\\/\\/[^\\n]*\\s*\\\$\\.unblockUI\\(\\);\\s*\\\$\\('#retryMetadataRow'\\)\\.show\\(\\);/",
            $source
        );
        self::assertMatchesRegularExpression(
            "/if \\(connectedLab !== null[^\\n]*\\{\\s*\\\$\\('\\.lis-picker'\\)\\.hide\\(\\);\\s*"
                . "\\/\\/[^\\n]*\\s*\\\$\\('#retryMetadataRow'\\)\\.show\\(\\);/",
            $source
        );
        self::assertSame(2, substr_count($source, 'showStsConnection();'), 'a mode change and an address change');
        self::assertMatchesRegularExpression(
            "/function checkSTSUrl\\(url\\) \\{\\s*\\/\\/[^\\n]*\\s*"
                . "\\\$\\('#stsConnected, #retryMetadataRow, \\.lis-picker'\\)\\.hide\\(\\);\\s*"
                . "\\\$\\('#setupKey'\\)\\.closest\\('\\.input-group'\\)\\.show\\(\\);\\s*if \\(url == ''\\)/",
            $source
        );
        // A key's connection is the one that now holds.
        self::assertMatchesRegularExpression(
            "/if \\(data\\.result == 'connected'\\) \\{\\s*connectedLab = data\\.labName;\\s*"
                . "connectedStsUrl = \\\$\\('#remoteURL'\\)\\.val\\(\\);/",
            $source
        );
        // Escaped for the script block: a lab name is STS data.
        $escaped = 'JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;';
        self::assertStringContainsString('var connectedLab = <?= json_encode($connectedLab, ' . $escaped, $source);
        self::assertStringContainsString(
            'var connectedStsUrl = <?= json_encode((string) $general->getRemoteUrl(), ' . $escaped,
            $source
        );
    }

    public function testTokenScriptTellsALabTheStsRefusedToAskForASetupKey(): void
    {
        $source = self::source('bin/token.php');

        // A token counts as created once it is saved, never before.
        self::assertMatchesRegularExpression(
            "/\\\$saved = \\(string\\) \\\$db->getValue\\('s_vlsm_instance', 'sts_token'\\) === \\\$newToken;"
                . "\\s*if \\(\\\$saved\\) \\{[^}]*\\\$io->success\\(sprintf\\(_translate\\('STS token created: %s'\\)/",
            $source
        );

        self::assertMatchesRegularExpression(
            "/if \\(\\(\\\$answer\\['httpStatusCode'\\] \\?\\? 0\\) === 403\\) \\{"
                . "\\s*(\\/\\/[^\\n]*\\n\\s*)*"
                . "\\\$markRefused\\(DateUtility::getCurrentDateTime\\(\\)\\);/",
            $source
        );
        self::assertStringContainsString('Ask your STS admin for a setup key', $source);
        // A saved token clears it, and a database without the column still saves the token.
        $save = self::offset(
            $source,
            "/\\\$saved = \\(string\\) \\\$db->getValue\\('s_vlsm_instance', 'sts_token'\\)/"
        );
        self::assertLessThan(self::offset($source, '/\$markRefused\(null\);/'), $save);
        self::assertMatchesRegularExpression(
            "/\\\$markRefused = static function \\(\\?string \\\$when\\) use \\(\\\$db\\): void \\{\\s*try \\{/",
            $source
        );
        self::assertStringNotContainsString("\$data['sts_token_refused_at']", $source);
    }
}
