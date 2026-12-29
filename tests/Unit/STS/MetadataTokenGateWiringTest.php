<?php

declare(strict_types=1);

namespace Tests\Unit\STS;

use PHPUnit\Framework\TestCase;

/**
 * The pages that use MetadataTokenGate. Those pages load the app bootstrap, so
 * the tests cannot drive them. These checks hold each page to the gate:
 * tests/Integration/MetadataTokenGateTest.php tests the gate itself.
 */
final class MetadataTokenGateWiringTest extends TestCase
{
    private static function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    /** The source of the first statement that matches $pattern, by offset. */
    private static function offset(string $source, string $pattern): int
    {
        self::assertSame(1, preg_match($pattern, $source, $match, PREG_OFFSET_CAPTURE), "no match for $pattern");
        return $match[0][1];
    }

    public function testTheMetadataSenderAsksTheGateBeforeItReadsAnything(): void
    {
        $source = self::source('app/remote/remote/sts-metadata-sender.php');

        $answer = self::offset(
            $source,
            '/\$answer = \$tokenGate->answer\(\$labId, ApiService::extractBearerToken\(\$request\)\);/'
        );
        self::assertLessThan(self::offset($source, '/fetchDataFromTable\(/'), $answer);
        self::assertGreaterThan(self::offset($source, '/\$labId = /'), $answer, 'the lab id is read first');
        // A lab marked by someone else keeps syncing: the answer only holds back the secrets.
        self::assertStringNotContainsString('http_response_code(401)', $source);
    }

    public function testTheMetadataSenderSendsGlobalConfigOnlyThroughTheGate(): void
    {
        $source = self::source('app/remote/remote/sts-metadata-sender.php');

        self::assertSame(2, substr_count($source, "\$response['globalConfig'] = "));
        self::assertStringContainsString(
            "\$condition = MetadataTokenGate::globalConfigCondition(\$answer, \$condition);\n"
                . "\$response['globalConfig'] = \$general->fetchDataFromTable('global_config', \$condition);\n"
                . "\$response['globalConfig'] = MetadataTokenGate::globalConfigFor(\n    \$answer,\n"
                . "    \$response['globalConfig'] ?: [],\n    !empty(\$data[MetadataTokenGate::CAN_CHANGE_KEY])\n);",
            $source
        );
    }

    public function testTheLabSaysThatItCanTakeAnotherKey(): void
    {
        self::assertStringContainsString(
            'MetadataTokenGate::CAN_CHANGE_KEY => true,',
            self::source('app/tasks/remote/sts-metadata-receiver.php')
        );
    }

    public function testTheMetadataSenderTracksTheAnswerWithoutTheSecrets(): void
    {
        $source = self::source('app/remote/remote/sts-metadata-sender.php');

        self::assertStringContainsString(
            'JsonUtility::encodeUtf8Json(array_filter(MetadataTokenGate::redactedForTracking($response)))',
            $source
        );
        self::assertMatchesRegularExpression(
            '/\$general->addApiTracking\([^;]*JsonUtility::encodeUtf8Json\(\$data\), \$trackedPayload, /',
            $source
        );
    }

    public function testTheSecretsSentEveryTimeDoNotCountAsMovedRows(): void
    {
        $source = self::source('app/remote/remote/sts-metadata-sender.php');

        self::assertMatchesRegularExpression(
            "/if \\(\\\$key === 'globalConfig' && MetadataTokenGate::isSecret\\(\\\$row\\)\\) \\{"
                . "\\s*continue;\\s*\\}\\s*\\\$counter\\+\\+;/",
            $source
        );
    }

    public function testGetTokenTakesTheLabsTokenOrTheOneBefore(): void
    {
        $source = self::source('app/remote/v2/get-token.php');

        self::assertMatchesRegularExpression(
            '/if \(\$presentedStsToken !== \'\' && '
                . '\$stsTokensService->tokenHeldByFacility\(\$presentedStsToken, \$labId\)\) \{'
                . '\s*\$authorized = true;/',
            $source
        );
        self::assertStringNotContainsString('rotate', $source);
        // Any lab gets a token with the API key, so a replaced machine needs no one to act.
        self::assertStringNotContainsString('MetadataTokenGate', $source);
    }

    public function testTheLabSendsItsTokenWithItsMetadataRequest(): void
    {
        $source = self::source('app/tasks/remote/sts-metadata-receiver.php');

        $bearer = self::offset($source, '/\$apiService->setBearerToken\(\$stsToken\);/');
        self::assertLessThan(
            self::offset($source, '/\$jsonResponse = \$apiService->post\(\$url, \$payload/'),
            $bearer
        );
        self::assertMatchesRegularExpression(
            '/\$stsToken = trim\(\(string\) \$general->getSTSToken\(\)\);\s*if \(\$stsToken !== \'\'\) \{/',
            $source
        );
    }

