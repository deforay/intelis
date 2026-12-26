<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Middlewares\App\AclMiddleware;
use App\Middlewares\App\AppAuthMiddleware;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Services\ResultQrCodeService;
use App\Services\UsersService;
use App\Utilities\DownloadTokenUtility;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfOutputTestCase;
use Tests\Support\PrintsVlResults;

use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * The page a printed report's QR code opens on the STS: the STS's own copy of the
 * report, with no sign-in and the patient's name and contact details masked.
 */
final class ResultFromQrCodePageTest extends PdfOutputTestCase
{
    use PrintsVlResults;

    /** An ID as MiscUtility::generateULID() makes them. */
    private const string RANDOM_ID = '01936c1e-7d3a-4b21-9c55-0a1b2c3d4e5f-Ab12Cd';
    /** An ID as an old upgrade made them: the SHA-1 of the sample code. */
    private const string OLD_ID = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';

    /** @return array<string, array{string}> */
    public static function pdfProvider(): array
    {
        return ['Custom Test result' => ['generic-tests-result']];
    }

    /** @return iterable<string, array{string, string, string, string}> module, first name, last name, phone */
    public static function reports(): iterable
    {
        foreach (['no', 'yes'] as $encrypted) {
            $how = $encrypted === 'yes' ? ', encrypted' : '';
            yield "VL$how" => ['vl', 'patient_first_name', 'patient_last_name', 'patient_mobile_number', $encrypted];
            yield "CD4$how" => ['cd4', 'patient_first_name', 'patient_last_name', 'patient_mobile_number', $encrypted];
            yield "EID$how" => ['eid', 'child_name', 'child_surname', 'caretaker_phone_number', $encrypted];
            foreach (['COVID-19' => 'covid-19', 'Hepatitis' => 'hepatitis'] as $test => $module) {
                yield "$test$how" => [$module, 'patient_name', 'patient_surname', 'patient_phone_number', $encrypted];
            }
        }
    }

    /** Sample 1 of the module on an STS, with these values. */
    private function sample(string $module, array $values): void
    {
        $this->resultReady($module, ['patient_name_pdf' => 'fullname'], [1 => $values]);
        // Nobody is signed in
        $_SESSION = ['instance' => ['type' => 'remoteuser'], 'csrf_token' => 'token-of-this-session'];
    }

    private static function request(string $module, string $uniqueId, string $method = 'POST'): ServerRequestInterface
    {
        // As the browser sends it: the link holds the code URL-encoded, and PHP decodes it.
        return LegacyAppHarness::withPost([], "/$module/results/view.php")
            ->withMethod($method)
            ->withQueryParams($_GET = ['q' => CommonService::encryptViewQRCode($uniqueId)]);
    }

    #[RunInSeparateProcess]
    #[DataProvider('reports')]
    public function testItAnswersTheReportWithThePatientMasked(
        string $module,
        string $firstName,
        string $lastName,
        string $phone,
        string $encrypted
    ): void {
        $id = ['vl' => 'patient_art_no', 'cd4' => 'patient_art_no', 'eid' => 'child_id'][$module] ?? 'patient_id';
        $this->boot();
        $key = str_repeat('q', 32);
        $crypt = static fn(string $value): string => $encrypted === 'yes'
            ? CommonService::encrypt($value, $key)
            : $value;
        $this->sample($module, [
            'unique_id' => self::RANDOM_ID, 'is_encrypted' => $encrypted, $id => $crypt('PAT-77'),
            $firstName => $crypt('Wilma'), $lastName => $crypt('Stone'), $phone => '0788123482',
        ]);
        // Saved as the install makes it.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = ? WHERE name = 'key'",
            [base64_encode($key)]
        );
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        $files = glob(TEMP_PATH . '/*.pdf') ?: [];

        $pdf = $this->body(self::request($module, self::RANDOM_ID));

