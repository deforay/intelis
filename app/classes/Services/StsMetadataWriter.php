<?php

namespace App\Services;

use App\Utilities\MiscUtility;

/**
 * Writes one row of the metadata a lab pulls from the STS
 * (tasks/remote/sts-metadata-receiver.php): facilities, users, reference lists.
 *
 * The STS is the authority for these tables, but a lab can be on a newer release
 * with columns the STS does not send. Only the columns the STS sent are written,
 * so those are left alone rather than set to NULL on every sync.
 */
final class StsMetadataWriter
{
    /** How a user signs in on the lab is the lab's own, whatever the STS sends. */
    private const array USER_OWNED = [
        'login_id', 'role_id', 'password', 'status', 'api_token', 'api_token_generated_datetime',
        'api_token_exipiration_days', 'force_password_reset', 'app_access', 'api_integration_account',
        'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
    ];

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * @param mixed $row the row as the STS sent it
     * @param array<string, mixed> $tableFields this table's columns (as keys)
     * @return array<string, mixed>|null what was written, or null for a row that is not one
     */
    public function upsertRow(string $tableName, mixed $row, array $tableFields, string $primaryKey): ?array
    {
        if (!is_array($row) || $row === []) {
            return null;
        }
        $tableData = array_intersect_key($row, $tableFields);
        if ($tableName === 'user_details') {
            foreach (self::USER_OWNED as $key) {
                unset($tableData[$key]);
            }
        }
        if ($tableData === []) {
            return null;
        }

        $this->db->upsert($tableName, $tableData, array_keys($tableData), [$primaryKey]);
        return $tableData;
    }

    /** The facility mappings the STS sends whole for each facility it sends. */
    private const array FACILITY_ROW_TABLES = ['health_facilities', 'testing_labs'];

    /**
     * Deletes a facility mapping's rows for the facilities the STS sent, so the
     * rows that follow replace them. Another facility's rows are kept. A row with
     * no facility id names no facility.
     *
     * @param iterable<mixed> $rows the rows as the STS sent them
     * @return int the rows deleted
     */
    public function clearFacilityRows(string $tableName, iterable $rows): int
    {
        if (!in_array($tableName, self::FACILITY_ROW_TABLES, true)) {
            throw new \InvalidArgumentException("clearFacilityRows(): {$tableName} is not a facility mapping.");
        }
        $facilityIds = [];
        foreach ($rows as $row) {
            $facilityId = is_array($row) ? ($row['facility_id'] ?? null) : null;
            if (is_int($facilityId) || (is_string($facilityId) && $facilityId !== '')) {
                $facilityIds[(string) $facilityId] = $facilityId;
            }
        }
        if ($facilityIds === []) {
            return 0;
        }
        $this->db->whereIn('facility_id', array_values($facilityIds));
        $this->db->delete($tableName);
        return $this->db->count;
    }

    /**
     * Replaces each lab's report signatories with the rows the STS sent.
     *
     * A lab's old rows and signature images are cleared once, before its first
     * row. They were cleared for every row, so a lab kept only its last
     * signatory. A row is saved even when its image does not download: reports
     * print the name and designation and leave out a signature that is not an
     * image.
     *
     * @param iterable<mixed> $signatories the rows as the STS sent them
     * @param callable(int, string, string): void $downloadSignature
     *        called with the lab id, the signature file name and the lab's folder
     * @return int the rows saved
     */
    public function replaceSignatories(iterable $signatories, string $uploadPath, callable $downloadSignature): int
    {
        $clearedLabs = [];
        $saved = 0;
        foreach ($signatories as $sign) {
            if (!is_array($sign) || !isset($sign['lab_id']) || !is_numeric($sign['lab_id'])) {
                continue;
            }
            $labId = (int) $sign['lab_id'];
            $folder = $uploadPath . DIRECTORY_SEPARATOR . 'labs' . DIRECTORY_SEPARATOR . $labId
                . DIRECTORY_SEPARATOR . 'signatures';

            if (!isset($clearedLabs[$labId])) {
                $clearedLabs[$labId] = true;
                $this->db->whereEq('lab_id', $labId);
                $this->db->delete('lab_report_signatories');
                if (is_dir($folder)) {
                    MiscUtility::deleteFile(glob("$folder/*.{jpg,png,gif,jpeg}", GLOB_BRACE) ?: []);
                } else {
                    MiscUtility::makeDirectory($folder);
                }
            }

            unset($sign['signatory_id']);
            $signature = (string) ($sign['signature'] ?? '');
            if ($signature !== '') {
                // The name comes from the STS and becomes a path: keep only the file name.
                $signature = self::plainFileName($signature);
                if ($signature === null) {
                    continue;
                }
                $sign['signature'] = $signature;
                $downloadSignature($labId, $signature, $folder);
            }
            $this->db->insert('lab_report_signatories', $sign);
            $saved++;
        }
        return $saved;
    }

