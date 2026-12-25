<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\TestAttemptService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const COUNTRY\BURKINA_FASO;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * A TB sample is done once it has its final interpretation. Two result forms had no
 * field for it, so their results never went for approval or printed, and a save on
 * them cleared an interpretation the API had sent. Every result form now asks for it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TbFinalInterpretationTest extends TestCase
{
    private const XPERT = '7';
    private const LAM = '4';

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            ContainerRegistry::get(FileCacheUtility::class)->clear();
            LegacyAppHarness::shutdown();
        }
    }

    private function ready(int $form): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_tb_final_interpretation'), [
            'r_sample_status', 'form_tb', 'tb_tests', 'audit_log', 'test_result_attempts', 'activity_log',
            'system_config', 'global_config', 'roles', 'user_details', 'facility_details', 'batch_details',
            'r_tb_results', 'r_tb_sample_rejection_reasons', 'r_recommended_corrective_actions',
            'r_implementation_partners',
        ]);
        $this->booted = true;
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession();
        $db->rawQuery("DELETE FROM global_config WHERE name = 'vl_form'");
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => (string) $form]);
        $db->rawQuery("DELETE FROM r_sample_status");
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name)
            VALUES (4, 'Rejected'), (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting approval')");
        $db->rawQuery("DELETE FROM r_tb_results");
        $db->rawQuery("INSERT INTO r_tb_results (result_id, result, result_type, status)
            VALUES (7, 'MTB detected', 'x-pert', 'active'), (4, 'Positive', 'lam', 'active')");
    }

    /** @param array<string, mixed> $columns */
    private function seed(array $columns = []): int
    {
        LegacyAppHarness::db()->insert('form_tb', $columns + [
            'request_created_by' => '1', 'vlsm_instance_id' => 'test', 'sample_code' => 'TB-1',
            'sample_collection_date' => '2026-09-15 09:00:00', 'facility_id' => 1, 'lab_id' => 1,
            'result_status' => RECEIVED_AT_TESTING_LAB,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @param array<string, mixed> $post */
    private function drive(string $path, array $post): string
    {
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            return (string) $handler->handle(LegacyAppHarness::withPost($post, $path))->getBody();
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return '';
                }
            }
            throw $e;
        }
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_tb WHERE tb_id = ?', [$id]);
    }

    /** @return array<string, array{int, string}> */
    public static function resultForms(): array
    {
        return [
            'South Sudan' => [SOUTH_SUDAN, 'update-southsudan.php'],
            'Sierra Leone' => [SIERRA_LEONE, 'update-sierraleone.php'],
            'Burkina Faso' => [BURKINA_FASO, 'update-burkina-faso.php'],
        ];
    }

    /** Each result form requires the field once, under the class a rejection turns off. */
    #[DataProvider('resultForms')]
    public function testTheResultFormRequiresTheFinalInterpretation(int $form, string $file): void
    {
        $fields = self::finalResultFields("results/forms/$file");

        self::assertCount(1, $fields, "form $form");
        self::assertStringContainsString('isRequired final-interpretation"', $fields[0]);
        self::assertStringContainsString("_escapeRequestValue(\$tbInfo['result'] ?? '')", $fields[0]);
    }

    /** A sample saved with an unspecified rejection reason shows that reason again. */
    #[DataProvider('resultForms')]
    public function testTheResultFormReadsTheRejectionReasonOfItsOwnSample(int $form, string $file): void
    {
        $source = (string) file_get_contents(APPLICATION_PATH . "/tb/results/forms/$file");
        preg_match_all('~\$(\w+)\[\'reason_for_sample_rejection\'\]~', $source, $variables);

        self::assertSame(['tbInfo'], array_values(array_unique($variables[1])), "form $form");
    }

    /** @return list<string> the final interpretation fields in a form's source */
    private static function finalResultFields(string $file): array
    {
        $source = (string) file_get_contents(APPLICATION_PATH . "/tb/$file");
        preg_match_all('~<input(?:(?!/>).)*?name="finalResult".*?/>~s', $source, $found);
        return $found[0];
    }

    /** @return iterable<string, array{int, array<string, string>, int}> */
    public static function savedResults(): iterable
    {
        foreach (['South Sudan' => SOUTH_SUDAN, 'Burkina Faso' => BURKINA_FASO] as $name => $form) {
            yield "$name, interpreted" => [
                $form, ['xPertMTMResult' => self::XPERT, 'finalResult' => 'MTB detected'], PENDING_APPROVAL,
            ];
            yield "$name, not interpreted" => [$form, ['xPertMTMResult' => self::XPERT], RECEIVED_AT_TESTING_LAB];
        }
    }

    /** @param array<string, string> $results */
    #[RunInSeparateProcess]
    #[DataProvider('savedResults')]
    public function testAResultGoesForApprovalWithItsInterpretation(int $form, array $results, int $status): void
    {
        $this->ready($form);
        $id = $this->seed();
        $this->drive('/tb/results/tb-update-result-helper.php', $results + [
            'tbSampleId' => (string) $id, 'labId' => '1', 'instanceId' => 'test',
            'isSampleRejected' => 'no', 'tbTestsRequested' => '',
        ]);

        $row = $this->row($id);
        self::assertSame($status, (int) $row['result_status']);
        self::assertSame($results['finalResult'] ?? null, $row['result']);
        self::assertSame(self::XPERT, (string) $row['xpert_mtb_result']);
    }

    /** A retest starts with no Xpert or LAM result or date, and the attempt keeps the old ones. */
    #[RunInSeparateProcess]
    public function testALamResultIsClearedForARetest(): void
    {
        $this->ready(SOUTH_SUDAN);
        $id = $this->seed([
            'tb_lam_result' => self::LAM, 'tblam_result_date' => '2026-09-16', 'xpert_mtb_result' => self::XPERT,
            'xpert_result_date' => '2026-09-16', 'result_status' => \SAMPLE_STATUS\TEST_FAILED,
        ]);
        ContainerRegistry::get(TestAttemptService::class)->resetForRetest('tb', [$id], RECEIVED_AT_TESTING_LAB);

        $row = $this->row($id);
        foreach (['tb_lam_result', 'tblam_result_date', 'xpert_mtb_result', 'xpert_result_date'] as $column) {
            self::assertNull($row[$column], $column);
        }
        $kept = LegacyAppHarness::db()->rawQueryOne(
            'SELECT attempt_data FROM test_result_attempts WHERE record_id = ?',
            [$id]
        );
        $attempt = json_decode((string) $kept['attempt_data'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(self::LAM, (string) $attempt['row']['tb_lam_result'], 'the attempt keeps it');
    }
}
