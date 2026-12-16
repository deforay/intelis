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
 * POST /internal/site-options fills the province, district and contact
 * person on a request form after the user picks a facility. The facility
 * list it sends keeps quotes inside its attributes.
 *
 * The other cases are in SiteOptionsEndpointTest.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SiteInformationDropdownTest extends TestCase
{
    private const DATABASE = 'intelis_site_information_dropdown_test';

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
            'roles', 'user_details', 'system_config', 'global_config', 'geographical_divisions', 'facility_details',
            'health_facilities',
        ]);
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Clinician', 'role_code' => 'CLIN', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => 'u-contact', 'user_name' => "Dr O'Contact", 'login_id' => 'contact', 'role_id' => 2,
            'status' => 'active',
        ]);
        foreach ([7 => ['North', 0], 8 => ['North District', 7]] as $id => [$name, $parent]) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => $name, 'geo_parent' => $parent, 'geo_status' => 'active',
            ]);
        }
        $db->insert('facility_details', [
            'facility_id' => 3, 'facility_name' => 'Clinic Three', 'facility_type' => 1, 'status' => 'active',
            'facility_state_id' => 7, 'facility_state' => 'North', 'facility_district_id' => 8,
            'contact_person' => 'u-contact', 'facility_code' => "C3' onclick='x",
        ]);
        $db->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 3]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param array<string, string> $post
     */
    private static function ask(array $post, ?string $facilityMap = null): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'admin', 'userName' => 'Admin', 'roleId' => 1, 'instance' => ['type' => 'vluser'],
            'csrf_token' => 'csrf-token-for-tests',
        ] + ($facilityMap === null ? [] : ['facilityMap' => $facilityMap]));
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://localhost/internal/site-options')
            ->withParsedBody($post)
            ->withHeader('Host', 'localhost')
            ->withHeader('Origin', 'http://localhost')
            ->withHeader('X-CSRF-Token', 'csrf-token-for-tests');

        $response = WebApp::create(new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                TestCase::fail('A path under /internal reached the page route.');
            }
        })->handle($request);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (string) $response->getBody();
    }

    private static function pick(string $facilityId, ?string $facilityMap = null): string
    {
        return self::ask(['cName' => $facilityId], $facilityMap);
    }

    #[RunInSeparateProcess]
    public function testPickingAFacilityFillsItsPlaceAndContactPerson(): void
    {
        [$provinces, $districts, $contact] = explode('###', self::pick('3'));

        self::assertMatchesRegularExpression('/<option[^>]*selected[^>]*>\s*North\s*</', $provinces);
        self::assertMatchesRegularExpression('/<option[^>]*selected[^>]*>\s*North District\s*</', $districts);
        self::assertSame("Dr O'Contact", $contact);
    }

    #[RunInSeparateProcess]
    public function testAUserMappedToTheFacilityGetsItsContactPerson(): void
    {
        [, , $contact] = explode('###', self::pick('3', '1,3'));

        self::assertSame("Dr O'Contact", $contact);
    }

    #[RunInSeparateProcess]
    public function testAUserNotMappedToTheFacilityGetsNothingFromIt(): void
    {
        [$provinces, , $contact] = explode('###', self::pick('3', '1,2'));

        self::assertSame('', $contact);
        self::assertDoesNotMatchRegularExpression('/selected/', $provinces);
    }

    #[RunInSeparateProcess]
    public function testTheFacilityListKeepsQuotesInsideItsAttributes(): void
    {
        [$facilities] = explode('###', self::ask(['pName' => 'North', 'testType' => 'vl']));

        self::assertStringContainsString("data-code='C3&#039; onclick=&#039;x'", $facilities);
        self::assertStringContainsString("data-contact-person='Dr O&#039;Contact'", $facilities);
        self::assertStringNotContainsString("onclick='x", $facilities);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownFacilityAnswersWithEmptyParts(): void
    {
        [, , $contact] = explode('###', self::pick('999'));

        self::assertSame('', $contact);
    }
}
