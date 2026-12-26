<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Services\TestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\SampleLabScopeTestCase;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * An add save fills in only the row this session reserved for the operator's own lab.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleAddSaveLabScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_sample_add_lab_scope_test';
    }

    /**
     * The add page fills in only the row this session reserved. The user's own
     * request from before, approved since, is refused: the add save would
     * otherwise overwrite it with no Edit privilege, and clear its result.
     */
    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveRefusesARequestThisSessionDidNotReserve(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $id = self::seed($testType, self::LAB, [
            'request_created_by' => 'u1', 'result_status' => ACCEPTED,
            TestsService::getTestTypes()[$testType]['resultColumn'] => 'Done',
        ]);
        $before = self::row($testType, $id);
        self::signIn();

        $refusal = self::drive($path, self::addPost($testType, $idKey, $id));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the request and its result are not overwritten');
    }

    /** A row this session reserved is still refused when it is another lab's. */
    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveRefusesARowOfAnotherLab(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::OTHER_LAB, ['request_created_by' => 'u1']);
        $before = self::row($testType, $id);
        self::signIn();
        self::reserve($testType, $id);

        $refusal = self::drive($path, self::addPost($testType, $idKey, $id));

        self::assertSame(403, $refusal?->getCode());
        self::assertEquals($before, self::row($testType, $id));
    }

    #[RunInSeparateProcess]
    #[DataProvider('addHandlers')]
    public function testAnAddSaveFillsInTheRowThisSessionReserved(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::LAB, ['request_created_by' => 'u1']);
        $before = self::row($testType, $id);
        self::signIn();
        self::reserve($testType, $id);

        $refusal = self::drive($path, ['isSampleRejected' => ''] + self::addPost($testType, $idKey, $id));

        self::assertNull($refusal, (string) $refusal?->getMessage());
        self::assertNotEquals($before, self::row($testType, $id), 'the reserved row is saved');
        // Saved, so not given back: under the command line the success redirect
        // also passes through the save's failure handler.
        self::assertNotContains($id, $_SESSION['reservedSampleIds'][$testType] ?? [], 'the reservation stays used');
        self::assertNull(self::row($testType, $id)['is_sample_rejected'], 'nobody answered it');
    }

    #[RunInSeparateProcess]
    public function testAnAddSaveRefusesAnIdThatIsNotASingleValue(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        $before = self::row('vl', $id);
        self::signIn();
        self::reserve('vl', $id);

        $post = self::addPost('vl', 'vlSampleId', $id);
        $post['vlSampleId'] = [(string) $id];
        $refusal = self::drive('/vl/requests/add-vl-request-helper.php', $post);

        self::assertSame(400, $refusal?->getCode());
        self::assertEquals($before, self::row('vl', $id));
    }

    /**
     * A reservation is used up by its save. A second post of the same id, as
     * after the lab approved the request, is refused instead of clearing it.
     */
    public function testAReservationIsUsedUpByItsSave(): void
    {
        $id = self::seed('vl', self::LAB, ['request_created_by' => 'u1']);
        self::signIn();
        self::reserve('vl', $id);

        self::access()->assertCanComplete('vl', $id);

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanComplete('vl', $id);
    }

    public function testUsingUpOneReservationKeepsTheOthers(): void
    {
        $first = self::seed('vl', self::LAB);
        $second = self::seed('vl', self::LAB);
        self::signIn();
        self::reserve('vl', $first);
        self::reserve('vl', $second);

        self::access()->assertCanComplete('vl', $first);

        self::assertSame([$second], $_SESSION['reservedSampleIds']['vl']);
    }
}
