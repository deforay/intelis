<?php

declare(strict_types=1);

namespace App\Services\STS;

use App\Services\ApiService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Utilities\StsUrlUtility;
use App\Utilities\FileCacheUtility;

/**
 * On a LIS: connects this LIS to its STS with a setup key from an STS admin.
 * The STS answers with the lab's id, name and token, and this saves them.
 */
final class LabConnectService
{
    /** Connected: the lab id and token are saved. */
    public const string CONNECTED = 'connected';
    /** The key is wrong, used, replaced or expired. Ask for it again. */
    public const string REFUSED = 'refused';
    /** The STS is older than setup keys: pick the lab from a list instead. */
    public const string UNSUPPORTED = 'unsupported';
    /** No answer, or one this LIS does not understand. */
    public const string FAILED = 'failed';
    /** probe(): the STS takes setup keys. Ask for one. */
    public const string READY = 'ready';

    /**
     * The lab's name as the STS gave it on connect, kept with the lab id it
     * was given for, as JSON: another way of picking the lab changes only the
     * id, and the name then names another lab.
     */
    private const string LAB_NAME = 'sc_testing_lab_name';

    public function __construct(
        private readonly DatabaseService $db,
        private readonly ApiService $apiService,
        private readonly FileCacheUtility $fileCache
    ) {
    }

    /**
     * Whether the STS takes setup keys, asked before anyone types one: an STS
     * older than setup keys has no way to make one. READY, UNSUPPORTED or FAILED.
     */
    public function probe(string $stsUrl): string
    {
        // No key is no key: a newer STS refuses it with 401, an older one has no such page.
        return match ($this->post($stsUrl, '')) {
            401 => self::READY,
            404 => self::UNSUPPORTED,
            default => self::FAILED,
        };
    }

    /**
     * $saveAddress saves the STS's address with the token it gave. It runs only
     * once the STS took the key, and returns what undoes it, or null for nothing
     * to undo. When it throws, no token is saved. See changeAddress().
     *
     * @param (callable(): ?callable)|null $saveAddress
     * @return array{result: string, labId?: int, labName?: string}
     */
    public function connect(string $stsUrl, string $setupKey, ?callable $saveAddress = null): array
    {
        $digits = SetupKeyService::normalize($setupKey);
        if ($digits === null) {
            // Typing errors are caught here, and use none of the STS's attempts.
            return ['result' => self::REFUSED];
        }

        $answer = null;
        $status = $this->post($stsUrl, $digits, $answer);
        if ($status === 404) {
            return ['result' => self::UNSUPPORTED];
        }
        if ($status === 401) {
            return ['result' => self::REFUSED];
        }

        $body = $status === 200 ? JsonUtility::decodeJson((string) ($answer['body'] ?? ''), true) : null;
        $labId = (int) ($body['labId'] ?? 0);
        $token = trim((string) ($body['token'] ?? ''));
        if (($body['status'] ?? '') !== 'success' || $labId <= 0 || $token === '') {
            return ['result' => self::FAILED];
        }

        $labName = trim((string) ($body['labName'] ?? ''));
        $this->saveConnection($labId, $token, $labName, $saveAddress);

        return ['result' => self::CONNECTED, 'labId' => $labId, 'labName' => $labName];
    }

