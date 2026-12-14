<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * Saving an instrument saves its own machines. The edit form posts each
 * machine's id, so a posted id that belongs to another instrument must not
 * rename that instrument's machine.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentMachineScopeTest extends TestCase
{
    private const DATABASE = 'intelis_instrument_machine_scope_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'activity_log',
            'instruments', 'instrument_machines', 'instrument_controls',
        ]);
        foreach (['inst-a' => 'Analyzer A', 'inst-b' => 'Analyzer B'] as $id => $name) {
            $db->insert('instruments', [
                'instrument_id' => $id, 'machine_name' => $name, 'max_no_of_samples_in_a_batch' => 94,
                'status' => 'active',
            ]);
        }
        $db->insert('instrument_machines', [
            'config_machine_id' => 1, 'instrument_id' => 'inst-a', 'config_machine_name' => 'A machine',
        ]);
        $db->insert('instrument_machines', [
            'config_machine_id' => 2, 'instrument_id' => 'inst-b', 'config_machine_name' => 'B machine',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u1', 'roleId' => 1, 'userName' => 'Admin']);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function saveInstrumentA(int $machineId): void
    {
        $request = LegacyAppHarness::withPost([
            'configId' => base64_encode('inst-a'),
            'configurationName' => 'Analyzer A',
            'testingLab' => '5',
            'maxNOfSamplesInBatch' => '94',
            'status' => 'active',
            'configMachineName' => ['Renamed'],
            'configMachineId' => [(string) $machineId],
            'latitude' => [''],
            'longitude' => [''],
        ], '/instruments/edit-instrument-helper.php');
        try {
            (new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class)))
                ->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return;
                }
            }
            throw $e;
        }
    }

    private static function machineName(int $machineId): string
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT config_machine_name FROM instrument_machines WHERE config_machine_id = ?',
            [$machineId]
        );
        return (string) $row['config_machine_name'];
    }

    #[RunInSeparateProcess]
    public function testAnInstrumentRenamesItsOwnMachine(): void
    {
        self::saveInstrumentA(1);

        self::assertSame('Renamed', self::machineName(1));
        self::assertSame('B machine', self::machineName(2));
    }

    #[RunInSeparateProcess]
    public function testAnotherInstrumentsMachineIdRenamesNothing(): void
    {
        self::saveInstrumentA(2);

        self::assertSame('B machine', self::machineName(2));
        self::assertSame('A machine', self::machineName(1));
    }
}
