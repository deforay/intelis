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
            'lab_report_signatories',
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
    public function testAUsersLoginRolePasswordAndStatusStayTheLabs(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'u-1', 'user_name' => 'Old', 'login_id' => 'lab-login', 'password' => 'lab-hash',
            'role_id' => 4, 'status' => 'active',
        ]);

        self::write('user_details', [
            'user_id' => 'u-1', 'user_name' => 'New', 'login_id' => 'sts-login', 'password' => 'sts-hash',
            'role_id' => 1, 'status' => 'inactive',
        ], 'user_id');

        $row = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-1'");
        self::assertSame('New', $row['user_name']);
        self::assertSame('lab-login', $row['login_id']);
        self::assertSame('lab-hash', $row['password']);
        self::assertSame(4, (int) $row['role_id']);
        self::assertSame('active', $row['status']);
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
}
