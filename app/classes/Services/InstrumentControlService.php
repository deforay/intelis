<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\InputSanitizer;

/**
 * Stores the controls that instruments send through the Interface Tool, for all tests.
 *
 * A control arrives in the same way as the result of a patient. The Interface Tool says
 * which ones are controls. The same control can arrive twice, so storing is idempotent
 * on the lab and the ID that the tool gave it. The lab comes from the caller, never
 * from the row.
 */
final class InstrumentControlService
{
    public const TABLE = 'instrument_control_results';

    public const TYPES = ['negative', 'low_positive', 'high_positive', 'positive', 'other'];

    private const COLUMNS = [
        'control_uid', 'lab_id', 'received_via', 'instrument_id', 'test_type', 'control_name', 'control_type',
        'result', 'result_value', 'test_unit', 'result_notes', 'lot_number', 'lot_expiration_date',
        'tested_by', 'tested_at', 'received_at',
    ];

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * Whether a row of the Interface Tool is a control. A type that a later version of
     * the tool adds is still a control, and must never reach a sample.
     *
     * @param array<string, mixed> $row
     */
    public static function isControl(array $row): bool
    {
        return trim((string) ($row['control_type'] ?? '')) !== '';
    }

    /**
     * Stores one row of the tool's `orders` table.
     *
     * @param array<string, mixed> $row
     * @return ?bool true when it is new, false when the lab has it already, null when it has no ID
     */
    public function storeFromTool(array $row, int $labId, string $receivedVia): ?bool
    {
        $details = InterfacingService::runDetails($row);
        $result = trim((string) ($row['results'] ?? ''));
        $unit = trim((string) ($row['test_unit'] ?? ''));

        return $this->store([
            'control_uid' => $row['ingestion_id'] ?? null,
            'instrument_id' => $row['instrument_id'] ?? $row['machine_used'] ?? null,
            'test_type' => $details['assay_name'],
            'control_name' => $row['order_id'] ?? null,
            'control_type' => $row['control_type'] ?? null,
            'result' => $result,
            'result_value' => self::number($result, $unit),
            'test_unit' => $unit,
            'result_notes' => $row['notes'] ?? null,
            'lot_number' => $details['lot_number'] ?? null,
            'lot_expiration_date' => $details['lot_expiration_date'] ?? null,
            'tested_by' => $row['tested_by'] ?? null,
            'tested_at' => $row['analysed_date_time'] ?? $row['authorised_date_time'] ?? null,
        ], $labId, $receivedVia);
    }

    /**
     * Stores the rows that a LIS sends to the STS.
     *
     * @param array<int, mixed> $rows
     */
    public function storeRelayed(array $rows, int $labId): void
    {
        foreach ($rows as $row) {
            if (is_array($row)) {
                // The receiver cleans the payload, which writes `A & B` as `A &amp; B`
                $row = array_map(static fn(mixed $value): mixed =>
                    is_string($value) ? html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $value, $row);
                $this->store($row, $labId, InstrumentActivityService::VIA_RELAY);
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function store(array $row, int $labId, string $receivedVia): ?bool
    {
        // A longer ID is refused, not cut: cut, it could be the ID of another control
        $uid = self::text($row['control_uid'] ?? null, 255);
        if ($uid === null || mb_strlen($uid) > 36) {
            return null;
        }
        $type = (string) ($row['control_type'] ?? '');
        $value = $row['result_value'] ?? null;

        $values = InputSanitizer::rowWithoutTags([
            'control_uid' => $uid,
            'lab_id' => $labId,
            'received_via' => $receivedVia,
            'instrument_id' => self::text($row['instrument_id'] ?? null, 128),
            'test_type' => self::text($row['test_type'] ?? null, 255),
            'control_name' => self::text($row['control_name'] ?? null, 128),
            'control_type' => in_array($type, self::TYPES, true) ? $type : 'other',
            'result' => self::text($row['result'] ?? null, 255),
            'result_value' => is_numeric($value) ? (float) $value : null,
            'test_unit' => self::text($row['test_unit'] ?? null, 64),
            'result_notes' => self::text($row['result_notes'] ?? null, 1000),
            'lot_number' => self::text($row['lot_number'] ?? null, 128),
            'lot_expiration_date' => DateUtility::isoDateFormat((string) ($row['lot_expiration_date'] ?? '')) ?: null,
            'tested_by' => self::text($row['tested_by'] ?? null, 255),
            'tested_at' => DateUtility::getDateTime((string) ($row['tested_at'] ?? '')),
            'received_at' => DateUtility::getCurrentDateTime(),
        ]);

        $this->db->connection('default')->rawQuery(
            'INSERT IGNORE INTO ' . self::TABLE . ' (' . implode(', ', self::COLUMNS) . ')
             VALUES (' . implode(', ', array_fill(0, count(self::COLUMNS), '?')) . ')',
            array_map(static fn(string $column): mixed => $values[$column], self::COLUMNS)
        );

        return (int) $this->db->connection('default')->count > 0;
    }

    /**
     * The number in a result such as `1523`, `3.26E+05 cp/mL` or `1420403,41`. Null for a
     * word, a limit such as `< 40`, and a log value, which cannot share a chart with copies.
     */
    public static function number(string $result, string $unit = ''): ?float
    {
        if (str_contains(strtolower("$result $unit"), 'log')) {
            return null;
        }
        if (preg_match('/^\s*(\d+)(?:[.,](\d+))?(?:E([+-]?\d{1,2}))?(?=$|[\s(])/i', $result, $part) !== 1) {
            return null;
        }
        return (float) ($part[1] . '.' . (($part[2] ?? '') ?: '0') . 'E' . (($part[3] ?? '') ?: '0'));
    }

    private static function text(mixed $value, int $length): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
