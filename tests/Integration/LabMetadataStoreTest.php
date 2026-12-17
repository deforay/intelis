<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\LabMetadataService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS storing the storage, instruments and users a lab sends it
 * (remote/remote/lab-metadata-receiver.php, via LabMetadataService).
 *
 * The lab owns these rows, but the STS keeps its own say over users' logins, roles,
 * passwords and status, and a lab on an older release must not blank what it does
 * not have.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabMetadataStoreTest extends TestCase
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
        $database = TestRun::database('intelis_lab_metadata_store_test');
        // getTableFieldsAsArray() reads columns from SYSTEM_CONFIG's database.
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 'roles', 'user_details', 'instruments', 'instrument_machines',
            'instrument_controls', 'facility_details',
        ]);
        $this->booted = true;
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status) VALUES
            (1, 'Admin', 'AD', 'active'), (4, 'Lab Tech', 'LT', 'active')");
        return $db;
    }

    private static function store(array $tables, ?int $labId = null): int
    {
        $info = [];
        $keys = [
            'user_details' => 'user_id', 'instruments' => 'instrument_id',
            'instrument_machines' => 'config_machine_id', 'instrument_controls' => 'instrument_id',
        ];
        $i = 1;
        foreach ($tables as $table => $rows) {
            $info['primaryKey'][$i] = $keys[$table];
            $info['table'][$i] = $table;
            $info['data'][$i] = $rows;
            $i++;
        }
        return ContainerRegistry::get(LabMetadataService::class)->storeTables($info, $labId);
    }

    private static function labUser(string $id, array $values = []): array
    {
        return $values + [
            'user_id' => $id, 'user_name' => "User $id", 'email' => "$id@lab.test", 'login_id' => "lab-$id",
            'password' => 'lab-hash', 'role_id' => 1, 'status' => 'active',
        ];
    }

    #[RunInSeparateProcess]
    public function testAUserTheStsHasIsUpdatedButKeepsItsLoginRolePasswordAndStatus(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'u-1', 'user_name' => 'Old Name', 'login_id' => 'sts-login', 'password' => 'sts-hash',
            'role_id' => 4, 'status' => 'inactive', 'phone_number' => '0999', 'testing_lab_id' => 7,
        ]);
        $db->insert('user_details', ['user_id' => 'u-other', 'user_name' => 'Other User']);

        // The lab is on an older release: no phone_number column to send.
        self::store(['user_details' => [self::labUser('u-1', ['user_name' => 'New Name'])]], 7);

        $row = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-1'");
        self::assertSame('New Name', $row['user_name']);
        self::assertSame('sts-login', $row['login_id']);
        self::assertSame('sts-hash', $row['password']);
        self::assertSame(4, (int) $row['role_id']);
        self::assertSame('inactive', $row['status']);
        self::assertSame('0999', $row['phone_number'], 'a column the lab does not have is not blanked');
        $other = $db->rawQueryOne("SELECT user_name FROM user_details WHERE user_id = 'u-other'");
        self::assertSame('Other User', $other['user_name'], 'only the user sent is updated');
    }

    #[RunInSeparateProcess]
    public function testANewUserIsAddedWithoutTheLabsLoginOrPassword(): void
    {
        $db = $this->boot();

        self::store(['user_details' => [self::labUser('u-2')]]);

        $row = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-2'");
        self::assertSame('User u-2', $row['user_name'] ?? null);
        self::assertNull($row['login_id'], 'a lab cannot hand out a login on the STS');
        self::assertNull($row['password']);
    }

    /**
     * A lab may change a user the STS has only as a lab-sent copy, or one of
     * its own. An STS account, or another lab's user, stays as it is.
     */
    #[RunInSeparateProcess]
    public function testALabChangesOnlyItsOwnUsersOnTheSts(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'sts-admin', 'user_name' => 'STS Admin', 'login_id' => 'admin', 'role_id' => 1,
            'status' => 'active', 'api_token' => 'admin-token',
        ]);
        $db->insert('user_details', ['user_id' => 'lab-8-user', 'user_name' => 'Lab 8 User', 'testing_lab_id' => 8]);
        $db->insert('user_details', ['user_id' => 'lab-copy', 'user_name' => 'Old Copy']);
        $db->insert('user_details', [
            'user_id' => 'lab-7-account', 'user_name' => 'Lab 7 Account', 'login_id' => 'l7', 'testing_lab_id' => 7,
        ]);

        self::store(['user_details' => [
            self::labUser('sts-admin', ['user_name' => 'Renamed', 'api_token' => 'lab-chosen-token']),
            self::labUser('lab-8-user', ['user_name' => 'Renamed', 'testing_lab_id' => 7]),
            self::labUser('lab-copy', ['user_name' => 'New Copy']),
            self::labUser('lab-7-account', ['user_name' => 'Lab 7 Renamed']),
        ]], 7);

        $names = array_column(
            $db->rawQuery('SELECT user_id, user_name, testing_lab_id, api_token FROM user_details'),
            null,
            'user_id'
        );
        self::assertSame('STS Admin', $names['sts-admin']['user_name'], 'an STS account is the STS\'s own');
        self::assertSame('admin-token', $names['sts-admin']['api_token']);
        self::assertSame('Lab 8 User', $names['lab-8-user']['user_name'], "another lab's user is that lab's");
        self::assertSame(8, (int) $names['lab-8-user']['testing_lab_id']);
        self::assertSame('New Copy', $names['lab-copy']['user_name'], 'a lab-sent copy is updated');
        self::assertSame('Lab 7 Renamed', $names['lab-7-account']['user_name'], "the lab's own user is updated");
    }

    /** Whose user it is comes from the lab's token, never from the row it sends. */
    /**
     * A facility's contact is the STS's. Labs download it without its login, so
     * no lab claims it, and a lab's stale copy came back over the STS's edits.
     */
    #[RunInSeparateProcess]
    public function testALabCannotChangeAFacilitysContactOnTheSts(): void
    {
        $db = $this->boot();
        $db->insert('user_details', ['user_id' => 'contact', 'user_name' => 'New Name', 'email' => 'new@example.org']);
        $db->insert('user_details', ['user_id' => 'unclaimed', 'user_name' => 'Old']);
        $db->insert('user_details', ['user_id' => 'lab-contact', 'user_name' => 'New', 'testing_lab_id' => 7]);
        $db->rawQuery("INSERT INTO facility_details (facility_id, facility_name, facility_type, contact_person)
            VALUES (1, 'Clinic', 1, 'contact'), (2, 'Lab', 2, 'lab-contact')");

        self::store(['user_details' => [
            self::labUser('contact', ['user_name' => 'Old Name', 'email' => 'old@example.org']),
            self::labUser('unclaimed', ['user_name' => 'Renamed']),
            self::labUser('lab-contact', ['user_name' => 'Old', 'user_signature' => 'usign-lab-contact.png',
                'signature_image_content' => base64_encode("\x89PNG\r\n\x1a\nold")]),
        ]], 7);

        $names = array_column($db->rawQuery('SELECT user_id, user_name FROM user_details'), 'user_name', 'user_id');
        self::assertSame('New Name', $names['contact'], "the STS's edit stands");
        self::assertSame('New', $names['lab-contact'], "even for the lab's own user");
        self::assertFileDoesNotExist(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature'
            . DIRECTORY_SEPARATOR . 'usign-lab-contact.png', 'and its signature');

        // The write itself refuses too, for a contact made after the lab's check.
        $storeUser = \Closure::bind(
            fn(array $data, bool $stored, ?int $labId) => $this->storeUser($data, $stored, $labId),
            ContainerRegistry::get(LabMetadataService::class),
            LabMetadataService::class
        );
        $storeUser(['user_id' => 'lab-contact', 'user_name' => 'Old'], true, 7);
        $name = $db->rawQueryOne("SELECT user_name FROM user_details WHERE user_id = 'lab-contact'")['user_name'];
        self::assertSame('New', $name);
        self::assertSame('Renamed', $names['unclaimed'], 'a user no one claims is still the lab\'s to change');
    }

    /**
     * A facility may name a contact the STS has no row for. A lab that added the
     * user would choose the name, email and phone every lab gets for that contact.
     */
    #[RunInSeparateProcess]
    public function testALabCannotAddAUserAFacilityNamesAsItsContact(): void
    {
        $db = $this->boot();
        $db->rawQuery("INSERT INTO facility_details (facility_id, facility_name, facility_type, contact_person)
            VALUES (1, 'Clinic', 1, 'ghost')");

        self::store(['user_details' => [
            self::labUser('ghost', ['user_signature' => 'usign-ghost.png',
                'signature_image_content' => base64_encode("\x89PNG\r\n\x1a\nghost")]),
            self::labUser('new-user'),
        ]], 7);

        $ids = array_column($db->rawQuery('SELECT user_id FROM user_details'), 'user_id');
        self::assertNotContains('ghost', $ids, "a facility's contact is not a lab's to add");
        self::assertContains('new-user', $ids, 'a user no facility names is still added');
        self::assertFileDoesNotExist(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature'
            . DIRECTORY_SEPARATOR . 'usign-ghost.png', 'and its signature is not stored');
    }

    #[RunInSeparateProcess]
    public function testALabCannotSayWhichLabAUserBelongsTo(): void
    {
        $db = $this->boot();
        $db->insert('user_details', ['user_id' => 'lab-copy', 'user_name' => 'Copy']);

        self::store(['user_details' => [
            self::labUser('u-new', ['testing_lab_id' => 8]),
            self::labUser('lab-copy', ['testing_lab_id' => 7]),
        ]], 7);

        $labs = array_column(
            $db->rawQuery('SELECT user_id, testing_lab_id FROM user_details'),
            'testing_lab_id',
            'user_id'
        );
        self::assertSame(7, (int) $labs['u-new'], 'a user the lab adds is the lab\'s');
        self::assertNull($labs['lab-copy'], 'a lab cannot claim a user the STS has');
    }

    #[RunInSeparateProcess]
    public function testHowAUserSignsInIsNeverTakenFromALab(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'u-1', 'user_name' => 'Old Name', 'testing_lab_id' => 7, 'api_token' => 'sts-token',
            'api_token_generated_datetime' => '2026-06-01 09:00:00',
            'api_token_exipiration_days' => 30, 'force_password_reset' => 0, 'app_access' => 'no',
        ]);

        self::store(['user_details' => [
            self::labUser('u-1', [
                'api_token' => 'lab-token', 'api_token_generated_datetime' => '2026-12-01 10:00:00',
                'api_token_exipiration_days' => 0, 'force_password_reset' => 1, 'app_access' => 'yes',
            ]),
            self::labUser('u-new', ['api_token' => 'new-token', 'app_access' => 'yes']),
        ]], 7);

        $kept = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-1'");
        self::assertSame('sts-token', $kept['api_token']);
        self::assertSame('2026-06-01 09:00:00', $kept['api_token_generated_datetime'], 'the token keeps its age');
        self::assertSame(30, (int) $kept['api_token_exipiration_days']);
        self::assertSame(0, (int) $kept['force_password_reset']);
        self::assertSame('no', $kept['app_access']);
        $added = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-new'");
        self::assertNull($added['api_token'], 'a new user gets no token from the lab');
        self::assertSame('no', $added['app_access']);
    }

    #[RunInSeparateProcess]
    public function testASignatureFileAnotherUserHasIsNotReplaced(): void
    {
        $db = $this->boot();
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        // An STS row that names u-1's file, as an admin could have set it.
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-1.png', 'the admin signature');
        $db->insert('user_details', [
            'user_id' => 'sts-admin', 'user_name' => 'STS Admin', 'user_signature' => 'usign-u-1.png',
        ]);
        $png = base64_encode("\x89PNG\r\n\x1a\nforged");

        self::store(['user_details' => [self::labUser('u-1', [
            'user_signature' => 'usign-u-1.png', 'signature_image_content' => $png,
            'signature_image_filename' => 'usign-u-1.png',
        ])]], 7);

        self::assertSame('the admin signature', file_get_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-1.png'));
        $row = $db->rawQueryOne("SELECT user_signature FROM user_details WHERE user_id = 'u-1'");
        self::assertNull($row['user_signature'], "the lab's user does not point at the admin's signature");
    }

    /**
     * Two labs sending the same new user at once both find it missing. The
     * write itself checks again, so the later one does not take it over.
     */
    #[RunInSeparateProcess]
    public function testAUserAddedMeanwhileByAnotherLabIsNotTakenOver(): void
    {
        $db = $this->boot();
        // Lab 8's sync added the user after lab 7's looked for it.
        $db->insert('user_details', ['user_id' => 'u-race', 'user_name' => 'Lab 8 Name', 'testing_lab_id' => 8]);

        $service = ContainerRegistry::get(LabMetadataService::class);
        $storeUser = \Closure::bind(
            fn(array $data, bool $stored, ?int $labId) => $this->storeUser($data, $stored, $labId),
            $service,
            LabMetadataService::class
        );
        $storeUser(['user_id' => 'u-race', 'user_name' => 'Lab 7 Name', 'testing_lab_id' => 7], false, 7);

        $row = $db->rawQueryOne("SELECT user_name, testing_lab_id FROM user_details WHERE user_id = 'u-race'");
        self::assertSame('Lab 8 Name', $row['user_name']);
        self::assertSame(8, (int) $row['testing_lab_id']);
    }

    /** A second connection, as another sync or an STS admin would hold. */
    private static function otherConnection(): \mysqli
    {
        return new \mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) getenv('INTELIS_TEST_DB_PASS'),
            TestRun::database('intelis_lab_metadata_store_test'),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
    }

    /**
     * Lab 7 stores the signed-in race user inside a transaction that began
     * before $meanwhile ran on another connection.
     */
    private static function storeRaceUserAfter(mixed $db, ?array $storedAtStart, string $meanwhile): string
    {
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-race.png', 'the other signature');
        $sent = self::labUser('u-race', [
            'user_signature' => 'usign-u-race.png', 'signature_image_filename' => 'usign-u-race.png',
            'signature_image_content' => base64_encode("\x89PNG\r\n\x1a\nlab 7"),
        ]);

        $db->beginTransaction();
        // The transaction's reads now see the table as it is here.
        $db->rawQuery("SELECT user_id FROM user_details WHERE user_id = 'u-race'");
        $other = self::otherConnection();
        $other->query($meanwhile);
        $other->close();

        $service = ContainerRegistry::get(LabMetadataService::class);
        $storeLabUser = \Closure::bind(
            fn(array $data, array $row, ?array $stored, ?int $labId)
                => $this->storeLabUser($data, $row, $stored, $labId),
            $service,
            LabMetadataService::class
        );
        $data = array_diff_key($sent, ['signature_image_content' => 1, 'signature_image_filename' => 1]);
        $storeLabUser($data + ['testing_lab_id' => 7], $sent, $storedAtStart, 7);
        $db->commitTransaction();

        return (string) file_get_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-race.png');
    }

    /** The lab that lost the race to add a user leaves the winner's signature file. */
    #[RunInSeparateProcess]
    public function testALabThatLostTheRaceForAUserLeavesItsSignature(): void
    {
        $db = $this->boot();

        self::assertSame('the other signature', self::storeRaceUserAfter($db, null, "INSERT INTO user_details
            (user_id, user_name, testing_lab_id, user_signature) VALUES ('u-race', 'Lab 8', 8, 'usign-u-race.png')"));
    }

    /** An unclaimed user the STS gave a login meanwhile is the STS's, signature and all. */
    #[RunInSeparateProcess]
    public function testAUserTheStsClaimedMeanwhileKeepsItsSignature(): void
    {
        $db = $this->boot();
        $db->insert('user_details', [
            'user_id' => 'u-race', 'user_name' => 'Old', 'user_signature' => 'usign-u-race.png',
        ]);

        self::assertSame('the other signature', self::storeRaceUserAfter(
            $db,
            ['login_id' => null, 'testing_lab_id' => null],
            "UPDATE user_details SET login_id = 'sts-admin' WHERE user_id = 'u-race'"
        ));
    }

    #[RunInSeparateProcess]
    public function testAUserSignatureIsStoredUnderItsOwnNameOnly(): void
    {
        $db = $this->boot();
        $png = static fn(string $who): string => base64_encode("\x89PNG\r\n\x1a\n$who");
        $signed = static fn(string $id, string $name, string $file, string $who): array => self::labUser($id, [
            'user_signature' => $name, 'signature_image_content' => $png($who), 'signature_image_filename' => $file,
        ]);

        self::store(['user_details' => [
            $signed('u-1', 'usign-u-1.png', 'usign-u-1.png', 'u-1'),
            // The file goes under the user's name, never the name the lab gives it.
            $signed('u-2', 'usign-u-2.png', '../../usign-u-2.png', 'u-2'),
            // Not an image: not written.
            $signed('u-3', 'usign-u-3.php', 'usign-u-3.php', 'u-3'),
            // Another user's name, which that user's lab may be adding right now.
            $signed('u-4', 'usign-u-1.png', 'usign-u-1.png', 'u-4'),
            // The app drops the dot, so this name is user "ab"'s.
            $signed('a.b', 'usign-ab.png', 'usign-ab.png', 'a.b'),
            // Its own name in the row, and another's on the file.
            $signed('u-5', 'usign-u-5.png', 'usign-u-1.png', 'u-5'),
            // A path in front of its own name: no file would have that name.
            $signed('u-6', 'sub/usign-u-6.png', 'usign-u-6.png', 'u-6'),
            $signed('u-7', ' usign-u-7.png', 'usign-u-7.png', 'u-7'),
        ]], 7);

        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature';
        self::assertSame(base64_decode($png('u-1')), file_get_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-1.png'));
        self::assertFileExists($dir . DIRECTORY_SEPARATOR . 'usign-u-2.png');
        self::assertFileDoesNotExist(dirname($dir, 2) . DIRECTORY_SEPARATOR . 'usign-u-2.png');
        self::assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'usign-u-3.php');
        self::assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'usign-ab.png');
        self::assertSame(base64_decode($png('u-5')), file_get_contents($dir . DIRECTORY_SEPARATOR . 'usign-u-5.png'));
        $names = array_column(
            $db->rawQuery('SELECT user_id, user_signature FROM user_details'),
            'user_signature',
            'user_id'
        );
        self::assertSame('usign-u-1.png', $names['u-1']);
        self::assertNull($names['u-4'], "u-4 does not point at u-1's signature");
        self::assertNull($names['a.b']);
        self::assertNull($names['u-6']);
        self::assertNull($names['u-7'], 'nor a name with a space in front');
        self::assertFileDoesNotExist($dir . DIRECTORY_SEPARATOR . 'usign-u-6.png');
    }

    #[RunInSeparateProcess]
    public function testInstrumentsAreStoredAndColumnsTheLabLacksAreKept(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-1', 'machine_name' => 'Old', 'max_no_of_samples_in_a_batch' => 96,
            'lab_id' => 7, 'status' => 'active', 'additional_text' => 'kept',
        ]);

        self::store(['instruments' => [
            [
                'instrument_id' => 'i-1', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 94,
                'lab_id' => 7,
            ],
            ['instrument_id' => 'i-2', 'machine_name' => 'New', 'max_no_of_samples_in_a_batch' => 24, 'lab_id' => 7],
        ]]);

        $rows = array_column($db->rawQuery('SELECT * FROM instruments ORDER BY instrument_id'), null, 'instrument_id');
        self::assertSame('Renamed', $rows['i-1']['machine_name']);
        self::assertSame('kept', $rows['i-1']['additional_text']);
        self::assertSame('New', $rows['i-2']['machine_name']);
    }

    /** Before 5.7.78 a machine was known by config_machine_id alone. sql/init.sql has the 5.7.78 key. */
    private static function keyMachinesByIdAlone(mixed $db): void
    {
        $db->rawQuery('ALTER TABLE `instrument_machines` DROP PRIMARY KEY, ADD PRIMARY KEY (`config_machine_id`)');
    }

    private static function machine(string $instrumentId, int $id, string $name): array
    {
        return [
            'config_machine_id' => $id, 'instrument_id' => $instrumentId, 'config_machine_name' => $name,
            'file_name' => 'roche.php', 'poc_device' => 'no',
        ];
    }

    /** @return array<string, string> "instrument/id" => name */
    private static function machines(mixed $db): array
    {
        $names = [];
        foreach ($db->rawQuery('SELECT * FROM instrument_machines ORDER BY instrument_id, config_machine_id') as $r) {
            $names[$r['instrument_id'] . '/' . $r['config_machine_id']] = $r['config_machine_name'];
        }
        return $names;
    }

    #[RunInSeparateProcess]
    public function testTwoLabsWithTheSameMachineIdBothKeepTheirMachine(): void
    {
        $db = $this->boot();

        // Each lab numbers its machines from 1; instrument ids are unique.
        self::store(['instrument_machines' => [self::machine('lab-a-roche', 1, 'Roche A1')]]);
        self::store(['instrument_machines' => [
            self::machine('lab-b-abbott', 1, 'Abbott B1'), self::machine('lab-b-abbott', 2, 'Abbott B2'),
        ]]);

        self::assertSame(
            ['lab-a-roche/1' => 'Roche A1', 'lab-b-abbott/1' => 'Abbott B1', 'lab-b-abbott/2' => 'Abbott B2'],
            self::machines($db)
        );
    }

    #[RunInSeparateProcess]
    public function testAMachineIsUpdatedInPlaceAndKeepsTheLabsId(): void
    {
        $db = $this->boot();
        self::store(['instrument_machines' => [
            self::machine('i-1', 4, 'Old name'), self::machine('other-lab-i-9', 4, 'Other lab'),
        ]]);

        self::store(['instrument_machines' => [self::machine('i-1', 4, 'New name')]]);

        // Results carry the lab's id for the machine (import_machine_name), so it must not change.
        // Another lab's machine with the same id is not touched.
        self::assertSame(['i-1/4' => 'New name', 'other-lab-i-9/4' => 'Other lab'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testMachinesMissingFromABatchAreNotRemoved(): void
    {
        $db = $this->boot();
        self::store(['instrument_machines' => [self::machine('i-1', 1, 'One'), self::machine('i-1', 2, 'Two')]]);

        // A lab never deletes a machine: one left out of a batch is still there.
        self::store(['instrument_machines' => [self::machine('i-1', 2, 'Two renamed')]]);

        self::assertSame(['i-1/1' => 'One', 'i-1/2' => 'Two renamed'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testTheSameMachinesSentAgainChangeNothing(): void
    {
        $db = $this->boot();
        $batch = ['instrument_machines' => [self::machine('i-1', 1, 'One'), self::machine('i-2', 1, 'Other')]];

        // A lab sends all its machines on every run.
        self::store($batch);
        self::store($batch);
        self::store($batch);

        self::assertSame(['i-1/1' => 'One', 'i-2/1' => 'Other'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testAMachineThatCannotBeMatchedIsSkipped(): void
    {
        $db = $this->boot();

        self::store(['instrument_machines' => [
            ['instrument_id' => 'i-1', 'config_machine_name' => 'No id'],
            ['config_machine_id' => 3, 'config_machine_name' => 'No instrument'],
            ['instrument_id' => 'i-1', 'config_machine_id' => 'x', 'config_machine_name' => 'Not an id'],
            self::machine('i-1', 5, 'Good'),
        ]]);

        // Stored without an id, each resend would add another copy.
        self::assertSame(['i-1/5' => 'Good'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testBeforeTheMigrationAnotherLabsMachineIsNeverOverwritten(): void
    {
        $db = $this->boot();
        // Code updated, 5.7.78 not yet applied: the key is still config_machine_id alone.
        self::keyMachinesByIdAlone($db);
        self::store(['instrument_machines' => [self::machine('lab-a-roche', 1, 'Roche A1')]]);

        self::store(['instrument_machines' => [self::machine('lab-b-abbott', 1, 'Abbott B1')]]);

        self::assertSame(['lab-a-roche/1' => 'Roche A1'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testAnInstrumentsControlsAreReplacedNotAddedTo(): void
    {
        $db = $this->boot();
        $control = static fn(string $testType, int $n, string $instrument = 'i-1'): array => [
            'instrument_id' => $instrument, 'test_type' => $testType, 'number_of_in_house_controls' => $n,
        ];

        self::store(['instrument_controls' => [
            $control('vl', 2), $control('eid', 1), $control('vl', 5, 'i-2'),
        ]]);
        self::store(['instrument_controls' => [$control('vl', 3)]]);

        // Another instrument's controls stay.
        $rows = $db->rawQuery(
            'SELECT instrument_id, test_type, number_of_in_house_controls
               FROM instrument_controls ORDER BY instrument_id'
        );
        self::assertSame([
            ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 3],
            ['instrument_id' => 'i-2', 'test_type' => 'vl', 'number_of_in_house_controls' => 5],
        ], array_map(
            static fn(array $r): array => [
                'instrument_id' => $r['instrument_id'],
                'test_type' => $r['test_type'],
                'number_of_in_house_controls' => (int) $r['number_of_in_house_controls'],
            ],
            $rows
        ));
    }

    /** Controls the lab deleted go, and only those of the sending lab's own instruments. */
    #[RunInSeparateProcess]
    public function testControlsALabDeletedAreDeletedForItsOwnInstrumentsOnly(): void
    {
        $db = $this->boot();
        foreach (['lab-7' => 7, 'lab-7-other' => 7, 'lab-8' => 8, 'no-lab' => null] as $id => $labId) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $id, 'lab_id' => $labId, 'max_no_of_samples_in_a_batch' => 10,
            ]);
            foreach (['vl', 'eid'] as $testType) {
                $db->insert('instrument_controls', ['instrument_id' => $id, 'test_type' => $testType]);
            }
        }
        $left = static fn(): array => array_map(intval(...), array_column(
            $db->rawQuery('SELECT instrument_id, COUNT(*) AS n FROM instrument_controls GROUP BY instrument_id'),
            'n',
            'instrument_id'
        ));
        $all = ['lab-7' => 2, 'lab-7-other' => 2, 'lab-8' => 2, 'no-lab' => 2];
        $service = ContainerRegistry::get(LabMetadataService::class);

        self::assertSame(0, $service->storeTables([], 7), 'an older lab sends no list');
        self::assertEquals($all, $left());

        self::assertSame(0, $service->storeTables([], 8, ['lab-7']), "another lab's instrument");
        self::assertSame(0, $service->storeTables([], null, ['lab-7']), 'no lab');
        self::assertEquals($all, $left());

        self::assertSame(2, $service->storeTables([], 7, ['lab-7', 'lab-8', 'no-lab', 'unknown', '', null, ['x']]));
        self::assertEquals(['lab-7-other' => 2, 'lab-8' => 2, 'no-lab' => 2], $left());
    }

    #[RunInSeparateProcess]
    public function testARowThatCannotBeStoredOrIsJunkCostsOnlyItself(): void
    {
        $db = $this->boot();

        self::store(['instruments' => [
            null,
            'junk',
            // Refused by MySQL: max_no_of_samples_in_a_batch is required.
            ['instrument_id' => 'i-bad', 'machine_name' => 'Bad', 'max_no_of_samples_in_a_batch' => null],
            ['instrument_id' => 'i-ok', 'machine_name' => 'Ok', 'max_no_of_samples_in_a_batch' => 10],
        ]]);

        $stored = array_column($db->rawQuery('SELECT instrument_id FROM instruments'), 'instrument_id');
        self::assertSame(['i-ok'], $stored);
    }
}
