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
 * An instrument keeps the text it is saved with.
 *
 * Its low-VL result text is plain text, and "<LDL" was saved empty. Its result
 * note comes from a rich-text editor and is printed as HTML on the result PDF:
 * its formatting was stripped on every save. The note now keeps the editor's
 * formatting and loses only other tags.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InstrumentTextKeptTest extends TestCase
{
    private const DATABASE = 'intelis_instrument_text_kept_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'activity_log',
            'instruments', 'instrument_machines', 'instrument_controls',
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

    #[RunInSeparateProcess]
    public function testTheTextAnInstrumentIsSavedWithIsKept(): void
    {
        $request = LegacyAppHarness::withPost([
            'configurationName' => 'Analyzer 1',
            'configurationFile' => 'abbott.php',
            'testingLab' => '5',
            'maxNOfSamplesInBatch' => '94',
            'lowVlResultText' => '<LDL',
            'additionalText' => '<p onclick="x()"><b>Note</b> &lt;LDL</p><script>alert(1)</script>',
        ], '/instruments/add-instrument-helper.php');
        try {
            (new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class)))
                ->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    break;
                }
            }
            if (!$cause instanceof RedirectException) {
                throw $e;
            }
        }

        $saved = LegacyAppHarness::db()->rawQueryOne(
            "SELECT low_vl_result_text, additional_text FROM instruments WHERE machine_name = 'Analyzer 1'"
        );
        self::assertSame('&lt;LDL', $saved['low_vl_result_text'], 'stored as typed, not emptied');
        self::assertSame('<p><b>Note</b> &lt;LDL</p>', $saved['additional_text']);
    }
}
