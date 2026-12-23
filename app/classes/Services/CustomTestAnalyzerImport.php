<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use RuntimeException;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * Records an analyzer result on a Custom Test sample, as one test
 * (generic_test_results) of that sample.
 *
 * As on the per-test TB form, an import only adds a test, or fills in one the lab
 * opened for the same method and left without a result. It never changes a result
 * on record, and never writes the final interpretation or the sample's status:
 * the lab decides those on the result page.
 */
final class CustomTestAnalyzerImport
{
    /** @var array<int, CustomTestAnalyzerSetup>|null active tests that list analyzer names, by test type id */
    private ?array $setups = null;

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /** Whether any active Custom Test lists analyzer names. */
    public function isSetUp(): bool
    {
        return $this->setups() !== [];
    }

    /**
     * The active Custom Tests that list one of these analyzer names.
     *
     * @param list<string> $names
     * @return list<int>
     */
    public function testTypesNamed(array $names): array
    {
        return array_values(array_unique(array_map(intval(...), $this->groupsNamed($names))));
    }

    /**
     * The result groups of active Custom Tests that list one of these analyzer names.
     *
     * @param list<string> $names
     * @return list<string> as "test type id:group"
     */
    public function groupsNamed(array $names): array
    {
        $groups = [];
        foreach ($names === [] ? [] : $this->setups() as $id => $setup) {
            foreach ($setup->groupsNamed($names) as $group) {
                $groups[] = "$id:$group";
            }
        }
        return $groups;
    }

    /**
     * @param array<string, mixed>  $found  the sample, as the codes the analyzer sent matched it
     * @param list<string>          $names  the analyzer's names for the test it ran
     * @param callable(): mixed     $testedBy the user id of the tester
     * @param array<string, mixed>  $run    columns of generic_test_results known from the run
     * @param array<string, mixed>  $sampleRun columns of form_generic, set when this is the sample's latest test
     * @param ?int $scopedLabId the only lab whose samples may change; null for any
     * @return string the outcome: 'updated' when recorded, otherwise the reason it was not
     */
    public function record(
        array $found,
        string $orderId,
        string $testId,
        array $names,
        string $result,
        string $unit,
        ?string $testedAt,
        callable $testedBy,
        array $run,
        array $sampleRun,
        int $labId,
        bool $updateModifiedTime,
        ?int $scopedLabId = null,
        bool $includeLocked = false
    ): string {
        $sampleId = (int) $found['sample_id'];
        // Read again under a lock: the same result can arrive over the API and the
        // importer at once, and a user can be saving the sample.
        $sample = $this->db->rawQueryOne('SELECT * FROM form_generic WHERE sample_id = ? FOR UPDATE', [$sampleId]);
        // Its code, lab or lock can have changed since it was looked up.
        if (
            empty($sample)
            || ($scopedLabId !== null && (int) $sample['lab_id'] !== $scopedLabId)
            || !self::stillCarries($sample, $found, $orderId, $testId)
        ) {
            return 'no_matching_sample';
        }
        if (!$includeLocked && ($sample['locked'] ?? '') === 'yes') {
            return 'sample_locked';
        }
        $setup = $this->setups()[(int) ($sample['test_type'] ?? 0)] ?? null;
        $groups = $setup?->groupsNamed($names) ?? [];
        if ($setup === null || $groups === []) {
            return CustomTestAnalyzerSetup::UNKNOWN_TEST;
        }
        if (count($groups) > 1) {
            return CustomTestAnalyzerSetup::AMBIGUOUS_TEST;
        }

        $status = (int) $sample['result_status'];
        if (($sample['is_sample_rejected'] ?? '') === 'yes' || $status === REJECTED) {
            return 'sample_rejected';
        }
        // A result that arrives after the final interpretation is the lab's to weigh.
        if (
            trim((string) $sample['result']) !== ''
            || trim((string) $sample['final_result_interpretation']) !== ''
            || $status === ACCEPTED
        ) {
            return 'result_finalized';
        }
        if ($testedAt === null) {
            return 'no_test_datetime';
        }

        $reading = $setup->read($groups[0], $result, $unit);
        if (is_string($reading)) {
            return $reading;
        }

        // Compared to the minute: a save of the result page drops the seconds.
        $minute = substr($testedAt, 0, 16);
        $open = null;
        // Locked too, because a plain read does not see a test that another import
        // added while this one waited for the sample.
        $tests = $this->db->rawQuery(
            'SELECT * FROM generic_test_results WHERE generic_id = ? AND test_name = ? ORDER BY test_id FOR UPDATE',
            [$sampleId, $reading['method']]
        ) ?: [];
        foreach ($tests as $test) {
            $recorded = substr((string) $test['sample_tested_datetime'], 0, 16);
            $answered = trim((string) $test['result']) !== '';
            if ($answered && $recorded === $minute) {
                // Also when the lab has since changed that test's result: theirs stands.
                return 'already_up_to_date';
            }
            if ($answered && $recorded > $minute) {
                return 'newer_result_on_record';
            }
            if (
                $open === null
                && !$answered
                && ($test['is_sample_rejected'] ?? '') !== 'yes'
                && in_array((int) $test['lab_id'], [0, $labId], true)
            ) {
                $open = $test;
            }
        }

        $tester = $testedBy();
        $run['tested_by'] = $tester === null ? null : (string) $tester;
        $row = [
            'lab_id' => $labId,
            'facility_id' => $labId,
            'test_name' => $reading['method'],
            'result' => $reading['result'],
            'final_result' => $reading['result'],
            'result_unit' => $reading['unit'],
            'is_sample_rejected' => 'no',
            'sample_tested_datetime' => $testedAt,
            'updated_datetime' => DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ] + $run;
        if ($open === null) {
            $testId = $this->db->insert('generic_test_results', $row + [
                'generic_id' => $sampleId,
                'sample_received_at_lab_datetime' => $sample['sample_received_at_lab_datetime'],
            ]);
            $written = (bool) $testId;
        } else {
            $testId = $open['test_id'];
            // What the lab entered stays where the run says nothing.
            $row = array_filter($row, static fn(mixed $value): bool => $value !== null);
            if (!isset($run['testing_platform'])) {
                unset($sampleRun['test_platform'], $sampleRun['instrument_id']);
            }
            $this->db->whereEq('test_id', $testId);
            $written = $this->db->update('generic_test_results', $row) === true;
        }
        if (!$written) {
            return 'update_failed';
        }

        // As the result page leaves them, form_generic carries the details of the
        // latest test. The analyzer is this run's only when this run is that test.
        $latest = GenericTestsService::latestTest($this->db, $sampleId, forUpdate: true);
        $data = GenericTestsService::sampleColumnsOf($latest);
        if ((int) $latest['test_id'] === (int) $testId) {
            $data += $sampleRun;
        }
        // A sample referred in from another lab keeps that lab.
        if (!empty($sample['lab_id'])) {
            unset($data['lab_id']);
        }
        $data['data_sync'] = 0;
        if ($updateModifiedTime) {
            $data['last_modified_datetime'] = DateUtility::getCurrentDateTime();
        }
        $this->db->whereEq('sample_id', $sampleId);
        if ($this->db->update('form_generic', $data) !== true) {
            // Thrown, so the caller rolls the added test back too.
            throw new RuntimeException("Recorded a test on Custom Test sample $sampleId but could not update the sample");
        }
        return 'updated';
    }

