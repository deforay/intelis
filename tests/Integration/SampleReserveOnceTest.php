<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\AppRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

use const SAMPLE_STATUS\CANCELLED;

/**
 * An add page that lost the answer to its save tries again. It gets the row that is
 * already there. It used to get a second row, and the first one stayed behind as an
 * incomplete sample.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleReserveOnceTest extends SampleLabScopeTestCase
{
    private const KEY = '00112233445566778899aabbccddeeff';

    protected static function databaseName(): string
    {
        return 'intelis_reserve_once_test';
    }

    /**
     * Posts the form to the test's insert-sample.php and returns the row id it answers.
     * The page is loaded here because the app's handler runs a page once per process.
     *
     * @param array<string, string> $change
     */
    private static function save(string $testType, array $change = []): int
    {
        $handlers = array_column(iterator_to_array(self::addHandlers(), false), 1, 0);
        $path = dirname($handlers[$testType]) . '/insert-sample.php';
        AppRegistry::set('request', LegacyAppHarness::withPost($change + [
            'reservationKey' => self::KEY,
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'province' => '',
            'provinceId' => '3',
            'testType' => '7',
        ], $path));
        ob_start();
        try {
            require APPLICATION_PATH . $path;
        } finally {
            // On the command line only, the Sample ID queue prints its progress before the answer.
            $lines = explode("\n", trim((string) ob_get_clean()));
            $answer = end($lines);
        }
        self::assertGreaterThan(0, (int) $answer, "$path answers with a row");
        return (int) $answer;
    }

    /** @return list<int> */
    private static function ids(string $testType): array
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        $rows = LegacyAppHarness::db()->rawQuery("SELECT $primaryKey AS id FROM $table ORDER BY $primaryKey");
        return array_map(intval(...), array_column($rows, 'id'));
    }

    /** @return iterable<string, array{string}> */
    public static function everyTestType(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('everyTestType')]
    public function testASaveTriedAgainKeepsOneRow(string $testType): void
    {
        self::signIn();
        $first = self::save($testType);
        // The user corrected another field before trying again.
        $again = self::save($testType, ['patientId' => 'P-1']);

        self::assertSame($first, $again);
        $ids = self::ids($testType);
        self::assertSame([$first], $ids);
        self::assertSame($ids, $_SESSION['reservedSampleIds'][$testType]);
        $queued = LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM queue_sample_code_generation');
        self::assertSame(1, (int) $queued['n'], 'one Sample ID is asked for');
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function differentSaves(): iterable
    {
        yield 'another opened page' => [['reservationKey' => str_repeat('a', 32)]];
        yield 'a page from before this change' => [['reservationKey' => '']];
        yield 'another date' => [['sampleCollectionDate' => '2026-10-01 09:00:00']];
        yield 'another province' => [['provinceId' => '4']];
        yield 'another prefix' => [['prefix' => 'HPV']];
        yield 'another test' => [['testType' => '8']];
    }

    /** @param array<string, string> $change */
    #[RunInSeparateProcess]
    #[DataProvider('differentSaves')]
    public function testADifferentSaveGetsItsOwnRow(array $change): void
    {
        self::signIn();
        self::save('generic-tests');
        self::save('generic-tests', $change);

        self::assertCount(2, self::ids('generic-tests'));
    }

    #[RunInSeparateProcess]
    public function testAKeyThatIsNotOneMakesARowEachTime(): void
    {
        self::signIn();
        self::save('vl', ['reservationKey' => 'x']);
        self::save('vl', ['reservationKey' => 'x']);

        self::assertCount(2, self::ids('vl'));
    }

    /** Back after a finished save, then Save again: that is a new sample, never the saved one. */
    #[RunInSeparateProcess]
    public function testASavedRequestIsNeverGivenOutAgain(): void
    {
        self::signIn();
        self::save('vl');
        [$first] = self::ids('vl');
        self::access()->assertCanComplete('vl', $first);
        self::access()->keepReservationUsed();

        self::save('vl');

        self::assertCount(2, self::ids('vl'));
        self::assertNotContains($first, $_SESSION['reservedSampleIds']['vl']);
    }

    /** The final save failed and gave the reservation back: the next try uses the same row. */
    #[RunInSeparateProcess]
    public function testAReservationGivenBackIsUsedAgain(): void
    {
        self::signIn();
        self::save('vl');
        [$first] = self::ids('vl');
        self::access()->assertCanComplete('vl', $first);
        self::access()->restoreReservation();

        self::save('vl');

        self::assertSame([$first], self::ids('vl'));
    }

    /** @return iterable<string, array{string}> */
    public static function changesBySomeone(): iterable
    {
        yield 'completed' => ["patient_art_no = 'P-9'"];
        yield 'cancelled' => ['data_sync = 0, result_status = ' . CANCELLED];
    }

    /** Someone completed the row from the request list in the meantime. Their work stays. */
    #[RunInSeparateProcess]
    #[DataProvider('changesBySomeone')]
    public function testARowSomeoneChangedIsLeftAlone(string $change): void
    {
        self::signIn();
        self::save('vl');
        LegacyAppHarness::db()->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES (' . CANCELLED . ", 'Cancelled')"
        );
        // In the same second as the save, so the last modified time stays the same.
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET $change");

        self::save('vl');

        self::assertCount(2, self::ids('vl'));
    }

    /** A result saved for the sample must never be replaced by the page that reserved it. */
    public function testARowWithTestResultsIsNotUsedAgain(): void
    {
        $first = self::seed('tb', self::LAB);
        self::signIn();
        $post = ['reservationKey' => self::KEY];
        self::access()->reserveOnce('tb', $post, static fn(): array => ['id' => $first, 'uniqueId' => 'first']);
        self::assertNotFalse(LegacyAppHarness::db()->insert('tb_tests', ['tb_id' => $first, 'lab_id' => self::LAB]));

        $again = self::access()->reserveOnce('tb', $post, static fn(): array => ['id' => 999, 'uniqueId' => 'new']);

        self::assertSame(999, $again['id']);
    }

    /** The Sample ID and the sync marks arrive on their own. Nobody edited the row. */
    #[RunInSeparateProcess]
    public function testARowThatOnlyGotItsSampleIdIsUsedAgain(): void
    {
        self::signIn();
        $first = self::save('vl');
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET sample_code = 'VL0926-9', sample_code_format = 'VL0926', sample_code_key = 9,
                remote_sample_code = 'RVL0926-9', result_status = 9, data_sync = 1,
                form_attributes = '{\"syncTransactionId\": \"a\"}'"
        );

        self::assertSame($first, self::save('vl'));
    }

    #[RunInSeparateProcess]
    public function testARowMovedToAnotherLabIsNotRead(): void
    {
        // Referred to the other lab, so that lab may open the row. The query must still leave it out.
        $first = self::seed('tb', self::LAB, ['referred_to_lab_id' => self::OTHER_LAB]);
        self::signIn();
        $post = ['reservationKey' => self::KEY];
        self::access()->reserveOnce('tb', $post, static fn(): array => ['id' => $first, 'uniqueId' => 'first']);
        $_SESSION['labId'] = self::OTHER_LAB;

        $again = self::access()->reserveOnce('tb', $post, static fn(): array => ['id' => 999, 'uniqueId' => 'new']);

        self::assertSame(999, $again['id']);
    }

    /** The add save would refuse the reserved row for its first facility, corrected or not. */
    public function testARowAtAFacilityTheUserMayNotOpenIsNotUsedAgain(): void
    {
        $first = self::seed('vl', self::LAB);
        self::signIn();
        $post = ['reservationKey' => self::KEY];
        self::access()->reserveOnce('vl', $post, static fn(): array => ['id' => $first, 'uniqueId' => 'first']);
        $_SESSION['facilityMap'] = '12';

        $again = self::access()->reserveOnce('vl', $post, static fn(): array => ['id' => 999, 'uniqueId' => 'new']);

        self::assertSame(999, $again['id']);
    }

    /** @return iterable<string, array{string}> */
    public static function detailsThatStay(): iterable
    {
        foreach (['province', 'provinceId', 'provinceCode', 'prefix', 'testType', 'labId'] as $field) {
            yield $field => [$field];
        }
    }

    #[DataProvider('detailsThatStay')]
    public function testEachDetailThatStaysOnTheRowCounts(string $field): void
    {
        $first = self::seed('vl', self::LAB);
        $second = self::seed('vl', self::LAB);
        self::signIn();
        $rows = [$first, $second];
        $insert = static function () use (&$rows): array {
            return ['id' => (int) array_shift($rows), 'uniqueId' => 'u'];
        };
        $post = ['reservationKey' => self::KEY, $field => '5'];

        self::assertSame($first, self::access()->reserveOnce('vl', $post, $insert)['id']);
        self::assertSame($first, self::access()->reserveOnce('vl', $post, $insert)['id']);
        self::assertSame($second, self::access()->reserveOnce('vl', [$field => '6'] + $post, $insert)['id']);
    }

    #[RunInSeparateProcess]
    public function testADeletedRowIsMadeAgain(): void
    {
        self::signIn();
        self::save('vl');
        [$first] = self::ids('vl');
        LegacyAppHarness::db()->rawQuery('DELETE FROM form_vl');

        self::save('vl');

        $ids = self::ids('vl');
        self::assertCount(1, $ids);
        self::assertNotSame($first, $ids[0]);
    }
}
