<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools\Isolation;

/** Isolated through its grandparent, WholeBase. */
final class Heir extends Middle
{
    public function testOwn(): void
    {
    }
}
