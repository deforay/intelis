<?php

namespace App\Services;

use App\Utilities\DateUtility;

/**
 * The rows the lab sends the STS with its metadata (app/tasks/remote/lab-metadata-sender.php).
 *
 * The small tables (storage, instruments, users) go as the rows changed since the last
 * sync the STS accepted. The append-only tables (instrument activity, daily instrument
 * usage, sample storage history) keep a watermark each of the last row the STS
 * accepted, and a run sends what lies past it, oldest first, capped, so a backlog goes
 * over several runs rather than as one payload held in memory.
 */
final class LabMetadataBatchReader
{
    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * Rows changed at or after $lastSync, and rows that never recorded a change.
     *
     * At, not only after: times are kept to the second, so a row saved in the
     * same second as the last sync's time, after that sync read the table, was
     * never sent. The STS stores each row in place, so a row sent again changes
     * nothing there.
     *
     * @param mixed $lastSync the last sync the STS accepted; empty sends every row
     * @return list<array<string, mixed>>
     */
    public function changed(string $table, mixed $lastSync): array
    {
        if ($table === 'instrument_controls') {
            return $this->instrumentControls($lastSync);
        }
        $this->db->reset();
        $this->whereChangedSince($lastSync);
        return $this->db->get($table) ?: [];
    }

