<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools\Isolation;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** A base class whose tests, and its subclasses' tests, each run in a process of their own. */
#[RunTestsInSeparateProcesses]
abstract class WholeBase
{
}
