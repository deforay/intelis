<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * Reserving a row for a new request: insert-sample records the row it reserves, a save uses
 * the reservation up, and a failed save gives it back.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleReservationLabScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_reservation_lab_scope_test';
    }

    /** @return iterable<string, array{string, string}> */
    public static function reserveEndpoints(): iterable
    {
        foreach (self::addHandlers() as $name => [$testType, $path]) {
            yield $name => [$testType, dirname($path) . '/insert-sample.php'];
        }
    }

    /**
     * Each module's insert-sample records the row it reserves, under the key its
     * add save checks. Without it, every add save of that module is refused.
     */
    #[RunInSeparateProcess]
    #[DataProvider('reserveEndpoints')]
    public function testInsertSampleRecordsTheRowItReserves(string $testType, string $path): void
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        self::signIn();

        self::assertNull(self::drive($path, [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'province' => '',
        ]));

        $newest = LegacyAppHarness::db()->rawQueryOne("SELECT MAX($primaryKey) AS id FROM $table");
        self::assertGreaterThan(0, (int) $newest['id'], 'a row is reserved');
        self::assertSame([(int) $newest['id']], $_SESSION['reservedSampleIds'][$testType] ?? null);
    }

    /**
     * A row reserved with another lab's id carries the operator's own lab. Kept
     * as posted, the add save then refused the row the operator had just reserved.
     */
    #[RunInSeparateProcess]
    #[DataProvider('reserveEndpoints')]
    public function testInsertSampleReservesTheRowForTheOperatorsOwnLab(string $testType, string $path): void
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        self::signIn();

        self::assertNull(self::drive($path, [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::OTHER_LAB,
            'province' => '',
        ]));

        $newest = LegacyAppHarness::db()->rawQueryOne("SELECT MAX($primaryKey) AS id FROM $table");
        $id = (int) $newest['id'];
        self::assertGreaterThan(0, $id, 'a row is reserved');
        $row = self::row($testType, $id);
        self::assertSame(self::LAB, (int) $row['lab_id']);
        $queued = LegacyAppHarness::db()->rawQueryOne(
            "SELECT lab_id FROM queue_sample_code_generation WHERE unique_id = ?",
            [$row['unique_id']]
        );
        self::assertSame(self::LAB, (int) ($queued['lab_id'] ?? 0), 'the code is made for the own lab');
        self::access()->assertCanComplete($testType, $id);
    }

    /** An operator with no lab assigned reserves no row: no lab is theirs. */
    #[RunInSeparateProcess]
    public function testInsertSampleReservesNothingForAnOperatorWithNoLab(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => null,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);

        self::assertNull(self::drive('/vl/requests/insert-sample.php', [
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::OTHER_LAB,
            'province' => '',
        ]));

        self::assertSame(0, (int) LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM form_vl')['n']);
        self::assertArrayNotHasKey('reservedSampleIds', $_SESSION);
    }

    public function testAReservationTakenByAFailedSaveIsGivenBack(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $id);
        self::access()->assertCanComplete('vl', $id);

        self::access()->restoreReservation();

        self::assertSame([$id], $_SESSION['reservedSampleIds']['vl']);
    }

    /** Once the request row is saved, a later failure gives nothing back. */
    public function testASavedRequestKeepsItsReservationUsed(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $id);
        self::access()->assertCanComplete('vl', $id);
        self::access()->keepReservationUsed();

        self::access()->restoreReservation();

        self::assertSame([], $_SESSION['reservedSampleIds']['vl']);
    }

    public function testARefusalGivesNoReservationBack(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        try {
            self::access()->assertCanComplete('vl', $id);
            self::fail('an id this session did not reserve is refused');
        } catch (SystemException) {
        }

        self::access()->restoreReservation();

        self::assertArrayNotHasKey('reservedSampleIds', $_SESSION, 'the refused id is not made a reservation');
    }

    /** A save that fails writes nothing, so its reservation stays for a second try. */
    #[RunInSeparateProcess]
    public function testAFailedAddSaveKeepsItsReservation(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        $before = self::row('vl', $id);
        // The save fails at the database, after the reservation check.
        LegacyAppHarness::db()->rawQuery(
            "ALTER TABLE form_vl ADD CONSTRAINT no_fail_art CHECK (patient_art_no IS NULL OR patient_art_no <> 'FAIL')"
        );
        self::signIn();
        self::reserve('vl', $id);

        $post = self::addPost('vl', 'vlSampleId', $id);
        $post['artNo'] = 'FAIL';
        $failure = self::drive('/vl/requests/add-vl-request-helper.php', $post);

        self::assertSame(500, $failure?->getCode(), 'the save failed');
        self::assertEquals($before, self::row('vl', $id), 'nothing was saved');
        self::assertSame([$id], $_SESSION['reservedSampleIds']['vl'], 'the reservation is given back');
    }

    public function testOnlyTheLatestReservationsAreKept(): void
    {
        self::signIn();
        for ($id = 1; $id <= 60; $id++) {
            self::reserve('vl', $id);
        }

        self::assertSame(range(11, 60), $_SESSION['reservedSampleIds']['vl']);
    }
}
