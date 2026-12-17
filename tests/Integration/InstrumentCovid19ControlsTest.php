<?php

declare(strict_types=1);

namespace Tests\Integration;

use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Saving the Edit Instrument page keeps the instrument's COVID-19 control counts.
 *
 * The Add page saves them as covid19, and the Edit page read and posted
 * covid-19: it showed the counts empty, and saving it replaced them with the
 * empty values. Each test opens the Edit page and posts back the counts it shows.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentCovid19ControlsTest extends TestCase
{
    private const DATABASE = 'intelis_instrument_covid19_controls_test';

    private const SESSION = ['userId' => 'u1', 'roleId' => 1, 'userName' => 'Admin'];

    private const MODULES = [
        'vl' => true, 'eid' => true, 'covid19' => true, 'hepatitis' => false, 'tb' => false, 'cd4' => false,
        'generic-tests' => false,
    ];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'activity_log', 'roles',
            'user_details', 's_app_menu', 'instruments', 'instrument_machines', 'instrument_controls',
        ], ['modules' => self::MODULES]);
        $db->insert('instruments', [
            'instrument_id' => 'inst-a', 'machine_name' => 'Analyzer A', 'max_no_of_samples_in_a_batch' => 94,
            'supported_tests' => '["vl","covid19"]', 'status' => 'active',
        ]);
        // The page and its footer load shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        foreach (['main.js.php', 'smart-date-format.js.php'] as $script) {
            if (!is_file(WEB_ROOT . "/assets/js/$script")) {
                file_put_contents(WEB_ROOT . "/assets/js/$script", '');
            }
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function saveCounts(string $testType, int $inHouse, int $manufacturer, int $calibrators): void
    {
        LegacyAppHarness::db()->insert('instrument_controls', [
            'test_type' => $testType, 'instrument_id' => 'inst-a', 'number_of_in_house_controls' => $inHouse,
            'number_of_manufacturer_controls' => $manufacturer, 'number_of_calibrators' => $calibrators,
        ]);
    }

    /**
     * The control count fields the Edit page shows, as the browser would post them.
     *
     * @return array<string, list<string>>
     */
    private static function shownOnEditPage(): array
    {
        $page = LegacyAppHarness::runPageInProcess(
            '/instruments/edit-instrument.php',
            [],
            self::SESSION,
            ['id' => base64_encode('inst-a')]
        );
        self::assertSame(200, $page['status'], substr($page['body'], 0, 2000));

        $document = new DOMDocument();
        $document->loadHTML($page['body'], LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];
        foreach (['testType', 'noHouseCtrl', 'noManufacturerCtrl', 'noCalibrators'] as $name) {
            $fields[$name] = [];
            foreach ((new DOMXPath($document))->query("//input[@name='{$name}[]']") as $input) {
                self::assertInstanceOf(DOMElement::class, $input);
                $fields[$name][] = $input->getAttribute('value');
            }
            self::assertCount(3, $fields[$name], "one $name for VL, EID and COVID-19");
        }
        return $fields;
    }

    /** @param array<string, list<string>> $fields */
    private static function saveEditPage(array $fields): void
    {
        LegacyAppHarness::runPageInProcess('/instruments/edit-instrument-helper.php', $fields + [
            'configId' => base64_encode('inst-a'),
            'configurationName' => 'Analyzer A renamed',
            'testingLab' => '5',
            'supportedTests' => ['vl', 'covid19'],
            'maxNOfSamplesInBatch' => '94',
            'status' => 'active',
        ], self::SESSION);

        $saved = LegacyAppHarness::db()->rawQueryOne("SELECT machine_name FROM instruments");
        self::assertSame('Analyzer A renamed', $saved['machine_name'], 'the page was saved');
    }

    /** @return list<list<int|string>> */
    private static function covid19Rows(): array
    {
        return array_map(array_values(...), LegacyAppHarness::db()->rawQuery(
            "SELECT test_type, number_of_in_house_controls, number_of_manufacturer_controls, number_of_calibrators
               FROM instrument_controls WHERE instrument_id = 'inst-a' AND test_type LIKE 'covid%'"
        ));
    }

    /** Deleting only the controls marks the instrument as changed, so the lab metadata sync sends it. */
    public function testDeletingEveryControlMarksTheInstrumentChanged(): void
    {
        $noTests = array_fill_keys(['testType', 'noHouseCtrl', 'noManufacturerCtrl', 'noCalibrators'], ['']);
        // The first save sets every other column the second one posts.
        self::saveEditPage($noTests);
        self::saveCounts('vl', 2, 1, 1);
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE instruments SET updated_datetime = '2026-01-01 00:00:00'");

        self::saveEditPage($noTests);

        self::assertEmpty($db->rawQuery('SELECT * FROM instrument_controls'));
        $instrument = $db->rawQueryOne('SELECT updated_datetime FROM instruments');
        self::assertGreaterThan('2026-01-01 00:00:00', $instrument['updated_datetime']);
    }

    public function testCountsSavedByTheAddPageAreKept(): void
    {
        self::saveCounts('covid19', 2, 1, 1);

        self::saveEditPage(self::shownOnEditPage());

        self::assertEquals([['covid19', 2, 1, 1]], self::covid19Rows());
    }

    public function testCountsOfAnOlderInstrumentAreShownAndSavedAsCovid19(): void
    {
        self::saveCounts('covid-19', 3, 2, 1);

        self::saveEditPage(self::shownOnEditPage());

        self::assertEquals([['covid19', 3, 2, 1]], self::covid19Rows());
    }

    public function testTheCovid19RowIsShownWhenBothSpellingsAreSaved(): void
    {
        self::saveCounts('covid-19', 9, 9, 9);
        self::saveCounts('covid19', 2, 1, 1);

        self::saveEditPage(self::shownOnEditPage());

        self::assertEquals([['covid19', 2, 1, 1]], self::covid19Rows());
    }
}
