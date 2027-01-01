<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The numbers of the VL control chart: controls from imported files
 * (vl_imported_controls) together with controls from the Interface Tool
 * (instrument_control_results).
 */
final class ControlChartService
{
    /** The control types of the page (r_sample_controls), as the Interface Tool names them. */
    private const TOOL_TYPES = [
        'NC' => 'negative', 'LPC' => 'low_positive', 'HPC' => 'high_positive', self::POSITIVE => 'positive',
    ];

    /** A positive control that is not called low or high. r_sample_controls does not have it. */
    public const POSITIVE = 'PC';

    /** A control that the tool knows only by the name the lab entered, such as `QC 1`. */
    public const NAME_PREFIX = 'name:';

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $commonService
    ) {
    }

    /**
     * What the page offers to choose from: instruments of each lab, tests, and named controls.
     *
     * @return array{instruments: array<string, string>, tests: list<string>, names: list<string>, positive: bool}
     */
    public function choices(): array
    {
        $scope = $this->scope();
        $instruments = [];
        foreach (
            $this->db->rawQuery(
                "SELECT DISTINCT c.lab_id, c.instrument_id, f.facility_name
                   FROM instrument_control_results AS c
                   LEFT JOIN facility_details AS f ON f.facility_id = c.lab_id
                  WHERE c.instrument_id IS NOT NULL$scope
                  ORDER BY f.facility_name, c.instrument_id"
            ) ?: [] as $row
        ) {
            $instruments[$row['lab_id'] . ':' . $row['instrument_id']] =
                trim(($row['facility_name'] ?? '') . ' - ' . $row['instrument_id'], ' -');
        }

        return [
            'instruments' => $instruments,
            'tests' => array_column($this->db->rawQuery(
                "SELECT DISTINCT c.test_type FROM instrument_control_results AS c
                  WHERE c.test_type IS NOT NULL$scope ORDER BY c.test_type"
            ) ?: [], 'test_type'),
            // A name used one time only is the barcode of one control, not a kind of control
            'names' => array_column($this->db->rawQuery(
                "SELECT c.control_name FROM instrument_control_results AS c
                  WHERE c.control_type = 'other' AND c.control_name IS NOT NULL$scope
                  GROUP BY c.control_name HAVING COUNT(*) > 1 ORDER BY c.control_name LIMIT 100"
            ) ?: [], 'control_name'),
            'positive' => (bool) $this->db->rawQueryOne(
                "SELECT 1 FROM instrument_control_results AS c WHERE c.control_type = 'positive'$scope LIMIT 1"
            ),
        ];
    }

    /**
     * The average of each day, and the mean and standard deviation of all controls. A
     * control without a number, such as a failed one, is not in any of them.
     *
     * @param string $type a control type of the page, or NAME_PREFIX and a name
     * @param string $instrument a key of choices()['instruments'], or '' for all
     * @return array{days: array<string, float>, mean: float, sd: float}
     */
    public function vlChart(string $type, string $start, string $end, string $instrument = '', string $test = ''): array
    {
        $rows = $this->fromTool($type, $start, $end, $instrument, $test);
        // Imported files do not say which instrument or test a control belongs to
        if ($instrument === '' && $test === '' && !str_starts_with($type, self::NAME_PREFIX)) {
            $rows = array_merge($rows, $this->db->rawQuery(
                "SELECT c.sample_tested_datetime AS tested_at, c.result_value_absolute AS value
                   FROM vl_imported_controls AS c
                  WHERE c.control_type = ? AND c.sample_tested_datetime BETWEEN ? AND ?" . $this->scope(),
                [$type, $start, $end]
            ) ?: []);
        }

        $rows = array_filter($rows, static fn(array $row): bool => is_numeric($row['value']));
        usort($rows, static fn(array $a, array $b): int => $a['tested_at'] <=> $b['tested_at']);
        $perDay = [];
        foreach ($rows as $row) {
            $perDay[substr((string) $row['tested_at'], 0, 10)][] = (float) $row['value'];
        }

        $values = array_merge(...array_values($perDay));
        $mean = $values === [] ? 0.0 : array_sum($values) / count($values);
        $squares = array_map(static fn(float $value): float => ($value - $mean) ** 2, $values);

        return [
            'days' => array_map(static fn(array $day): float => array_sum($day) / count($day), $perDay),
            'mean' => $mean,
            'sd' => count($values) > 1 ? sqrt(array_sum($squares) / (count($values) - 1)) : 0.0,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function fromTool(string $type, string $start, string $end, string $instrument, string $test): array
    {
        [$column, $value] = str_starts_with($type, self::NAME_PREFIX)
            ? ['control_name', substr($type, strlen(self::NAME_PREFIX))]
            : ['control_type', self::TOOL_TYPES[$type] ?? null];
        if ($value === null) {
            return [];
        }

        $sql = "SELECT c.tested_at, c.result_value AS value FROM instrument_control_results AS c
                 WHERE c.`$column` = ? AND c.tested_at BETWEEN ? AND ?" . $this->scope();
        $params = [$value, $start, $end];
        if ($instrument !== '') {
            [$labId, $name] = explode(':', $instrument, 2) + [1 => ''];
            $sql .= ' AND c.lab_id = ? AND c.instrument_id = ?';
            array_push($params, (int) $labId, $name);
        }
        if ($test !== '') {
            $sql .= ' AND c.test_type = ?';
            $params[] = $test;
        }
        return $this->db->rawQuery($sql, $params) ?: [];
    }

    /** On a shared server, a lab sees only its own controls. */
    private function scope(): string
    {
        $scope = $this->commonService->labAdminScopeWhere('lab_id', 'c');
        return $scope === '' ? '' : " AND $scope";
    }
}
