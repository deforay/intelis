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
 * It runs on a lab (LIS) only. Each repaired row is marked unsent and modified now, so
 * the corrected result goes up with the next result sync and replaces the wrong one
 * the STS already has. Its printed and
 * dispatched dates are cleared, so the corrected report goes back in the print queue.
 */

RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);

    // The lab owns its results and its instruments. It repairs its own rows and sends
    // them up again; an STS rewriting a lab's results, or marking them to go back to
    // the lab as requests, is not its place.
    if (!$general->isLISInstance()) {
        return;
    }
    /** @var VlService $vlService */
    $vlService = ContainerRegistry::get(VlService::class);

    $normalise = static fn(mixed $value): string =>
        (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));

    // Text that reads as a result is never treated as a message: a High VL Message of
    // "1500" or a Low VL Message of "Suppressed" must not change real results.
    $readsAsResult = static fn(string $text): bool =>
        !preg_match('/\p{L}{2,}/u', $text) || $vlService->isRecognisedResultText($text);

    // The texts the old interpreter could have stored in place of Target Not Detected
    // that are not results. The two PDF messages could come from any instrument; an
    // instrument's own setting, refused by VlService::lowVlResultText for its length,
    // only from that instrument. Key: normalised text. Value: null for any instrument,
    // or the ids of the instruments it came from.
    $badTexts = [];
    foreach (['l_vl_msg', 'h_vl_msg'] as $key) {
        $message = $general->getGlobalConfig($key);
        if (is_string($message) && !$readsAsResult($normalise($message))) {
            $badTexts[$normalise($message)] = null;
        }
    }
    $instruments = $db->rawQuery('SELECT instrument_id, low_vl_result_text FROM instruments') ?: [];
    foreach ($instruments as $instrument) {
        $text = $normalise($instrument['low_vl_result_text']);
        $tooLong = mb_strlen(trim((string) $instrument['low_vl_result_text'])) > 40;
        if (!$tooLong || $readsAsResult($text) || (array_key_exists($text, $badTexts) && $badTexts[$text] === null)) {
            continue;
        }
        $badTexts[$text][] = (string) $instrument['instrument_id'];
    }
    if ($badTexts === []) {
        return;
    }

    $isBad = static function (mixed $value, mixed $instrumentId) use ($badTexts, $normalise): bool {
        $text = $normalise($value);
        if (!array_key_exists($text, $badTexts)) {
            return false;
        }
        return $badTexts[$text] === null || in_array((string) $instrumentId, $badTexts[$text], true);
    };

    // With conversion off, `result` kept the analyzer's value and only result_value_text
    // took the message. The analyzer's value was then one the old interpreter replaced.
    $replacedValues = ['target not detected', 'not detected', 'tnd', '-1.00', 'bt'];

    // Whitespace can differ between the stored copy and the setting, so the comparison
    // is made here after normalising both. The length floor only narrows the scan.
    $lengths = array_map(static fn($text): int => mb_strlen((string) $text), array_keys($badTexts));
    $floor = max(1, intdiv(min($lengths), 2));
    $rows = $db->rawQuery(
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
        $resultIsBad = $isBad($row['result'], $row['instrument_id']);
        $textIsBad = $isBad($row['result_value_text'], $row['instrument_id'])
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
        $db->whereEq('vl_sample_id', $row['vl_sample_id']);
        $db->whereEq('import_machine_file_name', 'interface');
        foreach (['result', 'result_value_text', 'result_status', 'instrument_id'] as $column) {
            if ($row[$column] === null) {
                $db->whereNull($column);
            } else {
                $db->whereEq($column, $row[$column]);
            }
        }
        if ($db->update('form_vl', $update) && $db->count > 0) {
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
        if (!isset($keepSettingOf[$id]) && $isBad($instrument['low_vl_result_text'], $id)) {
            $db->whereEq('instrument_id', $instrument['instrument_id']);
            $db->whereEq('low_vl_result_text', $instrument['low_vl_result_text']);
            $db->update('instruments', ['low_vl_result_text' => null]);
        }
    }

    LoggerUtility::logInfo('restore-target-not-detected-from-vl-message: repaired ' . $repaired . ' VL results');

    // Not recorded as done while a result was skipped, so the next upgrade retries it.
    if ($keepSettingOf !== []) {
        throw new RuntimeException('Some VL results changed during the repair; it runs again on the next upgrade');
    }
});