    /**
     * A file name the STS sent, reduced to a plain file name, since it becomes a
     * local path. Null for a name that is not one ('', '.', '..', a folder).
     */
    public static function plainFileName(mixed $name): ?string
    {
        if (!is_string($name) && !is_int($name)) {
            return null;
        }
        $name = basename(str_replace('\\', '/', (string) $name));
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, "\0")) {
            return null;
        }
        return $name;
    }

    /**
     * Downloads a facility's logo and report template from the STS.
     *
     * Each name is reduced to a plain file name, and each file can only be saved
     * in its own folder. A report template can only be a PDF, as the facility
     * forms accept.
     *
     * @param array<string, mixed> $facility the facility_details row the STS sent
     * @param callable(string, string, list<string>, string, bool): void $download
     *        called with the remote URL, the local path, the allowed file types,
     *        the folder the file must stay in, and whether it must be an image
     */
    public static function downloadFacilityFiles(
        array $facility,
        string $uploadPath,
        string $remoteUrl,
        callable $download
    ): void {
        if (!isset($facility['facility_id']) || !is_numeric($facility['facility_id'])) {
            return;
        }
        $facilityId = (int) $facility['facility_id'];

        $logo = self::plainFileName($facility['facility_logo'] ?? null);
        if ($logo !== null) {
            $folder = $uploadPath . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $facilityId;
            MiscUtility::makeDirectory($folder);
            foreach (['actual-' . $logo, $logo] as $name) {
                $download(
                    "$remoteUrl/uploads/facility-logo/$facilityId/$name",
                    $folder . DIRECTORY_SEPARATOR . $name,
                    [],
                    $folder,
                    true
                );
            }
        }

        $attributes = $facility['facility_attributes'] ?? null;
        if (is_string($attributes)) {
            $attributes = json_decode($attributes, true);
        }
        $template = self::plainFileName(is_array($attributes) ? ($attributes['report_template'] ?? null) : null);
        if ($template !== null) {
            $folder = $uploadPath . DIRECTORY_SEPARATOR . 'labs' . DIRECTORY_SEPARATOR . $facilityId
                . DIRECTORY_SEPARATOR . 'report-template';
            MiscUtility::makeDirectory($folder);
            $download(
                "$remoteUrl/uploads/labs/$facilityId/report-template/$template",
                $folder . DIRECTORY_SEPARATOR . $template,
                ['pdf'],
                $folder,
                false
            );
        }
    }

    /**
     * Downloads the report template of each test in global_config.report_format.
     * The test is a folder name and the file a file name, both from the STS.
     *
     * @param mixed $reportFormat the decoded report_format value: test => ['file' => name]
     * @param callable(string, string, list<string>, string, bool): void $download
     *        as for downloadFacilityFiles()
     */
    public static function downloadReportFormats(
        mixed $reportFormat,
        string $uploadPath,
        string $remoteUrl,
        callable $download
    ): void {
        if (!is_array($reportFormat)) {
            return;
        }
        foreach ($reportFormat as $test => $row) {
            $test = self::plainFileName($test);
            $file = self::plainFileName(is_array($row) ? ($row['file'] ?? null) : null);
            if ($test === null || $file === null) {
                continue;
            }
            $folder = $uploadPath . DIRECTORY_SEPARATOR . 'labs' . DIRECTORY_SEPARATOR . 'report-template'
                . DIRECTORY_SEPARATOR . $test;
            MiscUtility::makeDirectory($folder);
            $download(
                "$remoteUrl/uploads/labs/report-template/$test/$file",
                $folder . DIRECTORY_SEPARATOR . $file,
                ['pdf'],
                $folder,
                false
            );
        }
    }
}
