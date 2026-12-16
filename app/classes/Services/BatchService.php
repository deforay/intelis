<?php

namespace App\Services;

use Generator;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Utilities\OutputEscapeUtility;

final class BatchService
{
    protected ?DatabaseService $db;

    public function __construct(?DatabaseService $db)
    {
        $this->db = $db ?? ContainerRegistry::get(DatabaseService::class);
    }

    public function doesBatchCodeExist($code)
    {
        $this->db->whereEq("batch_code", (string) $code);
        return $this->db->getOne("batch_details");
    }

    public function createBatchCode(): array
    {
        $batchQuery = 'SELECT IFNULL(MAX(batch_code_key), 0) + 1 AS maxId
                        FROM batch_details as bd
                        WHERE bd.request_created_datetime >= CURRENT_DATE
                            AND bd.request_created_datetime < CURRENT_DATE + INTERVAL 1 DAY';
        $batchResult = $this->db->rawQueryOne($batchQuery);

        $batchCode = date('Ymd') . sprintf("%03s", $batchResult['maxId']);

        return [$batchResult['maxId'], $batchCode];
    }

    public function excelColumnRange($lower, $upper): Generator
    {
        ++$upper;
        for ($i = $lower; $i !== $upper; ++$i) {
            yield $i;
        }
    }

    public function getSortType($sortType): string
    {
        return match ($sortType) {
            'd', 'desc' => 'desc',
            default => 'asc',
        };
    }

    public function getOrderBy($sortBy, string $sortType): string
    {
        return match ($sortBy) {
                'lastModified' => 'last_modified_datetime',
            'requestCreated' => 'request_created_datetime',
            'labAssignedCode' => 'lab_assigned_code',
            default => 'sample_code',
        }
            . ' ' . $sortType;
    }

    public function getBatchInfo($id)
    {
        $batchQuery = "SELECT * FROM batch_details as b_d
                INNER JOIN instruments as i_c ON i_c.instrument_id=b_d.machine
                WHERE batch_id= ?";
        return $this->db->rawQueryOne($batchQuery, [$id]);
    }

    public function generateAlphaNumericRange(): array
    {
        $alphaNumeric = [];
        foreach (range('A', 'H') as $value) {
            foreach (range(1, 12) as $no) {
                $alphaNumeric[] = $value . $no;
            }
        }
        return $alphaNumeric;
    }

    public function formatLabel($value): string|array
    {
        $str = str_replace("_", " ", (string)$value);
        if (substr_count($str, 'in house') > 0) {
            return str_replace("in house", "In-House", $value);
        } elseif (substr_count($str, 'manufacturer controls') > 0) {
            return str_replace("manufacturer control", "Manufacturer Control", $value);
        } elseif (substr_count($str, 'calibrator') > 0) {
            return str_replace("calibrator", "Calibrator", $value);
        } else {
            return $str;
        }
    }

    /**
     * @return array<mixed, array<'noCalibrators'|'noHouseCtrl'|'noManufacturerCtrl', mixed>>
     */
    public function getConfigControl($machine): array
    {
        $configControlQuery = "SELECT * FROM instrument_controls WHERE instrument_id= ? ";
        $configControlInfo = $this->db->rawQuery($configControlQuery, [$machine]);
        $configControl = [];
        foreach ($configControlInfo as $info) {
            $configControl[$info['test_type']]['noHouseCtrl'] = $info['number_of_in_house_controls'];
            $configControl[$info['test_type']]['noManufacturerCtrl'] = $info['number_of_manufacturer_controls'];
            $configControl[$info['test_type']]['noCalibrators'] = $info['number_of_calibrators'];
        }
        // The instrument page saves COVID-19 as covid19; the batch pages ask for covid-19.
        if (isset($configControl['covid19']) && !isset($configControl['covid-19'])) {
            $configControl['covid-19'] = $configControl['covid19'];
        }
        return $configControl;
    }

