<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\SampleLabScopeTestCase;

/**
 * A clinic user edits a request without seeing the form's lab section. The
 * save cleared what the lab had entered there, and marked the result as modified.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ClinicEditKeepsLabEntriesTest extends SampleLabScopeTestCase
{
    private const AWAITING_APPROVAL = 8;

    protected static function databaseName(): string
    {
        return 'intelis_clinic_edit_test';
    }

    /** @return iterable<string, array{string, string, string, array<string, mixed>, string}> what the lab, or the API, entered */
    public static function labEntries(): iterable
    {
        $received = ['sample_received_at_lab_datetime' => '2026-09-26 08:00:00'];
        $entries = [
            'vl' => ['result' => '1250', 'vl_test_platform' => 'Abbott', 'instrument_id' => 'I-1',
                'vl_focal_person' => 'Focal', 'external_sample_code' => 'EMR-1'],
            'eid' => ['result' => 'positive', 'eid_test_platform' => 'Abbott', 'instrument_id' => 'I-1'],
            'covid19' => ['result' => 'positive', 'is_result_authorised' => 'yes', 'authorized_by' => 'u2',
                'authorized_on' => '2026-09-27',
                'lab_technician' => 'u2', 'external_sample_code' => 'EMR-1'],
            'tb' => ['result' => 'positive', 'lab_technician' => 'u2', 'source_of_request' => 'api'],
            'cd4' => ['cd4_result' => '350', 'cd4_result_percentage' => '21', 'crag_test_results' => 'negative',
                'cd4_test_platform' => 'Pima', 'instrument_id' => 'I-1', 'external_sample_code' => 'EMR-1'],
            'hepatitis' => ['result' => 'positive', 'is_result_authorised' => 'yes', 'hcv_vl_count' => '310',
                'hepatitis_test_platform' => 'Abbott',
                'authorized_by' => 'u2', 'lab_technician' => 'u2', 'external_sample_code' => 'EMR-1'],
            'generic-tests' => ['result' => 'positive', 'external_sample_code' => 'EMR-1'],
        ];
        foreach (FundingSourceKeptOnEditTest::editHandlers() as $name => $handler) {
            $entered = $entries[$name] + ($name === 'generic-tests' ? [] : $received);
            yield $name => [...$handler, $entered, 'no'];
            yield "$name, with a result changed before" => [...$handler, $entered, 'yes'];
        }
    }

    /** @param array<string, mixed> $entered */
    #[RunInSeparateProcess]
    #[DataProvider('labEntries')]
    public function testAClinicEditKeepsWhatTheLabEntered(
        string $testType,
        string $path,
        string $idKey,
        array $entered,
        string $wasModified
    ): void {
        $modified = $testType === 'generic-tests' ? [] : ['result_modified' => $wasModified];
        $id = self::seed($testType, self::LAB, $entered + $modified + [
            'result_status' => self::AWAITING_APPROVAL, 'last_modified_datetime' => '2026-01-01 00:00:00',
        ]);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';
        $form = self::addPost($testType, $idKey, $id);
        unset($form['isSampleRejected']);
        self::assertNull(self::drive($path, $form + [
            'facilityCode' => '', 'oldStatus' => (string) self::AWAITING_APPROVAL, 'status' => '',
            'specimenType' => '', 'patientFirstName' => 'Amina',
        ]));

        $saved = self::row($testType, $id);
        self::assertNotSame('2026-01-01 00:00:00', $saved['last_modified_datetime'], 'the edit is saved');
        $kept = $entered + $modified;
        self::assertEquals($kept, array_intersect_key($saved, $kept));
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, mixed>, list<string>}> */
    public static function switchedOff(): iterable
    {
        $authorized = ['authorized_by' => 'u2', 'authorized_on' => '2026-09-27'];
        yield 'COVID-19, no longer authorized' => [
            'covid19', ['isResultAuthorized' => 'no'], $authorized, array_keys($authorized),
        ];
        yield 'Hepatitis, no longer authorized' => [
            'hepatitis', ['isResultAuthorized' => 'no'], $authorized, array_keys($authorized),
        ];
        $result = ['cd4_result' => '350', 'cd4_result_percentage' => '21', 'crag_test_results' => 'negative'];
        yield 'CD4, rejected' => ['cd4', ['isSampleRejected' => 'yes'], $result, array_keys($result)];
        // The form hides these fields on a rejection, so the browser still posts their values.
        yield 'CD4, rejected with the hidden result posted' => ['cd4', [
            'isSampleRejected' => 'yes', 'cd4Result' => '350', 'cd4ResultPercentage' => '21',
            'crAgResults' => 'negative',
        ], $result, array_keys($result)];
    }

    /**
     * The form shows the fields, and an answer switched them off: the browser posts the answer only.
     *
     * @param array<string, string> $answer
     * @param array<string, mixed> $entered
     * @param list<string> $cleared
     */
    #[RunInSeparateProcess]
    #[DataProvider('switchedOff')]
    public function testAnEditClearsWhatAnAnswerSwitchedOff(
        string $testType,
        array $answer,
        array $entered,
        array $cleared
    ): void {
        [, $path, $idKey] = iterator_to_array(FundingSourceKeptOnEditTest::editHandlers())[$testType];
        $id = self::seed($testType, self::LAB, $entered + ['result_status' => self::AWAITING_APPROVAL]);
        self::signIn();
        self::assertNull(self::drive($path, $answer + self::addPost($testType, $idKey, $id) + [
            'facilityCode' => '', 'oldStatus' => (string) self::AWAITING_APPROVAL, 'status' => '',
            'specimenType' => '', 'patientFirstName' => 'Amina',
        ]));

        $saved = self::row($testType, $id);
        foreach ($cleared as $column) {
            self::assertNull($saved[$column], "$column is cleared");
        }
    }

    /** One country's VL form names its result field differently, and its rejection question can stay unanswered. */
    #[RunInSeparateProcess]
    public function testAChangedResultIsMarkedWhenTheRejectionIsNotAnswered(): void
    {
        [, $path, $idKey] = iterator_to_array(FundingSourceKeptOnEditTest::editHandlers())['vl'];
        $id = self::seed('vl', self::LAB, [
            'result' => '1250', 'result_modified' => 'no', 'result_status' => self::AWAITING_APPROVAL,
        ]);
        self::signIn();
        $form = self::addPost('vl', $idKey, $id);
        unset($form['isSampleRejected']);
        self::assertNull(self::drive($path, $form + [
            'facilityCode' => '', 'oldStatus' => (string) self::AWAITING_APPROVAL, 'status' => '',
            'specimenType' => '', 'patientFirstName' => 'Amina', 'finalViralLoadResult' => '900',
        ]));
        self::assertSame('yes', self::row('vl', $id)['result_modified']);
    }

    /** @return array<string, array{string}> */
    public static function requestDates(): array
    {
        return ['the edit' => ['/eid/requests/eid-edit-request-helper.php'],
            'the add' => ['/eid/requests/eid-add-request-helper.php']];
    }

    #[RunInSeparateProcess]
    #[DataProvider('requestDates')]
    public function testTheEidRequestDateIsSavedAsTyped(string $path): void
    {
        $id = self::seed('eid', self::LAB);
        self::signIn();
        self::reserve('eid', $id);
        self::drive($path, self::addPost('eid', 'eidSampleId', $id) + [
            'oldStatus' => '6', 'status' => '', 'testRequestDate' => '21-Sep-2026',
        ]);
        self::assertSame('2026-09-21', self::row('eid', $id)['test_request_date']);
    }
}
