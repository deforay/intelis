<?php

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Services\CommonService;
use App\Services\DatabaseService;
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
 * interfaced row holding the message was a Target Not Detected. Only interfaced rows
 * are changed. The instrument setting is cleared where it holds such text.
 *
 * Each repaired row is marked unsent and modified now, so the corrected result goes
 * out with the next sync and replaces the wrong one already sent.
 */

RunOnceUtility::run(__FILE__, function (DatabaseService $db): void {
    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);

    $normalise = static fn(mixed $value): string =>
        (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $value)));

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
    if ($badTexts === []) {
        return;
    }

    // Whitespace can differ between the stored copy and the setting, so the comparison
    // is made here after normalising both. The length floor only narrows the scan.
    $shortest = min(array_map('mb_strlen', array_keys($badTexts)));
    $rows = $db->rawQuery(
        "SELECT vl_sample_id, result
           FROM form_vl
          WHERE import_machine_file_name = 'interface'
            AND CHAR_LENGTH(result) >= ?",
        [max(1, intdiv($shortest, 2))]
    ) ?: [];

    $repaired = 0;
    foreach ($rows as $row) {
        if (!isset($badTexts[$normalise($row['result'])])) {
            continue;
        }

        $db->whereEq('vl_sample_id', $row['vl_sample_id']);
        $updated = $db->update('form_vl', [
            'result' => 'Target Not Detected',
            'result_value_text' => 'Target Not Detected',
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ]);
        if ($updated) {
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
