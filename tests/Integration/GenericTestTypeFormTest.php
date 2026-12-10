<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * get-test-type-form.php renders the Custom Tests fields for the edit request and
 * result pages. A field fills only from the sample's own saved form. A field the
 * sample left blank stays blank, whatever other samples saved in it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GenericTestTypeFormTest extends TestCase
{
    private const DATABASE = 'intelis_generic_test_type_form_test';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'instruments',
            'r_test_types', 'form_generic',
            'generic_test_results', 'r_generic_test_result_units', 'generic_test_result_units_map',
            'r_generic_test_methods', 'generic_test_methods_map',
        ]);

        $field = ['field_name' => 'Travel area', 'field_code' => 'travel_area', 'field_type' => 'text',
            'mandatory_field' => 'no', 'section' => 'caseInformation'];
        $db->insert('r_test_types', [
            'test_type_id' => 1,
            'test_standard_name' => 'Malaria',
            'test_generic_name' => 'malaria',
            'test_short_code' => 'MAL',
            'test_status' => 'active',
            'test_form_config' => json_encode([
                'caseInformation' => ['f_area' => $field],
                'otherSection' => ['Travel' => [
                    'f_route' => [
                        'field_name' => 'Route', 'section' => 'otherSection', 'section_name' => 'Travel',
                    ] + $field,
                ]],
            ]),
        ]);
        $forms = [1 => ['f_area' => 'OTHER-AREA', 'f_route' => 'OTHER-ROUTE'], 2 => ['f_area' => '']];
        foreach ($forms as $id => $form) {
            $db->insert('form_generic', [
                'sample_id' => $id,
                'unique_id' => "u$id",
                'vlsm_instance_id' => 'test',
                'test_type' => 1,
                'sample_code' => "MAL-$id",
                'test_type_form' => json_encode($form),
                'last_modified_datetime' => $id === 1 ? '2026-11-01 00:00:00' : '2026-01-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, string> $savedForm */
    private function render(int $sampleId, array $savedForm): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'editor', 'userName' => 'Editor', 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost([
            'testType' => '1',
            'requestSampleId' => (string) $sampleId,
            'testTypeForm' => base64_encode(json_encode($savedForm)),
            'formType' => 'update-form',
        ], '/generic-tests/requests/get-test-type-form.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $sections = json_decode((string) $handler->handle($request)->getBody(), true, flags: JSON_THROW_ON_ERROR);

        return implode("\n", array_merge(...array_values(array_filter($sections, 'is_array'))));
    }

    #[RunInSeparateProcess]
    public function testABlankFieldStaysBlankOnEdit(): void
    {
        $page = $this->render(2, ['f_area' => '']);

        self::assertStringContainsString('name="dynamicFields[f_area]"', $page, 'the field rendered');
        self::assertStringNotContainsString('OTHER-AREA', $page, "another sample's value stays out");
        self::assertStringNotContainsString('OTHER-ROUTE', $page, "another sample's value stays out");
    }

    #[RunInSeparateProcess]
    public function testAFieldShowsTheSamplesOwnValue(): void
    {
        $page = $this->render(2, ['f_area' => 'OWN-AREA']);

        self::assertStringContainsString('OWN-AREA', $page);
        self::assertStringNotContainsString('OTHER-AREA', $page);
    }
}
