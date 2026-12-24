<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\ImportedSampleMatcher;
use App\Services\InterfacingService;
use App\Services\UserProfileSyncService;
use App\Services\UsersService;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const COUNTRY\RWANDA;
use const SAMPLE_STATUS\ACCEPTED;

/**
 * Text from an analyzer, a result file or the app never runs as HTML or script on
 * a page, and no character of it is lost.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StoredTextSafetyTest extends TestCase
{
    private const string TAG = '<img src=x onerror=probe()>';
    private const string TAG_AS_TEXT = '< img src=x onerror=probe()>';
    private const string QUOTES = 'A"B\'C\');probe();//';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_stored_text_safety_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'database' => ['db' => $database], 'modules' => ['vl' => true, 'eid' => true],
            ]);
        }
        $db = LegacyAppHarness::boot($database, array_values(array_unique([
            ...ListingSortProbe::tablesFor('/import-result/get-imported-results.php'),
            ...ListingSortProbe::tablesFor('/batch/get-batches.php'),
            'form_vl', 'form_eid', 'temp_sample_import', 'r_sample_controls', 'instrument_controls', 'instruments',
            'instrument_machines', 'test_result_attempts', 'batch_details',
        ])));
        LegacyAppHarness::seedDefaults('r_sample_status');
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->insert('roles', ['role_id' => 4, 'role_name' => 'Lab Technician', 'status' => 'active']);
        $db->insert('facility_details', ['facility_id' => 1, 'facility_name' => 'Lab', 'status' => 'active']);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testAnalyzerResultsAreStoredAsText(): void
    {
        $service = self::interfacing();
        $results = [
            'form_vl' => [self::TAG => self::TAG_AS_TEXT, '<LDL' => '< LDL', '< 20' => '< 20', '1250' => '1250'],
            // The EID import saves a result it does not know in lower case
            'form_eid' => [self::TAG => self::TAG_AS_TEXT, 'Negative' => 'negative'],
        ];
        $n = 0;
        foreach ($results as $table => $texts) {
            foreach ($texts as $sent => $stored) {
                $code = 'S' . ++$n;
                LegacyAppHarness::db()->insert($table, [
                    'unique_id' => $code, 'sample_code' => $code, 'vlsm_instance_id' => 'test', 'facility_id' => 1,
                    'lab_id' => 1, 'result_status' => 6,
                ]);
                $outcome = $service->importResult([
                    'id' => $n, 'order_id' => $code, 'test_id' => $code, 'test_type' => self::TAG,
                    'test_unit' => '', 'results' => (string) $sent, 'notes' => '', 'tested_by' => self::TAG,
                    'machine_used' => self::TAG, 'analysed_date_time' => '2026-10-01 10:00:00',
                    'result_accepted_date_time' => '2026-10-01 10:00:00', 'authorised_date_time' => null,
                ], 1);
                self::assertSame('updated', $outcome['reason']);
                $platform = $table === 'form_vl' ? 'vl_test_platform' : 'eid_test_platform';
                $row = LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE sample_code = ?", [$code]);
                self::assertSame($stored, $row['result']);
                self::assertSame(self::TAG_AS_TEXT, $row[$platform]);
                self::assertSame(self::TAG_AS_TEXT, $row['assay_name']);
            }
        }
        // The tester's name makes one user, not one for each result
        $testers = LegacyAppHarness::db()->rawQuery('SELECT user_name FROM user_details');
        self::assertSame([self::TAG_AS_TEXT], array_column($testers, 'user_name'));
    }

    #[RunInSeparateProcess]
    public function testAResultFileIsStagedAsTextAndShownAsText(): void
    {
        $db = LegacyAppHarness::db();
        $staged = ContainerRegistry::get(ImportedSampleMatcher::class)->stage('vl', [
            'module' => 'vl', 'lab_id' => 1, 'sample_code' => self::QUOTES, 'sample_type' => 'S',
            'result' => self::TAG, 'lot_number' => self::QUOTES, 'batch_code' => self::QUOTES,
            'imported_by' => $_SESSION['userId'], 'result_status' => ACCEPTED, 'temp_sample_status' => 0,
        ]);
        self::assertSame(self::QUOTES, $staged['sample_code'], 'quotes are kept');
        self::assertSame(self::TAG_AS_TEXT, $staged['result']);
        // One from before this rule, with the result still as the file had it
        $db->insert('temp_sample_import', ['result' => self::TAG] + $staged);

        [$json] = ListingSortProbe::post(
            '/import-result/get-imported-results.php',
            ListingSortProbe::FIRST_COLUMN_SORT + ['module' => 'vl']
        );

        self::assertCount(1, $json['aaData']);
        $page = self::page(implode('', $json['aaData'][0]));
        self::assertSame(0, $page->query('//img')->length);
        self::assertStringContainsString(self::TAG, $page->document->textContent);
        foreach (['sampleCode', 'batchCode'] as $name) {
            $input = $page->query("//input[@name='$name']")->item(0);
            self::assertInstanceOf(DOMElement::class, $input);
            self::assertSame(self::QUOTES, $input->getAttribute('value'));
            self::assertSame(self::QUOTES, self::textArgument($input->getAttribute('onchange')));
        }
        $status = $page->query("//select[@name='status[]']")->item(0);
        self::assertSame(self::QUOTES, self::textArgument($status->getAttribute('onchange')));
    }

    #[RunInSeparateProcess]
    public function testABatchCodeWithQuotesStaysTextInTheDeleteButton(): void
    {
        LegacyAppHarness::db()->insert('batch_details', [
            'batch_code' => self::QUOTES, 'test_type' => 'vl', 'batch_status' => 'pending', 'machine' => 1,
            'request_created_datetime' => '2026-12-01 10:00:00',
        ]);

        $sort = ListingSortProbe::FIRST_COLUMN_SORT;
        [$json] = ListingSortProbe::post('/batch/get-batches.php', $sort + ['type' => 'vl']);

        $page = self::page(implode('', $json['aaData'][0]));
        $button = $page->query("//a[contains(@onclick, 'deleteBatchCode')]")->item(0);
        self::assertInstanceOf(DOMElement::class, $button);
        self::assertSame(self::QUOTES, self::textArgument($button->getAttribute('onclick')));
        self::assertStringContainsString(self::QUOTES, $page->document->textContent);
    }

    #[RunInSeparateProcess]
    public function testAProfileFromTheAppIsStoredAsText(): void
    {
        $profiles = ContainerRegistry::get(UserProfileSyncService::class);
        $names = [self::TAG => self::TAG_AS_TEXT, "Ann O'Brien & \"Co\"" => "Ann O'Brien & \"Co\""];
        foreach ($names as $sent => $stored) {
            $saved = $profiles->receive(['userId' => 'u-9', 'userName' => $sent, 'phoneNo' => self::TAG], 1);
            $user = LegacyAppHarness::db()->rawQueryOne(
                'SELECT user_name, phone_number FROM user_details WHERE user_id = ?',
                [$saved['userId']]
            );
            self::assertSame($stored, $user['user_name']);
            self::assertSame(self::TAG_AS_TEXT, $user['phone_number']);
        }
    }

    #[RunInSeparateProcess]
    public function testWhatFindsARecordStaysAsSent(): void
    {
        $db = LegacyAppHarness::db();
        foreach (['A<B' => 1, 'A< B' => 2] as $code => $id) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => $code, 'vlsm_instance_id' => 'test',
                'facility_id' => 1, 'lab_id' => 1, 'result_status' => 6,
            ]);
            $user = ['user_id' => "U$code", 'user_name' => "User $id", 'testing_lab_id' => 1];
            $db->insert('user_details', $user + ['interface_user_name' => json_encode(["tech$code"])]);
        }

        $staged = ContainerRegistry::get(ImportedSampleMatcher::class)->stage('vl', [
            'sample_code' => 'A<B', 'lab_id' => 1, 'result' => '<LDL', 'sample_type' => 'QC<A',
            'result_reviewed_by' => 'UA<B',
        ]);
        self::assertSame(['A<B', '< LDL'], [$staged['sample_code'], $staged['result']]);
        self::assertSame(['QC<A', 'UA<B'], [$staged['sample_type'], $staged['result_reviewed_by']]);
        self::assertSame(1, (int) $staged['matched_sample_id']);

        $users = ContainerRegistry::get(UsersService::class);
        self::assertSame('UA<B', $users->getOrCreateUser('techA<B', labId: 1));

        $outcome = self::interfacing()->importResult([
            'id' => 1, 'order_id' => 'A<B', 'test_id' => 'A<B', 'test_type' => 'HIV VL', 'test_unit' => '',
            'results' => '1250', 'notes' => '', 'tested_by' => 'techA<B', 'machine_used' => 'Analyzer',
            'analysed_date_time' => '2026-10-01 10:00:00', 'result_accepted_date_time' => '2026-10-01 10:00:00',
            'authorised_date_time' => null,
        ], 1);
        self::assertSame('updated', $outcome['reason']);
        $testers = $db->rawQuery('SELECT tested_by FROM form_vl ORDER BY vl_sample_id');
        self::assertSame(['UA<B', null], array_column($testers, 'tested_by'));

        // No user can have this ID now. It is refused, not cut down to another user's.
        $before = $db->rawQuery('SELECT * FROM user_details ORDER BY user_id');
        try {
            ContainerRegistry::get(UserProfileSyncService::class)
                ->receive(['userId' => 'UA<B', 'userName' => 'New name'], 1);
            self::fail('a malformed ID was taken');
        } catch (\InvalidArgumentException) {
            self::assertSame($before, $db->rawQuery('SELECT * FROM user_details ORDER BY user_id'));
        }
    }

    private static function interfacing(): InterfacingService
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        $modules = ['vl_sample_id' => 'form_vl', 'eid_id' => 'form_eid'];
        $reflection->getProperty('activeModules')->setValue($service, $modules);
        $reflection->getProperty('formId')->setValue($service, RWANDA);
        $reflection->getProperty('autoApprove')->setValue($service, false);
        return $service;
    }

    private static function page(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOERROR);
        return new DOMXPath($document);
    }

    /** The one JSON string a handler passes on, read as the browser reads it. */
    private static function textArgument(string $handler): string
    {
        self::assertSame(1, preg_match_all('/"(?:[^"\\\\]|\\\\.)*"/', $handler, $found), $handler);
        // Nothing of the text is left outside its string
        self::assertStringNotContainsString('probe', str_replace($found[0][0], '', $handler));
        return (string) json_decode($found[0][0]);
    }
}
