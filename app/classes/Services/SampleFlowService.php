<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\CollectionArea;
use App\Exceptions\SystemException;
use App\Utilities\DateUtility;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;
use App\Utilities\SampleStatusUtility;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\EXPIRED;
use const SAMPLE_STATUS\LOST_OR_MISSING;
use const SAMPLE_STATUS\NO_RESULT;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REFERRED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\REORDERED_FOR_TESTING;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * Query layer for the Sample Flow page: where every sample registered in a
 * period is right now, and how long it has been there.
 *
 * A sample's stage is read off the milestone timestamps the workflow writes
 * (dispatched, received at lab, tested, approved, released), not off
 * result_status alone. Status is what a person or an import last set; the
 * timestamps are what actually happened, and the two disagree on real
 * instances (accepted rows carrying no result, for one). Status decides only
 * the terminal exits -- rejected, expired, lost, cancelled -- and the bench
 * states (failed, on hold, reordered) that put a sample back in the lab queue.
 *
 * Age is measured from the most recent milestone the sample reached, so
 * "30 days at lab" means 30 days since the lab received it, not since it was
 * collected, and a failed test counts from the day it failed.
 *
 * Table and column names come from the TestsService registry, never from a
 * request. Lab scoping is applied inside every query because the endpoint is
 * reachable directly and AJAX requests bypass the access control layer.
 */
final class SampleFlowService
{
    /**
     * Pipeline order. A sample sits in exactly one of these or one exit.
     * There is no "in transit" stage: dispatch from the facility is not
     * tracked on this system (the manifest never stamps it, and the form's
     * dispatch date is rarely filled), so a sample is at the facility until a
     * lab records receiving it.
     */
    public const STAGES = ['atFacility', 'atLab', 'awaitingApproval', 'awaitingRelease', 'released'];

    /**
     * The statuses the rest of the app gives a sample in each stage. The page
     * marks any other status it finds in a stage, because there the status and
     * the sample's dates or result disagree, mostly a status nobody updated.
     */
    public const EXPECTED_STATUSES = [
        'atFacility' => [RECEIVED_AT_CLINIC, RECEIVED_AT_TESTING_LAB],
        'atLab' => [RECEIVED_AT_TESTING_LAB, ON_HOLD, REORDERED_FOR_TESTING, TEST_FAILED, REFERRED],
        'awaitingApproval' => [PENDING_APPROVAL, NO_RESULT],
        'awaitingRelease' => [ACCEPTED, NO_RESULT],
        'released' => [ACCEPTED, NO_RESULT],
        'rejected' => [REJECTED],
        'expired' => [EXPIRED],
        'lost' => [LOST_OR_MISSING],
        'cancelled' => [CANCELLED],
    ];

    /** Ways out of the pipeline that are not a released result. */
    public const EXITS = ['rejected', 'expired', 'lost', 'cancelled'];

    /**
     * Age buckets in days: 0-7, 8-14, 15-30, 31-60, over 60. The keys are the
     * column names the queries produce.
     */
    public const AGE_BUCKETS = [
        'b0' => [0, 7],
        'b1' => [8, 14],
        'b2' => [15, 30],
        'b3' => [31, 60],
        'b4' => [61, null],
    ];

    public const GROUPINGS = ['lab', 'facility', 'province', 'district', 'partner'];


    /**
     * Every way a result leaves the system, on every module's table. A lab
     * that e-mails results, or whose facilities pull them over the API, never
     * prints or dispatches, so "released" has to mean any channel or those
     * labs show a permanent backlog that is not there.
     */
    private const RELEASE_CHANNELS = [
        'result_dispatched_datetime',
        'result_printed_datetime',
        'result_printed_on_sts_datetime',
        'result_printed_on_lis_datetime',
        'result_mail_datetime',
        'result_sent_to_source_datetime',
        'result_pulled_via_api_datetime',
    ];

