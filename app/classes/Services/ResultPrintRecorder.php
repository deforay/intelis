<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\DownloadTokenUtility;
use InvalidArgumentException;
use Throwable;

/**
 * Records a result print: its print dates, counts and print events.
 *
 * A result page calls printed() for each sample once its page is written. The
 * print page calls save() once the joined PDF is written. Nothing is saved
 * before then, and save() saves everything in one transaction, so a print
 * that fails records nothing.
 *
 * What a print records:
 * - On the LIS: the LIS print date and count. A first print also marks the
 *   row to send, so the STS receives the date.
 * - On the STS: the STS print date and count. A first print also moves
 *   last_modified_datetime, so the lab hears of it.
 * - On the STS by a user of a testing lab (cloud LIS): the LIS print date and
 *   count. The lab printed the result, and has no other install to tell.
 * - On a standalone install, from the print page only: the first print date,
 *   and the date columns the module names in $firstPrintColumns, when empty.
 * - From the print page only: one print event per sample in a PDF the user gets.
 *
 * A report opened from its QR code or in the app is viewed, not printed. It records nothing.
 *
 * Every save is worked out from the row as it is when saved, not as it was
 * read. A print saved by someone else meanwhile still counts, and a newer
 * date stays. A save writes only to the operator's lab's samples, and only
 * while a sample holds the results its page printed: a result changed
 * meanwhile has not been printed.
 */
final class ResultPrintRecorder
{
    /** @var list<array{sample: array<string, mixed>, event: ?string}> */
    private array $printed = [];

    /** @var list<int> the samples with a print date after save() */
    private array $marked = [];

    /** @var array<int, string> the code of each sample whose results changed while it printed, by id */
    private array $changed = [];

    private readonly string $now;

    /** Whether the PDF is to be read, not printed: see ResultPdfService::view(). */
    private readonly bool $onlyViewed;

