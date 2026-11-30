<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\InterfaceApi\MySqlInterfaceInstallationRepository;
use App\Services\InstrumentInstallationResolver;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Which installation a lab's instrument activity is attributed to, through the
 * resolver's own lookup against interface_installations.
 *
 * An installation belongs to one lab. Another lab sending the same source
 * identifier does not pick up that installation, and does not take it over.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentInstallationResolverLabTest extends TestCase
{
    private const DATABASE = 'intelis_installation_resolver_test';

    private const LAB = 7;
    private const OTHER_LAB = 101;

    private const SOURCE = 'interface-aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    private const INSTALLATION = '11111111-2222-4333-8444-555555555555';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'facility_details', 'interface_installations',
        ]);
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function repository(): MySqlInterfaceInstallationRepository
    {
        return new MySqlInterfaceInstallationRepository(LegacyAppHarness::db());
    }

    private static function resolver(): InstrumentInstallationResolver
    {
        return new InstrumentInstallationResolver(LegacyAppHarness::db(), self::repository());
    }

    private static function installedAt(int $labId): void
    {
        self::repository()->registerObserved(
            self::INSTALLATION,
            self::SOURCE,
            $labId,
            'Bench analyzer',
            new DateTimeImmutable('2026-08-13 00:00:00')
        );
    }

    /** @return list<array<string, mixed>> */
    private static function rows(): array
    {
        return LegacyAppHarness::db()->rawQuery(
            'SELECT installation_id, facility_id FROM interface_installations ORDER BY installation_id'
        );
    }

    public function testAnotherLabsInstallationIsNotPickedUp(): void
    {
        self::installedAt(self::OTHER_LAB);

        $resolved = self::resolver()->resolve([['source_installation_id' => self::SOURCE]], self::LAB);

        self::assertSame([null], $resolved);
        self::assertSame(
            [['installation_id' => self::INSTALLATION, 'facility_id' => self::OTHER_LAB]],
            self::rows(),
            'the installation still belongs to the other lab, and no second one was made'
        );
    }

    /** One resolver serves a whole batch run, and what it learnt for one lab is not another's answer. */
    public function testAResolverServingSeveralLabsKeepsThemApart(): void
    {
        self::installedAt(self::OTHER_LAB);
        $resolver = self::resolver();
        $row = [['source_installation_id' => self::SOURCE]];

        self::assertSame([self::INSTALLATION], $resolver->resolve($row, self::OTHER_LAB));
        self::assertSame([null], $resolver->resolve($row, self::LAB));
    }

    /** The control for the refusal: the lab the installation belongs to resolves it. */
    public function testTheInstallationsOwnLabResolvesIt(): void
    {
        self::installedAt(self::LAB);

        self::assertSame(
            [self::INSTALLATION],
            self::resolver()->resolve([['source_installation_id' => self::SOURCE]], self::LAB)
        );
    }

    public function testASourceNotYetSeenIsRegisteredToTheLabThatSentIt(): void
    {
        $resolved = self::resolver()->resolve(
            [['source_installation_id' => self::SOURCE, 'machine_type' => 'roche-cobas-5800']],
            self::LAB
        );

        $rows = self::rows();
        self::assertCount(1, $rows);
        self::assertSame([$rows[0]['installation_id']], $resolved);
        self::assertSame(self::LAB, (int) $rows[0]['facility_id']);
    }
}
