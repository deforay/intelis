<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\StsMetadataWriter;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A lab writing the metadata it pulls from the STS (sts-metadata-receiver.php).
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsMetadataWriterTest extends TestCase
{
    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): mixed
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_sts_metadata_writer_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 'roles', 'user_details', 'facility_details',
            'lab_report_signatories', 'health_facilities', 'testing_labs',
        ]);
        $this->booted = true;
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status) VALUES
            (1, 'Admin', 'AD', 'active'), (4, 'Lab Tech', 'LT', 'active')");
        return $db;
    }

    private static function write(string $table, mixed $row, string $primaryKey): ?array
    {
        $fields = ContainerRegistry::get(CommonService::class)->getTableFieldsAsArray($table);
        return ContainerRegistry::get(StsMetadataWriter::class)->upsertRow($table, $row, $fields, $primaryKey);
    }

    #[RunInSeparateProcess]
    public function testAFacilityIsAddedThenUpdatedFromTheSts(): void
    {
        $db = $this->boot();
        $facility = ['facility_id' => 10, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active'];

        self::write('facility_details', $facility, 'facility_id');
        self::write('facility_details', ['facility_name' => 'Clinic Ten'] + $facility, 'facility_id');

        $rows = $db->rawQuery('SELECT facility_id, facility_name FROM facility_details');
        self::assertCount(1, $rows);
        self::assertSame('Clinic Ten', $rows[0]['facility_name']);
    }

    #[RunInSeparateProcess]
    public function testColumnsTheStsDoesNotSendAreLeftAlone(): void
    {
        $db = $this->boot();
        $db->insert('facility_details', [
            'facility_id' => 10, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
            'facility_emails' => 'lab@clinic.test',
        ]);

        // The STS runs an older release than the lab: no facility_emails column.
        self::write('facility_details', [
            'facility_id' => 10, 'facility_name' => 'Clinic Ten', 'facility_type' => 1, 'status' => 'active',
        ], 'facility_id');

        $row = $db->rawQueryOne('SELECT * FROM facility_details WHERE facility_id = 10');
        self::assertSame('Clinic Ten', $row['facility_name']);
        self::assertSame('lab@clinic.test', $row['facility_emails']);
    }

    #[RunInSeparateProcess]
    public function testHowAUserSignsInStaysTheLabs(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'u-1', 'user_name' => 'Old', 'login_id' => 'lab-login', 'password' => 'lab-hash',
            'role_id' => 4, 'status' => 'active', 'api_token' => 'lab-token',
            'api_token_generated_datetime' => '2026-11-01 09:00:00', 'api_token_exipiration_days' => 30,
            'force_password_reset' => 1, 'app_access' => 'yes', 'api_integration_account' => 'yes',
            'api_token_previous' => 'lab-previous', 'api_token_previous_until' => '2026-12-20 09:00:00',
            'api_token_previous_last_used' => '2026-12-19 09:00:00',
        ]);

        // An STS from before December 2026 still sends a user's API token and app access.
        self::write('user_details', [
            'user_id' => 'u-1', 'user_name' => 'New', 'login_id' => 'sts-login', 'password' => 'sts-hash',
            'role_id' => 1, 'status' => 'inactive', 'api_token' => 'sts-token',
            'api_token_generated_datetime' => '2026-12-01 09:00:00', 'api_token_exipiration_days' => 0,
            'force_password_reset' => 0, 'app_access' => 'no', 'api_integration_account' => 'no',
            'api_token_previous' => 'sts-previous', 'api_token_previous_until' => null,
            'api_token_previous_last_used' => null,
        ], 'user_id');

        $row = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-1'");
        self::assertSame('New', $row['user_name']);
        self::assertSame('lab-login', $row['login_id']);
        self::assertSame('lab-hash', $row['password']);
        self::assertSame(4, (int) $row['role_id']);
        self::assertSame('active', $row['status']);
        self::assertSame('lab-token', $row['api_token'], "the lab's API clients keep their token");
        self::assertSame('2026-11-01 09:00:00', $row['api_token_generated_datetime']);
        self::assertSame('lab-previous', $row['api_token_previous'], "the lab's phones keep their token before");
        self::assertSame('2026-12-20 09:00:00', $row['api_token_previous_until']);
        self::assertSame('2026-12-19 09:00:00', $row['api_token_previous_last_used']);
        self::assertSame(30, (int) $row['api_token_exipiration_days']);
        self::assertSame(1, (int) $row['force_password_reset'], "the lab's forced reset stays");
        self::assertSame('yes', $row['app_access']);
        self::assertSame('yes', $row['api_integration_account']);
    }

    #[RunInSeparateProcess]
    public function testARowThatIsNotOneIsSkipped(): void
    {
        $db = $this->boot();

        self::assertNull(self::write('facility_details', null, 'facility_id'));
        self::assertNull(self::write('facility_details', 'junk', 'facility_id'));
        self::assertNull(self::write('facility_details', ['not_a_column' => 1], 'facility_id'));
        self::assertSame([], $db->rawQuery('SELECT * FROM facility_details'));
    }

    /**
     * The receiver cleared a lab's signatories for every row the STS sent, so a
     * lab kept only its last one. A signatory whose image did not download was
     * also dropped from reports, name and designation included.
     */
    #[RunInSeparateProcess]
    public function testEverySignatoryOfALabIsKept(): void
    {
        $db = $this->boot();
        foreach ([1, 2, 3] as $id) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Lab $id", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('lab_report_signatories', ['name_of_signatory' => 'Old A', 'lab_id' => 1]);
        $db->insert('lab_report_signatories', ['name_of_signatory' => 'Other lab', 'lab_id' => 3]);

        $uploads = sys_get_temp_dir() . '/intelis-signatures-' . bin2hex(random_bytes(4));
        mkdir("$uploads/labs/1/signatures", 0777, true);
        file_put_contents("$uploads/labs/1/signatures/old.png", 'old');

        $downloaded = [];
        $saved = ContainerRegistry::get(StsMetadataWriter::class)->replaceSignatories(
            [
                ['signatory_id' => 7, 'name_of_signatory' => 'A', 'signature' => 'a.png', 'lab_id' => 1],
                ['signatory_id' => 8, 'name_of_signatory' => 'B', 'signature' => 'b.png', 'lab_id' => 1],
                ['signatory_id' => 9, 'name_of_signatory' => 'C', 'signature' => 'gone.png', 'lab_id' => 1],
                ['signatory_id' => 10, 'name_of_signatory' => 'D', 'signature' => '', 'lab_id' => 2],
            ],
            $uploads,
            static function (int $labId, string $signature, string $folder) use (&$downloaded): void {
                $downloaded[] = "$labId/$signature";
                if ($signature !== 'gone.png') {
                    file_put_contents("$folder/$signature", 'image');
                }
            }
        );

        $rows = $db->rawQuery(
            'SELECT lab_id, name_of_signatory FROM lab_report_signatories ORDER BY lab_id, name_of_signatory'
        );
        $files = array_map('basename', glob("$uploads/labs/1/signatures/*") ?: []);
        array_map('unlink', glob("$uploads/labs/*/signatures/*") ?: []);
        foreach ([1, 2] as $id) {
            if (is_dir("$uploads/labs/$id/signatures")) {
                rmdir("$uploads/labs/$id/signatures");
                rmdir("$uploads/labs/$id");
            }
        }
        rmdir("$uploads/labs");
        rmdir($uploads);

        self::assertSame(4, $saved);
        self::assertSame([
            ['lab_id' => 1, 'name_of_signatory' => 'A'],
            ['lab_id' => 1, 'name_of_signatory' => 'B'],
            ['lab_id' => 1, 'name_of_signatory' => 'C'],
            ['lab_id' => 2, 'name_of_signatory' => 'D'],
            ['lab_id' => 3, 'name_of_signatory' => 'Other lab'],
        ], array_map(
            static fn(array $r): array => [
                'lab_id' => (int) $r['lab_id'],
                'name_of_signatory' => $r['name_of_signatory'],
            ],
            $rows
        ));
        self::assertSame(['1/a.png', '1/b.png', '1/gone.png'], $downloaded);
        self::assertSame(['a.png', 'b.png'], $files);
    }

    /** The signature name comes from the STS and becomes a path. */
    #[RunInSeparateProcess]
    public function testASignatureNameCannotLeaveTheSignaturesFolder(): void
    {
        $db = $this->boot();
        $db->insert('facility_details', [
            'facility_id' => 1, 'facility_name' => 'Lab 1', 'facility_type' => 2, 'status' => 'active',
        ]);
        $uploads = sys_get_temp_dir() . '/intelis-signatures-' . bin2hex(random_bytes(4));

        $downloaded = [];
        $saved = ContainerRegistry::get(StsMetadataWriter::class)->replaceSignatories(
            [
                ['name_of_signatory' => 'A', 'signature' => '../../x.png', 'lab_id' => 1],
                ['name_of_signatory' => 'B', 'signature' => '..', 'lab_id' => 1],
                ['name_of_signatory' => 'C', 'signature' => '/', 'lab_id' => 1],
            ],
            $uploads,
            static function (int $labId, string $signature, string $folder) use (&$downloaded): void {
                $downloaded[] = [$signature, $folder];
            }
        );

        $rows = $db->rawQuery('SELECT name_of_signatory, signature FROM lab_report_signatories');
        rmdir("$uploads/labs/1/signatures");
        rmdir("$uploads/labs/1");
        rmdir("$uploads/labs");
        rmdir($uploads);

        self::assertSame(1, $saved);
        self::assertSame([['x.png', "$uploads/labs/1/signatures"]], $downloaded);
        self::assertSame([['name_of_signatory' => 'A', 'signature' => 'x.png']], $rows);
    }

    /**
     * Runs a download as ApiService::downloadFile() would save it: the file is
     * written at the local path. Returns what was asked for and what was saved,
     * relative to the uploads folder, and removes the folder.
     *
     * @return array{calls: list<array{string, string, list<string>, string, bool}>, files: list<string>}
     */
    private static function downloadInto(callable $run): array
    {
        $root = sys_get_temp_dir() . '/intelis-sts-files-' . bin2hex(random_bytes(4));
        $uploads = "$root/uploads";
        mkdir($uploads, 0777, true);
        $calls = [];
        $relative = static fn(string $path): string => substr($path, strlen($root) + 1);
        $download = static function (
            string $url,
            string $localPath,
            array $types,
            string $folder,
            bool $image
        ) use (
            &$calls,
            $relative
        ): void {
            $calls[] = [$url, $relative($localPath), $types, $relative($folder), $image];
            file_put_contents($localPath, 'file');
        };
        $run($uploads, $download);

        $files = [];
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                $files[] = substr($item->getPathname(), strlen($root) + 1);
                unlink($item->getPathname());
            }
        }
        rmdir($root);
        sort($files);
        return ['calls' => $calls, 'files' => $files];
    }

    public function testAFileNameFromTheStsIsReducedToAPlainFileName(): void
    {
        self::assertSame('x.png', StsMetadataWriter::plainFileName('../../x.png'));
        self::assertSame('x.php', StsMetadataWriter::plainFileName('..\\..\\x.php'));
        self::assertSame('logo.png', StsMetadataWriter::plainFileName('logo.png'));
        self::assertSame('5', StsMetadataWriter::plainFileName(5));
        foreach (['', '.', '..', '/', '../', "a\0.png", null, [], 1.5] as $name) {
            self::assertNull(StsMetadataWriter::plainFileName($name), var_export($name, true));
        }
    }

    /** The logo and template names come from the STS and become paths. */
    public function testAFacilitysFilesCannotLeaveTheirFolders(): void
    {
        $result = self::downloadInto(static function (string $uploads, callable $download): void {
            StsMetadataWriter::downloadFacilityFiles([
                'facility_id' => 7,
                'facility_logo' => '../../x.png',
                'facility_attributes' => json_encode(['report_template' => '../../x.php']),
            ], $uploads, 'https://sts.test', $download);
        });

        self::assertSame([
            [
                'https://sts.test/uploads/facility-logo/7/actual-x.png',
                'uploads/facility-logo/7/actual-x.png',
                [],
                'uploads/facility-logo/7',
                true,
            ],
            [
                'https://sts.test/uploads/facility-logo/7/x.png',
                'uploads/facility-logo/7/x.png',
                [],
                'uploads/facility-logo/7',
                true,
            ],
            [
                'https://sts.test/uploads/labs/7/report-template/x.php',
                'uploads/labs/7/report-template/x.php',
                ['pdf'],
                'uploads/labs/7/report-template',
                false,
            ],
        ], $result['calls']);
        self::assertSame([
            'uploads/facility-logo/7/actual-x.png',
            'uploads/facility-logo/7/x.png',
            'uploads/labs/7/report-template/x.php',
        ], $result['files']);
    }

    public function testAFacilitysFilesWithPlainNamesAreSaved(): void
    {
        $result = self::downloadInto(static function (string $uploads, callable $download): void {
            StsMetadataWriter::downloadFacilityFiles([
                'facility_id' => '7',
                'facility_logo' => 'logo.png',
                'facility_attributes' => json_encode(['report_template' => 'template.pdf']),
            ], $uploads, 'https://sts.test', $download);
        });

        self::assertSame([
            'uploads/facility-logo/7/actual-logo.png',
            'uploads/facility-logo/7/logo.png',
            'uploads/labs/7/report-template/template.pdf',
        ], $result['files']);
    }

    public function testAFacilityWithNoUsableNamesDownloadsNothing(): void
    {
        $result = self::downloadInto(static function (string $uploads, callable $download): void {
            StsMetadataWriter::downloadFacilityFiles([
                'facility_id' => 7, 'facility_logo' => '..', 'facility_attributes' => '{"report_template":"/"}',
            ], $uploads, 'https://sts.test', $download);
            StsMetadataWriter::downloadFacilityFiles([
                'facility_id' => '../7', 'facility_logo' => 'logo.png',
            ], $uploads, 'https://sts.test', $download);
            StsMetadataWriter::downloadFacilityFiles(['facility_id' => 7], $uploads, 'https://sts.test', $download);
        });

        self::assertSame([], $result['calls']);
    }

    /** global_config.report_format: the test is a folder name, the file a file name. */
    public function testReportFormatTemplatesCannotLeaveTheirFolders(): void
    {
        $result = self::downloadInto(static function (string $uploads, callable $download): void {
            StsMetadataWriter::downloadReportFormats([
                'vl' => ['file' => '../../x.php'],
                'eid' => ['file' => 'eid.pdf'],
                '..' => ['file' => 'up.pdf'],
                '../tb' => ['file' => 'tb.pdf'],
                'covid19' => ['file' => '..'],
                'hepatitis' => 'not-a-row',
            ], $uploads, 'https://sts.test', $download);
        });

        self::assertSame([
            [
                'https://sts.test/uploads/labs/report-template/vl/x.php',
                'uploads/labs/report-template/vl/x.php',
                ['pdf'],
                'uploads/labs/report-template/vl',
                false,
            ],
            [
                'https://sts.test/uploads/labs/report-template/eid/eid.pdf',
                'uploads/labs/report-template/eid/eid.pdf',
                ['pdf'],
                'uploads/labs/report-template/eid',
                false,
            ],
            [
                'https://sts.test/uploads/labs/report-template/tb/tb.pdf',
                'uploads/labs/report-template/tb/tb.pdf',
                ['pdf'],
                'uploads/labs/report-template/tb',
                false,
            ],
        ], $result['calls']);
        self::assertSame([
            'uploads/labs/report-template/eid/eid.pdf',
            'uploads/labs/report-template/tb/tb.pdf',
            'uploads/labs/report-template/vl/x.php',
        ], $result['files']);
    }

    /** @return list<string> each row of the table as test type and facility id */
    private static function mappings(string $table): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT test_type, facility_id FROM $table ORDER BY test_type, facility_id"
        );
        return array_map(static fn(array $row): string => $row['test_type'] . ':' . $row['facility_id'], $rows);
    }

    #[RunInSeparateProcess]
    public function testClearingFacilityRowsKeepsTheFacilitiesTheStsDidNotSend(): void
    {
        $db = $this->boot();
        foreach (['health_facilities', 'testing_labs'] as $table) {
            foreach ([['vl', 1], ['eid', 1], ['vl', 2], ['vl', 3]] as [$testType, $facilityId]) {
                $db->insert($table, ['test_type' => $testType, 'facility_id' => $facilityId]);
            }
        }
        $writer = ContainerRegistry::get(StsMetadataWriter::class);

        $sent = [
            ['facility_id' => 1, 'test_type' => 'vl'],
            ['facility_id' => '2'],
            ['facility_id' => null],
            ['test_type' => 'vl'],
        ];
        self::assertSame(3, $writer->clearFacilityRows('health_facilities', $sent));

        self::assertSame(['vl:3'], self::mappings('health_facilities'));
        self::assertSame(['eid:1', 'vl:1', 'vl:2', 'vl:3'], self::mappings('testing_labs'));
    }

    #[RunInSeparateProcess]
    public function testRowsWithNoFacilityIdClearNothing(): void
    {
        $db = $this->boot();
        $db->insert('testing_labs', ['test_type' => 'vl', 'facility_id' => 1]);
        $writer = ContainerRegistry::get(StsMetadataWriter::class);

        $sent = [['facility_id' => ''], ['facility_id' => null], 'x'];
        self::assertSame(0, $writer->clearFacilityRows('testing_labs', $sent));
        self::assertSame(['vl:1'], self::mappings('testing_labs'));
    }

    #[RunInSeparateProcess]
    public function testOnlyAFacilityMappingCanBeCleared(): void
    {
        $this->boot();
        $this->expectException(\InvalidArgumentException::class);
        ContainerRegistry::get(StsMetadataWriter::class)->clearFacilityRows('facility_details', [['facility_id' => 1]]);
    }
}
