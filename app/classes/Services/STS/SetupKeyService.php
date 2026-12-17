<?php

declare(strict_types=1);

namespace App\Services\STS;

use App\Services\DatabaseService;

/**
 * Setup keys: one-time keys an STS admin gives a lab to connect a new or
 * reinstalled LIS. A key names the lab, so the LIS needs no lab picker, and
 * the STS hands a lab's token only to someone the admin gave a key to.
 *
 * A key is 16 random digits, shown in four groups: 4821-0937-5562-1048. It
 * works once, for KEY_DAYS days, and a new key for a lab replaces the one
 * before. Only a hash is stored, in a table that never leaves the STS.
 */
final class SetupKeyService
{
    public const int KEY_DIGITS = 16;
    public const int KEY_DAYS = 7;

    private const string TABLE = 'sts_setup_keys';

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /** A new key for the lab, as the admin reads it out. Earlier unused keys stop working. */
    public function create(int $labId, string $createdBy): string
    {
        $digits = '';
        for ($i = 0; $i < self::KEY_DIGITS; $i++) {
            $digits .= (string) random_int(0, 9);
        }
        $now = date('Y-m-d H:i:s');

        $this->db->beginTransaction();
        try {
            $this->revoke($labId);
            $this->db->insert(self::TABLE, [
                'key_hash' => self::hash($digits),
                'facility_id' => $labId,
                'expires_at' => date('Y-m-d H:i:s', strtotime($now . ' +' . self::KEY_DAYS . ' days')),
                'created_at' => $now,
                'created_by' => $createdBy,
            ]);
            $this->db->commitTransaction();
        } catch (\Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }

        return self::format($digits);
    }

    /** Stops the lab's unused keys working. Returns how many there were. */
    public function revoke(int $labId): int
    {
        $this->db->rawQuery(
            "UPDATE " . self::TABLE . " SET revoked_at = ?
                WHERE facility_id = ? AND used_at IS NULL AND revoked_at IS NULL",
            [date('Y-m-d H:i:s'), $labId]
        );
        return $this->db->count;
    }

    /**
     * Uses up the key and returns the lab it was made for, or null when the
     * key is wrong, used, replaced or expired. Two requests with one key can
     * not both win: only one update marks it used.
     */
    public function redeem(string $presented): ?int
    {
        $digits = self::normalize($presented);
        if ($digits === null) {
            return null;
        }
        $hash = self::hash($digits);
        $now = date('Y-m-d H:i:s');

        $this->db->rawQuery(
            "UPDATE " . self::TABLE . " SET used_at = ?
                WHERE key_hash = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > ?",
            [$now, $hash, $now]
        );
        if ($this->db->count !== 1) {
            return null;
        }
        $row = $this->db->rawQueryOne("SELECT facility_id FROM " . self::TABLE . " WHERE key_hash = ?", [$hash]);
        return (int) $row['facility_id'];
    }

    /** When the lab's waiting key expires, or null when it has none. */
    public function waitingKeyExpiry(int $labId): ?string
    {
        $row = $this->db->rawQueryOne(
            "SELECT MAX(expires_at) AS expires_at FROM " . self::TABLE . "
                WHERE facility_id = ? AND used_at IS NULL AND revoked_at IS NULL AND expires_at > ?",
            [$labId, date('Y-m-d H:i:s')]
        );
        return $row['expires_at'] ?? null;
    }

    /**
     * The key's 16 digits, from what someone typed: hyphens, spaces and dots
     * are dropped. Null when that leaves anything but 16 digits.
     */
    public static function normalize(string $presented): ?string
    {
        $digits = preg_replace('/[\s.\-]+/u', '', $presented);
        return preg_match('/^\d{' . self::KEY_DIGITS . '}$/D', (string) $digits) === 1 ? $digits : null;
    }

    public static function format(string $digits): string
    {
        return implode('-', str_split($digits, 4));
    }

    private static function hash(string $digits): string
    {
        return hash('sha256', $digits);
    }
}
