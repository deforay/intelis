<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Throwable;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The COVID-19 request add and edit saved no patient age from most country forms.
 *
 * The Cameroon forms post the age as ageInYears; the DRC, PNG, Rwanda, Sierra Leone
 * and South Sudan forms post it as patientAge. Both helpers read only ageInYears, so
 * those forms saved no age on add and blanked the stored age on every edit.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class Covid19RequestAgeTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_request_age';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_covid19', 'covid19_tests', 'covid19_patient_symptoms',
            'covid19_reasons_for_testing', 'covid19_patient_comorbidities', 'audit_log', 'activity_log',
            'system_config', 'global_config', 's_vlsm_instance', 'facility_details',
        ]);
        LegacyAppHarness::withSession();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function drive(string $path, array $post): void
    {
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return;
                }
            }
            throw $e;
        }
    }

    private function seedCovid19(?string $age): int
    {
        LegacyAppHarness::db()->insert('form_covid19', [
            // Started by the signed-in user, as insertSample records.
            'request_created_by' => '1',
            'vlsm_instance_id' => 'test',
            'sample_code' => 'C19-1',
            'sample_code_key' => 1,
            'sample_collection_date' => '2026-09-15 09:00:00',
            'facility_id' => 1,
            'lab_id' => 1,
            'patient_age' => $age,
            'result_status' => 6,
            'data_sync' => 1,
        ]);
        $id = (int) LegacyAppHarness::db()->getInsertId();
        // Reserved by this session, as the add page's insert-sample does.
        ContainerRegistry::get(SampleAccessService::class)->recordReservation('covid19', $id);
        return $id;
    }

    private function savedAge(int $covid19Id): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT patient_age FROM form_covid19 WHERE covid19_id = ?',
            [$covid19Id]
        );
        return $row['patient_age'] === null ? null : (string) $row['patient_age'];
    }

    /** A request form as the country forms post it. */
    private static function requestPost(int $covid19Id, array $post): array
    {
        return $post + [
            'covid19SampleId' => (string) $covid19Id,
            'sampleCode' => 'C19-1',
            'formId' => '',
            'patientId' => 'P-1',
            'instanceId' => 'test',
            'facilityId' => '1',
            'labId' => '1',
            'sampleCollectionDate' => '15-Sep-2026 09:00',
            'oldStatus' => '6',
            'isSampleRejected' => 'no',
        ];
    }

    /** @return array<string, array{string}> */
    public static function helpers(): array
    {
        return [
            'add' => ['/covid-19/requests/covid-19-add-request-helper.php'],
            'edit' => ['/covid-19/requests/covid-19-edit-request-helper.php'],
        ];
    }

    #[DataProvider('helpers')]
    #[RunInSeparateProcess]
    public function testAgePostedAsPatientAgeIsSaved(string $helper): void
    {
        $id = $this->seedCovid19(null);

        $this->drive($helper, self::requestPost($id, ['patientAge' => '34']));

        self::assertSame('34', $this->savedAge($id));
    }

    #[DataProvider('helpers')]
    #[RunInSeparateProcess]
    public function testAgePostedAsAgeInYearsIsSaved(string $helper): void
    {
        $id = $this->seedCovid19(null);

        $this->drive($helper, self::requestPost($id, ['ageInYears' => '41']));

        self::assertSame('41', $this->savedAge($id));
    }

    #[RunInSeparateProcess]
    public function testEditKeepsAChangedAgeFromAPatientAgeForm(): void
    {
        $id = $this->seedCovid19('30');

        $this->drive(
            '/covid-19/requests/covid-19-edit-request-helper.php',
            self::requestPost($id, ['patientAge' => '31'])
        );

        self::assertSame('31', $this->savedAge($id));
    }

    #[RunInSeparateProcess]
    public function testCameroonAgeUnreportedClearsTheAge(): void
    {
        // The Cameroon form empties ageInYears when "unreported" is ticked.
        $id = $this->seedCovid19('30');

        $this->drive(
            '/covid-19/requests/covid-19-edit-request-helper.php',
            self::requestPost($id, ['ageInYears' => '', 'ageUnreported' => 'unreported'])
        );

        self::assertNull($this->savedAge($id));
    }

    /**
     * The add page fills in the row it reserved. It deletes that row's symptom,
     * reason, comorbidity and test rows, then writes the ones posted. Another
     * sample, seeded first, keeps its rows and its form row.
     */
    #[RunInSeparateProcess]
    public function testAnAddChangesOnlyTheReservedSample(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_covid19', [
            'vlsm_instance_id' => 'test', 'sample_code' => 'C19-0', 'sample_code_key' => 9,
            'sample_collection_date' => '2026-09-14 09:00:00', 'facility_id' => 1, 'lab_id' => 1,
            'patient_age' => '50', 'result_status' => 6, 'data_sync' => 1,
            'last_modified_datetime' => '2026-01-01 00:00:00',
        ]);
        $other = (int) $db->getInsertId();
        $reserved = $this->seedCovid19(null);
        $childTables = [
            'covid19_patient_symptoms' => ['symptom_id' => 1, 'symptom_detected' => 'yes'],
            'covid19_reasons_for_testing' => ['reasons_id' => 1, 'reasons_detected' => 'yes'],
            'covid19_patient_comorbidities' => ['comorbidity_id' => 1, 'comorbidity_detected' => 'yes'],
            'covid19_tests' => [
                'test_name' => 'PCR', 'result' => 'negative', 'sample_tested_datetime' => '2026-09-15 10:00:00',
            ],
        ];
        foreach ([$other, $reserved] as $id) {
            foreach ($childTables as $table => $row) {
                $db->insert($table, ['covid19_id' => $id] + $row);
            }
        }
        $otherBefore = $db->rawQueryOne('SELECT * FROM form_covid19 WHERE covid19_id = ?', [$other]);

        // Rejected, so the page deletes the sample's tests instead of adding to them
        $this->drive('/covid-19/requests/covid-19-add-request-helper.php', self::requestPost($reserved, [
            'patientAge' => '30',
            'isSampleRejected' => 'yes',
            'sampleRejectionReason' => '1',
            'rejectionDate' => '15-Sep-2026',
        ]));

        self::assertSame('30', $this->savedAge($reserved), 'the reserved sample is saved');
        $count = static fn(string $table, int $id): int => (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM $table WHERE covid19_id = ?",
            [$id]
        )['n'];
        foreach (array_keys($childTables) as $table) {
            self::assertSame(0, $count($table, $reserved), "the reserved sample's $table rows are replaced");
            self::assertSame(1, $count($table, $other), "the other sample's $table rows stay");
        }
        self::assertEquals(
            $otherBefore,
            $db->rawQueryOne('SELECT * FROM form_covid19 WHERE covid19_id = ?', [$other]),
            'the other sample is not written'
        );
    }

    /** A lab may name a testing point "0", which PHP's empty() calls empty */
    #[DataProvider('helpers')]
    #[RunInSeparateProcess]
    public function testATestingPointNamedZeroIsSaved(string $helper): void
    {
        $id = $this->seedCovid19(null);

        $this->drive($helper, self::requestPost($id, ['patientAge' => '30', 'testingPoint' => '0']));

        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT testing_point FROM form_covid19 WHERE covid19_id = ?',
            [$id]
        );
        self::assertSame('0', $row['testing_point']);
    }
}
