<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request;

/**
 * A request is same-origin when the page that sent it, named by Origin or else
 * Referer, has the scheme, host and port the request was sent to. Each case
 * differs from a passing one in one of the three, or comes through a proxy.
 */
final class SameOriginRequestTest extends TestCase
{
    /**
     * Builds the request as ServerRequestFactory::createFromGlobals() does for a
     * served page, with the headers getallheaders() would return. Slim then
     * sets the Host header to the URI's host alone, as it does in production.
     *
     * @param string $direct the scheme the web server itself was reached by
     * @param array<string, string> $headers
     */
    private static function request(
        string $direct,
        int $serverPort,
        string $host,
        array $headers
    ): ServerRequestInterface {
        $server = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/internal/x',
            'HTTP_HOST' => $host,
            'SERVER_PORT' => (string) $serverPort,
        ];
        if ($direct === 'https') {
            $server['HTTPS'] = 'on';
        }
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return new Request(
            'POST',
            (new UriFactory())->createFromGlobals($server),
            new Headers(['Host' => $host] + $headers),
            [],
            $server,
            (new StreamFactory())->createStream()
        );
    }

    /** @return array<string, array{string, int, string, array<string, string>}> */
    public static function sameOrigin(): array
    {
        return [
            'https, default port' => ['https', 443, 'lab.test', ['Origin' => 'https://lab.test']],
            'http on the local network' => ['http', 80, '192.168.1.5', ['Origin' => 'http://192.168.1.5']],
            'https on its own port' => ['https', 8443, 'lab.test:8443', ['Origin' => 'https://lab.test:8443']],
            'http on its own port' => ['http', 8080, 'lab.test:8080', ['Origin' => 'http://lab.test:8080']],
            'the default port written out' => ['https', 443, 'lab.test:443', ['Origin' => 'https://lab.test']],
            'a Referer when there is no Origin' => [
                'https', 443, 'lab.test', ['Referer' => 'https://lab.test/vl/x.php?a=1'],
            ],
            'a proxy that ends TLS' => [
                'http', 80, 'lab.test', ['X-Forwarded-Proto' => 'https', 'Origin' => 'https://lab.test'],
            ],
            'a proxy that ends TLS and sends to port 8080' => [
                'http', 8080, 'lab.test', ['X-Forwarded-Proto' => 'https', 'Origin' => 'https://lab.test'],
            ],
            'a proxy that ends TLS on its own port and keeps it in Host' => [
                'http', 80, 'lab.test:8443', ['X-Forwarded-Proto' => 'https', 'Origin' => 'https://lab.test:8443'],
            ],
            'a proxy that the browser reached by http, sending on by https' => [
                'https', 443, 'lab.test', ['X-Forwarded-Proto' => 'http', 'Origin' => 'http://lab.test'],
            ],
            'a chain of proxies, the first one ending TLS' => [
                'http', 80, 'lab.test', ['X-Forwarded-Proto' => 'https, http', 'Origin' => 'https://lab.test'],
            ],
            'a proxy that leaves the port out of Host' => [
                'http', 80, 'lab.test',
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '8443', 'Origin' => 'https://lab.test:8443'],
            ],
            'a port in Host, which outranks X-Forwarded-Port' => [
                'http', 80, 'lab.test:8443',
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443', 'Origin' => 'https://lab.test:8443'],
            ],
            'a proxy that sends an X-Forwarded-Port that is not a port' => [
                'http', 80, 'lab.test',
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => 'https', 'Origin' => 'https://lab.test'],
            ],
            'an IPv6 address on its own port' => ['http', 8080, '[::1]:8080', ['Origin' => 'http://[::1]:8080']],
            'an IPv6 address through a proxy that ends TLS on its own port' => [
                'http', 80, '[::1]:8443', ['X-Forwarded-Proto' => 'https', 'Origin' => 'https://[::1]:8443'],
            ],
            'a host in capitals' => ['https', 443, 'LAB.test', ['Origin' => 'https://lab.TEST']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('sameOrigin')]
    public function testASameOriginRequestIsSameOrigin(string $direct, int $port, string $host, array $headers): void
    {
        self::assertTrue(CommonService::isSameOriginRequest(self::request($direct, $port, $host, $headers)));
    }

    /** @return array<string, array{string, int, string, array<string, string>}> */
    public static function crossOrigin(): array
    {
        return [
            'an http page sending to https on the same port' => [
                'https', 8443, 'lab.test:8443', ['Origin' => 'http://lab.test:8443'],
            ],
            'an https page sending to http on the same port' => [
                'http', 8080, 'lab.test:8080', ['Origin' => 'https://lab.test:8080'],
            ],
            'a page on the default port sending to https on its own port' => [
                'https', 8443, 'lab.test:8443', ['Origin' => 'https://lab.test'],
            ],
            'an http page through a proxy that ends TLS' => [
                'http', 80, 'lab.test', ['X-Forwarded-Proto' => 'https', 'Origin' => 'http://lab.test'],
            ],
            'an https page through a proxy that says http' => [
                'http', 80, 'lab.test', ['X-Forwarded-Proto' => 'http', 'Origin' => 'https://lab.test'],
            ],
            'the X-Forwarded-Port, when Host has a port of its own' => [
                'http', 80, 'lab.test:8443',
                ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443', 'Origin' => 'https://lab.test'],
            ],
            'an https page through a proxy reached by http, sending on by https' => [
                'https', 443, 'lab.test', ['X-Forwarded-Proto' => 'http', 'Origin' => 'https://lab.test'],
            ],
            'a page on port 8080 through a proxy that ends TLS' => [
                'http', 8080, 'lab.test', ['X-Forwarded-Proto' => 'https', 'Origin' => 'https://lab.test:8080'],
            ],
            'another host' => ['https', 443, 'lab.test', ['Origin' => 'https://evil.test']],
            'a Referer from another host' => ['https', 443, 'lab.test', ['Referer' => 'https://evil.test/page']],
            'a Referer from an http page' => ['https', 443, 'lab.test', ['Referer' => 'http://lab.test/vl/x.php']],
            'another Origin, with a Referer of this site' => [
                'https', 443, 'lab.test', ['Origin' => 'https://evil.test', 'Referer' => 'https://lab.test/vl/x.php'],
            ],
            'a host that ends like this one' => ['https', 443, 'lab.test', ['Origin' => 'https://evil-lab.test']],
            'another port' => ['https', 443, 'lab.test', ['Origin' => 'https://lab.test:8443']],
            'another IPv6 port' => ['http', 8080, '[::1]:8080', ['Origin' => 'http://[::1]:9090']],
            'a scheme that is not http or https' => ['https', 443, 'lab.test', ['Origin' => 'ftp://lab.test:443']],
            'an Origin of null' => ['https', 443, 'lab.test', ['Origin' => 'null']],
            'no Origin or Referer' => ['https', 443, 'lab.test', []],
            'no Host' => ['https', 443, '', ['Origin' => 'https://lab.test']],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('crossOrigin')]
    public function testACrossOriginRequestIsNot(string $direct, int $port, string $host, array $headers): void
    {
        self::assertFalse(CommonService::isSameOriginRequest(self::request($direct, $port, $host, $headers)));
    }
}
