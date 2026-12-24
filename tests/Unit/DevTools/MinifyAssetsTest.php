<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** bin/build/minify-assets.php --check finds a small copy that does not belong to its readable file. */
final class MinifyAssetsTest extends TestCase
{
    private const SCRIPT = __DIR__ . '/../../../bin/build/minify-assets.php';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/minify-assets-' . bin2hex(random_bytes(6));
        mkdir("$this->root/public/assets/css", 0700, true);
        copy(dirname(__DIR__, 3) . '/public/assets/css/text-box.css', $this->file('text-box.css'));
        copy(dirname(__DIR__, 3) . '/public/assets/css/text-box.min.css', $this->file('text-box.min.css'));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->file('*')) ?: []);
        foreach (['/public/assets/css', '/public/assets', '/public', ''] as $folder) {
            rmdir($this->root . $folder);
        }
    }

    private function file(string $name): string
    {
        return "$this->root/public/assets/css/$name";
    }

    /** @return array{int, string} */
    private function check(string $root): array
    {
        $command = sprintf(
            '%s %s --check --root=%s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::SCRIPT),
            escapeshellarg($root)
        );
        exec($command, $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }

    public function testEverySmallCopyInTheRepositoryMatches(): void
    {
        [$exit, $said] = $this->check(dirname(__DIR__, 3));

        self::assertSame(0, $exit, $said);
    }

    public function testAMatchingCopyPasses(): void
    {
        self::assertSame([0, 'minify-assets: 1 small copies match.'], $this->check($this->root));
    }

    /** @return iterable<string, array{string}> */
    public static function folders(): iterable
    {
        foreach (['css', 'js', 'plugins/datatables', 'plugins/daterangepicker'] as $folder) {
            yield $folder => [$folder];
        }
    }

    #[DataProvider('folders')]
    public function testEveryFolderOfOurFilesIsChecked(string $folder): void
    {
        $assets = "$this->root/public/assets";
        if (!is_dir("$assets/$folder")) {
            mkdir("$assets/$folder", 0700, true);
        }
        file_put_contents("$assets/$folder/new.js", 'let a = 1;');
        try {
            [$exit, $said] = $this->check($this->root);
        } finally {
            unlink("$assets/$folder/new.js");
            foreach (array_diff([$folder, dirname($folder)], ['css', '.']) as $dir) {
                rmdir("$assets/$dir");
            }
        }

        self::assertSame(1, $exit);
        self::assertStringContainsString("public/assets/$folder/new.js has no small copy.", $said);
    }

    public function testAFileSavedWhileItsCopyIsMadeIsNotCurrent(): void
    {
        unlink($this->file('text-box.min.css'));
        $source = escapeshellarg($this->file('text-box.css'));
        file_put_contents($this->file('npx'), "#!/bin/sh\ncat $source\necho '.b{}' >> $source\n");
        chmod($this->file('npx'), 0700);
        exec(sprintf(
            'PATH=%s:$PATH %s %s --root=%s 2>&1',
            escapeshellarg(dirname($this->file('npx'))),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(self::SCRIPT),
            escapeshellarg($this->root)
        ), $lines, $exit);

        self::assertSame(0, $exit, implode("\n", $lines));
        self::assertSame(1, $this->check($this->root)[0]);
    }

    public function testACopyThatCannotBeWrittenFails(): void
    {
        unlink($this->file('text-box.min.css'));
        mkdir($this->file('text-box.min.css'));
        // A stand-in for esbuild, so the test needs no Node.
        file_put_contents($this->file('npx'), "#!/bin/sh\necho '.a{color:red}'\n");
        chmod($this->file('npx'), 0700);
        try {
            exec(sprintf(
                'PATH=%s:$PATH %s %s --root=%s 2>&1',
                escapeshellarg(dirname($this->file('npx'))),
                escapeshellarg(PHP_BINARY),
                escapeshellarg(self::SCRIPT),
                escapeshellarg($this->root)
            ), $lines, $exit);
        } finally {
            rmdir($this->file('text-box.min.css'));
        }

        self::assertSame(1, $exit);
        self::assertSame(['minify-assets: could not write the small copy of css/text-box.css.'], $lines);
    }

    /** @return iterable<string, array{callable(callable): mixed, string}> */
    public static function changes(): iterable
    {
        yield 'the readable file changed' => [
            static fn(callable $file) => file_put_contents($file('text-box.css'), '.a { color: red }', FILE_APPEND),
            'text-box.css does not match its small copy.',
        ];
        yield 'the small copy changed by hand' => [
            static fn(callable $file) => file_put_contents($file('text-box.min.css'), '.a{color:red}', FILE_APPEND),
            'text-box.css does not match its small copy.',
        ];
        yield 'an empty small copy' => [
            static fn(callable $file) => file_put_contents($file('text-box.min.css'), ''),
            'text-box.css does not match its small copy.',
        ];
        yield 'no small copy' => [
            static fn(callable $file) => unlink($file('text-box.min.css')),
            'text-box.css has no small copy.',
        ];
    }

    #[DataProvider('changes')]
    public function testAWrongCopyFails(callable $change, string $message): void
    {
        $change($this->file(...));
        [$exit, $said] = $this->check($this->root);

        self::assertSame(1, $exit);
        self::assertStringContainsString($message, $said);
        self::assertStringContainsString('composer minify-assets', $said);
    }
}
