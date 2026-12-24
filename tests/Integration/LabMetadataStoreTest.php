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
            'instrument_controls', 'facility_details', 'lab_storage',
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
            'lab_storage' => 'storage_id',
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

    /** An ID made for another lab's user is that lab's, even before the user is here. */
    #[RunInSeparateProcess]
    public function testALabAddsAUserWithAMadeIdOnlyWhenItIsItsOwn(): void
    {
        $db = $this->boot();
        $uuid = 'cd6cde2c-c2e9-51ef-a9dd-060a9ae6967a';

        self::store(['user_details' => [
            self::labUser("lab8-$uuid"), self::labUser("l\u{00E1}b8-$uuid"), self::labUser("lab7-$uuid."),
            self::labUser("lab7-$uuid"),
        ]], 7);

        self::assertSame(
            [["user_id" => "lab7-$uuid"]],
            $db->rawQuery("SELECT user_id FROM user_details WHERE user_id LIKE 'lab%$uuid'")
        );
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
            'api_token_previous' => 'sts-previous', 'api_token_previous_until' => '2026-12-20 09:00:00',
            'api_token_previous_last_used' => '2026-12-19 09:00:00',
        ]);

        self::store(['user_details' => [
            self::labUser('u-1', [
                'api_token' => 'lab-token', 'api_token_generated_datetime' => '2026-12-01 10:00:00',
                'api_token_exipiration_days' => 0, 'force_password_reset' => 1, 'app_access' => 'yes',
                'api_integration_account' => 'yes',
                'api_token_previous' => 'lab-previous', 'api_token_previous_until' => null,
                'api_token_previous_last_used' => null,
            ]),
            self::labUser('u-new', [
                'api_token' => 'new-token', 'app_access' => 'yes', 'api_token_previous' => 'lab-previous',
                'api_integration_account' => 'yes',
            ]),
        ]], 7);

        $kept = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-1'");
        self::assertSame('sts-token', $kept['api_token']);
        self::assertSame('2026-06-01 09:00:00', $kept['api_token_generated_datetime'], 'the token keeps its age');
        self::assertSame('sts-previous', $kept['api_token_previous']);
        self::assertSame('2026-12-20 09:00:00', $kept['api_token_previous_until']);
        self::assertSame('2026-12-19 09:00:00', $kept['api_token_previous_last_used']);
        self::assertSame(30, (int) $kept['api_token_exipiration_days']);
        self::assertSame(0, (int) $kept['force_password_reset']);
        self::assertSame('no', $kept['app_access']);
        self::assertSame('no', $kept['api_integration_account']);
        $added = $db->rawQueryOne("SELECT * FROM user_details WHERE user_id = 'u-new'");
        self::assertNull($added['api_token'], 'a new user gets no token from the lab');
        self::assertNull($added['api_token_previous'], 'nor a token before');
        self::assertSame('no', $added['app_access']);
        self::assertSame('no', $added['api_integration_account']);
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
        ]], 7);

        $rows = array_column($db->rawQuery('SELECT * FROM instruments ORDER BY instrument_id'), null, 'instrument_id');
        self::assertSame('Renamed', $rows['i-1']['machine_name']);
        self::assertSame('kept', $rows['i-1']['additional_text']);
        self::assertSame('New', $rows['i-2']['machine_name']);
    }

    /** Instruments of a lab, as the STS has them: a lab stores machines and controls for its own only. */
    private static function instrumentsOf(mixed $db, int $labId, string ...$ids): void
    {
        foreach ($ids as $id) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $id, 'lab_id' => $labId,
                'max_no_of_samples_in_a_batch' => 10,
            ]);
        }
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

        self::instrumentsOf($db, 1, 'lab-a-roche');
        self::instrumentsOf($db, 2, 'lab-b-abbott');

        // Each lab numbers its machines from 1; instrument ids are unique.
        self::store(['instrument_machines' => [self::machine('lab-a-roche', 1, 'Roche A1')]], 1);
        self::store(['instrument_machines' => [
            self::machine('lab-b-abbott', 1, 'Abbott B1'), self::machine('lab-b-abbott', 2, 'Abbott B2'),
        ]], 2);

        self::assertSame(
            ['lab-a-roche/1' => 'Roche A1', 'lab-b-abbott/1' => 'Abbott B1', 'lab-b-abbott/2' => 'Abbott B2'],
            self::machines($db)
        );
    }

    #[RunInSeparateProcess]
    public function testAMachineIsUpdatedInPlaceAndKeepsTheLabsId(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        self::instrumentsOf($db, 8, 'other-lab-i-9');
        self::store(['instrument_machines' => [self::machine('i-1', 4, 'Old name')]], 7);
        self::store(['instrument_machines' => [self::machine('other-lab-i-9', 4, 'Other lab')]], 8);

        self::store(['instrument_machines' => [self::machine('i-1', 4, 'New name')]], 7);

        // Results carry the lab's id for the machine (import_machine_name), so it must not change.
        // Another lab's machine with the same id is not touched.
        self::assertSame(['i-1/4' => 'New name', 'other-lab-i-9/4' => 'Other lab'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testMachinesMissingFromABatchAreNotRemoved(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        self::store(['instrument_machines' => [self::machine('i-1', 1, 'One'), self::machine('i-1', 2, 'Two')]], 7);

        // A lab never deletes a machine: one left out of a batch is still there.
        self::store(['instrument_machines' => [self::machine('i-1', 2, 'Two renamed')]], 7);

        self::assertSame(['i-1/1' => 'One', 'i-1/2' => 'Two renamed'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testTheSameMachinesSentAgainChangeNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1', 'i-2');
        $batch = ['instrument_machines' => [self::machine('i-1', 1, 'One'), self::machine('i-2', 1, 'Other')]];

        // A lab sends all its machines on every run.
        self::store($batch, 7);
        self::store($batch, 7);
        self::store($batch, 7);

        self::assertSame(['i-1/1' => 'One', 'i-2/1' => 'Other'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testAMachineThatCannotBeMatchedIsSkipped(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');

        self::store(['instrument_machines' => [
            ['instrument_id' => 'i-1', 'config_machine_name' => 'No id'],
            ['config_machine_id' => 3, 'config_machine_name' => 'No instrument'],
            ['instrument_id' => 'i-1', 'config_machine_id' => 'x', 'config_machine_name' => 'Not an id'],
            self::machine('i-1', 5, 'Good'),
        ]], 7);

        // Stored without an id, each resend would add another copy.
        self::assertSame(['i-1/5' => 'Good'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testBeforeTheMigrationAnotherLabsMachineIsNeverOverwritten(): void
    {
        $db = $this->boot();
        // Code updated, 5.7.78 not yet applied: the key is still config_machine_id alone.
        self::keyMachinesByIdAlone($db);
        self::instrumentsOf($db, 1, 'lab-a-roche');
        self::instrumentsOf($db, 2, 'lab-b-abbott');
        self::store(['instrument_machines' => [self::machine('lab-a-roche', 1, 'Roche A1')]], 1);

        self::store(['instrument_machines' => [self::machine('lab-b-abbott', 1, 'Abbott B1')]], 2);

        self::assertSame(['lab-a-roche/1' => 'Roche A1'], self::machines($db));
    }

    #[RunInSeparateProcess]
    public function testAnInstrumentsControlsAreReplacedNotAddedTo(): void
    {
        $db = $this->boot();
        $control = static fn(string $testType, int $n, string $instrument = 'i-1'): array => [
            'instrument_id' => $instrument, 'test_type' => $testType, 'number_of_in_house_controls' => $n,
        ];

        self::instrumentsOf($db, 7, 'i-1', 'i-2');

        self::store(['instrument_controls' => [
            $control('vl', 2), $control('eid', 1), $control('vl', 5, 'i-2'),
        ]], 7);
        self::store(['instrument_controls' => [$control('vl', 3)]], 7);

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
        ]], 7);

        $stored = array_column($db->rawQuery('SELECT instrument_id FROM instruments'), 'instrument_id');
        self::assertSame(['i-ok'], $stored);
    }

    /** Matched on its id alone, another lab's instrument was overwritten and given to the sender. */
    #[RunInSeparateProcess]
    public function testALabCannotChangeOrTakeAnotherLabsInstrument(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 8, 'lab-8-roche');

        self::store(['instruments' => [[
            'instrument_id' => 'lab-8-roche', 'machine_name' => 'Taken',
            'max_no_of_samples_in_a_batch' => 1, 'lab_id' => 7,
        ]]], 7);

        $row = $db->rawQueryOne("SELECT machine_name, lab_id FROM instruments WHERE instrument_id = 'lab-8-roche'");
        self::assertSame('lab-8-roche', $row['machine_name']);
        self::assertSame(8, (int) $row['lab_id']);
    }

    /** Whose an instrument is comes from the lab's token, never the row it sends. */
    #[RunInSeparateProcess]
    public function testAnInstrumentALabAddsIsTheSendingLabs(): void
    {
        $db = $this->boot();

        self::store(['instruments' => [
            ['instrument_id' => 'i-new', 'machine_name' => 'New', 'max_no_of_samples_in_a_batch' => 10, 'lab_id' => 8],
            ['instrument_id' => 'i-none', 'machine_name' => 'No lab', 'max_no_of_samples_in_a_batch' => 10],
        ]], 7);

        $labs = array_map(intval(...), array_column(
            $db->rawQuery('SELECT instrument_id, lab_id FROM instruments'),
            'lab_id',
            'instrument_id'
        ));
        self::assertEquals(['i-new' => 7, 'i-none' => 7], $labs);
    }

    /** A lab on an older release could store an instrument with no lab: its own, by its id. */
    #[RunInSeparateProcess]
    public function testAnInstrumentWithNoLabYetBecomesTheSendingLabs(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-old', 'machine_name' => 'Old', 'lab_id' => null,
            'max_no_of_samples_in_a_batch' => 10,
        ]);

        self::store(['instruments' => [
            ['instrument_id' => 'i-old', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
        ]], 7);

        $row = $db->rawQueryOne("SELECT machine_name, lab_id FROM instruments WHERE instrument_id = 'i-old'");
        self::assertSame('Renamed', $row['machine_name']);
        self::assertSame(7, (int) $row['lab_id']);
    }

    /** @return array<string, int> test type => in-house controls, of one instrument */
    private static function controlsOf(mixed $db, string $instrumentId): array
    {
        return array_map(intval(...), array_column(
            $db->rawQuery(
                'SELECT test_type, number_of_in_house_controls FROM instrument_controls WHERE instrument_id = ?',
                [$instrumentId]
            ),
            'number_of_in_house_controls',
            'test_type'
        ));
    }

    /** Controls were deleted and replaced by instrument id alone, whoever's instrument it was. */
    #[RunInSeparateProcess]
    public function testALabCannotReplaceAnotherLabsControlsOrMachines(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 8, 'lab-8-roche');
        foreach (['vl' => 4, 'eid' => 2] as $testType => $count) {
            $db->insert('instrument_controls', [
                'instrument_id' => 'lab-8-roche', 'test_type' => $testType, 'number_of_in_house_controls' => $count,
            ]);
        }
        self::store(['instrument_machines' => [self::machine('lab-8-roche', 1, 'Lab 8 machine')]], 8);

        self::store([
            'instrument_machines' => [
                self::machine('lab-8-roche', 1, 'Renamed'),
                self::machine('lab-8-roche', 2, 'Added'),
            ],
            'instrument_controls' => [
                ['instrument_id' => 'lab-8-roche', 'test_type' => 'vl', 'number_of_in_house_controls' => 0],
            ],
        ], 7);

        self::assertSame(['lab-8-roche/1' => 'Lab 8 machine'], self::machines($db));
        self::assertEquals(['vl' => 4, 'eid' => 2], self::controlsOf($db, 'lab-8-roche'));
    }

    /** An instrument sent first in a payload has its machines and controls stored after it. */
    #[RunInSeparateProcess]
    public function testANewInstrumentsMachinesAndControlsAreStoredInTheSamePayload(): void
    {
        $db = $this->boot();

        self::store([
            'instruments' => [
                ['instrument_id' => 'i-new', 'machine_name' => 'New', 'max_no_of_samples_in_a_batch' => 10],
            ],
            'instrument_machines' => [self::machine('i-new', 1, 'First')],
            'instrument_controls' => [
                ['instrument_id' => 'i-new', 'test_type' => 'vl', 'number_of_in_house_controls' => 3],
            ],
        ], 7);

        self::assertSame(['i-new/1' => 'First'], self::machines($db));
        self::assertEquals(['vl' => 3], self::controlsOf($db, 'i-new'));
    }

    /** Without the lab its token belongs to, nothing of a lab's is stored. */
    #[RunInSeparateProcess]
    public function testNothingIsStoredWithoutTheSendingLab(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');

        self::store([
            'instruments' => [
                ['instrument_id' => 'i-2', 'machine_name' => 'New', 'max_no_of_samples_in_a_batch' => 10],
            ],
            'instrument_machines' => [self::machine('i-1', 1, 'One')],
            'instrument_controls' => [['instrument_id' => 'i-1', 'test_type' => 'vl']],
        ]);

        $instruments = array_column($db->rawQuery('SELECT instrument_id FROM instruments'), 'instrument_id');
        self::assertSame(['i-1'], $instruments);
        self::assertSame([], self::machines($db));
        self::assertSame([], self::controlsOf($db, 'i-1'));
    }

    /** A freezer belongs to one lab: another lab can neither rename it nor take it. */
    #[RunInSeparateProcess]
    public function testALabChangesOnlyItsOwnStorage(): void
    {
        $db = $this->boot();
        foreach ([7, 8] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2,
            ]);
        }
        $db->insert('lab_storage', ['storage_id' => 's-8', 'storage_code' => 'Freezer 8', 'lab_id' => 8]);
        $db->insert('lab_storage', ['storage_id' => 's-7', 'storage_code' => 'Freezer 7', 'lab_id' => 7]);

        self::store(['lab_storage' => [
            ['storage_id' => 's-8', 'storage_code' => 'Taken', 'lab_id' => 7],
            ['storage_id' => 's-7', 'storage_code' => 'Freezer 7 renamed', 'lab_id' => 8],
        ]], 7);

        $rows = array_column(
            $db->rawQuery('SELECT storage_id, storage_code, lab_id FROM lab_storage'),
            null,
            'storage_id'
        );
        self::assertSame('Freezer 8', $rows['s-8']['storage_code']);
        self::assertSame(8, (int) $rows['s-8']['lab_id']);
        self::assertSame('Freezer 7 renamed', $rows['s-7']['storage_code']);
        self::assertSame(7, (int) $rows['s-7']['lab_id']);
    }

    /** A lab sends an instrument only when it changes: its machines claim it too. */
    #[RunInSeparateProcess]
    public function testMachinesOfAnInstrumentWithNoLabYetAreStored(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-old', 'machine_name' => 'Old', 'lab_id' => null,
            'max_no_of_samples_in_a_batch' => 10,
        ]);

        self::store(['instrument_machines' => [self::machine('i-old', 1, 'One')]], 7);

        self::assertSame(['i-old/1' => 'One'], self::machines($db));
        $owner = $db->rawQueryOne("SELECT lab_id FROM instruments WHERE instrument_id = 'i-old'");
        self::assertSame(7, (int) $owner['lab_id']);
    }

    /** And its controls, sent without machines. */
    #[RunInSeparateProcess]
    public function testControlsOfAnInstrumentWithNoLabYetAreStored(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-old', 'machine_name' => 'Old', 'lab_id' => null,
            'max_no_of_samples_in_a_batch' => 10,
        ]);

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-old', 'test_type' => 'vl', 'number_of_in_house_controls' => 2],
        ]], 7);

        self::assertEquals(['vl' => 2], self::controlsOf($db, 'i-old'));
        $owner = $db->rawQueryOne("SELECT lab_id FROM instruments WHERE instrument_id = 'i-old'");
        self::assertSame(7, (int) $owner['lab_id']);
    }

    /** A row with a nested value where a column value belongs is skipped whole, never passed on as SQL. */
    #[RunInSeparateProcess]
    public function testAValueThatIsNotOneValueIsNotStored(): void
    {
        $db = $this->boot();

        self::store(['instruments' => [[
            'instrument_id' => 'i-new', 'machine_name' => ['[F]' => ["'injected'"]],
            'max_no_of_samples_in_a_batch' => 10,
        ]]], 7);
        self::instrumentsOf($db, 7, 'i-1');
        self::store(['instrument_machines' => [
            self::machine('i-1', 1, 'One'),
            [
                'config_machine_id' => 2, 'instrument_id' => 'i-1', 'config_machine_name' => 'Two',
                'date_format' => ['[F]' => ["'x'"]],
            ],
        ]], 7);

        $names = array_column($db->rawQuery('SELECT instrument_id FROM instruments'), 'instrument_id');
        self::assertSame(['i-1'], $names);
        self::assertSame(['i-1/1' => 'One'], self::machines($db));
    }

    /** A row that is not a machine is skipped before anything else: it claims no instrument. */
    #[RunInSeparateProcess]
    public function testAMachineRowThatIsSkippedClaimsNoInstrument(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-old', 'machine_name' => 'Old', 'lab_id' => null,
            'max_no_of_samples_in_a_batch' => 10,
        ]);

        self::store(['instrument_machines' => [
            ['instrument_id' => 'i-old', 'config_machine_name' => 'No id'],
            ['instrument_id' => 'i-old', 'config_machine_id' => 'x', 'config_machine_name' => 'Not an id'],
            ['instrument_id' => 'i-old', 'config_machine_id' => true, 'config_machine_name' => 'Not an id'],
            ['instrument_id' => 'i-old', 'config_machine_id' => 1.000000000000001, 'config_machine_name' => 'X'],
            ['instrument_id' => 'i-old', 'config_machine_id' => 0, 'config_machine_name' => 'Not an id'],
            ['instrument_id' => 'i-old', 'config_machine_id' => 2147483648, 'config_machine_name' => 'Too big'],
            ['instrument_id' => 'i-old', 'config_machine_id' => 4],
            ['instrument_id' => 'i-old', 'config_machine_id' => 5, 'config_machine_name' => str_repeat('n', 256)],
        ]], 7);

        self::assertSame([], self::machines($db));
        self::assertNull($db->rawQueryOne("SELECT lab_id FROM instruments WHERE instrument_id = 'i-old'")['lab_id']);
    }

    /** Controls are deleted and sent again whole: a set with a bad row leaves the stored set. */
    #[RunInSeparateProcess]
    public function testAControlSetWithARowThatCannotBeStoredReplacesNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1', 'i-2');
        foreach (['i-1', 'i-2'] as $instrument) {
            $db->insert('instrument_controls', [
                'instrument_id' => $instrument, 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
            ]);
        }

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-1', 'test_type' => ['nested'], 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-2', 'test_type' => 'eid', 'number_of_in_house_controls' => 2],
        ]], 7);

        self::assertEquals(['vl' => 4], self::controlsOf($db, 'i-1'));
        self::assertEquals(['eid' => 2], self::controlsOf($db, 'i-2'));
    }

    /**
     * A lock wait timeout rolls back the whole sync: thrown, so the receiver does not
     * answer success and the lab sends it again.
     */
    #[RunInSeparateProcess]
    public function testATransactionTheServerRolledBackIsNotSwallowed(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-0', 'i-1');
        $other = self::otherConnection();
        $other->begin_transaction();
        $other->query("SELECT * FROM instruments WHERE instrument_id = 'i-1' FOR UPDATE");
        $db->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');

        // As the receiver does: one transaction, rolled back when the store throws.
        $thrown = null;
        $db->beginTransaction();
        try {
            self::store(['instruments' => [
                ['instrument_id' => 'i-0', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
                ['instrument_id' => 'i-1', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
            ]], 7);
            $db->commitTransaction();
        } catch (\Throwable $e) {
            $thrown = $e;
            $db->rollbackTransaction();
        } finally {
            $other->rollback();
            $other->close();
        }

        self::assertNotNull($thrown, 'the lock wait timeout must reach the receiver');
        $codes = [];
        for ($cause = $thrown; $cause !== null; $cause = $cause->getPrevious()) {
            $codes[] = (int) $cause->getCode();
        }
        self::assertContains(1205, $codes, 'the lock wait timeout, not another error');
        self::assertSame(
            ['i-0' => 'i-0', 'i-1' => 'i-1'],
            array_column(
                $db->rawQuery('SELECT instrument_id, machine_name FROM instruments'),
                'machine_name',
                'instrument_id'
            ),
            'the row stored before the timeout is rolled back with it'
        );
    }

    /** A machine row with a nested value is skipped before it can claim the instrument. */
    #[RunInSeparateProcess]
    public function testAMachineRowWithANestedValueClaimsNoInstrument(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => 'i-old', 'machine_name' => 'Old', 'lab_id' => null,
            'max_no_of_samples_in_a_batch' => 10,
        ]);

        self::store(['instrument_machines' => [
            [
                'config_machine_id' => 1, 'instrument_id' => 'i-old', 'config_machine_name' => 'Named',
                'date_format' => ['nested'],
            ],
        ]], 7);

        self::assertSame([], self::machines($db));
        self::assertNull($db->rawQueryOne("SELECT lab_id FROM instruments WHERE instrument_id = 'i-old'")['lab_id']);
    }

    /** A count that is not a whole number would be stored as 0: the stored set stays. */
    #[RunInSeparateProcess]
    public function testAControlSetWithACountThatIsNotACountReplacesNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        $db->insert('instrument_controls', [
            'instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);

        foreach (self::CONTROL_COUNTS as $column) {
            foreach (['invalid', -1, '2147483648', 2147483648, true, 1.000000000000001, 1.0] as $notACount) {
                self::store(['instrument_controls' => [
                    ['instrument_id' => 'i-1', 'test_type' => 'vl', $column => $notACount],
                ]], 7);
            }
        }

        self::assertEquals(['vl' => 4], self::controlsOf($db, 'i-1'));
    }

    /** A test type longer than its column would be cut short: the stored set stays. */
    #[RunInSeparateProcess]
    public function testAControlSetWithATestTypeTooLongToStoreReplacesNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        $db->insert('instrument_controls', [
            'instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => str_repeat('é', 256), 'number_of_in_house_controls' => 1],
        ]], 7);

        self::assertEquals(['vl' => 4], self::controlsOf($db, 'i-1'));
    }

    /** A blank count is stored as no count, not as 0. */
    #[RunInSeparateProcess]
    public function testABlankControlCountIsStoredAsNoCount(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => str_repeat('é', 255)]
                + array_fill_keys(self::CONTROL_COUNTS, ''),
        ]], 7);

        $columns = implode(', ', self::CONTROL_COUNTS);
        $stored = $db->rawQuery("SELECT test_type, $columns FROM instrument_controls");
        self::assertSame(
            [['test_type' => str_repeat('é', 255)] + array_fill_keys(self::CONTROL_COUNTS, null)],
            $stored
        );
    }

    /** After a deadlock, as after a lock wait timeout, the server has rolled the sync back. */
    public function testADeadlockIsTreatedAsARolledBackTransaction(): void
    {
        $rolledBack = new \ReflectionMethod(LabMetadataService::class, 'serverRolledBack');
        foreach ([1213, 1205] as $code) {
            self::assertTrue($rolledBack->invoke(null, new \RuntimeException('', $code), 0));
            self::assertTrue($rolledBack->invoke(null, new \RuntimeException('x'), $code));
        }
        self::assertFalse($rolledBack->invoke(null, new \RuntimeException('', 1062), 1062));
    }

    /** A table whose rows are not a list is skipped; the rest of the sync goes on. */
    #[RunInSeparateProcess]
    public function testATableThatIsNotAListSkipsOnlyItself(): void
    {
        $db = $this->boot();

        ContainerRegistry::get(LabMetadataService::class)->storeTables([
            'primaryKey' => [1 => 'instrument_id', 2 => 'instrument_id', 3 => 'config_machine_id'],
            'table' => [1 => 'instrument_controls', 2 => 'instruments', 3 => 'instrument_machines'],
            'data' => [1 => null, 2 => [
                ['instrument_id' => 'i-ok', 'machine_name' => 'Ok', 'max_no_of_samples_in_a_batch' => 10],
            ], 3 => [self::machine('i-ok', 1, 'After')]],
        ], 7);

        $instruments = array_column($db->rawQuery('SELECT instrument_id FROM instruments'), 'instrument_id');
        self::assertSame(['i-ok'], $instruments);
        // A table after the bad one, in the order they are stored.
        self::assertSame(['i-ok/1' => 'After'], self::machines($db));
    }

    private const array CONTROL_COUNTS = [
        'number_of_in_house_controls', 'number_of_manufacturer_controls', 'number_of_calibrators',
    ];

    /** An id sent as a number is compared as text: 1 is not another lab's '01'. */
    #[RunInSeparateProcess]
    public function testANumericIdReachesOnlyTheInstrumentWithThatText(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, '1');
        self::instrumentsOf($db, 8, '01');
        foreach (['1', '01'] as $instrument) {
            $db->insert('instrument_controls', [
                'instrument_id' => $instrument, 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
            ]);
        }
        self::store(['instrument_machines' => [self::machine('01', 1, 'Lab 8 machine')]], 8);

        self::store([
            'instruments' => [
                ['instrument_id' => 1, 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
            ],
            'instrument_machines' => [
                ['config_machine_id' => 1, 'instrument_id' => 1, 'config_machine_name' => 'Mine'],
            ],
            'instrument_controls' => [
                ['instrument_id' => 1, 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ],
        ], 7);

        self::assertEquals(['vl' => 1], self::controlsOf($db, '1'));
        self::assertEquals(['vl' => 4], self::controlsOf($db, '01'));
        self::assertSame(['01/1' => 'Lab 8 machine', '1/1' => 'Mine'], self::machines($db));
        $names = array_column(
            $db->rawQuery('SELECT instrument_id, machine_name FROM instruments'),
            'machine_name',
            'instrument_id'
        );
        self::assertSame(['01' => '01', '1' => 'Renamed'], $names);
    }

    /** A payload that lists a new instrument after its machines and controls stores them all. */
    #[RunInSeparateProcess]
    public function testANewInstrumentSentAfterItsMachinesAndControlsStillGetsThem(): void
    {
        $db = $this->boot();

        self::store([
            'instrument_controls' => [
                ['instrument_id' => 'i-new', 'test_type' => 'vl', 'number_of_in_house_controls' => 3],
            ],
            'instrument_machines' => [self::machine('i-new', 1, 'First')],
            'instruments' => [
                ['instrument_id' => 'i-new', 'machine_name' => 'New', 'max_no_of_samples_in_a_batch' => 10],
            ],
        ], 7);

        self::assertSame(['i-new/1' => 'First'], self::machines($db));
        self::assertEquals(['vl' => 3], self::controlsOf($db, 'i-new'));
    }

    /** An STS instrument with a number for an id and no lab stays nobody's: every lab numbered from 1. */
    #[RunInSeparateProcess]
    public function testANumberedInstrumentWithNoLabIsNotClaimed(): void
    {
        $db = $this->boot();
        $db->insert('instruments', [
            'instrument_id' => '1', 'machine_name' => 'STS own', 'max_no_of_samples_in_a_batch' => 10,
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);

        // '１' is full width: not a number to PHP, but the same id to MySQL.
        foreach (['1', '１'] as $sent) {
            self::store(['instrument_machines' => [self::machine($sent, 1, 'Lab 7 machine')]], 7);
            self::store(['instrument_controls' => [
                ['instrument_id' => $sent, 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ]], 7);
            self::store(['instruments' => [
                ['instrument_id' => $sent, 'machine_name' => 'Lab 7 name', 'max_no_of_samples_in_a_batch' => 10],
            ]], 7);
        }

        self::assertSame(
            ['lab_id' => null, 'machine_name' => 'STS own'],
            $db->rawQueryOne('SELECT lab_id, machine_name FROM instruments WHERE instrument_id = ?', ['1'])
        );
        self::assertSame([], self::machines($db));
        self::assertEquals(['vl' => 4], self::controlsOf($db, '1'));
    }

    /** A test type sent twice, in any case, is one key to MySQL: the second would be dropped. */
    #[RunInSeparateProcess]
    public function testAControlSetWithATestTypeTwiceReplacesNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        foreach (['vl' => 4, 'eid' => 2] as $testType => $count) {
            $db->insert('instrument_controls', [
                'instrument_id' => 'i-1', 'test_type' => $testType, 'number_of_in_house_controls' => $count,
            ]);
        }

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-1', 'test_type' => 'VL', 'number_of_in_house_controls' => 3],
        ]], 7);
        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-1', 'test_type' => 'vĺ', 'number_of_in_house_controls' => 3],
        ]], 7);

        self::assertEquals(['vl' => 4, 'eid' => 2], self::controlsOf($db, 'i-1'));
    }

    /** One instrument sent in two cases is one instrument: a bad row in either keeps its set. */
    #[RunInSeparateProcess]
    public function testAControlSetSentUnderTwoCasesOfItsIdReplacesNothingWhenOneRowIsBad(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-old');
        foreach (['vl' => 4, 'eid' => 2] as $testType => $count) {
            $db->insert('instrument_controls', [
                'instrument_id' => 'i-old', 'test_type' => $testType, 'number_of_in_house_controls' => $count,
            ]);
        }

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-old', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'I-OLD', 'test_type' => '', 'number_of_in_house_controls' => 3],
        ]], 7);

        self::assertEquals(['vl' => 4, 'eid' => 2], self::controlsOf($db, 'i-old'));
    }

    /** One instrument sent in two cases has its set replaced once, not once per spelling. */
    #[RunInSeparateProcess]
    public function testAControlSetSentUnderTwoCasesOfItsIdIsReplacedOnce(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-old');
        $db->insert('instrument_controls', [
            'instrument_id' => 'i-old', 'test_type' => 'covid19', 'number_of_in_house_controls' => 9,
        ]);

        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-old', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'I-OLD', 'test_type' => 'eid', 'number_of_in_house_controls' => 3],
        ]], 7);

        self::assertEquals(['vl' => 1, 'eid' => 3], self::controlsOf($db, 'i-old'));
    }

    /**
     * An instrument another upload added after this sync's snapshot is still changed by
     * it, if it is the same lab's, and left alone if it is another lab's.
     */
    #[RunInSeparateProcess]
    public function testAnInstrumentAddedMeanwhileIsDecidedByItsLab(): void
    {
        $db = $this->boot();
        $other = self::otherConnection();
        $db->beginTransaction();
        $db->rawQuery('SELECT COUNT(*) FROM instruments');
        foreach (['i-mine' => 7, 'i-theirs' => 8] as $id => $lab) {
            $other->query("INSERT INTO instruments (instrument_id, machine_name, lab_id, max_no_of_samples_in_a_batch)
                VALUES ('$id', 'Older', $lab, 10)");
        }
        $other->close();

        self::store(['instruments' => [
            ['instrument_id' => 'i-mine', 'machine_name' => 'Newer', 'max_no_of_samples_in_a_batch' => 10],
            ['instrument_id' => 'i-theirs', 'machine_name' => 'Newer', 'max_no_of_samples_in_a_batch' => 10],
        ]], 7);
        $db->commitTransaction();

        $rows = $db->rawQuery('SELECT instrument_id, machine_name, lab_id FROM instruments ORDER BY instrument_id');
        self::assertEquals([
            ['instrument_id' => 'i-mine', 'machine_name' => 'Newer', 'lab_id' => 7],
            ['instrument_id' => 'i-theirs', 'machine_name' => 'Older', 'lab_id' => 8],
        ], $rows);
    }

    /** Until the sync ends, an instrument it stores machines for cannot be moved to another lab. */
    #[RunInSeparateProcess]
    public function testAnInstrumentCannotBeMovedWhileItsLabsSyncStoresItsMachines(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');
        $other = self::otherConnection();
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        $db->beginTransaction();

        self::store(['instrument_machines' => [self::machine('i-1', 1, 'Mine')]], 7);
        $moved = null;
        try {
            $moved = $other->query("UPDATE instruments SET lab_id = 8 WHERE instrument_id = 'i-1'");
        } catch (\mysqli_sql_exception $e) {
            $moved = $e->getCode();
        } finally {
            $db->rollbackTransaction();
            $other->close();
        }

        self::assertSame(1205, $moved, 'the move waits for the sync');
    }

    /** On an older database the controls column keeps its own collation: its keys are the ones compared. */
    #[RunInSeparateProcess]
    public function testControlKeysAreComparedByTheInstalledCollation(): void
    {
        $db = $this->boot();
        $db->rawQuery('ALTER TABLE instrument_controls MODIFY test_type varchar(255)
            CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
        self::instrumentsOf($db, 7, 'i-1');
        foreach (['vl' => 4, 'eid' => 2] as $testType => $count) {
            $db->insert('instrument_controls', [
                'instrument_id' => 'i-1', 'test_type' => $testType, 'number_of_in_house_controls' => $count,
            ]);
        }

        // Equal under utf8mb4_general_ci, which pads.
        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-1', 'test_type' => 'vl ', 'number_of_in_house_controls' => 3],
        ]], 7);
        // Equal under utf8mb4_general_ci, and not under utf8mb4_0900_ai_ci, where ß is ss.
        self::store(['instrument_controls' => [
            ['instrument_id' => 'i-1', 'test_type' => 'ß', 'number_of_in_house_controls' => 1],
            ['instrument_id' => 'i-1', 'test_type' => 's', 'number_of_in_house_controls' => 3],
        ]], 7);

        self::assertEquals(['vl' => 4, 'eid' => 2], self::controlsOf($db, 'i-1'));
    }

    /** A numbered instrument whose lab was cleared meanwhile is not taken back by the write. */
    #[RunInSeparateProcess]
    public function testANumberedInstrumentClearedMeanwhileIsNotTakenBack(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, '5');
        $db->beginTransaction();
        $db->rawQuery('SELECT COUNT(*) FROM instruments');
        $other = self::otherConnection();
        $other->query("UPDATE instruments SET lab_id = NULL WHERE instrument_id = '5'");
        $other->close();

        self::store(['instruments' => [
            ['instrument_id' => '5', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
        ]], 7);
        $db->commitTransaction();

        self::assertSame(
            ['lab_id' => null, 'machine_name' => '5'],
            $db->rawQueryOne("SELECT lab_id, machine_name FROM instruments WHERE instrument_id = '5'")
        );
    }

    /** A lab's update keeps the stored id, whatever spelling of it MySQL took as equal. */
    #[RunInSeparateProcess]
    public function testAnUpdateKeepsTheStoredId(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, 'i-1');

        self::store(['instruments' => [
            ['instrument_id' => 'I-1', 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
        ]], 7);

        self::assertSame(
            [['instrument_id' => 'i-1', 'machine_name' => 'Renamed']],
            $db->rawQuery('SELECT instrument_id, machine_name FROM instruments')
        );
    }

    /**
     * An id InteLIS does not make can equal another lab's in one table and not in
     * another, or be cut down to another id: nothing is stored for it.
     */
    #[RunInSeparateProcess]
    public function testAnInstrumentIdInteLisDoesNotMakeChangesNothing(): void
    {
        $db = $this->boot();
        // An older database: instrument ids compared with padding in the child tables.
        foreach (['instrument_controls', 'instrument_machines'] as $table) {
            $db->rawQuery("ALTER TABLE $table MODIFY instrument_id varchar(50)
                CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL");
        }
        self::instrumentsOf($db, 8, 'i-1');
        self::instrumentsOf($db, 7, 'i-1 ');
        $db->insert('instrument_controls', [
            'instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);
        $db->insert('instrument_machines', [
            'instrument_id' => 'i-1', 'config_machine_id' => 1, 'config_machine_name' => 'Lab 8 machine',
        ]);

        foreach (['i-1 ', '１', 'i' . str_repeat("\u{0301}", 49) . '-1', 'i-' . str_repeat('1', 49)] as $id) {
            self::store([
                'instruments' => [
                    ['instrument_id' => $id, 'machine_name' => 'X', 'max_no_of_samples_in_a_batch' => 10],
                ],
                'instrument_machines' => [self::machine($id, 1, 'Lab 7 machine')],
                'instrument_controls' => [
                    ['instrument_id' => $id, 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
                ],
            ], 7);
        }

        self::assertSame(['i-1/1' => 'Lab 8 machine'], self::machines($db));
        self::assertSame(
            [['instrument_id' => 'i-1', 'number_of_in_house_controls' => 4]],
            $db->rawQuery('SELECT instrument_id, number_of_in_house_controls FROM instrument_controls')
        );
        self::assertEqualsCanonicalizing(
            [
                ['instrument_id' => 'i-1', 'machine_name' => 'i-1', 'lab_id' => 8],
                ['instrument_id' => 'i-1 ', 'machine_name' => 'i-1 ', 'lab_id' => 7],
            ],
            $db->rawQuery('SELECT instrument_id, machine_name, lab_id FROM instruments')
        );
    }

    /** true or 1.0 is no instrument id, though PHP would make '1' of either. */
    #[RunInSeparateProcess]
    public function testAnIdThatIsNotTextOrAWholeNumberChangesNothing(): void
    {
        $db = $this->boot();
        self::instrumentsOf($db, 7, '1');

        foreach ([true, 1.0] as $id) {
            self::store([
                'instruments' => [
                    ['instrument_id' => $id, 'machine_name' => 'Renamed', 'max_no_of_samples_in_a_batch' => 10],
                ],
                'instrument_machines' => [
                    ['config_machine_id' => 1, 'instrument_id' => $id, 'config_machine_name' => 'Machine'],
                ],
            ], 7);
        }

        self::assertSame([], self::machines($db));
        self::assertSame(
            ['machine_name' => '1'],
            $db->rawQueryOne("SELECT machine_name FROM instruments WHERE instrument_id = '1'")
        );
    }

    /** A storage id that is not text or a whole number is refused: 1.0 would match '1' and '01'. */
    #[RunInSeparateProcess]
    public function testAStorageIdThatIsNotTextOrAWholeNumberChangesNothing(): void
    {
        $db = $this->boot();
        $db->insert('facility_details', ['facility_id' => 7, 'facility_name' => 'Lab 7', 'facility_type' => 2]);
        foreach (['1', '01'] as $storageId) {
            $db->insert('lab_storage', ['storage_id' => $storageId, 'storage_code' => "F$storageId", 'lab_id' => 7]);
        }

        foreach ([1.0, true] as $id) {
            self::store(['lab_storage' => [['storage_id' => $id, 'storage_code' => 'Renamed']]], 7);
        }

        self::assertSame(
            ['01' => 'F01', '1' => 'F1'],
            array_column(
                $db->rawQuery('SELECT storage_id, storage_code FROM lab_storage ORDER BY storage_id'),
                'storage_code',
                'storage_id'
            )
        );
    }

    /** @return array<string, array{string}> */
    public static function childTables(): array
    {
        return ['controls' => ['instrument_controls'], 'machines' => ['instrument_machines']];
    }

    /**
     * On an older database a child table can take two stored instrument ids as one: a
     * lab's rows for its own then reach another lab's there. Not written there; the
     * other table, which tells them apart, still is.
     */
    #[RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\DataProvider('childTables')]
    public function testAStoredIdAChildTableTakesForAnotherIsNotWrittenThere(string $padded): void
    {
        $db = $this->boot();
        $db->rawQuery("ALTER TABLE $padded MODIFY instrument_id varchar(50)
            CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL");
        self::instrumentsOf($db, 7, 'i-1');
        self::instrumentsOf($db, 8, 'i-1 ');
        $db->insert('instrument_controls', [
            'instrument_id' => 'i-1 ', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);
        $db->insert('instrument_machines', [
            'instrument_id' => 'i-1 ', 'config_machine_id' => 1, 'config_machine_name' => 'Lab 8 machine',
        ]);

        self::store([
            'instrument_machines' => [self::machine('i-1', 1, 'Lab 7 machine')],
            'instrument_controls' => [
                ['instrument_id' => 'i-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1],
            ],
        ], 7);

        $machines = ['i-1 /1' => 'Lab 8 machine'];
        $controls = [['instrument_id' => 'i-1 ', 'number_of_in_house_controls' => 4]];
        if ($padded === 'instrument_controls') {
            $machines = ['i-1/1' => 'Lab 7 machine'] + $machines;
        } else {
            $controls = [['instrument_id' => 'i-1', 'number_of_in_house_controls' => 1], ...$controls];
        }
        $stored = self::machines($db);
        ksort($machines);
        ksort($stored);
        self::assertSame($machines, $stored);
        self::assertEqualsCanonicalizing(
            $controls,
            $db->rawQuery('SELECT instrument_id, number_of_in_house_controls FROM instrument_controls')
        );
    }

    /** A machine for an instrument another upload added after this sync's snapshot is stored. */
    #[RunInSeparateProcess]
    public function testMachinesOfAnInstrumentAddedMeanwhileAreStored(): void
    {
        $db = $this->boot();
        $db->beginTransaction();
        $db->rawQuery('SELECT COUNT(*) FROM instruments');
        $other = self::otherConnection();
        $other->query("INSERT INTO instruments (instrument_id, machine_name, lab_id, max_no_of_samples_in_a_batch)
            VALUES ('i-new', 'New', 7, 10)");
        $other->close();

        self::store(['instrument_machines' => [self::machine('i-new', 1, 'First')]], 7);
        $db->commitTransaction();

        self::assertSame(['i-new/1' => 'First'], self::machines($db));
    }

    /**
     * Machines and controls are written under the instrument id as stored: on an older
     * database the id sent can be the lab's in instruments and another lab's in a
     * child table.
     */
    #[RunInSeparateProcess]
    public function testChildRowsAreWrittenUnderTheStoredInstrumentId(): void
    {
        $db = $this->boot();
        $db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        $db->rawQuery('ALTER TABLE instruments MODIFY instrument_id varchar(50)
            CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
        $db->rawQuery('SET FOREIGN_KEY_CHECKS = 1');
        self::instrumentsOf($db, 7, 'i-1 ');
        self::instrumentsOf($db, 8, 'ｉ-1');
        $db->insert('instrument_controls', [
            'instrument_id' => 'ｉ-1', 'test_type' => 'vl', 'number_of_in_house_controls' => 4,
        ]);
        $db->insert('instrument_machines', [
            'instrument_id' => 'ｉ-1', 'config_machine_id' => 1, 'config_machine_name' => 'Lab 8 machine',
        ]);

        self::store([
            'instrument_machines' => [self::machine('i-1', 1, 'Lab 7 machine')],
            'instrument_controls' => [
                ['instrument_id' => 'i-1', 'test_type' => 'eid', 'number_of_in_house_controls' => 1],
            ],
        ], 7);

        $machines = self::machines($db);
        ksort($machines);
        self::assertSame(['i-1 /1' => 'Lab 7 machine', 'ｉ-1/1' => 'Lab 8 machine'], $machines);
        self::assertEqualsCanonicalizing(
            [
                ['instrument_id' => 'i-1 ', 'test_type' => 'eid'],
                ['instrument_id' => 'ｉ-1', 'test_type' => 'vl'],
            ],
            $db->rawQuery('SELECT instrument_id, test_type FROM instrument_controls')
        );
    }
}
