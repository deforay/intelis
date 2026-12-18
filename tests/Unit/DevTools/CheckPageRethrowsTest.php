<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * bin/build/check-page-rethrows.php refuses a page that logs a failure and
 * rethrows it, or rethrows it as a new exception without the original.
 */
final class CheckPageRethrowsTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/check-page-rethrows-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app/classes', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['/app/classes/Service.php', '/app/page.php'] as $file) {
            @unlink($this->dir . $file);
        }
        rmdir($this->dir . '/app/classes');
        rmdir($this->dir . '/app');
        rmdir($this->dir);
    }

    /** @return array{int, string} exit code and what it printed */
    private function check(string $source, string $file = '/app/page.php'): array
    {
        file_put_contents($this->dir . $file, "<?php\n" . $source);
        $script = dirname(__DIR__, 3) . '/bin/build/check-page-rethrows.php';
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script)
            . ' ' . escapeshellarg($this->dir . '/app');
        exec($command . ' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    /** @return array<string, array{string, string}> */
    public static function failingCatches(): array
    {
        return [
            'logs and rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::logError(\$e->getMessage());\n    throw"
                    . " \$e;\n}",
                'logged twice',
            ],
            'logs at any level and rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::log('error', 'x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'logs and rethrows as a new one' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::logError('x', ['a' => [1]]);\n"
                    . "    \$db->rollbackTransaction();\n    throw new SystemException(\$e->getMessage(), 500,"
                        . " \$e);\n}",
                'logged twice',
            ],
            'a new one without the original' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(\$e->getMessage(), 500);\n}",
                'without the caught one',
            ],
            'a new one, nothing caught by name' => [
                "try { run(); } catch (Throwable) {\n    throw new SystemException('Invalid request', 400);\n}",
                'without the caught one',
            ],
            'logs with the namespace written out' => [
                "try { run(); } catch (Throwable \$e) {\n    \\App\\Utilities\\LoggerUtility::logError('x');\n   "
                    . " throw \$e;\n}",
                'logged twice',
            ],
            'the original only inside another call' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(describe(\$e), 500);\n}",
                'without the caught one',
            ],
            'the original only as an argument of another call' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(wrap(1, \$e, 2), 500);\n}",
                'without the caught one',
            ],
            'a comment between throw and new' => [
                "try { run(); } catch (Throwable \$e) {\n    throw /* wrapped */ new SystemException('x');\n}",
                'without the caught one',
            ],
            'logs after an arrow function, then rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    \$f = fn(\$x) => \$x + 1;\n"
                    . "    LoggerUtility::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'logs beside an arrow function in one statement' => [
                "try { run(); } catch (Throwable \$e) {\n    \$r = [fn() => 1, LoggerUtility::logError('x')];\n   "
                    . " throw \$e;\n}",
                'logged twice',
            ],
            'logs under an alias' => [
                "use App\\Utilities\\LoggerUtility as Log;\ntry { run(); } catch (Throwable \$e) {\n   "
                    . " Log::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'logs in an unbraced else, then rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a) \$b = 1;\n    else"
                    . " LoggerUtility::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'logs after an unbraced branch' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a) \$b = 1;\n    LoggerUtility::logError('x');\n "
                    . "   throw \$e;\n}",
                'logged twice',
            ],
            'logs in an expression, then rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    \$x ?: LoggerUtility::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'rethrows after an unbraced else' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::logError('x');\n    if (\$a) \$b = 1;"
                    . " else \$b = 2;\n    throw \$e;\n}",
                'logged twice',
            ],
            'a comment beside ::' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility /* report */ :: /* it */ logError('x');\n"
                    . "    throw \$e;\n}",
                'logged twice',
            ],
            'logs after an alternative-syntax branch' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a): \$b = 1; endif;\n   "
                    . " LoggerUtility::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'logs after a nested alternative-syntax branch' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a): if (\$b): \$c = 1; endif; \$d = 2; endif;\n"
                    . "    LoggerUtility::logError('x');\n    throw \$e;\n}",
                'logged twice',
            ],
            'the original as the message' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(\$e);\n}",
                'without the caught one',
            ],
            'a refusal in place of the original' => [
                "try { run(); } catch (Throwable \$e) {\n    throw SystemException::refusal('Invalid request');\n}",
                'without the caught one',
            ],
            'a refusal in brackets in place of the original' => [
                "try { run(); } catch (Throwable \$e) {\n"
                    . "    throw (SystemException::refusal('Invalid request'))->withLogContext(['lab' => 1]);\n}",
                'without the caught one',
            ],
            'the original as the code' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException('bad', \$e);\n}",
                'without the caught one',
            ],
            'the original third to a redirect' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new RedirectException('/', null, \$e);\n}",
                'without the caught one',
            ],
            'the original only inside an array' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException('x', 500, [\$e][0] ?? null);\n}",
                'without the caught one',
            ],
            'only rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    throw \$e;\n}",
                'it only rethrows the caught exception: remove the catch',
            ],
            'only rethrows, after a comment' => [
                "try { run(); } catch (Throwable \$e) {\n    // The handler logs it.\n    throw \$e;\n}",
                'it only rethrows the caught exception: remove the catch',
            ],
            'only rethrows, with a finally after it' => [
                "try { run(); } catch (Throwable \$e) {\n    throw \$e;\n} finally {\n    \$db->close();\n}",
                'it only rethrows the caught exception: remove the catch',
            ],
            'a new one holding another variable of the same start' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException('x', 500, \$error);\n}",
                'without the caught one',
            ],
        ];
    }

    #[DataProvider('failingCatches')]
    public function testACatchThatLogsAndRethrowsOrDropsTheOriginalFails(string $source, string $why): void
    {
        [$code, $out] = $this->check($source);

        self::assertSame(1, $code, $out);
        self::assertMatchesRegularExpression('/page\\.php:[23]:/', $out);
        self::assertStringContainsString($why, $out);
    }

    /** @return array<string, array{string}> */
    public static function passingCatches(): array
    {
        return [
            'only rethrows, with another catch after it' => [
                "try { run(); } catch (SystemException \$e) {\n    throw \$e;\n} catch (Throwable \$e) {\n"
                    . "    \$_SESSION['alertMsg'] = 'x';\n}",
            ],
            'throws another exception than the one it caught' => [
                "try { run(); } catch (Throwable \$e) {\n    throw \$pending;\n}",
            ],
            'rethrows, then has another statement' => [
                "try { run(); } catch (Throwable \$e) {\n    throw \$e;\n    \$db->rollbackTransaction();\n}",
            ],
            'rolls back, then rethrows' => [
                "try { run(); } catch (Throwable \$e) {\n    \$db->rollbackTransaction();\n    throw \$e;\n}",
            ],
            'rethrows as is' => ["try { run(); } catch (Throwable \$e) {\n    \$db->rollbackTransaction();\n   "
                . " throw \$e;\n}"],
            'rethrows as the previous of a new one' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(\$e->getMessage(), 500,"
                    . " \$e);\n}",
            ],
            'the original as a named argument' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException('x', 500, previous: \$e);\n}",
            ],
            'the original after a message built from it' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(sprintf('%s',"
                    . " \$e->getMessage()), 500, \$e);\n}",
            ],
            'a comma inside an interpolated message' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new SystemException(\"Failed \$a,\$b"
                    . " {\$c['x,y']}\", 500, \$e);\n}",
            ],
            'the original second, as a redirect takes it' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new RedirectException('/login.php', \$e);\n}",
            ],
            'reads a constant of the logger' => [
                "try { run(); } catch (Throwable \$e) {\n    \$level = LoggerUtility::LOG_LEVEL;\n    throw \$e;\n}",
            ],
            'takes the logger as a callable' => [
                "try { run(); } catch (Throwable \$e) {\n    \$log = LoggerUtility::logError(...);\n    throw \$e;\n}",
            ],
            'a redirect under another name' => [
                "use App\\Exceptions\\RedirectException as Redirect;\n"
                    . "try { run(); } catch (Throwable \$e) {\n    throw new Redirect('/home', \$e);\n}",
            ],
            'a redirect named with its namespace' => [
                "try { run(); } catch (Throwable \$e) {\n    throw new \\App\\Exceptions\\RedirectException('/',"
                    . " \$e);\n}",
            ],
            'passes details to the handler' => [
                "try { run(); } catch (Throwable \$e) {\n"
                    . "    throw (new SystemException('x', 500, \$e))->withLogContext(['lab' => 1]);\n}",
            ],
            'logs and handles it, no rethrow' => [
                "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::logError('x');\n   "
                    . " \$_SESSION['alertMsg'] = 'y';\n}",
            ],
            'logs in one branch, rethrows in another' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$e->getCode() === 1062) {\n"
                    . "        LoggerUtility::logWarning('x');\n    } else {\n        throw \$e;\n    }\n}",
            ],
            'rethrows in a branch, logs after it' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$e instanceof RedirectException) {\n        throw"
                    . " \$e;\n    }\n"
                    . "    LoggerUtility::logError('x');\n}",
            ],
            'only takes the logger, writes nothing' => [
                "try { run(); } catch (Throwable \$e) {\n    \$logger = LoggerUtility::getLogger();\n    throw \$e;\n}",
            ],
            'an arrow function inside the catch that logs' => [
                "try { run(); } catch (Throwable \$e) {\n    \$report = fn() => LoggerUtility::logError('x');\n   "
                    . " throw \$e;\n}",
            ],
            'an arrow function passed to a call that logs' => [
                "try { run(); } catch (Throwable \$e) {\n    defer(fn() => LoggerUtility::logError('x', [1, 2]),"
                    . " 5);\n    throw \$e;\n}",
            ],
            'logs or rethrows, unbraced' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$optional) LoggerUtility::logWarning('x');\n   "
                    . " else throw \$e;\n}",
            ],
            'logs in an unbraced loop, then handles it' => [
                "try { run(); } catch (Throwable \$e) {\n    foreach (\$xs as \$x) LoggerUtility::logError(\$x);\n  "
                    . "  \$_SESSION['m'] = 1;\n}",
            ],
            'logs in an else if, rethrows in the if' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a) { throw \$e; } else if (\$b)"
                    . " LoggerUtility::logError('x');\n}",
            ],
            'logs or rethrows, in one expression' => [
                "try { run(); } catch (Throwable \$e) {\n    \$optional ? LoggerUtility::logWarning('x') : throw"
                    . " \$e;\n}",
            ],
            'logs in an alternative-syntax branch that returns' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$debug): \$n = 1;"
                    . " LoggerUtility::logError('debug'); return; endif;\n"
                    . "    throw \$e;\n}",
            ],
            'logs after a nested alternative-syntax branch, inside the outer one' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a): if (\$b): \$c = 1; endif;"
                    . " LoggerUtility::logError('x'); return; endif;\n"
                    . "    throw \$e;\n}",
            ],
            'logs in a nested alternative-syntax loop' => [
                "try { run(); } catch (Throwable \$e) {\n    if (\$a):\n        foreach (\$xs as \$x):"
                    . " LoggerUtility::logError(\$x); endforeach;\n"
                    . "        return;\n    endif;\n    throw \$e;\n}",
            ],
            'a closure inside the catch that logs' => [
                "try { run(); } catch (Throwable \$e) {\n    \$f = function () { LoggerUtility::logError('x'); };\n "
                    . "   throw \$e;\n}",
            ],
        ];
    }

    #[DataProvider('passingCatches')]
    public function testACatchThatRethrowsWithoutLoggingPasses(string $source): void
    {
        [$code, $out] = $this->check($source);

        self::assertSame(0, $code, $out);
    }

    public function testServiceCodeIsNotRead(): void
    {
        // It also runs from the command line, where no error handler logs for it.
        [$code, $out] = $this->check(
            "try { run(); } catch (Throwable \$e) {\n    LoggerUtility::logError('x');\n    throw \$e;\n}",
            '/app/classes/Service.php'
        );

        self::assertSame(0, $code, $out);
    }

    public function testTheAppPassesTheCheck(): void
    {
        $script = dirname(__DIR__, 3) . '/bin/build/check-page-rethrows.php';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);

        self::assertSame(0, $code, implode("\n", $out));
    }
}
