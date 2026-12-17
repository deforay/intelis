<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\StsUrlUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A request can name the STS a lab's metadata sync pulls from only during
 * first setup, while no STS is configured, and only as an http or https URL.
 */
final class StsUrlUtilityTest extends TestCase
{
    public function testTheConfiguredStsWinsOverOneARequestNames(): void
    {
        self::assertSame(
            'https://sts.example',
            StsUrlUtility::forMetadataSync('https://sts.example', 'https://elsewhere.example')
        );
    }

    public function testDuringSetupTheNamedStsIsUsed(): void
    {
        self::assertSame('https://sts.example', StsUrlUtility::forMetadataSync(null, ' https://sts.example '));
        self::assertSame('http://10.0.0.5:8080', StsUrlUtility::forMetadataSync('', 'http://10.0.0.5:8080'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function unusable(): iterable
    {
        yield 'nothing' => [null];
        yield 'blank' => ['  '];
        yield 'not a URL' => ['sts.example'];
        yield 'a file' => ['file:///etc/passwd'];
        yield 'another scheme' => ['gopher://sts.example'];
        yield 'not text' => [['https://sts.example']];
    }

    #[DataProvider('unusable')]
    public function testANamedStsThatIsNotAWebAddressIsNotUsed(mixed $named): void
    {
        self::assertNull(StsUrlUtility::forMetadataSync(null, $named));
    }

    /** The sync takes the STS a request names only through the rule above. */
    public function testTheMetadataSyncReadsTheNamedStsOnlyThroughTheRule(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/app/tasks/remote/sts-metadata-receiver.php');

        self::assertSame(1, preg_match_all("/\\\$_POST\\['remoteURL'\\]/", $source));
        self::assertMatchesRegularExpression(
            "/StsUrlUtility::forMetadataSync\\(\\\$remoteURL, \\\$_POST\\['remoteURL'\\] \\?\\? null\\)/",
            $source
        );
    }
}
