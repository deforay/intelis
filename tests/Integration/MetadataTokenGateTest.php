<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\STS\MetadataTokenGate;
use App\Services\STS\TokensService;
use App\Utilities\DateUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Which metadata requests the STS answers, and with which settings
 * (MetadataTokenGate), against real MySQL.
 *
 * The STS serves older labs, which send no token, and newer ones, which do. A
 * lab that has sent its own token must send it from then on. The shared
 * secrets go without a token only while an active lab still sends none.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class MetadataTokenGateTest extends TestCase
{
    private const int LAB = 11;
    private const int OTHER_LAB = 8;
    private const int CLINIC = 30;

    private DatabaseService $db;
    private MetadataTokenGate $gate;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database('intelis_metadata_token_gate_test'), [
            'facility_details', 'global_config', 'system_config', 's_vlsm_instance',
        ]);
        $this->gate = ContainerRegistry::get(MetadataTokenGate::class);
        $this->addFacility(self::LAB, 2, 'lab-11-token', '2099-01-01 00:00:00');
        $this->addFacility(self::OTHER_LAB, 2, 'lab-8-token', '2099-01-01 00:00:00');
        $this->addFacility(self::CLINIC, 1, null, null);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function addFacility(int $id, int $type, ?string $token, ?string $expiry, string $status = 'active'): void
    {
        $this->db->insert('facility_details', [
            'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_type' => $type,
            'status' => $status, 'sts_token' => $token, 'sts_token_expiry' => $expiry,
            'facility_attributes' => json_encode([
                'lastHeartBeat' => DateUtility::getCurrentDateTime(),
                TokensService::LAST_TOKEN_SYNC_KEY => DateUtility::getCurrentDateTime(),
            ]),
        ]);
    }

    private function mark(int $labId): void
    {
        $this->gate->recordToken($labId);
    }

    private function marked(int $id): bool
    {
        return array_key_exists('metadataTokenSince', $this->attributes($id));
    }

    private function attributes(int $id): array
    {
        $row = $this->db->rawQueryOne('SELECT facility_attributes FROM facility_details WHERE facility_id = ?', [$id]);
        return json_decode((string) ($row['facility_attributes'] ?? 'null'), true) ?? [];
    }

    private function storedToken(int $id): ?string
    {
        $row = $this->db->rawQueryOne('SELECT sts_token FROM facility_details WHERE facility_id = ?', [$id]);
        return $row['sts_token'] ?? null;
    }

    public function testAnOlderLabIsAnsweredAsBeforeWithTheSecrets(): void
    {
        // Older labs send no token. Nothing about them has changed.
        self::assertSame(MetadataTokenGate::WITH_SECRETS, $this->gate->answer(self::LAB, null));
        self::assertSame(MetadataTokenGate::WITH_SECRETS, $this->gate->answer(self::LAB, ''));
        self::assertFalse($this->marked(self::LAB), 'a request without a token marks nothing');
    }

    public function testALabSendingItsOwnTokenIsAnsweredAndMarked(): void
    {
        self::assertSame(MetadataTokenGate::WITH_TOKEN, $this->gate->answer(self::LAB, 'lab-11-token'));

        self::assertTrue($this->marked(self::LAB));
        self::assertFalse($this->marked(self::OTHER_LAB), 'only the lab that sent it is marked');
        self::assertArrayHasKey('metadataTokenSince', $this->attributes(self::LAB));
        self::assertArrayNotHasKey('metadataTokenSince', $this->attributes(self::OTHER_LAB));
    }

    public function testAnExpiredTokenIsStillTheLabsAndIsNotReplaced(): void
    {
        $this->db->rawQuery(
            "UPDATE facility_details SET sts_token_expiry = '2026-01-01 00:00:00' WHERE facility_id = ?",
            [self::LAB]
        );

        self::assertSame(MetadataTokenGate::WITH_TOKEN, $this->gate->answer(self::LAB, 'lab-11-token'));

        // This answer does not carry a new token. Had the STS replaced it here,
        // the lab would hold a token the STS no longer takes, and every request
        // after this one would be refused.
        self::assertSame('lab-11-token', $this->storedToken(self::LAB));
        self::assertTrue(
            ContainerRegistry::get(TokensService::class)->tokenBelongsToFacility('lab-11-token', self::LAB),
            'get-token still renews it'
        );
    }

    public function testALabWhoseNewTokenNeverReachedItStillGetsTheSecrets(): void
    {
        $this->mark(self::LAB);
        $this->mark(self::OTHER_LAB);
        $this->addFacility(12, 2, null, null);
        $this->db->rawQuery(
            "UPDATE facility_details SET sts_token_expiry = '2026-01-01 00:00:00' WHERE facility_id = ?",
            [self::LAB]
        );
        // Another sync request found the token expired and replaced it.
        ContainerRegistry::get(TokensService::class)->createToken(self::LAB);

        self::assertTrue(MetadataTokenGate::sendsSecrets($this->gate->answer(self::LAB, 'lab-11-token')));
    }

    /** @return iterable<string, array{?string}> */
    public static function requestsWithoutTheLabsToken(): iterable
    {
        yield 'no token' => [null];
        yield 'an empty token' => [''];
        yield 'a made-up token' => ['made-up-token'];
        yield "another lab's valid token" => ['lab-8-token'];
    }

    #[DataProvider('requestsWithoutTheLabsToken')]
    public function testALabThatSentItsTokenIsAnsweredWithoutItAsAnOlderLab(?string $token): void
    {
        // A machine reinstalled with an older release sends no token.
        $this->mark(self::LAB);
        $this->addFacility(12, 2, null, null);

        self::assertSame(MetadataTokenGate::WITH_SECRETS, $this->gate->answer(self::LAB, $token), 'lab 12 sends none');

        $this->db->rawQuery('DELETE FROM facility_details WHERE facility_id IN (8, 12)');
        self::assertSame(
            MetadataTokenGate::WITHOUT_SECRETS,
            $this->gate->answer(self::LAB, $token),
            'all labs send it'
        );
        self::assertSame('lab-11-token', $this->storedToken(self::LAB), 'the request changes no token');
    }
    public function testEveryRequestWithTheLabsTokenGetsTheSecrets(): void
    {
        // A lab marked long ago, reinstalled: its setup sync had no token, so it
        // holds no secret, and asks only for settings newer than the ones it has.
        $this->db->rawQuery(
            "UPDATE facility_details
                SET facility_attributes = JSON_SET(facility_attributes, '$.metadataTokenSince', '2026-01-01 00:00:00')
                WHERE facility_id = ?",
            [self::LAB]
        );

        self::assertSame(MetadataTokenGate::WITH_TOKEN, $this->gate->answer(self::LAB, 'lab-11-token'));
        self::assertSame(MetadataTokenGate::WITH_TOKEN, $this->gate->answer(self::LAB, 'lab-11-token'));
    }
    #[DataProvider('requestsWithoutTheLabsToken')]
    public function testAnotherLabsTokenDoesNotMarkThisLab(?string $token): void
    {
        $this->gate->answer(self::LAB, $token);

        self::assertFalse($this->marked(self::LAB));
    }

    public function testTheSecretsNeedATokenOnceEveryActiveLabSendsOne(): void
    {
        $this->mark(self::LAB);
        self::assertSame(1, $this->gate->activeLabsWithoutToken());
        self::assertSame(
            MetadataTokenGate::WITH_SECRETS,
            $this->gate->answer(self::OTHER_LAB, null),
            'lab 8 sends no token yet, so it still gets the secrets without one'
        );

        $this->mark(self::OTHER_LAB);
        self::assertSame(0, $this->gate->activeLabsWithoutToken());
        self::assertTrue($this->gate->secretsNeedToken());
        self::assertTrue(
            MetadataTokenGate::sendsSecrets($this->gate->answer(self::LAB, 'lab-11-token')),
            'a lab with its token still gets them'
        );
        self::assertSame(MetadataTokenGate::WITHOUT_SECRETS, $this->gate->answer(self::LAB + 1, null), 'no such lab');
    }

    public function testAnOlderLabGetsNoSecretsOnceEveryActiveLabSendsAToken(): void
    {
        $this->mark(self::LAB);
        // Lab 8 has not synced for longer than ACTIVE_DAYS, so it no longer counts.
        $this->db->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_SET(facility_attributes, '$.lastTokenSync', ?)
                WHERE facility_id = ?",
            [date('Y-m-d H:i:s', strtotime('-' . (MetadataTokenGate::ACTIVE_DAYS + 1) . ' days')), self::OTHER_LAB]
        );

        self::assertSame(MetadataTokenGate::WITHOUT_SECRETS, $this->gate->answer(self::OTHER_LAB, null));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function labsThatDoNotCount(): iterable
    {
        $longAgo = date('Y-m-d H:i:s', strtotime('-' . (MetadataTokenGate::ACTIVE_DAYS + 1) . ' days'));
        yield 'an inactive lab' => ['status', 'inactive'];
        yield 'a lab that never synced' => ['facility_attributes', null];
        yield 'a lab with no sync dates' => ['facility_attributes', '{}'];
        yield 'a lab last seen long ago' => ['facility_attributes', json_encode(['lastTokenSync' => $longAgo])];
        // Requests without the lab's token write these: any metadata request
        // writes the heartbeat, and an API user's request the sync dates.
        $now = date('Y-m-d H:i:s');
        yield 'a lab seen only by dates others write' => [
            'facility_attributes',
            json_encode([
                'lastHeartBeat' => $now, 'lastResultsSync' => $now, 'lastRequestsSync' => $now,
                'lastTokenSync' => $longAgo,
            ]),
        ];
    }

    #[DataProvider('labsThatDoNotCount')]
    public function testOnlyActiveLabsThatSyncedRecentlyKeepTheSecretsOpen(string $column, mixed $value): void
    {
        $this->mark(self::LAB);
        $this->db->rawQuery(
            "UPDATE facility_details SET `$column` = ? WHERE facility_id = ?",
            [$value, self::OTHER_LAB]
        );

        self::assertSame(0, $this->gate->activeLabsWithoutToken());
    }

    public function testARequestWithTheLabsTokenKeepsItActive(): void
    {
        $this->mark(self::LAB);
        $this->db->rawQuery(
            'UPDATE facility_details SET facility_attributes = NULL WHERE facility_id = ?',
            [self::OTHER_LAB]
        );
        self::assertSame(0, $this->gate->activeLabsWithoutToken());

        self::assertTrue(ContainerRegistry::get(TokensService::class)->validateToken('lab-8-token', self::OTHER_LAB));

        self::assertSame(1, $this->gate->activeLabsWithoutToken());
    }

    public function testAClinicIsNotALabAndGetsNoSecrets(): void
    {
        self::assertFalse($this->gate->isLab(self::CLINIC));
        self::assertSame(MetadataTokenGate::WITHOUT_SECRETS, $this->gate->answer(self::CLINIC, null));
        self::assertSame(1 + 1, $this->gate->activeLabsWithoutToken(), 'a clinic is not counted as a lab');
    }

    /** @return iterable<string, array{?int}> */
    public static function requestsThatNameNoLab(): iterable
    {
        yield 'no lab id' => [null];
        yield 'lab id 0' => [0];
        yield 'a lab this STS does not have' => [99];
    }

    #[DataProvider('requestsThatNameNoLab')]
    public function testARequestThatNamesNoLabNeverGetsTheSecrets(?int $labId): void
    {
        self::assertSame(MetadataTokenGate::WITHOUT_SECRETS, $this->gate->answer($labId, 'lab-11-token'));
    }

    public function testTheFirstTokenDateIsKept(): void
    {
        $this->db->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_SET(facility_attributes, '$.metadataTokenSince', ?)
                WHERE facility_id = ?",
            ['2026-03-01 10:00:00', self::LAB]
        );

        $this->gate->recordToken(self::LAB);

        self::assertSame('2026-03-01 10:00:00', $this->attributes(self::LAB)['metadataTokenSince']);
        self::assertArrayHasKey('lastHeartBeat', $this->attributes(self::LAB), 'the other attributes stay');
    }

    public function testALabWithNoAttributesYetIsMarked(): void
    {
        $this->db->rawQuery(
            'UPDATE facility_details SET facility_attributes = NULL WHERE facility_id = ?',
            [self::LAB]
        );

        $this->gate->recordToken(self::LAB);

        self::assertTrue($this->marked(self::LAB));
    }

    public function testRedactedForTrackingTakesOutOnlyTheSecretValues(): void
    {
        $response = [
            'globalConfig' => [
                ['name' => 'key', 'value' => 'patient-data-key', 'updated_datetime' => 'x'],
                ['name' => 'smart_connect_enrollment_key', 'value' => 'enrol'],
                ['name' => 'vl_form', 'value' => '7'],
            ],
            'facilities' => [['facility_id' => 1, 'value' => 'kept']],
        ];

        $tracked = MetadataTokenGate::redactedForTracking($response);

        self::assertSame(
            ['key' => '[redacted]', 'smart_connect_enrollment_key' => '[redacted]', 'vl_form' => '7'],
            array_column($tracked['globalConfig'], 'value', 'name')
        );
        self::assertSame('x', $tracked['globalConfig'][0]['updated_datetime']);
        self::assertSame($response['facilities'], $tracked['facilities']);
        self::assertSame(['facilities' => []], MetadataTokenGate::redactedForTracking(['facilities' => []]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function answers(): iterable
    {
        yield 'without the secrets' => [MetadataTokenGate::WITHOUT_SECRETS, false];
        yield 'with the secrets' => [MetadataTokenGate::WITH_SECRETS, true];
        yield 'with the token' => [MetadataTokenGate::WITH_TOKEN, true];
    }

    #[DataProvider('answers')]
    public function testWhichAnswersCarryTheSecrets(string $answer, bool $sends): void
    {
        self::assertSame($sends, MetadataTokenGate::sendsSecrets($answer));
    }

    public function testWithSecretRowsPutsTheSecretsInPlaceOfAnyAskedFor(): void
    {
        $asked = [
            ['name' => 'vl_form', 'value' => '1'],
            ['name' => 'key', 'value' => 'stale'],
        ];
        $secrets = [
            ['name' => 'key', 'value' => 'patient-data-key'],
            ['name' => 'smart_connect_enrollment_key', 'value' => 'enrol'],
            ['name' => 'vl_form', 'value' => 'not a secret'],
        ];

        self::assertSame(
            [
                ['name' => 'vl_form', 'value' => '1'],
                ['name' => 'key', 'value' => 'patient-data-key'],
                ['name' => 'smart_connect_enrollment_key', 'value' => 'enrol'],
            ],
            MetadataTokenGate::withSecretRows($asked, $secrets)
        );
    }

    private function addSetting(string $name, string $value, ?string $remoteSyncNeeded = 'yes'): void
    {
        $this->db->insert('global_config', [
            'display_name' => $name, 'name' => $name, 'value' => $value, 'remote_sync_needed' => $remoteSyncNeeded,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string ...$names): array
    {
        return array_map(static fn(string $name): array => ['name' => $name, 'value' => "asked-$name"], $names);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function names(array $rows): array
    {
        return array_column($rows, 'value', 'name');
    }

    public function testATokenSendsTheSecretsTheLabDidNotAskFor(): void
    {
        $this->addSetting('key', 'patient-data-key');
        $this->addSetting('smart_connect_enrollment_key', 'enrol');
        $this->addSetting('vl_form', '7');

        // The lab asked only for vl_form: the secrets are older than its newest setting.
        self::assertSame(
            ['vl_form' => 'asked-vl_form', 'key' => 'patient-data-key', 'smart_connect_enrollment_key' => 'enrol'],
            self::names($this->gate->globalConfigFor(MetadataTokenGate::WITH_TOKEN, self::rows('vl_form')))
        );
    }

    public function testATokenSendsOnlySecretsThatLabsGet(): void
    {
        $this->addSetting('key', 'patient-data-key');
        $this->addSetting('smart_connect_enrollment_key', 'enrol', 'no');

        self::assertSame(
            ['key' => 'patient-data-key'],
            self::names($this->gate->globalConfigFor(MetadataTokenGate::WITH_TOKEN, []))
        );
    }

    public function testOtherAnswersSendWhatWasAskedForWithOrWithoutTheSecrets(): void
    {
        $this->addSetting('key', 'patient-data-key');
        $asked = self::rows('vl_form', 'key');

        self::assertSame($asked, $this->gate->globalConfigFor(MetadataTokenGate::WITH_SECRETS, $asked));
        self::assertSame(
            ['vl_form' => 'asked-vl_form'],
            self::names($this->gate->globalConfigFor(MetadataTokenGate::WITHOUT_SECRETS, $asked))
        );
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function secretRows(): iterable
    {
        yield 'the patient data key' => [['name' => 'key'], true];
        yield 'the Smart Connect key' => [['name' => 'smart_connect_enrollment_key'], true];
        yield 'another setting' => [['name' => 'vl_form'], false];
        yield 'a row with no name' => [['value' => 'key'], false];
        yield 'not a row' => ['key', false];
    }

    #[DataProvider('secretRows')]
    public function testIsSecret(mixed $row, bool $secret): void
    {
        self::assertSame($secret, MetadataTokenGate::isSecret($row));
    }

    public function testWithoutSecretsDropsOnlyTheSharedSecrets(): void
    {
        $rows = [
            ['name' => 'key', 'value' => 'patient-data-key'],
            ['name' => 'smart_connect_enrollment_key', 'value' => 'enrol'],
            ['name' => 'vl_form', 'value' => '1'],
            ['name' => 'keys', 'value' => 'x'],
        ];

        self::assertSame(
            [['name' => 'vl_form', 'value' => '1'], ['name' => 'keys', 'value' => 'x']],
            MetadataTokenGate::withoutSecrets($rows)
        );
    }
}
