<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools\Isolation;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** A base class with one test marked to run in a process of its own. */
abstract class MethodBase
{
    #[RunInSeparateProcess]
    public function testInherited(): void
    {
    }

    public function testPlain(): void
    {
    }
}
