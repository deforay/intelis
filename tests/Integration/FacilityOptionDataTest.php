<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;
use DOMDocument;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The clinic's contact person, emails and phone numbers on a request form's
 * clinic dropdown stay text in the page.
 *
 * The forms read them back from the option's data-* attributes, which the
 * browser decodes, and write them into the page with .html(). Stored text keeps
 * its markup encoded ("&lt;img ...&gt;"), so a value written there once encoded
 * came back as live markup and ran. Each is now encoded once more, so what the
 * browser hands back is still the stored, encoded text.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FacilityOptionDataTest extends TestCase
{
    private const DATABASE = 'intelis_facility_option_data_test';

    private const STORED_MARKUP = '&lt;img src=x onerror=alert(1)&gt;';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'facility_details', 'roles', 'user_details', 'health_facilities', 'system_config',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u1', 'roleId' => 1]);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Clinician', 'active')");
        $db->insert('user_details', [
            'user_id' => 'contact-1', 'user_name' => self::STORED_MARKUP, 'login_id' => 'c1',
            'role_id' => 4, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
            'contact_person' => 'contact-1', 'facility_emails' => self::STORED_MARKUP,
            'facility_mobile_numbers' => 'Tom &amp; Jerry',
        ]);
        $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 11]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testTheBrowserHandsBackTheStoredText(): void
    {
        $options = ContainerRegistry::get(FacilitiesService::class)->getFacilitiesDropdown('vl', 1);

        $dom = new DOMDocument();
        $dom->loadHTML('<select>' . $options . '</select>', LIBXML_NOERROR);
        $clinic = null;
        foreach ($dom->getElementsByTagName('option') as $option) {
            if ($option->getAttribute('value') === '11') {
                $clinic = $option;
            }
        }
        self::assertNotNull($clinic, 'the clinic is listed');

        // What jQuery's .data() returns: the attribute as the browser decoded it.
        self::assertSame(self::STORED_MARKUP, $clinic->getAttribute('data-contact-person'));
        self::assertSame(self::STORED_MARKUP, $clinic->getAttribute('data-emails'));
        // Written with .html(), this shows as "Tom & Jerry", as it always has.
        self::assertSame('Tom &amp; Jerry', $clinic->getAttribute('data-mobile-nos'));
    }
}
