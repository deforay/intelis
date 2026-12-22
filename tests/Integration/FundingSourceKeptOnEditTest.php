<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\SampleLabScopeTestCase;

/**
 * An edit of a request keeps the sample's funding source and implementing
 * partner when its form does not show them. The API sets both, and not every
 * country's form has them: the edit cleared them.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FundingSourceKeptOnEditTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_funding_source_kept_test';
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function editHandlers(): iterable
    {
        yield 'vl' => ['vl', '/vl/requests/edit-vl-request-helper.php', 'vlSampleId'];
        yield 'eid' => ['eid', '/eid/requests/eid-edit-request-helper.php', 'eidSampleId'];
        yield 'covid19' => ['covid19', '/covid-19/requests/covid-19-edit-request-helper.php', 'covid19SampleId'];
        yield 'tb' => ['tb', '/tb/requests/tb-edit-request-helper.php', 'tbSampleId'];
        yield 'cd4' => ['cd4', '/cd4/requests/cd4-edit-request-helper.php', 'cd4SampleId'];
        yield 'hepatitis' => [
            'hepatitis', '/hepatitis/requests/hepatitis-edit-request-helper.php', 'hepatitisSampleId',
        ];
        yield 'generic-tests' => [
            'generic-tests', '/generic-tests/requests/edit-request-helper.php', 'requestSampleId',
        ];
    }

    /** @param array<string, string> $posted the fields the form shows */
    private static function edit(string $testType, string $path, string $idKey, array $posted): array
    {
        $id = self::seed($testType, self::LAB, [
            'funding_source' => 3, 'implementing_partner' => 4, 'last_modified_datetime' => '2026-01-01 00:00:00',
        ]);
        self::signIn();
        $posted += self::addPost($testType, $idKey, $id) + [
            'facilityCode' => '', 'oldStatus' => '6', 'status' => '', 'specimenType' => '', 'patientFirstName' => '',
        ];
        self::assertNull(self::drive($path, $posted));
        $row = self::row($testType, $id);
        self::assertNotSame('2026-01-01 00:00:00', $row['last_modified_datetime'], 'the edit is saved');
        return [$row['funding_source'], $row['implementing_partner']];
    }

    #[RunInSeparateProcess]
    #[DataProvider('editHandlers')]
    public function testAnEditKeepsWhatItsFormDoesNotShow(string $testType, string $path, string $idKey): void
    {
        self::assertEquals([3, 4], self::edit($testType, $path, $idKey, []));
    }

    #[RunInSeparateProcess]
    #[DataProvider('editHandlers')]
    public function testAnEditClearsWhatTheUserEmptied(string $testType, string $path, string $idKey): void
    {
        $emptied = ['fundingSource' => '', 'implementingPartner' => ''];
        foreach (self::edit($testType, $path, $idKey, $emptied) as $saved) {
            self::assertContains($saved, [null, 0, ''], 'cleared');
        }
    }

    /** The TB and Hepatitis forms post the id as it is, the others in base64. */
    private static function posted(string $testType, string $id): string
    {
        return in_array($testType, ['tb', 'hepatitis'], true) ? $id : base64_encode($id);
    }

    /** The Rwanda TB form shows the funding source and not the partner. */
    #[RunInSeparateProcess]
    #[DataProvider('editHandlers')]
    public function testAnEditThatShowsOnlyTheFundingSourceKeepsThePartner(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $posted = ['fundingSource' => self::posted($testType, '5')];
        self::assertEquals([5, 4], self::edit($testType, $path, $idKey, $posted));
    }

    #[RunInSeparateProcess]
    #[DataProvider('editHandlers')]
    public function testAnEditThatShowsOnlyThePartnerKeepsTheFundingSource(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $posted = ['implementingPartner' => self::posted($testType, '5')];
        self::assertEquals([3, 5], self::edit($testType, $path, $idKey, $posted));
    }
}
