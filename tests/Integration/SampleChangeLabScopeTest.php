<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * The sample access check, and the edit, result and other save handlers that use it, refuse
 * another lab's sample and change the operator's own.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleChangeLabScopeTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_sample_change_lab_scope_test';
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::MODULES) as $testType) {
            yield $testType => [$testType];
        }
    }

    #[DataProvider('modules')]
    public function testAnotherLabsSampleCannotBeChanged(string $testType): void
    {
        $id = self::seed($testType, self::OTHER_LAB);
        self::signIn();

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange($testType, $id);
    }

    #[DataProvider('modules')]
    public function testTheOperatorsOwnLabsSampleCanBeChanged(string $testType): void
    {
        $id = self::seed($testType, self::LAB);
        self::signIn();

        self::access()->assertCanChange($testType, $id);
        $this->addToAssertionCount(1);
    }

    public function testASampleReferredToTheOperatorsLabCanBeChanged(): void
    {
        $id = self::seed('tb', self::OTHER_LAB, [
            'referred_by_lab_id' => self::OTHER_LAB, 'referred_to_lab_id' => self::LAB,
        ]);
        self::signIn();

        self::access()->assertCanChange('tb', $id);
        $this->addToAssertionCount(1);
    }

    public function testAnAdminChangesAnyLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB);
        self::signIn(1);

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testAFacilityOutsideTheOperatorsMapIsStillRefused(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        $_SESSION['facilityMap'] = (string) self::OTHER_LAB;

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange('vl', $id);
    }

    /** @return array<string, string> */
    private static function vlEditPost(int $id, string $artNo): array
    {
        return [
            'vlSampleId' => (string) $id,
            'sampleCode' => (string) self::row('vl', $id)['sample_code'],
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'province' => '',
            'facilityId' => (string) self::CLINIC,
            'facilityCode' => '',
            'labId' => (string) self::LAB,
            'artNo' => $artNo,
            'reasonForVLTesting' => '1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
        ];
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveRefusesAnotherLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB, ['patient_art_no' => 'ART-1']);
        self::signIn();

        $refusal = self::drive('/vl/requests/edit-vl-request-helper.php', self::vlEditPost($id, 'ART-CHANGED'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('ART-1', self::row('vl', $id)['patient_art_no'], 'the sample is not changed');
        self::assertSame(self::OTHER_LAB, (int) self::row('vl', $id)['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testTheVlEditSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['patient_art_no' => 'ART-1']);
        self::signIn();

        self::assertNull(self::drive('/vl/requests/edit-vl-request-helper.php', self::vlEditPost($id, 'ART-CHANGED')));

        self::assertSame('ART-CHANGED', self::row('vl', $id)['patient_art_no']);
    }

    /** @return array<string, string> */
    private static function vlResultPost(int $id, string $comment): array
    {
        return [
            'vlSampleId' => (string) $id,
            'sampleCode' => (string) self::row('vl', $id)['sample_code'],
            'labId' => (string) self::LAB,
            'artNo' => 'ART-1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
            'rejectionDate' => '',
            'labComments' => $comment,
        ];
    }

    #[RunInSeparateProcess]
    public function testTheVlResultSaveRefusesAnotherLabsSample(): void
    {
        $id = self::seed('vl', self::OTHER_LAB, ['lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/vl/results/update-vl-test-result-helper.php', self::vlResultPost($id, 'overwritten'));

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertSame('theirs', self::row('vl', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testTheVlResultSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('vl', self::LAB, ['lab_tech_comments' => 'before']);
        self::signIn();

        self::assertNull(self::drive('/vl/results/update-vl-test-result-helper.php', self::vlResultPost($id, 'after')));

        self::assertSame('after', self::row('vl', $id)['lab_tech_comments']);
    }

    /** @return array<string, mixed> */
    private static function tbEditPost(int $id, string $comment): array
    {
        return [
            'tbSampleId' => (string) $id,
            'sampleCode' => (string) self::row('tb', $id)['sample_code'],
            'instanceId' => 'test',
            'facilityId' => (string) self::CLINIC,
            'labId' => (string) self::LAB,
            'sampleCollectionDate' => '25-Sep-2026 09:00',
            'typeOfPatient' => [],
            'formId' => '',
            'specimenType' => '',
            'isSampleRejected' => 'no',
            'labComments' => $comment,
        ];
    }

    #[RunInSeparateProcess]
    public function testTheTbEditSaveRefusesAnotherLabsSampleAsForbidden(): void
    {
        // This save used to turn every failure into "Unable to update this TB
        // sample. Please try again later", a refusal included.
        $id = self::seed('tb', self::OTHER_LAB, ['lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/tb/requests/tb-edit-request-helper.php', self::tbEditPost($id, 'overwritten'));

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('theirs', self::row('tb', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testTheTbEditSaveChangesTheOperatorsOwnSample(): void
    {
        $id = self::seed('tb', self::LAB, ['lab_tech_comments' => 'before']);
        self::signIn();

        self::assertNull(self::drive('/tb/requests/tb-edit-request-helper.php', self::tbEditPost($id, 'after')));

        self::assertSame('after', self::row('tb', $id)['lab_tech_comments']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function saveHandlers(): iterable
    {
        $handlers = [
            'vl' => [
                '/vl/requests/edit-vl-request-helper.php', '/vl/results/update-vl-test-result-helper.php', 'vlSampleId',
            ],
            'eid' => [
                '/eid/requests/eid-edit-request-helper.php', '/eid/results/eid-update-result-helper.php', 'eidSampleId',
            ],
            'covid19' => [
                '/covid-19/requests/covid-19-edit-request-helper.php',
                '/covid-19/results/covid-19-update-result-helper.php',
                'covid19SampleId',
            ],
            'tb' => [
                '/tb/requests/tb-edit-request-helper.php', '/tb/results/tb-update-result-helper.php', 'tbSampleId',
            ],
            'cd4' => [
                '/cd4/requests/cd4-edit-request-helper.php', '/cd4/results/cd4-update-result-helper.php', 'cd4SampleId',
            ],
            'hepatitis' => [
                '/hepatitis/requests/hepatitis-edit-request-helper.php',
                '/hepatitis/results/hepatitis-update-result-helper.php',
                'hepatitisSampleId',
            ],
            'generic-tests' => [
                '/generic-tests/requests/edit-request-helper.php',
                '/generic-tests/results/update-generic-test-result-helper.php',
                'requestSampleId',
            ],
        ];
        foreach ($handlers as $testType => [$edit, $result, $idKey]) {
            yield "$testType edit" => [$testType, $edit, $idKey];
            yield "$testType result" => [$testType, $result, $idKey];
        }
    }

    /** Every request edit and result save, posted another lab's sample id, refuses it. */
    #[RunInSeparateProcess]
    #[DataProvider('saveHandlers')]
    public function testEverySaveHandlerRefusesAnotherLabsSample(string $testType, string $path, string $idKey): void
    {
        $id = self::seed($testType, self::OTHER_LAB);
        $before = self::row($testType, $id);
        self::signIn();

        $refusal = self::drive($path, [
            $idKey => (string) $id,
            'sampleCode' => (string) $before['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) self::CLINIC,
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the sample is not changed');
    }

    /**
     * Every request edit and result save, posted the id of a sample at a
     * facility the user is not mapped to, refuses it. A collection-site user
     * is not lab-scoped, so only the facility map can refuse the save. The form
     * posts the facility the user is mapped to, so only the stored sample's
     * facility can refuse it: the edit saves also check the posted facility.
     */
    #[RunInSeparateProcess]
    #[DataProvider('saveHandlers')]
    public function testEverySaveHandlerRefusesASampleOutsideTheUsersFacilities(
        string $testType,
        string $path,
        string $idKey
    ): void {
        $id = self::seed($testType, self::LAB);
        $before = self::row($testType, $id);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';
        $_SESSION['facilityMap'] = (string) (self::CLINIC + 1);

        $refusal = self::drive($path, [
            $idKey => (string) $id,
            'sampleCode' => (string) $before['sample_code'],
            'labId' => (string) self::LAB,
            'facilityId' => (string) (self::CLINIC + 1),
            'sampleCollectionDate' => '2026-09-25 09:00:00',
            'isSampleRejected' => 'no',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode(), 'refused as forbidden, not as a failed save');
        self::assertEquals($before, self::row($testType, $id), 'the sample is not changed');
    }

    public function testASampleWithNoLabYetCanBeChanged(): void
    {
        // A request saved before any lab was chosen is not another lab's.
        $id = self::seed('vl', self::LAB, ['lab_id' => null]);
        self::signIn();

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    public function testAnOperatorWithNoLabChangesNoSample(): void
    {
        $id = self::seed('vl', self::LAB);
        self::signIn();
        $_SESSION['labId'] = null;

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        self::access()->assertCanChange('vl', $id);
    }

    public function testACollectionSiteUserIsNotLabScoped(): void
    {
        $id = self::seed('vl', self::OTHER_LAB);
        self::signIn();
        $_SESSION['accessType'] = 'collection-site';

        self::access()->assertCanChange('vl', $id);
        $this->addToAssertionCount(1);
    }

    #[RunInSeparateProcess]
    public function testTheEidResultSaveRefusesAnotherLabsSampleAsForbidden(): void
    {
        // This save used to log every failure and redirect with no message.
        $id = self::seed('eid', self::OTHER_LAB, ['child_id' => 'C-1', 'lab_tech_comments' => 'theirs']);
        self::signIn();

        $refusal = self::drive('/eid/results/eid-update-result-helper.php', [
            'eidSampleId' => (string) $id,
            'sampleCode' => (string) self::row('eid', $id)['sample_code'],
            'labId' => (string) self::LAB,
            'childId' => 'C-1',
            'sampleReceivedDate' => '2026-09-26 10:00:00',
            'labComments' => 'overwritten',
        ]);

        self::assertSame(403, $refusal?->getCode());
        self::assertSame('theirs', self::row('eid', $id)['lab_tech_comments'], 'the sample is not changed');
    }

    /**
     * Uploads a storage sheet with one row for each sample code. Returns the
     * refusal the page threw, or null when it ran to its redirect. The page is
     * included once per process, so a test uploads one sheet.
     */
    private static function uploadStorage(string ...$sampleCodes): ?SystemException
    {
        $sheet = tempnam(sys_get_temp_dir(), 'storage') . '.xlsx';
        $writer = new Writer();
        $writer->openToFile($sheet);
        $writer->addRow(Row::fromValues(['Sample Code', 'Not used', 'Freezer', 'Rack', 'Box', 'Position', 'Volume']));
        foreach ($sampleCodes as $sampleCode) {
            $writer->addRow(Row::fromValues([$sampleCode, '', 'FRZ-1', 'R1', 'B1', 'P1', '2']));
        }
        $writer->close();
        // A row that is not saved goes back to the user on a copy of the page's template
        $template = WEB_ROOT . '/files/storage/storage-bulk-upload.xlsx';
        if (!is_file($template)) {
            @mkdir(dirname($template), 0777, true);
            copy(dirname(__DIR__, 2) . '/public/files/storage/storage-bulk-upload.xlsx', $template);
        }

        $request = LegacyAppHarness::withPost(['uploadOption' => 'default'], '/vl/requests/upload-storage-helper.php')
            ->withUploadedFiles(['storageInfo' => new UploadedFile(
                (new StreamFactory())->createStreamFromFile($sheet),
                'storage.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                (int) filesize($sheet),
                UPLOAD_ERR_OK
            )]);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (SystemException $e) {
            return $e;
        } finally {
            @unlink($sheet);
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    private static function storageOf(int $id): ?array
    {
        $attributes = json_decode((string) self::row('vl', $id)['form_attributes'], true);
        return is_array($attributes) ? ($attributes['storage'] ?? null) : null;
    }

    #[RunInSeparateProcess]
    public function testAStorageSheetFillsTheOperatorsOwnSampleNotAnotherLabsWithTheSameCode(): void
    {
        $theirs = self::seed('vl', self::OTHER_LAB, ['sample_code' => 'SHARED-1']);
        $own = self::seed('vl', self::LAB, ['sample_code' => 'SHARED-1']);
        self::signIn();

        self::assertNull(self::uploadStorage('SHARED-1'));

        self::assertSame('FRZ-1', self::storageOf($own)['storageCode'] ?? null, 'the own sample gets the storage');
        self::assertNull(self::storageOf($theirs), 'the other lab\'s sample is not changed');
    }

    #[RunInSeparateProcess]
    public function testAStorageSheetLeavesASampleOutsideTheUsersFacilitiesAlone(): void
    {
        $outside = self::seed('vl', self::LAB, ['sample_code' => 'ELSEWHERE-1', 'facility_id' => self::CLINIC + 1]);
        $inside = self::seed('vl', self::LAB, ['sample_code' => 'HERE-1']);
        self::signIn();
        $_SESSION['facilityMap'] = (string) self::CLINIC;

        self::assertNull(self::uploadStorage('ELSEWHERE-1', 'HERE-1'));

        self::assertNull(self::storageOf($outside), 'a sample at a facility the user does not have is not changed');
        self::assertSame('FRZ-1', self::storageOf($inside)['storageCode'] ?? null);
    }
}
