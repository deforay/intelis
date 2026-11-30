<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\TestRequestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REFERRED;

/**
 * A session acting as one lab (cloud-LIS) prints only its own manifests.
 *
 * The prints read samples and manifests by id alone, so an operator of one lab
 * could print another lab's manifest, with patient names decrypted, and the
 * print recorded itself and marked the manifest dispatched. The helper methods
 * are tested elsewhere; this drives the prints, so a print that stops applying
 * them fails here.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test that drives a page runs in its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ManifestPrintScopeTest extends TestCase
{
    private const DATABASE = 'intelis_manifest_print_scope_test';

    private const OWN_LAB = 5;
    private const OTHER_LAB = 6;
    private const THIRD_LAB = 7;

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'activity_log',
        'roles', 'user_details', 'facility_details', 'geographical_divisions',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
        'form_tb', 'tb_tests', 'r_tb_sample_type', 'specimen_manifests',
        'form_eid', 'form_covid19', 'form_hepatitis', 'form_cd4', 'r_cd4_sample_types',
        'r_test_types', 'form_generic', 'generic_test_results',
    ];

    /** The collection manifest prints: page => [module, the table it reads]. */
    private const COLLECTION_PRINTS = [
        '/specimen-referral-manifest/generateVLManifest.php' => ['vl', 'form_vl'],
        '/specimen-referral-manifest/generateEIDManifest.php' => ['eid', 'form_eid'],
        '/specimen-referral-manifest/generateCovid19Manifest.php' => ['covid19', 'form_covid19'],
        '/specimen-referral-manifest/generateHepatitisManifest.php' => ['hepatitis', 'form_hepatitis'],
        '/specimen-referral-manifest/generateTBManifest.php' => ['tb', 'form_tb'],
        '/specimen-referral-manifest/generateCD4Manifest.php' => ['cd4', 'form_cd4'],
        '/specimen-referral-manifest/generateGenericManifest.php' => ['generic-tests', 'form_generic'],
    ];

    /** The referral manifest prints, which read samples by referral manifest code. */
    private const REFERRAL_PRINTS = [
        '/tb/results/pdf/generate-generic-manifest.php' => ['tb', 'form_tb'],
        '/generic-tests/results/pdf/generate-generic-manifest.php' => ['generic-tests', 'form_generic'],
    ];

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function collectionPrints(): iterable
    {
        foreach (self::COLLECTION_PRINTS as $path => [$module, $table]) {
            yield basename($path) => [$path, $module, $table];
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function referralPrints(): iterable
    {
        foreach (self::REFERRAL_PRINTS as $path => [$module, $table]) {
            yield $module => [$path, $module, $table];
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('collectionPrints')]
    public function testEachPrintPrintsItsOwnLabsManifest(string $path, string $module, string $table): void
    {
        $this->boot();
        $manifest = $this->manifest('M-OWN', self::OWN_LAB, $module);
        $this->sampleIn($table, 'A1', ['lab_id' => self::OWN_LAB, 'sample_package_id' => $manifest,
            'sample_package_code' => 'M-OWN']);

        $output = $this->print($path, base64_encode((string) $manifest));

        self::assertNotSame('', $output);
        self::assertNotNull($this->manifestRow($manifest)['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    #[DataProvider('collectionPrints')]
    public function testEachPrintRefusesAnotherLabsManifest(string $path, string $module, string $table): void
    {
        $this->boot();
        $manifest = $this->manifest('M-OTHER', self::OTHER_LAB, $module);
        $this->sampleIn($table, 'B1', ['lab_id' => self::OTHER_LAB, 'sample_package_id' => $manifest,
            'sample_package_code' => 'M-OTHER']);

        $output = $this->print($path, base64_encode((string) $manifest));

        self::assertSame('', $output, 'nothing of the other lab is printed');
        $row = $this->manifestRow($manifest);
        self::assertSame(TestRequestsService::MANIFEST_PENDING, $row['manifest_status'], 'not marked dispatched');
        self::assertNull($row['manifest_print_history'], 'no print recorded');
    }

    /**
     * A manifest the lab may print can still hold a sample of another lab, for
     * example one moved after it was packed. The print lists only the lab's own
     * sample. The refusal tests cannot see this: they refuse the whole manifest.
     */
    #[RunInSeparateProcess]
    #[DataProvider('collectionPrints')]
    public function testEachPrintLeavesOutAnotherLabsSample(string $path, string $module, string $table): void
    {
        $this->boot();
        $manifest = $this->manifest('M-MIX', self::OWN_LAB, $module);
        $this->sampleIn($table, 'OWN7', ['lab_id' => self::OWN_LAB, 'sample_package_id' => $manifest,
            'sample_package_code' => 'M-MIX']);
        $this->sampleIn($table, 'FOREIGN8', ['lab_id' => self::OTHER_LAB, 'sample_package_id' => $manifest,
            'sample_package_code' => 'M-MIX']);

        $text = $this->printedText($path, base64_encode((string) $manifest));

        self::assertMatchesRegularExpression('/[SR]-OWN7/', $text, 'the lab\'s own sample is printed');
        self::assertStringNotContainsString('FOREIGN8', $text, 'the other lab\'s sample is not printed');
    }

    /** A referral the lab receives lists only the samples referred to or by this lab. */
    #[RunInSeparateProcess]
    #[DataProvider('referralPrints')]
    public function testEachReferralPrintLeavesOutASampleBetweenOtherLabs(
        string $path,
        string $module,
        string $table
    ): void {
        $this->boot();
        $this->manifest('REF-MIX', self::OWN_LAB, $module, 'referral');
        $this->sampleIn($table, 'OWN7', ['lab_id' => self::OTHER_LAB, 'referred_by_lab_id' => self::OTHER_LAB,
            'referred_to_lab_id' => self::OWN_LAB, 'referral_manifest_code' => 'REF-MIX',
            'result_status' => REFERRED]);
        $this->sampleIn($table, 'FOREIGN8', ['lab_id' => self::OTHER_LAB, 'referred_by_lab_id' => self::OTHER_LAB,
            'referred_to_lab_id' => self::THIRD_LAB, 'referral_manifest_code' => 'REF-MIX',
            'result_status' => REFERRED]);

        $text = $this->printedText($path, base64_encode('REF-MIX'));

        self::assertMatchesRegularExpression('/[SR]-OWN7/', $text, 'the sample referred to this lab is printed');
        self::assertStringNotContainsString('FOREIGN8', $text, 'a sample between two other labs is not printed');
    }

    /** A lab prints a referral it receives. */
    #[RunInSeparateProcess]
    #[DataProvider('referralPrints')]
    public function testEachReferralPrintPrintsAReferralTheLabReceives(
        string $path,
        string $module,
        string $table
    ): void {
        $this->boot();
        $manifest = $this->manifest('REF-IN', self::OWN_LAB, $module, 'referral');
        $this->sampleIn($table, 'R1', ['lab_id' => self::OTHER_LAB, 'referred_by_lab_id' => self::OTHER_LAB,
            'referred_to_lab_id' => self::OWN_LAB, 'referral_manifest_code' => 'REF-IN',
            'result_status' => REFERRED]);

        $output = $this->print($path, base64_encode('REF-IN'));

        self::assertNotSame('', $output);
        self::assertNotNull($this->manifestRow($manifest)['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    #[DataProvider('referralPrints')]
    public function testEachReferralPrintRefusesAReferralBetweenOtherLabs(
        string $path,
        string $module,
        string $table
    ): void {
        $this->boot();
        $manifest = $this->manifest('REF-OTHER', self::THIRD_LAB, $module, 'referral');
        $this->sampleIn($table, 'R2', ['lab_id' => self::OTHER_LAB, 'referred_by_lab_id' => self::OTHER_LAB,
            'referred_to_lab_id' => self::THIRD_LAB, 'referral_manifest_code' => 'REF-OTHER',
            'result_status' => REFERRED]);

        $output = $this->print($path, base64_encode('REF-OTHER'));

        self::assertSame('', $output);
        $row = $this->manifestRow($manifest);
        self::assertSame(TestRequestsService::MANIFEST_PENDING, $row['manifest_status']);
        self::assertNull($row['manifest_print_history']);
    }

    /**
     * The control for the refusals below: without it, a print that fails for any
     * other reason would pass them too.
     */
    #[RunInSeparateProcess]
    public function testALabPrintsItsOwnManifest(): void
    {
        $this->boot();
        $manifest = $this->manifest('M-OWN', self::OWN_LAB, 'vl');
        $this->vlSample('A1', self::OWN_LAB, $manifest, 'M-OWN');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode((string) $manifest));

        self::assertNotSame('', $output);
        self::assertNotNull($this->manifestRow($manifest)['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testALabCannotPrintAnotherLabsManifest(): void
    {
        $this->boot();
        $manifest = $this->manifest('M-OTHER', self::OTHER_LAB, 'vl');
        $this->vlSample('B1', self::OTHER_LAB, $manifest, 'M-OTHER');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode((string) $manifest));

        self::assertSame('', $output);
        $row = $this->manifestRow($manifest);
        self::assertSame(TestRequestsService::MANIFEST_PENDING, $row['manifest_status']);
        self::assertNull($row['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testALabCannotPrintAnUnboundManifestOfAnotherLabsSamples(): void
    {
        $this->boot();
        $manifest = $this->manifest('M-UNBOUND', null, 'vl');
        $this->vlSample('C1', self::OTHER_LAB, $manifest, 'M-UNBOUND');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode((string) $manifest));

        self::assertSame('', $output);
        $row = $this->manifestRow($manifest);
        self::assertSame(TestRequestsService::MANIFEST_PENDING, $row['manifest_status']);
        self::assertNull($row['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testALabPrintsAnUnboundManifestHoldingItsOwnSample(): void
    {
        $this->boot();
        $manifest = $this->manifest('M-SHARED', null, 'vl');
        $this->vlSample('D1', self::OWN_LAB, $manifest, 'M-SHARED');
        $this->vlSample('D2', self::OTHER_LAB, $manifest, 'M-SHARED');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode((string) $manifest));

        self::assertNotSame('', $output);
        self::assertNotNull($this->manifestRow($manifest)['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testListingAnotherLabsManifestBesideItsOwnDoesNotPrintIt(): void
    {
        $this->boot();
        $own = $this->manifest('M-OWN-2', self::OWN_LAB, 'vl');
        $this->vlSample('E1', self::OWN_LAB, $own, 'M-OWN-2');
        $other = $this->manifest('M-OTHER-2', self::OTHER_LAB, 'vl');
        $this->vlSample('E2', self::OTHER_LAB, $other, 'M-OTHER-2');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode("$own,$other"));

        self::assertSame('', $output);
        self::assertNull($this->manifestRow($own)['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testAPrintOfSeveralManifestsRecordsEachOfThem(): void
    {
        $this->boot();
        $first = $this->manifest('M-FIRST', self::OWN_LAB, 'vl');
        $this->vlSample('F1', self::OWN_LAB, $first, 'M-FIRST');
        $second = $this->manifest('M-SECOND', self::OWN_LAB, 'vl');
        $this->vlSample('F2', self::OWN_LAB, $second, 'M-SECOND');

        $output = $this->print('/specimen-referral-manifest/generateVLManifest.php', base64_encode("$first,$second"));

        self::assertNotSame('', $output);
        foreach ([$first, $second] as $manifest) {
            $row = $this->manifestRow($manifest);
            self::assertCount(1, json_decode((string) $row['manifest_print_history'], true), "manifest $manifest");
            self::assertSame(TestRequestsService::MANIFEST_DISPATCHED, $row['manifest_status'], "manifest $manifest");
        }
    }

    private function boot(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        LegacyAppHarness::addMigrationColumns('5.7.80', ['specimen_manifests']);
        // The settings a print reads for its header.
        foreach (['logo' => '', 'header' => 'Test Lab', 'vl_form' => '0'] as $name => $value) {
            $db->insert('global_config', ['display_name' => $name, 'name' => $name, 'value' => $value]);
        }
        foreach ([RECEIVED_AT_CLINIC => 'Received at Clinic', REFERRED => 'Referred'] as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name, 'status' => 'active']);
        }
        foreach ([self::OWN_LAB, self::OTHER_LAB, self::THIRD_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        $db->insert('r_test_types', [
            'test_type_id' => 1, 'test_standard_name' => 'Example test', 'test_generic_name' => 'Example test',
            'test_short_code' => 'EXT', 'test_status' => 'active',
        ]);

        // A lab operator on a LIS: the session that is scoped to one lab.
        LegacyAppHarness::withSession(['labId' => self::OWN_LAB, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function print(string $path, string $id): string
    {
        $request = LegacyAppHarness::withPost(['id' => $id], $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return trim((string) $handler->handle($request)->getBody());
    }

    /** The text of the PDF a print saved. The print answers with the file name. */
    private function printedText(string $path, string $id): string
    {
        exec('command -v pdftotext', $found, $status);
        if ($status !== 0) {
            self::markTestSkipped('Install poppler (pdftotext) to read the printed manifest.');
        }
        $file = VAR_TEMP_PATH . '/sample-manifests/' . basename($this->print($path, $id));
        self::assertFileExists($file, 'the print saved its PDF');
        $text = PdfFingerprint::plainText((string) file_get_contents($file));
        unlink($file);
        return $text;
    }

    private function manifest(string $code, ?int $lab, string $module, string $type = 'collection'): int
    {
        LegacyAppHarness::db()->insert('specimen_manifests', [
            'manifest_code' => $code,
            'manifest_status' => TestRequestsService::MANIFEST_PENDING,
            'manifest_type' => $type,
            'module' => $module,
            'lab_id' => $lab,
            'added_by' => '1',
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function vlSample(string $code, int $lab, int $manifestId, string $manifestCode): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => 'uid-' . $code,
            'sample_code' => 'S-' . $code,
            'remote_sample_code' => 'R-' . $code,
            'facility_id' => 11,
            'lab_id' => $lab,
            'sample_package_id' => $manifestId,
            'sample_package_code' => $manifestCode,
            'result_status' => RECEIVED_AT_CLINIC,
            'sample_collection_date' => '2026-09-01 10:00:00',
        ]);
    }

    /** @param array<string, mixed> $columns */
    private function sampleIn(string $table, string $code, array $columns): void
    {
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => "uid-$table-$code",
            'sample_code' => "S-$code",
            'remote_sample_code' => "R-$code",
            'facility_id' => 11,
            'result_status' => RECEIVED_AT_CLINIC,
            'sample_collection_date' => '2026-09-01 10:00:00',
        ];
        if ($table === 'form_generic') {
            $row += ['test_type' => 1, 'request_created_by' => '1'];
        }
        LegacyAppHarness::db()->insert($table, $row);
    }

    /** @return array<string, mixed> */
    private function manifestRow(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM specimen_manifests WHERE manifest_id = ?', [$id]);
    }
}
