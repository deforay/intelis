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
        self::assertGreaterThan(self::offset($source, '/tokenHeldByFacility\(/'), $refuse);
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

        self::assertStringContainsString("\$argv = [PHP_BINARY, \$scriptPath];", $handler);
        // The token stays until the STS sends one.
        self::assertDoesNotMatchRegularExpression('/sts_token[\'"]?\s*=>\s*null/i', $handler);
        self::assertDoesNotMatchRegularExpression('/->update\(|UPDATE\s+s_vlsm_instance/i', $handler);
        // bin/token.php sends the token it holds as its proof.
        self::assertMatchesRegularExpression(
            "/if \\(\\\$existingToken !== ''\\) \\{\\s*\\\$headers\\['X-STS-Token'\\] = \\\$existingToken;/",
            $script
        );
        $send = self::offset($script, '/\$apiService->post\(\$tokenURL, /');
        self::assertLessThan($send, self::offset($script, '/\$apiService->setHeaders\(\$headers\);/'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function resetRefusals(): iterable
    {
        yield 'not a POST' => ['if (strtoupper($request->getMethod()) !== \'POST\') {', 405];
        yield 'not an STS admin' => [
            'if (!$general->isSTSInstance() || (int) ($_SESSION[\'roleId\'] ?? 0) !== 1) {',
            403,
        ];
        yield 'not a lab' => ['if (!$tokenGate->isLab($labId)) {', 404];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('resetRefusals')]
    public function testTheResetRefusesBeforeItChangesAnything(string $guard, int $status): void
    {
        $source = self::source('app/facilities/reset-sts-token.php');

        $at = strpos($source, $guard . "\n    \$fail($status, ");
        self::assertNotFalse($at, "the guard ends the request with $status");
        self::assertLessThan(strpos($source, '$tokenGate->reset($labId);'), $at);
        self::assertMatchesRegularExpression(
            '/\$fail = static function \(int \$code, string \$message\): never \{[^}]*\bexit;\s*\};/',
            $source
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