        self::assertStringStartsWith('%PDF', $pdf);
        $text = self::pageText($pdf, 1);
        self::assertStringContainsString('W*****', $text);
        self::assertStringContainsString('PAT-77', $text, 'the reader compares the ID with the paper');
        foreach (['Wilma', 'Stone', '0788123482'] as $hidden) {
            self::assertStringNotContainsStringIgnoringCase($hidden, $text);
        }
        self::assertSame($files, glob(TEMP_PATH . '/*.pdf') ?: [], 'the PDF does not stay on the server');
        $views = LegacyAppHarness::db()->rawQuery('SELECT test_type, test_type_id FROM track_qr_code_page');
        self::assertEquals([['test_type' => str_replace('-', '', $module), 'test_type_id' => 1]], $views);
    }

    /** @return iterable<string, array{string}> */
    public static function unapproved(): iterable
    {
        foreach (['vl', 'cd4', 'eid', 'covid-19', 'hepatitis'] as $module) {
            yield $module => [$module];
        }
    }

    /** A print still shows the patient. */
    #[RunInSeparateProcess]
    public function testAPrintIsNotMasked(): void
    {
        $this->resultReady('vl', [], [
            1 => ['patient_first_name' => 'Wilma', 'patient_mobile_number' => '0788123482'],
        ]);
        $text = self::pageText($this->vlPdf('1'), 1);

        self::assertStringContainsString('Wilma', $text);
        self::assertStringContainsString('0788123482', $text);
    }

    /** A signed-in reader sees the same report, and keeps their own facilities elsewhere. */
    #[RunInSeparateProcess]
    public function testAReaderOfAnotherClinicSeesTheReport(): void
    {
        $this->sample('vl', ['unique_id' => self::RANDOM_ID]);
        $own = ['facilityMap' => '999', 'labId' => 999, 'accessType' => 'testing-lab'];
        $signedIn = $_SESSION + ['userId' => 'u1'] + $own;
        ini_set('session.use_cookies', '0');
        ini_set('session.save_path', TEMP_PATH);
        session_start();
        $_SESSION = $signedIn;

        self::assertStringStartsWith('%PDF', $this->body(self::request('vl', self::RANDOM_ID)));

        // The next request reads the session as it was saved.
        $_SESSION = [];
        session_start();
        self::assertSame($own, array_intersect_key($_SESSION, $own));
        session_destroy();
    }

    /** An old code asks for a sign-in, and then only the reader's own clinics open. */
    #[RunInSeparateProcess]
    public function testAnOldCodeStaysInTheReadersOwnClinics(): void
    {
        $this->sample('vl', ['unique_id' => self::OLD_ID]);
        $_SESSION += ['userId' => 'u1', 'facilityMap' => '999'];
        try {
            $this->body(self::request('vl', self::OLD_ID));
            self::fail('A sample of another clinic opened');
        } catch (SystemException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT test_type FROM track_qr_code_page'));
    }

    /** The result changed after the paper was printed, and nobody approved the new one yet. */
    #[RunInSeparateProcess]
    #[DataProvider('unapproved')]
    public function testAResultNobodyApprovedDoesNotOpen(string $module): void
    {
        $this->sample($module, ['unique_id' => self::RANDOM_ID]);
        $db = LegacyAppHarness::db();
        $db->insert('r_sample_status', ['status_id' => PENDING_APPROVAL, 'status_name' => 'Pending']);
        [$table, $key] = self::PRINTED_MODULES[$module];
        $db->rawQuery("UPDATE $table SET result_status = ? WHERE $key = 1", [PENDING_APPROVAL]);
        $page = LegacyAppHarness::runPageInProcess(
            "/$module/results/view.php",
            [],
            $_SESSION,
            ['q' => CommonService::encryptViewQRCode(self::RANDOM_ID)]
        );

        self::assertSame(400, $page['status'], $page['body']);
        self::assertStringContainsString('no approved report', $page['body']);

        // The result changed after the page looked: the PDF itself holds it back.
        $path = "/$module/results/generate-result-pdf.php";
        $request = LegacyAppHarness::withPost(['id' => '1', 'source' => 'print'], $path);
        self::assertSame('', trim($this->body(ResultQrCodeService::asView($request))));
    }

    /** Every column that names the patient or says how to reach them. */
    #[RunInSeparateProcess]
    public function testEveryDetailOfThePatientIsMasked(): void
    {
        $this->boot();
        $names = ['patient_first_name', 'patient_middle_name', 'patient_last_name', 'patient_name', 'patient_surname',
            'patient_responsible_person', 'child_name', 'child_surname', 'mother_name', 'mother_surname'];
        $phones = ['patient_mobile_number', 'patient_phone_number', 'caretaker_phone_number', 'infant_phone'];
        $hidden = ['patient_address', 'patient_location', 'patient_province', 'patient_district', 'patient_zone',
            'patient_city', 'patient_email', 'patient_passport_number', 'caretaker_address', 'infant_email'];
        $sample = ['result_status' => 7, 'sample_code' => 'S1', 'patient_id' => 'P1', 'facility_name' => 'Clinic',
            'result_printed_datetime' => '2026-09-30 09:00:00']
            + array_fill_keys($names, 'Ada  Lovelace') + array_fill_keys($phones, '+250 788 123 482')
            + array_fill_keys($hidden, 'Hill Road 4');
        $service = ContainerRegistry::get(ResultQrCodeService::class);

        AppRegistry::set('request', LegacyAppHarness::withPost([]));
        self::assertSame([$sample], $service->forReader([$sample]), 'a print shows everything');

        AppRegistry::set('request', ResultQrCodeService::asView(LegacyAppHarness::withPost([])));
        $expected = array_fill_keys($names, 'A***** L*****') + array_fill_keys($phones, '******482')
            + array_fill_keys($hidden, '*****') + $sample;
        self::assertEquals([$expected], $service->forReader([$sample]));
        self::assertSame('******', $service->forReader([['infant_phone' => '12345'] + $sample])[0]['infant_phone']);
    }

    /** The COVID-19 report prints the address. */
    #[RunInSeparateProcess]
    public function testTheAddressIsMaskedOnTheReport(): void
    {
        $this->sample('covid-19', ['unique_id' => self::RANDOM_ID, 'patient_address' => 'Hillroad 4']);
        $path = '/covid-19/results/generate-result-pdf.php';
        $token = trim($this->body(LegacyAppHarness::withPost(['id' => '1', 'source' => 'print'], $path)));
        $print = (string) file_get_contents((string) DownloadTokenUtility::resolve($token));

        self::assertStringContainsString('Hillroad 4', self::pageText($print, 1));
        $view = $this->body(self::request('covid-19', self::RANDOM_ID));
        self::assertStringNotContainsString('Hillroad', self::pageText($view, 1));
    }

    #[RunInSeparateProcess]
    public function testThePageAsksItsOwnAddressForThePdf(): void
    {
        $this->sample('vl', ['unique_id' => self::RANDOM_ID]);
        $page = $this->body(self::request('vl', self::RANDOM_ID, 'GET'));

        self::assertStringContainsString('fetch(location.href', $page);
        self::assertStringContainsString('csrf_token: "token-of-this-session"', $page);
        self::assertStringContainsString('/assets/plugins/pdfjs/pdf.min.js', stripslashes($page));
        self::assertStringContainsString('/assets/plugins/pdfjs/pdf.worker.min.js', stripslashes($page));
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT test_type FROM track_qr_code_page'));
    }

    /** @return iterable<string, array{bool, string, string, string}> open, instance, page, unique ID */
    public static function visitors(): iterable
    {
        $page = '/vl/results/view.php';
        yield 'a report on the STS' => [true, 'remoteuser', $page, self::RANDOM_ID];
        yield 'a report on a lab server' => [false, 'vluser', $page, self::RANDOM_ID];
        yield 'an ID worked out from the sample code' => [false, 'remoteuser', $page, self::OLD_ID];
        yield 'an ID followed by more' => [false, 'remoteuser', $page, self::RANDOM_ID . "\n"];
        yield 'a wrong code' => [false, 'remoteuser', $page, ''];
        yield 'a Custom Test, whose report has no code' => [
            false, 'remoteuser', '/generic-tests/results/view.php', self::RANDOM_ID,
        ];
        yield 'the PDF page itself' => [false, 'remoteuser', '/vl/results/generate-result-pdf.php', self::RANDOM_ID];
        yield 'another page' => [false, 'remoteuser', '/vl/results/vl-print-results.php', self::RANDOM_ID];
    }

    #[RunInSeparateProcess]
    #[DataProvider('visitors')]
    public function testOnlyAReportsOwnCodeOpensWithoutASignIn(
        bool $open,
        string $instance,
        string $path,
        string $uniqueId
    ): void {
        $this->boot();
        $_SESSION = ['instance' => ['type' => $instance]];
        $code = $uniqueId === '' ? 'not-a-code' : CommonService::encryptViewQRCode($uniqueId);
        foreach (['GET', 'POST'] as $method) {
            $request = LegacyAppHarness::withPost([], $path)->withMethod($method)->withQueryParams(['q' => $code]);
            $page = new class implements RequestHandlerInterface {
                public int $reached = 0;

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    $this->reached++;
                    return new Response(200);
                }
            };
            (new AppAuthMiddleware(cli: false))->process($request, $page);

            self::assertSame($open ? 1 : 0, $page->reached, $method);
        }
    }

    /** The reader has no role. Only the page of a valid code gives way. */
    #[RunInSeparateProcess]
    public function testAReaderNeedsNoPrivilege(): void
    {
        $this->boot();
        $_SESSION = ['instance' => ['type' => 'remoteuser'], 'roleId' => 0, 'privileges' => []];
        // As for a request over the web. A command-line run is let through.
        $acl = new class (ContainerRegistry::get(UsersService::class)) extends AclMiddleware {
            #[Override]
            protected function isCli(): bool
            {
                return false;
            }
        };
        $page = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        AppRegistry::set('currentRequestURI', '/vl/results/view.php');

        $answer = $acl->process(self::request('vl', self::RANDOM_ID, 'GET'), $page);
        self::assertSame(200, $answer->getStatusCode());

        $this->expectException(SystemException::class);
        $acl->process(self::request('vl', self::OLD_ID, 'GET'), $page);
    }
}
