<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The "source of request" filter reads every sample once a day, and the samples
 * changed in the last day once an hour.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RequestSourceListTest extends TestCase
{
    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database('intelis_request_source_list_test'), [
            'r_sample_status', 'instruments', 'facility_details', 'batch_details', 'form_vl', 'form_eid',
            'global_config', 'system_config',
        ]);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $this->expire('all');
        $this->expire('recent');
        $this->addSample(1, 'vlsts', '2020-01-01 10:00:00');
        $this->addSample(2, null, '2020-01-01 10:00:00');
        $this->addSample(3, '', '2020-01-01 10:00:00');
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            $this->expire('all');
            $this->expire('recent');
            LegacyAppHarness::shutdown();
        }
    }

    public function testANewSourceShowsAfterTheHourWithoutReadingEverySample(): void
    {
        self::assertSame(['vlsts' => 'STS'], $this->sources());

        $this->addSample(4, 'api', date('Y-m-d H:i:s'));
        $this->addSample(5, 'dhis2', '2020-01-01 10:00:00');
        self::assertSame(['vlsts' => 'STS'], $this->sources(), 'kept for the hour');

        $this->expire('recent');
        self::assertSame(['vlsts' => 'STS', 'api' => 'API'], $this->sources(), 'only recent samples are read');

        $this->expire('all');
        $all = array_values($this->sources());
        self::assertEqualsCanonicalizing(['STS', 'API', 'DHIS2'], $all, 'the daily read finds the rest');
    }

    public function testOneSourceInTwoSpellingsIsListedOnce(): void
    {
        $this->addSample(4, 'api', '2020-01-01 10:00:00');
        $this->sources();
        $this->addSample(5, 'API', date('Y-m-d H:i:s'));
        $this->expire('recent');

        self::assertEqualsCanonicalizing(['STS', 'API'], array_values($this->sources()));
    }

    public function testEachTableHasItsOwnSources(): void
    {
        $this->sources();

        self::assertSame([], $this->service()->getSourcesOfTestRequests('form_eid', true));
        self::assertSame([['source_of_request' => 'vlsts']], $this->service()->getSourcesOfTestRequests('form_vl'));
    }

    /** @return array<string, string> */
    private function sources(): array
    {
        return $this->service()->getSourcesOfTestRequests('form_vl', true);
    }

    private function service(): CommonService
    {
        return ContainerRegistry::get(CommonService::class);
    }

    private function expire(string $which): void
    {
        foreach (['form_vl', 'form_eid'] as $table) {
            ContainerRegistry::get(FileCacheUtility::class)->delete("sources_of_test_requests_{$table}_$which");
        }
    }

    private function addSample(int $id, ?string $source, string $modified): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vl_sample_id' => $id, 'unique_id' => "u$id", 'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1,
            'result_status' => 6, 'source_of_request' => $source, 'last_modified_datetime' => $modified,
        ]);
    }
}
