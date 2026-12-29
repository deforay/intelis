<?php

declare(strict_types=1);

namespace Tests\Unit\ErrorHandlers;

use App\ErrorHandlers\PhpErrorHandler;
use App\Utilities\LoggerUtility;
use ErrorException;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;

final class PhpErrorHandlerTest extends TestCase
{
    private TestHandler $logs;
    private int $reporting;
    private bool $installed = false;

    protected function setUp(): void
    {
        $this->logs = new TestHandler();
        LoggerUtility::getLogger()->pushHandler($this->logs);
        // What production runs with; the test runner narrows it.
        $this->reporting = error_reporting(E_ALL);
    }

    protected function tearDown(): void
    {
        LoggerUtility::getLogger()->popHandler();
        if ($this->installed) {
            restore_error_handler();
        }
        error_reporting($this->reporting);
    }

    private function install(bool $verbose): void
    {
        set_error_handler(new PhpErrorHandler($verbose));
        $this->installed = true;
    }

    public function testAWarningSilencedWithAtIsNotLogged(): void
    {
        $this->install(verbose: true);

        // What provision.php does to a directory the running user does not own.
        $result = @chmod(sys_get_temp_dir() . '/no-such-dir-' . bin2hex(random_bytes(4)), 0770);

        $this->assertFalse($result);
        $this->assertSame([], $this->logs->getRecords());
    }

    public function testInDebugModeAWarningIsLoggedAsAWarningNotAnError(): void
    {
        $this->install(verbose: true);

        trigger_error('Something odd', E_USER_WARNING);

        $this->assertTrue($this->logs->hasWarningThatContains('Something odd'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }

    public function testInDebugModeNoticesAndDeprecationsKeepTheirLevel(): void
    {
        $this->install(verbose: true);

        trigger_error('A notice', E_USER_NOTICE);
        trigger_error('Old call', E_USER_DEPRECATED);

        $this->assertTrue($this->logs->hasNoticeThatContains('A notice'));
        $this->assertTrue($this->logs->hasInfoThatContains('Old call'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }

    public function testInProductionWarningsAndNoticesAreLogged(): void
    {
        $this->install(verbose: false);

        trigger_error('Something odd', E_USER_WARNING);
        trigger_error('A notice', E_USER_NOTICE);

        $this->assertTrue($this->logs->hasWarningThatContains('Something odd'));
        $this->assertTrue($this->logs->hasNoticeThatContains('A notice'));
        $this->assertFalse($this->logs->hasErrorRecords());
    }

    public function testInProductionADeprecationIsNotLogged(): void
    {
        $this->install(verbose: false);

        trigger_error('Old call', E_USER_DEPRECATED);

        $this->assertSame([], $this->logs->getRecords());
    }

    /** Deprecations production does not log must not use up the warnings' allowance. */
    public function testDeprecationsInProductionLeaveRoomForAWarning(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < PhpErrorHandler::MAX_PER_REQUEST + 5; $i++) {
            $handler(E_DEPRECATED, "Deprecated $i", __FILE__, $i + 1);
        }
        $handler(E_WARNING, 'The real warning', __FILE__, 1000);

        $this->assertTrue($this->logs->hasWarningThatContains('The real warning'));
        $this->assertCount(1, $this->logs->getRecords());
    }

    /** The trace starts at the caller, so the failing statement's place is given apart. */
    public function testTheLogNamesTheFileAndLineOfTheWarning(): void
    {
        $handler = new PhpErrorHandler(false);
        $handler(E_WARNING, 'Undefined variable', '/app/some-page.php', 42);

        $context = $this->logs->getRecords()[0]->context;
        $this->assertSame('/app/some-page.php', $context['file']);
        $this->assertSame(42, $context['line']);
    }

    public function testAWarningInALoopIsLoggedOnce(): void
    {
        $this->install(verbose: false);

        for ($i = 0; $i < 50; $i++) {
            trigger_error('Undefined key', E_USER_WARNING);
        }

        $this->assertCount(1, $this->logs->getRecords());
    }

    /** A place is its severity, file and line: the same line elsewhere is a new place. */
    public function testTheSameLineInAnotherFileOrAtAnotherSeverityIsLoggedToo(): void
    {
        $handler = new PhpErrorHandler(false);
        $handler(E_WARNING, 'In one file', '/app/a.php', 10);
        $handler(E_WARNING, 'In another file', '/app/b.php', 10);
        $handler(E_NOTICE, 'A notice there', '/app/a.php', 10);
        $handler(E_WARNING, 'In one file again', '/app/a.php', 10);

        $this->assertCount(3, $this->logs->getRecords());
        $this->assertTrue($this->logs->hasWarningThatContains('In another file'));
        $this->assertTrue($this->logs->hasNoticeThatContains('A notice there'));
    }

    public function testARequestLogsAtMostTheCapThenSaysSo(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < PhpErrorHandler::MAX_PER_REQUEST + 10; $i++) {
            $handler(E_USER_WARNING, "Warning $i", __FILE__, $i + 1);
        }

        $records = $this->logs->getRecords();
        $this->assertCount(PhpErrorHandler::MAX_PER_REQUEST + 1, $records);
        $this->assertStringContainsString('were not logged', end($records)->message);
    }

    /** Argument values can hold passwords and patient data, so the trace has none. */
    public function testTheTraceNamesPlacesButNoArgumentValues(): void
    {
        $this->install(verbose: false);

        $secret = 'patient-name-' . bin2hex(random_bytes(4));
        (static function (string $value): void {
            trigger_error('Odd value', E_USER_WARNING);
        })($secret);

        $record = $this->logs->getRecords()[0];
        $trace = $record->context['trace'];
        $this->assertNotEmpty($trace);
        $this->assertStringContainsString(__FILE__, $trace[0]);
        $this->assertStringNotContainsString($secret, json_encode($record->context));
    }

    public function testAUserErrorIsStillAnError(): void
    {
        $this->install(verbose: true);

        (new PhpErrorHandler(true))(E_USER_ERROR, 'Broken', __FILE__, __LINE__);

        $this->assertTrue($this->logs->hasErrorThatContains('Broken'));
    }

    /** PHP does not log what the handler has handled, so a dropped error leaves no trace. */
    public function testEveryErrorIsLoggedAfterTheCapIsReached(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < PhpErrorHandler::MAX_PER_REQUEST; $i++) {
            $handler(E_USER_WARNING, "Warning $i", __FILE__, $i + 1);
        }

        $this->assertTrue($handler(E_RECOVERABLE_ERROR, 'Recoverable', __FILE__, 1));
        $this->assertTrue($handler(E_USER_ERROR, 'Raised by code', __FILE__, 1));
        $this->assertTrue($handler(E_USER_ERROR, 'Another at that line', __FILE__, 1));

        $this->assertSame(['Recoverable', 'Raised by code', 'Another at that line'], $this->errorMessages());
    }

    /** The code carries on after these, so a loop would write one entry per pass. */
    public function testTheSameErrorInALoopIsLoggedOnce(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < 50; $i++) {
            $handler(E_RECOVERABLE_ERROR, 'Recoverable', __FILE__, 1);
            $handler(E_USER_ERROR, 'Raised by code', __FILE__, 1);
        }

        $this->assertSame(['Recoverable', 'Raised by code'], $this->errorMessages());
    }

