<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\SystemService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Warnings reach PhpErrorHandler, and so the application log, only while
 * error_reporting() includes them. Debug mode decides only whether they are shown.
 */
final class SystemServiceDebugTest extends TestCase
{
    private int $reporting;
    private string $display;

    protected function setUp(): void
    {
        $this->reporting = error_reporting();
        $this->display = (string) ini_get('display_errors');
    }

    protected function tearDown(): void
    {
        error_reporting($this->reporting);
        ini_set('display_errors', $this->display);
    }

    public function testEveryLevelIsReportedInEitherMode(): void
    {
        // debug() touches no dependency, so no constructor is needed.
        $system = (new ReflectionClass(SystemService::class))->newInstanceWithoutConstructor();

        $system->debug(false);
        $this->assertSame(E_ALL, error_reporting());
        $this->assertSame('0', ini_get('display_errors'));

        $system->debug(true);
        $this->assertSame(E_ALL, error_reporting());
        $this->assertSame('1', ini_get('display_errors'));
    }
}
