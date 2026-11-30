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
    /** A user's login, role, password and status are the lab's own. */
    private const array USER_OWNED = ['login_id', 'role_id', 'password', 'status'];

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
                $signature = basename(str_replace('\\', '/', $signature));
                if ($signature === '' || $signature === '.' || $signature === '..') {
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
}
