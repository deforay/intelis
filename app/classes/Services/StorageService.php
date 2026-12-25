<?php

namespace App\Services;

use Throwable;
use App\Utilities\DateUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

final class StorageService
{
    protected string $table = 'lab_storage';
    protected DatabaseService $db;

    public function __construct(DatabaseService $db, protected CommonService $commonService)
    {
        $this->db = $db ?? ContainerRegistry::get(DatabaseService::class);
    }

    public function getLabStorage($allColumns = false, $onlyActive = true): mixed
    {
        return MemoUtility::remember(function () use ($allColumns, $onlyActive) {

            if ($onlyActive) {
                $this->db->whereEq('storage_status', 'active');
            }

            $this->db->orderBy("storage_code", "asc");

            if ($allColumns) {
                return $this->db->get("lab_storage");
            } else {
                $response = [];
                $results = $this->db->get("lab_storage", null, "storage_id,storage_code");
                foreach ($results as $row) {
                    $response[$row['storage_id']] = $row['storage_code'];
                }
                return $response;
            }
        });
    }

    public function saveLabStorage($params)
    {
        try {
            if (empty($params['storageCode'])) {
                return false;
            }

            if (isset($params['storageId']) && $params['storageId'] != "" && !empty($params['storageId'])) {
                $storageId = base64_decode((string) $params['storageId']);
                // A cloud-LIS operator edits only their own lab's storage.
                if ($this->commonService->isCloudLisNonAdmin()) {
                    $ownLabId = $this->commonService->getOwnLabId();
                    $this->db->whereEq('storage_id', $storageId);
                    if ($ownLabId === null || (int) $this->db->getValue($this->table, 'lab_id') !== $ownLabId) {
                        return false;
                    }
                }
                $data = [
                    'storage_code' => $params['storageCode'],
                    'storage_status' => $params['storageStatus'],
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ];
                $this->db->whereEq('storage_id', $storageId);
                $save = $this->db->update($this->table, $data);
            } else {
                // A new storage belongs to the lab this session works as. On cloud-LIS
                // that is the user's lab, never the install's.
                $labId = $this->commonService->getOwnLabId();
                if ($labId === null && !$this->commonService->isCloudLISMode()) {
                    $labId = $_SESSION['instance']['labId'] ?? null;
                }
                if (empty($labId)) {
                    return false;
                }
                $data = [
                    'storage_id' => MiscUtility::generateULID(),
                    'storage_code' => $params['storageCode'],
                    'lab_id' => $labId,
                    'storage_status' => $params['storageStatus'],
                    'updated_datetime' => DateUtility::getCurrentDateTime(),
                ];
                $save = $this->db->insert($this->table, $data);
            }

            $this->db->commitTransaction();
            return $save;
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
    }

    public function getStorageById(?string $storageId = null): ?array
    {
        return MemoUtility::remember(function () use ($storageId) {
            if ($storageId !== null && $storageId !== '' && $storageId !== '0') {
                $this->db->whereEq('storage_id', $storageId);
                $this->db->whereEq('storage_status', 'active');
                $return = $this->db->getOne("$this->table");
            } else {
                $return = null;
            }
            return $return;
        });
    }

    public function getStorageByCode(?string $storageCode = null): ?array
    {
        return MemoUtility::remember(function () use ($storageCode) {
            if ($storageCode !== null && $storageCode !== '' && $storageCode !== '0') {
                $this->db->whereEq('storage_code', $storageCode);
                $this->db->whereEq('storage_status', 'active');
                $return = $this->db->getOne("$this->table");
            } else {
                $return = null;
            }
            return $return;
        });
    }

    public function getFreezerHistoryById($historyId): mixed
    {
        return MemoUtility::remember(function () use ($historyId) {
            if (!empty($historyId)) {
                $this->db->whereEq('history_id', $historyId);
                $return = $this->db->getOne("lab_storage_history");
            } else {
                $return = null;
            }
            return $return;
        });
    }

    /**
     * The ORDER BY that puts a sample's storage history (table alias h) oldest first.
     *
     * On a lab, history_id is the order its rows were written in. On the STS it is the
     * order rows arrived in, which is not the same: a row a lab sends again after it
     * was lost (5.7.88) arrives after rows the lab wrote later, and a row written on
     * the STS itself is numbered in the STS's own run of ids, not the lab's. So there
     * the order is the time each row records, which is the lab's for a row from a lab.
     * Rows of the same second (a move is a removal and an addition written together)
     * go in the order of the ids they were written under, never comparing one run of
     * ids with another: a lab's rows first, in its order, then the STS's own, which
     * can only act on what a lab has already sent.
     */
    public static function historyOrder(bool $isSts): string
    {
        return $isSts
            ? 'h.updated_datetime, h.source_lab_id IS NULL, h.source_lab_id, h.lab_history_id, h.history_id'
            : 'h.history_id';
    }

    /**
     * Each sample's latest storage history row: what it is in now, and the only one
     * that can still be removed.
     *
     * @param iterable<array<string, mixed>> $rows in historyOrder(), with sample_unique_id
     *        (or unique_id) and history_id; rows without a history_id are skipped
     * @return array<string, int> sample unique id => history_id
     */
    public static function latestHistoryIds(iterable $rows): array
    {
        $latest = [];
        foreach ($rows as $row) {
            $sample = $row['sample_unique_id'] ?? $row['unique_id'] ?? null;
            if (!empty($row['history_id']) && !empty($sample)) {
                $latest[$sample] = (int) $row['history_id'];
            }
        }
        return $latest;
    }

    public function updateSampleStorageStatus($data)
    {
        return $this->db->insert('lab_storage_history', $data);
    }

    public function getFreezerListByLabId($labId)
    {
        $query = "SELECT storage_id, storage_code
        FROM lab_storage
        WHERE lab_id = ?";
        return $this->db->rawQuery($query, [(int) $labId]);
    }
}
