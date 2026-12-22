<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\RenamedPages;

/**
 * Admin > Test Settings: each test's lists, as the menu on the left of that
 * page and of every page it leads to.
 *
 * Built from the menu already read for this user, so it holds only the tests
 * that are switched on and the pages the user may open.
 */
final readonly class TestSettingsMenu
{
    public const string PAGE = '/admin/test-settings.php';

    /** @param list<array{code: string, text: string, icon: string, items: list<array{text: string, link: string}>}> $tests */
    private function __construct(public array $tests)
    {
    }

    /** @param array<array<string, mixed>> $menu rows as AppMenuService::getMenu() returns them */
    public static function fromMenu(array $menu): ?self
    {
        foreach ($menu as $row) {
            if (($row['link'] ?? '') === self::PAGE && !empty($row['hub_children'])) {
                return self::fromHub($row);
            }
            $found = self::fromMenu($row['children'] ?? []);
            if ($found !== null) {
                return $found;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $hub */
    public static function fromHub(array $hub): self
    {
        $tests = [];
        foreach ($hub['hub_children'] ?? [] as $group) {
            $items = [];
            foreach ($group['children'] ?? [] as $row) {
                $link = (string) ($row['link'] ?? '');
                if ($link !== '' && !str_starts_with($link, '#')) {
                    $items[] = ['text' => (string) $row['display_text'], 'link' => RenamedPages::currentLink($link)];
                }
            }
            if ($items === []) {
                continue;
            }
            // The code is the same on every installation. The row's id is not.
            $code = (string) ($group['sub_module'] ?? '') ?: 'test-' . (int) $group['id'];
            $tests[] = [
                'code' => $code === 'generic-tests' ? 'custom-tests' : $code,
                'text' => (string) $group['display_text'],
                'icon' => (string) ($group['icon'] ?? '') ?: 'fa-solid fa-vial',
                'items' => $items,
            ];
        }
        return new self($tests);
    }

    /**
     * Where a page belongs: the test's code, and the link of the list it shows
     * or edits. Null when the page is not one of these.
     *
     * Pages are recognised by folder and name. The menu table also lists add
     * and edit pages, but many of those names are out of date.
     *
     * @return ?array{test: ?string, link: ?string}
     */
    public function locate(string $path, string $testType = ''): ?array
    {
        if ($path === self::PAGE) {
            return ['test' => null, 'link' => null];
        }
        $inFolder = [];
        foreach ($this->tests as $test) {
            foreach ($test['items'] as $item) {
                [$itemPath, $query] = explode('?', $item['link'], 2) + [1 => ''];
                if (dirname($itemPath) !== dirname($path)) {
                    continue;
                }
                // One page for several tests, such as the corrective actions.
                if ($query !== '') {
                    parse_str($query, $wanted);
                    if (($wanted['testType'] ?? '') !== $testType) {
                        continue;
                    }
                }
                if (self::listName($itemPath) === self::listName($path)) {
                    return ['test' => $test['code'], 'link' => $item['link']];
                }
                if ($query === '') {
                    $inFolder[$test['code']] = true;
                }
            }
        }
        // Another page in a folder that only one test uses, such as an import.
        return count($inFolder) === 1 ? ['test' => array_key_first($inFolder), 'link' => null] : null;
    }

    /** add-vl-sample-type.php and vl-sample-types.php both work on one list. */
    private static function listName(string $path): string
    {
        $name = preg_replace('/(^|-)(add|edit|clone)-/', '$1', basename($path, '.php'));
        return rtrim((string) $name, 's');
    }

    /** What a list is for, in a few words. Empty for a list not known here. */
    public static function help(string $list): string
    {
        return match ($list) {
            'Sample Types' => _translate("The kinds of sample the lab accepts"),
            'Test Reasons' => _translate("Why the test is requested"),
            'Results' => _translate("The results staff can choose"),
            'Rejection Reasons' => _translate("Why a sample cannot be accepted"),
            'Test Failure Reasons' => _translate("Why a test gave no result"),
            'Recommended Corrective Actions' => _translate("What the clinic is advised to do next"),
            'ART Regimen' => _translate("The treatments a patient can be on"),
            'Comorbidities' => _translate("Other conditions a patient can have"),
            'Symptoms' => _translate("The symptoms a patient can have"),
            'Risk Factors' => _translate("What can raise a patient's risk"),
            'QC Test Kits' => _translate("The test kits used for quality control"),
            'Test Type Configuration' => _translate("Your own tests: their forms, results and settings"),
            'Test Result Units' => _translate("The units a result can have"),
            'Test Methods' => _translate("The ways a test can be done"),
            'Test Categories' => _translate("Groups to sort your own tests into"),
            default => '',
        };
    }

    public static function icon(string $list): string
    {
        return 'fa-solid ' . match ($list) {
            'Sample Types' => 'fa-droplet',
            'Test Reasons' => 'fa-circle-question',
            'Results' => 'fa-square-poll-vertical',
            'Rejection Reasons' => 'fa-ban',
            'Test Failure Reasons' => 'fa-triangle-exclamation',
            'Recommended Corrective Actions' => 'fa-screwdriver-wrench',
            'ART Regimen' => 'fa-pills',
            'Comorbidities' => 'fa-notes-medical',
            'Symptoms' => 'fa-head-side-cough',
            'Risk Factors' => 'fa-chart-line',
            'QC Test Kits' => 'fa-vials',
            'Test Type Configuration' => 'fa-gears',
            'Test Result Units' => 'fa-ruler',
            'Test Methods' => 'fa-microscope',
            'Test Categories' => 'fa-layer-group',
            default => 'fa-list',
        };
    }
}
