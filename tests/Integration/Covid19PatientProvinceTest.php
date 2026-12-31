<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * The COVID-19 add form saved the patient's province as its id. The edit form lists
 * provinces by name, so it opened with none selected and the next save cleared it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19PatientProvinceTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_covid19_province_test';
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([[7, 'Home Province', 0], [8, 'Home District', 7]] as [$id, $name, $parent]) {
            LegacyAppHarness::db()->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function posted(): iterable
    {
        foreach (['add', 'edit'] as $page) {
            $path = "/covid-19/requests/covid-19-$page-request-helper.php";
            yield "$page, a name" => [$path, 'Home Province', 'Home Province'];
            yield "$page, none" => [$path, '', null];
        }
        $add = '/covid-19/requests/covid-19-add-request-helper.php';
        yield 'add, an id and a code' => [$add, '7##HP', 'Home Province'];
        yield 'add, an id without a code' => [$add, '7##', 'Home Province'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('posted')]
    public function testASaveKeepsTheNameOfTheProvince(string $path, string $posted, ?string $saved): void
    {
        $id = self::seed('covid19', self::LAB);
        self::signIn();
        self::reserve('covid19', $id);

        self::assertNull(self::drive($path, ['patientProvince' => $posted, 'patientId' => 'P-1', 'oldStatus' => '6']
            + self::addPost('covid19', 'covid19SampleId', $id)));

        $row = self::row('covid19', $id);
        self::assertSame('P-1', $row['patient_id'], 'the save is done');
        self::assertSame($saved, $row['patient_province']);
    }

    #[RunInSeparateProcess]
    public function testAProvinceSavedBeforeIsReadAsItsName(): void
    {
        $geo = ContainerRegistry::get(GeoLocationsService::class);

        self::assertSame('Home Province', $geo->provinceName('7'));
        self::assertSame('Home Province', $geo->provinceName('7##HP'));
        self::assertSame('Home Province', $geo->provinceName('Home Province'));
        self::assertSame('99', $geo->provinceName('99'), 'an unknown id stays');
        self::assertSame('8', $geo->provinceName('8'), 'a district is not a province');
        self::assertSame('', $geo->provinceName(''));
        self::assertNull($geo->provinceName(null));
    }

    #[RunInSeparateProcess]
    public function testAProvinceWhoseNameEndsWithASpaceIsFoundWithoutIt(): void
    {
        foreach ([[9, 'Spaced ', 0], [10, 'Spaced District', 9]] as [$id, $name, $parent]) {
            LegacyAppHarness::db()->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        $geo = ContainerRegistry::get(GeoLocationsService::class);

        self::assertSame('Spaced', $geo->provinceName('9'));
        self::assertSame(['Home Province', 'Spaced'], array_keys($geo->provinceOptions('Spaced')));
        self::assertSame(['Home Province', 'Spaced', 'Closed'], array_keys($geo->provinceOptions('Closed')));
        self::assertStringContainsString('Spaced District', $geo->getDistrictDropdown('Spaced'));
        self::assertStringContainsString('Spaced District', $geo->getDistrictDropdown('Spaced '));
    }

    /** The province search of the DRC forms offers each province once, by its name. */
    #[RunInSeparateProcess]
    public function testTheProvinceSearchGivesNames(): void
    {
        foreach (['7', 'Home Province', 'Typed Province'] as $province) {
            self::seed('covid19', self::LAB, ['patient_province' => $province]);
        }
        $page = LegacyAppHarness::runPageInProcess(
            '/covid-19/requests/get-province-district-list.php',
            [],
            ['userId' => 'u1', 'roleId' => 1, 'instance' => ['type' => 'remoteuser']],
            ['type' => 'province', 'q' => '', 'zName' => '', 'pName' => '']
        );

        $names = array_column(json_decode($page['body'], true)['result'] ?? [], 'id');
        sort($names);
        self::assertSame(['Home Province', 'Typed Province'], $names, $page['body']);
    }

    /** An older request holds the province's id. Its commune is offered for the name too. */
    #[RunInSeparateProcess]
    public function testTheCommunesOfAProvinceIncludeThoseOfRequestsThatHoldItsId(): void
    {
        // The ids 17 and 70 only contain the 7
        $communes = ['7' => 'A', '7##HP' => 'B', 'Home Province' => 'C', '17' => 'D', '70' => 'E', 'Other' => 'F'];
        foreach ($communes as $province => $commune) {
            self::seed('covid19', self::LAB, [
                'patient_province' => (string) $province, 'patient_zone' => "Commune $commune",
            ]);
        }
        $list = static fn(array $get, array $post): string => LegacyAppHarness::runPageInProcess(
            '/covid-19/requests/get-province-district-list.php',
            $post,
            ['userId' => 'u1', 'roleId' => 1, 'instance' => ['type' => 'remoteuser']],
            $get
        )['body'];
        $expected = ['Commune A', 'Commune B', 'Commune C'];

        $body = $list([], ['pName' => 'Home Province']);
        preg_match_all('/Commune [A-F]/', strip_tags($body), $found);
        sort($found[0]);
        self::assertSame($expected, $found[0], $body);

        $body = $list(['type' => 'zone', 'q' => '', 'zName' => '', 'pName' => 'Home Province'], []);
        $names = array_column(json_decode($body, true)['result'] ?? [], 'id');
        sort($names);
        self::assertSame($expected, $names, $body);
    }
}
