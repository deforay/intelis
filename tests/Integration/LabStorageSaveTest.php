<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\StorageService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Add Lab Storage and Edit Lab Storage (StorageService::saveLabStorage()). A new
 * storage belongs to the lab the session works as, never to a lab the request
 * names. An edit keeps the storage's lab. A cloud-LIS operator saves only their
 * own lab's storage.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabStorageSaveTest extends TestCase
{
    private const DATABASE = 'intelis_lab_storage_save_test';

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
            'system_config', 'global_config', 'facility_details', 'lab_storage',
        ]);
        foreach ([11 => 'Lab Eleven', 12 => 'Lab Twelve'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_type' => 2, 'status' => 'active',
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
    private function storage(string $code): ?array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM lab_storage WHERE storage_code = ?', [$code]) ?: null;
    }

    /** A user of the lab install for lab 11. */
    private function signInAtLab(): StorageService
    {
        LegacyAppHarness::withSession(['instance' => ['labId' => 11]]);

        return ContainerRegistry::get(StorageService::class);
    }

    /** A cloud-LIS operator of lab 11: a testing-lab user on the STS, not an admin. */
    private function signInAsCloudLisOperator(?int $labId = 11): StorageService
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        LegacyAppHarness::withSession([
            'roleId' => 2, 'accessType' => 'testing-lab', 'labId' => $labId,
            'instance' => ['type' => 'remoteuser', 'labId' => 12],
        ]);

        return ContainerRegistry::get(StorageService::class);
    }

    public function testANewStorageBelongsToThisLabWhateverTheRequestNames(): void
    {
        self::assertTrue((bool) $this->signInAtLab()->saveLabStorage([
            'storageCode' => 'FRZ-1', 'labId' => '12', 'storageStatus' => 'active',
        ]));

        self::assertSame(11, (int) $this->storage('FRZ-1')['lab_id']);
    }

    public function testWithoutALabNoStorageIsSaved(): void
    {
        LegacyAppHarness::withSession(['instance' => ['labId' => null]]);

        self::assertFalse(ContainerRegistry::get(StorageService::class)->saveLabStorage([
            'storageCode' => 'FRZ-2', 'storageStatus' => 'active',
        ]));
        self::assertNull($this->storage('FRZ-2'));
    }

    public function testAnEditKeepsTheStoragesLab(): void
    {
        $service = $this->signInAtLab();
        $service->saveLabStorage(['storageCode' => 'FRZ-3', 'storageStatus' => 'active']);
        $id = $this->storage('FRZ-3')['storage_id'];

        $service->saveLabStorage([
            'storageId' => base64_encode((string) $id), 'storageCode' => 'FRZ-3B', 'labId' => '12',
            'storageStatus' => 'inactive',
        ]);

        $row = $this->storage('FRZ-3B');
        self::assertSame($id, $row['storage_id']);
        self::assertSame(11, (int) $row['lab_id']);
        self::assertSame('inactive', $row['storage_status']);
    }

    public function testTheStorageListHoldsActiveStorageByCode(): void
    {
        $service = $this->signInAtLab();
        foreach (['FRZ-B' => 'active', 'FRZ-A' => 'active', 'FRZ-OFF' => 'inactive'] as $code => $status) {
            $service->saveLabStorage(['storageCode' => $code, 'storageStatus' => $status]);
        }

        self::assertSame(['FRZ-A', 'FRZ-B'], array_values($service->getLabStorage()));
    }

    public function testACloudLisOperatorsNewStorageBelongsToTheirOwnLab(): void
    {
        $this->signInAsCloudLisOperator()->saveLabStorage([
            'storageCode' => 'FRZ-4', 'labId' => '12', 'storageStatus' => 'active',
        ]);

        self::assertSame(11, (int) $this->storage('FRZ-4')['lab_id']);
    }

    public function testACloudLisOperatorWithoutALabSavesNoStorage(): void
    {
        self::assertFalse($this->signInAsCloudLisOperator(null)->saveLabStorage([
            'storageCode' => 'FRZ-5', 'storageStatus' => 'active',
        ]));
        self::assertNull($this->storage('FRZ-5'), "the install's lab is not the operator's");
    }

    public function testACloudLisOperatorCannotEditAnotherLabsStorage(): void
    {
        LegacyAppHarness::db()->insert('lab_storage', [
            'storage_id' => 'other-lab', 'storage_code' => 'FRZ-12', 'lab_id' => 12, 'storage_status' => 'active',
        ]);
        $service = $this->signInAsCloudLisOperator();

        self::assertFalse($service->saveLabStorage([
            'storageId' => base64_encode('other-lab'), 'storageCode' => 'FRZ-TAKEN', 'storageStatus' => 'inactive',
        ]));

        $row = $this->storage('FRZ-12');
        self::assertSame(12, (int) $row['lab_id']);
        self::assertSame('active', $row['storage_status']);
    }

    public function testACloudLisOperatorEditsTheirOwnLabsStorage(): void
    {
        LegacyAppHarness::db()->insert('lab_storage', [
            'storage_id' => 'own-lab', 'storage_code' => 'FRZ-11', 'lab_id' => 11, 'storage_status' => 'active',
        ]);

        self::assertTrue((bool) $this->signInAsCloudLisOperator()->saveLabStorage([
            'storageId' => base64_encode('own-lab'), 'storageCode' => 'FRZ-11', 'labId' => '12',
            'storageStatus' => 'inactive',
        ]));

        $row = $this->storage('FRZ-11');
        self::assertSame(11, (int) $row['lab_id']);
        self::assertSame('inactive', $row['storage_status']);
    }
}
