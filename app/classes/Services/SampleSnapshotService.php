<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SystemException;
use App\Utilities\JsonUtility;

/**
 * What a lab's own database holds for some samples: the record as it is now, and each
 * earlier result that was replaced, with its file, its dates and who last changed it.
 *
 * The STS sees only what a lab sends. A result replaced before the lab's next send never
 * reaches it, but the lab keeps the old record in test_result_attempts. The STS asks for
 * these with the sample-history command. Nothing here writes.
 *
 * Only the fields listed in FIELDS leave the lab. They hold no patient details, so a field
 * is added here on purpose or not at all.
 */
final class SampleSnapshotService
{
    public const COMMAND = 'sample-history';

    /** One answer travels in one request and is stored in one row on the STS. */
    public const MAX_SAMPLES = 200;

    /** The newest are kept. Only a sample re-sent over and over has more. */
    private const MAX_EARLIER = 20;

    /** In the order they are shown. A test type without a field leaves it out. */
    public const FIELDS = [
        'result', 'cd4_result', 'hbv_vl_count', 'hcv_vl_count', 'result_status',
        'is_sample_rejected', 'sample_received_at_lab_datetime', 'sample_tested_datetime', 'tested_by',
        'vl_test_platform', 'eid_test_platform', 'cd4_test_platform', 'covid19_test_platform',
        'hepatitis_test_platform', 'tb_test_platform', 'test_platform',
        'instrument_model', 'instrument_serial', 'analyzer_run_id', 'import_machine_file_name',
        'cv_number', 'lot_number', 'manual_result_entry',
        'result_reviewed_datetime', 'result_reviewed_by', 'result_approved_datetime', 'result_approved_by',
        'result_printed_datetime', 'result_dispatched_datetime',
        'revised_on', 'revised_by', 'last_modified_datetime', 'last_modified_by',
        'data_sync', 'locked',
    ];

