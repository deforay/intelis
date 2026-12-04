<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * An analyzer result finds its instrument whether the machine name comes back as
 * typed or as stored.
 *
 * Instrument names are stored HTML-encoded. The LIS API lists them decoded, and
 * the interfacing tool sends that name back as the machine name, so "A & B" has
 * to find the instrument stored as "A &amp; B". Older setups still send the
 * encoded name, which must keep working.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfacingInstrumentNameTest extends TestCase
{
    private const DATABASE = 'intelis_interfacing_instrument_name_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'global_config', 'instruments', 'instrument_machines',
        ]);

        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO instruments (instrument_id, machine_name, lab_id, max_no_of_samples_in_a_batch)
             VALUES ('INS-1', 'A &amp; B', 1, 96), ('INS-2', 'Analyzer 2', 1, 96)"
        );
        $db->rawQuery(
            "INSERT INTO instrument_machines (instrument_id, config_machine_name)
             VALUES ('INS-2', 'C &lt;1&gt; D')"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function find(mixed $machineName): ?string
    {
        $method = new ReflectionMethod(InterfacingService::class, 'findInstrument');
        $instrument = $method->invoke(ContainerRegistry::get(InterfacingService::class), $machineName);

        return $instrument['instrument_id'] ?? null;
    }

    #[RunInSeparateProcess]
    public function testAnInstrumentIsFoundByItsNameAsTypedOrAsStored(): void
    {
        self::assertSame('INS-1', $this->find('A & B'), 'the decoded name the LIS API hands out');
        self::assertSame('INS-1', $this->find('A &amp; B'), 'the stored name older setups send');
    }

    #[RunInSeparateProcess]
    public function testAMachineAliasIsFoundByItsNameAsTypedOrAsStored(): void
    {
        self::assertSame('INS-2', $this->find('C <1> D'));
        self::assertSame('INS-2', $this->find('C &lt;1&gt; D'));
    }

    #[RunInSeparateProcess]
    public function testAnUnknownOrMissingNameFindsNothing(): void
    {
        self::assertNull($this->find('A &amp;amp; B'));
        self::assertNull($this->find(null));
    }
}
