<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools\Isolation;

/** Inherits one isolated test and one that runs in the shared process. */
final class MethodChild extends MethodBase
{
    public function testOwn(): void
    {
    }
}
