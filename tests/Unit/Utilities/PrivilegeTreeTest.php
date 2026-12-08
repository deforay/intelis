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

    public function testGuidesSayWhichLinesCarryOnBelowARow(): void
    {
        $order = PrivilegeTree::order(self::rows(['View', 'View VL Manifests', 'Add VL Manifests', 'Export']));
        $guides = array_combine(array_column($order, 'display_name'), array_column($order, 'guides'));
        // View is the only top row; View VL Manifests has Export after it.
        self::assertSame([false, true], $guides['Add VL Manifests']);
        self::assertSame([false], $guides['Export']);
        self::assertSame([], $guides['View']);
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

    public function testPluralsAndPlainNamesFindTheirParent(): void
    {
        self::assertSame([
            '0 View Batches',
            '1 Add Batch',
            '1 Edit Batch (last)',
            '0 Covid-19 QC Data',
            '1 Add Covid-19 QC Data (last)',
            '0 Manage Comorbidities (last)',
            '1 Add Comorbidity (last)',
        ], self::shape([
            'View Batches', 'Add Batch', 'Edit Batch', 'Covid-19 QC Data', 'Add Covid-19 QC Data',
            'Manage Comorbidities', 'Add Comorbidity',
        ]));
    }

    public function testStoredParentsDecideTheTree(): void
    {
        $rows = self::rows(['Access', 'Add', 'Edit']);
        // Edit under Add; Add's parent is in another resource, so Add shows at the top.
        $order = PrivilegeTree::order($rows, [3 => 2, 2 => 99]);
        self::assertSame(
            ['0:Access', '0:Add', '1:Edit'],
            array_map(fn($r) => $r['depth'] . ':' . $r['display_name'], $order)
        );
    }

    public function testRowsInALoopStillShow(): void
    {
        $order = PrivilegeTree::order(self::rows(['A', 'B']), [1 => 2, 2 => 1]);
        self::assertSame(['A', 'B'], array_column($order, 'display_name'));
    }

    public function testATickedPrivilegeBringsEveryParentUpTheChain(): void
    {
        $sent = PrivilegeTree::grantParents(
            ['30' => 'allow', '20' => 'deny', '10' => 'deny', '40' => 'deny'],
            [30 => 20, 20 => 10, 40 => 10]
        );
        self::assertSame(['30' => 'allow', '20' => 'allow', '10' => 'allow', '40' => 'deny'], $sent);
    }

    public function testGrantingParentsStopsAtALoop(): void
    {
        self::assertSame([1 => 'allow', 2 => 'allow'], PrivilegeTree::grantParents([1 => 'allow'], [1 => 2, 2 => 1]));
    }

    public function testEveryRowIsKept(): void
    {
        $names = ['View', 'Manage X', 'View X', 'Add X', 'Edit Y', 'Access'];
        self::assertCount(count($names), PrivilegeTree::order(self::rows($names)));
    }
}
