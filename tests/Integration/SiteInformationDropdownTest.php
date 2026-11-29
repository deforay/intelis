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
 * siteInformationDropdownOptions.php fills the province, district and contact
 * person on a request form after the user picks a facility.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SiteInformationDropdownTest extends TestCase
{
    private const DATABASE = 'intelis_site_information_dropdown_test';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'geographical_divisions', 'facility_details',
        ]);
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Clinician', 'role_code' => 'CLIN', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => 'u-contact', 'user_name' => 'Dr Contact', 'login_id' => 'contact', 'role_id' => 2,
            'status' => 'active',
        ]);
        foreach ([7 => ['North', 0], 8 => ['North District', 7]] as $id => [$name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => 3, 'facility_name' => 'Clinic Three', 'facility_type' => 1, 'status' => 'active',
            'facility_state_id' => 7, 'facility_district_id' => 8, 'contact_person' => 'u-contact',
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function pick(string $facilityId): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'admin', 'userName' => 'Admin', 'roleId' => 1, 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost(['cName' => $facilityId], '/includes/siteInformationDropdownOptions.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    #[RunInSeparateProcess]
    public function testPickingAFacilityFillsItsPlaceAndContactPerson(): void
    {
        [$provinces, $districts, $contact] = explode('###', self::pick('3'));

        self::assertMatchesRegularExpression('/<option[^>]*selected[^>]*>\s*North\s*</', $provinces);
        self::assertMatchesRegularExpression('/<option[^>]*selected[^>]*>\s*North District\s*</', $districts);
        self::assertSame('Dr Contact', $contact);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownFacilityAnswersWithEmptyParts(): void
    {
        [, , $contact] = explode('###', self::pick('999'));

        self::assertSame('', $contact);
    }
}
