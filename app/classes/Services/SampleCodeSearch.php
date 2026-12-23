<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\LoggerUtility;
use Throwable;

/**
 * Finds samples for a list's search box by the start of their codes.
 *
 * The search box looks for its text anywhere in every column, which reads every sample:
 * 11 seconds on 1.6 million. Most searches are a sample code, a patient ID or a batch
 * code, typed from the start. Those are found through an index in milliseconds.
 */
final readonly class SampleCodeSearch
{
    /** Up to this many samples the list gets their ids; past it, the condition itself. */
    private const int MAX_IDS = 2000;

    private const int MAX_MILLISECONDS = 2000;

    public function __construct(private DatabaseService $db, private CommonService $commonService)
    {
    }

    /**
     * The list's conditions, with its search replaced by the quick one when a sample the list
     * can show has a code that starts with the text. Otherwise the conditions as they were.
     *
     * $where must hold every condition of the list. A report with a condition in its query
     * itself, such as "positive results only", keeps its own search: a match outside the
     * report would hide the ones in it.
     *
     * @param array<int|string, string> $where the list's conditions, its search under "search"
     * @param list<string> $columns the columns the list searches, with samples as "vl"
     * @param string $table the list's sample table, such as form_vl
     * @return array<int|string, string>
     */
    public function apply(array $where, ?string $text, array $columns, string $table): array
    {
        if (!isset($where['search'])) {
            return $where;
        }
        $within = array_diff_key($where, ['search' => '']);
        // The lookup reads samples with their facility and batch. It cannot check a condition on another table.
        if (preg_grep('/\b(?!(?:vl|f|b)\.)[a-z]\w*\.[a-z]/i', $within)) {
            return $where;
        }
        $quick = $this->condition($text, $columns, $table, $within);
        return $quick === null ? $where : ['search' => $quick] + $where;
    }

    /**
     * @param list<string> $columns
     * @param array<int|string, string> $within
     */
    private function condition(?string $text, array $columns, string $table, array $within): ?string
    {
        $text = trim((string) $text);
        $test = array_find(TestsService::getTestTypes(), static fn(array $test): bool => $test['tableName'] === $table);
        // A name has no digit, and one or two characters start too many codes.
        if ($test === null || mb_strlen($text) < 3 || preg_match('/\d/', $text) !== 1) {
            return null;
        }
        $codes = array_values(array_intersect(
            ['vl.sample_code', 'vl.remote_sample_code', 'vl.' . $test['patientId'], 'b.batch_code'],
            $columns
        ));
        if ($codes === []) {
            return null;
        }

        $key = 'vl.' . $test['primaryKey'];
        $starts = array_map(fn(string $code): string => "$code LIKE '" . $this->db->escapeLike($text) . "%'", $codes);
        try {
            $ids = $this->ids($starts, $key, $table, $within);
        } catch (Throwable $e) {
            // Too slow or refused: the search as before still answers.
            LoggerUtility::logWarning('Quick code search failed on ' . $table . ': ' . $e->getMessage());
            return null;
        }
        return match (true) {
            $ids === [] => null,
            count($ids) <= self::MAX_IDS => " $key IN (" . implode(',', $ids) . ') ',
            default => ' (' . implode(' OR ', $starts) . ') ',
        };
    }

    /**
     * @param list<string> $starts one condition for each code
     * @param array<int|string, string> $within
     * @return list<int>
     */
    private function ids(array $starts, string $key, string $table, array $within): array
    {
        // Only samples this list can show this user: any other match must not hide those.
        $scope = array_filter([...array_values($within), $this->commonService->labScopeWhere('vl')], trim(...));
        $scope = array_map(static fn(string $condition): string => "($condition)", $scope);
        $ids = [];
        foreach ($starts as $start) {
            $rows = $this->db->rawQuery(
                'SELECT /*+ MAX_EXECUTION_TIME(' . self::MAX_MILLISECONDS . ") */ $key AS id FROM $table AS vl
                    LEFT JOIN facility_details AS f ON f.facility_id = vl.facility_id
                    LEFT JOIN batch_details AS b ON b.batch_id = vl.sample_batch_id
                    WHERE " . implode(' AND ', [$start, ...$scope]) . ' LIMIT ' . (self::MAX_IDS + 1)
            );
            foreach ($rows ?: [] as $row) {
                $ids[(int) $row['id']] = true;
            }
            if (count($ids) > self::MAX_IDS) {
                break;
            }
        }
        return array_keys($ids);
    }
}
