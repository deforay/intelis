<?php

namespace App\Services\STS;

use App\Services\ApiService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Abstracts\AbstractTestService;

final class TokensService
{
    protected DatabaseService $db;
    protected string $primaryKeyName;

    /** @var AbstractTestService $testTypeService */
    protected $testTypeService;

    protected $facilitiesTable = 'facility_details';

    private ?string $lastValidationFailure = null;

    /**
     * facility_attributes key: a hash of the token a new one replaced. A lab
     * renews with it at get-token: the replacement may never have reached it,
     * as when another sync request found the token expired.
     */
    public const string PREVIOUS_TOKEN_KEY = 'previousStsTokenHash';

    /**
     * facility_attributes key: when a request last came with the lab's valid
     * token. Only such a request writes it, so it shows the lab itself syncs.
     * It is written at most once an hour, to keep writes off every request.
     */
    public const string LAST_TOKEN_SYNC_KEY = 'lastTokenSync';

    /**
     * facility_attributes key: since when the lab has proven itself with its
     * own token or a setup key. From then on the shared API key no longer gets
     * it a token at get-token, so only the lab, or someone an STS admin gave a
     * setup key, can.
     */
    public const string CONNECTED_KEY = 'stsConnectedSince';

    /**
     * facility_attributes key: when get-token last refused a connected lab.
     * Newer than LAST_TOKEN_SYNC_KEY, the lab needs a setup key.
     */
    public const string REFUSED_KEY = 'stsTokenRefusedAt';

    public function __construct(DatabaseService $db, protected CommonService $commonService)
    {
        $this->db = $db ?? ContainerRegistry::get(DatabaseService::class);
    }

    /**
     * The lab's STS token: the stored one while it is still valid, else a new one.
     *
     * A lab can ask for a token from several requests at once. Each one that
     * finds the token expired mints a new one, and the last to write would
     * replace a token an earlier request had already handed to the lab, which
     * the lab's next sync would then be refused with. So the new token is
     * written only while the stored one is still the one that was read. A
     * request that loses returns the token the winner stored.
     */
    public function createToken(int $facilityId, int $expiryInDays = 90): string
    {
        $tokenExpiry = date('Y-m-d H:i:s', strtotime("+$expiryInDays days"));

        $this->db->whereEq('facility_id', $facilityId);
        $existingTokenData = $this->db->getOne($this->facilitiesTable, ['sts_token', 'sts_token_expiry']);
        $storedToken = (string) ($existingTokenData['sts_token'] ?? '');

        if ($storedToken !== '' && strtotime((string) $existingTokenData['sts_token_expiry']) > time()) {
            return $storedToken;
        }

        $token = ApiService::generateAuthToken('sts');

        $this->db->whereEq('facility_id', $facilityId);
        if ($storedToken === '') {
            $this->db->whereRaw("sts_token IS NULL OR sts_token = ''");
        } else {
            $this->db->whereEq('sts_token', $storedToken);
        }
        $data = ['sts_token' => $token, 'sts_token_expiry' => $tokenExpiry];
        if ($storedToken !== '') {
            $data['facility_attributes'] = $this->db->func(
                "JSON_SET(COALESCE(facility_attributes, '{}'), '$." . self::PREVIOUS_TOKEN_KEY . "', ?)",
                [hash('sha256', $storedToken)]
            );
        }
        $this->db->update($this->facilitiesTable, $data);
        if ($this->db->count > 0) {
            return $token;
        }

        // Another request stored a token first, or there is no such lab.
        $this->db->whereEq('facility_id', $facilityId);
        $current = $this->db->getOne($this->facilitiesTable, ['sts_token']);
        return (string) ($current['sts_token'] ?? '');
    }


    /**
     * Constant-time check that $token is THIS facility's stored sts_token, ignoring
     * expiry. Used by get-token.php as "possession proof": a LIS that already holds
     * its token has proven its identity, so it may mint/refresh without the legacy
     * derivable API key. Expiry is intentionally not checked here -- a just-expired
     * token still proves identity, and the caller refreshes it via createToken().
     */
    public function tokenBelongsToFacility(?string $token, int $facilityId): bool
    {
        if (empty($token) || $facilityId <= 0) {
            return false;
        }
        $this->db->whereEq('facility_id', $facilityId);
        $result = $this->db->getOne($this->facilitiesTable, ['sts_token']);

        return $result
            && !empty($result['sts_token'])
            && hash_equals((string) $result['sts_token'], (string) $token);
    }

