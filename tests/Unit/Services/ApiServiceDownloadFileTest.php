<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\ApiService;
use App\Utilities\LoggerUtility;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The lab's metadata sync downloads facility logos and signatures from the STS.
 * The STS answers a file it does not have with a redirect to its login page. The
 * download followed it and saved the login page over the logo, so reports lost
 * their logo or failed to print.
 */
final class ApiServiceDownloadFileTest extends TestCase
{
    private const LOGIN_PAGE = "<!-- LOGIN PAGE -->\n<!DOCTYPE html><html><head><title>Login</title></head>"
        . "<body><form></form></body></html>";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/intelis-download-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** @param list<Response> $responses */
    private function service(array $responses): ApiService
    {
        $service = (new ReflectionClass(ApiService::class))->newInstanceWithoutConstructor();
        $retryOptions = ['maxRetries' => 0, 'delayMultiplier' => 0, 'jitterFactor' => 0.0, 'maxRetryDelay' => 0];
        foreach ($retryOptions as $name => $value) {
            (new ReflectionProperty(ApiService::class, $name))->setValue($service, $value);
        }
        $client = (new ReflectionMethod(ApiService::class, 'createApiClient'))->invoke($service);
        self::assertInstanceOf(Client::class, $client);
        $stack = $client->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        $stack->setHandler(new MockHandler($responses));
        (new ReflectionProperty(ApiService::class, 'client'))->setValue($service, $client);
        return $service;
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    private function download(array $responses, bool $mustBeImage): int|bool
    {
        return $this->service($responses)->downloadFile(
            'https://sts.example/uploads/facility-logo/7/logo-ab.png',
            $this->dir . '/logo-ab.png',
            [],
            $this->dir,
            $mustBeImage
        );
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_map('basename', glob($this->dir . '/*') ?: []);
    }

    public function testARedirectToTheLoginPageKeepsTheLogoAlreadyThere(): void
    {
        file_put_contents($this->dir . '/logo-ab.png', self::png());

        $result = $this->download([
            new Response(302, ['Location' => '/login/login.php']),
            new Response(200, ['Content-Type' => 'text/html'], self::LOGIN_PAGE),
        ], true);

        self::assertFalse($result);
        self::assertSame(self::png(), file_get_contents($this->dir . '/logo-ab.png'));
        self::assertSame(['logo-ab.png'], $this->files());
    }

    public function testARedirectWritesNothingWhenNoLogoIsThere(): void
    {
        $result = $this->download([
            new Response(302, ['Location' => '/login/login.php']),
            new Response(200, ['Content-Type' => 'text/html'], self::LOGIN_PAGE),
        ], false);

        self::assertFalse($result);
        self::assertSame([], $this->files());
    }

    public function testAWebPageIsNeverSavedAsAFile(): void
    {
        $result = $this->download([new Response(200, ['Content-Type' => 'text/html'], self::LOGIN_PAGE)], false);

        self::assertFalse($result);
        self::assertSame([], $this->files());
    }

    public function testAnImageIsSaved(): void
    {
        $result = $this->download([new Response(200, ['Content-Type' => 'image/png'], self::png())], true);

        self::assertSame(strlen(self::png()), $result);
        self::assertSame(self::png(), file_get_contents($this->dir . '/logo-ab.png'));
        self::assertSame(['logo-ab.png'], $this->files());
    }

    public function testWhatIsNotAnImageDoesNotReplaceTheLogo(): void
    {
        file_put_contents($this->dir . '/logo-ab.png', self::png());

        $result = $this->download([new Response(200, ['Content-Type' => 'text/plain'], "not found\n")], true);

        self::assertFalse($result);
        self::assertSame(self::png(), file_get_contents($this->dir . '/logo-ab.png'));
        self::assertSame(['logo-ab.png'], $this->files());
    }

    public function testAFileThatNeedNotBeAnImageIsSaved(): void
    {
        $pdf = new Response(200, ['Content-Type' => 'application/pdf'], "%PDF-1.4\n%%EOF\n");
        $result = $this->download([$pdf], false);

        self::assertNotFalse($result);
        self::assertSame(['logo-ab.png'], $this->files());
    }

    /** Records what the application logger is given while $run runs. */
    private function logsOf(callable $run): TestHandler
    {
        $handler = new TestHandler();
        $logger = LoggerUtility::getLogger();
        $logger->pushHandler($handler);
        try {
            $run();
        } finally {
            $logger->popHandler();
        }
        return $handler;
    }

    /** A file the STS does not have is normal on every sync, not an error. */
    public function testAFileTheStsDoesNotHaveIsLoggedAsInfo(): void
    {
        $logs = $this->logsOf(function (): void {
            self::assertFalse($this->download([new Response(404, [], 'Not Found')], true));
        });

        self::assertFalse($logs->hasErrorRecords());
        self::assertTrue($logs->hasInfoThatContains('Remote file not found'));
        self::assertSame([], $this->files());
    }

    public function testAServerErrorIsStillLoggedAsAnError(): void
    {
        $logs = $this->logsOf(function (): void {
            self::assertFalse($this->download([new Response(500, [], 'boom')], true));
        });

        self::assertTrue($logs->hasErrorThatContains('HTTP error while downloading'));
        self::assertFalse($logs->hasInfoThatContains('Remote file not found'));
        self::assertSame([], $this->files());
    }

    /** A download killed mid-way leaves its .part file; the next one clears it. */
    public function testAStalePartFileIsDeletedAndAFreshOneKept(): void
    {
        file_put_contents($this->dir . '/logo-ab.png.dead0001.part', 'half');
        touch($this->dir . '/logo-ab.png.dead0001.part', time() - 7200);
        file_put_contents($this->dir . '/other.png.live0001.part', 'in progress');

        $result = $this->download([new Response(200, ['Content-Type' => 'image/png'], self::png())], true);

        self::assertSame(strlen(self::png()), $result);
        $files = $this->files();
        sort($files);
        self::assertSame(['logo-ab.png', 'other.png.live0001.part'], $files);
    }
}