    /**
     * How many controls of each kind the instrument runs for a test, from its
     * instrument page (instrument_controls), keyed as the worksheet reads them.
     * The positions page lists a batch with no saved order from these counts.
     *
     * @return array{number_of_in_house_controls: int, number_of_manufacturer_controls: int, number_of_calibrators: int}
     */
    public function instrumentControlCounts($machine, string $testType): array
    {
        $counts = $this->getConfigControl($machine)[$testType === 'covid19' ? 'covid-19' : $testType] ?? [];
        return [
            'number_of_in_house_controls' => (int) ($counts['noHouseCtrl'] ?? 0),
            'number_of_manufacturer_controls' => (int) ($counts['noManufacturerCtrl'] ?? 0),
            'number_of_calibrators' => (int) ($counts['noCalibrators'] ?? 0),
        ];
    }

    public function getBatchControlNames($batchInfo, $prevBatchControlNames)
    {
        if (!empty($batchInfo['control_names'])) {
            return json_decode((string)$batchInfo['control_names'], true);
        } else {
            return $prevBatchControlNames;
        }
    }

    /**
     * @param list<int>|null $onlyIds the batch samples the user may see (null: all of them)
     */
    public function getSamplesByBatchId($table, $primaryKeyColumn, $patientIdColumn, $id, $orderBy, ?array $onlyIds = null)
    {
        $samplesQry = "SELECT sample_code,$patientIdColumn,$primaryKeyColumn FROM $table WHERE sample_batch_id = ?"
            . self::onlyIdsSql($primaryKeyColumn, $onlyIds) . " ORDER BY $orderBy, $primaryKeyColumn";
        return $this->db->rawQuery($samplesQry, [$id]);
    }

    /**
     * The condition that keeps a list to the samples the user may see. A batch
     * can hold another lab's sample, and its codes and patient ids stay unseen.
     *
     * @param list<int>|null $onlyIds
     */
    private static function onlyIdsSql(string $primaryKeyColumn, ?array $onlyIds): string
    {
        if ($onlyIds === null) {
            return '';
        }
        return " AND $primaryKeyColumn IN (" . implode(',', array_merge([0], array_map('intval', $onlyIds))) . ")";
    }

    public function getPreviousBatchControlNames($machine): mixed
    {
        $prevMachineControlQuery = "SELECT control_names from batch_details WHERE machine = ? AND control_names IS NOT NULL  ORDER BY batch_id DESC LIMIT 0,1";
        $prevMachineControlInfo = $this->db->rawQuery($prevMachineControlQuery, [$machine]);
        return json_decode((string) ($prevMachineControlInfo[0]['control_names'] ?? ''), true);
    }

