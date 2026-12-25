<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REFERRED;

/**
 * The TB and Custom Tests referral edit pages, and the saves behind them, on a
 * cloud-LIS where one database holds every lab. The edit page loaded a referral
 * by the manifest code in its link with no lab check, so an operator could open
 * another lab's referral by changing ?code=. The saves take sample ids from the
 * post. Each now asks SampleAccessService whether the user may change every
 * sample, and refuses with a 403 before it shows or writes anything.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ReferralPageLabScopeTest extends TestCase
{
    private const DATABASE = 'intelis_referral_page_lab_scope_test';

    /** The operator's lab. */
    private const LAB = 5;

    private const OTHER_LAB = 6;

    private const RECEIVING_LAB = 7;

    private const NEW_RECEIVING_LAB = 8;

    private const CLINIC = 11;

    /** Test type => [table, primary key, edit page, save, update]. */
    private const MODULES = [
        'tb' => [
            'form_tb', 'tb_id', '/tb/results/edit-tb-referral.php',
            '/tb/results/save-tb-referral-helper.php', '/tb/results/update-tb-referral-helper.php',
        ],
        'generic-tests' => [
            'form_generic', 'sample_id', '/generic-tests/results/edit-generic-referral.php',
            '/generic-tests/results/save-generic-referral-helper.php',
            '/generic-tests/results/update-generic-referral-helper.php',
        ],
    ];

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
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'roles', 'user_details',
            'facility_details', 'geographical_divisions', 'testing_labs', 'r_sample_status',
            'form_tb', 'tb_tests', 'r_tb_sample_type', 'form_generic', 'r_test_types', 'specimen_manifests',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.80', ['specimen_manifests']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $statuses = [RECEIVED_AT_TESTING_LAB => 'Received', REFERRED => 'Referred', CANCELLED => 'Cancelled'];
        foreach ($statuses as $id => $name) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => $name, 'status' => 'active']);
        }
        foreach ([self::LAB, self::OTHER_LAB, self::RECEIVING_LAB, self::NEW_RECEIVING_LAB] as $lab) {
            $db->insert('facility_details', [
                'facility_id' => $lab, 'facility_name' => "Lab $lab", 'facility_type' => 2, 'status' => 'active',
            ]);
            foreach (array_keys(self::MODULES) as $testType) {
                $db->insert('testing_labs', ['test_type' => $testType, 'facility_id' => $lab]);
            }
        }
        $db->insert('facility_details', [
            'facility_id' => self::CLINIC, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        // An operator of lab 5, mapped to the clinic both labs' samples come from:
        // the facility check passes every sample here, so only the lab decides.
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Lab user', 'roleId' => 2, 'accessType' => 'testing-lab',
            'labId' => self::LAB, 'facilityMap' => (string) self::CLINIC,
            'instance' => ['type' => 'remoteuser'], 'instanceId' => 'test',
        ]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    /** A sample of $lab; referred by it to the receiving lab on $manifestCode when one is given. */
    private static function sample(string $testType, int $lab, ?string $manifestCode = null): int
    {
        [$table] = self::MODULES[$testType];
        $row = [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'facility_id' => self::CLINIC,
            'lab_id' => $lab,
            'result_status' => RECEIVED_AT_TESTING_LAB,
        ];
        if ($testType === 'generic-tests') {
            $row['request_created_by'] = "u$lab";
        }
        if ($manifestCode !== null) {
            $row = [
                'result_status' => REFERRED,
                'referred_by_lab_id' => $lab,
                'referred_to_lab_id' => self::RECEIVING_LAB,
                'referral_manifest_code' => $manifestCode,
                'reason_for_referral' => 'second opinion',
            ] + $row;
        }
        $db = LegacyAppHarness::db();
        self::assertNotFalse($db->insert($table, $row), "a $table row is seeded: " . $db->getLastError());
        return (int) $db->getInsertId();
    }

    /** @return array<string, mixed> */
    private static function row(string $testType, int $id): array
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $primaryKey = ?", [$id]);
    }

    /**
     * Runs a page. Returns the refusal it threw, or null when it ran to the end
     * or to its redirect, and what it printed.
     *
     * @return array{0: ?SystemException, 1: string}
     */
    private static function drive(ServerRequestInterface $request): array
    {
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        ob_start();
        try {
            $body = (string) $handler->handle($request)->getBody();
            return [null, (string) ob_get_clean() . $body];
        } catch (Throwable $e) {
            $printed = (string) ob_get_clean();
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return [null, $printed];
                }
            }
            if ($e instanceof SystemException) {
                return [$e, $printed];
            }
            throw $e;
        }
    }

    /** @return array{0: ?SystemException, 1: string} */
    private static function openEditPage(string $testType, string $manifestCode, int $lab): array
    {
        $_GET = ['id' => base64_encode((string) $lab), 'code' => base64_encode($manifestCode)];
        return self::drive(
            (new ServerRequestFactory())->createServerRequest('GET', self::MODULES[$testType][2])
                ->withQueryParams($_GET)
                ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1')
        );
    }

    /** Referring starts from this list, so a cancelled sample must not be in it. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testTheListToReferFromLeavesOutCancelledSamples(string $testType): void
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        $open = self::sample($testType, self::LAB);
        $cancelled = self::sample($testType, self::LAB);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE $table SET result_status = ? WHERE $primaryKey = ?",
            [CANCELLED, $cancelled]
        );

        [$refusal, $list] = self::drive(LegacyAppHarness::withPost([
            'type' => $testType, 'packageCode' => '', 'referralLabId' => (string) self::LAB,
            'labId' => (string) self::RECEIVING_LAB,
        ], "/$testType/results/get-referral-samples.php"));

        self::assertNull($refusal);
        preg_match_all('/<option value="(\d+)"/', $list, $listed);
        self::assertSame([(string) $open], $listed[1]);
    }

    /** @param list<int> $samples */
    private static function save(string $testType, array $samples, string $manifestCode): ?SystemException
    {
        return self::drive(LegacyAppHarness::withPost([
            'referralToLabId' => (string) self::RECEIVING_LAB,
            'referralSamples' => json_encode(array_map('strval', $samples)),
            'packageCode' => $manifestCode,
            'referralReason' => 'second opinion',
        ], self::MODULES[$testType][3]))[0];
    }

    /**
     * @param list<int> $samples
     * @return array{0: ?SystemException, 1: string}
     */
    private static function move(string $testType, array $samples): array
    {
        return self::drive(LegacyAppHarness::withPost([
            'newReferralLabId' => (string) self::NEW_RECEIVING_LAB,
            'sampleIds' => array_map('strval', $samples),
            'reasonForReferralLabChange' => 'closer lab',
        ], self::MODULES[$testType][4]));
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAnotherLabsReferralDoesNotOpen(string $testType): void
    {
        self::sample($testType, self::OTHER_LAB, 'REF-THEIRS');

        [$refusal, $printed] = self::openEditPage($testType, 'REF-THEIRS', self::OTHER_LAB);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden');
        self::assertSame('', $printed, 'the page shows nothing');
    }

    /** The check the edit page makes before it shows anything. */
    #[DataProvider('modules')]
    public function testTheOperatorsOwnReferralOpens(string $testType): void
    {
        self::sample($testType, self::LAB, 'REF-OURS');
        self::sample($testType, self::LAB, 'REF-OURS');

        ContainerRegistry::get(SampleAccessService::class)->assertCanChangeReferral($testType, 'REF-OURS');
        $this->addToAssertionCount(1);
    }

    /** One sample of another lab on the referral is enough to refuse it. */
    #[DataProvider('modules')]
    public function testAReferralWithAnotherLabsSampleOnItDoesNotOpen(string $testType): void
    {
        self::sample($testType, self::LAB, 'REF-MIXED');
        self::sample($testType, self::OTHER_LAB, 'REF-MIXED');

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        ContainerRegistry::get(SampleAccessService::class)->assertCanChangeReferral($testType, 'REF-MIXED');
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAnotherLabsSampleIsNotReferred(string $testType): void
    {
        $theirs = self::sample($testType, self::OTHER_LAB);
        $before = self::row($testType, $theirs);

        $refusal = self::save($testType, [$theirs], 'REF-NEW');

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $theirs), 'the sample is not changed');
        self::assertSame(0, (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM specimen_manifests WHERE manifest_code = 'REF-NEW'"
        )['n'], 'no manifest is written');
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testTheOperatorsOwnSampleIsReferred(string $testType): void
    {
        $own = self::sample($testType, self::LAB);

        self::assertNull(self::save($testType, [$own], 'REF-NEW'));

        $row = self::row($testType, $own);
        self::assertSame(REFERRED, (int) $row['result_status']);
        self::assertSame(self::RECEIVING_LAB, (int) $row['referred_to_lab_id']);
        self::assertSame('REF-NEW', $row['referral_manifest_code']);
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAnotherLabsReferralIsNotMoved(string $testType): void
    {
        $theirs = self::sample($testType, self::OTHER_LAB, 'REF-THEIRS');
        $before = self::row($testType, $theirs);

        [$refusal] = self::move($testType, [$theirs]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $theirs), 'the referral is not changed');
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testTheOperatorsOwnReferralIsMoved(string $testType): void
    {
        $own = self::sample($testType, self::LAB, 'REF-OURS');

        [$refusal, $printed] = self::move($testType, [$own]);

        self::assertNull($refusal);
        self::assertSame('success', json_decode($printed, true)['status'] ?? null, $printed);
        self::assertSame(self::NEW_RECEIVING_LAB, (int) self::row($testType, $own)['referred_to_lab_id']);
    }
}
