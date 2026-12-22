<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\TestSettingsMenu;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test Settings and every page it leads to show the tests' lists in place of
 * the main menu. A page not recognised here drops the user back into the main
 * menu half way through a change.
 */
final class TestSettingsMenuTest extends TestCase
{
    /** @return array<string, list<string>> sub_module => links, as in s_app_menu */
    private static function links(): array
    {
        $generic = '/generic-tests/configuration';
        $actions = '/common/reference/recommended-corrective-actions.php?testType=';
        return [
            'vl' => [
                '/vl/reference/vl-sample-type.php', '/vl/reference/vl-test-reasons.php',
                '/vl/reference/vl-results.php', '/vl/reference/vl-sample-rejection-reasons.php',
                '/vl/reference/vl-test-failure-reasons.php', $actions . 'vl',
                '/vl/reference/vl-art-code-details.php',
            ],
            'eid' => ['/eid/reference/eid-sample-type.php', '/eid/reference/eid-results.php', $actions . 'eid'],
            'covid19' => [
                '/covid-19/reference/covid19-sample-type.php',
                '/covid-19/reference/covid19-sample-rejection-reasons.php',
            ],
            'generic-tests' => [
                "$generic/test-type.php", "$generic/sample-types/generic-sample-type.php",
                "$generic/sample-rejection-reasons/generic-sample-rejection-reasons.php",
            ],
        ];
    }

    private static function menu(): ?TestSettingsMenu
    {
        $groups = [];
        foreach (self::links() as $module => $links) {
            $groups[] = [
                'id' => count($groups) + 10, 'sub_module' => $module, 'display_text' => $module, 'icon' => null,
                'children' => array_map(static fn(string $l): array => ['display_text' => $l, 'link' => $l], $links),
            ];
        }
        return TestSettingsMenu::fromMenu([
            ['link' => '/dashboard/index.php'],
            ['link' => '', 'children' => [['link' => TestSettingsMenu::PAGE, 'hub_children' => $groups]]],
        ]);
    }

    /** @return iterable<string, array{string, string, string, ?string}> */
    public static function pages(): iterable
    {
        $generic = '/generic-tests/configuration';
        $actions = '/common/reference/recommended-corrective-actions.php?testType=';
        $cases = [
            ['/vl/reference/vl-sample-type.php', '', 'vl', '/vl/reference/vl-sample-type.php'],
            ['/vl/reference/add-vl-sample-type.php', '', 'vl', '/vl/reference/vl-sample-type.php'],
            ['/vl/reference/add-vl-test-failure-reason.php', '', 'vl', '/vl/reference/vl-test-failure-reasons.php'],
            ['/covid-19/reference/add-covid19-sample-rejection-reason.php', '', 'covid19',
                '/covid-19/reference/covid19-sample-rejection-reasons.php'],
            ["$generic/sample-rejection-reasons/generic-add-sample-rejection-reasons.php", '', 'custom-tests',
                "$generic/sample-rejection-reasons/generic-sample-rejection-reasons.php"],
            ["$generic/sample-types/generic-add-sample-type.php", '', 'custom-tests',
                "$generic/sample-types/generic-sample-type.php"],
            ["$generic/edit-test-type.php", '', 'custom-tests', "$generic/test-type.php"],
            ["$generic/import-test-type.php", '', 'custom-tests', null],
            ['/common/reference/recommended-corrective-actions.php', 'eid', 'eid', $actions . 'eid'],
            ['/common/reference/add-recommended-corrective-action.php', 'vl', 'vl', $actions . 'vl'],
        ];
        foreach ($cases as $case) {
            yield $case[0] . ' ' . $case[1] => $case;
        }
    }

    #[DataProvider('pages')]
    public function testAListAndThePagesThatChangeItBelongToTheirTest(
        string $path,
        string $testType,
        string $test,
        ?string $link
    ): void {
        self::assertFileExists(dirname(__DIR__, 3) . "/app$path");
        self::assertSame(['test' => $test, 'link' => $link], self::menu()?->locate($path, $testType));
    }

    public function testOtherPagesKeepTheMainMenu(): void
    {
        $menu = self::menu();
        self::assertNotNull($menu);
        self::assertNull($menu->locate('/dashboard/index.php'));
        self::assertNull($menu->locate('/vl/requests/vl-requests.php'));
        // The reference lists that every test shares are a menu of their own.
        self::assertNull($menu->locate('/common/reference/funding-sources.php'));
        self::assertNull($menu->locate('/common/reference/recommended-corrective-actions.php', 'tb'));
    }

    public function testTheTestSettingsPageItselfHasNoListOpen(): void
    {
        self::assertSame(['test' => null, 'link' => null], self::menu()?->locate(TestSettingsMenu::PAGE));
    }

    /** The code is in the address, so it is one people know and never a row's id. */
    public function testEachTestIsNamedByItsCode(): void
    {
        self::assertSame(['vl', 'eid', 'covid19', 'custom-tests'], array_column(self::menu()->tests ?? [], 'code'));
    }

    public function testAUserWithNoneOfThePagesHasNoSuchMenu(): void
    {
        self::assertNull(TestSettingsMenu::fromMenu([['link' => '/dashboard/index.php']]));
    }
}
