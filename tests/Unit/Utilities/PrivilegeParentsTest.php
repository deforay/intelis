<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\PrivilegeParents;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The parent of each privilege comes from the name rules, then from the
 * exceptions in sys/privileges/parents.json. These tests pin how the
 * exceptions apply, and what makes the dev UI refuse to save them.
 */
final class PrivilegeParentsTest extends TestCase
{
    /** Two resources. "Results" has no list page the rules can find. */
    private static function rows(): array
    {
        $rows = [];
        foreach (
            [
                [1, 'req', '/req/list.php', 'View'],
                [2, 'req', '/req/add.php', 'Add'],
                [3, 'req', '/req/approve.php', 'Approve'],
                [4, 'res', '/res/results.php', 'Results'],
                [5, 'res', '/res/add-result.php', 'Add Result'],
            ] as [$id, $resource, $page, $name]
        ) {
            $rows[] = [
                'privilege_id' => $id,
                'resource_id' => $resource,
                'privilege_name' => $page,
                'display_name' => $name,
            ];
        }
        return $rows;
    }

    private static function hand(?string $parent): array
    {
        return ['parent' => $parent, 'why' => 'because'];
    }

    public function testTheRulesGiveParentsWithinEachResource(): void
    {
        self::assertSame([1 => null, 2 => 1, 3 => 1, 4 => null, 5 => 4], PrivilegeParents::ruleParents(self::rows()));
    }

    public function testAnExceptionReplacesTheRuleForItsPrivilege(): void
    {
        $parents = PrivilegeParents::resolve(self::rows(), [
            '/req/approve.php' => self::hand(null),
            '/req/add.php' => self::hand('/req/approve.php'),
        ]);
        self::assertSame([1 => null, 2 => 3, 3 => null, 4 => null, 5 => 4], $parents);
    }

    public function testAParentFromAnotherResourceIsNotUsedAndIsReported(): void
    {
        $exceptions = ['/res/add-result.php' => self::hand('/req/list.php')];
        self::assertSame(4, PrivilegeParents::resolve(self::rows(), $exceptions)[5]);
        self::assertSame(
            ['/req/list.php is not in the same resource as /res/add-result.php (res).'],
            PrivilegeParents::problems(self::rows(), $exceptions)
        );
    }

    public function testProblemsNameUnknownPagesAndSelfParents(): void
    {
        self::assertSame(
            ['No privilege is named /gone.php.', '/req/add.php cannot be its own parent.'],
            PrivilegeParents::problems(self::rows(), [
                '/gone.php' => self::hand(null),
                '/req/add.php' => self::hand('/req/add.php'),
            ])
        );
    }

    public function testALoopIsReportedOnce(): void
    {
        $problems = PrivilegeParents::problems(self::rows(), ['/req/list.php' => self::hand('/req/add.php')]);
        self::assertSame(["These privileges are each other's parents: /req/list.php > /req/add.php."], $problems);
    }

    public function testTheLoopCheckLooksAtTheFinishedTreeNotTheOrderOfTheFile(): void
    {
        // View under Add looks like a loop until Add's own exception takes Add off View.
        $exceptions = ['/req/list.php' => self::hand('/req/add.php'), '/req/add.php' => self::hand(null)];
        self::assertSame([], PrivilegeParents::problems(self::rows(), $exceptions));
        self::assertSame(2, PrivilegeParents::resolve(self::rows(), $exceptions)[1]);
        self::assertNull(PrivilegeParents::resolve(self::rows(), $exceptions)[2]);
    }

    public function testBreakingOneLoopDoesNotLeaveAnother(): void
    {
        // Add and Approve under each other; undoing that puts Add back under View, which sits under Add.
        $parents = PrivilegeParents::resolve(self::rows(), [
            '/req/add.php' => self::hand('/req/approve.php'),
            '/req/approve.php' => self::hand('/req/add.php'),
            '/req/list.php' => self::hand('/req/add.php'),
        ]);
        self::assertSame([1 => null, 2 => 1, 3 => 1, 4 => null, 5 => 4], $parents);
    }

    public function testAnExceptionThatWouldMakeALoopIsNotUsed(): void
    {
        // Saving it would make View grant Add and Add grant View. View keeps the rule's answer: no parent.
        $parents = PrivilegeParents::resolve(self::rows(), ['/req/list.php' => self::hand('/req/add.php')]);
        self::assertSame([1 => null, 2 => 1, 3 => 1, 4 => null, 5 => 4], $parents);
    }

    public function testUsableExceptionsHaveNoProblems(): void
    {
        self::assertSame([], PrivilegeParents::problems(self::rows(), [
            '/req/approve.php' => self::hand(null),
            '/res/add-result.php' => self::hand(null),
        ]));
    }

    public function testTheFileIsSortedSoAChangeIsASmallDiff(): void
    {
        $text = PrivilegeParents::encode(['/b.php' => self::hand(null), '/a.php' => self::hand('/x.php')]);
        self::assertSame(['/a.php', '/b.php'], array_keys(json_decode($text, true)));
        self::assertStringEndsWith("}\n", $text);
        self::assertSame("{}\n", PrivilegeParents::encode([]));
    }

    public function testNormalizeAcceptsOnlyParentAndWhy(): void
    {
        self::assertSame(
            ['/a.php' => ['parent' => null, 'why' => 'trimmed']],
            PrivilegeParents::normalize(['/a.php' => ['parent' => null, 'why' => '  trimmed ']])
        );
        foreach (
            [
                ['/a.php' => '/b.php'],
                ['/a.php' => ['parent' => 5]],
                ['/a.php' => ['parent' => '']],
                ['/a.php' => ['parent' => null, 'path' => '../../x']],
                ['' => ['parent' => null]],
            ] as $bad
        ) {
            try {
                PrivilegeParents::normalize($bad);
                self::fail('Accepted ' . json_encode($bad));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testLoadReadsTheFileAndAMissingFileMeansNoExceptions(): void
    {
        $file = sys_get_temp_dir() . '/parents-' . bin2hex(random_bytes(4)) . '.json';
        self::assertSame([], PrivilegeParents::load($file));
        file_put_contents($file, PrivilegeParents::encode(['/a.php' => self::hand(null)]));
        self::assertSame(['/a.php' => self::hand(null)], PrivilegeParents::load($file));
        file_put_contents($file, 'not json');
        try {
            $this->expectException(InvalidArgumentException::class);
            PrivilegeParents::load($file);
        } finally {
            unlink($file);
        }
    }
}