    /**
     * @param string $table the module's form table, such as form_cd4
     * @param string $idColumn its key, such as cd4_id
     * @param list<string> $resultColumns the columns the page prints as results
     * @param bool $fromPrintPage whether the print page asked for this print
     * @param list<string> $firstPrintColumns dates a standalone first print sets when they are empty
     * @param bool $resultsInOtherRows whether the page also prints results from another table's rows,
     *                                 whose saves move the sample's last_modified_datetime
     */
    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
        private readonly string $table,
        private readonly string $idColumn,
        private readonly array $resultColumns,
        private readonly bool $fromPrintPage,
        private readonly array $firstPrintColumns = [],
        private readonly bool $resultsInOtherRows = false,
    ) {
        // The names go into SQL as they are.
        foreach ([$table, $idColumn, ...$resultColumns, ...$firstPrintColumns] as $name) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
                throw new InvalidArgumentException("Not a table or column name: $name");
            }
        }
        $this->now = DateUtility::getCurrentDateTime();
        $this->onlyViewed = ResultQrCodeService::isView();
    }

    /**
     * Records that $sample's page printed. $event is the print event's text,
     * saved when the print page asked for the print.
     *
     * @param array<string, mixed> $sample the sample's row, as the page read it
     */
    public function printed(array $sample, ?string $event = null): void
    {
        if ($this->onlyViewed) {
            return;
        }
        $this->printed[] = ['sample' => $sample, 'event' => $event];
    }

    /**
     * The print event's text, such as "Ada printed the VL result of sample
     * VL001 / R001". It names the sample, by the lab's code and the STS's, and never the patient: patient details may be
     * encrypted, and the activity log is not.
     *
     * @param array<string, mixed> $sample the sample's row
     */
    public static function event(string $test, array $sample): string
    {
        return sprintf(
            _translate('%1$s printed the %2$s result of sample %3$s'),
            ($_SESSION['userName'] ?? '') ?: _translate('System'),
            _translate($test),
            self::code($sample)
        );
    }

    /**
     * The sample's code by the lab and by the STS, such as "VL001 / R001".
     *
     * @param array<string, mixed> $sample the sample's row
     */
    private static function code(array $sample): string
    {
        $codes = array_filter([$sample['sample_code'] ?? '', $sample['remote_sample_code'] ?? '']);
        return implode(' / ', array_unique($codes));
    }

    /**
     * Saves everything printed() recorded, or nothing.
     *
     * @param bool $details whether answer() will send the details. It then deletes a PDF with only
     *                      old results, so nobody printed those, and they get no print event.
     * @return list<int> the ids of the samples that now have a print date, from this print or an
     *                   earlier one. A result that changed before its first print was saved has none.
     */
    public function save(bool $details = false): array
    {
        $changed = [];
        $changedEvents = [];
        $this->db->beginTransaction();
        try {
            foreach ($this->printed as ['sample' => $sample, 'event' => $event]) {
                $hasChanged = $this->hasChanged($sample);
                if ($hasChanged) {
                    $changed[(int) $sample[$this->idColumn]] = self::code($sample);
                }
                $this->stamp($sample);
                if (!$this->fromPrintPage || $event === null) {
                    continue;
                }
                if ($hasChanged) {
                    $changedEvents[] = $event;
                } else {
                    $this->saveEvent($event);
                }
            }
            // The page of a changed sample is in the user's hands only when the PDF is.
            if (!$details || !$this->allIn($changed)) {
                foreach ($changedEvents as $event) {
                    $this->saveEvent($event);
                }
            }
            $marked = $this->withPrintDate();
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
        $this->changed = $changed;
        return $this->marked = $marked;
    }

    /**
     * What a result page answers once the print is saved: the download token of $file. The print
     * pages ask for $details, and get JSON:
     *
     * - file: the token, or null when every result in the PDF changed while it was made. Such a
     *   PDF shows only old results, so it is deleted.
     * - printed: the ids save() returned, as text
     * - changed: the codes of the samples whose pages show an old result, reprints included
     */
    public function answer(string $file, bool $details): string
    {
        if (!$details) {
            return DownloadTokenUtility::sign($file);
        }
        $usable = !$this->allIn($this->changed);
        if (!$usable && is_file($file)) {
            unlink($file);
        }
        return json_encode([
            'file' => $usable ? DownloadTokenUtility::sign($file) : null,
            'printed' => array_map(strval(...), $this->marked),
            'changed' => array_values($this->changed),
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function saveEvent(string $event): void
    {
        $this->db->insert('activity_log', [
            'event_type' => 'print-result',
            'action' => $event,
            'resource' => 'print-test-result',
            'date_time' => $this->now,
        ]);
    }

    /**
     * Whether every printed sample is in $changed, so the PDF shows only old results.
     *
     * @param array<int, string> $changed
     */
    private function allIn(array $changed): bool
    {
        $ids = array_map(fn(array $print): int => (int) $print['sample'][$this->idColumn], $this->printed);
        return array_diff($ids, array_keys($changed)) === [];
    }

    /** @return list<int> the ids of the printed samples that have a print date */
    private function withPrintDate(): array
    {
        $ids = array_map(fn(array $print): int => (int) $print['sample'][$this->idColumn], $this->printed);
        if ($ids === []) {
            return [];
        }
        $rows = $this->db->rawQuery(
            "SELECT $this->idColumn AS id FROM $this->table"
            . " WHERE $this->idColumn IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
            . ' AND ' . self::date('result_printed_datetime') . ' IS NOT NULL',
            $ids
        );
        return array_map(intval(...), array_column($rows, 'id'));
    }

    /**
     * Whether the sample's results are no longer those its page printed. Locks the row, so they
     * stay as they are until the print is saved.
     *
     * @param array<string, mixed> $sample
     */
    private function hasChanged(array $sample): bool
    {
        [$same, $values] = $this->sameResults($sample);
        $row = $this->db->rawQueryOne(
            "SELECT ($same) AS same FROM $this->table WHERE $this->idColumn = ? FOR UPDATE",
            [...$values, $sample[$this->idColumn]]
        );
        return !empty($row) && (int) $row['same'] === 0;
    }

    /**
     * The condition that a row still holds the results its page printed, and its values.
     *
     * @param array<string, mixed> $sample
     * @return array{string, list<mixed>}
     */
    private function sameResults(array $sample): array
    {
        $conditions = [];
        $values = [];
        foreach ($this->resultColumns as $column) {
            $conditions[] = "$column <=> ?";
            $values[] = $sample[$column] ?? null;
        }
        if ($this->resultsInOtherRows) {
            // A first print on the STS moves the date too, to its own print date.
            $conditions[] = '(last_modified_datetime <=> ?'
                . ' OR COALESCE(last_modified_datetime = result_printed_on_sts_datetime, FALSE))';
            $values[] = $sample['last_modified_datetime'] ?? null;
        }
        return [implode(' AND ', $conditions), $values];
    }

    /**
     * How many times this place has printed the sample, this print included.
     * A form prints it to mark a duplicate.
     *
     * @param array<string, mixed> $sample the sample's row, as the page read it
     */
    public function printNumber(array $sample): int
    {
        $place = $this->general->treatAsLIS() || !$this->general->isSTSInstance() ? 'lis' : 'sts';
        if (!DateUtility::isDateValid($sample["result_printed_on_{$place}_datetime"] ?? null)) {
            return 1;
        }
        $attributes = json_decode((string) ($sample['form_attributes'] ?? ''), true) ?: [];
        $printed = (int) ($attributes["result_printed_{$place}_count"] ?? 0);
        // A report that is only viewed shows the number of the last print.
        return $this->onlyViewed ? max(1, $printed) : $printed + 1;
    }

    /** @param array<string, mixed> $sample */
    private function stamp(array $sample): void
    {
        if ($this->general->isLISInstance()) {
            // results-sender.php sends rows with data_sync = 0. A reprint is not a
            // change the STS has to hear about again.
            $this->update($sample, $this->stamps('lis', [
                'data_sync' => $this->db->func('IF(' . self::date('result_printed_on_lis_datetime') . ' IS NULL, 0, data_sync)'),
            ]));
        } elseif ($this->general->isCloudLISMode()) {
            $this->update($sample, $this->stamps('lis', []));
        } elseif ($this->general->isSTSInstance()) {
            // The lab learns of an STS print only while the row is inside the
            // request sync window, measured on last_modified_datetime. A reprint
            // must not move it. An edit saved while the print ran keeps its time.
            $this->update($sample, $this->stamps('sts', [
                'last_modified_datetime' => $this->db->func(
                    'IF(' . self::date('result_printed_on_sts_datetime') . ' IS NULL,'
                    . ' GREATEST(COALESCE(' . self::date('last_modified_datetime') . ', ?), ?), last_modified_datetime)',
                    [$this->now, $this->now]
                ),
            ]));
        } elseif ($this->fromPrintPage) {
            $first = [];
            foreach ([...$this->firstPrintColumns, 'result_printed_datetime'] as $column) {
                // A date already set, such as when the API sent the result, stays.
                $first[$column] = $this->db->func('COALESCE(' . self::date($column) . ', ?)', [$this->now]);
            }
            $this->update(
                $sample,
                $first,
                self::date('result_printed_datetime') . ' IS NULL'
            );
        }
    }

    /**
     * The stamps for the LIS ('lis') or the STS ('sts'). The first print sets
     * the first print date and starts the count at 1, and each reprint adds 1.
     * $firstPrintOnly come before the first print date: MySQL sets columns
     * left to right, so they still see the date as it was.
     *
     * @param array<string, mixed> $firstPrintOnly
     * @return array<string, mixed>
     */
    private function stamps(string $place, array $firstPrintOnly): array
    {
        $printedOn = "result_printed_on_{$place}_datetime";
        $count = "'$.result_printed_{$place}_count'";
        return $firstPrintOnly + [
            'form_attributes' => $this->db->func(
                "JSON_SET(COALESCE(form_attributes, JSON_OBJECT()), $count, IF(" . self::date($printedOn) . " IS NULL, 1,"
                . " COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(form_attributes, $count)) AS UNSIGNED), 0) + 1))"
            ),
            $printedOn => $this->db->func('COALESCE(' . self::date($printedOn) . ', ?)', [$this->now]),
            'result_printed_datetime' => $this->db->func(
                'GREATEST(COALESCE(' . self::date('result_printed_datetime') . ', ?), ?)',
                [$this->now, $this->now]
            ),
        ];
    }

    /** A date column, NULL when it holds the zero date old rows may have: that date was never set. */
    private static function date(string $column): string
    {
        return "NULLIF($column, '0000-00-00 00:00:00')";
    }

    /**
     * @param array<string, mixed> $sample
     * @param array<string, mixed> $data
     */
    private function update(array $sample, array $data, ?string $condition = null): void
    {
        $this->db->whereEq($this->idColumn, $sample[$this->idColumn]);
        $this->db->whereRaw(...$this->sameResults($sample));
        if ($condition !== null) {
            $this->db->whereRaw($condition);
        }
        $scope = $this->general->labScopeWhere('');
        if ($scope !== '') {
            $this->db->whereRaw($scope);
        }
        $this->db->update($this->table, $data);
    }
}
