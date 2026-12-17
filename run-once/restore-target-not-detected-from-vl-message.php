<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\VlService;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\RunOnceUtility;
use App\Registries\ContainerRegistry;

/*
 * One-time repair for interfaced VL results stored as the Low or High Viral Load
 * Message from Global Configuration.
 *
 * An instrument's Low VL Result Text replaces "Target Not Detected" from the analyzer.
 * A lab had the Low Viral Load Message, which is advice for the result PDF, in that
 * setting, so every interfaced Target Not Detected was stored with the message as its
 * result. The interpreter now ignores such a setting (VlService::lowVlResultText);
 * this repairs what was stored before that.
 *
 * Target Not Detected was the only analyzer value that setting replaced, so an
 * interfaced row holding the message was a Target Not Detected. Only interfaced
 * rows are changed, and their suppression category is worked out again. The
 * instrument setting is cleared where it holds such text.
 *
 * Each repaired row is marked unsent and modified now, so the corrected result goes
 * out with the next sync and replaces the wrong one already sent. Its printed and
 * dispatched dates are cleared, so the corrected report goes back in the print queue.
 */

RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    /** @var VlService $vlService */
    $vlService = ContainerRegistry::get(VlService::class);

    $normalise = static fn(mixed $value): string =>
        (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));

    // Text that reads as a result is never treated as a message: a High VL Message of
    // "1500" must not turn real 1500 copies/mL results into Target Not Detected.
    $readsAsResult = static fn(string $text): bool =>
        !preg_match('/\p{L}{2,}/u', $text)
        || in_array($text, [
            'target not detected', 'not detected', 'tnd', 'below detection limit', 'bdl',
            'fail', 'failed', 'failure', 'error', 'err', 'invalid',
        ], true);

    // The texts the old interpreter could have stored in place of Target Not Detected
    // that are not results: the two PDF messages, and any instrument setting long
    // enough that VlService::lowVlResultText now refuses it.
    $badTexts = [];
    foreach (['l_vl_msg', 'h_vl_msg'] as $key) {
        $message = $general->getGlobalConfig($key);
        if (is_string($message) && trim($message) !== '') {
            $badTexts[$normalise($message)] = true;
        }
    }
    $instruments = $db->rawQuery('SELECT instrument_id, low_vl_result_text FROM instruments') ?: [];
    foreach ($instruments as $instrument) {
        $text = $normalise($instrument['low_vl_result_text']);
        if (mb_strlen($text) > 40) {
            $badTexts[$text] = true;
        }
    }
    foreach (array_keys($badTexts) as $text) {
        if ($readsAsResult((string) $text)) {
            unset($badTexts[$text]);
        }
    }
    if ($badTexts === []) {
        return;
    }

    // Whitespace can differ between the stored copy and the setting, so the comparison
    // is made here after normalising both. The length floor only narrows the scan.
    // With conversion off, `result` kept the analyzer's value and only result_value_text
    // took the message, so either column can hold it.
    $lengths = array_map(static fn($text): int => mb_strlen((string) $text), array_keys($badTexts));
    $floor = max(1, intdiv(min($lengths), 2));
    $rows = $db->rawQuery(
        "SELECT vl_sample_id, result, result_value_text, result_status
           FROM form_vl
          WHERE import_machine_file_name = 'interface'
            AND (CHAR_LENGTH(result) >= ? OR CHAR_LENGTH(result_value_text) >= ?)",
        [$floor, $floor]
    ) ?: [];

    $repaired = 0;
    foreach ($rows as $row) {
        $resultIsBad = isset($badTexts[$normalise($row['result'])]);
        $textIsBad = isset($badTexts[$normalise($row['result_value_text'])]);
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
        $db->whereEq('vl_sample_id', $row['vl_sample_id']);
        foreach (['result', 'result_value_text'] as $column) {
            if ($row[$column] === null) {
                $db->whereNull($column);
            } else {
                $db->whereEq($column, $row[$column]);
            }
        }
        if ($db->update('form_vl', $update) && $db->count > 0) {
            $repaired++;
        }
    }

    foreach ($instruments as $instrument) {
        if (isset($badTexts[$normalise($instrument['low_vl_result_text'])])) {
            $db->whereEq('instrument_id', $instrument['instrument_id']);
            $db->update('instruments', ['low_vl_result_text' => null]);
        }
    }

    LoggerUtility::logInfo('restore-target-not-detected-from-vl-message: repaired ' . $repaired . ' VL results');
});
