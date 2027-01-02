<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\PatientsService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The patient's request history on the VL and CD4 request forms
 * (PatientsService::getLastRequestForPatientID()): how often the patient was
 * requested and tested, and their last request. Only that patient's requests
 * count, from every clinic and lab as on the patient search. Also the patient
 * register (savePatient()), which keeps who registered a patient and when.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PatientLastRequestTest extends TestCase
{
    private const DATABASE = 'intelis_patient_last_request_test';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details', 'r_sample_status',
            'batch_details', 'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons',
            'r_vl_art_regimen', 'r_funding_sources', 'r_implementation_partners', 'form_vl', 'patients',
        ]);
        $db->insert('r_sample_status', ['status_id' => 7, 'status_name' => 'Accepted']);
        // id => [patient ID, facility, lab, requested, tested]
        $requests = [
            1 => ['ART_1', 1, 11, '2026-10-01', '2026-10-05'],
            2 => ['ART_1', 1, 11, '2026-11-01', null],
            3 => ['ARTX1', 1, 11, '2026-11-20', '2026-11-21'],
            4 => ['ART_1', 1, 12, '2026-11-25', '2026-11-26'],
            5 => ['ART_1', 2, 11, '2026-11-26', '2026-11-27'],
        ];
        foreach ($requests as $id => [$patient, $facility, $lab, $requested, $tested]) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'vlsm_instance_id' => 'test', 'sample_code' => "VL$id",
                'patient_art_no' => $patient, 'facility_id' => $facility, 'lab_id' => $lab, 'result_status' => 7,
                'request_created_datetime' => "$requested 09:00:00", 'sample_collection_date' => "$requested 08:00:00",
                'sample_tested_datetime' => $tested === null ? null : "$tested 10:00:00",
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, mixed>|null */
    private static function history(string $patientId): ?array
    {
        return ContainerRegistry::get(PatientsService::class)->getLastRequestForPatientID('vl', $patientId);
    }

    public function testOnALabInstallEveryRequestForThePatientCounts(): void
    {
        LegacyAppHarness::withSession();

        $history = self::history('ART_1');

        self::assertSame(4, (int) $history['no_of_req_time'], 'ARTX1 is another patient');
        self::assertSame(3, (int) $history['no_of_tested_time']);
        self::assertSame('26-Nov-2026', $history['request_created_datetime']);
    }

    public function testACloudLisOperatorSeesThePatientsRequestsAtEveryClinicAndLab(): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        LegacyAppHarness::withSession([
            'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => 11, 'facilityMap' => '1',
            'instance' => ['type' => 'remoteuser'],
        ]);

        $history = self::history('ART_1');

        self::assertSame(4, (int) $history['no_of_req_time'], "lab 12's and facility 2's requests count too");
        self::assertSame(3, (int) $history['no_of_tested_time']);
        self::assertSame('26-Nov-2026', $history['request_created_datetime']);

        LegacyAppHarness::withSession([
            'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => null, 'instance' => ['type' => 'remoteuser'],
        ]);
        self::assertNull(self::history('ART_1'), 'a lab user with no lab assigned');
    }

    public function testAPatientWithNoRequestsHasNoHistory(): void
    {
        LegacyAppHarness::withSession();

        self::assertNull(self::history('ART_9'));
    }

    public function testSavingAPatientAgainKeepsWhoRegisteredThemAndWhen(): void
    {
        $service = ContainerRegistry::get(PatientsService::class);
        $patient = ['patient_art_no' => 'ART_1', 'patient_gender' => 'female', 'dob' => '1990-01-01'];
        $code = $service->savePatient($patient + ['request_created_by' => 'first-user'], 'form_vl');
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE patients SET patient_registered_on = '2026-01-01 08:00:00'");

        $again = $service->savePatient($patient + ['request_created_by' => 'second-user'], 'form_vl');

        self::assertSame($code, $again, 'the same patient is found again');
        $row = $db->rawQueryOne('SELECT * FROM patients');
        self::assertSame('2026-01-01 08:00:00', $row['patient_registered_on']);
        self::assertSame('first-user', $row['patient_registered_by']);
        self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM patients')['n']);
    }
}
