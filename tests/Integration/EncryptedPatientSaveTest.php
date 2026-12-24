<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\PatientKeyService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\LegacyAppHarness;
use Tests\Support\SampleLabScopeTestCase;

/**
 * An edit page saves a patient encrypted with "Encrypt PII", and the key opens it again.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EncryptedPatientSaveTest extends SampleLabScopeTestCase
{
    protected static function databaseName(): string
    {
        return 'intelis_encrypted_patient_save_test';
    }

    /** @return iterable<string, array{string, string, string, array<string, string>}> column => form field */
    public static function editHandlers(): iterable
    {
        $parts = [
            'patient_art_no' => 'artNo', 'patient_first_name' => 'patientFirstName',
            'patient_last_name' => 'patientLastName',
        ];
        $names = ['patient_id' => 'patientId', 'patient_name' => 'firstName', 'patient_surname' => 'lastName'];

        yield 'vl' => ['vl', '/vl/requests/edit-vl-request-helper.php', 'vlSampleId', $parts];
        yield 'cd4' => ['cd4', '/cd4/requests/cd4-edit-request-helper.php', 'cd4SampleId', $parts];
        yield 'eid' => ['eid', '/eid/requests/eid-edit-request-helper.php', 'eidSampleId', [
            'child_id' => 'childId', 'child_name' => 'childName', 'mother_id' => 'mothersId',
            'mother_name' => 'mothersName', 'mother_surname' => 'mothersSurname',
        ]];
        yield 'covid19' => [
            'covid19', '/covid-19/requests/covid-19-edit-request-helper.php', 'covid19SampleId', $names,
        ];
        yield 'tb' => ['tb', '/tb/requests/tb-edit-request-helper.php', 'tbSampleId', $names];
        yield 'hepatitis' => [
            'hepatitis', '/hepatitis/requests/hepatitis-edit-request-helper.php', 'hepatitisSampleId', $names,
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('editHandlers')]
    #[RunInSeparateProcess]
    public function testAnEditSavesThePatientEncrypted(string $test, string $path, string $idKey, array $fields): void
    {
        $key = str_repeat('e', 32);
        $id = self::seed($test, self::LAB, ['is_encrypted' => 'no']);
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM global_config WHERE name = 'key'");
        $db->insert('global_config', ['display_name' => 'Key', 'name' => 'key', 'value' => base64_encode($key)]);
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        self::signIn();
        $typed = array_map(static fn(string $field): string => "Typed $field", $fields);
        $posted = array_combine($fields, $typed) + ['encryptPII' => 'yes']
            + self::addPost($test, $idKey, $id)
            + ['facilityCode' => '', 'oldStatus' => '6', 'status' => '', 'specimenType' => ''];

        self::assertNull(self::drive($path, $posted));

        $row = self::row($test, $id);
        self::assertSame('yes', $row['is_encrypted']);
        foreach ($typed as $column => $text) {
            self::assertStringNotContainsString('Typed', (string) $row[$column], $column);
            self::assertSame($text, CommonService::decrypt((string) $row[$column], $key), $column);
        }
        $shown = ContainerRegistry::get(CommonService::class);
        self::assertSame([], $shown->hiddenPatientFields($row), 'the edit form shows them all');
        self::assertContains(array_key_first($fields), PatientKeyService::ENCRYPTED["form_$test"][1]);
    }
}
