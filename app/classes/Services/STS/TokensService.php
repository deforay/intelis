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
        $this->db->update($this->facilitiesTable, ['sts_token' => $token, 'sts_token_expiry' => $tokenExpiry]);
        if ($this->db->count > 0) {
            return $token;
        }

        // Another request stored a token first, or there is no such lab.
        $this->db->whereEq('facility_id', $facilityId);
        $current = $this->db->getOne($this->facilitiesTable, ['sts_token']);
        return (string) ($current['sts_token'] ?? '');
    }


    /**
     * A new token for the lab in place of $current, the one it holds. Only while
     * $current is still the stored one: a lab that asks twice gets the token its
     * first request stored, and no request replaces a token it does not hold.
     */
    public function rotateToken(int $facilityId, string $current, int $expiryInDays = 90): string
    {
        $token = ApiService::generateAuthToken('sts');
        $this->db->whereEq('facility_id', $facilityId);
        $this->db->whereEq('sts_token', $current);
        $this->db->update($this->facilitiesTable, [
            'sts_token' => $token,
            'sts_token_expiry' => date('Y-m-d H:i:s', strtotime("+$expiryInDays days")),
        ]);
        if ($this->db->count > 0) {
            return $token;
        }
        $this->db->whereEq('facility_id', $facilityId);
        return (string) ($this->db->getOne($this->facilitiesTable, ['sts_token'])['sts_token'] ?? '');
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
