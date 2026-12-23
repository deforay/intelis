<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Utilities\LoggerUtility;

/**
 * What the Audit Trail page shows: the samples a typed ID may mean, one
 * sample's history, and names for the ids stored in it.
 *
 * A sample ID is unique only within a lab, so one ID can belong to a different
 * sample in each of several labs. Every lookup here ends at one sample's
 * unique_id, never at the first row that carries the code.
 */
final readonly class AuditTrailViewService
{
    /** Columns every revision has, whatever the test. */
    public const array REVISION_COLUMNS = ['action', 'revision', 'dt_datetime'];

    private const int MAX_MATCHES = 100;

    /**
     * Columns the application keeps for itself: sync flags, the parts of a
     * sample code, and when a row was last saved or sent. A step that changed
     * only these tells a reader nothing about the sample.
     */
    private const string TECHNICAL_COLUMNS = '/^(data_sync|unique_id|app_sample_code|vlsm_instance_id|vlsm_country_id'
        . '|remote_sample|form_attributes|last_modified_(by|datetime)|request_created_datetime'
        . '|(remote_)?sample_code_(key|format)|sample_package_id|result_sent_to_source(_datetime)?'
        . '|result_pulled_via_api_datetime|result_dispatched_datetime|is_result_mail_sent|is_request_mail_sent'
        . '|file_name|import_machine_file_name|analyzer_readings|(vl_|eid_)?result_category)$/';

    private const array TECHNICAL_ATTRIBUTES = ['ip_address', 'applicationVersion', 'mobileAppVersion', 'deviceId',
        'apiTransactionId', 'syncTransactionId', 'resultsFromLab', 'browser', 'fhir', 'trackedEntityInstance'];

    /** Where the name for a reason for testing is, by the column that holds its id. */
    private const array TEST_REASONS = [
        'reason_for_vl_testing' => ['r_vl_test_reasons', 'test_reason_id', 'test_reason_name'],
        'reason_for_cd4_testing' => ['r_cd4_test_reasons', 'test_reason_id', 'test_reason_name'],
        'reason_for_eid_test' => ['r_eid_test_reasons', 'test_reason_id', 'test_reason_name'],
        'reason_for_covid19_test' => ['r_covid19_test_reasons', 'test_reason_id', 'test_reason_name'],
        'reason_for_hepatitis_test' => ['r_hepatitis_test_reasons', 'test_reason_id', 'test_reason_name'],
        'reason_for_testing' => ['r_generic_test_reasons', 'test_reason_id', 'test_reason'],
    ];

    public function __construct(
        private DatabaseService $db,
        private CommonService $general,
        private AuditArchiveService $archive
    ) {
    }

    /**
     * Every sample with this Sample ID, Remote Sample ID or external ID that the
     * signed-in user may see, in the tests given, ordered by lab within each.
     *
     * A cloud-LIS lab operator gets only their own lab's samples.
     *
     * @param list<string> $testTypes
     * @return list<array<string, mixed>> each with the "test_type" it was found in
     */
    public function findSamples(array $testTypes, string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            return [];
        }
        // Recency shares Viral Load's table: read a table once, under the first test that uses it.
        $byTable = [];
        foreach ($testTypes as $testType) {
            $byTable[TestsService::getTestTableName($testType)] ??= $testType;
        }

        // The external ID has no index, so it is searched only when the other two find nothing.
        foreach (
            [
                '(s.sample_code = ? OR s.remote_sample_code = ?)' => [$code, $code],
                's.external_sample_code = ?' => [$code],
            ] as $where => $params
        ) {
            $matches = [];
            foreach ($byTable as $testType) {
                array_push($matches, ...$this->samplesWhere($testType, $where, $params));
            }
            if ($matches !== []) {
                return $matches;
            }
        }

        return [];
    }

    /**
     * The sample to show: the one chosen, or the only one there is. Null when
     * the user still has to choose, or chose one that is not among the matches.
     *
     * @param list<array<string, mixed>> $samples
     * @return array<string, mixed>|null
     */
    public static function chosenSample(array $samples, string $uniqueId): ?array
    {
        if ($uniqueId === '') {
            return count($samples) === 1 ? $samples[0] : null;
        }
        foreach ($samples as $sample) {
            if ((string) $sample['unique_id'] === $uniqueId) {
                return $sample;
            }
        }

        return null;
    }

    /**
     * One sample's revisions, oldest first. "readable" is false when a history
     * file exists and could not be read, which is not the same as no history.
     *
     * @return array{rows: list<array<string, string>>, readable: bool}
     */
    public function history(string $testType, string $uniqueId): array
    {
        return $this->read(fn(): ?string => $this->archive->resolveAuditFilePath($testType, $uniqueId), $testType);
    }

    /**
     * The same for the sample's per-test rows (TB, COVID-19 and Custom Tests).
     *
     * @return array{rows: list<array<string, string>>, readable: bool}
     */
    public function testRowsHistory(string $testType, string $uniqueId): array
    {
        return $this->read(fn(): ?string => $this->archive->resolveTestRowsFilePath($testType, $uniqueId), null);
    }

    /** @return array<string, mixed> the sample's row as it is now */
    public function currentData(string $testType, int $recordId): array
    {
        $row = $this->db
            ->whereEq(TestsService::getPrimaryColumn($testType), $recordId)
            ->getOne(TestsService::getTestTableName($testType));

        return is_array($row) ? $row : [];
    }

    /**
     * What one revision changed from the one before it. A column holding a JSON
     * object is compared key by key, so one changed key does not show it whole.
     *
     * @param array<string, mixed>|null $previous null for the first revision
     * @param array<string, mixed> $current
     * @return list<array{column: string, key: string, from: string, to: string}>
     */
    public static function changes(?array $previous, array $current): array
    {
        $changes = [];
        foreach ($current as $column => $value) {
            $column = (string) $column;
            if (in_array($column, self::REVISION_COLUMNS, true)) {
                continue;
            }
            $from = (string) ($previous[$column] ?? '');
            $to = (string) $value;
            if ($from === $to) {
                continue;
            }
            $old = self::jsonObject($from);
            $new = self::jsonObject($to);
            if ($old === null || $new === null || $old + $new === []) {
                $changes[] = ['column' => $column, 'key' => '', 'from' => $from, 'to' => $to];
                continue;
            }
            foreach (array_keys($old + $new) as $key) {
                // As JSON, so that 1 and "1", or null and no key at all, stay different.
                $was = array_key_exists($key, $old) ? self::json($old[$key]) : '';
                $is = array_key_exists($key, $new) ? self::json($new[$key]) : '';
                if ($was === $is) {
                    continue;
                }
                $from = self::withoutQuotes($was);
                $to = self::withoutQuotes($is);
                $changes[] = ['column' => $column, 'key' => (string) $key]
                    + ($from === $to ? ['from' => $was, 'to' => $is] : ['from' => $from, 'to' => $to]);
            }
        }

        return $changes;
    }

    /**
     * Whether a column, or one key of a JSON column, is the application's own.
     * form_attributes also holds facts about the sample, such as where it is
     * stored, so its keys are told apart: one not known here is shown.
     */
    public static function isTechnical(string $column, string $key = ''): bool
    {
        if ($column === 'form_attributes' && $key !== '') {
            return in_array($key, self::TECHNICAL_ATTRIBUTES, true);
        }

        return preg_match(self::TECHNICAL_COLUMNS, $column) === 1;
    }

    /** A column name as words, translated where the words are: result_value_text is "Result value text". */
    public static function columnTitle(string $column): string
    {
        $words = str_replace('_', ' ', (string) preg_replace('/(lab|facility|batch)_id$/', '$1', $column));

        return _translate(ucfirst((string) preg_replace_callback(
            '/\b(id|vl|hiv|art|tb|hcv|hbv|cd4|api|sms|ip|lis|sts)\b/',
            static fn(array $word): string => strtoupper($word[0]),
            str_replace(['datetime', 'gender'], ['date', 'sex'], $words)
        )));
    }

    /** What a change is listed under: the column, and for a JSON column which part of it. */
    public static function changeTitle(string $column, string $key): string
    {
        return match (true) {
            $key === '' => self::columnTitle($column),
            $column === 'form_attributes' && $key === 'result_printed_lis_count' => _translate('Times printed on LIS'),
            $column === 'form_attributes' && $key === 'result_printed_sts_count' => _translate('Times printed on STS'),
            default => self::columnTitle($column) . ' › ' . $key,
        };
    }

    /**
     * The changes in the order a reader looks for them: the result, the status,
     * then the rest as stored, with the technical ones last.
     *
     * @param list<array{column: string, key: string, from: string, to: string}> $changes
     * @return list<array{column: string, key: string, from: string, to: string}>
     */
    public static function mostImportantFirst(string $testType, array $changes): array
    {
        $resultColumn = TestsService::getTestTypes()[$testType]['resultColumn'] ?? 'result';
        $rank = static fn(array $change): int => match (true) {
            $change['column'] === $resultColumn => 0,
            $change['column'] === 'result_status' => 1,
            self::isTechnical($change['column'], $change['key']) => 3,
            default => 2,
        };
        // usort is stable: columns of the same rank keep their order.
        usort($changes, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));

        return $changes;
    }

    /**
     * The columns that changed after the first revision. With a single revision,
     * the columns it filled in.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    public static function changedColumns(array $rows): array
    {
        $columns = [];
        foreach ($rows as $i => $row) {
            if ($i === 0 && count($rows) > 1) {
                continue;
            }
            foreach (self::changes($rows[$i - 1] ?? null, $row) as $change) {
                $columns[$change['column']] = true;
            }
        }

        return array_keys($columns);
    }

    /**
     * Names for the ids in these rows: status, users, labs, facilities, batch,
     * specimen type, reason for testing, rejection reason and machine.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, string>> column => stored value => text to show
     */
    public function labels(string $testType, array $rows): array
    {
        $stored = [];
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if (is_scalar($value) && (string) $value !== '') {
                    $stored[(string) $column][(string) $value] = true;
                }
            }
        }

        // Read each table once, for all the columns that point at it.
        $columnsBySource = [];
        foreach (array_keys($stored) as $column) {
            $source = self::nameSource($testType, $column);
            if ($source !== null) {
                $columnsBySource[implode('|', $source)][] = $column;
            }
        }

        $labels = [];
        foreach ($columnsBySource as $source => $columns) {
            [$table, $idColumn, $nameColumn] = explode('|', $source);
            $ids = [];
            foreach ($columns as $column) {
                $ids += $stored[$column];
            }
            $names = $this->names($table, $idColumn, $nameColumn, array_map(strval(...), array_keys($ids)));
            // As a reader sees them: spaces and capitals do not tell two names apart.
            $times = array_count_values(array_map(
                static fn(string $name): string => mb_strtolower(trim(_plainText($name))),
                $names
            ));
            foreach ($columns as $column) {
                foreach (array_keys($stored[$column]) as $value) {
                    $name = $names[(string) $value] ?? '';
                    if ($name !== '') {
                        // A user's id means nothing to a reader, unless two users share the name: a
                        // change from one to the other must show. The other ids are used in support.
                        $nameIsEnough = $table === 'user_details'
                            && $times[mb_strtolower(trim(_plainText($name)))] === 1;
                        $labels[$column][(string) $value] = $nameIsEnough ? $name : "$name ($value)";
                    }
                }
            }
        }

        $machines = $this->machineLabels($rows);

        return $machines === [] ? $labels : $labels + ['import_machine_name' => $machines];
    }

    /**
     * Names for the machine numbers in these rows. Every lab numbers its machines
     * from 1, so a number means something only with the row's instrument or, on a
     * row saved without one, its lab. One that could be two machines stays a number.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, string>
     */
    private function machineLabels(array $rows): array
    {
        $owners = [];
        foreach ($rows as $row) {
            $machine = (string) ($row['import_machine_name'] ?? '');
            if (ctype_digit($machine)) {
                $instrument = (string) ($row['instrument_id'] ?? '');
                $owner = $instrument !== '' ? ['m.instrument_id', $instrument] : ['i.lab_id', (string) ($row['lab_id'] ?? '')];
                $owners[$machine][implode('|', $owner)] = $owner;
            }
        }

        $labels = [];
        foreach ($owners as $machine => $places) {
            // By the machine's own key: two machines can share a name.
            $names = [];
            foreach ($places as [$column, $id]) {
                $found = $id === '' ? [] : $this->db->rawQuery(
                    "SELECT m.instrument_id, m.config_machine_name
                        FROM instrument_machines AS m
                        INNER JOIN instruments AS i ON i.instrument_id = m.instrument_id
                        WHERE m.config_machine_id = ? AND $column = ?",
                    [(string) $machine, $id]
                );
                // No name here counts as another machine: it is not known to be the same one.
                $names += array_column($found ?: [], 'config_machine_name', 'instrument_id') ?: ['' => ''];
            }
            $name = (string) reset($names);
            if (count($names) === 1 && $name !== '') {
                $labels[(string) $machine] = "$name ($machine)";
            }
        }

        return $labels;
    }

    /** @return array{string, string, string}|null table, id column, name column */
    private static function nameSource(string $testType, string $column): ?array
    {
        $test = TestsService::getTestTypes()[$testType] ?? [];
        $specimenTable = (string) ($test['specimenTypeTable'] ?? '');

        return match (true) {
            $column === 'result_status' => ['r_sample_status', 'status_id', 'status_name'],
            $column === 'sample_batch_id' => ['batch_details', 'batch_id', 'batch_code'],
            $column === ($test['specimenType'] ?? null) && $specimenTable === 'r_generic_sample_types'
                => [$specimenTable, 'sample_type_id', 'sample_type_name'],
            $column === ($test['specimenType'] ?? null) && $specimenTable !== ''
                => [$specimenTable, 'sample_id', 'sample_name'],
            $column === 'reason_for_sample_rejection' && isset($test['tableName']) => [
                'r_' . substr((string) $test['tableName'], strlen('form_')) . '_sample_rejection_reasons',
                'rejection_reason_id',
                'rejection_reason_name',
            ],
            isset(self::TEST_REASONS[$column]) => self::TEST_REASONS[$column],
            preg_match('/(^|_)(lab|facility)_id$/', $column) === 1
                => ['facility_details', 'facility_id', 'facility_name'],
            str_ends_with($column, '_by') => ['user_details', 'user_id', 'user_name'],
            default => null,
        };
    }

    /**
     * @param list<string> $ids
     * @return array<string, string>
     */
    private function names(string $table, string $idColumn, string $nameColumn, array $ids): array
    {
        // Number ids only for number columns: MySQL would read '7 x' as 7.
        if ($table !== 'user_details') {
            $ids = array_values(array_filter($ids, ctype_digit(...)));
        }
        if ($ids === []) {
            return [];
        }
        try {
            $rows = $this->db->whereIn($idColumn, $ids)->get($table, null, [$idColumn, $nameColumn]);
        } catch (Throwable $e) {
            // The id itself is still shown.
            LoggerUtility::logError('Audit trail: could not read names from ' . $table, ['error' => $e->getMessage()]);
            return [];
        }

        return array_map(strval(...), array_column($rows ?: [], $nameColumn, $idColumn));
    }

    /**
     * @param list<string> $params
     * @return list<array<string, mixed>>
     */
    private function samplesWhere(string $testType, string $where, array $params): array
    {
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $resultColumn = TestsService::getTestTypes()[$testType]['resultColumn'];

        // A cloud-LIS operator reads only their own lab's samples; a lab's own
        // installation also those no lab has yet; an STS user or admin, any.
        $scope = trim($this->general->labAdminScopeWhere('lab_id', 's'));
        if ($scope !== '') {
            $where .= " AND $scope";
        }

        $rows = $this->db->rawQuery(
            "SELECT s.`$primaryKey` AS record_id, s.unique_id, s.sample_code, s.remote_sample_code, s.lab_id,
                    s.sample_collection_date, s.`$resultColumn` AS result, st.status_name,
                    lab.facility_name AS lab_name, f.facility_name
               FROM `$table` AS s
               LEFT JOIN facility_details AS lab ON lab.facility_id = s.lab_id
               LEFT JOIN facility_details AS f ON f.facility_id = s.facility_id
               LEFT JOIN r_sample_status AS st ON st.status_id = s.result_status
              WHERE $where AND s.unique_id IS NOT NULL AND s.unique_id != ''
              ORDER BY lab.facility_name, s.`$primaryKey`
              LIMIT " . self::MAX_MATCHES,
            $params
        );

        return array_map(
            static fn(array $row): array => ['test_type' => $testType] + $row,
            array_values($rows ?: [])
        );
    }

    /**
     * @param callable(): ?string $findFile
     * @return array{rows: list<array<string, string>>, readable: bool}
     */
    private function read(callable $findFile, ?string $testType): array
    {
        $file = null;
        try {
            $file = $findFile();
            if ($file === null) {
                return ['rows' => [], 'readable' => true];
            }
            $rows = $this->archive->readAuditData($file, $testType);
        } catch (Throwable $e) {
            LoggerUtility::logError('Audit trail file could not be read: ' . $e->getMessage(), ['file' => $file]);
            return ['rows' => [], 'readable' => false];
        }
        usort($rows, fn(array $a, array $b): int => (int) ($a['revision'] ?? 0) <=> (int) ($b['revision'] ?? 0));

        return ['rows' => $rows, 'readable' => true];
    }

    /** @return array<array-key, mixed>|null an empty value counts as an object with nothing in it */
    private static function jsonObject(string $value): ?array
    {
        if ($value === '') {
            return [];
        }
        if ($value[0] !== '{') {
            return null;
        }
        // Not as an array: {} and [] inside it would then look the same.
        $decoded = json_decode($value);

        return is_object($decoded) ? get_object_vars($decoded) : null;
    }

    private static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Text as people read it, without JSON's quotes. */
    private static function withoutQuotes(string $json): string
    {
        $value = json_decode($json, true);

        return is_string($value) && $value !== '' ? $value : $json;
    }
}
