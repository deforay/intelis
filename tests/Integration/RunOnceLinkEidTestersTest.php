<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * run-once/link-eid-testers-saved-by-name.php puts a user's ID on the EID
 * samples that hold an analyzer's name for the tester.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceLinkEidTestersTest extends TestCase
{
    private const DATABASE = 'intelis_link_eid_testers';

    /** The ID of lab 1's "New Person" on every install. A change here splits users in two. */
    private const NEW_PERSON_ID = 'lab1-61c6da3b-5361-5135-afd4-bbde388092c3';

    private const MODIFIED = '2026-10-01 10:00:00';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 's_run_once_scripts_log',
            'roles', 'user_details', 'form_eid', 'facility_details', 'r_sample_status',
        ]);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string}> */
    public static function installs(): array
    {
        return ['a lab' => ['vluser'], 'an STS' => ['remoteuser']];
    }

    #[DataProvider('installs')]
    public function testANameBecomesTheLabsUser(string $install): void
    {
        $this->install($install);
        $this->user('u-lab-1', 'Ann Tester', 1);
        $this->user('u-lab-2', 'Ann Tester', 2);
        $this->user('u-alias', 'Bob Full Name', 1, '["bob"]');
        $this->sample('KNOWN', 1, 'Ann Tester');
        $this->sample('OTHER-LAB', 2, 'Ann Tester^Bench 2');
        $this->sample('ALIAS', 1, 'bob');
        $this->user('u-number', 'Cy Full Name', 1, '["12345"]');
        $this->sample('NUMBER', 1, '12345^Bench 2');
        $this->sample('NEW-1', 1, 'New Person');
        $this->sample('NEW-2', 1, 'New Person');

        $this->runScript();

        self::assertSame('u-lab-1', $this->tester('KNOWN'));
        self::assertSame('u-lab-2', $this->tester('OTHER-LAB'));
        self::assertSame('u-alias', $this->tester('ALIAS'));
        self::assertSame('u-number', $this->tester('NUMBER'));
        self::assertSame($this->tester('NEW-1'), $this->tester('NEW-2'), 'one user for one name');
        self::assertSame(self::NEW_PERSON_ID, $this->tester('NEW-1'), 'the same ID on the lab and the STS');
        self::assertSame(
            [['user_name' => 'New Person', 'interface_user_name' => '["New Person"]', 'testing_lab_id' => 1]],
            LegacyAppHarness::db()->rawQuery(
                'SELECT user_name, interface_user_name, testing_lab_id FROM user_details WHERE user_id = ?',
                [$this->tester('NEW-1')]
            )
        );
    }

    #[DataProvider('installs')]
    public function testAnythingButANameIsLeftAlone(string $install): void
    {
        $this->install($install);
        $this->user('u-lab-1', 'Ann Tester', 1);
        $testers = [
            'RIGHT' => 'u-lab-1',
            'UNKNOWN-UUID' => '3f2b8c1e-5d47-4a90-8e21-b7c6d5e4f3a2',
            'UNKNOWN-OLD' => 'abcdefghij1234567890kl',
            'UNKNOWN-NUMBER' => '12',
            'NOBODY' => null,
            'BLANK' => '',
            'NO-NAME' => '^2',
        ];
        foreach ($testers as $code => $tester) {
            $this->sample($code, 1, $tester);
        }
        $this->sample('NO-LAB', null, 'Ann Tester');

        $this->runScript();

        foreach ($testers as $code => $tester) {
            self::assertSame($tester, $this->tester($code), $code);
        }
        self::assertSame('Ann Tester', $this->tester('NO-LAB'));
        self::assertCount(1, LegacyAppHarness::db()->rawQuery('SELECT user_id FROM user_details'));
    }

    /** On an STS, a person who signs in there is not taken for a lab's tester. */
    public function testAnStsLoginIsNotTakenForTheTester(): void
    {
        $this->install('remoteuser');
        $this->user('u-sts', 'Ann Tester', null, login: 'ann');
        $this->sample('EID-1', 1, 'Ann Tester');

        $this->runScript();

        self::assertNotContains($this->tester('EID-1'), ['u-sts', 'Ann Tester']);
    }

    /** Nothing is sent again: the sample's other columns stay. */
    public function testTheSampleIsNotMarkedAsModified(): void
    {
        $this->install('vluser');
        $this->sample('EID-1', 1, 'Ann Tester');
        $read = fn(): array => array_diff_key(
            LegacyAppHarness::db()->rawQueryOne("SELECT * FROM form_eid WHERE sample_code = 'EID-1'"),
            ['tested_by' => 1]
        );
        $before = $read();

        $this->runScript();

        self::assertNotSame('Ann Tester', $this->tester('EID-1'));
        self::assertSame($before, $read());
        self::assertSame(self::MODIFIED, $before['last_modified_datetime']);
    }

    private function install(string $type): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM system_config WHERE name = 'sc_user_type'");
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => $type]);
    }

    private function user(string $id, string $name, ?int $labId, ?string $alias = null, ?string $login = null): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => $id, 'user_name' => $name, 'testing_lab_id' => $labId, 'interface_user_name' => $alias,
            'login_id' => $login, 'role_id' => 4, 'status' => 'active',
        ]);
    }

    private function sample(string $code, ?int $labId, ?string $tester): void
    {
        LegacyAppHarness::db()->insert('form_eid', [
            'vlsm_instance_id' => 'test', 'unique_id' => $code, 'sample_code' => $code, 'facility_id' => 10,
            'lab_id' => $labId, 'tested_by' => $tester, 'result_status' => 7, 'data_sync' => 1,
            'last_modified_datetime' => self::MODIFIED,
        ]);
    }

    private function tester(string $code): ?string
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT tested_by FROM form_eid WHERE sample_code = ?',
            [$code]
        )['tested_by'];
    }

    private function runScript(): void
    {
        $run = LegacyAppHarness::runCliInProcess('run-once/link-eid-testers-saved-by-name.php');
        self::assertSame(0, $run['exit'], $run['output']);
    }
}