    /**
     * Whether the sample still has the code it was found by, on the columns
     * InterfacingService::findSample() matches.
     *
     * @param array<string, mixed> $sample
     * @param array<string, mixed> $found
     */
    private static function stillCarries(array $sample, array $found, string $orderId, string $testId): bool
    {
        $columns = [
            'sample_code' => [$orderId],
            'remote_sample_code' => [$orderId, $testId],
            'lab_assigned_code' => [$testId],
        ];
        if (array_all($columns, static fn(array $_, string $column): bool => $sample[$column] === $found[$column])) {
            return true;
        }
        $key = static fn(mixed $code): string => mb_strtolower(trim((string) $code));
        return array_any($columns, static fn(array $codes, string $column): bool => $key($sample[$column]) !== ''
            && in_array($key($sample[$column]), array_map($key, $codes), true));
    }

    /** @return array<int, CustomTestAnalyzerSetup> */
    private function setups(): array
    {
        if ($this->setups !== null) {
            return $this->setups;
        }
        $this->setups = [];
        $methods = null;
        $tests = $this->db->rawQuery(
            "SELECT test_type_id, test_results_config FROM r_test_types
              WHERE test_status = 'active' AND test_results_config LIKE '%analyzer_names%'"
        ) ?: [];
        foreach ($tests as $test) {
            $config = json_decode((string) $test['test_results_config'], true);
            if (!is_array($config)) {
                continue;
            }
            $methods ??= array_column(
                $this->db->rawQuery('SELECT test_method_id, test_method_name FROM r_generic_test_methods') ?: [],
                'test_method_name',
                'test_method_id'
            );
            $units = array_column($this->db->rawQuery(
                'SELECT u.unit_id, u.unit_name FROM r_generic_test_result_units u
                   JOIN generic_test_result_units_map m ON m.unit_id = u.unit_id
                  WHERE m.test_type_id = ?',
                [$test['test_type_id']]
            ) ?: [], 'unit_name', 'unit_id');
            $setup = new CustomTestAnalyzerSetup($config, $methods, $units);
            if ($setup->listsAnyName()) {
                $this->setups[(int) $test['test_type_id']] = $setup;
            }
        }
        return $this->setups;
    }
}
