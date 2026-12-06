<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bin/ script index (bin/lib/help.php) and the --help contract (bin/README.md).
 *
 * A script missing from the index lands under "Other" in bin/help.php, and a script that
 * reads --help only after bootstrap cannot answer it on a machine whose database or .env
 * is broken. A script that never reads --help is worse: asked for help, it runs.
 *
 * Every script answers --help before bootstrap, so the test runs --help on each one.
 */
final class BinScriptsTest extends TestCase
{
    private const string BIN = __DIR__ . '/../../../bin';

    protected function setUp(): void
    {
        self::loadHelpLibrary();
    }

    public function testEveryScriptIsInTheIndex(): void
    {
        $missing = array_values(array_diff(self::scripts(), array_keys(bin_help_category_map())));

        self::assertSame([], $missing, 'Add these to bin_help_category_map() in bin/lib/help.php');
    }

    public function testTheIndexNamesNoScriptThatIsGone(): void
    {
        $gone = array_values(array_diff(array_keys(bin_help_category_map()), self::scripts()));

        self::assertSame([], $gone, 'Remove these from bin_help_category_map() in bin/lib/help.php');
    }

    public function testEveryCategoryInTheIndexIsDeclared(): void
    {
        $undeclared = array_values(array_diff(
            array_unique(array_values(bin_help_category_map())),
            array_keys(bin_help_categories())
        ));

        self::assertSame([], $undeclared);
    }

    public function testEveryScriptHasASummary(): void
    {
        $without = array_values(array_filter(
            self::scripts(),
            static fn (string $s): bool => bin_help_summary(self::BIN . '/' . $s) === ''
        ));

        self::assertSame([], $without, 'Start these with a /** ... */ block describing what they do');
    }

    public function testEveryScriptAnswersHelpBeforeBootstrap(): void
    {
        $failing = array_values(array_filter(
            self::scripts(),
            static fn (string $s): bool => !self::answersHelpFirst($s)
        ));

        self::assertSame(
            [],
            $failing,
            'Call bin_help_if_requested(__FILE__) before requiring bootstrap.php in these. See bin/README.md.'
        );
    }

    /** @return array<string, array{string}> */
    public static function helpScripts(): array
    {
        $rows = [];
        foreach (self::scripts() as $script) {
            // Only a script that answers --help first is safe to run with it.
            if (self::answersHelpFirst($script)) {
                $rows[$script] = [$script];
            }
        }

        return $rows;
    }

    #[DataProvider('helpScripts')]
    public function testHelpPrintsTheLeadingCommentAndExits(string $script): void
    {
        $path = self::BIN . '/' . $script;
        $pipes = [];
        $proc = proc_open(
            [PHP_BINARY, $path, '--help'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        self::assertSame(0, proc_close($proc), $err);
        self::assertSame(bin_extract_docblock($path), trim($out));
        self::assertStringNotContainsString('(no description)', $out);
    }

    public function testTheLeadingDocblockIsTheDescription(): void
    {
        $file = $this->fixture(
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "/**\n * Does one thing.\n *\n * Usage: x\n */\n\n/** @var Foo \$x */\n"
        );

        self::assertSame("Does one thing.\n\nUsage: x", bin_extract_docblock($file));
        self::assertSame('Does one thing.', bin_help_summary($file));
    }

    public function testALeadingSlashCommentRunIsTheDescriptionAndALaterTypeHintIsNot(): void
    {
        $file = $this->fixture(
            "#!/usr/bin/env php\n<?php\n\n"
            . "// Sends the queued emails.\n//\n//   php x.php\n\nuse A\\B;\n/** @var B \$b */\n"
        );

        self::assertSame("Sends the queued emails.\n\n  php x.php", bin_extract_docblock($file));
        self::assertSame('Sends the queued emails.', bin_help_summary($file));
    }

    public function testAScriptThatStartsWithCodeHasNoDescription(): void
    {
        $file = $this->fixture("<?php\n\$a = 1;\n/** Not a description. */\n");

        self::assertSame('', bin_help_summary($file));
        self::assertStringContainsString('(no description)', bin_extract_docblock($file));
    }

    /** @return list<string> */
    private static function scripts(): array
    {
        self::loadHelpLibrary();

        return bin_help_scripts(self::BIN);
    }

    /** Loaded on first use, not at file level: a test file declares a class and does nothing else. */
    private static function loadHelpLibrary(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/lib/help.php';
    }

    /** Whether bin_help_if_requested() is called before any require of bootstrap.php. */
    private static function answersHelpFirst(string $script): bool
    {
        $src = (string) file_get_contents(self::BIN . '/' . $script);
        if (preg_match('/^\s*bin_help_if_requested\s*\(/m', $src, $help, PREG_OFFSET_CAPTURE) !== 1) {
            return false;
        }
        if (preg_match('/^\s*require(_once)?\b[^;]*bootstrap\.php/m', $src, $boot, PREG_OFFSET_CAPTURE) !== 1) {
            return true;
        }

        return $help[0][1] < $boot[0][1];
    }

    private function fixture(string $content): string
    {
        self::loadHelpLibrary();
        $file = sys_get_temp_dir() . '/intelis-binhelp-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, $content);
        register_shutdown_function(static fn () => @unlink($file));

        return $file;
    }
}
