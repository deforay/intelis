<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\PatientKeyService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The key behind "Encrypt PII": who makes it, and what a lab does with the one its STS sends.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PatientKeyServiceTest extends TestCase
{
    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database('intelis_patient_key'), [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status',
            ...array_keys(PatientKeyService::ENCRYPTED),
        ]);
        LegacyAppHarness::db()->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    private function instance(string $type): PatientKeyService
    {
        unset($_SESSION['instance']);
        LegacyAppHarness::db()->rawQuery("DELETE FROM system_config WHERE name = 'sc_user_type'");
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => $type,
        ]);
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        return ContainerRegistry::get(PatientKeyService::class);
    }

    private function saveKey(?string $value): void
    {
        LegacyAppHarness::db()->rawQuery("DELETE FROM global_config WHERE name = 'key'");
        LegacyAppHarness::db()->insert('global_config', ['display_name' => 'Key', 'name' => 'key', 'value' => $value]);
    }

    private function savedKey(): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT value FROM global_config WHERE name = 'key'");
        return $row['value'] ?? null;
    }

    /** @return iterable<string, array{string, bool}> */
    public static function instances(): iterable
    {
        yield 'an STS' => ['remoteuser', true];
        yield 'a standalone instance' => ['standalone', true];
        yield 'a lab' => ['vluser', false];
    }

    #[DataProvider('instances')]
    public function testTheKeyIsMadeOnceAndNeverByALab(string $type, bool $makes): void
    {
        $service = $this->instance($type);

        self::assertSame($makes, $service->createIfMissing());
        $key = $this->savedKey();
        self::assertSame($makes, PatientKeyService::bytes($key) !== null);
        self::assertFalse($service->createIfMissing());
        self::assertSame($key, $this->savedKey());
        if ($makes) {
            $row = LegacyAppHarness::db()->rawQueryOne(
                "SELECT remote_sync_needed FROM global_config WHERE name = 'key'"
            );
            self::assertSame('yes', $row['remote_sync_needed'], 'the STS sends only such settings');
        }
    }

    public function testASavedKeyIsNeverReplacedEvenWhenItIsNotValid(): void
    {
        $this->saveKey('set by hand');

        self::assertFalse($this->instance('remoteuser')->createIfMissing());
        self::assertSame('set by hand', $this->savedKey());
    }

    /** An STS can have a key set by hand, not marked for its labs. */
    #[DataProvider('instances')]
    public function testAKeySetByHandIsKeptAndSentToTheLabs(string $type, bool $sends): void
    {
        $db = LegacyAppHarness::db();
        foreach ([base64_encode(str_repeat('h', 32)) => $sends, 'not a key' => false] as $key => $isSent) {
            $this->saveKey($key);
            $db->rawQuery("UPDATE global_config SET remote_sync_needed = 'no' WHERE name = 'key'");

            self::assertFalse($this->instance($type)->createIfMissing());

            $row = $db->rawQueryOne("SELECT value, remote_sync_needed FROM global_config WHERE name = 'key'");
            self::assertSame(['value' => $key, 'remote_sync_needed' => $isSent ? 'yes' : 'no'], $row);
        }
    }

    /** Two syncs bring different keys. The second waits, or it would not know the key of the first. */
    public function testASecondSyncWaitsForTheKeyOfTheFirst(): void
    {
        $service = $this->instance('vluser');
        $this->saveKey(base64_encode(str_repeat('o', 32)));
        $first = new \mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            TestRun::database('intelis_patient_key'),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $first->begin_transaction();
        $first->query("SELECT value FROM global_config WHERE name = 'key' FOR UPDATE");
        LegacyAppHarness::db()->rawQuery('SET SESSION innodb_lock_wait_timeout = 1');

        try {
            $service->acceptFromSts([['name' => 'key', 'value' => base64_encode(str_repeat('n', 32))]]);
            self::fail('It read the key while another sync was changing it.');
        } catch (\Throwable $e) {
            self::assertStringContainsString('Lock wait timeout', $e->getMessage());
        } finally {
            LegacyAppHarness::db()->rawQuery('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $first->rollback();
            $first->close();
        }
    }

    /** @return iterable<string, array{?string}> */
    public static function unusableKeys(): iterable
    {
        yield 'none' => [null];
        yield 'empty' => [''];
        yield 'not a key' => ['not a key'];
    }

    #[DataProvider('unusableKeys')]
    public function testALabKeepsItsKeyWhenTheStsSendsNoValidOne(?string $sent): void
    {
        $other = ['name' => 'sample_code', 'value' => 'MMYY'];

        $settings = $this->instance('vluser')->acceptFromSts([['name' => 'key', 'value' => $sent], $other]);

        self::assertSame([$other], array_values($settings));
    }

    /** A page read a key, the key changed, once or twice, and only then the page saved. */
    public function testAPatientSavedWithAReplacedKeyIsEncryptedAgain(): void
    {
        $db = LegacyAppHarness::db();
        [$first, $second, $new] = [str_repeat('o', 32), str_repeat('s', 32), str_repeat('n', 32)];
        $service = $this->instance('vluser');
        $this->saveKey(base64_encode($first));
        foreach ([$second, $new] as $key) {
            $service->acceptFromSts([['name' => 'key', 'value' => base64_encode($key)]]);
            $this->saveKey(base64_encode($key));
        }
        foreach ([1 => $first, 2 => $second] as $id => $key) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'is_encrypted' => 'yes',
                'patient_first_name' => CommonService::encrypt("Late $id", $key),
            ]);
        }

        $service->finishKeyChange();

        self::assertFalse($db->isTransactionActive());
        foreach ($db->rawQuery('SELECT vl_sample_id, patient_first_name FROM form_vl') as $row) {
            self::assertSame(
                "Late {$row['vl_sample_id']}",
                CommonService::decrypt($row['patient_first_name'], $new)
            );
        }
        $setting = "SELECT value, updated_datetime FROM global_config WHERE name = 'key_replaced'";
        $kept = $db->rawQueryOne($setting);
        self::assertCount(2, json_decode((string) $kept['value'], true), 'another page can still be saving');
        self::assertNull($kept['updated_datetime'], 'or the lab misses settings the STS changed before it');

        $kept = json_decode((string) $kept['value'], true);
        $kept[0]['at'] -= 7200;
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'key_replaced'", [json_encode($kept)]);
        $service->finishKeyChange();
        self::assertSame([$kept[1]], json_decode((string) $db->rawQueryOne($setting)['value'], true));
    }

    public function testANewKeyEncryptsEveryPatientAgain(): void
    {
        $db = LegacyAppHarness::db();
        [$old, $new, $lost] = [str_repeat('o', 32), str_repeat('n', 32), str_repeat('x', 32)];
        $service = $this->instance('vluser');
        $this->saveKey(base64_encode($old));
        $rows = [];
        foreach (PatientKeyService::ENCRYPTED as $table => [$primaryKey, $columns]) {
            // More rows than one batch in one table, so the next batch is read too.
            foreach (range(1, $table === 'form_vl' ? 501 : 2) as $id) {
                $row = [$primaryKey => $id, 'is_encrypted' => 'yes', 'data_sync' => 1];
                foreach ($columns as $column) {
                    $row[$column] = CommonService::encrypt("$column $id", $old);
                }
                $rows[$table][] = $row;
            }
            $db->insertMulti($table, $rows[$table]);
            $db->insert($table, [$primaryKey => 900, 'is_encrypted' => 'no', 'data_sync' => 1, $columns[0] => 'plain']);
        }
        $unreadable = CommonService::encrypt('gone', $lost);
        $db->insert('form_tb', [
            'tb_id' => 901, 'is_encrypted' => 'yes', 'data_sync' => 1,
            'patient_id' => $unreadable, 'patient_name' => '',
        ]);

        $sent = [['name' => 'key', 'value' => base64_encode($new)]];
        self::assertSame($sent, $service->acceptFromSts($sent));

        foreach (PatientKeyService::ENCRYPTED as $table => [$primaryKey, $columns]) {
            $saved = $db->rawQuery("SELECT * FROM `$table` WHERE is_encrypted = 'yes' AND `$primaryKey` <> '901'");
            self::assertCount(count($rows[$table]), $saved, $table);
            foreach ($saved as $row) {
                self::assertSame(0, (int) $row['data_sync'], "$table is sent again");
                foreach ($columns as $column) {
                    self::assertSame("$column {$row[$primaryKey]}", CommonService::decrypt($row[$column], $new));
                }
            }
            $plain = $db->rawQueryOne("SELECT * FROM `$table` WHERE `$primaryKey` = '900'");
            self::assertSame(['plain', 1], [$plain[$columns[0]], (int) $plain['data_sync']]);
        }
        $kept = $db->rawQueryOne('SELECT patient_id, data_sync FROM form_tb WHERE tb_id = 901');
        self::assertSame([$unreadable, 1], [$kept['patient_id'], (int) $kept['data_sync']]);
    }

    public function testTheSameKeyInAnotherFormChangesNothing(): void
    {
        $key = str_repeat('k', 32);
        $service = $this->instance('vluser');
        $this->saveKey($key);
        $text = CommonService::encrypt('P-1', $key);
        LegacyAppHarness::db()->insert('form_vl', [
            'is_encrypted' => 'yes', 'data_sync' => 1, 'patient_art_no' => $text,
        ]);

        $service->acceptFromSts([['name' => 'key', 'value' => base64_encode($key)]]);

        $row = LegacyAppHarness::db()->rawQueryOne('SELECT patient_art_no, data_sync FROM form_vl');
        self::assertSame([$text, 1], [$row['patient_art_no'], (int) $row['data_sync']]);
    }

    /** Written out here, so a table or column that leaves the list by mistake fails. */
    public function testTheListHoldsEveryEncryptedColumn(): void
    {
        $parts = ['patient_first_name', 'patient_middle_name', 'patient_last_name'];
        $names = ['patient_id', 'patient_name', 'patient_surname'];
        $child = ['child_id', 'child_name', 'child_surname', 'mother_id', 'mother_name', 'mother_surname'];

        self::assertEquals([
            'form_vl' => ['vl_sample_id', ['patient_art_no', ...$parts]],
            'form_cd4' => ['cd4_id', ['patient_art_no', ...$parts]],
            'form_eid' => ['eid_id', $child],
            'form_covid19' => ['covid19_id', $names],
            'form_hepatitis' => ['hepatitis_id', $names],
            'form_tb' => ['tb_id', $names],
            'form_generic' => ['sample_id', ['patient_id', ...$parts]],
            'patients' => ['system_patient_code', ['patient_code', ...$parts]],
        ], PatientKeyService::ENCRYPTED);
    }

    public function testEveryEncryptedColumnHasRoomForALongName(): void
    {
        foreach (PatientKeyService::ENCRYPTED as $table => [, $columns]) {
            foreach (LegacyAppHarness::db()->rawQuery("SHOW COLUMNS FROM `$table`") as $column) {
                if (!in_array($column['Field'], $columns, true)) {
                    continue;
                }
                $columns = array_diff($columns, [$column['Field']]);
                // The other types are texts of 65535 bytes or more.
                $isVarchar = preg_match('/^varchar\((\d+)\)$/', (string) $column['Type'], $match) === 1;
                $length = $isVarchar ? (int) $match[1] : 65535;
                self::assertGreaterThanOrEqual(255, $length, "$table.{$column['Field']}");
            }
            self::assertSame([], $columns, "$table has every column of the list");
        }
    }
}