    /**
     * The lab this LIS is connected as, or null when it still needs a setup
     * key. Connected means a lab chosen and a token for it, one the STS has
     * not refused. The name is the one the STS gave on connect: the facility
     * list can still be another STS's, whose lab of that id is another lab.
     * For a lab connected before the name was kept, or by picking it from the
     * list, the name is the facility list's, and null until it is downloaded.
     *
     * @return array{labId: int, labName: ?string}|null
     */
    public function connectedLab(): ?array
    {
        $this->db->whereEq('name', 'sc_testing_lab_id');
        $labId = (int) $this->db->getValue('system_config', 'value');
        $instance = $this->db->rawQueryOne('SELECT sts_token, sts_token_refused_at FROM s_vlsm_instance LIMIT 1');
        $token = (string) ($instance['sts_token'] ?? '');
        if ($labId <= 0 || $token === '' || !empty($instance['sts_token_refused_at'])) {
            return null;
        }
        $this->db->whereEq('name', self::LAB_NAME);
        $given = json_decode((string) $this->db->getValue('system_config', 'value'), true);
        $name = is_array($given) && (int) ($given['labId'] ?? 0) === $labId
            ? trim((string) ($given['labName'] ?? ''))
            : '';
        // No name from the STS: the facility list's.
        if ($name === '') {
            $name = (string) ($this->db->rawQueryOne(
                'SELECT facility_name FROM facility_details WHERE facility_id = ?',
                [$labId]
            )['facility_name'] ?? '');
        }
        return ['labId' => $labId, 'labName' => $name !== '' ? $name : null];
    }

