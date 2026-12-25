<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A cloud-LIS operator saves a request edit, a result or a status change only
 * for a sample of their own lab. The edit and result pages refused another lab's sample when
 * opened, but their save handlers checked only the facility. An operator with
 * every facility, posting another lab's sample id, saved over that lab's sample.
 *
 * The refusal reaches the user as a 403, not as a failed save to try again.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 *
 * The tests are split over several classes so the CI shards can run them side by side.
 * Each class has its own database.
 */
abstract class SampleLabScopeTestCase extends TestCase
{
    protected const LAB = 5;

    protected const OTHER_LAB = 6;

    protected const CLINIC = 11;

    /** Test type => [table, primary key]. */
    protected const MODULES = [
        'vl' => ['form_vl', 'vl_sample_id'],
        'eid' => ['form_eid', 'eid_id'],
        'covid19' => ['form_covid19', 'covid19_id'],
        'tb' => ['form_tb', 'tb_id'],
        'cd4' => ['form_cd4', 'cd4_id'],
        'hepatitis' => ['form_hepatitis', 'hepatitis_id'],
        'generic-tests' => ['form_generic', 'sample_id'],
    ];

    protected static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(static::databaseName()), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'audit_log',
            'r_sample_status', 'facility_details', 'geographical_divisions', 'lab_storage',
            'log_result_updates', 'test_result_attempts', 'instruments',
            'form_vl', 'r_vl_test_reasons', 'r_vl_sample_rejection_reasons', 'r_vl_art_regimen',
            'form_eid', 'r_eid_sample_rejection_reasons',
            'form_tb', 'tb_tests',
            'form_covid19', 'covid19_tests', 'covid19_patient_symptoms', 'covid19_reasons_for_testing',
            'covid19_patient_comorbidities', 'form_cd4', 'form_hepatitis', 'hepatitis_patient_comorbidities',
            'hepatitis_risk_factors', 'form_generic', 'queue_sample_code_generation', 'batch_details',
            'roles', 'user_details', 'generic_test_results', 'specimen_manifests',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (1, 'On hold'), (2, 'Lost'), (4, 'Rejected'), (5, 'Failed'), (6, 'Received at lab'),
                (7, 'Accepted'), (8, 'Awaiting Approval'), (9, 'Received at clinic')"
        );
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** An operator of lab 5 with every facility: the facility check passes any sample. */
    protected static function signIn(int $roleId = 2): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => $roleId, 'accessType' => 'testing-lab', 'labId' => self::LAB,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    /** @param array<string, mixed> $row */
    protected static function seed(string $testType, int $labId, array $row = []): int
    {
        [$table] = self::MODULES[$testType];
        $db = LegacyAppHarness::db();
        $saved = $db->insert($table, $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'facility_id' => self::CLINIC,
            'lab_id' => $labId,
            'result_status' => 6,
        ]);
        self::assertNotFalse($saved, "a $table row is seeded: " . $db->getLastError());
        return (int) $db->getInsertId();
    }

    /** @return array<string, mixed> */
    protected static function row(string $testType, int $id): array
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $primaryKey = ?", [$id]);
    }

    protected static function access(): SampleAccessService
    {
        return ContainerRegistry::get(SampleAccessService::class);
    }

    /** Runs a handler. Returns the refusal it threw, or null when it ran to its redirect. */
    protected static function drive(string $path, array $post): ?SystemException
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return null;
                }
            }
            if ($e instanceof SystemException) {
                return $e;
            }
            throw $e;
        }
        return null;
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addHandlers(): iterable
    {
        yield 'vl' => ['vl', '/vl/requests/add-vl-request-helper.php', 'vlSampleId'];
        yield 'eid' => ['eid', '/eid/requests/eid-add-request-helper.php', 'eidSampleId'];
        yield 'tb' => ['tb', '/tb/requests/tb-add-request-helper.php', 'tbSampleId'];
        yield 'generic-tests' => ['generic-tests', '/generic-tests/requests/add-request-helper.php', 'requestSampleId'];
        yield 'cd4' => ['cd4', '/cd4/requests/cd4-add-request-helper.php', 'cd4SampleId'];
        yield 'covid19' => ['covid19', '/covid-19/requests/covid-19-add-request-helper.php', 'covid19SampleId'];
        yield 'hepatitis' => ['hepatitis', '/hepatitis/requests/hepatitis-add-request-helper.php', 'hepatitisSampleId'];
    }

    /** @return array<string, string> */
    protected static function addPost(string $testType, string $idKey, int $id): array
    {
        return [
            $idKey => (string) $id,
            'sampleCode' => (string) self::row($testType, $id)['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) self::CLINIC,
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            // The fields every add form sends, empty.
            'instanceId' => 'test', 'formId' => '', 'province' => '', 'emailHf' => '',
            'patientId' => '', 'childId' => '', 'motherTreatment' => [], 'typeOfPatient' => [],
            'reasonForVLTesting' => '', 'reasonForCD4Testing' => '', 'testType' => '', 'dynamicFields' => [],
        ];
    }

    protected static function reserve(string $testType, int $id): void
    {
        self::access()->recordReservation($testType, $id);
    }

    /** The name of the database this class's tests share, unique to the class. */
    abstract protected static function databaseName(): string;
}
