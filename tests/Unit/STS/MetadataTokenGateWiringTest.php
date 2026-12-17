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
        self::assertMatchesRegularExpression(
            '/if \(\$answer === MetadataTokenGate::REFUSE\) \{\s*http_response_code\(401\);'
                . '\s*echo json_encode\(\[[^;]*\]\);\s*exit;\s*\}/',
            $source
        );
    }

    public function testTheMetadataSenderSendsGlobalConfigOnlyThroughTheGate(): void
    {
        $source = self::source('app/remote/remote/sts-metadata-sender.php');

        self::assertSame(2, substr_count($source, "\$response['globalConfig'] = "));
        self::assertStringContainsString(
            "\$response['globalConfig'] = \$general->fetchDataFromTable('global_config', \$condition);\n"
                . "\$response['globalConfig'] = \$tokenGate->globalConfigFor(\$answer, "
                . "\$response['globalConfig'] ?: []);",
            $source
        );
    }

    public function testGetTokenRefusesTheApiKeyForALabThatSendsItsToken(): void
    {
        $source = self::source('app/remote/v2/get-token.php');

        $refuse = self::offset(
            $source,
            '/if \(!\$authorized && \$tokenGate->sendsToken\(\$labId\)\) \{\s*throw new SystemException\(/'
        );
        self::assertLessThan(
            self::offset($source, '/\$apiKey = \$request->getHeaderLine/'),
            $refuse,
            'before the API key is read'
        );
        self::assertGreaterThan(self::offset($source, '/\$holdsToken = /'), $refuse);
    }

    public function testGetTokenRotatesOnlyForTheLabsOwnToken(): void
    {
        $source = self::source('app/remote/v2/get-token.php');

        self::assertSame(1, substr_count($source, 'rotateToken('));
        self::assertStringContainsString(
            "\$holdsToken && !empty(\$data['rotate'])\n"
                . "        ? \$stsTokensService->rotateToken(\$labId, \$presentedStsToken)",
            $source
        );
        self::assertMatchesRegularExpression(
            '/\$holdsToken = \$presentedStsToken !== \'\' && '
                . '\$stsTokensService->tokenBelongsToFacility\(\$presentedStsToken, \$labId\);/',
            $source
        );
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

    public function testTheRotateCommandAsksWithTheTokenItHolds(): void
    {
        $handler = self::source('app/tasks/remote/command-handlers/rotate-token.php');
        $script = self::source('bin/token.php');

        self::assertStringContainsString("\$argv = [PHP_BINARY, \$scriptPath, '--rotate'];", $handler);
        // The token stays until the STS sends a new one.
        self::assertDoesNotMatchRegularExpression('/sts_token[\'"]?\s*=>\s*null/i', $handler);
        self::assertDoesNotMatchRegularExpression('/UPDATE\s+s_vlsm_instance/i', $handler);
        self::assertStringContainsString("\$options = getopt('', ['key:', 'rotate']);", $script);
        self::assertMatchesRegularExpression(
            "/if \\(\\\$rotate\\) \\{\\s*\\\$payload\\['rotate'\\] = true;\\s*\\}/",
            $script
        );
        self::assertMatchesRegularExpression('/X-STS-Token/', $script);
    }

    public function testOnlyAnStsAdminCanResetALabsToken(): void
    {
        $source = self::source('app/facilities/reset-sts-token.php');

        $check = self::offset(
            $source,
            '/if \(!\$general->isSTSInstance\(\) \|\| \(int\) \(\$_SESSION\[\'roleId\'\] \?\? 0\) !== 1\) \{/'
        );
        self::assertLessThan(self::offset($source, '/\$tokenGate->reset\(\$labId\);/'), $check);
        self::assertLessThan(
            self::offset($source, '/\$tokenGate->reset\(/'),
            self::offset($source, '/if \(strtoupper\(\$request->getMethod\(\)\) !== \'POST\'\)/')
        );
        self::assertLessThan(
            self::offset($source, '/\$tokenGate->reset\(/'),
            self::offset($source, '/if \(!\$tokenGate->isLab\(\$labId\)\)/')
        );
        self::assertStringContainsString("_requirePrivilege('/facilities/edit-facility.php');", $source);
    }

    public function testTheEditPageShowsTheResetOnlyToAnStsAdminForALab(): void
    {
        $source = self::source('app/facilities/edit-facility.php');

        self::assertMatchesRegularExpression(
            '/\$showStsTokenReset = \$general->isSTSInstance\(\)\s*&& \(int\) \(\$_SESSION\[\'roleId\'\] \?\? 0\) === 1'
                . '\s*&& \(int\) \(\$facilityInfo\[\'facility_type\'\] \?\? 0\) === 2;/',
            $source
        );
        self::assertMatchesRegularExpression(
            "/if \\(\\\$showStsTokenReset\\) \\{\\s*require APPLICATION_PATH \\. "
                . "'\\/facilities\\/partials\\/sts-token-reset\\.php';/",
            $source
        );
    }
}
