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
    /** @return iterable<string, array{mixed, ?string}> */
    public static function configured(): iterable
    {
        yield 'a host' => ['sts.example', 'https://sts.example'];
        yield 'a scheme' => ['http://sts.example/', 'http://sts.example'];
        yield 'a port' => ['http://10.0.0.5:8080', 'http://10.0.0.5:8080'];
        yield 'a port, no scheme' => [' sts.example:8443/app ', 'https://sts.example:8443'];
        yield 'nothing' => ['', null];
        yield 'no host' => ['https://', null];
        yield 'not text' => [null, null];
    }

    /** An STS on its own port is reached on that port. */
    #[DataProvider('configured')]
    public function testTheConfiguredStsKeepsItsSchemeHostAndPort(mixed $configured, ?string $base): void
    {
        self::assertSame($base, StsUrlUtility::base($configured));
    }

    public function testTheConfiguredStsWinsOverOneARequestNames(): void
    {
        self::assertSame(
            'https://sts.example',
            StsUrlUtility::forMetadataSync('https://sts.example', 'https://elsewhere.example')
        );
    }

    /** A lab with an STS configured is past setup, even when the address is wrong. */
    public function testAnUnusableConfiguredStsGivesNone(): void
    {
        self::assertNull(StsUrlUtility::forMetadataSync('https://', 'https://elsewhere.example'));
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
            "/StsUrlUtility::forMetadataSync\\(SYSTEM_CONFIG\\['remoteURL'\\] \\?\\? null, "
                . "\\\$_POST\\['remoteURL'\\] \\?\\? null\\)/",
            $source
        );
    }
}
