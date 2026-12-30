<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The district, facility and lab drop-downs that follow a province or a district,
 * and the dashboard, print each name as text: pages put them in the page as HTML,
 * and a name can arrive from another system.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PlaceDropdownsEscapeTest extends TestCase
{
    private const string DATABASE = 'intelis_place_dropdowns_escape_test';
    private const string TAG = '<img src=x onerror=alert(1)>';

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
            'health_facilities', 'testing_labs', 'r_sample_status', 'form_vl',
        ]);
        $db->insert('geographical_divisions', [
            'geo_id' => 7, 'geo_name' => 'North', 'geo_parent' => 0, 'geo_status' => 'active',
        ]);
        $db->insert('geographical_divisions', [
            'geo_id' => 8, 'geo_name' => 'District ' . self::TAG, 'geo_parent' => 7, 'geo_status' => 'active',
        ]);
        // The second name was stored escaped, as the input filter does
        foreach ([3 => 'Lab ' . self::TAG, 4 => 'A &amp; B'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_code' => "C$id " . self::TAG,
                'facility_type' => 2, 'status' => 'active', 'facility_state_id' => 7, 'facility_district_id' => 8,
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param array<string, string> $post
     * @return array<string, string>
     */
    private static function lists(string $page, array $post): array
    {
        $answer = LegacyAppHarness::runPageInProcess($page, $post, ['userId' => 'u-1', 'roleId' => 1]);
        $lists = json_decode($answer['body'], true);
        self::assertIsArray($lists, $answer['body']);
        return $lists;
    }

    public function testNamesArePrintedAsText(): void
    {
        $asked = ['facilities' => 'true', 'labs' => 'true'];
        $answers = [
            self::lists('/common/get-by-province-id.php', ['provinceId' => '7', 'districts' => '8'] + $asked),
            self::lists('/common/get-by-province-id.php', ['provinceId' => '7', 'facilityCode' => 'true'] + $asked),
            self::lists('/common/get-by-district-id.php', ['districtId' => '8'] + $asked),
            self::lists('/common/get-by-district-id.php', ['districtId' => '8', 'facilityCode' => 'true'] + $asked),
        ];
        self::assertSame(['districts', 'facilities', 'labs'], array_keys($answers[0]));
        self::assertStringContainsString("selected='selected'", $answers[0]['districts']);
        foreach ($answers as $lists) {
            foreach ($lists as $name => $html) {
                self::assertStringNotContainsString('<img', $html, $name);
                self::assertStringContainsString('&lt;img', $html, $name);
            }
            self::assertStringContainsString('>A &amp; B', $lists['facilities']);
        }
    }

    /** The chart holds the names in a script, where a backslash at the end of one would open its string. */
    public function testTheDashboardPrintsNamesAsText(): void
    {
        $db = LegacyAppHarness::db();
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->whereEq('facility_id', 3);
        $db->update('facility_details', ['facility_name' => 'Lab ' . self::TAG . '\\']);
        $db->insert('form_vl', [
            'vlsm_instance_id' => 'i-1', 'vlsm_country_id' => 1, 'unique_id' => 'u-1', 'sample_code' => 'V1',
            'facility_id' => 3, 'lab_id' => 3, 'result_status' => 6,
            'sample_collection_date' => '2026-12-10 10:00:00', 'request_created_datetime' => '2026-12-10 10:00:00',
        ]);
        $range = ['sampleCollectionDate' => '01-Dec-2026 to 28-Dec-2026'];
        $session = ['userId' => 'u-1', 'roleId' => 1];
        foreach (
            [
                '/dashboard/get-sample-count.php' => ['type' => 'vl'],
                '/dashboard/get-collection-samples.php' => ['table' => 'form_vl'],
            ] as $page => $post
        ) {
            $body = LegacyAppHarness::runPageInProcess($page, $post + $range, $session)['body'];
            self::assertStringNotContainsString('<img', $body, $page);
            self::assertMatchesRegularExpression('/categories: \\[\'Lab [^\']*\\\\\\\\\'/', $body, $page);
        }
    }
}