    public function testTheRotateCommandRenewsWithTheTokenItHolds(): void
    {
        $handler = self::source('app/tasks/remote/command-handlers/rotate-token.php');
        $script = self::source('bin/token.php');

        self::assertStringContainsString("\$argv = [PHP_BINARY, \$scriptPath, '--strict'];", $handler);
        self::assertMatchesRegularExpression('/if \(\$strict && !\$saved\) \{\s*exit\(CLI\\\\ERROR\);\s*\}/', $script);
        // Saved means the token reads back, also on an install with no instance row yet.
        self::assertStringContainsString(
            "\$saved = (string) \$db->getValue('s_vlsm_instance', 'sts_token') === \$newToken;",
            $script
        );
        // LabConnectServiceTest covers the save. It holds the table while it checks for a row.
        $saveCall = strpos($script, 'ContainerRegistry::get(LabConnectService::class)->saveToken($newToken);');
        $readBack = strpos($script, "\$saved = (string) \$db->getValue('s_vlsm_instance', 'sts_token')");
        self::assertNotFalse($saveCall, 'token.php saves through saveToken()');
        self::assertNotFalse($readBack);
        self::assertLessThan($readBack, $saveCall);
        self::assertMatchesRegularExpression(
            "/\\} else \\{\\s*LoggerUtility::logError\\('token\\.php: the STS token did not read back/",
            $script
        );
        $service = self::source('app/classes/Services/STS/LabConnectService.php');
        self::assertMatchesRegularExpression(
            "/private function writeInstance\\(array \\\$fields\\): void\\s*\\{\\s*"
                . "\\\$this->db->rawQueryOne\\(\"SELECT value FROM system_config "
                . "WHERE name = 'sc_testing_lab_id' FOR UPDATE\"\\);\\s*"
                . "\\\$rows = \\(int\\) \\(\\\$this->db->rawQueryOne\\("
                . "'SELECT COUNT\\(\\*\\) AS n FROM s_vlsm_instance FOR UPDATE'\\)/",
            $service
        );
        self::assertSame(2, substr_count($service, '$this->writeInstance('), 'the token save and the connect');
        // Both inside their transaction: it holds the lock from the check to the write.
        self::assertMatchesRegularExpression(
            "/public function saveToken\\(string \\\$token\\): void\\s*\\{\\s*"
                . "\\\$this->db->beginTransaction\\(\\);\\s*try \\{\\s*"
                . "\\\$this->writeInstance\\(\\['sts_token' => \\\$token\\]\\);\\s*"
                . "\\\$this->db->commitTransaction\\(\\);/",
            $service
        );
        self::assertMatchesRegularExpression(
            "/private function saveConnection\\([^)]*\\): void\\s*\\{\\s*\\/\\/[^\\n]*\\s*"
                . "\\\$undoAddress = \\\$saveAddress !== null \\? \\\$saveAddress\\(\\) : null;\\s*"
                . "try \\{\\s*\\/\\/[^\\n]*\\s*\\\$this->db->beginTransaction\\(\\);\\s*\\\$this->writeInstance\\(/",
            $service
        );
        self::assertStringContainsString("\$options = getopt('', ['key:', 'strict']);", $script);
        self::assertStringContainsString("\$strict = in_array('--strict', \$_SERVER['argv'] ?? [], true);", $script);
        // Before any early exit, so a run with no STS to ask fails too. The third
        // is the renewal that found the STS address changed.
        self::assertSame(3, substr_count($script, 'exit($strict ? CLI\\ERROR : CLI\\OK);'));
        self::assertLessThan(strpos($script, 'if (!$isLIS) {'), strpos($script, '$strict = '));
        // The command reports completed only when the script saved a token.
        self::assertStringContainsString(
            "'status' => (\$exitCode === 0 && !empty(\$details['tokenRefreshed'])) ? 'completed' : 'failed',",
            $handler
        );
        // The token stays until the STS sends one.
        self::assertDoesNotMatchRegularExpression('/sts_token[\'"]?\s*=>\s*null/i', $handler);
        self::assertDoesNotMatchRegularExpression('/->update\(|UPDATE\s+s_vlsm_instance/i', $handler);
        // bin/token.php sends the token it holds as its proof.
        self::assertMatchesRegularExpression(
            "/if \\(\\\$existingToken !== ''\\) \\{\\s*\\\$headers\\['X-STS-Token'\\] = \\\$existingToken;/",
            $script
        );
        $send = self::offset($script, '/\$apiService->post\(\s*\$tokenURL,/');
        self::assertLessThan($send, self::offset($script, '/\$apiService->setHeaders\(\$headers\);/'));
    }
}
