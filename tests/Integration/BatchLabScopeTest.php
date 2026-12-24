<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * Batches: a batch with another lab's sample cannot be saved, edited, deleted, printed or
 * reordered, and the batch list leaves it out.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BatchLabScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_batch_lab_scope_test';
    }

    private static function batch(string $testType, int ...$sampleIds): int
    {
        [$table, $primaryKey] = self::MODULES[$testType];
        $db = LegacyAppHarness::db();
        $db->insert('batch_details', [
            'machine' => '1', 'batch_code' => 'B-' . bin2hex(random_bytes(3)), 'test_type' => $testType,
            'position_type' => 'numeric', 'request_created_datetime' => '2026-09-25 09:00:00',
        ]);
        $batchId = (int) $db->getInsertId();
        foreach ($sampleIds as $id) {
            $db->rawQuery("UPDATE $table SET sample_batch_id = ? WHERE $primaryKey = ?", [$batchId, $id]);
        }
        return $batchId;
    }

    /** @return array<string, string> */
    private static function batchPost(string $code, int ...$sampleIds): array
    {
        return [
            'type' => 'vl', 'batchCode' => $code, 'batchCodeKey' => '1', 'positions' => 'numeric',
            'platform' => '1', 'machine' => '1', 'labAssignedBatchCode' => '',
            'batchedSamples' => json_encode(array_map(strval(...), $sampleIds)),
        ];
    }

    /** Editing a batch empties and refills it: another lab's batch is refused. */
    #[RunInSeparateProcess]
    public function testABatchSaveRefusesAnotherLabsBatch(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        $own = self::seed('vl', self::LAB);
        self::signIn();

        $batchBefore = LegacyAppHarness::db()->rawQueryOne(
            'SELECT * FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        $post = ['batchId' => (string) $batchId] + self::batchPost('B-1', $own);
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertSame(403, $refusal?->getCode());
        $batchAfter = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($batchBefore, $batchAfter, 'their batch is not renamed');
        $theirBatch = (int) self::row('vl', $theirs)['sample_batch_id'];
        self::assertSame($batchId, $theirBatch, 'their sample stays in their batch');
        self::assertNull(self::row('vl', $own)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testANewBatchRefusesAnotherLabsSample(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        self::signIn();

        $refusal = self::drive('/batch/save-batch-helper.php', self::batchPost('B-NEW', $own, $theirs));

        self::assertSame(403, $refusal?->getCode());
        self::assertNull(self::row('vl', $theirs)['sample_batch_id']);
        self::assertNull(self::row('vl', $own)['sample_batch_id'], 'the own sample is not batched either');
        $batches = LegacyAppHarness::db()->rawQuery('SELECT batch_id FROM batch_details');
        self::assertSame([], $batches, 'no batch is made');
    }

    #[RunInSeparateProcess]
    public function testANewBatchOfTheOperatorsOwnSamplesIsSaved(): void
    {
        $first = self::seed('vl', self::LAB);
        $second = self::seed('vl', self::LAB);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-helper.php', self::batchPost('B-OWN', $first, $second)));

        $batch = LegacyAppHarness::db()->rawQueryOne("SELECT batch_id FROM batch_details WHERE batch_code = 'B-OWN'");
        $batchId = (int) $batch['batch_id'];
        self::assertGreaterThan(0, $batchId);
        self::assertSame($batchId, (int) self::row('vl', $first)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $second)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testEditingTheOperatorsOwnBatchRefillsIt(): void
    {
        $kept = self::seed('vl', self::LAB);
        $dropped = self::seed('vl', self::LAB);
        $added = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $kept, $dropped);
        self::signIn();

        $post = ['batchId' => (string) $batchId] + self::batchPost('B-1', $kept, $added);
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertNull($refusal);
        self::assertSame($batchId, (int) self::row('vl', $kept)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $added)['sample_batch_id']);
        self::assertNull(self::row('vl', $dropped)['sample_batch_id']);
    }

    /**
     * A batch can hold a sample a second lab may see: one referred to it, or one
     * with no lab yet. That lab still may not change the batch, or it could
     * rename it, move its positions and pools, and take the first lab's samples out.
     */
    #[RunInSeparateProcess]
    public function testEditingAMixedBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $theirs, $own);
        $batchBefore = LegacyAppHarness::db()->rawQueryOne(
            'SELECT * FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::signIn();

        $post = ['batchId' => (string) $batchId] + self::batchPost('B-RENAMED');
        $refusal = self::drive('/batch/save-batch-helper.php', $post);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $own)['sample_batch_id']);
        $batchAfter = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($batchBefore, $batchAfter, 'the batch is not renamed');
    }

    /** A posted sort order can name any sample id: the position page shows only the user's. */
    public function testTheLabelOrderShowsOnlyTheUsersSamples(): void
    {
        $own = self::seed('vl', self::LAB, ['patient_art_no' => 'OWN-ART']);
        $theirs = self::seed('vl', self::OTHER_LAB, ['patient_art_no' => 'THEIR-ART']);
        $batchService = ContainerRegistry::get(\App\Services\BatchService::class);
        // Both labs' rows are handed in: the user's ids alone decide what is shown.
        $db = LegacyAppHarness::db();
        $db->whereIn('vl_sample_id', [$own, $theirs]);
        $db->update('form_vl', ['sample_batch_id' => '4242']);
        $samples = $batchService->getSamplesByBatchId(
            'form_vl',
            'vl_sample_id',
            'patient_art_no',
            '4242',
            'sample_code asc'
        );
        self::assertCount(2, $samples);

        $content = $batchService->generateLabelOrderContent(
            ['label_order' => json_encode(["s_$own", "s_$theirs"])],
            [],
            $samples,
            count($samples),
            'vl_sample_id',
            'patient_art_no',
            'form_vl',
            'vl',
            [$own]
        );

        self::assertStringContainsString('OWN-ART', $content['content']);
        self::assertStringNotContainsString('THEIR-ART', $content['content'], "another lab's patient id stays unseen");
        self::assertSame(["s_$own"], $content['displayOrder']);
    }

    /**
     * The edit page highlights the next sample after each move, and posted it as
     * unbatchedSamples. The save put it in the batch, though nobody chose it.
     */
    #[RunInSeparateProcess]
    public function testAnEditTakesOnlyTheChosenSamples(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $kept = self::seed('vl', self::LAB);
        $added = self::seed('vl', self::LAB);
        $highlighted = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $kept);
        self::signIn();

        $post = ['batchId' => (string) $batchId, 'unbatchedSamples' => [(string) $highlighted, (string) $theirs]]
            + self::batchPost('B-1', $kept, $added);
        self::assertNull(self::drive('/batch/save-batch-helper.php', $post));

        self::assertSame($batchId, (int) self::row('vl', $kept)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $added)['sample_batch_id']);
        self::assertNull(self::row('vl', $highlighted)['sample_batch_id']);
        self::assertNull(self::row('vl', $theirs)['sample_batch_id']);
    }

    /** The page never sends an empty list, so an edit without a whole list changes nothing. */
    #[RunInSeparateProcess]
    #[TestWith([null])]
    #[TestWith(['[]'])]
    #[TestWith(['["1"'])]
    public function testAnEditWithoutAWholeListKeepsTheBatch(?string $posted): void
    {
        $kept = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $kept);
        self::signIn();

        $post = array_filter(['batchId' => (string) $batchId, 'batchedSamples' => $posted] + self::batchPost('B-9'));
        self::assertSame(400, self::drive('/batch/save-batch-helper.php', $post)?->getCode());

        self::assertSame($batchId, (int) self::row('vl', $kept)['sample_batch_id']);
    }

    /** The list page puts these options in the select: the text of a sample is never HTML. */
    #[RunInSeparateProcess]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testTheSampleListHasTheFreeSamplesOfTheLab(bool $isEdit): void
    {
        $free = self::seed('vl', self::LAB, ['patient_art_no' => '"><img src=x onerror=alert(1)>']);
        $theirs = self::seed('vl', self::OTHER_LAB);
        $inBatch = self::seed('vl', self::LAB);
        $inOtherBatch = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $inBatch);
        self::batch('vl', $inOtherBatch);
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_vl SET result = NULL, result_status = ?, is_sample_rejected = NULL',
            [\SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB]
        );
        self::signIn();

        $request = LegacyAppHarness::withPost(
            ['type' => 'vl', 'sortBy' => 'sampleCode', 'sortType' => 'asc']
                + ($isEdit ? ['batchId' => (string) $batchId] : []),
            '/batch/get-samples-batch.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $html = (string) $handler->handle($request)->getBody();

        self::assertSame(1, substr_count($html, '<option '), $html);
        self::assertStringContainsString("<option value=\"$free\">", $html);
        self::assertStringNotContainsString("value=\"$theirs\"", $html);
        self::assertStringNotContainsString('<img', $html);
    }

    /** Deleting takes every sample out of the batch: a batch with another lab's sample is refused. */
    #[RunInSeparateProcess]
    public function testDeletingAMixedBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $theirs, $own);
        self::signIn();

        $refusal = self::drive('/batch/delete-batch.php', ['type' => 'vl', 'id' => base64_encode((string) $batchId)]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame($batchId, (int) self::row('vl', $own)['sample_batch_id']);
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testDeletingTheOperatorsOwnBatchGoesThrough(): void
    {
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        $post = ['type' => 'vl', 'id' => base64_encode((string) $batchId)];
        self::assertNull(self::drive('/batch/delete-batch.php', $post));

        self::assertNull(self::row('vl', $own)['sample_batch_id']);
        $batch = LegacyAppHarness::db()->rawQueryOne(
            'SELECT 1 AS found FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertNull($batch, 'the batch is deleted');
    }

    /** @return iterable<string, array{string}> */
    public static function batchPdfs(): iterable
    {
        yield 'worksheet' => ['/batch/generate-batch-pdf.php'];
        yield 'compact worksheet' => ['/batch/generate-compact-batch-pdf.php'];
    }

    /** Printing marks a batch, and a TB batch's pools, as printed: another lab's is refused. */
    #[RunInSeparateProcess]
    #[DataProvider('batchPdfs')]
    public function testABatchPdfRefusesAnotherLabsBatch(string $page): void
    {
        $batchId = self::batch('vl', self::seed('vl', self::OTHER_LAB));
        $before = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::signIn();
        $_GET = ['type' => 'vl', 'id' => (new \Sqids\Sqids())->encode([$batchId])];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page)->withQueryParams($_GET)
            ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        try {
            $handler->handle($request);
            self::fail('the worksheet printed another lab\'s batch');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode(), $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
        }
        $after = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($before, $after, 'the batch is not marked printed');
    }

    #[RunInSeparateProcess]
    public function testDeletingAnotherLabsBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        self::signIn();

        $refusal = self::drive('/batch/delete-batch.php', ['type' => 'vl', 'id' => base64_encode((string) $batchId)]);

        self::assertSame(403, $refusal?->getCode());
        $batch = LegacyAppHarness::db()->rawQueryOne(
            'SELECT 1 AS found FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertNotNull($batch, 'the batch is not deleted');
        self::assertSame($batchId, (int) self::row('vl', $theirs)['sample_batch_id']);
    }

    #[RunInSeparateProcess]
    public function testSavingThePositionsOfAnotherLabsBatchIsRefused(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $theirs);
        $before = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::signIn();

        $refusal = self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'sortOrders' => "s_$theirs", 'positions' => 'numeric',
        ]);

        self::assertSame(403, $refusal?->getCode());
        $after = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM batch_details WHERE batch_id = ?', [$batchId]);
        self::assertEquals($before, $after, 'the batch is not changed');
    }

    /** @return iterable<string, array{string}> */
    public static function batchPages(): iterable
    {
        yield 'edit' => ['/batch/edit-batch.php'];
        yield 'edit positions' => ['/batch/edit-batch-position.php'];
        yield 'add positions' => ['/batch/add-batch-position.php'];
    }

    /** The batch pages open a batch by the id in the link: another lab's is refused. */
    #[RunInSeparateProcess]
    #[DataProvider('batchPages')]
    public function testABatchPageRefusesAnotherLabsBatch(string $page): void
    {
        $batchId = self::batch('vl', self::seed('vl', self::OTHER_LAB));
        self::signIn();
        $_GET = ['type' => 'vl', 'id' => base64_encode((string) $batchId), 'position' => 'numeric'];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page)->withQueryParams($_GET)
            ->withHeader('User-Agent', 'intelis-tests')->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        try {
            $handler->handle($request);
            self::fail('the page opened another lab\'s batch');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode(), $e->getMessage() . ' ' . $e->getPrevious()?->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sessions(): iterable
    {
        yield 'cloud-LIS operator' => [[]];
        yield 'cloud-LIS operator with a facility map' => [['facilityMap' => (string) self::CLINIC]];
        yield 'STS user with a facility map' => [['accessType' => 'collection-site', 'facilityMap' => '12']];
        yield 'operator with no lab' => [['labId' => null]];
        yield 'admin' => [['roleId' => 1]];
        yield 'STS user with a map of 0' => [['accessType' => 'collection-site', 'facilityMap' => '0']];
        yield 'STS user with a blank map' => [['accessType' => 'collection-site', 'facilityMap' => ' ']];
    }

    /** The batch list's SQL and the batch pages' check agree on every sample. */
    #[DataProvider('sessions')]
    public function testTheListRuleMatchesTheCheck(array $session): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => 12, 'facility_name' => 'Clinic 2', 'facility_type' => 1, 'status' => 'active',
        ]);
        $ids = [
            self::seed('tb', self::LAB),
            self::seed('tb', self::OTHER_LAB),
            self::seed('tb', self::LAB, ['lab_id' => null]),
            self::seed('tb', self::LAB, ['lab_id' => 0]),
            self::seed('tb', self::OTHER_LAB, ['referred_to_lab_id' => self::LAB]),
            self::seed('tb', self::OTHER_LAB, ['referred_by_lab_id' => self::LAB]),
            self::seed('tb', self::LAB, ['facility_id' => 12]),
            self::seed('tb', self::OTHER_LAB, ['facility_id' => 12]),
            self::seed('tb', self::LAB, ['facility_id' => null]),
            self::seed('tb', self::OTHER_LAB, ['facility_id' => 0]),
        ];
        self::signIn();
        $_SESSION = $session + $_SESSION;

        $cannotChange = self::access()->cannotChangeSampleSql('tb', 'o');
        foreach ($ids as $id) {
            $bySql = $cannotChange === '' ? false : (bool) $db->rawQueryOne(
                "SELECT ($cannotChange) AS refused FROM form_tb o WHERE o.tb_id = ?",
                [$id]
            )['refused'];
            try {
                self::access()->assertCanChange('tb', $id);
                $byCheck = false;
            } catch (SystemException) {
                $byCheck = true;
            }
            self::assertSame($byCheck, $bySql, "sample $id");
        }
    }

    #[RunInSeparateProcess]
    public function testTheBatchListLeavesOutABatchWithAnotherLabsSample(): void
    {
        $ownBatch = self::batch('vl', self::seed('vl', self::LAB));
        $mixedBatch = self::batch('vl', self::seed('vl', self::LAB), self::seed('vl', self::OTHER_LAB));
        self::signIn();
        $_SESSION['privileges'] = ['/batch/edit-batch.php?type=vl' => 'yes'];
        $post = ['type' => 'vl', 'sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '50'];
        $request = LegacyAppHarness::withPost($post, '/batch/get-batches.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $reply = json_decode((string) $handler->handle($request)->getBody(), true);

        $batches = LegacyAppHarness::db()->rawQuery('SELECT batch_id, batch_code FROM batch_details');
        $codes = array_column($batches, 'batch_code', 'batch_id');
        $listed = json_encode($reply['aaData'] ?? []);
        self::assertStringContainsString($codes[$ownBatch], $listed, 'the own batch is listed');
        self::assertStringNotContainsString($codes[$mixedBatch], $listed, 'the mixed batch is left out');
    }

    /** The newest 50 of the operator's own, whatever other labs added since. A % is searched as text. */
    #[RunInSeparateProcess]
    #[DataProvider('batchSearches')]
    public function testTheBatchFilterOffersTheOperatorsOwnBatches(string $search, bool $found): void
    {
        $db = LegacyAppHarness::db();
        foreach ([self::LAB, self::OTHER_LAB] as $lab) {
            for ($i = 0; $i < 51; $i++) {
                $ids[$lab][] = self::batch('vl', self::seed('vl', $lab));
            }
        }
        $batches = $db->rawQuery('SELECT batch_id, batch_code FROM batch_details');
        $codes = array_column($batches, 'batch_code', 'batch_id');
        $newest = array_slice(array_reverse($ids[self::LAB]), 0, 50);
        $own = array_map(static fn(int $id): string => $codes[$id], $newest);
        self::signIn();
        $request = LegacyAppHarness::withPost(
            ['type' => 'vl', 'search' => $search],
            '/batch/get-batch-code-helper.php'
        );
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));

        $offered = json_decode((string) $handler->handle($request)->getBody(), true);

        self::assertSame($found ? $own : [], $offered);
    }

    #[RunInSeparateProcess]
    public function testTheBatchFilterOffersTheUsersFacilitiesOnly(): void
    {
        $db = LegacyAppHarness::db();
        $ownBatch = self::batch('vl', self::seed('vl', self::LAB));
        for ($i = 0; $i < 51; $i++) {
            self::batch('vl', self::seed('vl', self::LAB, ['facility_id' => self::CLINIC + 900]));
        }
        $own = $db->rawQueryOne('SELECT batch_code FROM batch_details WHERE batch_id = ?', [$ownBatch])['batch_code'];
        self::signIn();
        $_SESSION['facilityMap'] = (string) self::CLINIC;
        $request = LegacyAppHarness::withPost(['type' => 'vl', 'search' => 'B-'], '/batch/get-batch-code-helper.php');
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));

        self::assertSame([$own], json_decode((string) $handler->handle($request)->getBody(), true));
    }

    /** @return array<string, array{string, bool}> */
    public static function batchSearches(): array
    {
        return ['part of the code' => ['B-', true], 'a percent sign' => ['%', false]];
    }

    /** A posted sort order naming a sample outside the batch is not saved: the worksheet would print it. */
    #[RunInSeparateProcess]
    public function testAPositionSaveKeepsOnlyTheBatchsOwnSamples(): void
    {
        $own = self::seed('vl', self::LAB);
        $outside = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'positions' => 'numeric',
            'sortOrders' => "s_$own,s_$outside,no_of_in_house_controls_1", 'controls' => [],
        ]));

        $order = LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertStringContainsString("s_$own", (string) $order['label_order']);
        self::assertStringNotContainsString("s_$outside", (string) $order['label_order']);
        self::assertStringContainsString('no_of_in_house_controls_1', (string) $order['label_order'], 'controls stay');
    }

    /**
     * The order is checked before it is saved, so nothing posted may rewrite it
     * after: a field named after a checked entry (s_<own>) used to replace it
     * with the field's value, another lab's sample.
     */
    #[RunInSeparateProcess]
    public function testAPostedFieldCannotRewriteACheckedPosition(): void
    {
        $own = self::seed('vl', self::LAB);
        $outside = self::seed('vl', self::OTHER_LAB);
        $batchId = self::batch('vl', $own);
        self::signIn();

        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId,
            'sortOrders' => "s_$own", 'controls' => [], "s_$own" => "s_$outside",
        ]));

        $order = LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        );
        self::assertSame(["s_$own"], json_decode((string) $order['label_order'], true));
    }

    /**
     * A saved order keeps every entry in the order checked, past the 96 of a plate:
     * the positions forms post the list, and the worksheets number it.
     */
    #[RunInSeparateProcess]
    public function testAnOrderPastAPlateKeepsEveryEntry(): void
    {
        $own = self::seed('vl', self::LAB);
        $batchId = self::batch('vl', $own);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE batch_details SET position_type = 'alpha-numeric' WHERE batch_id = ?",
            [$batchId]
        );
        self::signIn();
        $entries = array_merge(["s_$own"], array_map(static fn(int $n): string => "calibrators_$n", range(1, 97)));

        // What add-batch-position.php and edit-batch-position.php submit.
        self::assertNull(self::drive('/batch/save-batch-position-helper.php', [
            'type' => 'vl', 'batchId' => (string) $batchId, 'sortBy' => 'sampleCode', 'sortType' => 'asc',
            'sortOrders' => implode(',', $entries), 'controls' => [],
        ]));

        $order = json_decode((string) LegacyAppHarness::db()->rawQueryOne(
            'SELECT label_order FROM batch_details WHERE batch_id = ?',
            [$batchId]
        )['label_order'], true);
        self::assertSame($entries, $order);
    }

    public function testABatchOfAnotherTestTypeIsRefused(): void
    {
        $batchId = self::batch('eid');
        self::signIn();

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChangeBatch('vl', $batchId);
    }

    public function testAnEmptyBatchHasNoLabAndPasses(): void
    {
        $batchId = self::batch('vl');
        self::signIn();

        self::access()->assertCanChangeBatch('vl', $batchId);
        $this->addToAssertionCount(1);
    }
}
