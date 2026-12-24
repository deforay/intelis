<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\TbTestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tests requested on a TB form. The request pages save tbTestsRequested[] as JSON.
 *
 * One add form posted another name, so its tests were never saved. Two edit forms showed
 * saved tests as not selected, so the next save removed them.
 */
final class TbTestsRequestedFieldTest extends TestCase
{
    private const FORMS = ROOT_PATH . '/app/tb/';

    /** @return iterable<string, array{string}> */
    public static function requestForms(): iterable
    {
        yield from self::forms('requests/forms/{add,edit}-*.php');
    }

    /** @return iterable<string, array{string}> */
    public static function filledForms(): iterable
    {
        yield from self::forms('{requests/forms/edit,results/forms/update}-*.php');
    }

    /** @return iterable<string, array{string}> */
    private static function forms(string $pattern): iterable
    {
        foreach (glob(self::FORMS . $pattern, GLOB_BRACE) ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    private static function field(string $file): string
    {
        $code = (string) file_get_contents($file);
        $isThere = preg_match('/name="(?:tbTestsRequested|testTypeRequested)\[\]/', $code, $name, PREG_OFFSET_CAPTURE);
        self::assertSame(1, $isThere, basename($file) . ' has the field of the requested tests.');
        $at = $name[0][1];
        $start = (int) strrpos(substr($code, 0, $at), '<select');
        return substr($code, $start, (int) strpos($code, '</select>', $at) - $start);
    }

    #[DataProvider('requestForms')]
    public function testARequestFormPostsTheNameThatTheSaveReads(string $file): void
    {
        self::assertStringContainsString('name="tbTestsRequested[]"', self::field($file));
    }

    #[DataProvider('filledForms')]
    public function testEverySavedTestShowsAsSelected(string $file): void
    {
        $field = self::field($file);
        $choices = self::choices(self::addFormOf($file));
        self::assertNotEmpty($choices);
        self::assertSame($choices, self::choices($file), 'The form offers what the add form offers.');

        foreach ([$choices, ...array_chunk($choices, 1), []] as $saved) {
            $json = $saved === [] ? null : json_encode($saved, JSON_THROW_ON_ERROR);
            self::assertSame($saved, self::selected($file, $field, $json));
            // How older versions stored them.
            self::assertSame($saved, self::selected($file, $field, implode(',', $saved)));
        }
    }

    private static function addFormOf(string $file): string
    {
        return self::FORMS . 'requests/forms/' . preg_replace('/^(edit|update)-/', 'add-', basename($file));
    }

    /** @return list<string> */
    private static function choices(string $file): array
    {
        preg_match_all('/<option value="([^"<]+)"/', self::field($file), $options);
        return $options[1];
    }

    /**
     * Runs the line of the form that reads the saved tests, then draws the field.
     *
     * @return list<string>
     */
    private static function selected(string $file, string $field, ?string $saved): array
    {
        $code = (string) file_get_contents($file);
        $isRead = preg_match('/^\$testTypeRequested\s*=.*;$/m', $code, $read);
        self::assertSame(1, $isRead, 'The form reads the saved tests.');

        $html = (static function (string $code, ?string $saved): string {
            $tbInfo = ['tests_requested' => $saved];
            ob_start();
            try {
                eval("use App\\Services\\TbTestsService;\n" . $code);
            } finally {
                $html = (string) ob_get_clean();
            }
            return $html;
        })($read[0] . '?>' . $field, $saved);

        preg_match_all('/<option value="([^"]+)"[^>]*\bselected\b/', $html, $found);
        return $found[1];
    }

    public function testReadsEveryStoredShape(): void
    {
        self::assertSame(['ZN', 'FM'], TbTestsService::requestedTests('["ZN","FM"]'));
        self::assertSame(['ZN', 'FM'], TbTestsService::requestedTests('ZN, FM'));
        self::assertSame(['ZN', 'FM'], TbTestsService::requestedTests('"ZN,FM"'));
        self::assertSame(['TB LAM'], TbTestsService::requestedTests('TB LAM'));
        foreach ([null, '', '[]', '""', 'null', ','] as $empty) {
            self::assertSame([], TbTestsService::requestedTests($empty));
        }
    }
}
