<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Http\WebApp;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * POST /internal/sample-types fills the sample type drop-down of the request
 * and result pages with the sample types one testing lab accepts. It replaced
 * /includes/get-sample-type.php.
 *
 * The facility form saves each lab's choice as a comma-separated list in
 * facility_attributes. The list is data, so it must never become SQL.
 *
 * The requests go through the same routes and guard public/index.php uses.
 *
 * Every test runs in its own process.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleTypesEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_sample_types_endpoint_test';

    private const CSRF = 'csrf-token-for-tests';

    /** A value that must never come back out of the endpoint. */
    private const SECRET = 'secret-password-hash';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'facility_details',
            'r_vl_sample_type', 'r_eid_sample_type',
        ]);
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => 'u1', 'user_name' => 'Tester', 'login_id' => 'tester',
            'password' => self::SECRET, 'role_id' => 2, 'status' => 'active',
        ]);
        $types = [1 => 'active', 2 => 'active', 3 => 'active', 4 => 'inactive'];
        foreach ($types as $id => $status) {
            $db->insert('r_vl_sample_type', [
                'sample_id' => $id, 'sample_name' => "Sample type $id", 'status' => $status,
            ]);
        }
        $db->insert('r_vl_sample_type', [
            'sample_id' => 5, 'sample_name' => '<b>DBS</b> & "plasma"', 'status' => 'active',
        ]);
        $db->insert('r_eid_sample_type', [
            'sample_id' => 1, 'sample_name' => 'Dried blood spot', 'status' => 'active',
        ]);
        $db->insert('r_eid_sample_type', [
            'sample_id' => 2, 'sample_name' => 'Whole blood', 'status' => 'active',
        ]);
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'roleId' => 2, 'privileges' => [], 'csrf_token' => self::CSRF,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function addLab(int $id, mixed $lists): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => $id, 'facility_name' => "Lab $id", 'facility_type' => 2,
            'status' => 'active', 'vlsm_instance_id' => 'test',
            'facility_attributes' => json_encode(['sampleType' => $lists]),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers replace the same-origin and CSRF headers a page sends
     * @return array{code: int, body: string}
     */
    private function post(array $body, array $headers = []): array
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/internal/sample-types')
            ->withParsedBody($body);
        $headers += [
            'Host' => 'localhost',
            'Origin' => 'http://localhost',
            'X-CSRF-Token' => self::CSRF,
            'X-Requested-With' => 'XMLHttpRequest',
        ];
        foreach ($headers as $name => $value) {
            $request = $value === '' ? $request->withoutHeader($name) : $request->withHeader($name, $value);
        }

        $response = WebApp::create(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                TestCase::fail('A path under /internal reached the page route.');
            }
        })->handle($request);

        return ['code' => $response->getStatusCode(), 'body' => (string) $response->getBody()];
    }

    /**
     * @param array<string, mixed> $body
     * @return list<int> the sample ids offered
     */
    private function offered(array $body): array
    {
        $result = $this->post($body);
        self::assertSame(200, $result['code'], $result['body']);
        preg_match_all('/<option value="(\d+)"/', $result['body'], $matches);
        $ids = array_map('intval', $matches[1]);
        sort($ids);
        return $ids;
    }

    #[RunInSeparateProcess]
    public function testItOffersOnlyTheLabsActiveSampleTypes(): void
    {
        self::addLab(1, ['vl' => '1,3,4']);
        self::addLab(2, ['vl' => '2']);

        self::assertSame([1, 3], $this->offered(['facilityId' => '1', 'testType' => 'vl']));
    }

    #[RunInSeparateProcess]
    public function testItReadsTheTableAndListOfTheTestTypeAsked(): void
    {
        self::addLab(1, ['vl' => '2', 'eid' => '1']);

        $body = $this->post(['facilityId' => '1', 'testType' => 'eid'])['body'];

        self::assertStringContainsString('Dried blood spot', $body);
        self::assertStringNotContainsString('Whole blood', $body);
        self::assertStringNotContainsString('Sample type', $body);
    }

    #[RunInSeparateProcess]
    public function testASavedListCarryingSqlOffersNothing(): void
    {
        self::addLab(1, ['vl' => '1) OR (1=1']);

        self::assertSame([], $this->offered(['facilityId' => '1', 'testType' => 'vl']));
    }

    #[RunInSeparateProcess]
    public function testAListSavedAsAnythingButTextOffersNothing(): void
    {
        $damaged = [
            ['vl' => [1, 3]], ['vl' => ['ids' => '1']], ['vl' => false], ['vl' => true],
            ['vl' => 3], ['vl' => null], 'vl', null, [1, 3], ['1,3'],
        ];
        foreach ($damaged as $i => $lists) {
            self::addLab($i + 1, $lists);
            $offered = $this->offered(['facilityId' => (string) ($i + 1), 'testType' => 'vl']);
            self::assertSame([], $offered, json_encode($lists));
        }
    }

    #[RunInSeparateProcess]
    public function testALabWithNoListForTheTestTypeOffersEveryActiveSampleType(): void
    {
        self::addLab(1, ['eid' => '7']);
        // No lists at all: PHP saves the empty map as []
        self::addLab(2, []);

        self::assertSame([1, 2, 3, 5], $this->offered(['facilityId' => '1', 'testType' => 'vl']));
        self::assertSame([1, 2, 3, 5], $this->offered(['facilityId' => '2', 'testType' => 'vl']));
    }

    #[RunInSeparateProcess]
    public function testTheAskedSampleTypeIsSelected(): void
    {
        self::addLab(1, ['vl' => '1,3']);

        $body = $this->post(['facilityId' => '1', 'testType' => 'vl', 'sampleId' => '3'])['body'];

        self::assertStringContainsString('<option value="3" selected="selected">', $body);
        self::assertStringContainsString('<option value="1">', $body);
        self::assertStringStartsWith('<option value="">', $body);
    }

    #[RunInSeparateProcess]
    public function testASampleTypeNameIsEscaped(): void
    {
        self::addLab(1, ['vl' => '5']);

        $body = $this->post(['facilityId' => '1', 'testType' => 'vl'])['body'];

        self::assertStringContainsString('&lt;b&gt;DBS&lt;/b&gt; &amp; &quot;plasma&quot;', $body);
        self::assertStringNotContainsString('<b>', $body);
    }

    #[RunInSeparateProcess]
    public function testUnknownTestTypesAreRefused(): void
    {
        self::addLab(1, []);
        foreach (
            [
                '', 'recency', 'generic-tests', 'vl_sample_type',
                "vl_sample_type UNION SELECT 9, password, 'active', NULL, 0 FROM user_details #",
                ['vl'],
            ] as $testType
        ) {
            $result = $this->post(['facilityId' => '1', 'testType' => $testType]);
            self::assertSame(400, $result['code'], json_encode($testType));
            self::assertStringNotContainsString(self::SECRET, $result['body']);
            self::assertStringNotContainsString('Sample type', $result['body']);
        }
    }

    #[RunInSeparateProcess]
    public function testAUserWhoMustChangeTheirPasswordIsRefused(): void
    {
        self::addLab(1, []);
        $_SESSION['forcePasswordReset'] = 1;

        self::assertSame(403, $this->post(['facilityId' => '1', 'testType' => 'vl'])['code']);
    }

    #[RunInSeparateProcess]
    public function testARequestWithoutTheTokenOrFromAnotherSiteIsRefused(): void
    {
        self::addLab(1, []);

        $noToken = $this->post(['facilityId' => '1', 'testType' => 'vl'], ['X-CSRF-Token' => '']);
        $otherSite = $this->post(['facilityId' => '1', 'testType' => 'vl'], ['Origin' => 'http://evil.test']);

        self::assertSame(403, $noToken['code']);
        self::assertSame(403, $otherSite['code']);
        self::assertStringNotContainsString('Sample type', $noToken['body'] . $otherSite['body']);
    }
}