    /**
     * Whether two addresses name one STS. An STS is its scheme, host and port,
     * as StsUrlUtility::base() reads them: case, a default port and a path do
     * not make another STS. An empty address names no STS, so matches none.
     */
    public static function sameSts(string $a, string $b): bool
    {
        $key = static function (string $url): string {
            $parts = parse_url((string) StsUrlUtility::base($url));
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
                return '';
            }
            $scheme = strtolower($parts['scheme']);
            $port = $parts['port'] ?? null;
            $default = ['http' => 80, 'https' => 443][$scheme] ?? null;
            $port = $port === null || $port === $default ? '' : ':' . $port;
            return $scheme . '://' . strtolower($parts['host']) . $port;
        };
        return $key($a) !== '' && $key($a) === $key($b);
    }

    /** POSTs the key to connect.php, and returns the HTTP status (0 for no answer). */
    private function post(string $stsUrl, string $digits, mixed &$answer = null): int
    {
        $answer = $this->apiService->post(
            rtrim($stsUrl, '/') . '/remote/v2/connect.php',
            ['setupKey' => $digits],
            returnWithStatusCode: true
        );
        return (int) ($answer['httpStatusCode'] ?? 0);
    }

    /**
     * Saves this LIS's STS token. A new install has no instance row until the
     * web setup saves its admin, so this adds it then.
     */
    public function saveToken(string $token): void
    {
        $this->db->beginTransaction();
        try {
            $this->writeInstance(['sts_token' => $token]);
            $this->db->commitTransaction();
        } catch (\Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
    }

    /**
     * Replaces this LIS's instance row with one made of $fields, as the web
     * setup registers the instance. The STS token the row held stays: a setup
     * key may have saved it, and the STS has replaced the one before.
     *
     * The same locks as writeInstance(), in the same order, so a token saved at
     * the same time, as by sts-setup, waits until this commits, or this waits
     * for it and keeps its token. Another order could deadlock the two.
     *
     * $labId is the lab picked in the web setup. It is saved only when the row
     * held no token, since a token is for the lab saved with it. The locks cover
     * this too, so it never replaces the lab a token saved meanwhile is for.
     *
     * @param array<string, mixed> $fields
     * @return string the token kept, or '' when the row held none
     */
    public function replaceInstance(array $fields, ?string $labId = null): string
    {
        $this->db->beginTransaction();
        try {
            $this->db->rawQueryOne("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
            $this->db->rawQueryOne('SELECT COUNT(*) AS n FROM s_vlsm_instance FOR UPDATE');
            $token = trim((string) ($this->db->rawQueryOne(
                'SELECT sts_token FROM s_vlsm_instance LIMIT 1'
            )['sts_token'] ?? ''));
            if ($token !== '') {
                $fields['sts_token'] = $token;
            }
            $this->db->rawQuery('DELETE FROM s_vlsm_instance');
            $this->db->insert('s_vlsm_instance', $fields);
            if ($token === '' && $labId !== null && $labId !== '') {
                $this->db->whereEq('name', 'sc_testing_lab_id');
                $this->db->update('system_config', ['value' => $labId]);
            }
            $this->db->commitTransaction();
        } catch (\Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
        return $token;
    }

    /**
     * Writes the instance row, adding it when there is none. Call inside a
     * transaction.
     *
     * One run at a time, so one install never gets two instance ids. The lab
     * id's config row is always there, and locking it makes a second run wait
     * until the first commits. Locking the empty table alone does not: gap
     * locks do not block each other, so both runs would read no row. The count
     * is a locking read too, so it sees the row the first run added.
     *
     * @param array<string, mixed> $fields
     */
    private function writeInstance(array $fields): void
    {
        $this->db->rawQueryOne("SELECT value FROM system_config WHERE name = 'sc_testing_lab_id' FOR UPDATE");
        $rows = (int) ($this->db->rawQueryOne('SELECT COUNT(*) AS n FROM s_vlsm_instance FOR UPDATE')['n'] ?? 0);
        if ($rows === 0) {
            $this->db->insert('s_vlsm_instance', $fields + [
                'vlsm_instance_id' => MiscUtility::generateULID(),
                'instance_added_on' => DateUtility::getCurrentDateTime(),
            ]);
        } else {
            $this->db->update('s_vlsm_instance', $fields);
        }
    }

    /**
     * Writes another STS's address. The earlier STS's token goes first, so a sync
     * or a stop in between never pairs it with the new address. It comes back when
     * the write fails, or when the callable returned here undoes the change.
     *
     * @param callable(): void $write
     * @param callable(): void $writeEarlier puts the earlier address back
     * @return callable(): void
     */
    public function changeAddress(callable $write, callable $writeEarlier): callable
    {
        $oldToken = (string) $this->db->getValue('s_vlsm_instance', 'sts_token');
        $this->db->update('s_vlsm_instance', ['sts_token' => null]);
        $putTokenBack = function () use ($oldToken): void {
            if ($oldToken !== '') {
                // Never over a token saved meanwhile, as by sts-setup.
                $this->db->rawQuery('UPDATE s_vlsm_instance SET sts_token = ? WHERE sts_token IS NULL', [$oldToken]);
            }
        };
        try {
            $write();
        } catch (\Throwable $e) {
            $putTokenBack();
            throw $e;
        }
        return static function () use ($writeEarlier, $putTokenBack): void {
            // The address first: if that fails, the token must not come back.
            $writeEarlier();
            $putTokenBack();
        };
    }

    private function saveConnection(int $labId, string $token, string $labName, ?callable $saveAddress): void
    {
        // Before the transaction: other processes must see the old token gone by then.
        $undoAddress = $saveAddress !== null ? $saveAddress() : null;
        try {
            // In the try: a lost connection fails here, with the address already changed.
            $this->db->beginTransaction();
            $this->writeInstance(['sts_token' => $token, 'sts_token_refused_at' => null]);
            $this->db->whereEq('name', 'sc_testing_lab_id');
            $this->db->update('system_config', ['value' => $labId]);
            // The value column holds 255 characters, the JSON around the name included.
            $given = json_encode(
                ['labId' => $labId, 'labName' => mb_substr($labName, 0, 200)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            // The migration adds the row. A database not yet migrated gets it here.
            $this->db->rawQuery(
                "INSERT INTO system_config (display_name, name, value) VALUES ('Testing Lab Name', ?, ?)
                    ON DUPLICATE KEY UPDATE value = VALUES(value)",
                [self::LAB_NAME, $given]
            );
            $this->db->commitTransaction();
        } catch (\Throwable $e) {
            try {
                $this->db->rollbackTransaction();
            } finally {
                if ($undoAddress !== null) {
                    $undoAddress();
                }
            }
            throw $e;
        }
        // getSystemConfig() reads the lab id through this cache.
        $this->fileCache->clear();
    }
}
