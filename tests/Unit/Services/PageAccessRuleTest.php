<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\PageAccessRule;
use PHPUnit\Framework\TestCase;

/**
 * The stricter ACL rule decides who may call a page from server-side facts:
 * the user's privileges, the pages that have a privilege, and which files
 * name the page. It never reads a request header.
 */
final class PageAccessRuleTest extends TestCase
{
    private const LIST_PAGE = '/vl/results/vl-results.php';
    private const ADMIN_PAGE = '/global-config/edit-global-config.php';

    private static function rule(): PageAccessRule
    {
        return new PageAccessRule(
            [
                // A helper the list page calls
                '/vl/results/get-results.php' => [self::LIST_PAGE],
                // A helper only a partial calls; the partial is included by the list page
                '/vl/results/save-note.php' => ['/vl/results/_note-modal.php'],
                '/vl/results/_note-modal.php' => [self::LIST_PAGE],
                // A helper only the admin page calls
                '/global-config/global-config-helper.php' => [self::ADMIN_PAGE],
                // Two helpers that name each other, and nothing else
                '/loop/a.php' => ['/loop/b.php'],
                '/loop/b.php' => ['/loop/a.php'],
            ],
            [self::LIST_PAGE => true, self::ADMIN_PAGE => true, '/vl/results/approve.php' => true]
        );
    }

    /** @return array<string, string> a lab technician's session privilege map */
    private static function technician(): array
    {
        return [
            self::LIST_PAGE => 'vl',
            'vl-results.php' => 'vl',
            '/dashboard/index.php?type=vl' => 'common',
        ];
    }

    public function testTheUsersOwnPageIsAllowed(): void
    {
        self::assertSame(PageAccessRule::OWN, self::rule()->verdict(self::LIST_PAGE . '?id=4', self::technician(), 2));
    }

    public function testAPrivilegeWithAQueryStringCoversThePage(): void
    {
        self::assertSame(PageAccessRule::OWN, self::rule()->verdict('/dashboard/index.php', self::technician(), 2));
    }

    public function testAHelperOfAPageTheUserHoldsIsAllowed(): void
    {
        self::assertSame(
            PageAccessRule::CALLER,
            self::rule()->verdict('/vl/results/get-results.php', self::technician(), 2)
        );
    }

    public function testAHelperReachedThroughAPartialIsAllowed(): void
    {
        self::assertSame(
            PageAccessRule::CALLER,
            self::rule()->verdict('/vl/results/save-note.php', self::technician(), 2)
        );
    }

    public function testAHelperOfAPageTheUserLacksIsRefused(): void
    {
        self::assertSame(
            PageAccessRule::DENY,
            self::rule()->verdict('/global-config/global-config-helper.php', self::technician(), 2)
        );
    }

    public function testAPageWithItsOwnPrivilegeIsRefusedWithoutIt(): void
    {
        // Same folder as a page the user holds, but the page has a privilege
        self::assertSame(PageAccessRule::DENY, self::rule()->verdict('/vl/results/approve.php', self::technician(), 2));
    }

    public function testABareFileNameInTheMapGrantsNothing(): void
    {
        $privileges = ['edit-global-config.php' => 'admin'];

        self::assertSame(
            PageAccessRule::DENY,
            self::rule()->verdict('/global-config/global-config-helper.php', $privileges, 2)
        );
    }

    public function testAHelperNoFileNamesFallsBackToItsFolder(): void
    {
        self::assertSame(
            PageAccessRule::FOLDER,
            self::rule()->verdict('/vl/results/unlinked-helper.php', self::technician(), 2)
        );
    }

    public function testAHelperInAnotherFolderWithNoCallerIsRefused(): void
    {
        self::assertSame(
            PageAccessRule::DENY,
            self::rule()->verdict('/eid/results/unlinked-helper.php', self::technician(), 2)
        );
    }

    public function testAnOpenPageIsAllowedForAnySignedInUser(): void
    {
        self::assertSame(PageAccessRule::OPEN, self::rule()->verdict('/error/404.php', [], 2));
    }

    public function testCallersThatNameEachOtherEndInARefusal(): void
    {
        self::assertSame(PageAccessRule::DENY, self::rule()->verdict('/loop/a.php', self::technician(), 2));
    }

    public function testRoleOneIsAllowedEverything(): void
    {
        self::assertSame(PageAccessRule::OWN, self::rule()->verdict('/global-config/global-config-helper.php', [], 1));
    }
}