    public function generateDefaultContent(array $configControl, $primaryKeyColumn, $patientIdColumn, $orderBy, $id, $table, $testType, ?array $onlyIds = null): array
    {
        $content = '';
        $labelNewContent = '';
        $displayOrder = [];
        if (isset($configControl[$testType]['noHouseCtrl']) && $configControl[$testType]['noHouseCtrl'] > 0) {
            foreach (range(1, $configControl[$testType]['noHouseCtrl']) as $h) {
                $displayOrder[] = "in_house_controls_" . $h;
                $content .= '<li class="ui-state-default" id="in_house_controls_' . $h . '">'
                    . _htmlTranslate('In-House Control') . ' ' . $h . '</li>';
                $labelNewContent .= ' <tr><th>' . _htmlTranslate('In-House Control') . ' ' . $h . ':</th><td>'
                    . ' <input class="form-control" type="text"'
                    . ' name="controls[in_house_controls_' . $h . ']" value=""'
                    . ' placeholder="' . _htmlTranslate('Enter label name') . '"/></td></tr>';
            }
        }
        if (isset($configControl[$testType]['noManufacturerCtrl']) && $configControl[$testType]['noManufacturerCtrl'] > 0) {
            foreach (range(1, $configControl[$testType]['noManufacturerCtrl']) as $m) {
                $displayOrder[] = "manufacturer_controls_" . $m;
                $content .= '<li class="ui-state-default" id="manufacturer_controls_' . $m . '">'
                    . _htmlTranslate('Manufacturer Control') . ' ' . $m . '</li>';
                $labelNewContent .= ' <tr><th>' . _htmlTranslate('Manufacturer Control') . ' ' . $m . ' :</th><td>'
                    . ' <input class="form-control" type="text"'
                    . ' name="controls[manufacturer_controls_' . $m . ']" value=""'
                    . ' placeholder="' . _htmlTranslate('Enter label name') . '"/></td></tr>';
            }
        }
        if (isset($configControl[$testType]['noCalibrators']) && $configControl[$testType]['noCalibrators'] > 0) {
            foreach (range(1, $configControl[$testType]['noCalibrators']) as $c) {
                $displayOrder[] = "calibrators_" . $c;
                $content .= '<li class="ui-state-default" id="calibrators_' . $c . '">'
                    . _htmlTranslate('Calibrator') . ' ' . $c . '</li>';
                $labelNewContent .= ' <tr><th>' . _htmlTranslate('Calibrator') . ' ' . $c . ' :</th><td>'
                    . ' <input class="form-control" type="text"'
                    . ' name="controls[calibrators_' . $c . ']" value=""'
                    . ' placeholder="' . _htmlTranslate('Enter label name') . '"/></td></tr>';
            }
        }
        $samplesQuery = "SELECT $primaryKeyColumn ,$patientIdColumn, sample_code FROM $table WHERE sample_batch_id=?"
            . self::onlyIdsSql($primaryKeyColumn, $onlyIds) . " ORDER BY $orderBy, $primaryKeyColumn";
        $samplesInfo = $this->db->rawQuery($samplesQuery, [$id]);
        foreach ($samplesInfo as $sample) {
            $displayOrder[] = "s_" . $sample[$primaryKeyColumn];
            $content .= '<li class="ui-state-default" id="s_' . $sample[$primaryKeyColumn] . '">'
                . self::sampleLabel($sample, $patientIdColumn) . '</li>';
        }
        return ['content' => $content, 'labelNewContent' => $labelNewContent, 'displayOrder' => $displayOrder];
    }

