<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\InterfaceApiException;
use App\Repositories\InterfaceApi\MySqlInterfaceInstallationRepository;
use App\Services\InterfaceApi\InterfaceCredentialService;
use App\Services\InterfaceApi\InterfaceInstallationService;
use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The facility rules of the MySQL installation repository, the one the server uses.
 *
 * InterfaceInstallationServiceTest runs the service against an in-memory stand-in,
 * so the rules written in SQL are only proved here: a code is issued only for an
 * active facility, an installation belongs to one facility, and nothing one facility
 * does reaches another facility's installations or codes.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfaceInstallationRepositoryTest extends TestCase
{
    private const DATABASE = 'intelis_interface_install_repository_test';

    private InterfaceInstallationService $service;
    private MySqlInterfaceInstallationRepository $repository;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'facility_details', 'interface_installations', 'interface_activation_codes', 'instrument_activity_log',
        ]);
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_code, facility_type, status)
             VALUES (1, 'Lab One', 'L1', 2, 'active'), (2, 'Lab Two', 'L2', 2, 'active'),
                    (3, 'Closed Lab', 'L3', 2, 'inactive')"
        );

        $this->repository = new MySqlInterfaceInstallationRepository($db);
        $this->service = new InterfaceInstallationService($this->repository, new InterfaceCredentialService());
        $this->now = new DateTimeImmutable();
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function assertRefused(string $errorCode, Closure $call): void
    {
        try {
            $call();
        } catch (InterfaceApiException $exception) {
            self::assertSame($errorCode, $exception->getErrorCode());
            return;
        }
        self::fail("Expected $errorCode.");
    }

    private function code(int $facilityId): string
    {
        return $this->service->createActivationCode($facilityId, 30, 'test', $this->now)['activationCode'];
    }

    /** @return array<string, mixed> */
    private function activate(int $facilityId, string $source): array
    {
        return $this->service->activate($this->code($facilityId), $source, "Bench $source", $this->now);
    }

    private static function rows(string $sql, array $params = []): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne("SELECT COUNT(*) AS n FROM $sql", $params)['n'];
    }

    #[RunInSeparateProcess]
    public function testACodeIsIssuedOnlyForAnActiveFacility(): void
    {
        self::assertRefused('invalid_facility', fn() => $this->code(3));
        self::assertRefused('invalid_facility', fn() => $this->code(99));
        self::assertSame(0, self::rows('interface_activation_codes'), 'no code was stored');

        $this->code(1);
        self::assertSame(1, self::rows('interface_activation_codes WHERE facility_id = 1'));
    }

    #[RunInSeparateProcess]
    public function testACodeForAFacilityClosedSinceDoesNotActivateAndIsNotSpent(): void
    {
        $code = $this->code(1);
        LegacyAppHarness::db()->rawQuery("UPDATE facility_details SET status = 'inactive' WHERE facility_id = 1");

        self::assertRefused(
            'facility_unavailable',
            fn() => $this->service->activate($code, 'source-closed-001', 'Bench', $this->now)
        );
        self::assertSame(0, self::rows('interface_installations'));
        self::assertSame(0, self::rows('interface_activation_codes WHERE used_at IS NOT NULL'));
    }

    #[RunInSeparateProcess]
    public function testTheCredentialCarriesTheFacilityOfTheCode(): void
    {
        $activation = $this->activate(2, 'source-lab-two-001');

        $installation = $this->service->authenticate($activation['credential'], 'results:write');

        self::assertSame(2, (int) $installation['facility_id']);
    }

    #[RunInSeparateProcess]
    public function testAnotherFacilityCannotTakeOverARegisteredSource(): void
    {
        $first = $this->activate(1, 'source-shared-001');
        $code = $this->code(2);

        self::assertRefused(
            'source_facility_conflict',
            fn() => $this->service->activate($code, 'source-shared-001', 'Taken', $this->now)
        );

        self::assertSame(1, self::rows('interface_installations'));
        self::assertSame(
            1,
            (int) $this->service->authenticate($first['credential'], 'connection:read')['facility_id'],
            'the installation still belongs to the first facility'
        );
        self::assertSame(
            0,
            self::rows('interface_activation_codes WHERE facility_id = 2 AND used_at IS NOT NULL'),
            'the refused code is not spent'
        );
    }

    #[RunInSeparateProcess]
    public function testAnObservedToolIsClaimedOnlyByItsOwnFacility(): void
    {
        $observed = $this->repository->registerObserved(
            '11111111-1111-4111-8111-111111111111',
            'source-observed-001',
            1,
            'Seen reporting',
            $this->now
        );
        self::assertSame('11111111-1111-4111-8111-111111111111', $observed);

        $otherLabsCode = $this->code(2);
        self::assertRefused(
            'source_facility_conflict',
            fn() => $this->service->activate($otherLabsCode, 'source-observed-001', 'Claim', $this->now)
        );
        $row = $this->repository->findInstallation('11111111-1111-4111-8111-111111111111');
        self::assertSame('observed', $row['status']);
        self::assertNull($row['credential_hash'], 'no credential was attached');

        $claimed = $this->service->activate($this->code(1), 'source-observed-001', 'Claim', $this->now);
        self::assertSame('11111111-1111-4111-8111-111111111111', $claimed['installationId']);
    }

    #[RunInSeparateProcess]
    public function testAToolIsNotRegisteredForAnotherOrAClosedFacility(): void
    {
        $id = $this->repository->registerObserved(
            '22222222-2222-4222-8222-222222222222',
            'source-observed-002',
            1,
            'Lab One tool',
            $this->now
        );
        self::assertNotNull($id);

        self::assertNull(
            $this->repository->registerObserved(
                '33333333-3333-4333-8333-333333333333',
                'source-observed-002',
                2,
                'Lab Two claims it',
                $this->now
            ),
            "Lab Two's events are not attributed to Lab One's tool"
        );
        self::assertNull(
            $this->repository->registerObserved(
                '44444444-4444-4444-8444-444444444444',
                'source-observed-003',
                3,
                'Closed',
                $this->now
            )
        );
        self::assertSame(1, self::rows('interface_installations'));
        self::assertSame(1, (int) $this->repository->findInstallation($id)['facility_id']);
    }

    #[RunInSeparateProcess]
    public function testAReconnectCodeNamesAnInstallationOfItsOwnFacilityOnly(): void
    {
        $labOne = $this->activate(1, 'source-reconnect-001');

        self::assertRefused(
            'installation_not_found',
            fn() => $this->service->createReconnectCode(2, $labOne['installationId'], 30, 'test', $this->now)
        );
        self::assertSame(0, self::rows("interface_activation_codes WHERE purpose = 'reconnect'"));

        // Issued while it belonged to Lab One, used after it moved to Lab Two.
        $code = $this->service->createReconnectCode(1, $labOne['installationId'], 30, 'test', $this->now);
        LegacyAppHarness::db()->rawQuery(
            'UPDATE interface_installations SET facility_id = 2 WHERE installation_id = ?',
            [$labOne['installationId']]
        );
        self::assertRefused(
            'reconnect_facility_conflict',
            fn() => $this->service->activate($code['activationCode'], null, null, $this->now)
        );
        self::assertSame(
            1,
            (int) $this->repository->findInstallation($labOne['installationId'])['credential_version'],
            'the credential was not rotated'
        );
    }

    #[RunInSeparateProcess]
    public function testAFacilityRevokesOnlyItsOwnInstallationsAndCodes(): void
    {
        $labOne = $this->activate(1, 'source-revoke-001');
        $labOneCode = $this->service->createActivationCode(1, 30, 'test', $this->now);

        self::assertFalse($this->service->revokeForFacility($labOne['installationId'], 2, $this->now));
        self::assertFalse($this->service->revokeActivationCode($labOneCode['activationCodeId'], 2, $this->now));
        self::assertSame(
            1,
            (int) $this->service->authenticate($labOne['credential'], 'connection:read')['facility_id'],
            'still active'
        );
        self::assertSame(0, self::rows('interface_activation_codes WHERE revoked_at IS NOT NULL'));

        self::assertTrue($this->service->revokeForFacility($labOne['installationId'], 1, $this->now));
        self::assertTrue($this->service->revokeActivationCode($labOneCode['activationCodeId'], 1, $this->now));
        self::assertRefused(
            'invalid_credential',
            fn() => $this->service->authenticate($labOne['credential'], 'connection:read')
        );
    }

    /**
     * A revoke names one installation or code. The facility's others stay as
     * they were.
     */
    #[RunInSeparateProcess]
    public function testARevokeLeavesTheFacilitysOtherInstallationsAndCodes(): void
    {
        $first = $this->activate(1, 'source-sibling-001');
        $second = $this->activate(1, 'source-sibling-002');
        $third = $this->activate(1, 'source-sibling-003');
        $firstCode = $this->service->createActivationCode(1, 30, 'test', $this->now);
        $secondCode = $this->service->createActivationCode(1, 30, 'test', $this->now);

        self::assertTrue($this->service->revokeForFacility($first['installationId'], 1, $this->now));
        self::assertTrue($this->service->revoke($second['installationId'], $this->now));
        self::assertTrue($this->service->revokeActivationCode($firstCode['activationCodeId'], 1, $this->now));

        self::assertSame(
            1,
            (int) $this->service->authenticate($third['credential'], 'connection:read')['facility_id'],
            'another installation of the facility was revoked'
        );
        self::assertSame(
            0,
            self::rows(
                'interface_activation_codes WHERE activation_code_id = ? AND revoked_at IS NOT NULL',
                [$secondCode['activationCodeId']]
            ),
            'another code of the facility was revoked'
        );
    }

    /**
     * A code already used, or already revoked, cannot be revoked. Its revoked
     * time stays the one it had.
     */
    #[RunInSeparateProcess]
    public function testAUsedOrRevokedCodeIsNotRevokedAgain(): void
    {
        $used = $this->service->createActivationCode(1, 30, 'test', $this->now);
        $this->service->activate($used['activationCode'], 'source-used-001', 'Bench used', $this->now);
        $revoked = $this->service->createActivationCode(1, 30, 'test', $this->now);
        self::assertTrue($this->service->revokeActivationCode($revoked['activationCodeId'], 1, $this->now));
        $revokedAt = LegacyAppHarness::db()->rawQueryOne(
            'SELECT revoked_at FROM interface_activation_codes WHERE activation_code_id = ?',
            [$revoked['activationCodeId']]
        )['revoked_at'];

        $later = $this->now->modify('+1 day');
        self::assertFalse($this->service->revokeActivationCode($used['activationCodeId'], 1, $later));
        self::assertFalse($this->service->revokeActivationCode($revoked['activationCodeId'], 1, $later));

        self::assertSame(0, self::rows(
            'interface_activation_codes WHERE activation_code_id = ? AND revoked_at IS NOT NULL',
            [$used['activationCodeId']]
        ));
        self::assertSame($revokedAt, LegacyAppHarness::db()->rawQueryOne(
            'SELECT revoked_at FROM interface_activation_codes WHERE activation_code_id = ?',
            [$revoked['activationCodeId']]
        )['revoked_at']);
    }

    #[RunInSeparateProcess]
    public function testAFacilityListsOnlyItsOwnInstallationsAndActivity(): void
    {
        $labOne = $this->activate(1, 'source-list-001');
        $labTwo = $this->activate(2, 'source-list-002');
        $db = LegacyAppHarness::db();
        foreach ([[1, $labOne['installationId'], 'Abbott'], [2, $labTwo['installationId'], 'Roche']] as $event) {
            $db->insert('instrument_activity_log', [
                'event_uid' => uniqid('e', true), 'lab_id' => $event[0], 'installation_id' => $event[1],
                'event_type' => 'result', 'event_category' => 'results',
                'occurred_at' => '2026-11-01 10:00:00', 'machine_type' => $event[2],
            ]);
        }

        $listed = $this->service->listInstallations(1);

        self::assertSame([$labOne['installationId']], array_column($listed, 'installation_id'));
        self::assertSame('Abbott', $listed[0]['activity_machines']);
        self::assertSame(
            [$labOne['installationId']],
            array_keys($this->repository->activitySummary(1)),
            "Lab Two's activity is not counted for Lab One"
        );
    }
}
