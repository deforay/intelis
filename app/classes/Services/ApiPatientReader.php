<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\JsonUtility;
use App\Utilities\OutputEscapeUtility;

/**
 * Opens encrypted patient details for an API answer. The key never leaves the server.
 *
 * An API user reads the same samples as before, now with the patient as text, as on the pages.
 * A detail that the key does not open goes out blank: CommonService::keepPatientEncrypted()
 * keeps the saved text when a client posts that blank back.
 */
final class ApiPatientReader
{
    /** The column an endpoint adds to its SELECT. It is not sent. */
    private const string MARK = 'patientDetailsEncrypted';

    public const string MARK_COLUMN = 'vl.is_encrypted AS ' . self::MARK;

    /** The names under which the endpoints send the columns of PatientKeyService::ENCRYPTED. */
    private const array FIELDS = [
        'artNo', 'patientArtNo', 'patientFirstName', 'patientLastName',
        'childId', 'childName', 'childSurName', 'mothersId', 'mothersName',
        'patientId', 'firstName', 'middleName', 'lastName',
        // Custom Tests get-request sends the column names.
        'patient_id', 'patient_first_name', 'patient_middle_name', 'patient_last_name',
    ];

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general
    ) {
    }

    /**
     * The JSON to send, and the JSON for the API log. The log keeps the encrypted text.
     *
     * @param array<string, mixed> $payload with the samples in 'data'
     * @return array{string, string}
     */
    public function answerAndLog(array $payload): array
    {
        $opened = $payload;
        $key = null;
        foreach ($payload['data'] ?? [] as $index => $row) {
            $mark = $row[self::MARK] ?? $row['is_encrypted'] ?? null;
            unset($payload['data'][$index][self::MARK], $opened['data'][$index][self::MARK]);
            if ($mark !== 'yes') {
                continue;
            }
            $key ??= (string) $this->general->getGlobalConfig(PatientKeyService::SETTING);
            foreach (self::FIELDS as $field) {
                if (isset($row[$field])) {
                    $opened['data'][$index][$field] = OutputEscapeUtility::plainText(
                        CommonService::crypto('decrypt', (string) $row[$field], $key)
                    );
                }
            }
        }
        $log = JsonUtility::encodeUtf8Json($payload);
        return [$key === null ? $log : JsonUtility::encodeUtf8Json($opened), $log];
    }

    /**
     * The WHERE condition for samples of these patient IDs. Each encrypted ID differs, also for
     * one patient, so SQL cannot compare them: they are opened here, and found by primary key.
     *
     * @param list<mixed> $patientIds
     * @param key-of<PatientKeyService::ENCRYPTED> $table
     * @param string $scope the condition for the samples this user may read: only those are opened
     * @param list<mixed> $scopeParams
     */
    public function withPatientId(array $patientIds, string $table, string $scope, array $scopeParams): string
    {
        [$primaryKey, [$column]] = PatientKeyService::ENCRYPTED[$table];
        $list = implode("','", array_map($this->db->escape(...), $patientIds));
        $condition = "vl.$column IN ('$list')";

        $key = (string) $this->general->getGlobalConfig(PatientKeyService::SETTING);
        if (PatientKeyService::bytes($key) === null) {
            return " $condition ";
        }
        $wanted = array_flip(array_map(self::comparable(...), $patientIds));
        unset($wanted['']);
        $found = [];
        $encrypted = $this->db->rawQueryGenerator(
            "SELECT vl.$primaryKey AS row_key, vl.$column AS patient FROM $table AS vl
                WHERE $scope AND vl.is_encrypted = 'yes'",
            $scopeParams
        );
        foreach ($encrypted as $row) {
            if (isset($wanted[self::comparable(CommonService::crypto('decrypt', $row['patient'], $key))])) {
                $found[] = (int) $row['row_key'];
            }
        }
        return $found === [] ? " $condition " : " ($condition OR vl.$primaryKey IN (" . implode(',', $found) . ')) ';
    }

    /** As MySQL compares the plain IDs: capital and small letters are the same. */
    private static function comparable(mixed $id): string
    {
        return mb_strtolower(trim((string) $id));
    }
}
