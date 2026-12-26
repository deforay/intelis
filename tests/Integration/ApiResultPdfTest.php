<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfOutputTestCase;

use const COUNTRY\SOUTH_SUDAN;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REJECTED;

/** The report of one sample that the mobile app shows: /api/v1.1/result-pdf.php. */
final class ApiResultPdfTest extends PdfOutputTestCase
{
    private const string TOKEN = 'app-token';
    private const string UNIQUE_ID = 'unique-id-of-sample-1';

    /** @return array<string, array{string}> */
    public static function pdfProvider(): array
    {
        return ['Custom Test result' => ['generic-tests-result']];
    }

    /** @return iterable<string, array{string, int}> */
    public static function reports(): iterable
    {
        foreach (['vl', 'eid'] as $test) {
            yield "$test approved" => [$test, ACCEPTED];
            yield "$test rejected" => [$test, REJECTED];
        }
    }

    /** A clinic user on an STS who sees the clinic of sample 1 and may open the print page. */
    private function signIn(string $test, int $status = ACCEPTED): void
    {
        [$table, $key] = self::PRINTED_MODULES[$test];
        $names = $test === 'vl' ? ['patient_first_name' => 'Wilma'] : ['child_name' => 'Wilma'];
        $this->resultReady($test, ['vl_form' => (string) SOUTH_SUDAN]);
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        if ($status === PENDING_APPROVAL) {
            $db->insert('r_sample_status', ['status_id' => $status, 'status_name' => 'Pending']);
        }
        $db->whereEq($key, 1);
        $db->update($table, $names + [
            'unique_id' => self::UNIQUE_ID, 'result_status' => $status, 'facility_id' => self::CLINIC,
            'is_sample_rejected' => $status === REJECTED ? 'yes' : 'no',
            'result_printed_on_sts_datetime' => null, 'result_printed_datetime' => null,
            'result_approved_datetime' => '2026-09-14 15:16:00',
        ]);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Clinic', 'role_code' => 'CL', 'access_type' => 'collection-site',
            'status' => 'active',
        ]);
        $db->insert('user_details', [
            'user_id' => 'clinic-user', 'user_name' => 'Clara Clinic', 'login_id' => 'clinic', 'role_id' => 2,
            'api_token' => self::TOKEN, 'status' => 'active', 'app_access' => 'yes',
        ]);
        $db->insert('user_facility_map', ['user_id' => 'clinic-user', 'facility_id' => self::CLINIC]);
        $db->insert('resources', ['resource_id' => "$test-results", 'module' => $test, 'display_name' => 'Results']);
        $db->insert('privileges', [
            'privilege_id' => 900, 'resource_id' => "$test-results", 'display_name' => 'Print',
            'privilege_name' => "/$test/results/$test-print-results.php",
        ]);
        $db->insert('roles_privileges_map', ['role_id' => 2, 'privilege_id' => 900]);
        // An administrator is signed in to the web app in the same browser. It must not matter.
        $_SESSION = ['instance' => ['type' => 'remoteuser'], 'userId' => '1', 'roleId' => 1, 'facilityMap' => '999'];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function ask(array $body): array
    {
        $_SERVER['REQUEST_URI'] = '/api/v1.1/result-pdf.php';
        return json_decode($this->body((new ServerRequestFactory())
            ->createServerRequest('POST', '/api/v1.1/result-pdf.php')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Authorization', 'Bearer ' . self::TOKEN)
            ->withBody((new StreamFactory())->createStream(json_encode($body, JSON_THROW_ON_ERROR)))), true);
    }

    /** @return list<string> */
    private static function openings(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT action FROM activity_log WHERE event_type = 'view-result'"
        ) ?: [], 'action');
    }

    #[RunInSeparateProcess]
    #[DataProvider('reports')]
    public function testItAnswersTheReportAndRecordsTheOpening(string $test, int $status): void
    {
        $this->signIn($test, $status);
        [$table, $key] = self::PRINTED_MODULES[$test];
        $db = LegacyAppHarness::db();
        $before = $db->rawQueryOne("SELECT * FROM $table WHERE $key = 1");

        $answer = $this->ask(['testType' => $test, 'uniqueId' => self::UNIQUE_ID]);

        self::assertSame('success', $answer['status'], (string) json_encode($answer));
        self::assertSame(self::UNIQUE_ID, $answer['data']['uniqueId']);
        $pdf = (string) base64_decode($answer['data']['pdf'], true);
        self::assertStringStartsWith('%PDF', $pdf);
        // The user sees the patient in the sample itself, so the report does not mask the name.
        self::assertStringContainsStringIgnoringCase('Wilma', self::pageText($pdf, 1));
        // Nobody printed it yet, and reading it does not release it.
        self::assertStringContainsString('14-Sep-2026 15:16', self::pageText($pdf, 1));
        self::assertSame(1, substr_count(self::pageText($pdf, 1), '01-Oct-2026'), 'only the line Printed on has today');

        // mPDF keeps its fonts there. The report and its pages are gone.
        $left = array_map(basename(...), glob(TEMP_PATH . '/*') ?: []);
        self::assertSame([], array_values(array_diff($left, ['mpdf'])), 'nothing stays on the server');
        self::assertSame($before, $db->rawQueryOne("SELECT * FROM $table WHERE $key = 1"), 'reading is no print');
        $openings = self::openings();
        self::assertCount(1, $openings);
        self::assertStringContainsString('Clara Clinic', $openings[0]);
        self::assertStringContainsString((string) $before['sample_code'], $openings[0]);
        self::assertStringNotContainsStringIgnoringCase('Wilma', $openings[0]);
        $calls = $db->rawQuery("SELECT requested_by, test_type FROM track_api_requests");
        self::assertEquals([['requested_by' => 'clinic-user', 'test_type' => $test]], $calls);
    }

    /** @return iterable<string, array{string, array<string, mixed>, int, string}> SQL, request, status, reason */
    public static function refusals(): iterable
    {
        yield 'a result that awaits approval' => ['', [], PENDING_APPROVAL, 'no approved report'];
        yield 'a sample of another clinic' => ['UPDATE form_vl SET facility_id = 999', [], ACCEPTED, 'not found'];
        yield 'an unknown sample' => ['', ['uniqueId' => 'no-such-sample'], ACCEPTED, 'not found'];
        yield 'a role without the print page' => ['DELETE FROM roles_privileges_map', [], ACCEPTED, 'permission'];
        yield 'another test' => ['', ['testType' => 'tb'], ACCEPTED, 'Invalid request'];
        yield 'no sample' => ['', ['uniqueId' => ''], ACCEPTED, 'Invalid request'];
        yield 'a list of samples' => ['', ['uniqueId' => [self::UNIQUE_ID]], ACCEPTED, 'Invalid request'];
    }

    /** @param array<string, mixed> $request */
    #[RunInSeparateProcess]
    #[DataProvider('refusals')]
    public function testItRefuses(string $sql, array $request, int $status, string $reason): void
    {
        $this->signIn('vl', $status);
        if ($sql !== '') {
            LegacyAppHarness::db()->rawQuery($sql);
        }
        $answer = $this->ask($request + ['testType' => 'vl', 'uniqueId' => self::UNIQUE_ID]);

        self::assertSame('failed', $answer['status']);
        self::assertStringContainsString($reason, $answer['error']);
        self::assertArrayNotHasKey('data', $answer);
        self::assertSame([], self::openings());
    }

    /** The table of EID samples accepts the same ID twice. */
    #[RunInSeparateProcess]
    public function testTwoSamplesWithOneIdGiveNoReport(): void
    {
        $this->signIn('eid');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_eid SET unique_id = ?, facility_id = ?, result_status = ? WHERE eid_id = 2',
            [self::UNIQUE_ID, self::CLINIC, ACCEPTED]
        );
        $answer = $this->ask(['testType' => 'eid', 'uniqueId' => self::UNIQUE_ID]);

        self::assertStringContainsString('not found', $answer['error'] ?? '');
        self::assertArrayNotHasKey('data', $answer);
    }

    /** @return iterable<string, array{string, string}> */
    public static function changesMeanwhile(): iterable
    {
        yield 'it moves to another clinic' => ['UPDATE form_vl SET facility_id = 999', 'not found'];
        yield 'its approval is withdrawn' => [
            'UPDATE form_vl SET result_status = ' . RECEIVED_AT_CLINIC, 'no approved report',
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('changesMeanwhile')]
    public function testItRefusesASampleThatChangesWhileTheReportIsMade(string $sql, string $reason): void
    {
        $this->signIn('vl');
        $this->whileJoining($sql);
        $answer = $this->ask(['testType' => 'vl', 'uniqueId' => self::UNIQUE_ID]);

        self::assertSame('failed', $answer['status']);
        self::assertStringContainsString($reason, $answer['error']);
        self::assertArrayNotHasKey('data', $answer);
        self::assertSame([], glob(TEMP_PATH . '/*.pdf') ?: []);
        self::assertSame([], self::openings());
    }
}