    /**
     * Every control of each instrument with a control changed since $lastSync.
     *
     * The STS replaces an instrument's controls with the ones it receives. An
     * instrument's controls are saved one by one, so they can carry different
     * times, and a sync between two of them sent only the later ones: the STS
     * then dropped the rest.
     *
     * @return list<array<string, mixed>>
     */
    private function instrumentControls(mixed $lastSync): array
    {
        $this->db->reset();
        if (!empty($lastSync)) {
            $this->db->whereRaw(
                '`instrument_id` IN (SELECT `instrument_id` FROM `instrument_controls`
                    WHERE `updated_datetime` >= ? OR `updated_datetime` IS NULL)',
                [$lastSync]
            );
        }
        $this->db->orderBy('instrument_id', 'ASC');
        return $this->db->get('instrument_controls') ?: [];
    }

    /**
     * The instruments changed since $lastSync that have no controls. Controls
     * that were deleted leave no row to send, so the STS is told by name whose
     * controls to delete. Read it after the controls: ones deleted in between
     * are then in both, and the STS deletes last.
     *
     * @return list<string> instrument ids
     */
    public function instrumentsWithoutControls(mixed $lastSync): array
    {
        $this->db->reset();
        $this->whereChangedSince($lastSync);
        $this->db->whereRaw(
            'NOT EXISTS (SELECT 1 FROM `instrument_controls`
                WHERE `instrument_controls`.`instrument_id` = `instruments`.`instrument_id`)'
        );
        $this->db->orderBy('instrument_id', 'ASC');
        return array_column($this->db->get('instruments', null, ['instrument_id']) ?: [], 'instrument_id');
    }

    /**
     * How a user signs in on the lab: the STS never takes it, so it is not sent.
     */
    public const array USER_COLUMNS_NOT_SENT = [
        'login_id', 'password', 'role_id', 'status', 'api_token', 'api_token_generated_datetime',
        'api_token_exipiration_days', 'force_password_reset', 'app_access', 'api_integration_account',
        'api_token_previous', 'api_token_previous_until', 'api_token_previous_last_used',
    ];

    /**
     * Users changed after $lastSync, as changed() reads them, without how they
     * sign in.
     *
     * Every user goes, so STS reports can name whoever tested, reviewed or
     * approved a result. Only active users with a login used to go, but a
     * tester an instrument import adds has no login, and a user who left is
     * still named on the results they worked on.
     *
     * A facility's contact is not sent: the STS keeps it, and the lab's copy
     * is whatever the STS last sent, which would undo the STS's later edits.
     *
     * @return list<array<string, mixed>>
     */
    public function users(mixed $lastSync): array
    {
        $this->db->reset();
        $this->whereChangedSince($lastSync);
        $this->db->whereRaw('NOT ' . UsersService::FACILITY_CONTACT_SQL);
        $users = [];
        foreach ($this->db->get('user_details') ?: [] as $user) {
            $users[] = array_diff_key($user, array_flip(self::USER_COLUMNS_NOT_SENT));
        }
        return $users;
    }

    /**
     * The next batch of a batched table, and the watermarks it moves to.
     *
     * The watermarks follow the last row sent, not the clock, so rows written
     * while a run is in flight go on the next one. A table with an id watermark
     * goes on from the time and id of its last row sent. One with no column for
     * that id yet, before 5.9.21, waits: a second holding a full batch was read
     * again on every run, and the sync never got past it.
     *
     * A table whose rows are revised in place keeps its id only past a second
     * that ended before the run began. Otherwise it reads that second again,
     * since a row sent in it can still change within it.
     *
     * @param array{deltaColumn: string, watermark: string, limit: int, idColumn?: string,
     *     idWatermark?: string, revisedInPlace?: bool} $spec
     * @param array<string, mixed> $instance the instance row, which holds the watermarks
     * @param string|null $runStartedAt when the run began, before it read any table
     * @return array{list<array<string, mixed>>, array<string, mixed>} the rows, and the
     *     instance columns to set once the STS has them
     */
    public function nextBatch(
        string $table,
        array $spec,
        array $instance,
        bool $fromStart = false,
        ?string $runStartedAt = null
    ): array {
        $idColumn = $spec['idColumn'] ?? null;
        $idWatermark = $spec['idWatermark'] ?? null;
        if ($idWatermark !== null && !array_key_exists($idWatermark, $instance)) {
            return [[], []];
        }
        $rows = $this->next(
            $table,
            $spec['deltaColumn'],
            $instance[$spec['watermark']] ?? null,
            $spec['limit'],
            $fromStart,
            $idColumn,
            $idWatermark !== null ? ($instance[$idWatermark] ?? null) : null
        );
        if ($rows === []) {
            return [[], []];
        }
        $last = end($rows);
        if (($last[$spec['deltaColumn']] ?? null) === null) {
            // Only a sync from the start reads rows with no time, and they come first.
            return [$rows, []];
        }
        $watermarks = [$spec['watermark'] => $last[$spec['deltaColumn']]];
        if ($idWatermark !== null && $idColumn !== null) {
            $closed = (string) $last[$spec['deltaColumn']] < ($runStartedAt ?? DateUtility::getCurrentDateTime());
            $watermarks[$idWatermark] = empty($spec['revisedInPlace']) || $closed ? ($last[$idColumn] ?? null) : null;
        }
        return [$rows, $watermarks];
    }

    /**
     * The next batch past the watermark, oldest first.
     *
     * Instrument events stored together share one time, so for those the
     * watermark is the time and the id of the last row sent, and rows are read
     * by time then id. By time alone, a batch that stopped partway through a
     * second went on after it, and the rest of that second was never sent.
     *
     * @param string $column the column the watermark is kept on; rows are ordered by it
     * @param mixed $sentUpTo the watermark; empty when nothing has been sent yet
     * @param bool $fromStart a forced sync: start over from the first row
     * @param string|null $idColumn the table's own id, for a $column many rows can share
     * @param mixed $sentUpToId the id of the last row sent at $sentUpTo; empty before
     *        the lab kept one, when that whole second is read again
     * @return list<array<string, mixed>>
     */
    public function next(
        string $table,
        string $column,
        mixed $sentUpTo,
        int $limit,
        bool $fromStart = false,
        ?string $idColumn = null,
        mixed $sentUpToId = null
    ): array {
        $this->db->reset();
        if (!$fromStart && !empty($sentUpTo)) {
            if ($idColumn === null) {
                $this->db->whereRaw("`$column` > ?", [$sentUpTo]);
            } elseif ($sentUpToId === null || $sentUpToId === '') {
                // The STS keeps each row once, so a row sent again changes nothing there.
                $this->db->whereRaw("`$column` >= ?", [$sentUpTo]);
            } else {
                $this->db->whereRaw(
                    "(`$column` > ? OR (`$column` = ? AND `$idColumn` > ?))",
                    [$sentUpTo, $sentUpTo, $sentUpToId]
                );
            }
        }
        $this->db->orderBy($column, 'ASC');
        if ($idColumn !== null) {
            $this->db->orderBy($idColumn, 'ASC');
        }
        return $this->db->get($table, $limit) ?: [];
    }

    /**
     * The watermarks of the rows that the STS says it stored. An older STS ignores
     * rows it does not know and still answers with success, so those are sent again.
     *
     * @param array<string, array<string, mixed>> $waiting watermarks by payload key
     * @return array<string, mixed>
     */
    public static function confirmed(array $waiting, string $answer): array
    {
        $stored = json_decode($answer, true)['stored'] ?? [];
        return array_merge(...array_values(array_intersect_key($waiting, array_flip((array) $stored))));
    }

    /**
     * Saves what the STS accepted, for the next run to go on from. Call it only
     * once the STS has the rows: what was not saved is sent again, but a row
     * saved as sent is not.
     *
     * @param array<string, mixed> $watermarks the instance columns nextBatch() gave
     *        for the batches sent; a table with nothing new has none and keeps its own
     * @param string $syncStartedAt when the run began, before it read any table: a
     *        row changed since then goes on the next run
     */
    public function saveSent(array $watermarks, string $syncStartedAt, ?string $instanceId): void
    {
        $this->db->reset();
        $this->db->whereEq('vlsm_instance_id', $instanceId);
        $this->db->update('s_vlsm_instance', ['last_lab_metadata_sync' => $syncStartedAt] + $watermarks);
    }

    private function whereChangedSince(mixed $lastSync): void
    {
        if (!empty($lastSync)) {
            $this->db->whereRaw('(`updated_datetime` >= ? OR `updated_datetime` IS NULL)', [$lastSync]);
        }
    }
}
