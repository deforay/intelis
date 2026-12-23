<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\STS\MetadataContactPersons;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS metadata endpoint answers anyone who asks, so the facility contact
 * persons it sends carry nothing that signs in as them: no login, password,
 * role, status or API token. Their other columns still go, because a lab
 * release from before September 2026 sets a column the STS leaves out to NULL.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class MetadataContactPersonsTest extends TestCase
{
    private const DATABASE = 'intelis_metadata_contact_persons_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['roles', 'user_details']);
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status) VALUES (1, 'Admin', 'AD', 'active')");
        $db->insert('user_details', [
            'user_id' => 'contact-1', 'user_name' => 'Clinic Contact', 'email' => 'contact@clinic.test',
            'phone_number' => '0700', 'interface_user_name' => '["CC"]', 'login_id' => 'contact',
            'password' => 'secret-hash', 'role_id' => 1, 'status' => 'active', 'api_token' => 'live-api-token',
            'api_token_generated_datetime' => '2026-12-01 10:00:00',
        ]);
        // A quote ended the string the lookup used to be built from.
        $db->insert('user_details', ['user_id' => "o'neil", 'user_name' => "O'Neil", 'api_token' => 'other-token']);
        $db->insert('user_details', ['user_id' => 'not-a-contact', 'user_name' => 'Someone Else']);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testContactPersonsGoWithoutWhatSignsInAsThem(): void
    {
        $facilities = [
            ['facility_id' => 1, 'contact_person' => 'contact-1'],
            ['facility_id' => 2, 'contact_person' => "o'neil"],
            ['facility_id' => 3, 'contact_person' => 'contact-1'],
            ['facility_id' => 4, 'contact_person' => ''],
            ['facility_id' => 5],
        ];

        $users = [];
        foreach ((new MetadataContactPersons(LegacyAppHarness::db()))->forFacilities($facilities) as $user) {
            $users[$user['user_id']] = $user;
        }

        ksort($users);
        self::assertSame(['contact-1', "o'neil"], array_keys($users), 'each contact person once, and only them');
        self::assertSame('Clinic Contact', $users['contact-1']['user_name']);
        self::assertSame('contact@clinic.test', $users['contact-1']['email']);
        self::assertSame('0700', $users['contact-1']['phone_number']);
        self::assertSame('["CC"]', $users['contact-1']['interface_user_name'], 'other columns still go');
        $secrets = [
            'login_id', 'password', 'role_id', 'status', 'api_token', 'api_token_generated_datetime',
            'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
            'api_integration_account',
        ];
        foreach ($users as $id => $user) {
            foreach ($secrets as $secret) {
                self::assertArrayNotHasKey($secret, $user, "$id goes without $secret");
            }
        }
    }

    public function testNoFacilitiesMeansNoUsers(): void
    {
        self::assertSame([], (new MetadataContactPersons(LegacyAppHarness::db()))->forFacilities([]));
    }
}
