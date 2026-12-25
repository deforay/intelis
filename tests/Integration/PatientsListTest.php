<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * The Patients list, and the save behind its Add and Edit forms.
 *
 * The pages named the patient by patient_id, a column the patients table does not
 * have: its key is system_patient_code. The list answered every request with a 500,
 * an edit saved nothing, and an add failed because system_patient_code has no
 * default.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PatientsListTest extends TestCase
{
    private const DATABASE = 'intelis_patients_list_test';

    private const LIST_PAGE = '/patients/get-patients-helper.php';

    private const SAVE_PAGE = '/patients/save-patient-helper.php';

    private const SYSTEM_CODE = 'PATIENTSLISTTEST01';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'activity_log', 'system_config', 'global_config', 'patients',
        ]);
        LegacyAppHarness::seedDefaults('global_config');
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery(
            "INSERT INTO patients (system_patient_code, patient_code, patient_first_name, patient_gender, status)
             VALUES ('" . self::SYSTEM_CODE . "', 'PL-001', 'Asha', 'female', 'active')"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testTheListShowsThePatientWithAnEditLinkByItsKey(): void
    {
        [$json, $body] = ListingSortProbe::post(self::LIST_PAGE);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(1, (int) $json['iTotalRecords'], $body);
        self::assertSame('PL-001', $json['aaData'][0][1], $body);
        self::assertStringContainsString(
            'edit-patient.php?id=' . base64_encode(self::SYSTEM_CODE),
            (string) end($json['aaData'][0]),
            $body
        );
    }

    #[RunInSeparateProcess]
    public function testAnEditSavesToThePatientItNames(): void
    {
        $this->save(['patientId' => self::SYSTEM_CODE, 'patientCode' => 'PL-001', 'patientFirstName' => 'Asha Edited']);

        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT patient_first_name FROM patients WHERE system_patient_code = ?',
            [self::SYSTEM_CODE]
        );
        self::assertSame('Asha Edited', $row['patient_first_name'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAnAddSavesANewPatientWithItsOwnKey(): void
    {
        $this->save(['patientCode' => 'PL-002', 'patientFirstName' => 'Bala']);

        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT system_patient_code FROM patients WHERE patient_code = 'PL-002'"
        );
        self::assertNotEmpty($row['system_patient_code'] ?? null);
        self::assertNotSame(self::SYSTEM_CODE, $row['system_patient_code']);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function savesWithoutTheirPrivilege(): iterable
    {
        yield 'an edit by a user who may only add' => ['add', ['patientId' => self::SYSTEM_CODE]];
        yield 'an add by a user who may only edit' => ['edit', []];
    }

    /** @param array<string, string> $id */
    #[DataProvider('savesWithoutTheirPrivilege')]
    #[RunInSeparateProcess]
    public function testASaveNeedsThePrivilegeOfItsPage(string $may, array $id): void
    {
        $page = "/patients/$may-patient.php";
        LegacyAppHarness::withSession(['roleId' => 2, 'privileges' => [$page => $page]]);
        $refusal = null;
        try {
            $this->save($id + ['patientCode' => 'PL-003', 'patientFirstName' => 'Changed']);
        } catch (SystemException $e) {
            $refusal = $e;
        }

        self::assertSame(403, $refusal?->getCode());
        $rows = LegacyAppHarness::db()->rawQuery('SELECT patient_first_name FROM patients');
        self::assertSame([['patient_first_name' => 'Asha']], $rows);
    }

    #[RunInSeparateProcess]
    public function testAUserWithTheEditPrivilegeSavesAnEdit(): void
    {
        $page = '/patients/edit-patient.php';
        LegacyAppHarness::withSession(['roleId' => 2, 'privileges' => [$page => $page]]);
        $this->save(['patientId' => self::SYSTEM_CODE, 'patientCode' => 'PL-001', 'patientFirstName' => 'Edited']);

        $row = LegacyAppHarness::db()->rawQueryOne('SELECT patient_first_name FROM patients');
        self::assertSame('Edited', $row['patient_first_name']);
    }

    /** @param array<string, mixed> $fields */
    private function save(array $fields): void
    {
        $request = LegacyAppHarness::withPost($fields + [
            'gender' => 'female', 'dob' => '', 'patientStatus' => 'active',
        ], self::SAVE_PAGE);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);
    }
}
