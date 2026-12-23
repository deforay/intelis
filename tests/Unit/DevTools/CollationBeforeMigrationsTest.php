<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MySQL refuses to compare text columns of different collations, so a migration that
 * joins two tables fails on a server where they differ. A failed migration stops the
 * upgrade, so a repair that comes only after the migrations never runs there.
 */
final class CollationBeforeMigrationsTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function chains(): array
    {
        return ['install' => ['post-install'], 'upgrade' => ['post-update']];
    }

    #[DataProvider('chains')]
    public function testTheCollationIsRepairedBeforeTheMigrationsRun(string $chain): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true);
        $steps = $composer['scripts'][$chain];
        $migrate = array_search('@migrate', $steps, true);
        self::assertIsInt($migrate);

        $before = array_values(preg_grep('/db-tools collation --all/', array_slice($steps, 0, $migrate)));
        self::assertCount(1, $before);
        // A table that cannot be converted must not keep the lab from its migrations.
        self::assertStringEndsWith('|| true', $before[0]);
        // The run after the migrations reports what is still wrong.
        self::assertContains('@db:collation', array_slice($steps, $migrate));
    }
}
