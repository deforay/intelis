<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;

/**
 * The EID, COVID-19, Hepatitis and CD4 request edit and result pages, driven as a
 * browser posts them.
 *
 * Undoing a rejection with no result left the sample Rejected on the request edit and
 * moved it to Awaiting Approval on the result page, with nothing to approve. Clearing
 * a result on the result page left it Awaiting Approval with the old approval standing.
 * The Hepatitis and CD4 result pages saved a rejection as Awaiting Approval.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ResultStatusOnClearTest extends TestCase
{
    private const DATABASE = 'intelis_result_status_on_clear';

    /** When every seeded sample was last changed: a save moves it. */
    private const SEEDED_AT = '2026-01-01 00:00:00';

    private const MODULES = [
        'eid' => [
            'table' => 'form_eid',
            'key' => 'eid_id',
            'idField' => 'eidSampleId',
            'edit' => '/eid/requests/eid-edit-request-helper.php',
            'result' => '/eid/results/eid-update-result-helper.php',
            'resultColumn' => 'result',
            'resultField' => 'result',
            'value' => 'negative',
        ],
        'covid19' => [
            'table' => 'form_covid19',
            'key' => 'covid19_id',
            'idField' => 'covid19SampleId',
            'edit' => '/covid-19/requests/covid-19-edit-request-helper.php',
            'result' => '/covid-19/results/covid-19-update-result-helper.php',
            'resultColumn' => 'result',
            'resultField' => 'result',
            'value' => 'negative',
        ],
        'hepatitis' => [
            'table' => 'form_hepatitis',
            'key' => 'hepatitis_id',
            'idField' => 'hepatitisSampleId',
            'edit' => '/hepatitis/requests/hepatitis-edit-request-helper.php',
            'result' => '/hepatitis/results/hepatitis-update-result-helper.php',
            'resultColumn' => 'hcv_vl_count',
            'resultField' => 'hcvCount',
            'value' => '1500',
        ],
        'cd4' => [
            'table' => 'form_cd4',
            'key' => 'cd4_id',
            'idField' => 'cd4SampleId',
            'edit' => '/cd4/requests/cd4-edit-request-helper.php',
            'result' => '/cd4/results/cd4-update-result-helper.php',
            'resultColumn' => 'cd4_result',
            'resultField' => 'cd4Result',
            'value' => '350',
        ],
    ];

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    private static function database(): string
    {
        return TestRun::database(self::DATABASE);
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(self::database(), [
            'r_sample_status', 'form_eid', 'form_covid19', 'covid19_tests', 'covid19_patient_symptoms',
            'covid19_reasons_for_testing', 'covid19_patient_comorbidities', 'facility_details',
            'geographical_divisions', 'r_eid_sample_rejection_reasons', 'r_covid19_sample_rejection_reasons',
            'r_vl_art_regimen', 'form_hepatitis', 'hepatitis_patient_comorbidities', 'hepatitis_risk_factors',
            'r_hepatitis_sample_rejection_reasons', 'form_cd4', 'r_cd4_sample_rejection_reasons', 'r_cd4_test_reasons',
            'lab_storage', 'activity_log', 'audit_log', 'system_config', 'global_config',
            's_vlsm_instance', 'log_result_updates', 'test_result_attempts',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (4, 'Rejected'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting Approval'),
                (9, 'Received at clinic')"
        );
        LegacyAppHarness::withSession();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * Runs a helper that is expected to save. These pages leave by header() when they
     * save, and by a thrown redirect only when they refuse, so a redirect fails the test.
     */
    private function drive(string $path, array $post): void
    {
        // The Hepatitis result page error_log()s on every save; on stderr that fails an
        // isolated test however the save went
        ini_set('error_log', '/dev/null');
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    self::fail("The save was refused: redirected to {$cause->getUrl()}, "
                        . 'alert: ' . ($_SESSION['alertMsg'] ?? 'none'));
                }
            }
            throw $e;
        }
    }

    /**
     * The page wrote the row. Without this, a save that failed or was refused leaves
     * the seeded row as it was, and every "kept as it was" assert passes.
     *
     * @param array<string, mixed> $row
     */
    private static function assertWritten(array $row): void
    {
        self::assertNotSame(self::SEEDED_AT, $row['last_modified_datetime'], 'the page did not save the sample');
    }

    /** @param array<string, mixed> $row */
    private function seed(string $module, array $row): int
    {
        $table = self::MODULES[$module]['table'];
        LegacyAppHarness::db()->insert($table, $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-1',
            'sample_code_key' => 1,
            'sample_collection_date' => '2026-09-25 09:00:00',
            'sample_received_at_lab_datetime' => '2026-09-26 10:00:00',
            'facility_id' => 1,
            'lab_id' => 1,
            'data_sync' => 1,
            'last_modified_datetime' => self::SEEDED_AT,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function rejectedSample(string $module): int
    {
        return $this->seed($module, [
            'result_status' => REJECTED,
            'is_sample_rejected' => 'yes',
            'reason_for_sample_rejection' => 1,
            'rejection_on' => '2026-09-27',
            'result_approved_by' => 'approver',
            'result_approved_datetime' => '2026-09-27 12:00:00',
        ]);
    }

    private function resultedSample(string $module, int $status): int
    {
        return $this->seed($module, [
            'result_status' => $status,
            'is_sample_rejected' => 'no',
            self::MODULES[$module]['resultColumn'] => self::MODULES[$module]['value'],
            'result_reviewed_by' => 'reviewer',
            'result_reviewed_datetime' => '2026-09-27 11:00:00',
            'result_approved_by' => 'approver',
            'result_approved_datetime' => '2026-09-27 12:00:00',
        ]);
    }

    /** @return array<string, mixed> */
    private function saved(string $module, int $id): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            self::database(),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $table = self::MODULES[$module]['table'];
        $key = self::MODULES[$module]['key'];
        $resultColumn = self::MODULES[$module]['resultColumn'];
        $statement = $mysqli->prepare(
            "SELECT $resultColumn AS result, result_status, is_sample_rejected, result_reviewed_by,
                    result_approved_by, result_approved_datetime, reason_for_sample_rejection, rejection_on,
                    last_modified_datetime, data_sync
               FROM $table WHERE $key = ?"
        );
        $statement->bind_param('i', $id);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $mysqli->close();
        return $row;
    }

    /** What both the request edit and the result page post for these modules. */
    private static function post(string $module, int $id, string $page, array $post): array
    {
        $common = [
            self::MODULES[$module]['idField'] => (string) $id,
            'sampleCode' => 'S-1',
            'facilityId' => '1',
            'labId' => '1',
            'childId' => 'C-1',
            'patientId' => 'P-1',
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
            'oldStatus' => '',
            'status' => '',
            'testName' => [],
            'motherTreatment' => [],
            'province' => '',
            'facilityCode' => '',
            'reasonForCD4Testing' => '',
            'emailHf' => '',
        ];
        if ($page === 'edit') {
            $common['oldStatus'] = (string) LegacyAppHarness::db()->rawQueryOne(
                'SELECT result_status FROM ' . self::MODULES[$module]['table'] . ' WHERE '
                    . self::MODULES[$module]['key'] . ' = ?',
                [$id]
            )['result_status'];
        }
        return $post + $common;
    }

    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        return [
            'EID request edit' => ['eid', 'edit'],
            'EID result page' => ['eid', 'result'],
            'COVID-19 request edit' => ['covid19', 'edit'],
            'COVID-19 result page' => ['covid19', 'result'],
            'Hepatitis request edit' => ['hepatitis', 'edit'],
            'Hepatitis result page' => ['hepatitis', 'result'],
            'CD4 request edit' => ['cd4', 'edit'],
            'CD4 result page' => ['cd4', 'result'],
        ];
    }

    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function testUndoingARejectionWithNoResultIsWaitingAtTheLab(string $module, string $page): void
    {
        $id = $this->rejectedSample($module);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            self::MODULES[$module]['resultField'] => '',
            'approvedBy' => 'approver',
            // The hidden reason select still holds the old reason
            'sampleRejectionReason' => '1',
            'rejectionReason' => '1',
            'rejectionDate' => '2026-09-27',
        ]));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame('no', $row['is_sample_rejected']);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status']);
        self::assertNull($row['result_approved_by']);
        self::assertNull($row['reason_for_sample_rejection']);
        self::assertNull($row['rejection_on']);
    }

    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function testClearingAResultIsWaitingAndDropsTheApproval(string $module, string $page): void
    {
        $id = $this->resultedSample($module, PENDING_APPROVAL);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            self::MODULES[$module]['resultField'] => '',
            'reviewedBy' => 'reviewer',
            'approvedBy' => 'approver',
        ]));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame('', (string) $row['result']);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status']);
        self::assertNull($row['result_reviewed_by']);
        self::assertNull($row['result_approved_by']);
    }

    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function testAResultEnteredAwaitsApproval(string $module, string $page): void
    {
        $id = $this->rejectedSample($module);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            self::MODULES[$module]['resultField'] => self::MODULES[$module]['value'],
            // An EID result is refused without its platform; the other modules ignore the field
            'eidPlatform' => 'Abbott##20',
        ]));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame(self::MODULES[$module]['value'], (string) $row['result']);
        self::assertSame(PENDING_APPROVAL, (int) $row['result_status']);
        self::assertSame(0, (int) $row['data_sync'], 'the sample was synced before, so the new result must sync again');
        if ($page === 'edit') {
            // The approval was of the rejection, not of this result
            self::assertNull($row['result_approved_by']);
        }
    }

    /** @return array<string, array{string}> */
    public static function editPages(): array
    {
        return ['EID' => ['eid'], 'COVID-19' => ['covid19'], 'Hepatitis' => ['hepatitis'], 'CD4' => ['cd4']];
    }

    #[DataProvider('editPages')]
    #[RunInSeparateProcess]
    public function testAnEditWithoutTheResultKeepsAnAcceptedResult(string $module): void
    {
        $id = $this->resultedSample($module, ACCEPTED);

        // The result box is not sent; the request edit is not where a result is removed
        $this->drive(self::MODULES[$module]['edit'], self::post($module, $id, 'edit', ['isSampleRejected' => 'no']));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame(self::MODULES[$module]['value'], (string) $row['result']);
        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame('approver', $row['result_approved_by']);
    }

    #[DataProvider('editPages')]
    #[RunInSeparateProcess]
    public function testAnEditWithoutTheRejectionQuestionLeavesARejectionStanding(string $module): void
    {
        $id = $this->rejectedSample($module);

        // A collection site's edit form shows no rejection question, so none is posted
        $this->drive(self::MODULES[$module]['edit'], self::post($module, $id, 'edit', []));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame('yes', $row['is_sample_rejected']);
        self::assertSame(1, (int) $row['reason_for_sample_rejection']);
        self::assertSame('2026-09-27', substr((string) $row['rejection_on'], 0, 10));
        self::assertSame(REJECTED, (int) $row['result_status']);
        self::assertSame('approver', $row['result_approved_by']);
    }

    /** @return array<string, array{string}> */
    public static function resultPages(): array
    {
        return ['EID' => ['eid'], 'COVID-19' => ['covid19'], 'Hepatitis' => ['hepatitis'], 'CD4' => ['cd4']];
    }

    #[DataProvider('resultPages')]
    #[RunInSeparateProcess]
    public function testTheResultPageSavedWithNoResultLeavesAWaitingSampleWaiting(string $module): void
    {
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB]);

        $this->drive(self::MODULES[$module]['result'], self::post($module, $id, 'result', [
            'isSampleRejected' => 'no',
            self::MODULES[$module]['resultField'] => '',
        ]));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame(RECEIVED_AT_TESTING_LAB, (int) $row['result_status']);
    }

    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function testARejectionStaysRejected(string $module, string $page): void
    {
        $id = $this->resultedSample($module, ACCEPTED);

        // The result box still holds the result when the sample is rejected
        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'yes',
            'sampleRejectionReason' => '1',
            'rejectionReason' => '1',
            'rejectionDate' => '2026-09-27',
            self::MODULES[$module]['resultField'] => self::MODULES[$module]['value'],
        ]));

        $row = $this->saved($module, $id);
        self::assertWritten($row);
        self::assertSame(REJECTED, (int) $row['result_status']);
        self::assertSame('yes', $row['is_sample_rejected']);
        self::assertNull($row['result']);
        self::assertSame(1, (int) $row['reason_for_sample_rejection']);
    }

    /** @return array<string, array{bool}> */
    public static function hepatitisSampleIds(): array
    {
        return [
            'the id as the form posts it' => [false],
            'the id as true' => [true],
        ];
    }

    /**
     * The Hepatitis request edit deletes the sample's comorbidity and risk factor
     * rows, then writes the ones posted. The delete is scoped to the saved sample:
     * another sample's rows stay.
     *
     * A form posts the id as a string. The id posted as true is the case where()
     * got wrong: it dropped a condition whose value is true, so the delete emptied
     * both tables. The saved sample is id 1, the id true stands for.
     */
    #[DataProvider('hepatitisSampleIds')]
    #[RunInSeparateProcess]
    public function testAHepatitisRequestEditReplacesOnlyItsOwnComorbiditiesAndRiskFactors(bool $idAsTrue): void
    {
        $db = LegacyAppHarness::db();
        $saved = $this->resultedSample('hepatitis', ACCEPTED);
        self::assertSame(1, $saved, 'the saved sample is the first one seeded');
        $other = $this->seed('hepatitis', ['sample_code' => 'S-2', 'sample_code_key' => 2]);
        foreach ([$saved, $other] as $id) {
            $db->insert('hepatitis_patient_comorbidities', [
                'hepatitis_id' => $id, 'comorbidity_id' => 1, 'comorbidity_detected' => 'yes',
            ]);
            $db->insert('hepatitis_risk_factors', [
                'hepatitis_id' => $id, 'riskfactors_id' => 1, 'riskfactors_detected' => 'yes',
            ]);
        }

        $this->drive(self::MODULES['hepatitis']['edit'], self::post('hepatitis', $saved, 'edit', [
            'isSampleRejected' => 'no',
            self::MODULES['hepatitis']['resultField'] => self::MODULES['hepatitis']['value'],
            'comorbidity' => ['2' => 'no'],
            'riskFactors' => ['2' => 'no'],
        ] + ($idAsTrue ? [self::MODULES['hepatitis']['idField'] => true] : [])));

        self::assertWritten($this->saved('hepatitis', $saved));
        // What the table holds for a sample: [[id, detected], ...]
        $rows = static fn(string $table, string $prefix, int $id): array => $db->rawQuery(
            "SELECT {$prefix}_id AS id, {$prefix}_detected AS detected
               FROM $table WHERE hepatitis_id = ? ORDER BY {$prefix}_id",
            [$id]
        );
        $comorbidities = 'hepatitis_patient_comorbidities';
        $riskFactors = 'hepatitis_risk_factors';
        self::assertSame([['id' => 2, 'detected' => 'no']], $rows($comorbidities, 'comorbidity', $saved));
        self::assertSame([['id' => 2, 'detected' => 'no']], $rows($riskFactors, 'riskfactors', $saved));
        self::assertSame(
            [['id' => 1, 'detected' => 'yes']],
            $rows($comorbidities, 'comorbidity', $other),
            "the other sample's comorbidities stay"
        );
        self::assertSame(
            [['id' => 1, 'detected' => 'yes']],
            $rows($riskFactors, 'riskfactors', $other),
            "the other sample's risk factors stay"
        );
    }

    /**
     * The COVID-19 request edit deletes the sample's symptom, reason and comorbidity
     * rows, then writes the ones posted. Each delete is scoped to the saved sample:
     * another sample's rows stay.
     *
     * The id posted as true is the case where() got wrong: it dropped the condition,
     * so each delete emptied its table. The saved sample is id 1, the id true stands for.
     */
    #[DataProvider('hepatitisSampleIds')]
    #[RunInSeparateProcess]
    public function testACovid19RequestEditReplacesOnlyItsOwnSymptomsReasonsAndComorbidities(bool $idAsTrue): void
    {
        $db = LegacyAppHarness::db();
        $saved = $this->resultedSample('covid19', ACCEPTED);
        self::assertSame(1, $saved, 'the saved sample is the first one seeded');
        $other = $this->seed('covid19', ['sample_code' => 'S-2', 'sample_code_key' => 2]);
        foreach ([$saved, $other] as $id) {
            $db->insert('covid19_patient_symptoms', [
                'covid19_id' => $id, 'symptom_id' => 1, 'symptom_detected' => 'yes',
            ]);
            $db->insert('covid19_reasons_for_testing', [
                'covid19_id' => $id, 'reasons_id' => 1, 'reasons_detected' => 'yes',
            ]);
            $db->insert('covid19_patient_comorbidities', [
                'covid19_id' => $id, 'comorbidity_id' => 1, 'comorbidity_detected' => 'yes',
            ]);
        }

        $this->drive(self::MODULES['covid19']['edit'], self::post('covid19', $saved, 'edit', [
            'isSampleRejected' => 'no',
            'result' => 'negative',
            'symptomId' => ['2'],
            'symptomDetected' => ['no'],
            'reasonForCovid19Test' => '2',
            'comorbidityId' => ['2'],
            'comorbidityDetected' => ['no'],
        ] + ($idAsTrue ? ['covid19SampleId' => true] : [])));

        self::assertWritten($this->saved('covid19', $saved));
        // What the table holds for a sample: [[id, detected], ...]
        $rows = static fn(string $table, string $prefix, int $id): array => $db->rawQuery(
            "SELECT {$prefix}_id AS id, {$prefix}_detected AS detected
               FROM $table WHERE covid19_id = ? ORDER BY {$prefix}_id",
            [$id]
        );
        $tables = [
            'covid19_patient_symptoms' => 'symptom',
            'covid19_reasons_for_testing' => 'reasons',
            'covid19_patient_comorbidities' => 'comorbidity',
        ];
        foreach ($tables as $table => $prefix) {
            $posted = $table === 'covid19_reasons_for_testing' ? 'yes' : 'no';
            self::assertSame([['id' => 2, 'detected' => $posted]], $rows($table, $prefix, $saved), $table);
            self::assertSame(
                [['id' => 1, 'detected' => 'yes']],
                $rows($table, $prefix, $other),
                "the other sample's $table rows stay"
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function covid19Pages(): array
    {
        return ['COVID-19 request edit' => ['edit'], 'COVID-19 result page' => ['result']];
    }

    /**
     * A rejected COVID-19 sample has no tests: the page deletes the saved sample's
     * test rows. Another sample's tests stay.
     */
    #[DataProvider('covid19Pages')]
    #[RunInSeparateProcess]
    public function testRejectingACovid19SampleRemovesOnlyItsOwnTests(string $page): void
    {
        $db = LegacyAppHarness::db();
        $saved = $this->resultedSample('covid19', ACCEPTED);
        $other = $this->seed('covid19', ['sample_code' => 'S-2', 'sample_code_key' => 2]);
        foreach ([$saved, $other] as $id) {
            $db->insert('covid19_tests', [
                'covid19_id' => $id, 'test_name' => 'PCR', 'result' => 'negative',
                'sample_tested_datetime' => '2026-09-27 10:00:00',
            ]);
        }

        $this->drive(self::MODULES['covid19'][$page], self::post('covid19', $saved, $page, [
            'isSampleRejected' => 'yes',
            'sampleRejectionReason' => '1',
            'rejectionReason' => '1',
            'rejectionDate' => '2026-09-27',
        ]));

        self::assertWritten($this->saved('covid19', $saved));
        $tests = static fn(int $id): int => (int) $db->rawQueryOne(
            'SELECT COUNT(*) AS n FROM covid19_tests WHERE covid19_id = ?',
            [$id]
        )['n'];
        self::assertSame(0, $tests($saved), "the rejected sample's tests are gone");
        self::assertSame(1, $tests($other), "the other sample's tests stay");
    }

    /**
     * A save reads the saved sample's stored row, and writes that row only. Another
     * sample, seeded first with another result, is neither what the page compares
     * the post with nor a row it changes: the same result posted again is not a
     * modified result, and the other sample stays as it was.
     */
    #[DataProvider('covid19Pages')]
    #[RunInSeparateProcess]
    public function testACovid19SaveReadsAndWritesOnlyItsOwnSample(string $page): void
    {
        $db = LegacyAppHarness::db();
        $other = $this->seed('covid19', [
            'sample_code' => 'S-2', 'sample_code_key' => 2, 'result' => 'positive', 'result_status' => ACCEPTED,
        ]);
        $saved = $this->resultedSample('covid19', ACCEPTED);

        $this->drive(self::MODULES['covid19'][$page], self::post('covid19', $saved, $page, [
            'isSampleRejected' => 'no',
            'result' => 'negative',
        ]));

        self::assertWritten($this->saved('covid19', $saved));
        $modified = $db->rawQueryOne('SELECT result_modified FROM form_covid19 WHERE covid19_id = ?', [$saved]);
        self::assertSame('no', $modified['result_modified'], 'the saved result is what the post is compared with');
        $untouched = $this->saved('covid19', $other);
        self::assertSame('positive', $untouched['result'], "the other sample's result stays");
        self::assertSame(self::SEEDED_AT, $untouched['last_modified_datetime'], 'the other sample is not written');
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function pagesWithATestingPoint(): array
    {
        return [
            'EID request edit' => ['eid', 'edit', 'lab_testing_point', 'labTestingPoint'],
            'COVID-19 request edit' => ['covid19', 'edit', 'testing_point', 'testingPoint'],
            'COVID-19 result page' => ['covid19', 'result', 'testing_point', 'testingPoint'],
        ];
    }

    /** On EID, the one form that lists the lab's points. Other forms use a fixed list. */
    private static function useTheFormThatListsLabPoints(string $module): void
    {
        if ($module === 'eid') {
            $form = ['name' => 'vl_form', 'value' => (string) \COUNTRY\SIERRA_LEONE];
            LegacyAppHarness::db()->insert('global_config', $form);
        }
    }

    /** @return array{point: ?string, lab_id: ?int, last_modified_datetime: string} */
    private function savedPoint(string $module, int $id, string $column): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            self::database(),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $table = self::MODULES[$module]['table'];
        $key = self::MODULES[$module]['key'];
        $statement = $mysqli->prepare(
            "SELECT $column AS point, lab_id, last_modified_datetime FROM $table WHERE $key = ?"
        );
        $statement->bind_param('i', $id);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $mysqli->close();
        return $row;
    }

    /**
     * A form without the lab section (a collection site's edit form, or a user without the
     * result privilege) posts no testing point. Its save must keep the saved point.
     */
    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testASaveWithoutTheTestingPointKeepsIt(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        // The sample stays with its lab, lab 1
        $post = self::post($module, $id, $page, ['isSampleRejected' => 'no']);
        self::assertSame('1', $post['labId']);
        self::assertArrayNotHasKey($field, $post);
        $this->drive(self::MODULES[$module][$page], $post);

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('Ward A', $row['point']);
    }

    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testATestingPointSentEmptyIsCleared(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            $field => '',
        ]));

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('', (string) $row['point']);
    }

    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testATestingPointSentIsSaved(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            $field => 'Ward B',
        ]));

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('Ward B', $row['point']);
    }

    /**
     * Another lab with no testing points shows an empty drop-down, and an empty
     * drop-down posts no field. The old lab's point must not stay with the new lab.
     */
    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testMovingToAnotherLabWithoutTheTestingPointClearsIt(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        $post = self::post($module, $id, $page, ['isSampleRejected' => 'no', 'labId' => '2']);
        self::assertArrayNotHasKey($field, $post);
        $this->drive(self::MODULES[$module][$page], $post);

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame(2, (int) $row['lab_id']);
        self::assertNull($row['point']);
    }

    /**
     * A user who may not enter results, and does not work at a collection site, gets
     * neither the lab nor the testing point on the request edit form. Sending no lab
     * is not a move to another lab, so the save keeps the point.
     */
    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testASaveWithoutTheLabKeepsTheTestingPoint(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A', 'lab_id' => 3]);

        $post = self::post($module, $id, $page, ['isSampleRejected' => 'no']);
        unset($post['labId']);
        self::assertArrayNotHasKey($field, $post);
        $this->drive(self::MODULES[$module][$page], $post);

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('Ward A', $row['point']);
    }

    /** A lab may name a testing point "0", which PHP's empty() calls empty */
    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testATestingPointNamedZeroIsSaved(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            $field => '0',
        ]));

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('0', $row['point']);
    }

    /** @return array<string, array{string, string, string, string, string}> */
    public static function pointsForALabNotSaved(): array
    {
        $cases = [];
        foreach (self::pagesWithATestingPoint() as $name => $page) {
            $cases["$name, no point chosen"] = [...$page, ''];
            $cases["$name, the other lab's point"] = [...$page, 'Ward B'];
        }
        return $cases;
    }

    /**
     * A sample on a manifest keeps the manifest's lab when the form sends another.
     * The point the form sent is for the lab not saved, so the saved point stays.
     */
    #[DataProvider('pointsForALabNotSaved')]
    #[RunInSeparateProcess]
    public function testAPointForALabTheSaveDoesNotKeepIsNotSaved(
        string $module,
        string $page,
        string $column,
        string $field,
        string $sent
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, [
            'result_status' => RECEIVED_AT_TESTING_LAB,
            $column => 'Ward A',
            'sample_package_id' => 1,
            'sample_package_code' => 'M-1',
        ]);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            'labId' => '2',
            $field => $sent,
        ]));

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame(1, (int) $row['lab_id'], 'the manifest keeps the lab');
        self::assertSame('Ward A', $row['point']);
    }

    /**
     * Another EID form names the field "Point of Entry" and offers a fixed list
     * that does not follow the lab. A change to it is saved, though the manifest
     * keeps the lab.
     */
    #[RunInSeparateProcess]
    public function testAnEidPointOfEntryIsSavedWhenTheManifestKeepsTheLab(): void
    {
        LegacyAppHarness::db()->insert('global_config', ['name' => 'vl_form', 'value' => (string) \COUNTRY\CAMEROON]);
        $id = $this->seed('eid', [
            'result_status' => RECEIVED_AT_TESTING_LAB,
            'lab_testing_point' => 'PMTCT(PT)',
            'sample_package_id' => 1,
            'sample_package_code' => 'M-1',
        ]);

        $this->drive(self::MODULES['eid']['edit'], self::post('eid', $id, 'edit', [
            'isSampleRejected' => 'no',
            'labId' => '2',
            'labTestingPoint' => 'CPN',
        ]));

        $row = $this->savedPoint('eid', $id, 'lab_testing_point');
        self::assertWritten($row);
        self::assertSame(1, (int) $row['lab_id'], 'the manifest keeps the lab');
        self::assertSame('CPN', $row['point']);
    }

    /** @return array<string, string|null> */
    private function savedColumns(string $module, int $id, array $columns): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            self::database(),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $table = self::MODULES[$module]['table'];
        $key = self::MODULES[$module]['key'];
        $statement = $mysqli->prepare('SELECT ' . implode(', ', $columns) . " FROM $table WHERE $key = ?");
        $statement->bind_param('i', $id);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $mysqli->close();
        return $row;
    }

    /** @return array<string, array{string, string}> */
    public static function pagesThatSaveTheLab(): array
    {
        return array_map(static fn(array $page): array => [$page[0], $page[1]], self::pagesWithATestingPoint());
    }

    /**
     * A user who may not enter results, and does not work at a collection site, gets
     * no lab field on the request edit form. The save keeps the sample's lab, and the
     * lab manager recorded for it, though the lab's contact has changed since.
     */
    #[DataProvider('pagesThatSaveTheLab')]
    #[RunInSeparateProcess]
    public function testASaveWithoutTheLabKeepsTheLab(string $module, string $page): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 3,
            'facility_name' => 'Lab 3',
            'contact_person' => 'Bob',
        ]);
        $recorded = $module === 'covid19' ? ['lab_manager' => 'Alice'] : [];
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, 'lab_id' => 3] + $recorded);

        $post = self::post($module, $id, $page, ['isSampleRejected' => 'no']);
        unset($post['labId']);
        $this->drive(self::MODULES[$module][$page], $post);

        $columns = ['lab_id', 'last_modified_datetime', ...array_keys($recorded)];
        $row = $this->savedColumns($module, $id, $columns);
        self::assertWritten($row);
        self::assertSame(3, (int) $row['lab_id']);
        if ($recorded !== []) {
            self::assertSame('Alice', $row['lab_manager']);
        }
    }

    /** A lab field sent empty still clears the lab, as the user chose */
    #[DataProvider('pagesThatSaveTheLab')]
    #[RunInSeparateProcess]
    public function testALabSentEmptyIsCleared(string $module, string $page): void
    {
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, 'lab_id' => 3]);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            'labId' => '',
        ]));

        $row = $this->savedColumns($module, $id, ['lab_id', 'last_modified_datetime']);
        self::assertWritten($row);
        self::assertNull($row['lab_id']);
    }

    /**
     * On a LIS, a sample with no lab gets this instance's lab, as the lab rules give
     * it, also when the form sends no lab field.
     */
    #[DataProvider('pagesThatSaveTheLab')]
    #[RunInSeparateProcess]
    public function testOnALisASaveWithoutTheLabGivesTheSampleTheLisLab(string $module, string $page): void
    {
        LegacyAppHarness::withSession(['instance' => ['type' => 'vluser'], 'labId' => 4]);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, 'lab_id' => null]);

        $post = self::post($module, $id, $page, ['isSampleRejected' => 'no']);
        unset($post['labId']);
        $this->drive(self::MODULES[$module][$page], $post);

        $row = $this->savedColumns($module, $id, ['lab_id', 'last_modified_datetime']);
        self::assertWritten($row);
        self::assertSame(4, (int) $row['lab_id']);
    }

    /**
     * Every save stores the point through the input purifier, as the request forms
     * do, so every page reads it back the same way. The result page stored it as
     * sent, so the column held "A & B" from one page and "A &amp; B" from another.
     */
    #[DataProvider('pagesWithATestingPoint')]
    #[RunInSeparateProcess]
    public function testEverySaveStoresThePointTheSameWay(
        string $module,
        string $page,
        string $column,
        string $field
    ): void {
        self::useTheFormThatListsLabPoints($module);
        $id = $this->seed($module, ['result_status' => RECEIVED_AT_TESTING_LAB, $column => 'Ward A']);

        $this->drive(self::MODULES[$module][$page], self::post($module, $id, $page, [
            'isSampleRejected' => 'no',
            $field => 'A & B',
        ]));

        $row = $this->savedPoint($module, $id, $column);
        self::assertWritten($row);
        self::assertSame('A &amp; B', $row['point']);
    }

    /** @return array<string, array{string}> */
    public static function covid19PagesWithTests(): array
    {
        return ['COVID-19 request edit' => ['edit'], 'COVID-19 result page' => ['result']];
    }

    /**
     * A test row is done at the sample's lab. A form without the lab field leaves
     * the sample's lab as it is, and its test rows get that lab.
     */
    #[DataProvider('covid19PagesWithTests')]
    #[RunInSeparateProcess]
    public function testATestRowSavedWithoutTheLabGetsTheSamplesLab(string $page): void
    {
        $id = $this->seed('covid19', ['result_status' => RECEIVED_AT_TESTING_LAB, 'lab_id' => 3]);

        $post = self::post('covid19', $id, $page, [
            'isSampleRejected' => 'no',
            'testName' => ['RT-PCR'],
            'testDate' => ['2026-09-27 10:00'],
            'testResult' => ['negative'],
            // The form always sends the platform drop-down, chosen or not
            'testingPlatform' => [''],
        ]);
        unset($post['labId']);
        $this->drive(self::MODULES['covid19'][$page], $post);

        $tests = LegacyAppHarness::db()->rawQuery('SELECT facility_id FROM covid19_tests WHERE covid19_id = ?', [$id]);
        self::assertCount(1, $tests);
        self::assertSame(3, (int) $tests[0]['facility_id']);
    }
}