    public function generateLabelOrderContent(array $batchInfo, $batchControlNames, $samplesResult, $samplesCount, $primaryKeyColumn, $patientIdColumn, $table, $testType, ?array $onlyIds = null): array
    {
        $labelNewContent = '';
        $jsonToArray = json_decode((string)$batchInfo['label_order'], true);
        $jsonToArray = is_array($jsonToArray) ? $jsonToArray : [];
        // Only the batch's own control names label its saved controls and show that
        // they changed: $batchControlNames falls back to another batch's on the same
        // machine, so a saved order never reads it.
        $ownControlNames = self::ownControls(json_decode((string) ($batchInfo['control_names'] ?? ''), true));
        $jsonToArray = self::controlEntries($jsonToArray, $ownControlNames);
        // The list and the order it submits are built as one sequence, so the
        // positions the operator sees are the positions saved and printed.
        $items = [];

        // The batch's samples now, by their entry in the order (s_<id>). The saved
        // order was saved before any later change to the batch, so it can name a
        // sample taken out since and miss one put in since.
        $batchSamples = [];
        foreach ($samplesResult as $sample) {
            // Only a sample the user may see: another lab's code and patient id stay unseen.
            if ($onlyIds === null || in_array((int) $sample[$primaryKeyColumn], $onlyIds, true)) {
                $batchSamples['s_' . $sample[$primaryKeyColumn]] = $sample;
            }
        }

        if (self::controlsChanged($jsonToArray, $ownControlNames)) {
            // The controls changed since the order was saved, or the saved order
            // is empty: controls first, then the samples in the page's sort order,
            // as for a batch with no order.
            foreach ($ownControlNames as $key => $value) {
                $existingValue = $value ?? "";
                $liLabel = self::controlLabel((string) $key, $ownControlNames);
                $items[(string) $key] = $liLabel;
                $labelNewContent .= ' <tr><th>' . $liLabel . ' :</th><td> <input class="form-control" type="text"'
                    . ' name="controls[' . OutputEscapeUtility::html($key) . ']"'
                    . ' value="' . self::storedHtml($existingValue) . '"'
                    . ' placeholder="' . _htmlTranslate('Enter label name') . '"/></td></tr>';
            }
            foreach ($batchSamples as $entry => $sample) {
                $items[$entry] = self::sampleLabel($sample, $patientIdColumn);
            }
        } else {
            foreach ($jsonToArray as $jsonValue) {
                $jsonValue = self::canonicalEntry((string) $jsonValue);
                if (self::isSampleEntry($jsonValue)) {
                    // Show a saved sample only while it is in the batch and the user
                    // may see it ($samplesResult holds just those), and only once.
                    if (isset($batchSamples[$jsonValue]) && !isset($items[$jsonValue])) {
                        $items[$jsonValue] = self::sampleLabel($batchSamples[$jsonValue], $patientIdColumn);
                    }
                } elseif (!isset($items[$jsonValue])) {
                    // A control saved twice is listed, and given a label field, once.
                    $existingValue = $ownControlNames[$jsonValue] ?? "";
                    $label = self::controlLabel($jsonValue, $ownControlNames);
                    $items[$jsonValue] = $label;
                    $labelNewContent .= ' <tr><th>' . $label . ' :</th><td>'
                        . ' <input class="form-control" type="text"'
                        . ' name="controls[' . OutputEscapeUtility::html($jsonValue) . ']"'
                        . ' value="' . self::storedHtml($existingValue) . '"'
                        . ' placeholder="' . _htmlTranslate('Enter label name') . '"/></td></tr>';
                }
            }
            // A sample put in the batch after the order was saved goes at the end,
            // in the page's sort order. Left out, it would be missing from the
            // positions, though it is still in the batch.
            foreach ($batchSamples as $entry => $sample) {
                $items[$entry] ??= self::sampleLabel($sample, $patientIdColumn);
            }
        }

        $content = '';
        foreach ($items as $entry => $label) {
            $content .= '<li class="ui-state-default" id="' . OutputEscapeUtility::html($entry) . '">'
                . $label . '</li>';
        }
        return [
            'content' => $content,
            'labelNewContent' => $labelNewContent,
            'displayOrder' => array_map('strval', array_keys($items)),
        ];
    }

    /**
     * A sample's line on the positions page, as HTML text. The code and patient
     * id are stored encoded (&lt;), or raw when saved before the encoding or by an
     * import: either way they print as text, once encoded.
     *
     * @param array<string, mixed> $sample
     */
    private static function sampleLabel(array $sample, string $patientIdColumn): string
    {
        $text = OutputEscapeUtility::plainText((string) ($sample['sample_code'] ?? ''))
            . ' - ' . OutputEscapeUtility::plainText((string) ($sample[$patientIdColumn] ?? ''));
        return OutputEscapeUtility::html($text);
    }

    /**
     * The ORDER BY the positions page lists a batch's samples in: the sort saved
     * with the batch, or sample code. Add the primary key to break ties.
     *
     * @param array<string, mixed> $batchInfo the batch_details row
     */
    public function batchOrderBy(array $batchInfo): string
    {
        $attributes = json_decode((string) ($batchInfo['batch_attributes'] ?? ''), true);
        $attributes = is_array($attributes) ? $attributes : [];
        return $this->getOrderBy(
            $attributes['sort_by'] ?? 'sampleCode',
            $this->getSortType($attributes['sort_type'] ?? 'asc')
        );
    }

