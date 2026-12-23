<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Helpers\ManifestSheet;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\ReadsBarcodes;

use const COUNTRY\DRC;
use const COUNTRY\RWANDA;
use const COUNTRY\SIERRA_LEONE;

/**
 * Batch worksheets and manifests. See Tests\Support\PdfOutputTestCase.
 */
final class PdfManifestOutputTest extends PdfOutputTestCase
{
    use ReadsBarcodes;

    public static function pdfProvider(): array
    {
        return [
            'VL batch worksheet' => ['vl-batch-worksheet'],
            'VL compact batch worksheet' => ['vl-batch-worksheet-compact'],
            'VL manifest' => ['vl-manifest'],
            'EID manifest' => ['eid-manifest'],
            'TB manifest' => ['tb-manifest'],
            'CD4 manifest' => ['cd4-manifest'],
            'Hepatitis manifest' => ['hepatitis-manifest'],
            'Custom Tests manifest' => ['generic-tests-manifest'],
            'COVID-19 manifest' => ['covid-19-manifest'],
            'TB referral manifest' => ['tb-referral-manifest'],
            'Custom Tests referral manifest' => ['generic-tests-referral-manifest'],
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function manifests(): iterable
    {
        foreach (self::pdfProvider() as $case => [$name]) {
            if (str_contains($name, 'manifest')) {
                yield $case => [$name];
            }
        }
    }

    /** A scanner reads the manifest's code, then each sample's beside its own row. */
    #[RunInSeparateProcess]
    #[DataProvider('manifests')]
    public function testEveryBarcodeOnAManifestReads(string $name): void
    {
        $this->boot();
        $pdf = $this->manifestPdf($name);

        preg_match_all('/\b(?:MANIFEST|REFERRAL|R-\w+)-TEST-\d+\b/', self::pageText($pdf, 1), $printed);
        $codes = array_values(array_unique($printed[0]));
        self::assertGreaterThan(2, count($codes));
        self::assertSame($codes, self::barcodes($pdf, 1));
    }

    /** A long manifest repeats its labels on each page, and no row or barcode is lost between pages. */
    #[RunInSeparateProcess]
    public function testALongManifestReadsOnEveryPage(): void
    {
        $this->boot();
        $samples = [];
        for ($i = 1; $i <= 40; $i++) {
            $patient = $i === 7 ? '<b>A</b> & B' : "Patient $i";
            // Not in order, so a barcode on another sample's row shows
            $samples[] = [sprintf('VLRIV0926%05d', $i * 7 % 41), ['Clinic', 'District'], $patient];
        }
        $pdf = $this->sheet($samples);

        $read = [];
        $pages = PdfFingerprint::of($pdf)['pages'];
        self::assertGreaterThan(2, $pages);
        for ($page = 1; $page <= $pages; $page++) {
            $text = self::pageText($pdf, $page);
            foreach (['SAMPLE ID', 'BARCODES', 'VLR0001', "Page $page/$pages"] as $label) {
                self::assertStringContainsString($label, $text, "page $page");
            }
            array_push($read, ...array_diff(self::barcodes($pdf, $page), ['VLR0001']));
        }
        self::assertSame(array_column($samples, 0), $read);
        self::assertStringContainsString('<b>A</b> & B', self::pageText($pdf, 1), 'a value prints as text');
        self::assertStringContainsString('Signature and date', self::pageText($pdf, $pages));
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function custodyForms(): iterable
    {
        yield 'VL, Sierra Leone' => ['vl-manifest', SIERRA_LEONE, true];
        yield 'EID, Sierra Leone' => ['eid-manifest', SIERRA_LEONE, true];
        yield 'COVID-19, Sierra Leone' => ['covid-19-manifest', SIERRA_LEONE, true];
        yield 'CD4, Rwanda' => ['cd4-manifest', RWANDA, true];
        yield 'VL, Rwanda' => ['vl-manifest', RWANDA, false];
    }

    /** The chain of custody has a page of its own, before the samples. */
    #[RunInSeparateProcess]
    #[DataProvider('custodyForms')]
    public function testChainOfCustodyPrintsForItsCountry(string $name, int $form, bool $prints): void
    {
        $this->bootForm($form);
        $pdf = $this->manifestPdf($name);

        self::assertSame($prints ? 2 : 1, PdfFingerprint::of($pdf)['pages']);
        self::assertSame($prints, str_contains(self::pageText($pdf, 1), 'CHAIN OF CUSTODY'));
        self::assertSame(!$prints, str_contains(self::pageText($pdf, 1), 'SAMPLE ID'));
    }

    /** Outreach serves every district, so its samples print their own district and place. */
    #[RunInSeparateProcess]
    #[DataProvider('customTestsManifests')]
    public function testAnOutreachSamplePrintsItsDistrictAndPlace(string $name): void
    {
        $this->bootForm(RWANDA);
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => 90, 'facility_name' => 'Outreach', 'facility_type' => 1, 'status' => 'active',
            'facility_attributes' => '{"outreach":"yes"}',
        ]);
        $db->insert('geographical_divisions', ['geo_id' => 812, 'geo_name' => 'Lakeside', 'geo_parent' => '1']);
        $db->rawQuery("UPDATE form_generic
            SET facility_id = 90, collection_district_id = 812, collection_place = 'Market'");

        // Narrow columns wrap the words.
        $text = (string) preg_replace('/\s+/', '', self::pageText($this->manifestPdf($name), 1));

        self::assertStringContainsString('Outreach-Market', $text);
        self::assertStringContainsString('Lakeside', $text);
    }

    /** @return iterable<string, array{string}> */
    public static function customTestsManifests(): iterable
    {
        yield 'collection' => ['generic-tests-manifest'];
        yield 'referral' => ['generic-tests-referral-manifest'];
    }

    /** The DRC sheet has neither the child's name nor the mother's. */
    #[RunInSeparateProcess]
    public function testDrcEidManifestPrintsNoNames(): void
    {
        $this->bootForm(DRC);
        $text = self::pageText($this->manifestPdf('eid-manifest'), 1);

        self::assertStringContainsString('INF-0001', $text);
        foreach (['Child Name', 'Mother', 'Kamara'] as $name) {
            self::assertStringNotContainsString($name, $text);
        }
    }

    /** Each change to the manifest prints with its reason, who made it and when. */
    #[RunInSeparateProcess]
    public function testManifestPrintsItsChangeHistory(): void
    {
        $this->boot();
        $history = [['reason' => 'Lab closed', 'changedBy' => '1', 'date' => '2026-09-29 10:00:00']];
        LegacyAppHarness::db()->rawQuery(
            'UPDATE specimen_manifests SET manifest_change_history = ? WHERE manifest_id = 4',
            [json_encode($history)]
        );
        $text = self::pageText($this->manifestPdf('vl-manifest'), 1);

        self::assertMatchesRegularExpression('/Lab closed\s+Test User\s+29-Sep-2026/', $text);
    }

    private function bootForm(int $form): void
    {
        $this->boot();
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
    }

    /** @param list<list<string|array{string, string}>> $samples */
    private function sheet(array $samples): string
    {
        $name = ContainerRegistry::get(ManifestSheet::class)->save(
            title: 'Manifest',
            config: [],
            manifestCode: 'VLR0001',
            labName: 'Central Lab',
            columns: [['No.', 5], ['SAMPLE ID', 20], ['FACILITY', 25], ['PATIENT', 30], ['BARCODES', 20]],
            samples: $samples,
        );
        $path = VAR_TEMP_PATH . '/sample-manifests/' . $name;
        $pdf = (string) file_get_contents($path);
        unlink($path);
        return $pdf;
    }

    /** @return iterable<string, array{string, string}> */
    public static function missingPlaces(): iterable
    {
        foreach (self::manifests() as $case => [$name]) {
            yield "$case, no facility" => [$name, 'facility_id = NULL'];
            // A referred sample keeps the lab that sends it, which must not print as the destination
            $noLab = str_contains($name, 'referral') ? 'referred_to_lab_id = NULL' : 'lab_id = NULL';
            yield "$case, no lab" => [$name, $noLab];
        }
    }

    /**
     * A sample with no facility or no lab still prints, under the lab the manifest
     * goes to. The custody page keeps the count the manifest was made with.
     */
    #[RunInSeparateProcess]
    #[DataProvider('missingPlaces')]
    public function testASampleWithNoFacilityOrLabStillPrints(string $name, string $missing): void
    {
        $this->bootForm(SIERRA_LEONE);
        $db = LegacyAppHarness::db();
        $referral = str_contains($name, 'referral');
        $forms = $referral ? ['tb', 'generic'] : ['vl', 'eid', 'tb', 'cd4', 'hepatitis', 'generic', 'covid19'];
        foreach ($forms as $form) {
            $db->rawQuery("UPDATE form_$form SET $missing");
        }
        $db->rawQuery('UPDATE specimen_manifests SET number_of_samples = 9');
        // It fails when a sample is missing
        $first = self::pageText($this->manifestPdf($name), 1);

        self::assertStringContainsString($referral ? 'Reference Lab' : 'Central Lab', $first);
        if (str_contains($first, 'CHAIN OF CUSTODY')) {
            self::assertStringContainsString('Number of specimen included : 9', $first);
        }
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function emptyManifests(): iterable
    {
        yield 'VL' => ['vl', 4, 'form_vl'];
        yield 'CD4' => ['cd4', 7, 'form_cd4'];
        yield 'EID' => ['eid', 5, 'form_eid'];
    }

    /** A manifest whose samples were all taken out has no row, and counts none. */
    #[RunInSeparateProcess]
    #[DataProvider('emptyManifests')]
    public function testAnEmptyManifestCountsNoSamples(string $test, int $id, string $table): void
    {
        $this->bootForm(SIERRA_LEONE);
        LegacyAppHarness::db()->rawQuery("UPDATE $table SET sample_package_id = NULL");
        $text = self::pageText($this->manifestPdf("$test-manifest", samplesPrint: false), 1);

        self::assertMatchesRegularExpression(sprintf('/MANIFEST-TEST-%04d\s+0\b/', $id), $text);
    }
}
