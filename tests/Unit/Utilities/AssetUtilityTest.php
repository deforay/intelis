<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\AssetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssetUtilityTest extends TestCase
{
    private const array FILES = ['both.css' => 100, 'both.min.css' => 200, 'one.js' => 300, 'made.min.js' => 400];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/asset-url-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        foreach (self::FILES as $name => $time) {
            touch("$this->root/$name", $time);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::FILES) as $name) {
            unlink("$this->root/$name");
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function paths(): iterable
    {
        yield 'the small copy' => ['/both.css', true, '/both.min.css?v=200'];
        yield 'the readable file for a developer' => ['/both.css', false, '/both.css?v=100'];
        yield 'no small copy' => ['/one.js', true, '/one.js?v=300'];
        yield 'a file that is small already' => ['/made.min.js', true, '/made.min.js?v=400'];
        yield 'no slash in front' => ['both.css', true, '/both.min.css?v=200'];
        yield 'no file' => ['/none.css', true, '/none.css'];
    }

    #[DataProvider('paths')]
    public function testAPageGetsTheRightFile(string $path, bool $small, string $url): void
    {
        self::assertSame($url, AssetUtility::url($path, $this->root, $small));
    }

    /** The tests have an _asset() of their own, so read the one of the app. */
    public function testOnlyADeveloperGetsTheReadableFile(): void
    {
        $code = (string) file_get_contents(ROOT_PATH . '/app/system/functions.php');

        self::assertStringContainsString(
            "AssetUtility::url(\$path, WEB_ROOT, APPLICATION_ENV !== 'development')",
            $code
        );
    }
}
