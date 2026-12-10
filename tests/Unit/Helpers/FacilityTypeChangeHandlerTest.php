<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use PHPUnit\Framework\TestCase;

/**
 * Edit Facility, field "Allow Results File Upload?".
 *
 * The saved Yes or No reaches the page only as the selected option. The Facility
 * Type change handler is plain script with no server value written into it, so
 * it behaves the same for every facility and in every language.
 *
 * The handler once built a jQuery selector from the saved value. A facility with
 * nothing saved got `option[value=]`, which throws, so a collection site changed
 * to Testing Lab never showed the field. A French screen translated the value to
 * `oui`, which matches no option.
 */
final class FacilityTypeChangeHandlerTest extends TestCase
{
    private const PAGE = __DIR__ . '/../../../app/facilities/edit-facility.php';

    public function testTheTypeChangeHandlerHasNoServerValueInIt(): void
    {
        $handler = $this->typeChangeHandler();

        self::assertStringNotContainsString('<?', $handler, 'The handler writes a server value into the script.');
        self::assertStringNotContainsString(
            'option[value=" +',
            $handler,
            'The handler builds a selector from a value.'
        );
    }

    public function testTheTypeChangeHandlerKeepsTheSavedChoice(): void
    {
        $handler = $this->typeChangeHandler();

        self::assertStringContainsString("if (\$('#allowResultUpload').val() === '') {", $handler);
        self::assertStringContainsString("\$('#allowResultUpload').val('yes');", $handler);
    }

    private function typeChangeHandler(): string
    {
        $source = (string) file_get_contents(self::PAGE);
        self::assertSame(
            1,
            preg_match("/\\$\\('#facilityType'\\)\\.on\\('change', function \\(\\) \\{.*?\\n\\t\\}\\);/s", $source, $m),
            'No Facility Type change handler in edit-facility.php.'
        );
        return $m[0];
    }
}