    /**
     * The batch's samples in the order the positions page lists them: by the
     * sort saved with the batch, or by sample code. The worksheet adds samples
     * missing from the saved order in this order, as the page does.
     *
     * @param array<string, mixed> $batchInfo the batch_details row
     * @param list<int> $batchSampleIds the samples to list
     * @return list<int>
     */
    public function sortedBatchSampleIds(
        array $batchInfo,
        int $batchId,
        string $table,
        string $primaryKeyColumn,
        array $batchSampleIds
    ): array {
        $orderBy = $this->batchOrderBy($batchInfo);
        $rows = $this->db->rawQuery(
            "SELECT $primaryKeyColumn FROM $table WHERE sample_batch_id = ?"
                . self::onlyIdsSql($primaryKeyColumn, $batchSampleIds) . " ORDER BY $orderBy, $primaryKeyColumn",
            [(string) $batchId]
        ) ?: [];
        return array_map('intval', array_column($rows, $primaryKeyColumn));
    }

    /**
     * A batch's saved label order, made to match the batch as it is now, for the
     * worksheet. The order was saved before any later change to the batch: a
     * sample since taken out is dropped, and one since put in goes at the end, so
     * the worksheet lists every sample in the batch, each once. Controls keep
     * their places, unless the controls changed since: then the order is built
     * again, controls first, as the positions page builds it.
     *
     * The pooled TB worksheet passes $keepSavedSamples: a fixed pool keeps a sample
     * taken out of the batch, so every saved sample keeps its place and the pool
     * service, which knows the pools, leaves out the ones that are in none.
     *
     * @param array<array-key, mixed> $labelOrder the decoded label_order, in position order
     * @param list<int> $batchSampleIds the batch's samples now, in the order to add them
     * @param mixed $controlNames the batch's own control names (its control_names, decoded);
     *     anything but an array is no names
     * @return list<string>
     */
    public static function worksheetOrder(
        array $labelOrder,
        array $batchSampleIds,
        mixed $controlNames,
        bool $keepSavedSamples = false
    ): array {
        $controls = self::ownControls($controlNames);
        $labelOrder = self::controlEntries($labelOrder, $controls);
        $inBatch = array_fill_keys(array_map(static fn($id): string => 's_' . (int) $id, $batchSampleIds), true);
        $changed = self::controlsChanged($labelOrder, $controls);
        if ($changed && !$keepSavedSamples) {
            return array_merge(array_map('strval', array_keys($controls)), array_keys($inBatch));
        }

        $order = [];
        $listed = [];
        if ($changed) {
            // Controls first, as rebuilt; the saved samples follow in their order.
            foreach (array_keys($controls) as $control) {
                $listed[(string) $control] = true;
                $order[] = (string) $control;
            }
        }
        foreach ($labelOrder as $entry) {
            $entry = self::canonicalEntry((string) $entry);
            $isSample = self::isSampleEntry($entry);
            // A sample no longer in the batch is dropped, and an entry saved twice
            // is printed once, as the positions page lists it.
            if (
                isset($listed[$entry]) || ($changed && !$isSample)
                || ($isSample && !$keepSavedSamples && !isset($inBatch[$entry]))
            ) {
                continue;
            }
            $listed[$entry] = true;
            $order[] = $entry;
        }
        foreach (array_keys($inBatch) as $entry) {
            if (!isset($listed[$entry])) {
                $order[] = $entry;
            }
        }
        return $order;
    }

    /**
     * The worksheet's alpha-numeric positions (A1 to A12, B1, ... H12), keyed
     * 0, 1, 2 ... A batch longer than the 96 of a plate numbers the rest 97, 98 ...
     * One position more than $count is given: the worksheet reads the next one
     * after its last row.
     *
     * @return list<string>
     */
    public static function platePositions(int $count): array
    {
        $positions = [];
        foreach (range('A', 'H') as $row) {
            foreach (range(1, 12) as $column) {
                $positions[] = $row . $column;
            }
        }
        for ($n = count($positions) + 1; $n <= $count + 1; $n++) {
            $positions[] = (string) $n;
        }
        return $positions;
    }

