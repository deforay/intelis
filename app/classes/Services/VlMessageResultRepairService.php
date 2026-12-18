<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use RuntimeException;

/**
 * Repairs interfaced VL results stored as the Low or High Viral Load Message from
 * Global Configuration.
 *
 * An instrument's Low VL Result Text replaces "Target Not Detected" from the analyzer.
 * A lab had the Low Viral Load Message, which is advice for the result PDF, in that
 * setting, so every interfaced Target Not Detected was stored with the message as its
 * result. The interpreter now ignores such a setting (VlService::lowVlResultText);
 * this repairs what was stored before that.
 *
 * Target Not Detected was the only analyzer value that setting replaced, so an
 * interfaced row holding the message was a Target Not Detected. Only the two messages
 * are matched: any other text in the setting, long or short, may be the lab's own
 * chosen result and is left alone. Only interfaced rows are changed, and their
 * suppression category is worked out again. The instrument setting is cleared where
 * it holds one of the messages.
 *
 * Each repaired row is marked unsent and modified now, so a lab sends the corrected
 * result up with the next result sync, to replace the wrong one its STS has. Its
 * printed and dispatched dates are cleared, so the corrected report goes back in the
 * print queue.
 *
 * Only for an instance that holds its own analyzer results: a lab (LIS) or a
 * standalone instance. An STS rewriting a lab's results, or marking them to go back
 * to the lab as requests, is not its place. The run-once scripts that call this check
 * the instance type.
 */
final class VlMessageResultRepairService
{
    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
        private readonly VlService $vlService
    ) {
    }

    /**
     * Repairs the results and clears the instrument settings that hold a message.
     *
     * @throws RuntimeException when a result changed while it ran: it is then not
     *     recorded as done, and the next upgrade runs it again
     */
    public function repair(): void
    {
        $vlService = $this->vlService;
        $normalise = static fn(mixed $value): string =>
            (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));

        // Text that reads as a result is never treated as a message: a High VL Message of
        // "1500" or a Low VL Message of "Suppressed" must not change real results.
        $readsAsResult = static fn(string $text): bool =>
            !preg_match('/\p{L}{2,}/u', $text) || $vlService->isRecognisedResultText($text);

        // The PDF messages, the only texts known to be wrong as a result.
        $badTexts = [];
        foreach (['l_vl_msg', 'h_vl_msg'] as $key) {
            $message = $this->general->getGlobalConfig($key);
            if (is_string($message) && !$readsAsResult($normalise($message))) {
                $badTexts[$normalise($message)] = true;
            }
        }
        if ($badTexts === []) {
            return;
        }
        $instruments = $this->db->rawQuery('SELECT instrument_id, low_vl_result_text FROM instruments') ?: [];

        $isBad = static fn(mixed $value): bool => isset($badTexts[$normalise($value)]);

        // With conversion off, `result` kept the analyzer's value and only result_value_text
        // took the message. The analyzer's value was then one the old interpreter replaced.
        $replacedValues = ['target not detected', 'not detected', 'tnd', '-1.00', 'bt'];

        // Whitespace can differ between the stored copy and the setting, so the comparison
        // is made here after normalising both. The length floor only narrows the scan.
        $lengths = array_map(static fn($text): int => mb_strlen((string) $text), array_keys($badTexts));
        $floor = max(1, intdiv(min($lengths), 2));
        $rows = $this->db->rawQuery(
            "SELECT vl_sample_id, instrument_id, result, result_value_text, result_status
               FROM form_vl
              WHERE import_machine_file_name = 'interface'
                AND (CHAR_LENGTH(result) >= ? OR CHAR_LENGTH(result_value_text) >= ?)",
            [$floor, $floor]
        ) ?: [];

        $repaired = 0;
        // Instruments with a row that changed during the repair keep their setting, so a
        // later run can still tell which of their results came from it.
        $keepSettingOf = [];
        foreach ($rows as $row) {
            $resultIsBad = $isBad($row['result']);
            $textIsBad = $isBad($row['result_value_text'])
                && ($resultIsBad || in_array($normalise($row['result']), $replacedValues, true));
            if (!$resultIsBad && !$textIsBad) {
                continue;
            }

            $result = $resultIsBad ? 'Target Not Detected' : $row['result'];
            $update = [
                'result' => $result,
                'result_value_text' => 'Target Not Detected',
                'vl_result_category' => $vlService->getVLResultCategory($row['result_status'], $result),
                // Back in the print queue, as when the interface brings a new result, so
                // the lab can issue the corrected report.
                'result_printed_datetime' => null,
                'result_dispatched_datetime' => null,
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
                'data_sync' => 0,
            ];

            // Only while the row still holds what was read, so an edit made meanwhile stays.
            $this->db->whereEq('vl_sample_id', $row['vl_sample_id']);
            $this->db->whereEq('import_machine_file_name', 'interface');
            foreach (['result', 'result_value_text', 'result_status', 'instrument_id'] as $column) {
                if ($row[$column] === null) {
                    $this->db->whereNull($column);
                } else {
                    $this->db->whereEq($column, $row[$column]);
                }
            }
            if ($this->db->update('form_vl', $update) && $this->db->count > 0) {
                $repaired++;
            } else {
                $keepSettingOf[(string) $row['instrument_id']] = true;
                LoggerUtility::log('warning', 'VL message repair skipped a result that changed meanwhile', [
                    'vl_sample_id' => $row['vl_sample_id'],
                ]);
            }
        }

        foreach ($instruments as $instrument) {
            $id = (string) $instrument['instrument_id'];
            if (!isset($keepSettingOf[$id]) && $isBad($instrument['low_vl_result_text'])) {
                $this->db->whereEq('instrument_id', $instrument['instrument_id']);
                $this->db->whereEq('low_vl_result_text', $instrument['low_vl_result_text']);
                $this->db->update('instruments', ['low_vl_result_text' => null]);
            }
        }

        LoggerUtility::logInfo('VL message repair: repaired ' . $repaired . ' VL results');

        // Not recorded as done while a result was skipped, so the next upgrade retries it.
        if ($keepSettingOf !== []) {
            throw new RuntimeException('Some VL results changed during the repair; it runs again on the next upgrade');
        }
    }
}
