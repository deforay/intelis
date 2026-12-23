<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\LoggerUtility;
use Throwable;

/**
 * Finds samples for a list's search box without reading every sample, when it can.
 *
 * The search box looks for its text anywhere in every column, which reads every sample
 * with its facility, lab and batch: 10 to 50 seconds on 1.6 million. So the text is
 * looked for in this order, and the first step that finds a sample gives the list:
 *
 * 1. A text with a digit: the codes that start with it. Any other text: also the patient
 *    names that start with it, and the facilities and labs with it anywhere in their name,
 *    province or district. Indexes answer these in milliseconds.
 * 2. Anywhere in every column, as the list asked. The names from other tables are looked
 *    up first, so this reads the samples once and nothing else.
 */
final readonly class SampleCodeSearch
{
    /** Up to this many samples the list gets their ids; past it, the condition itself. */
    private const int MAX_IDS = 2000;

    /** The most milliseconds for each lookup of step 1, and for the one of step 2. */
    private const int MAX_QUICK = 2000;
    private const int MAX_ANYWHERE = 20000;

    /** Past this many matching names, the search keeps its condition on the name. */
    private const int MAX_NAMES = 10000;

    /** The tables the lists join, by their alias: the sample's column, the table and its key. */
    private const array JOINED = [
        'f' => ['facility_id', 'facility_details', 'facility_id'],
        'testingLab' => ['lab_id', 'facility_details', 'facility_id'],
        'l_f' => ['lab_id', 'facility_details', 'facility_id'],
        'l' => ['lab_id', 'facility_details', 'facility_id'],
        'fd' => ['lab_id', 'facility_details', 'facility_id'],
        'b' => ['sample_batch_id', 'batch_details', 'batch_id'],
        'ts' => ['result_status', 'r_sample_status', 'status_id'],
        'ty' => ['test_type', 'r_test_types', 'test_type_id'],
        'r_f_s' => ['funding_source', 'r_funding_sources', 'funding_source_id'],
        'r_i_p' => ['implementing_partner', 'r_implementation_partners', 'i_partner_id'],
        'r_c_a' => [
            'recommended_corrective_action', 'r_recommended_corrective_actions', 'recommended_corrective_action_id',
        ],
    ];

    /** The names of joined tables that lists search without an alias. Any other bare column is the sample's. */
    private const array BARE = ['funding_source_name' => 'r_f_s', 'i_partner_name' => 'r_i_p'];

    /** The sample types of each test, joined as "s". */
    private const array SAMPLE_TYPES = [
        'form_vl' => ['specimen_type', 'r_vl_sample_type', 'sample_id'],
        'form_cd4' => ['specimen_type', 'r_cd4_sample_types', 'sample_id'],
        'form_eid' => ['specimen_type', 'r_eid_sample_type', 'sample_id'],
        'form_covid19' => ['specimen_type', 'r_covid19_sample_type', 'sample_id'],
        'form_hepatitis' => ['specimen_type', 'r_hepatitis_sample_type', 'sample_id'],
        'form_tb' => ['specimen_type', 'r_tb_sample_type', 'sample_id'],
        'form_generic' => ['specimen_type', 'r_generic_sample_types', 'sample_type_id'],
    ];

    public function __construct(private DatabaseService $db, private CommonService $commonService)
    {
    }

    /** The rejection reasons of each test, joined as "rsrr" by the rejection reports. */
    private const array REJECTION_REASONS = [
        'form_vl' => ['reason_for_sample_rejection', 'r_vl_sample_rejection_reasons', 'rejection_reason_id'],
        'form_cd4' => ['reason_for_sample_rejection', 'r_cd4_sample_rejection_reasons', 'rejection_reason_id'],
        'form_eid' => ['reason_for_sample_rejection', 'r_eid_sample_rejection_reasons', 'rejection_reason_id'],
        'form_covid19' => ['reason_for_sample_rejection', 'r_covid19_sample_rejection_reasons', 'rejection_reason_id'],
        'form_hepatitis' => [
            'reason_for_sample_rejection', 'r_hepatitis_sample_rejection_reasons', 'rejection_reason_id',
        ],
        'form_tb' => ['reason_for_sample_rejection', 'r_tb_sample_rejection_reasons', 'rejection_reason_id'],
    ];

    /**
     * The list's conditions, with its search replaced by a quicker one.
     *
     * $where must hold every condition of the list. A report with a condition in its query
     * itself, such as "positive results only", keeps its own search: a match outside the
     * report would hide the ones in it.
     *
     * @param array<int|string, string> $where the list's conditions, its search under "search"
     * @param list<string> $columns the columns the list searches, with samples as "vl"
     * @param string $table the list's sample table, such as form_vl
     * @param list<scalar> $params the values of the "?" in $where, in order; its search has none
     * @return array<int|string, string>
     */
    public function apply(array $where, ?string $text, array $columns, string $table, array $params = []): array
    {
        if (!isset($where['search'])) {
            return $where;
        }
        $test = array_find(TestsService::getTestTypes(), static fn(array $test): bool => $test['tableName'] === $table);
        if ($test === null) {
            return $where;
        }
        $within = array_diff_key($where, ['search' => '']);
        try {
            $where['search'] = $this->withNamesLookedUp((string) $where['search'], $columns, $table);
            // A lookup reads samples with their facility and batch. It cannot check a condition on another table.
            if (!$this->onlySamples($within, 'vl|f|b')) {
                return $where;
            }
            $quick = $this->quick(trim((string) $text), $columns, $test, $within, $params)
                ?? $this->anywhere($where['search'], $test, $within, $params);
        } catch (Throwable $e) {
            // Too slow or refused: the list's own search still answers.
            LoggerUtility::logWarning('Quick search failed on ' . $table . ': ' . $e->getMessage());
            return $where;
        }
        return $quick === null ? $where : ['search' => $quick] + $where;
    }

    /**
     * Step 1. Null when it finds no sample.
     *
     * @param list<string> $columns
     * @param array<string, mixed> $test
     * @param array<int|string, string> $within
     * @param list<scalar> $params
     */
    private function quick(string $text, array $columns, array $test, array $within, array $params): ?string
    {
        // One or two characters start too many codes.
        if (mb_strlen($text) < 3) {
            return null;
        }
        $starts = array_intersect(
            [
                'vl.sample_code', 'vl.remote_sample_code', 'vl.external_sample_code',
                'vl.' . $test['patientId'], 'b.batch_code',
            ],
            $columns
        );
        $places = [];
        if (preg_match('/\d/', $text) !== 1) {
            $starts = [...$starts, ...$this->nameColumns($columns)];
            $places = preg_grep('/\bfacility_(name|state|district)\b/', $columns) ?: [];
        }

        $escaped = $this->db->escapeLike($text);
        $conditions = array_map(static fn(string $column): string => "$column LIKE '$escaped%'", $starts);
        foreach ($places as $column) {
            $conditions[] = $this->withNamesLookedUp("$column LIKE '%$escaped%'", [$column], $test['tableName']);
        }
        $conditions = array_values(array_unique(array_diff($conditions, ['FALSE'])));

        // Only samples this list can show this user: any other match must not hide those.
        $within[] = $this->commonService->labScopeWhere('vl');
        $ids = [];
        foreach ($conditions as $condition) {
            $ids += $this->ids($condition, $test, $within, $params, self::MAX_QUICK);
            if (count($ids) > self::MAX_IDS) {
                return ' (' . implode(' OR ', $conditions) . ') ';
            }
        }
        return $ids === [] ? null : $this->isOneOf($ids, $test);
    }

    /**
     * The sample's own name columns among the searched ones, such as vl.patient_first_name.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    private function nameColumns(array $columns): array
    {
        $names = [];
        foreach (array_diff($columns, array_keys(self::BARE)) as $column) {
            if (preg_match('/^\w*name\w*$/', $column) === 1) {
                $names[] = "vl.$column";
            } elseif (preg_match_all('/\bvl\.\w*name\w*/', $column, $found) > 0) {
                $names = [...$names, ...$found[0]];
            }
        }
        return $names;
    }

    /**
     * Step 2. Null when the list's own search is as good: it finds many samples, so its
     * first page comes at once.
     *
     * @param array<string, mixed> $test
     * @param array<int|string, string> $within
     * @param list<scalar> $params
     */
    private function anywhere(string $search, array $test, array $within, array $params): ?string
    {
        // cd and cp are the districts and provinces CollectionArea looks up in a subquery of its own.
        if (!$this->onlySamples([$search], 'vl|f|b|cd|cp')) {
            return null;
        }
        $ids = $this->ids($search, $test, $within, $params, self::MAX_ANYWHERE);
        return match (true) {
            $ids === [] => ' FALSE ',
            count($ids) <= self::MAX_IDS => $this->isOneOf($ids, $test),
            default => null,
        };
    }

    /**
     * The search with each condition on a joined table's name replaced by the ids of the
     * matching names: "f.facility_name LIKE '%x%'" becomes "vl.facility_id IN (3,8)".
     *
     * @param list<string> $columns
     */
    private function withNamesLookedUp(string $search, array $columns, string $table): string
    {
        $joined = [
            ...self::JOINED,
            's' => self::SAMPLE_TYPES[$table] ?? null,
            'rsrr' => self::REJECTION_REASONS[$table] ?? null,
        ];
        foreach (array_unique($columns) as $column) {
            [$alias, $name] = isset(self::BARE[$column])
                ? [self::BARE[$column], $column]
                : explode('.', $column, 2) + [1 => ''];
            if (!isset($joined[$alias]) || preg_match('/^\w+$/', $name) !== 1) {
                continue;
            }
            [$sampleColumn, $namesTable, $key] = $joined[$alias];
            $search = (string) preg_replace_callback(
                '/(?<![\w.])' . preg_quote($column, '/') . " LIKE ('%(?:[^'\\\\]|\\\\.)*%')/",
                function (array $match) use ($name, $sampleColumn, $namesTable, $key): string {
                    $rows = $this->db->rawQuery("SELECT $key AS id FROM $namesTable
                        WHERE $name LIKE {$match[1]} LIMIT " . (self::MAX_NAMES + 1)) ?: [];
                    $ids = implode(',', array_map(intval(...), array_column($rows, 'id')));
                    return match (true) {
                        $rows === [] => 'FALSE',
                        count($rows) > self::MAX_NAMES => $match[0],
                        default => "vl.$sampleColumn IN ($ids)",
                    };
                },
                $search
            );
        }
        return $search;
    }

    /**
     * Whether conditions name no other table than these. A quoted value is no table.
     *
     * @param array<int|string, string> $conditions
     */
    private function onlySamples(array $conditions, string $aliases): bool
    {
        $bare = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $conditions);
        return !preg_grep('/\b(?!(?:' . $aliases . ')\.)[a-z]\w*\.[a-z]/i', $bare);
    }

    /**
     * @param array<int, true> $ids
     * @param array<string, mixed> $test
     */
    private function isOneOf(array $ids, array $test): string
    {
        return " vl.{$test['primaryKey']} IN (" . implode(',', array_keys($ids)) . ') ';
    }

    /**
     * The samples of the list that meet a condition, up to one more than the most the list gets.
     *
     * @param array<string, mixed> $test
     * @param array<int|string, string> $within
     * @param list<scalar> $params
     * @return array<int, true>
     */
    private function ids(
        string $condition,
        array $test,
        array $within,
        array $params,
        int $milliseconds
    ): array {
        $scope = array_filter([$condition, ...array_values($within)], trim(...));
        $rows = $this->db->rawQuery(
            "SELECT /*+ MAX_EXECUTION_TIME($milliseconds) */ vl.{$test['primaryKey']} AS id
                FROM {$test['tableName']} AS vl
                LEFT JOIN facility_details AS f ON f.facility_id = vl.facility_id
                LEFT JOIN batch_details AS b ON b.batch_id = vl.sample_batch_id
                WHERE (" . implode(') AND (', $scope) . ') LIMIT ' . (self::MAX_IDS + 1),
            $params
        ) ?: [];
        return array_fill_keys(array_map(intval(...), array_column($rows, 'id')), true);
    }
}
