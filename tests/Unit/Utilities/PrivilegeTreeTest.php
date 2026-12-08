<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\PrivilegeTree;
use PHPUnit\Framework\TestCase;

final class PrivilegeTreeTest extends TestCase
{
    /** @param list<string> $names @return list<array<string, mixed>> */
    private static function rows(array $names): array
    {
        $rows = [];
        foreach ($names as $i => $name) {
            $rows[] = ['privilege_id' => $i + 1, 'display_name' => $name];
        }
        return $rows;
    }

    /** @return list<string> "depth name" per row, in tree order */
    private static function shape(array $names): array
    {
        return array_map(
            fn($r) => $r['depth'] . ' ' . $r['display_name'] . ($r['is_last'] ? ' (last)' : ''),
            PrivilegeTree::order(self::rows($names))
        );
    }

    public function testTheListPageIsTheRootEvenWhenItComesLast(): void
    {
        self::assertSame(
            ['0 Access (last)', '1 Add', '1 Edit (last)'],
            self::shape(['Add', 'Edit', 'Access'])
        );
    }

    public function testAddAndEditSitUnderTheirViewOrManagePage(): void
    {
        self::assertSame([
            '0 View (last)',
            '1 Add',
            '1 View VL Manifests',
            '2 Add VL Manifests',
            '2 Move VL Manifests (last)',
            '1 Export VL Requests (last)',
        ], self::shape([
            'View', 'Add', 'View VL Manifests', 'Add VL Manifests', 'Export VL Requests', 'Move VL Manifests',
        ]));
    }

    public function testAFinalSIsIgnoredWhenMatchingAGroup(): void
    {
        self::assertSame([
            '0 Manage Sample Rejection Reasons',
            '1 Add Sample Rejection Reason (last)',
            '0 Add Lab Storage (last)',
        ], self::shape(['Manage Sample Rejection Reasons', 'Add Sample Rejection Reason', 'Add Lab Storage']));
    }

    public function testAResourceWithoutAListPageStaysFlat(): void
    {
        self::assertSame(
            ['0 Dashboard', '0 Controls Report', '0 Export VL Data (last)'],
            self::shape(['Dashboard', 'Controls Report', 'Export VL Data'])
        );
    }

    public function testEveryRowIsKept(): void
    {
        $names = ['View', 'Manage X', 'View X', 'Add X', 'Edit Y', 'Access'];
        self::assertCount(count($names), PrivilegeTree::order(self::rows($names)));
    }
}
