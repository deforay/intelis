<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * Keeps what InteLIS knows about the tablets with InteLIS Mobile.
 *
 * Gives each installation of InteLIS Mobile a short number of its own, which the app puts
 * into the codes of its new samples, such as AVL2612-023-0001.
 *
 * A new installation on the same tablet gets a new number: it has lost its counter, so with
 * the old number it would make codes that are already on tubes.
 */
final readonly class AppTabletService
{
    /** A tablet makes many calls in one sync. The time of its last call is this exact. */
    private const SEEN_EVERY_SECONDS = 300;

    public function __construct(private DatabaseService $db, private CommonService $general)
    {
    }

    /** @return int|null null when the app does not say which installation it is */
    public function tabletId(mixed $installationId, string $deviceId): ?int
    {
        if (!is_string($installationId) || preg_match('/^[A-Za-z0-9-]{16,64}$/D', $installationId) !== 1) {
            return null;
        }
        $tabletId = $this->savedTabletId($installationId);
        if ($tabletId === null) {
            // Two requests of one tablet can arrive together. The second one adds nothing.
            $this->db->rawQuery(
                'INSERT IGNORE INTO app_phones (installation_id, device_id) VALUES (?, ?)',
                [$installationId, mb_substr($deviceId, 0, 100)]
            );
            $tabletId = $this->savedTabletId($installationId);
        }
        return $tabletId;
    }

    /**
     * Notes the app version, the user and the time of a call from the app. Another client names no
     * device, so it leaves no row. What a call does not say stays as it was. A failure here must not fail the call.
     *
     * @return bool true when an administrator blocked this tablet
     */
    public function noteCall(ServerRequestInterface $request, string $userId): bool
    {
        $isBlocked = false;
        $deviceId = trim($request->getHeaderLine('deviceId'));
        if (preg_match('/^[A-Za-z0-9._:-]{4,100}$/D', $deviceId) !== 1) {
            return false;
        }
        $tablet = [
            'app_version' => self::header($request, 'appVersion', 20),
            'os_version' => self::header($request, 'osVersion', 20),
            'model' => self::header($request, 'deviceModel', 100),
            'last_user_id' => $userId,
        ];
        try {
            $saved = $this->db->rawQueryOne('SELECT * FROM app_devices WHERE device_id = ?', [$deviceId]) ?: [];
            $lastSeen = strtotime((string) ($saved['last_seen_datetime'] ?? '')) ?: 0;
            $blockedAt = strtotime((string) ($saved['blocked_datetime'] ?? '')) ?: 0;
            $isBlocked = $blockedAt > 0;
            if ($isBlocked) {
                // The lab of the last user may unblock the tablet. A refused user must not change that.
                $tablet['last_user_id'] = $saved['last_user_id'] ?? $userId;
            }
            $sent = array_filter($tablet, static fn(?string $value): bool => $value !== null);
            $isSame = array_intersect_key($saved, $sent) == $sent;
            // The first call after a block is noted at once: the page tells whether the tablet knows of it.
            if ($isSame && $lastSeen > $blockedAt && abs(time() - $lastSeen) < self::SEEN_EVERY_SECONDS) {
                return $isBlocked;
            }
            $now = DateUtility::getCurrentDateTime();
            $this->db->rawQuery(
                'INSERT INTO app_devices
                    (device_id, app_version, os_version, model, last_user_id, first_seen_datetime, last_seen_datetime)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE app_version = COALESCE(VALUES(app_version), app_version),
                    os_version = COALESCE(VALUES(os_version), os_version), model = COALESCE(VALUES(model), model),
                    last_user_id = VALUES(last_user_id),
                    last_seen_datetime = VALUES(last_seen_datetime)',
                [$deviceId, ...array_values($tablet), $now, $now]
            );
        } catch (Throwable $e) {
            // The code of a server can be newer than its database for a short time.
            LoggerUtility::logError('Could not note the call of a tablet: ' . $e->getMessage());
        }
        return $isBlocked;
    }

    /** @return bool false when the user does not see this tablet on the Tablets page */
    public function setBlocked(string $deviceId, bool $block): bool
    {
        if (!in_array($deviceId, array_column($this->tablets(), 'device_id'), true)) {
            return false;
        }
        // A second Block keeps the time of the first one.
        $this->db->rawQuery(
            $block
                ? 'UPDATE app_devices SET blocked_datetime = COALESCE(blocked_datetime, ?) WHERE device_id = ?'
                : 'UPDATE app_devices SET blocked_datetime = NULL WHERE device_id = ?',
            $block ? [DateUtility::getCurrentDateTime(), $deviceId] : [$deviceId]
        );
        return true;
    }

    /**
     * The tablets, last seen first. A cloud-LIS lab operator sees those of their own lab's users.
     *
     * @return list<array<string, mixed>>
     */
    public function tablets(): array
    {
        $tablets = $this->db->rawQuery('SELECT * FROM app_devices ORDER BY last_seen_datetime DESC') ?: [];
        // Read one table at a time: their collations can differ, and MySQL then refuses to join them.
        $users = [];
        $userIds = array_values(array_unique(array_filter(array_column($tablets, 'last_user_id'))));
        $scope = $this->general->labAdminScopeWhere('testing_lab_id', 'u');
        if ($userIds !== []) {
            $users = array_column($this->db->rawQuery(
                'SELECT u.user_id, u.user_name, r.role_name, f.facility_name AS lab_name
                   FROM user_details u
                   LEFT JOIN roles r ON r.role_id = u.role_id
                   LEFT JOIN facility_details f ON f.facility_id = u.testing_lab_id
                  WHERE u.user_id IN (' . implode(', ', array_fill(0, count($userIds), '?')) . ')'
                . ($scope !== '' ? " AND $scope" : ''),
                $userIds
            ) ?: [], null, 'user_id');
        }
        // A new installation has the higher number.
        $numbers = array_column($this->db->rawQuery(
            'SELECT device_id, MAX(phone_id) AS phone_id FROM app_phones WHERE device_id IS NOT NULL GROUP BY device_id'
        ) ?: [], 'phone_id', 'device_id');

        $list = [];
        foreach ($tablets as $tablet) {
            $user = $users[$tablet['last_user_id']] ?? null;
            if ($user === null && $scope !== '') {
                continue;
            }
            $list[] = $tablet + [
                'user_name' => $user['user_name'] ?? null,
                'role_name' => $user['role_name'] ?? null,
                'lab_name' => $user['lab_name'] ?? null,
                'phone_id' => $numbers[$tablet['device_id']] ?? null,
            ];
        }
        return $list;
    }

    public static function blockedMessage(): string
    {
        return _translate('This tablet is blocked in InteLIS. Ask your InteLIS administrator.');
    }

    private static function header(ServerRequestInterface $request, string $name, int $length): ?string
    {
        $value = mb_substr(trim(mb_scrub($request->getHeaderLine($name))), 0, $length);
        return $value === '' ? null : $value;
    }

    private function savedTabletId(string $installationId): ?int
    {
        $row = $this->db->rawQueryOne(
            'SELECT phone_id FROM app_phones WHERE installation_id = ?',
            [$installationId]
        );
        return isset($row['phone_id']) ? (int) $row['phone_id'] : null;
    }
}
