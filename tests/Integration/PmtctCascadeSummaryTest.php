<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\PmtctCascadeUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\CANCELLED;

/**
 * The PMTCT Cascade Report snapshot numbers, shared by the report screen and its
 * export, against a real server.
 *
 * Each fixture is built so the old counting rules give a different answer:
 * children were counted per EID sample, a mother was "high VL" if any result
 * ever was, "before birth" had no time limit, cancelled VL samples matched, and
 * no lab scope applied.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PmtctCascadeSummaryTest extends TestCase
{
    private const WINDOW = ['sampleCollectionDate' => '01-Jan-2026 to 30-Jun-2026'];

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): mixed
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_pmtct_cascade_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['eid' => true]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'r_sample_status', 'system_config', 'global_config', 'facility_details', 'form_eid', 'form_vl',
        ]);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $this->booted = true;
        return $db;
    }

    private static function eid(
        mixed $db,
        string $childId,
        string $motherId,
        string $collected,
        string $result,
        ?string $dob,
        int $labId = 1
    ): void {
        $db->insert('form_eid', [
            'lab_id' => $labId,
            'child_id' => $childId,
            'mother_id' => $motherId,
            'child_dob' => $dob,
            'sample_collection_date' => $collected,
            'result' => $result,
            'result_status' => ACCEPTED,
        ]);
    }

    private static function vl(
        mixed $db,
        string $artNo,
        string $collected,
        ?string $category,
        string $pregnant = 'no',
        int $status = ACCEPTED,
        int $labId = 1
    ): void {
        $db->insert('form_vl', [
            'lab_id' => $labId,
            'patient_art_no' => $artNo,
            'sample_collection_date' => $collected,
            'vl_result_category' => $category,
            'is_patient_pregnant' => $pregnant,
            'is_patient_breastfeeding' => 'no',
            'result_status' => $status,
        ]);
    }

    #[RunInSeparateProcess]
    public function testSnapshotCountsChildrenOnceAndUsesTheMothersLatestResult(): void
    {
        $db = $this->boot();

        // M1: high years ago, suppressed since. Child tested twice, negative.
        // The IDs carry stray whitespace on both sides, as real data does.
        self::vl($db, 'M1 ', '2024-01-10', 'not suppressed');
        self::vl($db, 'M1 ', '2025-12-01', 'suppressed');
        self::eid($db, 'C1', ' M1', '2026-02-01', 'negative', '2025-11-01');
        self::eid($db, 'C1', ' M1', '2026-04-01', 'negative', '2025-11-01');

        // M2: latest result high and pregnant; a newer test has no result yet.
        // The high result falls in the 280 days before C2 was born.
        self::vl($db, 'M2', '2025-03-01', 'suppressed');
        self::vl($db, 'M2', '2025-10-01', 'not suppressed', 'yes');
        self::vl($db, 'M2', '2026-02-01', null);
        self::eid($db, 'C2', 'M2', '2026-02-15', 'positive', '2026-01-15');
        self::eid($db, 'C2', 'M2', '2026-03-15', 'positive', '2026-01-15');

        // M3: high six years before C3 was born, so not during the pregnancy.
        self::vl($db, 'M3', '2020-01-01', 'not suppressed');
        self::vl($db, 'M3', '2025-12-01', 'suppressed');
        self::eid($db, 'C3', 'M3', '2026-02-10', 'positive', '2026-01-10');

        // M4: only a cancelled VL sample, so C4 is not matched.
        self::vl($db, 'M4', '2025-12-01', 'not suppressed', 'no', CANCELLED);
        self::eid($db, 'C4', 'M4', '2026-02-10', 'negative', '2026-01-10');

        // M5: no VL at all.
        self::eid($db, 'C5', 'M5', '2026-02-10', 'negative', '2026-01-10');

        // M6: latest high; positive child with no date of birth.
        self::vl($db, 'M6', '2025-12-01', 'not suppressed');
        self::eid($db, 'C6', 'M6', '2026-02-10', 'positive', null);

        // M8: latest high, in the pregnancy window. C8 has two positive records
        // and only one carries a date of birth, so C8 can still be checked.
        self::vl($db, 'M8', '2025-12-01', 'not suppressed');
        self::eid($db, 'C8', 'M8', '2026-02-10', 'positive', null);
        self::eid($db, 'C8', 'M8', '2026-03-10', 'positive', '2026-01-20');

        // Outside the window: not counted.
        self::eid($db, 'C7', 'M2', '2025-06-01', 'positive', '2025-05-01');

        $s = PmtctCascadeUtility::summary($db, self::WINDOW);

        self::assertSame(7, $s['totalChildrenWithMotherId'], 'children, not EID samples');
        self::assertSame(5, $s['matchedChildren']);
        self::assertSame(2, $s['unmatchedChildren'], 'no VL, or only a cancelled one');
        self::assertSame(5, $s['testedChildren']);
        self::assertSame(4, $s['positiveChildren'], 'children, not EID samples');
        self::assertSame(1, $s['positiveChildrenNoDob'], 'a date of birth on any positive record counts');
        self::assertSame(2, $s['preBirthHighVlChildren'], 'only a high result during the pregnancy');

        self::assertSame(5, $s['distinctMothers'], 'a cancelled VL sample is not a match');
        self::assertSame(9, $s['vlTests']);
        self::assertSame(8, $s['vlTestsWithResult']);
        self::assertSame(5, $s['mothersWithResult']);
        self::assertSame(3, $s['mothersHighVl'], 'latest result, not any result');
        self::assertSame(2, $s['mothersSuppressedAfterHighVl']);
        self::assertSame(1, $s['mothersHighVlPregnant'], 'as recorded on the latest result');
        self::assertSame(0, $s['mothersHighVlBreastfeeding']);
    }

    public function testHighVlCountsBeforeBirthOnlyInsideThePregnancyWindow(): void
    {
        // 2026-01-15 minus 280 days is 2025-04-10.
        self::assertSame('yes', PmtctCascadeUtility::preBirthFlag('2026-01-15', ['2025-04-10']));
        self::assertSame('yes', PmtctCascadeUtility::preBirthFlag('2026-01-15', ['2020-01-01', '2026-01-14']));
        self::assertSame('no', PmtctCascadeUtility::preBirthFlag('2026-01-15', ['2025-04-09']));
        self::assertSame('no', PmtctCascadeUtility::preBirthFlag('2026-01-15', ['2026-01-15']), 'on the birth date');
        self::assertSame('no', PmtctCascadeUtility::preBirthFlag('2026-01-15', []));
        self::assertSame('unknown', PmtctCascadeUtility::preBirthFlag('', ['2025-12-01']));
    }

    public function testIdKeyComparesLikeTheColumnCollation(): void
    {
        // utf8mb4_0900_ai_ci ignores case, accents and the TRIM the join applies.
        self::assertSame(PmtctCascadeUtility::idKey('M1'), PmtctCascadeUtility::idKey(' m1 '));
        self::assertSame(PmtctCascadeUtility::idKey('MÈRE-1'), PmtctCascadeUtility::idKey('mere-1'));
        self::assertNotSame(PmtctCascadeUtility::idKey('M1'), PmtctCascadeUtility::idKey('M2'));
    }

    /**
     * One request to the report endpoint. The handler loads the page with
     * require_once, so each test that calls this runs in its own process.
     *
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function endpoint(array $post): array
    {
        $request = LegacyAppHarness::withPost($post + self::WINDOW, '/eid/management/get-pmtct-cascade-report.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return json_decode((string) $handler->handle($request)->getBody(), true) ?? [];
    }

    #[RunInSeparateProcess]
    public function testPositiveChildrenListMatchesMotherIdsLikeTheJoin(): void
    {
        $db = $this->boot();
        LegacyAppHarness::withSession();

        // The join matches "m1" to "M1"; the list must find her high result too.
        self::vl($db, 'M1', '2025-12-01', 'not suppressed');
        self::eid($db, 'C1', 'm1', '2026-02-10', 'positive', '2026-01-10');

        $rows = self::endpoint(['action' => 'positiveChildren', 'preBirthOnly' => 1])['rows'] ?? [];

        self::assertCount(1, $rows, 'the child is in the pregnancy list');
        self::assertSame('yes', $rows[0]['motherHighVlPreBirth']);
    }

    #[RunInSeparateProcess]
    public function testOnAMultiLabInstanceOnlyTheSignedInLabCounts(): void
    {
        $db = $this->boot();
        LegacyAppHarness::withSession(['instance' => ['type' => 'vluser'], 'labId' => 1]);

        // Lab 1: a mother suppressed, her child negative.
        self::vl($db, 'M1', '2025-12-01', 'suppressed');
        self::eid($db, 'C1', 'M1', '2026-02-10', 'negative', '2026-01-10');
        // Lab 2 holds a later high result for the same mother, and its own child.
        self::vl($db, 'M1', '2026-01-05', 'not suppressed', 'no', ACCEPTED, 2);
        self::eid($db, 'C2', 'M2', '2026-02-10', 'positive', '2026-01-10', 2);
        self::vl($db, 'M2', '2025-12-01', 'not suppressed', 'no', ACCEPTED, 2);

        $s = PmtctCascadeUtility::summary($db, self::WINDOW);

        self::assertSame(1, $s['totalChildrenWithMotherId'], 'lab 2 children are not counted');
        self::assertSame(0, $s['positiveChildren']);
        self::assertSame(1, $s['vlTests'], 'lab 2 VL tests are not read');
        self::assertSame(0, $s['mothersHighVl'], 'her latest result in lab 1 is suppressed');

        $mothers = self::endpoint(['action' => 'highVlMothers'])['rows'] ?? null;
        self::assertSame([], $mothers, 'the high VL list does not reach lab 2');
    }
}