    /**
     * Whether $token is the facility's stored token, or the one a new token
     * last replaced: possession proof at get-token. A lab whose replacement
     * never reached it still holds the one before.
     */
    public function tokenHeldByFacility(?string $token, int $facilityId): bool
    {
        if ($this->tokenBelongsToFacility($token, $facilityId)) {
            return true;
        }
        $row = $this->db->rawQueryOne(
            "SELECT facility_attributes->>'$." . self::PREVIOUS_TOKEN_KEY . "' AS previous
                FROM {$this->facilitiesTable} WHERE facility_id = ?",
            [$facilityId]
        );
        // Only a token that was stored has a hash here, so no hash is that of ''.
        return hash_equals((string) ($row['previous'] ?? ''), hash('sha256', (string) $token));
    }

    /**
     * A new token for a lab that showed a setup key: a new or reinstalled
     * LIS. Any token it had stops working, the one before it too, so a copy
     * left on an old machine can not renew.
     */
    public function connectLab(int $facilityId, int $expiryInDays = 90): string
    {
        $token = ApiService::generateAuthToken('sts');
        $this->db->rawQuery(
            "UPDATE {$this->facilitiesTable}
                SET sts_token = ?, sts_token_expiry = ?,
                    facility_attributes = JSON_REMOVE(
                        JSON_SET(COALESCE(facility_attributes, '{}'), '$." . self::CONNECTED_KEY . "', ?),
                        '$." . self::PREVIOUS_TOKEN_KEY . "', '$." . self::REFUSED_KEY . "'
                    )
                WHERE facility_id = ?",
            [$token, date('Y-m-d H:i:s', strtotime("+$expiryInDays days")), date('Y-m-d H:i:s'), $facilityId]
        );
        return $token;
    }

    /**
     * The lab showed its own token at get-token: it is connected (see
     * CONNECTED_KEY, the first date is kept), and no longer needs a setup key.
     */
    public function recordTokenShown(int $facilityId): void
    {
        $key = '$.' . self::CONNECTED_KEY;
        $this->db->rawQuery(
            "UPDATE {$this->facilitiesTable}
                SET facility_attributes = JSON_REMOVE(
                    JSON_SET(COALESCE(facility_attributes, '{}'), '$key',
                        COALESCE(facility_attributes->>'$key', ?)),
                    '$." . self::REFUSED_KEY . "'
                )
                WHERE facility_id = ?
                AND (JSON_EXTRACT(facility_attributes, '$key') IS NULL
                    OR JSON_EXTRACT(facility_attributes, '$." . self::REFUSED_KEY . "') IS NOT NULL)",
            [date('Y-m-d H:i:s'), $facilityId]
        );
    }

    public function isConnected(int $facilityId): bool
    {
        $row = $this->db->rawQueryOne(
            "SELECT facility_attributes->>'$." . self::CONNECTED_KEY . "' AS since
                FROM {$this->facilitiesTable} WHERE facility_id = ?",
            [$facilityId]
        );
        return !empty($row['since']);
    }

    /** Records that get-token refused the lab: see REFUSED_KEY. */
    public function recordRefusal(int $facilityId): void
    {
        $this->db->rawQuery(
            "UPDATE {$this->facilitiesTable}
                SET facility_attributes = JSON_SET(COALESCE(facility_attributes, '{}'), '$." . self::REFUSED_KEY . "', ?)
                WHERE facility_id = ?",
            [date('Y-m-d H:i:s'), $facilityId]
        );
    }

