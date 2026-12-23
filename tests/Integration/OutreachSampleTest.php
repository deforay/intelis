<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\GeoLocationsService;
use App\Services\OutreachService;
use App\Services\ReferralNetworkService;
use App\Services\STS\ResultsService;
use App\Utilities\ClinicReportUtility;
use App\Utilities\CollectionArea;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionMethod;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * Custom Tests samples collected outside any clinic.
 *
 * One Outreach facility serves every district. The sample keeps its own district and
 * place, and every list, filter and report must read those and not the facility's.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class OutreachSampleTest extends SampleLabScopeTestCase
{
    private const NORTH = 1;
    private const NORTH_EAST = 12;
    private const NORTH_WEST = 13;

    /** A Custom Test that allows Outreach samples, and one that does not. */
    private const ALLOWS = 1;
    private const REFUSES = 2;

    private const ADD = '/generic-tests/requests/add-request-helper.php';
    private const EDIT = '/generic-tests/requests/edit-request-helper.php';

    protected static function databaseName(): string
    {
        return 'intelis_outreach_test';
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['modules' => ['generic-tests' => true]]);
        }
        $db = LegacyAppHarness::db();
        $more = ['health_facilities', 'r_test_types', 'r_generic_sample_types', 'r_implementation_partners',
            'r_funding_sources'];
        foreach ($more as $table) {
            $db->rawQuery("DROP TABLE IF EXISTS `$table`");
            $db->rawQuery((new ReflectionMethod(LegacyAppHarness::class, 'schemaFor'))->invoke(null, $table));
        }
        $areas = [
            [self::NORTH, 'North', '0'],
            [self::NORTH_EAST, 'North East', '1'],
            [self::NORTH_WEST, 'North West', '1'],
        ];
        foreach ($areas as [$id, $name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        $db->whereEq('facility_id', self::CLINIC);
        $db->update('facility_details', [
            'facility_state_id' => self::NORTH, 'facility_state' => 'North',
            'facility_district_id' => self::NORTH_WEST, 'facility_district' => 'North West',
        ]);
        foreach ([self::ALLOWS => 'yes', self::REFUSES => 'no'] as $test => $allow) {
            $db->insert('r_test_types', [
                'test_type_id' => $test, 'test_standard_name' => "Test $test", 'test_status' => 'active',
                'allow_outreach' => $allow,
            ]);
        }
        self::signIn();
    }

    private static function outreach(): OutreachService
    {
        return ContainerRegistry::get(OutreachService::class);
    }

    private static function facility(): int
    {
        self::outreach()->setUp('generic-tests');
        return (int) self::outreach()->facilityId();
    }

    /** @param array<string, mixed> $row */
    private static function outreachSample(array $row = []): int
    {
        return self::seed('generic-tests', self::LAB, $row + [
            'facility_id' => self::facility(), 'test_type' => self::ALLOWS,
            'collection_district_id' => self::NORTH_EAST, 'collection_place' => 'Market',
        ]);
    }

    /** @return array<string, string> */
    private static function form(int $id): array
    {
        $form = self::addPost('generic-tests', 'requestSampleId', $id) + [
            'facilityCode' => '', 'oldStatus' => '6', 'status' => '', 'specimenType' => '',
            'patientFirstName' => 'Amina',
        ];
        unset($form['facilityId']);
        $form['testType'] = (string) self::ALLOWS;
        return $form;
    }

    #[RunInSeparateProcess]
    public function testAnAddedOutreachSampleKeepsItsDistrictAndPlace(): void
    {
        $facility = self::facility();
        $id = self::seed('generic-tests', self::LAB);
        self::reserve('generic-tests', $id);

        self::assertNull(self::drive(self::ADD, self::form($id) + [
            'outreach' => 'yes', 'district' => (string) self::NORTH_EAST, 'outreachPlace' => ' Market ',
        ]));

        $saved = self::row('generic-tests', $id);
        self::assertSame(
            [$facility, self::NORTH_EAST, 'Market'],
            [(int) $saved['facility_id'], (int) $saved['collection_district_id'], $saved['collection_place']]
        );
    }

    #[RunInSeparateProcess]
    public function testAnEditKeepsAnOutreachSampleAfterItsTestStopsAllowingThem(): void
    {
        $id = self::outreachSample();
        LegacyAppHarness::db()
            ->rawQuery("UPDATE r_test_types SET allow_outreach = 'no'");

        self::assertNull(self::drive(self::EDIT, self::form($id) + [
            'outreach' => 'yes', 'district' => (string) self::NORTH_WEST, 'outreachPlace' => 'School',
        ]));

        $saved = self::row('generic-tests', $id);
        self::assertSame(self::NORTH_WEST, (int) $saved['collection_district_id']);
        self::assertSame('School', $saved['collection_place']);
    }

    #[RunInSeparateProcess]
    public function testChoosingAClinicClearsTheOutreachDistrict(): void
    {
        $id = self::outreachSample();

        self::assertNull(self::drive(self::EDIT, self::form($id) + [
            'facilityId' => (string) self::CLINIC, 'district' => (string) self::NORTH_WEST, 'outreachPlace' => 'Market',
        ]));

        $saved = self::row('generic-tests', $id);
        self::assertSame(self::CLINIC, (int) $saved['facility_id']);
        self::assertNull($saved['collection_district_id']);
        self::assertNull($saved['collection_place']);
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function refused(): iterable
    {
        yield 'no district' => [['outreach' => 'yes'], true];
        yield 'a province in place of a district' => [['outreach' => 'yes', 'district' => (string) self::NORTH], true];
        yield 'not set up here' => [['outreach' => 'yes', 'district' => (string) self::NORTH_EAST], false];
        yield 'a test that does not allow it' => [
            ['outreach' => 'yes', 'district' => (string) self::NORTH_EAST, 'testType' => (string) self::REFUSES], true,
        ];
        yield 'the facility without the tick' => [['facilityId' => 'outreach'], true];
    }

    /** @param array<string, string> $post */
    #[RunInSeparateProcess]
    #[DataProvider('refused')]
    public function testAnIncompleteOutreachSampleIsRefusedAndNothingIsSaved(array $post, bool $setUp): void
    {
        $facility = $setUp ? self::facility() : 0;
        $id = self::seed('generic-tests', self::LAB);
        if (isset($post['facilityId'])) {
            $post['facilityId'] = (string) $facility;
        }

        $refusal = self::drive(self::EDIT, $post + self::form($id));

        self::assertSame(400, $refusal?->getCode());
        self::assertSame(self::CLINIC, (int) self::row('generic-tests', $id)['facility_id']);
    }

    /** @return iterable<string, array{array<string, string>, string, int}> post, the user's facilities, samples */
    public static function reservations(): iterable
    {
        $outreach = ['outreach' => 'yes', 'district' => (string) self::NORTH_EAST];
        yield 'Outreach, not theirs' => [$outreach, '999', 0];
        yield 'a clinic, not theirs' => [['facilityId' => (string) self::CLINIC], '999', 0];
        yield 'Outreach, theirs' => [$outreach, 'outreach', 1];
        yield 'a clinic, theirs' => [['facilityId' => (string) self::CLINIC], (string) self::CLINIC, 1];
    }

    /** The add page reserves the row before the save, so the reservation checks the facility too. */
    #[RunInSeparateProcess]
    #[DataProvider('reservations')]
    public function testAUserReservesASampleOnlyForTheirFacility(array $post, string $map, int $samples): void
    {
        $facility = self::facility();
        $_SESSION['facilityMap'] = $map === 'outreach' ? (string) $facility : $map;
        $_SESSION['accessType'] = 'collection-site';
        ob_start();
        self::drive('/generic-tests/requests/insert-sample.php', [
            'testType' => (string) self::ALLOWS, 'sampleCollectionDate' => '25-Sep-2026 09:00', 'prefix' => 'MAL',
        ] + $post);
        ob_end_clean();

        $saved = LegacyAppHarness::db()->rawQuery('SELECT test_type FROM form_generic');
        self::assertCount($samples, $saved);
        self::assertSame($samples === 0 ? [] : [self::ALLOWS], array_map('intval', array_column($saved, 'test_type')));
    }

    #[RunInSeparateProcess]
    public function testAMergedDistrictTakesNoNewSampleAndKeepsItsOwn(): void
    {
        $facility = self::facility();
        LegacyAppHarness::db()->rawQuery(
            "UPDATE geographical_divisions SET geo_status = 'inactive' WHERE geo_id = ?",
            [self::NORTH_EAST]
        );
        $post = ['outreach' => 'yes', 'district' => self::NORTH_EAST, 'testType' => self::ALLOWS];
        $saved = ['facility_id' => $facility, 'test_type' => self::ALLOWS];
        $kept = self::outreach()->applyToPost(
            'generic-tests',
            $post,
            $saved + ['collection_district_id' => self::NORTH_EAST]
        );
        self::assertSame(self::NORTH_EAST, $kept['collectionDistrictId']);

        // Marked also when a chosen clinic selected it, so that the page can take it out.
        self::assertStringContainsString(
            "selected='selected' data-retired='yes' value='" . self::NORTH_EAST . "'",
            ContainerRegistry::get(GeoLocationsService::class)->getDistrictDropdown(self::NORTH, self::NORTH_EAST)
        );

        foreach ([null, $saved + ['collection_district_id' => self::NORTH_WEST]] as $sample) {
            try {
                self::outreach()->applyToPost('generic-tests', $post, $sample);
                self::fail('a merged district was accepted');
            } catch (SystemException $e) {
                self::assertStringContainsString('Select the district', $e->getMessage());
            }
        }
    }

    #[RunInSeparateProcess]
    public function testAPlaceTooLongToStoreIsRefusedAndNotCut(): void
    {
        self::facility();
        $post = ['outreach' => 'yes', 'district' => self::NORTH_EAST, 'testType' => self::ALLOWS];
        $longest = str_repeat('a', 250) . '&amp;';
        $settled = self::outreach()->applyToPost('generic-tests', $post + ['outreachPlace' => $longest]);
        self::assertSame($longest, $settled['collectionPlace']);

        $this->expectExceptionMessage('too long');
        self::outreach()->applyToPost('generic-tests', $post + ['outreachPlace' => 'a' . $longest]);
    }

    #[RunInSeparateProcess]
    public function testSettingUpTwiceMakesOneFacilityAndALabMakesNone(): void
    {
        $db = LegacyAppHarness::db();
        self::facility();
        self::facility();
        $made = $db->rawQuery("SELECT facility_id FROM facility_details WHERE facility_name = 'Outreach'");
        self::assertCount(1, $made);
        self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM health_facilities')['n']);

        $db->rawQuery("DELETE FROM facility_details WHERE facility_name = 'Outreach'");
        $db->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $_SESSION['instance']['type'] = 'vluser';
        self::outreach()->setUp('generic-tests');
        self::assertNull(self::outreach()->facilityId());
    }

    #[RunInSeparateProcess]
    public function testAUserLimitedToFacilitiesSeesTheTickBoxOnlyWhenOutreachIsOneOfThem(): void
    {
        $facility = self::facility();
        self::assertTrue(self::outreach()->formState('generic-tests')['shown']);
        self::assertFalse(self::outreach()->formState('vl')['shown']);
        $_SESSION['facilityMap'] = (string) self::CLINIC;
        self::assertFalse(self::outreach()->formState('generic-tests')['shown']);
        $_SESSION['facilityMap'] = self::CLINIC . ',' . $facility;
        self::assertTrue(self::outreach()->formState('generic-tests')['shown']);
    }

    #[RunInSeparateProcess]
    public function testAMergedDistrictTakesItsOutreachSamplesAlong(): void
    {
        $id = self::outreachSample(['data_sync' => 1]);
        self::outreach()->moveDistrict([self::NORTH_EAST], self::NORTH_WEST);
        $saved = self::row('generic-tests', $id);
        self::assertSame([self::NORTH_WEST, 0], [(int) $saved['collection_district_id'], (int) $saved['data_sync']]);
    }

    /** What every list and report reads: the sample's own area, and the clinic's for a clinic's sample. */
    #[RunInSeparateProcess]
    public function testTheAreaIsTheSamplesForOutreachAndTheFacilitysForAClinic(): void
    {
        $outreach = self::outreachSample();
        // A district left on a clinic's sample never shows.
        $clinic = self::seed('generic-tests', self::LAB, [
            'collection_district_id' => self::NORTH_EAST, 'collection_place' => 'Old',
        ]);

        $area = CollectionArea::columns();
        $read = static fn(int $id): array => array_values(LegacyAppHarness::db()->rawQueryOne(
            "SELECT {$area['facility']} AS a, {$area['province']} AS b, {$area['district']} AS c,
                    {$area['provinceId']} AS d, {$area['districtId']} AS e
               FROM form_generic vl JOIN facility_details f ON f.facility_id = vl.facility_id WHERE vl.sample_id = ?",
            [$id]
        ));
        self::assertEquals(
            ['Outreach - Market', 'North', 'North East', self::NORTH, self::NORTH_EAST],
            $read($outreach)
        );
        self::assertEquals(['Clinic', 'North', 'North West', self::NORTH, self::NORTH_WEST], $read($clinic));
    }

    #[RunInSeparateProcess]
    public function testTheReportsFilterAndGroupByTheSamplesDistrict(): void
    {
        self::outreachSample();
        self::outreachSample(['collection_district_id' => self::NORTH_WEST]);
        self::seed('generic-tests', self::LAB);
        $db = LegacyAppHarness::db();
        $count = static fn(array $filters): int => (int) $db->rawQueryOne(
            'SELECT COUNT(*) AS n FROM form_generic generic'
            . ' JOIN facility_details f ON f.facility_id = generic.facility_id WHERE '
            . implode(' AND ', ClinicReportUtility::filterClauses('generic-tests', $filters, $db) ?: ['1'])
        )['n'];
        self::assertSame(1, $count(['district' => self::NORTH_EAST]));
        self::assertSame(2, $count(['district' => self::NORTH_WEST]));
        self::assertSame(3, $count(['state' => self::NORTH]));

        $rows = ContainerRegistry::get(ReferralNetworkService::class)
            ->aggregate(['testTypes' => ['generic-tests'], 'districtIds' => [self::NORTH_EAST]]);
        self::assertSame(1, array_sum(array_column($rows, 'samples')));
    }

    #[RunInSeparateProcess]
    public function testTheClinicListOfAFilterOffersOutreachOnlyWhenAsked(): void
    {
        $facility = self::facility();
        $geo = ContainerRegistry::get(GeoLocationsService::class);
        $ids = static fn(array $found): array => array_map('intval', array_column($found['facilities'], 'facility_id'));
        self::assertSame([self::CLINIC, $facility], $ids($geo->getByDistrictId(self::NORTH_WEST, true, false, true)));
        self::assertSame([self::CLINIC], $ids($geo->getByDistrictId(self::NORTH_WEST, true)));
        self::assertContains($facility, $ids($geo->getByProvinceId(self::NORTH, false, true, false, true)));
        self::assertNotContains($facility, $ids($geo->getByProvinceId(self::NORTH, false, true)));
    }

    #[RunInSeparateProcess]
    public function testALabsEmptyDistrictDoesNotClearTheStsOne(): void
    {
        $method = new ReflectionMethod(ResultsService::class, 'keepOutreachDistrict');
        $sts = ContainerRegistry::get(ResultsService::class);
        (new ReflectionMethod(ResultsService::class, 'setTestType'))->invoke($sts, 'generic-tests');
        $keep = static fn(array $sent, array $stored): array => $method->invoke($sts, $sent, $stored);
        $stored = ['facility_id' => 90, 'collection_district_id' => self::NORTH_EAST, 'collection_place' => 'Market'];
        $empty = ['collection_district_id' => null, 'collection_place' => null];

        self::assertSame(['facility_id' => 90], $keep(['facility_id' => 90] + $empty, $stored));
        // The lab gave the sample a clinic.
        self::assertSame(['facility_id' => 11] + $empty, $keep(['facility_id' => 11] + $empty, $stored));
        self::assertSame(['facility_id' => 11] + $empty, $keep(['facility_id' => 11], $stored), 'an older lab');
        $changed = ['facility_id' => 90, 'collection_district_id' => self::NORTH_WEST, 'collection_place' => null];
        self::assertSame($changed, $keep($changed, $stored));

        // The district the lab sends was merged here, and the lab does not know yet.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE geographical_divisions SET geo_status = 'inactive' WHERE geo_id = ?",
            [self::NORTH_WEST]
        );
        self::assertSame(['facility_id' => 90, 'collection_place' => null], $keep($changed, $stored));
    }

    /** A lab may have synced its tests before it had the column, so it asks for all of them again. */
    #[RunInSeparateProcess]
    public function testTheMigrationMakesALabAskForItsTestsAgainAndLeavesTheStsAlone(): void
    {
        $db = LegacyAppHarness::db();
        $migration = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.32.sql');
        self::assertSame(1, preg_match('/^UPDATE `r_test_types`.*;$/m', $migration, $update));
        $db->rawQuery("UPDATE r_test_types SET updated_datetime = '2026-12-01 10:00:00'");
        $newest = static fn(): string => (string) ContainerRegistry::get(CommonService::class)
            ->getLastModifiedDateTime('r_test_types');

        $db->rawQuery($update[0]);
        self::assertSame('2026-12-01 10:00:00', $newest(), 'the STS keeps its dates');

        $db->rawQuery("UPDATE system_config SET value = 'vluser' WHERE name = 'sc_user_type'");
        $db->rawQuery($update[0]);
        self::assertSame('2000-01-01 00:00:00', $newest());
    }
}
