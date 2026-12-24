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
        $this->ownedInstruments = [];
        $this->sharedIds = [];
        // The lab's instruments and storage first, whatever order the payload has, so
        // the machines and controls of an instrument it adds find it.
        $order = array_keys($tableInfo['table'] ?? []);
        usort($order, static fn(int|string $a, int|string $b): int
            => (int) !isset(self::LAB_OWNED_TABLES[$tableInfo['table'][$a]])
            <=> (int) !isset(self::LAB_OWNED_TABLES[$tableInfo['table'][$b]]));
        foreach ($order as $j) {
            $primaryKey = $checkColumn = $tableInfo['primaryKey'][$j];
            $tableName = $tableInfo['table'][$j];

            $emptyTableArray = $this->general->getTableFieldsAsArray($tableName);
            if (empty($emptyTableArray)) {
                continue;
            }
            $dataResultSet = $tableInfo['data'][$j] ?? null;
            if (!is_iterable($dataResultSet)) {
                continue;
            }
            $deletedId = [];
            $controlsNotReplaced = [];
            if ($tableName === 'instrument_controls') {
                $dataResultSet = is_array($dataResultSet) ? $dataResultSet : iterator_to_array($dataResultSet, false);
                $controlsNotReplaced = $this->instrumentsWithMalformedControls($dataResultSet);
            }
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
                // A column holds one value. An array or object here would reach the
                // database layer, which takes some array shapes as SQL, unbound, so the
                // row is skipped whole, before it can change anything.
                if (!self::oneValueEach($data)) {
                    LoggerUtility::logWarning('Skipped a row with a value that is not one value', [
                        'table' => $tableName,
                        'lab_id' => $labId,
                    ]);
                    continue;
                }
                // Ids are strings in these tables. A number would be compared as one,
                // and 1 then matches both '1' and '01', of two different labs. Only a
                // whole number: true or 1.0 is no id, and is refused as it was sent.
                foreach (array_unique(['instrument_id', $primaryKey]) as $idColumn) {
                    if (is_int($data[$idColumn] ?? null) && $idColumn !== 'config_machine_id') {
                        $data[$idColumn] = (string) $data[$idColumn];
                    }
                }
                $data['updated_datetime'] = DateUtility::getCurrentDateTime();

                try {
                    if (isset(self::LAB_OWNED_TABLES[$tableName])) {
                        $this->storeLabOwnedRow($tableName, $primaryKey, $data, $labId);
                    } elseif ($tableName === 'instrument_machines') {
                        $this->storeMachine($data, $labId);
                    } elseif ($tableName === 'lab_storage_history') {
                        $this->storeStorageHistory($data, $resultRow, $labId);
                    } elseif ($tableName === 'instrument_controls') {
                        // Its controls are deleted and sent again whole: a set with a
                        // row that cannot be stored leaves the stored set as it is.
                        if (
                            isset($controlsNotReplaced[
                                $this->controlKey('instrument_id', $data['instrument_id'] ?? '')
                            ])
                        ) {
                            continue;
                        }
                        // Written under the id as stored, the one ownership was decided on.
                        $storedId = $this->ownedInstrumentId($data['instrument_id'] ?? null, $labId, $tableName);
                        if ($storedId === null) {
                            continue;
                        }
                        $data['instrument_id'] = $storedId;
                        if (
                            !isset($deletedId[$this->controlKey('instrument_id', $data['instrument_id'])]) &&
                            !empty($data['instrument_id'])
                        ) {
                            $deletedId[$this->controlKey('instrument_id', $data['instrument_id'])] = true;
                            $this->db->reset();
                            $this->db->whereEq('instrument_id', $data['instrument_id']);
                            $this->db->delete($tableName);
                        }
                        // A blank count is one not entered, as NULL is; the INT column would make it 0.
                        foreach (self::CONTROL_COUNTS as $column) {
                            if (($data[$column] ?? null) === '') {
                                $data[$column] = null;
                            }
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
                    // After a deadlock the server has rolled back the whole sync, rows
                    // before this one too; after a lock wait timeout, this statement. Either
                    // way the sync fails as a whole: the receiver rolls back the rest and
                    // the lab sends it again, as it is not acknowledged.
                    if (self::serverRolledBack($e, (int) $this->db->getLastErrno())) {
                        throw $e;
                    }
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
     * Tables whose rows belong to one lab, by lab_id. A lab changes only its own rows
     * and adds new ones; whose a row is comes from the lab's token, never the row.
     * Matched on the primary key alone, another lab's row with the same id used to be
     * overwritten, and given to the sending lab.
     */
    private const array LAB_OWNED_TABLES = ['instruments' => true, 'lab_storage' => true];

    /** MySQL errors after which the sync cannot be stored whole: deadlock, lock wait timeout. */
    private const array TRANSACTION_ABORTED = [1213, 1205];

    private static function serverRolledBack(Throwable $e, int $lastErrno): bool
    {
        return array_intersect([(int) $e->getCode(), $lastErrno], self::TRANSACTION_ABORTED) !== [];
    }

    /** The control columns that hold a count. */
    private const array CONTROL_COUNTS = [
        'number_of_in_house_controls',
        'number_of_manufacturer_controls',
        'number_of_calibrators',
    ];

    /** @param array<array-key, mixed> $row */
    private static function oneValueEach(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && !is_scalar($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Instruments whose controls cannot all be stored: a row without a test type, with
     * a count that is not a whole number, or with a value that is not one value.
     * Their controls are not replaced.
     *
     * @param array<array-key, mixed> $rows
     * @return array<string, true>
     */
    private function instrumentsWithMalformedControls(array $rows): array
    {
        $malformed = [];
        $testTypes = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_scalar($row['instrument_id'] ?? null)) {
                continue;
            }
            $testType = $row['test_type'] ?? null;
            $countsAreCounts = true;
            foreach (self::CONTROL_COUNTS as $column) {
                $count = $row[$column] ?? null;
                // The columns are MySQL INT: a larger number would be cut down to fit.
                $range = ['options' => ['min_range' => 0, 'max_range' => 2147483647]];
                // Not true or 1.000000000000001 either, which PHP would take for 1.
                $notACount = is_bool($count) || is_float($count)
                    || filter_var($count, FILTER_VALIDATE_INT, $range) === false;
                if ($count !== null && $count !== '' && $notACount) {
                    $countsAreCounts = false;
                }
            }
            // test_type is VARCHAR(255): a longer one would be cut down to fit.
            $testTypeFits = self::instrumentIdFits($row['instrument_id'])
                && is_string($testType) && trim($testType) !== '' && mb_strlen($testType) <= 255;
            $instrument = $this->controlKey('instrument_id', $row['instrument_id']);
            // A second row for a test type would be dropped by the primary key.
            $again = $testTypeFits && isset($testTypes[$instrument][$this->controlKey('test_type', $testType)]);
            if (!$testTypeFits || $again || !self::oneValueEach($row) || !$countsAreCounts) {
                $malformed[$instrument] = true;
            } else {
                $testTypes[$instrument][$this->controlKey('test_type', $testType)] = true;
            }
        }
        return $malformed;
    }

    /** @var array<string, string> value => its key */
    private array $controlKeys = [];

    /** @var array<string, array{0: string, 1: string, 2: bool}|null> table.column => charset, collation, pads */
    private array $collations = [];

    /**
     * The character set and collation a column has as installed, and whether the
     * collation pads. Null when not found as plain names.
     *
     * @return array{0: string, 1: string, 2: bool}|null
     */
    private function collationOf(string $table, string $column): ?array
    {
        if (!array_key_exists("$table.$column", $this->collations)) {
            $found = $this->db->rawQueryOne(
                'SELECT c.CHARACTER_SET_NAME AS charset, c.COLLATION_NAME AS collation, l.PAD_ATTRIBUTE AS pad
                    FROM information_schema.COLUMNS c
                    JOIN information_schema.COLLATIONS l ON l.COLLATION_NAME = c.COLLATION_NAME
                    WHERE c.TABLE_SCHEMA = DATABASE() AND c.TABLE_NAME = ? AND c.COLUMN_NAME = ?',
                [$table, $column]
            );
            $names = [(string) ($found['charset'] ?? ''), (string) ($found['collation'] ?? '')];
            $this->collations["$table.$column"] = preg_match('/^\w+$/', $names[0]) === 1
                && preg_match('/^\w+$/', $names[1]) === 1
                ? [...$names, ($found['pad'] ?? '') === 'PAD SPACE'] : null;
        }
        return $this->collations["$table.$column"];
    }

    /** @var array<string, bool> table and stored instrument id => whether another id is the same there */
    private array $sharedIds = [];

    /**
     * Whether the table takes another stored instrument's id as this one, by its own
     * collation: an older database can have ids that differ in instruments and are
     * one id in instrument_controls or instrument_machines. Only other rows are
     * looked for, so a snapshot without this instrument does not matter. Not a locking
     * read: an id added since can only be one instrumentIdFits() allows, and those,
     * letters, digits and dashes, every case-insensitive collation compares alike, so
     * the instruments key already refuses one that would be the same here.
     */
    private function sharesIdWithAnotherInstrument(string $table, string $storedId): bool
    {
        $collation = $this->collationOf($table, 'instrument_id');
        if ($collation === null) {
            return true;
        }
        [$charset, $name] = $collation;
        return $this->sharedIds["$table\0$storedId"] ??= $this->db->rawQueryOne(
            "SELECT 1 AS found FROM instruments
                WHERE CONVERT(instrument_id USING $charset) COLLATE $name
                    = CONVERT(? USING $charset) COLLATE $name
                AND CAST(instrument_id AS BINARY) <> CAST(? AS BINARY)
                LIMIT 1",
            [$storedId, $storedId]
        ) !== null;
    }

    /**
     * An instrument id or test type as MySQL compares them in its instrument_controls
     * column, by the collation installed: equal keys are one key to the primary key.
     */
    private function controlKey(string $column, mixed $value): string
    {
        $value = (string) $value;
        $collation = $this->collationOf('instrument_controls', $column);
        if ($collation === null) {
            return $value;
        }
        if ($collation[2]) {
            // A padding collation compares without trailing spaces; WEIGHT_STRING keeps them.
            $value = rtrim($value, ' ');
        }
        return $this->controlKeys["$column\0$value"] ??= (string) ($this->db->rawQueryOne(
            "SELECT HEX(WEIGHT_STRING(CONVERT(? USING $collation[0]) COLLATE $collation[1])) AS k",
            [$value]
        )['k'] ?? '');
    }

    /** @var array<string, ?string> instrument id sent => its stored id, if the sending lab's, this call */
    private array $ownedInstruments = [];

    /**
     * A row with no lab yet, as a lab on an older release could store one, becomes
     * the sending lab's, unless claimable() says otherwise. Instrument ids are ULIDs
     * the STS never sends to labs in their sync: knowing one is the lab's claim to it.
     * The first lab to claim one keeps it; an administrator can move it on the
     * instrument's edit page.
     *
     * @param array<string, mixed> $data the row, already limited to the table's columns
     */
    private function storeLabOwnedRow(string $tableName, string $primaryKey, array $data, ?int $labId): void
    {
        $id = $data[$primaryKey] ?? null;
        // Text or a whole number: true or 1.0 would be compared as a number.
        if ($labId === null || $labId <= 0 || !(is_string($id) || is_int($id)) || (string) $id === '') {
            return;
        }
        if ($tableName === 'instruments' && !self::instrumentIdFits($id)) {
            LoggerUtility::logWarning('Skipped an instrument with an id InteLIS does not make', ['lab_id' => $labId]);
            return;
        }
        $data['lab_id'] = $labId;

        $stored = $this->db->rawQueryOne(
            "SELECT `$primaryKey` AS id, lab_id FROM `$tableName` WHERE `$primaryKey` = ?",
            [$id]
        );
        if ($stored === null) {
            // Inserted, not upserted: a row another upload added meanwhile is not
            // overwritten. Not INSERT IGNORE either, which would store a refused value
            // as its default.
            $this->ownedInstruments = [];
            $this->sharedIds = [];
            if (!$this->insertUnlessDuplicate($tableName, $data)) {
                return;
            }
            // Added meanwhile, by another lab or another upload of this one: the row
            // as it is now, locked, decides as below. A plain read could still show
            // the transaction's snapshot, without the row.
            $stored = $this->db->rawQueryOne(
                "SELECT `$primaryKey` AS id, lab_id FROM `$tableName` WHERE `$primaryKey` = ? FOR UPDATE",
                [$id]
            );
            if ($stored === null) {
                return;
            }
        }
        $othersOrUnclaimable = $stored['lab_id'] === null
            ? !self::claimable($tableName, $stored['id'])
            : (int) $stored['lab_id'] !== $labId;
        if ($othersOrUnclaimable) {
            LoggerUtility::logWarning("Skipped another lab's row a lab sent the STS", [
                'table' => $tableName,
                'id' => $id,
                'lab_id' => $labId,
                'owner_lab_id' => $stored['lab_id'] === null ? null : (int) $stored['lab_id'],
            ]);
            return;
        }
        $this->db->rawQuery(
            // Not the key itself: an id MySQL takes as equal, in another spelling,
            // would replace the stored one.
            "UPDATE `$tableName` SET " . implode(', ', array_map(
                static fn(string $column): string => "`$column` = ?",
                array_keys($changes = array_diff_key($data, [$primaryKey => true]))
            )) . " WHERE `$primaryKey` = ? AND (" . (self::claimable($tableName, $stored['id'])
                // An administrator may clear the lab meanwhile: the rule holds in the write too.
                ? 'lab_id IS NULL OR lab_id = ?' : 'lab_id = ?') . ')',
            [...array_values($changes), $stored['id'], $labId]
        );
        $this->ownedInstruments = [];
        $this->sharedIds = [];
    }

    /**
     * Whether a row with no lab yet may become the sending lab's. Not an instrument
     * with a number for an id: labs converted theirs to ULIDs, the STS kept its own,
     * and every lab numbered its instruments from 1, so the number says nothing
     * about whose the instrument is.
     */
    private static function claimable(string $tableName, mixed $id): bool
    {
        return $tableName !== 'instruments' || !is_numeric((string) $id);
    }

    /**
     * Inserts the row. True when another row has its key, which is then for the
     * caller to decide; any other failure throws.
     *
     * @param array<string, mixed> $data
     */
    private function insertUnlessDuplicate(string $tableName, array $data): bool
    {
        try {
            if ($this->db->insert($tableName, $data) !== false) {
                return false;
            }
        } catch (Throwable $e) {
            if (!in_array(self::DUPLICATE_KEY, [(int) $e->getCode(), (int) $this->db->getLastErrno()], true)) {
                throw $e;
            }
            return true;
        }
        if ((int) $this->db->getLastErrno() !== self::DUPLICATE_KEY) {
            throw new \RuntimeException("Could not add a row to $tableName: " . $this->db->getLastError());
        }
        return true;
    }

    private const int DUPLICATE_KEY = 1062;

    /**
     * An instrument id as InteLIS makes them: a ULID with a suffix, or an old number,
     * so letters, digits and dashes, at most VARCHAR(50). Any other id can equal a
     * stored one in one table and not in another, as accents, full-width digits,
     * trailing spaces or older collations decide, or be cut down to another id.
     */
    private static function instrumentIdFits(mixed $instrumentId): bool
    {
        return (is_string($instrumentId) || is_int($instrumentId))
            && preg_match('/^[A-Za-z0-9_-]{1,50}$/D', (string) $instrumentId) === 1;
    }

    /**
     * The instrument's id as stored, if it is the sending lab's once any claim is
     * made, and no other instrument's id is the same in the child table to write.
     */
    private function ownedInstrumentId(mixed $instrumentId, ?int $labId, string $childTable): ?string
    {
        if ($labId === null || $labId <= 0 || !self::instrumentIdFits($instrumentId)) {
            return null;
        }
        $key = (string) $instrumentId;
        if (!isset($this->ownedInstruments[$key])) {
            // An instrument with no lab yet becomes the sending lab's here too: a lab
            // sends an instrument again only when it changes, so its machines and
            // controls may come without it. Same rule as storeLabOwnedRow().
            // claimable() on the stored id, as MySQL matches it to the one sent.
            $stored = $this->db->rawQueryOne(
                'SELECT instrument_id FROM instruments WHERE instrument_id = ? AND lab_id IS NULL',
                [$key]
            );
            if ($stored !== null && self::claimable('instruments', $stored['instrument_id'])) {
                $this->db->rawQuery(
                    'UPDATE instruments SET lab_id = ? WHERE instrument_id = ? AND lab_id IS NULL',
                    [$labId, $stored['instrument_id']]
                );
            }
            $owned = $this->db->rawQueryOne(
                // Locked to the end of the sync: an instrument moved to another lab
                // meanwhile keeps its machines and controls.
                'SELECT instrument_id FROM instruments WHERE instrument_id = ? AND lab_id = ? FOR UPDATE',
                [$key, $labId]
            );
            $this->ownedInstruments[$key] = $owned === null ? null : (string) $owned['instrument_id'];
            if ($owned === null) {
                LoggerUtility::logWarning("Skipped a row for another lab's instrument a lab sent the STS", [
                    'instrument_id' => $key,
                    'lab_id' => $labId,
                ]);
            }
        }
        $storedId = $this->ownedInstruments[$key];
        if ($storedId === null) {
            return null;
        }
        if ($this->sharesIdWithAnotherInstrument($childTable, $storedId)) {
            LoggerUtility::logWarning('Skipped a row for an instrument whose id is another one\'s there', [
                'table' => $childTable,
                'instrument_id' => $key,
                'lab_id' => $labId,
            ]);
            return null;
        }
        return $storedId;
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
    private function storeMachine(array $data, ?int $labId): void
    {
        $instrumentId = $data['instrument_id'] ?? null;
        $name = $data['config_machine_name'] ?? null;
        $sentId = $data['config_machine_id'] ?? null;
        $machineId = is_bool($sentId) || is_float($sentId) ? false : filter_var(
            $data['config_machine_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 2147483647]]
        );
        // config_machine_name is NOT NULL: without one MySQL would store ''.
        $nameFits = is_string($name) && mb_strlen($name) <= 255;
        if (empty($instrumentId) || $machineId === false || !$nameFits) {
            // Stored without both, each resend would add another copy.
            return;
        }
        // After the row is known to be a machine: a malformed row claims nothing. What
        // makes the instrument the lab's is that it knows the id, not that this
        // machine is stored, so one the old key drops below still leaves the claim.
        // Written under the id as stored, the one ownership was decided on.
        $instrumentId = $this->ownedInstrumentId($instrumentId, $labId, 'instrument_machines');
        if ($instrumentId === null) {
            return;
        }
        $data['instrument_id'] = $instrumentId;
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
        'api_token_exipiration_days', 'force_password_reset', 'app_access', 'api_integration_account',
        'testing_lab_id',
        'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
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
        if ($userId === '' || !UsersService::labMaySendUserId($userId, $labId)) {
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