    /**
     * Whether the controls in a saved order are not the batch's controls now:
     * one was added, taken out or replaced. Their order does not count. With no
     * control names to go by, the saved controls stand: building the order again
     * would leave them out.
     *
     * @param list<string> $labelOrder as controlEntries() gives it
     * @param array<string, mixed> $controlNames as ownControls() gives them
     */
    private static function controlsChanged(array $labelOrder, array $controlNames): bool
    {
        if ($controlNames === []) {
            return false;
        }
        $saved = [];
        foreach ($labelOrder as $entry) {
            if (!self::isSampleEntry((string) $entry)) {
                $saved[(string) $entry] = true;
            }
        }
        $now = array_fill_keys(array_map('strval', array_keys($controlNames)), true);
        return array_diff_key($saved, $now) !== [] || array_diff_key($now, $saved) !== [];
    }

    /**
     * Whether a batch's positions are built from what was saved with it: a
     * readable, non-empty label order, or, failing that, its own control names.
     * With neither, the page and the worksheet list the instrument's controls
     * and then the samples, as for a new batch.
     *
     * @param array<string, mixed> $batchInfo the batch_details row
     */
    public static function usesSavedOrder(array $batchInfo): bool
    {
        if (trim((string) ($batchInfo['label_order'] ?? '')) === '') {
            return false;
        }
        $order = json_decode((string) $batchInfo['label_order'], true);
        return (is_array($order) && $order !== [])
            || self::ownControls(json_decode((string) ($batchInfo['control_names'] ?? ''), true)) !== [];
    }

    /**
     * A batch's own control names (its control_names, decoded), by their entry
     * in the order. A key that reads as a sample's (s_<id>) is no control: the
     * names are posted, and the worksheet would take it for a sample.
     *
     * @return array<string, mixed>
     */
    private static function ownControls(mixed $controlNames): array
    {
        $controls = [];
        foreach (is_array($controlNames) ? $controlNames : [] as $key => $name) {
            if (!self::isSampleEntry((string) $key)) {
                $controls[(string) $key] = $name;
            }
        }
        return $controls;
    }

    /**
     * A saved order with each control under its entry. The page used to save a
     * control whose controls had changed under its name ("Positive") instead of
     * its entry (in_house_controls_1): a name is read as the first control of
     * that name not yet placed, so two controls of one name each get a place.
     *
     * @param array<array-key, mixed> $labelOrder
     * @param array<string, mixed> $controls as ownControls() gives them
     * @return list<string>
     */
    private static function controlEntries(array $labelOrder, array $controls): array
    {
        $labelOrder = self::inPlateOrder($labelOrder);
        // A control the order names by its entry is placed already: only the
        // others are left for its names.
        $placed = array_fill_keys(array_map('strval', $labelOrder), true);
        $byName = [];
        foreach ($controls as $key => $name) {
            if (!isset($placed[(string) $key])) {
                $byName[(string) $name][] = $key;
            }
        }
        $entries = [];
        foreach ($labelOrder as $entry) {
            $entry = (string) $entry;
            if (!self::isSampleEntry($entry) && !isset($controls[$entry]) && ($byName[$entry] ?? []) !== []) {
                $entry = (string) array_shift($byName[$entry]);
            }
            $entries[] = $entry;
        }
        return $entries;
    }

    /**
     * A saved order's entries in position order. It is keyed by its positions
     * (0, 1, 2 ..., or A1, A2 ... H12, 97 ... for alpha-numeric ones), and those
     * keys, not the order the JSON lists them in, say where each entry goes.
     *
     * @param array<array-key, mixed> $labelOrder
     * @return list<mixed>
     */
    private static function inPlateOrder(array $labelOrder): array
    {
        $rank = array_flip(self::platePositions(count($labelOrder)));
        $keys = array_map('strval', array_keys($labelOrder));
        if (array_filter(array_keys($labelOrder), 'is_int') === array_keys($labelOrder)) {
            ksort($labelOrder, SORT_NUMERIC);
        } elseif (array_diff($keys, array_map('strval', array_keys($rank))) === []) {
            uksort($labelOrder, static fn($a, $b): int => $rank[(string) $a] <=> $rank[(string) $b]);
        }
        // Keyed by anything else: as listed.
        return array_values($labelOrder);
    }