    /** A message that names a row is new on each pass, so the place has a limit too. */
    public function testAChangingErrorInALoopIsLimitedAndHidesNoOtherError(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < PhpErrorHandler::MAX_ERRORS_PER_PLACE + 30; $i++) {
            $handler(E_USER_ERROR, "Bad row $i", __FILE__, 1);
        }
        $this->assertCount(PhpErrorHandler::MAX_ERRORS_PER_PLACE, $this->errorMessages());

        $notes = array_filter(
            $this->logs->getRecords(),
            static fn($r): bool => str_contains($r->message, 'were not logged')
        );
        $this->assertCount(1, $notes);
        $this->assertSame(1, end($notes)->context['line']);

        $handler(E_USER_ERROR, 'Elsewhere', __FILE__, 2);
        $this->assertContains('Elsewhere', $this->errorMessages());
    }

    public function testTheSameErrorInAnotherFileOrOfAnotherKindIsLoggedToo(): void
    {
        $handler = new PhpErrorHandler(false);
        $handler(E_USER_ERROR, 'Broken', '/app/one.php', 1);
        $handler(E_USER_ERROR, 'Broken', '/app/two.php', 1);
        $handler(E_RECOVERABLE_ERROR, 'Broken', '/app/one.php', 1);

        $this->assertSame(['Broken', 'Broken', 'Broken'], $this->errorMessages());
    }

    public function testErrorsLeaveRoomForAWarning(): void
    {
        $handler = new PhpErrorHandler(false);
        for ($i = 0; $i < PhpErrorHandler::MAX_PER_REQUEST + 5; $i++) {
            $handler(E_USER_ERROR, "Error $i", __FILE__, $i + 1);
        }
        $handler(E_USER_WARNING, 'A warning after them', __FILE__, 1);

        $this->assertCount(PhpErrorHandler::MAX_PER_REQUEST + 5, $this->errorMessages());
        $this->assertTrue($this->logs->hasWarningThatContains('A warning after them'));
    }

    /** @return list<string> */
    private function errorMessages(): array
    {
        return array_column(array_filter(
            $this->logs->getRecords(),
            static fn($r): bool => $r->level->getName() === 'ERROR'
        ), 'message');
    }

    public function testAFatalLevelIsLoggedAndThrownInEitherMode(): void
    {
        foreach ([true, false] as $verbose) {
            try {
                (new PhpErrorHandler($verbose))(E_ERROR, 'Fatal thing', __FILE__, __LINE__);
                $this->fail('A fatal level must throw');
            } catch (ErrorException $e) {
                $this->assertSame(E_ERROR, $e->getSeverity());
            }
        }
        $this->assertCount(2, array_filter(
            $this->logs->getRecords(),
            static fn($r): bool => $r->message === 'Fatal thing'
        ));
    }
}