    private const USER_FIELDS = [
        'tested_by', 'result_reviewed_by', 'result_approved_by', 'revised_by', 'last_modified_by',
    ];

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general
    ) {
    }

    /** Whether the signed-in user may read this lab's samples. Someone who works as one lab reads only its own. */
    public function mayReadLab(int $labId): bool
    {
        $scope = trim($this->general->labAdminScopeWhere('facility_id'));
        return $scope === '' || $this->db->rawQueryOne(
            "SELECT facility_id FROM facility_details WHERE facility_id = ? AND $scope",
            [$labId]
        ) !== null;
    }

    /**
     * The codes in a pasted list, separated by spaces, commas, semicolons or new lines.
     *
     * @return list<string>
     */
    public static function codesIn(string $text): array
    {
        $codes = preg_split('/[\s,;]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_values(array_unique($codes));
    }

    /**
     * Both codes of each asked sample that is this lab's, and the asked codes that are not.
     * The STS asks a lab only about samples it already has from that lab.
     *
     * @param list<string> $codes
     * @return array{codes: list<string>, unknown: list<string>, samples: int} samples: how many the codes stand for
     */
    public function codesOfLab(string $testType, array $codes, int $labId): array
    {
        $known = [];
        $rows = $this->samples($testType, $codes, $labId, false);
        foreach ($rows as $row) {
            $known[] = (string) $row['sample_code'];
            $known[] = (string) $row['remote_sample_code'];
        }
        $known = array_values(array_unique(array_filter($known, static fn(string $code): bool => $code !== '')));
        $lower = array_map(mb_strtolower(...), $known);

        return [
            'codes' => $known,
            'samples' => count($rows),
            'unknown' => array_values(array_filter(
                $codes,
                static fn(string $code): bool => !in_array(mb_strtolower($code), $lower, true)
            )),
        ];
    }

    /**
     * @param list<string> $codes Lab sample codes, STS sample codes, or both.
     * @return list<array{sampleCode: string, remoteSampleCode: string, omitted: int, versions: list<array{
     *     replacedOn: ?string, replacedBy: ?string, fields: array<string, string>}>}>
     *         Versions run from the oldest to the record as it is now, which was not replaced.
     *         omitted is how many still older ones were left out.
     */
    public function snapshots(string $testType, array $codes, int $labId): array
    {
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $rows = $this->samples($testType, $codes, $labId, true);
        if ($rows === []) {
            return [];
        }
        if (count($rows) > self::MAX_SAMPLES) {
            throw new SystemException('These codes stand for more than ' . self::MAX_SAMPLES . ' samples');
        }

        $ids = array_map(static fn(array $row): int => (int) $row[$primaryKey], $rows);
        $attempts = $this->db->rawQuery(
            'SELECT record_id, superseded_by, created_datetime, attempt_data FROM test_result_attempts
              WHERE form_table = ? AND record_id IN (' . self::placeholders($ids) . ')
              ORDER BY record_id, attempt_number',
            [$table, ...$ids]
        ) ?: [];

        $earlier = [];
        foreach ($attempts as $attempt) {
            $saved = JsonUtility::decodeJson((string) $attempt['attempt_data'], true);
            if (is_array($saved['row'] ?? null)) {
                $earlier[(int) $attempt['record_id']][] = [
                    'replacedOn' => (string) $attempt['created_datetime'],
                    'replacedBy' => (string) $attempt['superseded_by'],
                    'fields' => $saved['row'],
                ];
            }
        }

        $samples = [];
        foreach ($rows as $row) {
            $kept = $earlier[(int) $row[$primaryKey]] ?? [];
            $samples[] = [
                'sampleCode' => (string) $row['sample_code'],
                'remoteSampleCode' => (string) $row['remote_sample_code'],
                'omitted' => max(0, count($kept) - self::MAX_EARLIER),
                'versions' => [
                    ...array_slice($kept, -self::MAX_EARLIER),
                    ['replacedOn' => null, 'replacedBy' => null, 'fields' => $row],
                ],
            ];
        }
        return $this->keyFieldsOnly($samples);
    }

    /**
     * On the STS: the last time a lab was asked about a sample, and its last answer.
     *
     * @return array{
     *     asked: ?array{status: string, requested_at: string},
     *     answer: ?array{completedAt: string, samples: list<array<string, mixed>>}
     * }
     */
    public function lastAnswer(string $testType, string $sampleCode, string $remoteSampleCode, int $labId): array
    {
        $about = "FROM s_lis_remote_commands
                 WHERE lab_id = ? AND command = ? AND params->>'$.testType' = ?
                   AND JSON_CONTAINS(params->'$.codes', JSON_QUOTE(?))";
        $params = [$labId, self::COMMAND, $testType, $remoteSampleCode !== '' ? $remoteSampleCode : $sampleCode];

        $asked = $this->db->rawQueryOne(
            "SELECT status, requested_at $about AND status != 'cancelled' ORDER BY requested_at DESC LIMIT 1",
            $params
        );
        $answered = $this->db->rawQueryOne(
            "SELECT completed_at, result $about AND status = 'completed' ORDER BY requested_at DESC LIMIT 1",
            $params
        );
        $result = JsonUtility::decodeJson((string) ($answered['result'] ?? ''), true);

        // One request can name many samples, and only this one was opened. A lab can use one
        // lab code twice, so the lab code decides only when nothing has the STS code, and
        // then only when a single sample without one could be meant.
        $samples = array_filter((array) ($result['samples'] ?? []), is_array(...));
        $exact = array_filter($samples, static fn(array $sample): bool => $remoteSampleCode !== ''
            && ($sample['remoteSampleCode'] ?? '') === $remoteSampleCode);
        $byLabCode = array_filter($samples, static fn(array $sample): bool => $sampleCode !== ''
            && ($sample['sampleCode'] ?? '') === $sampleCode
            && ($remoteSampleCode === '' || ($sample['remoteSampleCode'] ?? '') === ''));
        $thisSample = $exact !== [] ? $exact : (count($byLabCode) === 1 ? $byLabCode : []);

        return [
            'asked' => $asked ?: null,
            'answer' => $answered ? [
                'completedAt' => (string) $answered['completed_at'],
                'samples' => array_values($thisSample),
            ] : null,
        ];
    }

    /**
     * @param list<string> $codes
     * @return list<array<string, mixed>>
     */
    private function samples(string $testType, array $codes, int $labId, bool $allColumns): array
    {
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        if ($codes === []) {
            return [];
        }
        $columns = $allColumns ? '*' : "`$primaryKey`, sample_code, remote_sample_code";

        // One query per code column, so that each uses its own index.
        $rows = [];
        foreach (['sample_code', 'remote_sample_code'] as $codeColumn) {
            $found = $this->db->rawQuery(
                "SELECT $columns FROM `$table` WHERE `$codeColumn` IN (" . self::placeholders($codes) . ')
                    AND lab_id = ?',
                [...$codes, $labId]
            );
            if ($found === false) {
                throw new SystemException('Could not read the samples');
            }
            foreach ($found as $row) {
                $rows[(int) $row[$primaryKey]] = $row;
            }
        }
        ksort($rows);
        return array_values($rows);
    }

    /**
     * Leaves only FIELDS, with the names of users and statuses in place of their ids: the
     * STS may not have the lab's users.
     */
    private function keyFieldsOnly(array $samples): array
    {
        $userIds = [];
        foreach ($samples as $sample) {
            foreach ($sample['versions'] as $version) {
                foreach (self::USER_FIELDS as $field) {
                    $userIds[] = trim((string) ($version['fields'][$field] ?? ''));
                }
            }
        }
        $userIds = array_values(array_unique(array_filter($userIds, static fn(string $id): bool => $id !== '')));
        $users = $userIds === [] ? [] : array_column($this->db->rawQuery(
            'SELECT user_id, user_name FROM user_details WHERE user_id IN (' . self::placeholders($userIds) . ')',
            $userIds
        ) ?: [], 'user_name', 'user_id');
        // Two users with one name are told apart by their ids.
        $sameName = array_filter(
            array_count_values(array_map(static fn(mixed $name): string => mb_strtolower((string) $name), $users)),
            static fn(int $count): bool => $count > 1
        );
        foreach ($users as $userId => $name) {
            if (isset($sameName[mb_strtolower((string) $name)])) {
                $users[$userId] = "$name ($userId)";
            }
        }
        $statuses = array_column(
            $this->db->rawQuery('SELECT status_id, status_name FROM r_sample_status') ?: [],
            'status_name',
            'status_id'
        );

        foreach ($samples as &$sample) {
            foreach ($sample['versions'] as &$version) {
                $fields = [];
                foreach (self::FIELDS as $field) {
                    $value = trim((string) ($version['fields'][$field] ?? ''));
                    if ($value === '') {
                        continue;
                    }
                    if (in_array($field, self::USER_FIELDS, true)) {
                        $value = (string) ($users[$value] ?? $value);
                    } elseif ($field === 'result_status') {
                        $value = (string) ($statuses[$value] ?? $value);
                    }
                    $fields[$field] = $value;
                }
                $version['fields'] = $fields;
            }
            unset($version);
        }
        unset($sample);
        return $samples;
    }

    private static function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
