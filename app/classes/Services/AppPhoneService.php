<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Gives each installation of InteLIS Mobile a short number of its own, which the app puts
 * into the codes of its new samples, such as AVL2612-023-0001.
 *
 * A new installation on the same phone gets a new number: it has lost its counter, so with
 * the old number it would make codes that are already on tubes.
 */
final readonly class AppPhoneService
{
    public function __construct(private DatabaseService $db)
    {
    }

    /** @return int|null null when the app does not say which installation it is */
    public function phoneId(mixed $installationId, string $deviceId): ?int
    {
        if (!is_string($installationId) || preg_match('/^[A-Za-z0-9-]{16,64}$/D', $installationId) !== 1) {
            return null;
        }
        $phoneId = $this->savedPhoneId($installationId);
        if ($phoneId === null) {
            // Two requests of one phone can arrive together. The second one adds nothing.
            $this->db->rawQuery(
                'INSERT IGNORE INTO app_phones (installation_id, device_id) VALUES (?, ?)',
                [$installationId, mb_substr($deviceId, 0, 100)]
            );
            $phoneId = $this->savedPhoneId($installationId);
        }
        return $phoneId;
    }

    private function savedPhoneId(string $installationId): ?int
    {
        $row = $this->db->rawQueryOne(
            'SELECT phone_id FROM app_phones WHERE installation_id = ?',
            [$installationId]
        );
        return isset($row['phone_id']) ? (int) $row['phone_id'] : null;
    }
}
