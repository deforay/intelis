<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CommonService;
use App\Utilities\ClientIpUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request;

/**
 * The recorded client address comes from the connection, and from
 * X-Forwarded-For only when the connection is a trusted proxy. A header a
 * client writes itself never changes it.
 */
final class ClientIpAddressTest extends TestCase
{
    /** @param array<string, string> $headers */
    private static function request(string $remoteAddr, array $headers = []): ServerRequestInterface
    {
        $server = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'HTTP_HOST' => 'lab.test',
            'REMOTE_ADDR' => $remoteAddr,
        ];
        return new Request(
            'GET',
            (new UriFactory())->createFromGlobals($server),
            new Headers(['Host' => 'lab.test'] + $headers),
            [],
            $server,
            (new StreamFactory())->createStream()
        );
    }

    /** @return array<string, array{string, array<string, string>, ?string}> */
    public static function cases(): array
    {
        return [
            'a direct client' => ['203.0.113.7', [], '203.0.113.7'],
            'a user on the lab network' => ['192.168.1.20', [], '192.168.1.20'],
            'a direct client naming another address in X-Forwarded-For' => [
                '203.0.113.7',
                ['X-Forwarded-For' => '198.51.100.1'],
                '203.0.113.7',
            ],
            'a direct client naming another address in Client-IP' => [
                '203.0.113.7',
                ['Client-IP' => '198.51.100.1'],
                '203.0.113.7',
            ],
            'a direct client naming another address in X-Real-IP' => [
                '203.0.113.7',
                ['X-Real-IP' => '198.51.100.1'],
                '203.0.113.7',
            ],
            'a direct client posing as Cloudflare' => [
                '203.0.113.7',
                ['CF-Connecting-IP' => '198.51.100.1'],
                '203.0.113.7',
            ],
            'a lab user naming another address' => [
                '192.168.1.20',
                ['X-Forwarded-For' => '198.51.100.1'],
                '192.168.1.20',
            ],
            'through Cloudflare' => ['162.158.10.4', ['X-Forwarded-For' => '198.51.100.1'], '198.51.100.1'],
            'through Cloudflare over IPv6' => ['2400:cb00::12', ['X-Forwarded-For' => '2001:db8::5'], '2001:db8::5'],
            'through Cloudflare, the client prepending a false address' => [
                '162.158.10.4',
                ['X-Forwarded-For' => '10.9.9.9, 198.51.100.1'],
                '198.51.100.1',
            ],
            'through a proxy on this machine' => ['127.0.0.1', ['X-Forwarded-For' => '198.51.100.1'], '198.51.100.1'],
            'through a local proxy, then Cloudflare' => [
                '127.0.0.1',
                ['X-Forwarded-For' => '198.51.100.1, 172.64.3.3'],
                '198.51.100.1',
            ],
            'from this machine with no proxy header' => ['127.0.0.1', [], '127.0.0.1'],
            'through a proxy, with a port on the entry' => [
                '127.0.0.1',
                ['X-Forwarded-For' => '198.51.100.1:51234'],
                '198.51.100.1',
            ],
            'through a proxy, with a broken entry last' => [
                '127.0.0.1',
                ['X-Forwarded-For' => '198.51.100.1, garbage'],
                '127.0.0.1',
            ],
            'through an unlisted proxy' => ['10.0.0.5', ['X-Forwarded-For' => '198.51.100.1'], '10.0.0.5'],
            'through a local proxy seen as mapped IPv6' => [
                '::ffff:127.0.0.1',
                ['X-Forwarded-For' => '198.51.100.1'],
                '198.51.100.1',
            ],
            'through Cloudflare seen as mapped IPv6' => [
                '::ffff:162.158.10.4',
                ['X-Forwarded-For' => '::ffff:198.51.100.1'],
                '198.51.100.1',
            ],
            'a direct client seen as mapped IPv6' => [
                '::ffff:203.0.113.7',
                ['X-Forwarded-For' => '198.51.100.1'],
                '203.0.113.7',
            ],
            'no connection address' => ['', ['X-Forwarded-For' => '198.51.100.1'], null],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('cases')]
    public function testRecordedAddress(string $remoteAddr, array $headers, ?string $expected): void
    {
        $this->assertSame($expected, CommonService::getClientIpAddress(self::request($remoteAddr, $headers)));
    }

    /**
     * The proxies listed in the config file reach the service. Each case runs
     * in its own process: SYSTEM_CONFIG is a constant and the other cases need
     * it unset.
     */
    #[RunInSeparateProcess]
    public function testTheServiceBelievesAProxyListedInTheConfig(): void
    {
        define('SYSTEM_CONFIG', ['security' => ['trusted_proxies' => ['10.0.0.0/24']]]);

        $listed = self::request('10.0.0.5', ['X-Forwarded-For' => '198.51.100.1']);
        $unlisted = self::request('10.0.1.5', ['X-Forwarded-For' => '198.51.100.1']);

        $this->assertSame('198.51.100.1', CommonService::getClientIpAddress($listed));
        $this->assertSame('10.0.1.5', CommonService::getClientIpAddress($unlisted));
    }

    #[RunInSeparateProcess]
    public function testTheServiceReadsAProxyListWrittenAsText(): void
    {
        define('SYSTEM_CONFIG', ['security' => ['trusted_proxies' => '192.0.2.1, 10.0.0.5']]);

        $request = self::request('10.0.0.5', ['X-Forwarded-For' => '198.51.100.1']);

        $this->assertSame('198.51.100.1', CommonService::getClientIpAddress($request));
    }

    public function testAListedProxyIsBelieved(): void
    {
        $request = self::request('10.0.0.5', ['X-Forwarded-For' => '198.51.100.1']);

        $this->assertSame('198.51.100.1', ClientIpUtility::fromRequest($request, ['10.0.0.0/24']));
        $this->assertSame('198.51.100.1', ClientIpUtility::fromRequest($request, '192.0.2.1, 10.0.0.5'));
        $this->assertSame('10.0.0.5', ClientIpUtility::fromRequest($request, ['10.0.1.0/24']));
    }

    public function testCloudflareRangesAreReadFromTheirFileWithoutTheComments(): void
    {
        $ranges = ClientIpUtility::cloudflare();

        $this->assertContains('162.158.0.0/15', $ranges);
        $this->assertContains('2400:cb00::/32', $ranges);
        $this->assertSame($ranges, ClientIpUtility::proxyList($ranges), 'every line is a range');
        $this->assertGreaterThanOrEqual(20, count($ranges));
    }

    public function testAProxyListWithBadEntriesKeepsTheGoodOnes(): void
    {
        $this->assertSame(
            ['10.0.0.5', '2001:db8::/32'],
            ClientIpUtility::proxyList(['10.0.0.5', 'not-an-ip', '10.0.0.0/33', '', '2001:db8::/32'])
        );
    }

    /** @return array<string, array{string, string, bool}> */
    public static function ranges(): array
    {
        return [
            'inside a /20' => ['173.245.63.255', '173.245.48.0/20', true],
            'just past a /20' => ['173.245.64.0', '173.245.48.0/20', false],
            'inside a /13' => ['104.23.255.1', '104.16.0.0/13', true],
            'an exact address' => ['10.0.0.5', '10.0.0.5', true],
            'a neighbouring address' => ['10.0.0.6', '10.0.0.5', false],
            'IPv6 inside a /29' => ['2a06:98c7:ffff::1', '2a06:98c0::/29', true],
            'IPv6 just past a /29' => ['2a06:98c8::1', '2a06:98c0::/29', false],
            'IPv4 against an IPv6 range' => ['10.0.0.5', '::/0', false],
            'everything' => ['198.51.100.1', '0.0.0.0/0', true],
            'a mapped address against itself' => ['::ffff:10.0.0.5', '::ffff:10.0.0.5', true],
            'a plain address against a mapped range' => ['10.0.0.77', '::ffff:10.0.0.0/120', true],
            'outside a mapped range' => ['10.0.1.77', '::ffff:10.0.0.0/120', false],
            'a mapped address in hex' => ['::ffff:7f00:1', '127.0.0.0/8', true],
        ];
    }

    #[DataProvider('ranges')]
    public function testRangeMatching(string $ip, string $range, bool $inside): void
    {
        $this->assertSame($inside, ClientIpUtility::inAny($ip, [$range]));
    }
}