    /**
     * A control's label on the positions page and the worksheet: the name the
     * batch gave it, or one made from its entry, translated (in_house_controls_1:
     * "In-House Control 1", as a batch with no saved order shows it). As HTML.
     *
     * @param mixed $controlNames the batch's control_names, decoded
     */
    public static function controlLabel(string $entry, mixed $controlNames): string
    {
        $name = is_array($controlNames) ? trim((string) ($controlNames[$entry] ?? '')) : '';
        // A label left empty is saved as one made from the entry ("In House Controls
        // 1", see save-batch-position-helper.php): that is no name of the lab's own.
        $generated = ucwords(str_replace('no of ', '', str_replace('_', ' ', $entry)));
        if ($name !== '' && $name !== $generated) {
            return self::storedHtml($name);
        }
        $kinds = [
            'in_house_controls' => 'In-House Control',
            'manufacturer_controls' => 'Manufacturer Control',
            'calibrators' => 'Calibrator',
        ];
        // Older orders name a control no_of_in_house_controls_1.
        $kind = '/^(?:no_of_)?(in_house_controls|manufacturer_controls|calibrators)_(\d+)$/';
        if (preg_match($kind, $entry, $m) === 1) {
            return self::storedHtml(_translate($kinds[$m[1]]) . ' ' . $m[2]);
        }
        return self::storedHtml(str_replace(['in house', 'no of '], ['In-House', ' '], str_replace('_', ' ', $entry)));
    }

    /** A stored value (encoded < > &, or raw) for HTML text or a quoted attribute. */
    private static function storedHtml(mixed $value): string
    {
        return OutputEscapeUtility::html(OutputEscapeUtility::plainText((string) $value));
    }

    /** True for a sample's entry in a batch's label order (s_<id>), false for a control's. */
    private static function isSampleEntry(string $entry): bool
    {
        $parts = explode('_', $entry);
        return count($parts) > 1 && $parts[0] === 's';
    }

    /**
     * An entry as the batch's samples are keyed: s_01 and s_1 are one sample, as
     * the save reads the id, so they are listed once.
     */
    private static function canonicalEntry(string $entry): string
    {
        return self::isSampleEntry($entry) ? 's_' . (int) explode('_', $entry)[1] : $entry;
    }

    public function generateContent($samplesResult, $batchInfo, $batchControlNames, $configControl, $samplesCount, $table, $primaryKeyColumn, $patientIdColumn, $testType, $orderBy, $id, ?array $onlyIds = null): array
    {
        $content = '';
        $labelNewContent = '';
        $displayOrder = [];
        if (self::usesSavedOrder($batchInfo)) {
            $contentData = $this->generateLabelOrderContent($batchInfo, $batchControlNames, $samplesResult, $samplesCount, $primaryKeyColumn, $patientIdColumn, $table, $testType, $onlyIds);
            $content = $contentData['content'];
            $labelNewContent = $contentData['labelNewContent'];
            $displayOrder = $contentData['displayOrder'];
        } else {
            $contentData = $this->generateDefaultContent($configControl, $primaryKeyColumn, $patientIdColumn, $orderBy, $id, $table, $testType, $onlyIds);
            $content = $contentData['content'];
            $labelNewContent = $contentData['labelNewContent'];
            $displayOrder = $contentData['displayOrder'];
        }
        return ['content' => $content, 'labelNewContent' => $labelNewContent, 'displayOrder' => $displayOrder];
    }

    public function getLastInstumentForBatch($testType)
    {
        $getmachineQuery = "SELECT machine FROM batch_details WHERE test_type= ? ORDER BY `request_created_datetime` DESC limit 1";
        $machineData = $this->db->rawQueryOne($getmachineQuery, [$testType]);
        return $machineData['machine'];
    }
}
