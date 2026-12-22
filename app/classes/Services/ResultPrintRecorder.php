<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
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
 * - From the print page only: one print event per sample.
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

    private readonly string $now;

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
    }

    /**
     * Records that $sample's page printed. $event is the print event's text,
     * saved when the print page asked for the print.
     *
     * @param array<string, mixed> $sample the sample's row, as the page read it
     */
    public function printed(array $sample, ?string $event = null): void
    {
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
        $codes = array_filter([$sample['sample_code'] ?? '', $sample['remote_sample_code'] ?? '']);
        $code = implode(' / ', array_unique($codes));
        return sprintf(
            _translate('%1$s printed the %2$s result of sample %3$s'),
            ($_SESSION['userName'] ?? '') ?: _translate('System'),
            _translate($test),
            $code
        );
    }

    /** Saves everything printed() recorded, or nothing. */
    public function save(): void
    {
        $this->db->beginTransaction();
        try {
            foreach ($this->printed as ['sample' => $sample, 'event' => $event]) {
                $this->stamp($sample);
                if ($this->fromPrintPage && $event !== null) {
                    $this->db->insert('activity_log', [
                        'event_type' => 'print-result',
                        'action' => $event,
                        'resource' => 'print-test-result',
                        'date_time' => $this->now,
                    ]);
                }
            }
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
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
        return (int) ($attributes["result_printed_{$place}_count"] ?? 0) + 1;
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
        foreach ($this->resultColumns as $column) {
            $this->db->whereRaw("$column <=> ?", [$sample[$column] ?? null]);
        }
        if ($this->resultsInOtherRows) {
            // A first print on the STS moves the date too, to its own print date.
            $this->db->whereRaw(
                '(last_modified_datetime <=> ? OR last_modified_datetime = result_printed_on_sts_datetime)',
                [$sample['last_modified_datetime'] ?? null]
            );
        }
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
