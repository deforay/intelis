<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-asset-links.php refuses any /assets/ script or stylesheet
 * link a browser would load without _asset()'s version.
 */
final class CheckAssetLinksTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/check-asset-links-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** @return array{int, string} exit code and what it printed */
    private function check(string $source): array
    {
        file_put_contents($this->dir . '/page.php', $source);
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($this->dir);
        exec($command . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** @return array<string, array{string}> */
    public static function unversionedLinks(): array
    {
        return [
            'double quotes' => ['<script src="/assets/js/x.js"></script>'],
            'single quotes' => ["<link href='/assets/css/x.css' rel='stylesheet'>"],
            'spaces around =' => ['<script src = "/assets/js/x.js"></script>'],
            'upper case' => ['<script SRC="/assets/js/x.js"></script>'],
            'line break before the value' => ["<script src=\n    \"/assets/js/x.js\"></script>"],
            'no quotes' => ['<script src=/assets/js/x.js></script>'],
            'no quotes, then another attribute' => ['<script src=/assets/js/x.js defer></script>'],
            'a stylesheet, no quotes' => ['<link href=/assets/css/x.css rel=stylesheet>'],
            'a script property' => ["<script>s.src = '/assets/js/x.js';</script>"],
            'right after PHP that may print nothing' => ['<script <?= $nonce ?>src="/assets/js/x.js"></script>'],
            // Not told apart from a link: see the comment on PATTERN.
            'src= inside another value' => ['<div data-config="mode=lazy src=/assets/js/x.js on"></div>'],
            'a space in the quoted path' => ['<script src="/assets/js/my file.js"></script>'],
            'a fragment' => ['<script src="/assets/js/x.js#main"></script>'],
            'spaces inside the quotes' => ['<script SRC = " /assets/js/x.js "></script>'],
            'a line break before the fragment' => ["<script src=\"/assets/js/x.js\n#main\"></script>"],
            "an apostrophe, no quotes" => ["<script src=/assets/js/user's.js></script>"],
            'a fragment, no quotes' => ['<script src=/assets/js/x.js#main></script>'],
            "a fragment holding the other quote" => ['<script src="/assets/js/x.js#user\'s"></script>'],
        ];
    }

    #[DataProvider('unversionedLinks')]
    public function testALinkWithoutTheVersionFails(string $link): void
    {
        [$code, $out] = $this->check("<?php ?>\n\n" . $link . "\n");

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('page.php:3', $out, 'It names the line the link starts on');
    }

    /** @return array<string, array{string}> */
    public static function outsideLinks(): array
    {
        return [
            'a script' => ['<script src="https://cdn.example.org/x.min.js"></script>'],
            'a stylesheet with a query string' => ["<link rel=\"stylesheet\" href='http://example.org/x.css?v=1'>"],
            'no scheme, in JavaScript' => ["worker.src = '//cdn.example.org/lib/x.worker.js';"],
            'no quotes' => ['<script src=https://cdn.example.org/x.js></script>'],
            'no quotes, a query string' => ['<link href=//example.org/x.css?v=1 rel=stylesheet>'],
            'a script without a file name' => ['<script async src="https://cdn.example.org/latest"></script>'],
            'a font service' => ['<link rel="stylesheet" href="https://fonts.example.org/css2?family=Roboto">'],
            'a module' => ['await import("https://cdn.example.org/x.mjs")'],
        ];
    }

    #[DataProvider('outsideLinks')]
    public function testAScriptOrStylesheetFromAnotherWebsiteFails(string $link): void
    {
        [$code, $out] = $this->check("<?php ?>\n\n" . $link . "\n");

        self::assertSame(1, $code, $out);
        self::assertStringContainsString('page.php:3: a script or stylesheet comes from another website', $out);
    }

    public function testAnOrdinaryLinkToAnotherWebsitePasses(): void
    {
        [$code, $out] = $this->check(
            '<a href="https://www.example.org/copyright">x</a> <a href="https://nodejs.org/">y</a> // a.js'
        );

        self::assertSame(0, $code, $out);
    }

    /** @return array<string, array{string}> */
    public static function defaultFolders(): array
    {
        return ['app' => ['app'], 'public' => ['public']];
    }

    /** With no folders named, it reads app/ and public/ of the repository. */
    #[DataProvider('defaultFolders')]
    public function testWithNoFolderNamedItReadsAppAndPublic(string $folder): void
    {
        mkdir("{$this->dir}/app");
        mkdir("{$this->dir}/public");
        mkdir("{$this->dir}/other");
        mkdir("{$this->dir}/$folder/module/forms", 0777, true);
        file_put_contents("{$this->dir}/$folder/page.php", '<script src="/assets/js/x.js"></script>');
        $deep = "<?php ?>\n<script src=\"/assets/js/z.js\"></script>";
        file_put_contents("{$this->dir}/$folder/module/forms/deep.php", $deep);
        // Outside app/ and public/: not read.
        file_put_contents("{$this->dir}/other/page.php", '<script src="/assets/js/y.js"></script>');
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = 'CHECK_ASSET_LINKS_ROOT=' . escapeshellarg($this->dir) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        exec($command . ' 2>&1', $out, $code);
        unlink("{$this->dir}/$folder/page.php");
        unlink("{$this->dir}/$folder/module/forms/deep.php");
        rmdir("{$this->dir}/$folder/module/forms");
        rmdir("{$this->dir}/$folder/module");
        unlink("{$this->dir}/other/page.php");
        rmdir("{$this->dir}/app");
        rmdir("{$this->dir}/public");
        rmdir("{$this->dir}/other");

        self::assertSame(1, $code, implode("\n", $out));
        self::assertStringContainsString("$folder/page.php:1", implode("\n", $out));
        $nested = 'Nested folders are read';
        self::assertStringContainsString("$folder/module/forms/deep.php:2", implode("\n", $out), $nested);
        self::assertStringNotContainsString('other/page.php', implode("\n", $out));
    }

    public function testAFolderIsReadFromWhereTheCommandRuns(): void
    {
        file_put_contents($this->dir . '/page.php', '<script src="/assets/js/x.js"></script>');
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = 'cd ' . escapeshellarg(dirname($this->dir)) . ' && ' . escapeshellarg(PHP_BINARY) . ' '
            . escapeshellarg($script) . ' ' . escapeshellarg(basename($this->dir));
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(1, $code, implode("\n", $out));
        self::assertStringContainsString('page.php:1', implode("\n", $out));
    }

    public function testEveryFolderNamedIsRead(): void
    {
        $second = $this->dir . '/second';
        mkdir($second);
        file_put_contents($this->dir . '/page.php', '<?php ?>');
        file_put_contents($second . '/later.php', '<script src="/assets/js/x.js"></script>');
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' '
            . escapeshellarg($this->dir . '/page.php') . ' ' . escapeshellarg($second);
        exec($command . ' 2>&1', $out, $code);
        unlink($second . '/later.php');
        rmdir($second);

        self::assertSame(2, $code, 'A file is not a folder: ' . implode("\n", $out));

        mkdir($second);
        file_put_contents($second . '/later.php', '<script src="/assets/js/x.js"></script>');
        $first = $this->dir . '/first';
        mkdir($first);
        file_put_contents($first . '/earlier.php', "<?php ?>\n<script src=\"/assets/js/y.js\"></script>");
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' '
            . escapeshellarg($first) . ' ' . escapeshellarg($second);
        exec($command . ' 2>&1', $out2, $code2);
        unlink($second . '/later.php');
        unlink($first . '/earlier.php');
        rmdir($second);
        rmdir($first);

        self::assertSame(1, $code2, implode("\n", $out2));
        self::assertStringContainsString('earlier.php:2', implode("\n", $out2));
        self::assertStringContainsString('later.php:1', implode("\n", $out2));
    }

    public function testFoldersNamedAreReadInPlaceOfAppAndPublic(): void
    {
        mkdir("{$this->dir}/app");
        mkdir("{$this->dir}/clean");
        file_put_contents("{$this->dir}/app/page.php", '<script src="/assets/js/x.js"></script>');
        file_put_contents("{$this->dir}/clean/page.php", '<?php ?>');
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = 'CHECK_ASSET_LINKS_ROOT=' . escapeshellarg($this->dir) . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg("{$this->dir}/clean");
        exec($command . ' 2>&1', $out, $code);
        unlink("{$this->dir}/app/page.php");
        unlink("{$this->dir}/clean/page.php");
        rmdir("{$this->dir}/app");
        rmdir("{$this->dir}/clean");

        self::assertSame(0, $code, implode("\n", $out));
    }

    public function testARootThatIsNotThereIsRefused(): void
    {
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $command = 'CHECK_ASSET_LINKS_ROOT=' . escapeshellarg($this->dir . '/not-here') . ' '
            . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(2, $code, implode("\n", $out));
    }

    public function testAFolderThatIsNotThereIsRefused(): void
    {
        $script = dirname(__DIR__, 3) . '/bin/build/check-asset-links.php';
        $missing = $this->dir . '/not-here';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($missing);
        exec($command . ' 2>&1', $out, $code);

        self::assertSame(2, $code, implode("\n", $out));
    }

    public function testALongFragmentDoesNotHideTheLinksAfterIt(): void
    {
        $long = str_repeat('a', 200000);
        [$code, $out] = $this->check('<?php ?><script src="/assets/js/x.js?v=1#' . $long . "\"></script>\n"
            . "<script src='/assets/js/a.js#" . $long . "'></script>\n"
            . '<script src="/assets/js/b.js"></script>' . "\n");

        self::assertSame(1, $code, substr($out, 0, 300));
        self::assertStringContainsString('page.php:2', $out);
        self::assertStringContainsString('page.php:3', $out);
    }

    public function testEveryLinkWithoutTheVersionIsNamed(): void
    {
        [$code, $out] = $this->check("<?php ?>\n<script src=\"/assets/js/a.js\"></script>\n"
            . "<script src=\"<?= _asset('/assets/js/b.js') ?>\"></script>\n"
            . "<link href=\"/assets/css/c.css\"><script src='/assets/js/d.js'></script>\n");

        self::assertSame(1, $code, $out);
        self::assertSame(1, substr_count($out, 'page.php:2'), $out);
        self::assertSame(0, substr_count($out, 'page.php:3'), $out);
        self::assertSame(2, substr_count($out, 'page.php:4'), 'Both links on one line are named');
    }

    /** @return array<string, array{string}> */
    public static function versionedLinks(): array
    {
        return [
            'through _asset()' => ["<script src=\"<?= _asset('/assets/js/x.js') ?>\"></script>"],
            'with a version' => ['<script src="/assets/js/x.js?v=123"></script>'],
            'no quotes, with a version' => ['<script src=/assets/js/x.js?v=123></script>'],
            'a version, then a fragment' => ['<script src="/assets/js/x.js?v=123#main"></script>'],
            'an image whose fragment ends in .js' => ['<img src=/assets/img/icons.svg#x.js>'],
            'an image whose quoted fragment ends in .js' => ['<img src="/assets/img/icons.svg#x.js">'],
            'a version ending in .js' => ['<script src="/assets/js/x.js?v=build.js"></script>'],
            'a version ending in .css, single quotes' => ["<link href='/assets/css/x.css?v=build.css'>"],
            'a version ending in .js, no quotes' => ['<script src=/assets/js/x.js?v=build.js></script>'],
            'an image' => ['<img src="/assets/img/x.png">'],
            'a data-src attribute' => ['<div data-src=/assets/js/x.js></div>'],
            'a data-href attribute' => ['<a data-href="/assets/css/x.css"></a>'],
            'a longer name ending in src' => ['<div data-originalsrc="/assets/js/x.js"></div>'],
            'a longer name ending in href' => ['<a xhref=/assets/css/x.css></a>'],
            'a longer name' => ['<script src="/assets/js/x.json"></script>'],
            'no quotes, + in the path, with a version' => ['<script src=/assets/js/x.js+b.js?v=1></script>'],
            'no quotes, comma in the path, with a version' => ['<script src=/assets/js/x.js,b.js?v=1></script>'],
            'quoted, + in the path, with a version' => ['<script src="/assets/js/x.js+b.js?v=1"></script>'],
        ];
    }

    #[DataProvider('versionedLinks')]
    public function testOtherLinksPass(string $link): void
    {
        [$code, $out] = $this->check("<?php ?>\n" . $link . "\n");

        self::assertSame(0, $code, $out);
    }
}
