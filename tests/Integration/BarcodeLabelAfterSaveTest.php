<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;
use Throwable;

/**
 * "Print Barcode Label" on an add form prints one label on the page that opens
 * after the save. The save prepared the label and never passed it on.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BarcodeLabelAfterSaveTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_barcode_label_test';
    }

    /** @return iterable<string, array{string, string, string, array<string, string>}> */
    public static function savesThatPrint(): iterable
    {
        foreach (self::addHandlers() as $name => $handler) {
            yield $name => [...$handler, []];
            yield "$name, save and next" => [...$handler, ['saveNext' => 'next']];
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addHandlers(): iterable
    {
        yield 'vl' => ['vl', '/vl/requests/add-vl-request-helper.php', 'vlSampleId'];
        yield 'cd4' => ['cd4', '/cd4/requests/cd4-add-request-helper.php', 'cd4SampleId'];
        yield 'generic-tests' => ['generic-tests', '/generic-tests/requests/add-request-helper.php', 'requestSampleId'];
    }

    /** Save a request and return the scripts of the next page. */
    private static function scriptsAfterSaving(
        string $testType,
        string $path,
        string $idKey,
        array $posted,
        string $printer = 'zebra-printer'
    ): string {
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO global_config (display_name, name, value) VALUES ('Barcode Printing', 'bar_code_printing', ?)
                ON DUPLICATE KEY UPDATE value = VALUES(value)",
            [$printer]
        );
        LegacyAppHarness::db()->whereEq('facility_id', self::CLINIC);
        LegacyAppHarness::db()->update('facility_details', ['facility_name' => 'Clinic </script>']);
        $id = self::seed($testType, self::LAB, ['remote_sample_code' => 'R-0001', 'sample_code' => 'S-0001']);
        self::signIn();
        self::reserve($testType, $id);
        $address = self::savedThenOpened($path, $posted + ['sampleCode' => 'PREVIEW-9', 'artNo' => 'ART-7']
            + self::addPost($testType, $idKey, $id) + [
                'facilityCode' => '', 'oldStatus' => '6', 'status' => '', 'specimenType' => '',
                'patientFirstName' => '',
            ]);
        self::assertStringNotContainsString('ART-7', $address, 'the address does not name the patient');
        self::assertPrintsLabels((string) parse_url($address, PHP_URL_PATH));
        parse_str((string) parse_url($address, PHP_URL_QUERY), $_GET);
        return CommonService::barcodeScripts();
    }

    /** The page loads the printer scripts, and so does each country form it shows with the box. */
    private static function assertPrintsLabels(string $page): void
    {
        $file = APPLICATION_PATH . $page;
        self::assertFileExists($file);
        $loaders = [$file];
        if (!str_contains((string) file_get_contents($file), 'barcodeScripts()')) {
            $loaders = array_filter(
                glob(dirname($file) . '/forms/add-*.php') ?: [],
                static fn(string $form): bool => str_contains((string) file_get_contents($form), 'name="printBarCode"')
            );
        }
        self::assertNotEmpty($loaders);
        foreach ($loaders as $loader) {
            self::assertStringContainsString(
                '<?= CommonService::barcodeScripts(); ?>',
                (string) file_get_contents($loader),
                $loader
            );
        }
    }

    /** The address the browser opens after the save. */
    private static function savedThenOpened(string $path, array $post): string
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return $cause->getUrl();
                }
            }
            throw $e;
        }
        self::fail('the save opens the next page');
    }

    #[RunInSeparateProcess]
    #[DataProvider('savesThatPrint')]
    public function testTheNextPagePrintsTheSavedSampleOnce(
        string $testType,
        string $path,
        string $idKey,
        array $button
    ): void {
        $scripts = self::scriptsAfterSaving($testType, $path, $idKey, ['printBarCode' => 'on'] + $button);

        self::assertSame(1, preg_match('~<script>printSavedLabel\((.*)\);</script>~', $scripts, $call), $scripts);
        self::assertSame(
            ['R-0001', 'Clinic </script> | 25-Sep-2026 09:00', 'ART-7'],
            json_decode("[$call[1]]", true),
            'the stored code, its clinic and collection date, and the patient'
        );
        self::assertStringNotContainsString('Clinic </script>', $scripts, 'a clinic name cannot end the script');
        self::assertStringNotContainsString('printSavedLabel', CommonService::barcodeScripts(), 'printed once');
        self::assertMatchesRegularExpression(
            '~window\.zebraMessages = \{noPrinter: ".+", noBarcode: ".+", noFormat: ".+", failed: ".+"\};~',
            $scripts,
            'the messages of a failed print, translated by the page'
        );
    }

    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnUntickedBoxPrintsNothing(string $testType, string $path, string $idKey): void
    {
        $scripts = self::scriptsAfterSaving($testType, $path, $idKey, []);
        self::assertStringContainsString('zebra-print.js', $scripts);
        self::assertStringNotContainsString('printSavedLabel', $scripts);
    }

    #[RunInSeparateProcess]
    public function testNothingIsKeptWhenBarcodePrintingIsOff(): void
    {
        [$testType, $path, $idKey] = ['vl', '/vl/requests/add-vl-request-helper.php', 'vlSampleId'];
        self::assertSame('', self::scriptsAfterSaving($testType, $path, $idKey, ['printBarCode' => 'on'], 'off'));
        self::assertArrayNotHasKey('barcodeLabels', $_SESSION);
    }

    /** Two tabs save before either next page opens. */
    #[RunInSeparateProcess]
    public function testEachPagePrintsTheLabelOfItsOwnSave(): void
    {
        self::scriptsAfterSaving('vl', '/vl/requests/add-vl-request-helper.php', 'vlSampleId', []);
        $common = ContainerRegistry::get(CommonService::class);
        $tokens = [];
        foreach (['R-A', 'R-B'] as $code) {
            $id = self::seed('vl', self::LAB, ['remote_sample_code' => $code]);
            $tokens[$code] = $common->keepBarcodeLabel('form_vl', 'vl_sample_id', $id, 'ART-7');
        }
        $_GET = [];
        self::assertStringNotContainsString('printSavedLabel', CommonService::barcodeScripts(), 'an unrelated page');
        foreach ($tokens as $code => $token) {
            $_GET = ['label' => $token];
            self::assertStringContainsString("printSavedLabel(\"$code\"", CommonService::barcodeScripts());
        }
    }
}
