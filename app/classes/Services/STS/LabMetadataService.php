<?php

namespace App\Services\STS;

use Throwable;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\UsersService;

/**
 * Stores the table-mapped metadata a lab sends the STS (remote/remote/lab-metadata-receiver.php):
 * its storage, instruments and users. The endpoint authenticates the lab and runs this
 * inside its transaction; kept out of the script so it can be tested.
 */
final class LabMetadataService
{
    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general
    ) {
    }

    /**
     * @param array{primaryKey?: array<int, string>, table?: array<int, string>, data?: array<int, iterable>} $tableInfo
     *        by position: each table, the column rows are matched on, and its rows
     * @param int|null $labId the lab that sent them, as its token says
     * @param array<array-key, mixed> $instrumentsWithoutControls ids of the lab's
     *        instruments that have no controls any more
     * @return int rows processed
     */
    public function storeTables(array $tableInfo, ?int $labId = null, array $instrumentsWithoutControls = []): int
    {
        $counter = 0;
        foreach (array_keys($tableInfo['table'] ?? []) as $j) {
            $primaryKey = $checkColumn = $tableInfo['primaryKey'][$j];
            $tableName = $tableInfo['table'][$j];

            $emptyTableArray = $this->general->getTableFieldsAsArray($tableName);
            if (empty($emptyTableArray)) {
                continue;
            }
            $dataResultSet = $tableInfo['data'][$j];
            $deletedId = [];
            foreach ($dataResultSet as $resultRow) {
                $counter++;
                // A row that is not a row: skipped here, because thrown it would have
                // rolled back the lab's whole metadata sync.
                if (!is_array($resultRow) || $resultRow === []) {
                    continue;
                }
                // Only the columns the lab sent that this table has. A column the lab
                // does not have (it runs an older release) is left alone, not set to NULL.
                $data = array_intersect_key($resultRow, $emptyTableArray);
                $data['updated_datetime'] = DateUtility::getCurrentDateTime();

                try {
                    if ($tableName === 'instrument_machines') {
                        $this->storeMachine($data);
                    } elseif ($tableName === 'lab_storage_history') {
                        $this->storeStorageHistory($data, $resultRow, $labId);
                    } elseif ($tableName === 'instrument_controls') {
                        if (
                            (in_array($data['instrument_id'], $deletedId)) === false &&
                            !empty($data['instrument_id'])
                        ) {
                            $deletedId[] = $data['instrument_id'];
                            $this->db->reset();
                            $this->db->whereEq('instrument_id', $data['instrument_id']);
                            $this->db->delete($tableName);
                        }
                        $this->db->setQueryOption(['IGNORE'])->insert($tableName, $data);
                    } else {
                        if ($tableName === 'user_details') {
                            $storedUser = $this->storedUser((string) ($data['user_id'] ?? ''));
                            if (!self::labMayChangeUser($storedUser, (string) ($data['user_id'] ?? ''), $labId)) {
                                LoggerUtility::logWarning('Skipped a user a lab may not change on the STS', [
                                    'user_id' => $data['user_id'] ?? null,
                                    'lab_id' => $labId,
                                ]);
                                continue;
                            }
                            foreach (self::USER_COLUMNS_THE_STS_KEEPS as $unsetKey) {
                                unset($data[$unsetKey]);
                            }
                            // Whose user it is comes from the lab's token, never its row: a
                            // user the lab adds is the lab's, and one the STS has keeps its lab.
                            if ($storedUser === null && $labId !== null && $labId > 0) {
                                $data['testing_lab_id'] = $labId;
                            }

                            $this->storeLabUser($data, $resultRow, $storedUser, $labId);

                            // Invalidate file cache for users count
                            _invalidateFileCacheByTags(['users_count']);
                            continue;
                        }

                        $sResult = null;
                        if (!empty($data[$checkColumn])) {
                            $this->db->reset();
                            $this->db->whereEq($checkColumn, $data[$checkColumn]);
                            $sResult = $this->db->getOne($tableName, [$primaryKey]);
                        }
                        if (!empty($sResult)) {
                            $this->db->reset();
                            $this->db->whereEq($primaryKey, $sResult[$primaryKey]);
                            $this->db->update($tableName, $data);
                        } else {
                            $this->db->upsert($tableName, $data);
                        }
                    }
                } catch (Throwable $e) {
                    LoggerUtility::logError("Error when processing for $tableName : " . $e->getMessage(), [
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'last_db_errno' => $this->db->getLastErrno(),
                        'last_db_query' => $this->db->getLastQuery(),
                        'last_db_error' => $this->db->getLastError(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                    continue;
                }
            }
        }
        // Last, so controls the lab deleted while it was collecting the payload go too.
        return $counter + $this->deleteControls($instrumentsWithoutControls, $labId);
    }

    /**
     * Deletes the controls of a lab's instruments that have none left on the lab.
     * Only the sending lab's instruments: another lab's, or one the STS does not
     * have, is left alone.
     *
     * @param array<array-key, mixed> $instrumentIds as the lab sent them
     * @return int controls deleted
     */
    private function deleteControls(array $instrumentIds, ?int $labId): int
    {
        $instrumentIds = array_values(array_filter($instrumentIds, static fn(mixed $id): bool
            => is_string($id) && $id !== ''));
        if ($instrumentIds === [] || $labId === null || $labId <= 0) {
            return 0;
        }
        $this->db->reset();
        $this->db->whereIn('instrument_id', $instrumentIds);
        $this->db->whereRaw(
            'instrument_id IN (SELECT instrument_id FROM instruments WHERE lab_id = ?)',
            [$labId]
        );
        $this->db->delete('instrument_controls');
        return max(0, (int) $this->db->connection('default')->count);
    }

    /**
     * A lab's machine, matched on its instrument and the lab's own id for it: every
     * lab numbers its machines from 1, and results carry that id (import_machine_name)
     * next to the instrument. A lab never deletes a machine, so one missing from a
     * batch stays.
     *
     * Before 5.7.78 the key is config_machine_id alone, and another lab's machine
     * with the same id stops the insert rather than being overwritten.
     */
    private function storeMachine(array $data): void
    {
        $instrumentId = $data['instrument_id'] ?? null;
        $machineId = filter_var($data['config_machine_id'] ?? null, FILTER_VALIDATE_INT);
        if (empty($instrumentId) || $machineId === false) {
            // Stored without both, each resend would add another copy.
            return;
        }
        $data['config_machine_id'] = $machineId;

        $exists = $this->db->rawQueryOne(
            'SELECT 1 AS found FROM instrument_machines WHERE instrument_id = ? AND config_machine_id = ?',
            [$instrumentId, $machineId]
        );
        if (!empty($exists)) {
            $this->db->reset();
            $this->db->whereEq('instrument_id', $instrumentId);
            $this->db->whereEq('config_machine_id', $machineId);
            $this->db->update('instrument_machines', $data);
            return;
        }
        $this->db->setQueryOption(['IGNORE'])->insert('instrument_machines', $data);
    }

    /**
     * A row of a lab's sample storage history, matched on the lab and the lab's own id
     * for it. Every lab numbers its history from 1, so matched on that id alone, as it
     * was before 5.7.88, one lab's row overwrote another's. The lab is the one the
     * token belongs to, never what the row says; history_id here is this server's own.
     *
     * The time is the lab's: it is when the sample went into or out of the freezer,
     * which the storage reports show, not when the row reached this server.
     */
    private function storeStorageHistory(array $data, array $sent, ?int $labId): void
    {
        $labHistoryId = filter_var($sent['history_id'] ?? null, FILTER_VALIDATE_INT);
        if (empty($labId) || $labHistoryId === false) {
            // Without both it cannot be told apart from another lab's row.
            return;
        }
        unset($data['history_id']);
        $data['source_lab_id'] = $labId;
        $data['lab_history_id'] = $labHistoryId;
        if (!empty($sent['updated_datetime'])) {
            $data['updated_datetime'] = $sent['updated_datetime'];
        }

        // A row stored before 5.7.88 sits under the id the lab sent, unclaimed. It is
        // this lab's row only if it holds exactly what the lab sent: another lab may have
        // overwritten it since, and a row written on this server is numbered in a run of
        // its own, so an id alone proves nothing. Every stored value is compared but the
        // time, which this server used to replace with its own. Claimed, the row keeps
        // its place; otherwise it is added.
        //
        // Accepted: a row written on this server that happens to carry the lab's id and
        // every value of the lab's row, who wrote it included, is taken for the lab's.
        // Nothing stored before 5.7.88 marks where a row came from, so the two cannot be
        // told apart; leaving such rows unclaimed instead would show every row the lab
        // sent twice once it sends its history again.
        $claimed = $this->db->rawQueryOne(
            'SELECT 1 AS found FROM lab_storage_history WHERE source_lab_id = ? AND lab_history_id = ?',
            [$labId, $labHistoryId]
        );
        if (empty($claimed)) {
            $this->db->rawQuery(
                'UPDATE lab_storage_history SET source_lab_id = ?, lab_history_id = ?
                  WHERE history_id = ? AND source_lab_id IS NULL
                    AND test_type <=> ? AND sample_unique_id <=> ? AND volume <=> ? AND freezer_id <=> ?
                    AND rack <=> ? AND box <=> ? AND position <=> ? AND sample_status <=> ?
                    AND date_out <=> ? AND comments <=> ? AND sample_removal_reason <=> ? AND updated_by <=> ?',
                [
                    $labId, $labHistoryId, $labHistoryId,
                    $data['test_type'] ?? null, $data['sample_unique_id'] ?? null, $data['volume'] ?? null,
                    $data['freezer_id'] ?? null, $data['rack'] ?? null, $data['box'] ?? null,
                    $data['position'] ?? null, $data['sample_status'] ?? null, $data['date_out'] ?? null,
                    $data['comments'] ?? null, $data['sample_removal_reason'] ?? null, $data['updated_by'] ?? null,
                ]
            );
        }
        $this->db->upsert('lab_storage_history', $data, [], ['history_id', 'source_lab_id', 'lab_history_id']);
    }

    /** Image types a signature may be stored as. */
    private const array SIGNATURE_EXTENSIONS = ['png', 'jpg', 'jpeg', 'gif', 'webp'];

    /**
     * A lab sends its users so the STS can show who tested, reviewed and
     * approved. How a user signs in on the STS is the STS's own: its login,
     * role, password, status, API token and app access.
     */
    private const array USER_COLUMNS_THE_STS_KEEPS = [
        'login_id', 'role_id', 'password', 'status', 'api_token', 'api_token_generated_datetime',
        'api_token_exipiration_days', 'force_password_reset', 'app_access', 'testing_lab_id',
    ];

    /**
     * Store a user a lab sent, with its signature image.
     *
     * @param array<string, mixed> $data the user's columns, as the STS stores them
     * @param array<string, mixed> $sent the row as the lab sent it
     * @param array<string, mixed>|null $storedUser the STS's user as read before this
     */
    private function storeLabUser(array $data, array $sent, ?array $storedUser, ?int $labId): void
    {
        // A user's signature is the file the app names for them. Any other name
        // could be another user's file, or one another lab is adding at the same
        // time. A file another user has stays theirs, and so does the name.
        $userId = (string) ($data['user_id'] ?? '');
        // Exactly the name: a path in front of it stored a name no file has.
        $named = (string) ($sent['user_signature'] ?? '');
        $signatureFree = ($named === '' || self::isOwnSignatureName($named, $userId))
            && !$this->anotherUsersSignatureNamed($sent);
        if (!$signatureFree) {
            unset($data['user_signature']);
        }

        $this->storeUser($data, $storedUser !== null, $labId);

        // The image is not a column, so it comes from the row as sent.
        // It is written only once the user is the lab's: a lab that
        // lost a race to add the same user leaves the winner's file.
        if (
            $signatureFree && $named !== ''
            && self::labMayChangeUser($this->storedUser($userId, current: true), $userId, $labId)
        ) {
            $this->saveUserSignature($named, $sent['signature_image_content'] ?? null);
        }
    }

    /**
     * Writes a lab's user, checking in the write itself that the lab may: two
     * labs sending the same new user at once could otherwise both pass the
     * check made before, and the later write took the user over.
     *
     * @param array<string, mixed> $data the columns the lab may set
     */
    private function storeUser(array $data, bool $stored, ?int $labId): void
    {
        $userId = (string) $data['user_id'];
        if (!$stored) {
            $this->db->setQueryOption(['IGNORE'])->insert('user_details', $data);
            if ((int) $this->db->connection('default')->count > 0) {
                return;
            }
            // Added meanwhile, so it is someone's user now: change it only as below.
        }
        unset($data['user_id'], $data['testing_lab_id']);
        if ($data === []) {
            return;
        }
        $this->db->reset();
        $this->db->whereEq('user_id', $userId);
        if ($labId !== null && $labId > 0) {
            $this->db->whereRaw('(testing_lab_id = ? OR ' . UsersService::UNCLAIMED_ON_STS_SQL . ')', [$labId]);
        } else {
            $this->db->whereRaw(UsersService::UNCLAIMED_ON_STS_SQL);
        }
        // A facility's contact is the STS's, even when it is one of the lab's users.
        $this->db->whereRaw('NOT ' . UsersService::FACILITY_CONTACT_SQL);
        $this->db->update('user_details', $data);
    }

    /**
     * What the STS has on this user: its own row, and whether a facility names the
     * user as its contact. That is read from facility_details by the id itself, as a
     * facility may name a user the STS has no row for.
     *
     * @param bool $current read the row as committed, and lock it. The STS stores
     *        a lab's metadata in one transaction, whose plain reads see the table
     *        as it began: a user another lab added since was missing from them.
     * @return array<string, mixed>|null null for a user with no row that no facility
     *         names; with no row but named, only `contact` is set
     */
    private function storedUser(string $userId, bool $current = false): ?array
    {
        if ($userId === '') {
            return null;
        }
        $stored = $this->db->rawQueryOne(
            'SELECT user_details.user_id, login_id, testing_lab_id, '
                . UsersService::UNCLAIMED_ON_STS_SQL . ' AS unclaimed,
                EXISTS (SELECT 1 FROM facility_details WHERE contact_person = ?) AS contact
             FROM (SELECT 1 AS one) AS asked
             LEFT JOIN user_details ON user_details.user_id = ?' . ($current ? ' FOR UPDATE' : ''),
            [$userId, $userId]
        );
        return !isset($stored['user_id']) && empty($stored['contact']) ? null : $stored;
    }

    /**
     * Whether a lab may add or change this user on the STS: a user the STS
     * does not have yet and no facility names as its contact, one it has only
     * as a lab-sent copy with no lab and no STS login, or one of the sending
     * lab's own. A lab could otherwise rename an STS admin or another lab's
     * user, or set their signature.
     *
     * @param array<string, mixed>|null $stored what storedUser() found
     */
    private static function labMayChangeUser(?array $stored, string $userId, ?int $labId): bool
    {
        if ($userId === '') {
            return false;
        }
        if ($stored === null) {
            return true;
        }
        if (!empty($stored['contact'])) {
            return false;
        }
        $storedLab = (int) ($stored['testing_lab_id'] ?? 0);
        if ($storedLab > 0) {
            return $labId !== null && $storedLab === $labId;
        }
        return (bool) ($stored['unclaimed'] ?? false);
    }

    /**
     * Store the signature image a lab sent with a user. The name comes from the lab,
     * so only its last part is used, and only as an image: a name that climbs out of
     * the signatures folder, or a script, is never written.
     */
    /** @return bool false when another user has the signature file the row names */
    /** Whether the signature file the row names is another user's. */
    private function anotherUsersSignatureNamed(array $row): bool
    {
        $named = basename(str_replace('\\', '/', (string) ($row['user_signature'] ?? '')));
        if ($named !== '' && $this->anotherUsersSignature($named, (string) ($row['user_id'] ?? ''))) {
            LoggerUtility::logWarning('Skipped a user signature whose file another user has', [
                'user_id' => $row['user_id'] ?? null,
            ]);
            return true;
        }
        return false;
    }

    /**
     * Writes a user's signature image under its name, which storeLabUser() has
     * checked is the user's own. The name the lab gives the file is not used.
     */
    private function saveUserSignature(string $filename, mixed $encoded): void
    {
        if (empty($encoded)) {
            return;
        }
        $content = base64_decode((string) $encoded, true);
        if ($content === false || $content === '') {
            return;
        }

        $signatureDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature';
        MiscUtility::makeDirectory($signatureDir);
        file_put_contents($signatureDir . DIRECTORY_SEPARATOR . $filename, $content);
    }

    /**
     * Whether $name is the file the app names for this user's signature:
     * usign-{user_id}.{ext}, as every app path has written it since 2022. The
     * id must need no cleaning: the app drops other characters from the name,
     * and "a.b" and "ab" would share a file.
     */
    private static function isOwnSignatureName(string $name, string $userId): bool
    {
        if ($userId === '' || preg_match('/[^A-Za-z0-9_-]/', $userId) === 1) {
            return false;
        }
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        return in_array(strtolower($extension), self::SIGNATURE_EXTENSIONS, true)
            && $name === "usign-$userId.$extension";
    }

    private function anotherUsersSignature(string $filename, string $userId): bool
    {
        $this->db->reset();
        $this->db->whereEq('user_signature', $filename);
        $this->db->whereRaw('user_id <> ?', [$userId]);
        return !empty($this->db->getOne('user_details', ['user_id']));
    }
}
