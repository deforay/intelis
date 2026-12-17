<?php

namespace App\Services;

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
     * Rows changed after $lastSync, and rows that never recorded a change.
     *
     * @param mixed $lastSync the last sync the STS accepted; empty sends every row
     * @return list<array<string, mixed>>
     */
    public function changed(string $table, mixed $lastSync): array
    {
        $this->db->reset();
        $this->whereChangedSince($lastSync);
        return $this->db->get($table) ?: [];
    }

    /**
     * How a user signs in on the lab: the STS never takes it, so it is not sent.
     */
    public const array USER_COLUMNS_NOT_SENT = [
        'login_id', 'password', 'role_id', 'status', 'api_token', 'api_token_generated_datetime',
        'api_token_exipiration_days', 'force_password_reset', 'app_access',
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
     * @return list<array<string, mixed>>
     */
    public function users(mixed $lastSync): array
    {
        $this->db->reset();
        $this->whereChangedSince($lastSync);
        $users = [];
        foreach ($this->db->get('user_details') ?: [] as $user) {
            $users[] = array_diff_key($user, array_flip(self::USER_COLUMNS_NOT_SENT));
        }
        return $users;
    }

    /**
     * @param string $column the column the watermark is kept on; rows are ordered by it
     * @param mixed $sentUpTo the watermark; empty when nothing has been sent yet
     * @param bool $fromStart a forced sync: start over from the first row
     * @return list<array<string, mixed>>
     */
    public function next(string $table, string $column, mixed $sentUpTo, int $limit, bool $fromStart = false): array
    {
        $this->db->reset();
        if (!$fromStart && !empty($sentUpTo)) {
            $this->db->whereRaw("`$column` > ?", [$sentUpTo]);
        }
        $this->db->orderBy($column, 'ASC');
        return $this->db->get($table, $limit) ?: [];
    }

    private function whereChangedSince(mixed $lastSync): void
    {
        if (!empty($lastSync)) {
            $this->db->whereRaw('(`updated_datetime` > ? OR `updated_datetime` IS NULL)', [$lastSync]);
        }
    }
}
