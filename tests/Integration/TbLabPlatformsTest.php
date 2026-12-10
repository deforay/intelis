<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\FacilitiesService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A testing lab's TB platforms (microscopy, Xpert, LAM), picked on the facility
 * form and saved on the lab's TB row in testing_labs. The TB request and result
 * pages show only the platforms the lab has, and all of them when none are saved.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TbLabPlatformsTest extends TestCase
{
    private const DATABASE = 'intelis_tb_lab_platforms_test';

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
            'roles', 'user_details', 'system_config', 'global_config', 'geographical_divisions',
            'facility_details', 'testing_labs', 'health_facilities', 'lab_report_signatories', 'activity_log',
        ]);
        foreach ([5 => 'TB and VL lab', 6 => 'VL-only lab'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_code' => "LAB$id",
                'facility_type' => 2, 'status' => 'active', 'sts_token' => "token-$id",
            ]);
        }
        $saved = json_encode(['platforms' => ['xpert']]);
        $db->insert('testing_labs', ['test_type' => 'vl', 'facility_id' => 5, 'attributes' => $saved]);
        $db->insert('testing_labs', ['test_type' => 'tb', 'facility_id' => 5, 'attributes' => $saved]);
        $db->insert('testing_labs', ['test_type' => 'vl', 'facility_id' => 6, 'attributes' => $saved]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $post */
    private static function post(string $path, array $post): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'admin', 'userName' => 'Admin', 'roleId' => 1, 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    public function testALabGetsItsSavedTbPlatformsOrAllOfThem(): void
    {
        $facilities = ContainerRegistry::get(FacilitiesService::class);

        self::assertSame(['xpert'], $facilities->getTbPlatforms(5));
        self::assertSame(FacilitiesService::TB_PLATFORMS, $facilities->getTbPlatforms(6), 'the VL row does not count');
        self::assertSame(FacilitiesService::TB_PLATFORMS, $facilities->getTbPlatforms(0));
    }

    public function testOnlyKnownPickedPlatformsAreSaved(): void
    {
        self::assertSame(
            '{"platforms":["microscopy","lam"]}',
            FacilitiesService::tbPlatformAttributes(['lam', 'microscopy', 'other'])
        );
        self::assertNull(FacilitiesService::tbPlatformAttributes([]));
        self::assertNull(FacilitiesService::tbPlatformAttributes(null));
    }

    #[RunInSeparateProcess]
    public function testTheLabPickerAnswersWithTheLabsTbPlatforms(): void
    {
        self::assertSame(['xpert'], json_decode(self::post('/tb/requests/get-attributes-data.php', ['id' => '5'])));
    }

    #[RunInSeparateProcess]
    public function testTheLabPickerAnswersWithEveryPlatformForALabWithoutATbRow(): void
    {
        self::assertSame(
            FacilitiesService::TB_PLATFORMS,
            json_decode(self::post('/tb/requests/get-attributes-data.php', ['id' => '6']))
        );
    }

    #[RunInSeparateProcess]
    public function testEditingALabSavesThePickedPlatformsOnItsTbRow(): void
    {
        self::post('/facilities/edit-facility-helper.php', [
            'facilityId' => base64_encode('6'),
            'facilityName' => 'VL-only lab',
            'facilityCode' => 'LAB6',
            'facilityType' => '2',
            'testType' => ['vl', 'tb'],
            'availablePlatforms' => ['microscopy', 'lab-made-up'],
            'state' => '', 'district' => '', 'contactPerson' => '', 'testingPoints' => '',
            'headerText' => '', 'status' => 'active',
        ]);

        self::assertSame('Facility details updated successfully', $_SESSION['alertMsg'] ?? null);
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT test_type, attributes FROM testing_labs WHERE facility_id = 6 ORDER BY test_type'
        );
        self::assertSame(['tb', 'vl'], array_column($rows, 'test_type'));
        self::assertSame(['platforms' => ['microscopy']], json_decode((string) $rows[0]['attributes'], true));
        self::assertNull($rows[1]['attributes'], 'the VL row keeps no TB platforms');
    }
}