    /** Channels only some modules have; listed per module so no query names a column its table lacks. */
    private const MODULE_RELEASE_CHANNELS = [
        'vl' => ['result_sms_sent_datetime'],
        'cd4' => ['result_sms_sent_datetime'],
        'generic-tests' => ['result_sms_sent_datetime'],
    ];

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
        private readonly InstrumentsService $instruments
    ) {
    }

    /**
     * Normalizes raw request input into the filter set every query takes.
     * Throws if the test type is not in the registry, so a request value can
     * never reach a query as a table name.
     *
     * @return array{testKey: string, startDate: string, endDate: string, labId: int, partnerId: int, statusId: int}
     */
    public function resolveFilters(array $input): array
    {
        $testKey = strtolower(trim((string) ($input['testType'] ?? '')));
        if (!isset(TestsService::getTestTypes()[$testKey])) {
            throw new SystemException('Invalid test type for the sample flow');
        }
        [$startDate, $endDate] = DateUtility::convertDateRange((string) ($input['dateRange'] ?? ''));

        return [
            'testKey' => $testKey,
            'startDate' => (string) $startDate,
            'endDate' => (string) $endDate,
            'labId' => (int) ($input['labId'] ?? 0),
            'partnerId' => (int) ($input['partnerId'] ?? 0),
            // Narrows the sample listing to one status; 0 lists every status
            // and -1 lists the samples with no status set. The counts ignore it.
            'statusId' => max(-1, (int) ($input['statusId'] ?? 0)),
        ];
    }

    /**
     * What separates two test types sharing one table, over the given alias,
     * or null where the table holds only one. 'recency' and 'vl' share form_vl
     * and reason_for_vl_testing is the only thing telling them apart; every VL
     * surface in the app applies it, so anything counting VL rows without it
     * counts recency samples as viral loads.
     */
    public static function testTypeDiscriminator(string $testKey, string $alias): ?string
    {
        return match ($testKey) {
            'vl' => "IFNULL($alias.reason_for_vl_testing, 0) != 9999",
            'recency' => "$alias.reason_for_vl_testing = 9999",
            default => null,
        };
    }

    /**
     * The one definition of "which stage is this sample in", as a SQL CASE
     * over the alias t. Evaluated top down: exits first, then the pipeline
     * from its end backwards, so a sample is placed at the furthest point its
     * timestamps prove it reached.
     */
    public static function stageExpression(string $testType): string
    {
        // Hepatitis keeps its result in more than one column: the analyzer import
        // writes only the HBV or HCV count, and reading `result` alone held
        // every such sample at "awaiting approval" for good.
        $hasResult = '(' . implode(' OR ', array_map(
            static fn(string $column): string => "NULLIF(TRIM(t.$column), '') IS NOT NULL",
            SampleStatusUtility::resultColumns($testType)
        )) . ')';
        $set = static fn(string $column): string => self::milestone($column) . ' IS NOT NULL';
        // A result is released when it has actually left for the facility:
        // printed, dispatched, e-mailed, sent to an EMR, or pulled over the API.
        //
        // The bare result_sent_to_source flag is NOT one of those, even though
        // its name suggests it. tasks/remote/results-sender.php sets it on every
        // result a lab syncs up to the central server, which tells the facility
        // nothing; only the EMR and API paths (interop senders, api/v1.1
        // fetch-results) write result_sent_to_source_datetime alongside it, and
        // that datetime is already in the channel list. On one instance 2,090 of
        // the 4,598 EID results carrying the flag have no delivery of any kind.
        $released = '(' . implode(' OR ', array_map($set, self::releaseChannels($testType))) . ')';
        $onBench = "t.result_status IN (" . TEST_FAILED . ", " . ON_HOLD . ", " . REORDERED_FOR_TESTING . ")";
        // A result edited after approval goes back to Awaiting Approval and keeps
        // its old approval date, so that status outranks the date.
        $approved = "(t.result_status = " . ACCEPTED . " OR (" . $set('result_approved_datetime')
            . " AND IFNULL(t.result_status, 0) <> " . PENDING_APPROVAL . "))";
        // Some country forms ask for the lab receipt date when the facility
        // registers the sample, so a receipt date alone does not mean a lab has
        // it. Until the status moves off "registered at health center", no lab
        // has touched the sample and it is still at the facility.
        $receivedAtLab = "(" . $set('sample_received_at_lab_datetime')
            . " AND IFNULL(t.result_status, 0) <> " . RECEIVED_AT_CLINIC . ")";

        return "CASE
            WHEN t.result_status = " . CANCELLED . " THEN 'cancelled'
            WHEN " . SampleRejectionUtility::sqlPredicate('t') . " THEN 'rejected'
            WHEN t.result_status = " . EXPIRED . " THEN 'expired'
            WHEN t.result_status = " . LOST_OR_MISSING . " THEN 'lost'
            WHEN $hasResult AND $released THEN 'released'
            WHEN $onBench THEN 'atLab'
            WHEN $hasResult AND $approved THEN 'awaitingRelease'
            WHEN " . $set('sample_tested_datetime') . " OR $hasResult THEN 'awaitingApproval'
            WHEN $receivedAtLab THEN 'atLab'
            ELSE 'atFacility'
        END";
    }

    /**
     * A milestone column read as NULL when it holds the zero date legacy rows
     * carry instead of NULL. Without this a `0000-00-00` receipt counts as a
     * receipt, and as a milestone older than any real one.
     */
    private static function milestone(string $column): string
    {
        return "NULLIF(t.$column, '0000-00-00 00:00:00')";
    }

    /** @return string[] column names, all present on this module's table */
    private static function releaseChannels(string $testType): array
    {
        return array_merge(self::RELEASE_CHANNELS, self::MODULE_RELEASE_CHANNELS[$testType] ?? []);
    }

    /**
     * Days since the most recent milestone the sample reached. GREATEST is
     * NULL when any argument is, so each milestone is defaulted to a date
     * older than any real one; registration is never NULL, so the result is
     * always a real milestone. The request creation date only stands in for a
     * missing collection date: it is when the row was typed in, which for a
     * sample entered from a paper backlog is long after anything happened to
     * it. A milestone dated in the future is a mis-set clock, not a negative
     * age, and reads as zero days.
     */
    public static function ageExpression(): string
    {
        $milestones = array_merge([SampleCountUtility::registeredOn('t')], array_map(
            static fn(string $column): string => self::milestone($column),
            [
                'sample_dispatched_datetime',
                'sample_received_at_hub_datetime',
                'sample_received_at_lab_datetime',
                'sample_tested_datetime',
                'result_approved_datetime',
                'result_dispatched_datetime',
                'result_printed_datetime',
            ]
        ));
        $floored = array_map(static fn(string $col): string => "COALESCE($col, '1000-01-01')", $milestones);

        return "GREATEST(DATEDIFF(NOW(), GREATEST(" . implode(', ', $floored) . ")), 0)";
    }

    /** One SUM per age bucket, over a column named age. */
    private function bucketSelects(): string
    {
        $selects = [];
        foreach (self::AGE_BUCKETS as $key => [$from, $to]) {
            $selects[] = $to === null
                ? "SUM(age >= $from) AS $key"
                : "SUM(age BETWEEN $from AND $to) AS $key";
        }
        return implode(', ', $selects);
    }

    /**
     * Every sample in range placed in its stage, with its age and the ids the
     * breakdowns group by. Everything else selects from this. The listing
     * needs the sample's own columns too; the aggregates do not, and leaving
     * them out keeps the derived table small for the counts.
     */
    private function placedSamples(array $f, bool $withDetail = false): string
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $primaryKey = TestsService::getPrimaryColumn($f['testKey']);
        $patientId = TestsService::getTestTypes()[$f['testKey']]['patientId'] ?? 'patient_id';

        $area = CollectionArea::supports($f['testKey'])
            ? 't.collection_district_id, t.collection_place'
            : 'NULL AS collection_district_id, NULL AS collection_place';

        $detail = '';
        if ($withDetail) {
            $detail = ",
                       t.$primaryKey AS record_id,
                       t.sample_code,
                       t.remote_sample_code,
                       t.$patientId AS patient_id,
                       t.is_encrypted,
                       t.sample_collection_date,
                       t.sample_dispatched_datetime,
                       t.sample_received_at_lab_datetime,
                       t.sample_tested_datetime,
                       t.result_approved_datetime";
        }

        return "SELECT " . self::stageExpression($f['testKey']) . " AS stage,
                       " . self::ageExpression() . " AS age,
                       t.facility_id,
                       t.lab_id,
                       t.implementing_partner,
                       $area,
                       t.result_status$detail
                  FROM $table AS t
                " . $this->buildWhere($f);
    }

    /**
     * The dimension tables every breakdown and listing joins to the placed
     * samples, under fixed aliases: f the collection facility, l the lab, p
     * the partner.
     */
    private function dimensionJoins(): string
    {
        return "LEFT JOIN facility_details AS f ON f.facility_id = placed.facility_id
                LEFT JOIN facility_details AS l ON l.facility_id = placed.lab_id
                LEFT JOIN r_implementation_partners AS p ON p.i_partner_id = placed.implementing_partner";
    }

    /** The display label of a grouping, over the dimension aliases. */
    private function groupLabel(string $groupBy): string
    {
        $notAssigned = $this->db->escape(_translate('Not assigned to a lab'));
        $notSpecified = $this->db->escape(_translate('Not specified'));
        $unknownFacility = $this->db->escape(_translate('Unknown facility'));

        return match ($groupBy) {
            'lab' => "COALESCE(l.facility_name, '$notAssigned')",
            'facility' => "COALESCE(f.facility_name, '$unknownFacility')",
            'province' => "COALESCE(NULLIF(TRIM(" . CollectionArea::province('placed') . "), ''), '$notSpecified')",
            'district' => "COALESCE(NULLIF(TRIM(" . CollectionArea::district('placed') . "), ''), '$notSpecified')",
            'partner' => "COALESCE(p.i_partner_name, '$notSpecified')",
        };
    }

    /**
     * What identifies one breakdown row, so a listing can ask for exactly it:
     * the id for lab, facility and partner (0 when the sample has none), the
     * label itself for province and district, which are plain text.
     */
    private function groupKey(string $groupBy): string
    {
        return match ($groupBy) {
            'lab' => "COALESCE(placed.lab_id, 0)",
            'facility' => "COALESCE(placed.facility_id, 0)",
            'partner' => "COALESCE(p.i_partner_id, 0)",
            default => $this->groupLabel($groupBy),
        };
    }

    /** The WHERE fragment selecting one breakdown row by its key. */
    private function groupKeyWhere(string $groupBy, string $groupKey): string
    {
        if (in_array($groupBy, ['lab', 'facility', 'partner'], true)) {
            $column = match ($groupBy) {
                'lab' => 'placed.lab_id',
                'facility' => 'placed.facility_id',
                'partner' => 'p.i_partner_id',
            };
            $id = (int) $groupKey;
            return $id > 0 ? "$column = $id" : "$column IS NULL";
        }
        return $this->groupLabel($groupBy) . " = '" . $this->db->escape($groupKey) . "'";
    }

    /**
     * Counts per stage and exit, each with its age distribution and the
     * sample statuses it holds.
     *
     * A stage is read off the milestone dates, so one stage can hold several
     * of the statuses the rest of the app shows: a sample at the lab may be
     * registered there, failed, on hold or reordered. Listing them lets a
     * reader match a stage to the status they see on the sample lists.
     *
     * @return array<string, array{total: int, b0: int, b1: int, b2: int, b3: int, b4: int,
     *         statuses: list<array{id: int, name: string, total: int}>}>
     *         keyed by every stage and exit, zeros where nothing sits
     */
    public function getFlow(array $f): array
    {
        $rows = $this->db->rawQuery(
            "SELECT stage, placed.result_status, ts.status_name, COUNT(*) AS total, " . $this->bucketSelects() . "
               FROM (" . $this->placedSamples($f) . ") AS placed
               LEFT JOIN r_sample_status AS ts ON ts.status_id = placed.result_status
              GROUP BY stage, placed.result_status, ts.status_name
              ORDER BY total DESC"
        ) ?: [];

        $flow = [];
        foreach (array_merge(self::STAGES, self::EXITS) as $key) {
            $flow[$key] = $this->emptyCounts() + ['statuses' => []];
        }
        $notSet = _translate('Status not set');
        foreach ($rows as $row) {
            $stage = (string) $row['stage'];
            foreach ($this->counts($row) as $key => $count) {
                $flow[$stage][$key] += $count;
            }
            $flow[$stage]['statuses'][] = [
                'id' => (int) $row['result_status'],
                'name' => $row['status_name'] !== null ? _translate((string) $row['status_name']) : $notSet,
                'total' => (int) $row['total'],
            ];
        }
        return $flow;
    }

    /**
     * One stage broken down by lab, facility, province, district or partner,
     * worst first. Names come from the dimension tables; a sample with no
     * lab or partner is a row of its own rather than a row that vanishes.
     *
     * @return list<array{label: string, total: int, b0: int, b1: int, b2: int, b3: int, b4: int}>
     */
    public function getBreakdown(array $f, string $stage, string $groupBy): array
    {
        $this->assertStage($stage);
        $this->assertGrouping($groupBy);

        // A facility row also names the labs its samples are assigned to, read
        // in the same pass: a sample still at the facility is on its way to
        // somebody, and that is who to call about it.
        $labs = '';
        if ($groupBy === 'facility') {
            $labLabel = $this->groupLabel('lab');
            $labs = ", GROUP_CONCAT(DISTINCT $labLabel ORDER BY $labLabel SEPARATOR ', ') AS labs";
        }

        $rows = $this->db->rawQuery(
            "SELECT " . $this->groupLabel($groupBy) . " AS label,
                    " . $this->groupKey($groupBy) . " AS group_key,
                    COUNT(*) AS total, " . $this->bucketSelects() . "$labs
               FROM (" . $this->placedSamples($f) . ") AS placed
               " . $this->dimensionJoins() . "
              WHERE placed.stage = '" . $this->db->escape($stage) . "'
              GROUP BY label, group_key
              ORDER BY total DESC, label ASC"
        ) ?: [];

        // A lab row names what the lab tests on, from its finished work in the
        // same period. One lookup for every lab in the breakdown.
        $instruments = [];
        if ($groupBy === 'lab') {
            $instruments = $this->instruments->labInstrumentNames(
                $f['testKey'],
                array_map(static fn(array $row): int => (int) $row['group_key'], $rows),
                $f['startDate'],
                $f['endDate']
            );
        }

        $out = [];
        foreach ($rows as $row) {
            $item = ['label' => (string) $row['label'], 'key' => (string) $row['group_key']] + $this->counts($row);
            if ($groupBy === 'facility') {
                $item['labs'] = (string) ($row['labs'] ?? '');
            } elseif ($groupBy === 'lab') {
                $item['instruments'] = $instruments[(int) $row['group_key']] ?? '';
            }
            $out[] = $item;
        }
        return $out;
    }

    /**
     * The samples behind one cell: a stage, optionally narrowed to one
     * breakdown row and one age bucket. Paged for the grid; oldest first,
     * since the oldest is the one to chase.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function getSamples(
        array $f,
        string $stage,
        string $groupBy,
        string $groupKey,
        string $bucket,
        int $offset,
        int $limit,
        string $search = ''
    ): array {
        $sql = $this->samplesQuery($f, $stage, $groupBy, $groupKey, $bucket, $search);
        [$rows, $total] = $this->db->getDataAndCount($sql, null, $limit, $offset, false);

        $out = [];
        foreach ($rows ?: [] as $row) {
            $out[] = $this->presentSample($row);
        }
        return ['rows' => $out, 'total' => $total];
    }

    /**
     * Every sample behind one cell, one at a time, for an export that must
     * not hold a stage's worth of rows in memory.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function streamSamples(
        array $f,
        string $stage,
        string $groupBy,
        string $groupKey,
        string $bucket
    ): \Generator {
        $sql = $this->samplesQuery($f, $stage, $groupBy, $groupKey, $bucket, '');
        foreach ($this->db->rawQueryGenerator($sql) as $row) {
            yield $this->presentSample($row);
        }
    }

    /** Column keys of a presented sample, in listing order, with their headings. */
    public static function sampleColumns(): array
    {
        return [
            'sampleCode' => _translate('Sample ID'),
            'remoteSampleCode' => _translate('Remote Sample ID'),
            'patientId' => _translate('Patient ID'),
            'facility' => _translate('Collection Facility'),
            'province' => _translate('Province/State'),
            'district' => _translate('District/County'),
            'lab' => _translate('Testing Lab'),
            'partner' => _translate('Implementing Partner'),
            'collected' => _translate('Collected'),
            'dispatched' => _translate('Dispatched'),
            'receivedAtLab' => _translate('Received at Lab'),
            'tested' => _translate('Tested'),
            'approved' => _translate('Approved'),
            'status' => _translate('Status'),
            'age' => _translate('Days Waiting'),
        ];
    }

    private function samplesQuery(
        array $f,
        string $stage,
        string $groupBy,
        string $groupKey,
        string $bucket,
        string $search
    ): string {
        $this->assertStage($stage);

        $where = ["placed.stage = '" . $this->db->escape($stage) . "'"];

        if ($groupBy !== '') {
            $this->assertGrouping($groupBy);
            $where[] = $this->groupKeyWhere($groupBy, $groupKey);
        }

        if ($bucket !== '') {
            if (!isset(self::AGE_BUCKETS[$bucket])) {
                throw new SystemException('Invalid age bucket for the sample flow');
            }
            [$from, $to] = self::AGE_BUCKETS[$bucket];
            $where[] = $to === null ? "placed.age >= $from" : "placed.age BETWEEN $from AND $to";
        }

        $statusId = (int) ($f['statusId'] ?? 0);
        if ($statusId > 0) {
            $where[] = "placed.result_status = $statusId";
        } elseif ($statusId === -1) {
            $where[] = "IFNULL(placed.result_status, 0) = 0";
        }

        $search = trim($search);
        if ($search !== '') {
            $like = "'%" . $this->db->escapeLike($search) . "%'";
            $where[] = "(placed.sample_code LIKE $like OR placed.remote_sample_code LIKE $like
                         OR placed.patient_id LIKE $like OR " . CollectionArea::facilityName('placed') . " LIKE $like OR l.facility_name LIKE $like)";
        }

        return "SELECT placed.*,
                       " . CollectionArea::facilityName('placed') . " AS facility_name,
                       " . CollectionArea::province('placed') . " AS facility_state,
                       " . CollectionArea::district('placed') . " AS facility_district,
                       l.facility_name AS lab_name,
                       p.i_partner_name,
                       ts.status_name
                  FROM (" . $this->placedSamples($f, true) . ") AS placed
                  " . $this->dimensionJoins() . "
                  LEFT JOIN r_sample_status AS ts ON ts.status_id = placed.result_status
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY placed.age DESC, placed.sample_code ASC";
    }

    /** @return array<string, mixed> one listing row, keyed as sampleColumns() */
    private function presentSample(array $row): array
    {
        $patientId = (string) ($row['patient_id'] ?? '');
        if ($patientId !== '' && (($row['is_encrypted'] ?? '') === 'yes')) {
            $key = (string) $this->general->getGlobalConfig('key');
            $patientId = (string) CommonService::crypto('decrypt', $patientId, $key);
        }

        // A blank cell for a missing date, and for the zero date legacy rows
        // carry instead of NULL, which the formatter would render as year -1.
        $date = static function (mixed $value): string {
            $value = (string) ($value ?? '');
            if ($value === '' || str_starts_with($value, '0000-00-00')) {
                return '';
            }
            return (string) (DateUtility::humanReadableDateFormat($value) ?? '');
        };

        return [
            'recordId' => (int) $row['record_id'],
            'sampleCode' => (string) ($row['sample_code'] ?? ''),
            'remoteSampleCode' => (string) ($row['remote_sample_code'] ?? ''),
            'patientId' => $patientId,
            'facility' => (string) ($row['facility_name'] ?? ''),
            'province' => (string) ($row['facility_state'] ?? ''),
            'district' => (string) ($row['facility_district'] ?? ''),
            'lab' => (string) ($row['lab_name'] ?? ''),
            'partner' => (string) ($row['i_partner_name'] ?? ''),
            'collected' => $date($row['sample_collection_date'] ?? null),
            'dispatched' => $date($row['sample_dispatched_datetime'] ?? null),
            'receivedAtLab' => $date($row['sample_received_at_lab_datetime'] ?? null),
            'tested' => $date($row['sample_tested_datetime'] ?? null),
            'approved' => $date($row['result_approved_datetime'] ?? null),
            'status' => (string) ($row['status_name'] ?? ''),
            'age' => (int) $row['age'],
        ];
    }

    private function assertStage(string $stage): void
    {
        if (!in_array($stage, array_merge(self::STAGES, self::EXITS), true)) {
            throw new SystemException('Invalid stage for the sample flow');
        }
    }

    private function assertGrouping(string $groupBy): void
    {
        if (!in_array($groupBy, self::GROUPINGS, true)) {
            throw new SystemException('Invalid grouping for the sample flow');
        }
    }

    /** @return array{total: int, b0: int, b1: int, b2: int, b3: int, b4: int} */
    private function counts(array $row): array
    {
        $counts = ['total' => (int) $row['total']];
        foreach (array_keys(self::AGE_BUCKETS) as $key) {
            $counts[$key] = (int) ($row[$key] ?? 0);
        }
        return $counts;
    }

    /** @return array{total: int, b0: int, b1: int, b2: int, b3: int, b4: int} */
    private function emptyCounts(): array
    {
        return $this->counts(['total' => 0]);
    }

    /**
     * The period, the lab filter, and every restriction on what the reader
     * may see. Cancelled samples are NOT excluded here: they are an exit the
     * flow shows, so the stage counts and exits add up to everything
     * registered.
     */
    private function buildWhere(array $f): string
    {
        $clauses = [];

        if ($f['startDate'] !== '' && $f['endDate'] !== '') {
            $clauses[] = SampleCountUtility::registeredBetween('t', $f['startDate'], $f['endDate']);
        }
        if ($f['labId'] > 0) {
            $clauses[] = "t.lab_id = " . $f['labId'];
        }
        if (($f['partnerId'] ?? 0) > 0) {
            $clauses[] = "t.implementing_partner = " . (int) $f['partnerId'];
        }
        if ($labScope = $this->general->labScopeWhere('t')) {
            $clauses[] = $labScope;
        }
        if (!empty($_SESSION['facilityMap'])) {
            $clauses[] = "t.facility_id IN (" . $_SESSION['facilityMap'] . ")";
        }
        // Without this, recency samples are counted as viral loads here and
        // this report disagrees with the dashboard and the request list.
        if ($discriminator = self::testTypeDiscriminator($f['testKey'], 't')) {
            $clauses[] = $discriminator;
        }

        return $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);
    }
}
