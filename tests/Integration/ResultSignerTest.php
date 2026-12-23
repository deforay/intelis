<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Whose name and signature a result's report carries: see UsersService::getResultSigner().
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run the database cases. Without them they are skipped.
 */
final class ResultSignerTest extends TestCase
{
    private const string DATABASE = 'intelis_result_signer_test';

    /** @return array<string, array{list<?string>, array{?string, string}}> what the result holds, and who signs */
    public static function signers(): array
    {
        $date = '2026-09-30 15:00:00';
        return [
            'the recorded signer' => [['5', 'A Signer', '2', $date], ['5', 'A Signer']],
            'the recorded signer, with no date' => [['5', 'A Signer', '2', null], ['5', 'A Signer']],
            'a recorded signer this server does not know' => [['99', null, '2', $date], ['99', '']],
            'no signer, with a date' => [[null, null, '2', $date], ['2', 'Usual Signer']],
            'an empty signer, with a date' => [['', null, '2', $date], ['2', 'Usual Signer']],
            'no signer and no date' => [[null, null, '2', null], [null, '']],
            'no signer and a zero date' => [[null, null, '2', '0000-00-00 00:00:00'], [null, '']],
            'no signer and no usual one' => [[null, null, null, $date], [null, '']],
        ];
    }

    /**
     * @param list<?string> $recorded
     * @param array{?string, string} $expected
     */
    #[RunInSeparateProcess]
    #[DataProvider('signers')]
    public function testTheUsualSignerSignsOnlyADatedResultWithNoSigner(array $recorded, array $expected): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        defined('UPLOAD_PATH') || define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details',
        ]);
        $db->insert('roles', ['role_id' => 1, 'role_name' => 'Approver', 'role_code' => 'AP', 'status' => 'active']);
        $db->insert('user_details', [
            'user_id' => '2', 'user_name' => 'Usual Signer', 'login_id' => 'usual', 'status' => 'active',
            'role_id' => 1,
        ]);

        self::assertSame($expected, ContainerRegistry::get(UsersService::class)->getResultSigner(...$recorded));
    }

    /** A form that prints without TCPDF never picks the instrument's signer itself. */
    public function testEveryFormAsksWhoSigned(): void
    {
        $checked = 0;
        foreach (glob(ROOT_PATH . '/app/{vl,eid}/results/pdf/result-pdf-*.php', GLOB_BRACE) ?: [] as $file) {
            // Without its comments, which name the method too
            $code = php_strip_whitespace($file);
            if (!str_contains($code, 'PdfRenderer')) {
                continue;
            }
            $checked++;
            self::assertStringContainsString('getResultSigner(', $code, basename($file));
            self::assertStringNotContainsString('getUserNameAndSignature(', $code, basename($file));
        }
        self::assertGreaterThanOrEqual(10, $checked);
    }
}