    /**
     * Active labs get-token refused after their last valid token: each needs
     * a setup key.
     *
     * @return list<array{facility_id: int, facility_name: string, refused_at: string}>
     */
    public function labsNeedingSetupKey(): array
    {
        $refused = "facility_attributes->>'$." . self::REFUSED_KEY . "'";
        $synced = "COALESCE(facility_attributes->>'$." . self::LAST_TOKEN_SYNC_KEY . "', '')";
        $rows = $this->db->rawQuery(
            "SELECT facility_id, facility_name, $refused AS refused_at
                FROM {$this->facilitiesTable}
                WHERE facility_type = 2 AND status = 'active'
                AND $refused IS NOT NULL AND $refused > $synced
                ORDER BY facility_name"
        );
        return array_map(static fn(array $row): array => [
            'facility_id' => (int) $row['facility_id'],
            'facility_name' => (string) $row['facility_name'],
            'refused_at' => (string) $row['refused_at'],
        ], $rows ?: []);
    }

    public function validateToken(?string $token, int $facilityId): bool
    {
        $this->lastValidationFailure = null;

        if ($facilityId === 0) {
            $this->lastValidationFailure = 'no lab id was sent, so the token could not be checked against a lab';
            return false;
        }

        if ($token === null || $token === '' || $token === '0') {
            $this->lastValidationFailure = "no bearer token was sent for {$this->describeFacility($facilityId)}";
            return false;
        }

        $this->db->whereEq('facility_id', $facilityId);
        $result = $this->db->getOne($this->facilitiesTable, ['facility_name', 'sts_token', 'sts_token_expiry']);

        if (empty($result)) {
            $this->lastValidationFailure = "no lab with id $facilityId exists on this STS";
            return false;
        }

        $lab = $this->describeFacility($facilityId, $result['facility_name'] ?? null);

        if (empty($result['sts_token'])) {
            $this->lastValidationFailure = "$lab has no STS token issued yet";
            return false;
        }

        // Constant-time comparison so token validity can't be probed by timing.
        if (!hash_equals((string) $result['sts_token'], (string) $token)) {
            $this->lastValidationFailure = "the token sent does not match the one issued to $lab";
            return false;
        }

        // Directly check if the current time is less than the stored expiry
        if (time() < strtotime((string) $result['sts_token_expiry'])) {
            $this->recordTokenSync($facilityId);
            return true;
        }

        // Token expired, so generate a new one. The reason is recorded before that
        // happens -- once the new token is stored, an expired token is indistinguishable
        // from a wrong one, and those two need different answers from whoever reads the log.
        $this->lastValidationFailure = sprintf(
            'the token for %s expired on %s; a fresh one has been issued for the next sync',
            $lab,
            $result['sts_token_expiry'] ?: 'an unrecorded date'
        );
        $this->createToken($facilityId);

        return false;
    }

    /** Records that a request came with the lab's valid token: see LAST_TOKEN_SYNC_KEY. */
    private function recordTokenSync(int $facilityId): void
    {
        $key = '$.' . self::LAST_TOKEN_SYNC_KEY;
        $now = date('Y-m-d H:i:s');
        $this->db->rawQuery(
            "UPDATE {$this->facilitiesTable}
                SET facility_attributes = JSON_SET(COALESCE(facility_attributes, '{}'), '$key', ?)
                WHERE facility_id = ?
                AND COALESCE(STR_TO_DATE(facility_attributes->>'$key', '%Y-%m-%d %H:%i:%s'), '1970-01-01')
                    < DATE_SUB(?, INTERVAL 1 HOUR)",
            [$now, $facilityId, $now]
        );
    }

    /**
     * Why the last validateToken() call said no, phrased for whoever is reading the
     * log and has to work out which lab has stopped talking to STS. Never contains
     * the token itself.
     */
    public function getLastValidationFailure(): string
    {
        return $this->lastValidationFailure ?? 'the token could not be validated';
    }

    private function describeFacility(int $facilityId, ?string $facilityName = null): string
    {
        if ($facilityName === null) {
            $this->db->whereEq('facility_id', $facilityId);
            $row = $this->db->getOne($this->facilitiesTable, ['facility_name']);
            $facilityName = $row['facility_name'] ?? null;
        }

        return empty($facilityName)
            ? "lab id $facilityId"
            : "lab '$facilityName' (id $facilityId)";
    }
}
