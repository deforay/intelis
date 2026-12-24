<?php

declare(strict_types=1);

namespace App\Services\STS;

use App\Services\DatabaseService;
use App\Utilities\DateUtility;

/**
 * Which metadata requests get the shared secrets, on the STS.
 *
 * Two settings are one secret for every lab: the patient data key and the
 * Smart Connect enrollment key. The STS serves older labs, which ask for
 * metadata without a token, so it cannot ask every request for one.
 *
 * A lab that has sent its own token with a metadata request runs a release
 * that always does, so it no longer needs the secrets without one.
 *
 * The secrets go without a token only while an active lab still sends none.
 * A lab is active when a request came with its valid token within
 * ACTIVE_DAYS (TokensService::LAST_TOKEN_SYNC_KEY). The metadata heartbeat
 * and the sync dates do not count: requests without the lab's token write
 * those too.
 *
 * Nothing here needs anyone to act: every lab still gets its token with the
 * API key, as before, so a replaced machine recovers on its own. That also
 * means a caller with the API key, which anyone can work out from the STS
 * address, can still get a lab's token, and with it the secrets.
 */
final class MetadataTokenGate
{
    /** global_config rows that are one secret for every lab. */
    public const array SECRET_CONFIG = ['key', 'key_replaced', 'smart_connect_enrollment_key'];

    /** A lab sends this field with its request when it can take another patient key. */
    public const string CAN_CHANGE_KEY = 'canChangePatientKey';

    /** A lab that synced within this many days still needs its secrets. */
    public const int ACTIVE_DAYS = 30;

    /** SQL on facility_details: the lab has sent its token with a metadata request. */
    private const string SENDS_TOKEN_SQL = "JSON_EXTRACT(facility_attributes, '$.metadataTokenSince') IS NOT NULL";

    /** A request without a token, answered with the shared secrets it asked for. */
    public const string WITH_SECRETS = 'with-secrets';
    /** A request answered without the shared secrets. */
    public const string WITHOUT_SECRETS = 'without-secrets';
    /**
     * A request with the lab's token: answered with the shared secrets,
     * whatever date the lab asks from. The lab asks for settings changed
     * since its newest one, so a secret held back from an earlier answer
     * (in setup, before the lab had a token) would never reach it otherwise.
     */
    public const string WITH_TOKEN = 'with-token';

    public function __construct(
        private readonly DatabaseService $db,
        private readonly TokensService $tokens
    ) {
    }

    /**
     * How to answer a metadata request that names $labId and sends $token.
     *
     * A lab's own token is recorded. The shared secrets go with a token.
     * Without one they go only while an active lab sends none.
     * A request that names no lab, or one this STS does not have, never gets
     * them: a lab in setup gets them on its next sync, once it has a lab.
     *
     * @return self::WITH_SECRETS|self::WITHOUT_SECRETS|self::WITH_TOKEN
     */
    public function answer(?int $labId, ?string $token): string
    {
        if ($labId === null || !$this->isLab($labId)) {
            return self::WITHOUT_SECRETS;
        }
        // The lab's token, expired or not, or the one its current token
        // replaced, as get-token takes them. validateToken would replace an
        // expired one here, and this answer does not carry the new one. A lab
        // whose new token never reached it still gets its secrets.
        if ($this->tokens->tokenHeldByFacility($token, $labId)) {
            $this->recordToken($labId);
            return self::WITH_TOKEN;
        }
        // Without its token, a lab that sent one before is answered as any
        // older lab: a machine reinstalled with an older release needs its
        // secrets, and any caller could name a lab that never sent one.
        return $this->secretsNeedToken() ? self::WITHOUT_SECRETS : self::WITH_SECRETS;
    }

    /** Whether $labId is a testing lab on this STS. */
    public function isLab(int $labId): bool
    {
        return !empty($this->db->rawQueryOne(
            'SELECT facility_id FROM facility_details WHERE facility_id = ? AND facility_type = 2',
            [$labId]
        ));
    }

    /** Records that the lab sent its own token. The first time is kept. */
    public function recordToken(int $labId): void
    {
        $this->db->rawQuery(
            "UPDATE facility_details
                SET facility_attributes = JSON_SET(COALESCE(facility_attributes, '{}'), '$.metadataTokenSince', ?)
                WHERE facility_id = ? AND NOT (" . self::SENDS_TOKEN_SQL . ')',
            [DateUtility::getCurrentDateTime(), $labId]
        );
    }

    /**
     * The WHERE condition on global_config for an answer of answer(), given
     * $asked, the condition for the settings the lab asked for. With the lab's
     * token, the shared secrets are added whatever their date. One query reads
     * both, so a setting changed between two reads cannot be left out while a
     * later one moves the lab's date past it.
     */
    public static function globalConfigCondition(string $answer, string $asked): string
    {
        if ($answer !== self::WITH_TOKEN) {
            return $asked;
        }
        // The names are this class's constants, not request input.
        $names = "'" . implode("', '", self::SECRET_CONFIG) . "'";
        return "($asked) OR (COALESCE(remote_sync_needed, 'no') = 'yes' AND name IN ($names))";
    }

    /**
     * The global_config rows $rows, read with globalConfigCondition(), as an
     * answer of answer() sends them: without the shared secrets when it
     * carries none.
     *
     * A lab on an older version does not encrypt its patients again when its key
     * changes, and could no longer read them. It gets the key after its update.
     *
     * @param list<array<string, mixed>> $rows
     * @param bool $canChangeKey whether the lab said that it can: see CAN_CHANGE_KEY
     * @return list<array<string, mixed>>
     */
    public static function globalConfigFor(string $answer, array $rows, bool $canChangeKey = true): array
    {
        $rows = self::sendsSecrets($answer) ? $rows : self::withoutSecrets($rows);
        return $canChangeKey
            ? $rows
            : array_values(array_filter($rows, static fn(array $row): bool => ($row['name'] ?? null) !== 'key'));
    }

    /**
     * $response, a metadata answer, as the STS keeps it in its request
     * tracking: with the values of the shared secrets taken out. The tracking
     * hides secrets by field name, and a setting holds its secret under
     * "value".
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    public static function redactedForTracking(array $response): array
    {
        if (!is_array($response['globalConfig'] ?? null)) {
            return $response;
        }
        $response['globalConfig'] = array_map(
            static fn(mixed $row): mixed => self::isSecret($row) ? ['value' => '[redacted]'] + $row : $row,
            $response['globalConfig']
        );
        return $response;
    }

    /** Whether an answer of answer() carries the shared secrets. */
    public static function sendsSecrets(string $answer): bool
    {
        return $answer === self::WITH_SECRETS || $answer === self::WITH_TOKEN;
    }

    /**
     * Active labs that have never sent a token: they still need the secrets
     * without one. A lab is active when a request came with its valid token
     * within ACTIVE_DAYS.
     */
    public function activeLabsWithoutToken(): int
    {
        $lastTokenSync = "STR_TO_DATE(facility_attributes->>'$." . TokensService::LAST_TOKEN_SYNC_KEY
            . "', '%Y-%m-%d %H:%i:%s')";
        $row = $this->db->rawQueryOne(
            'SELECT COUNT(*) AS labs FROM facility_details
                WHERE facility_type = 2 AND status = \'active\'
                AND NOT (' . self::SENDS_TOKEN_SQL . ')
                AND ' . $lastTokenSync . ' >= DATE_SUB(?, INTERVAL ' . self::ACTIVE_DAYS . ' DAY)',
            [DateUtility::getCurrentDateTime()]
        );
        return (int) ($row['labs'] ?? 0);
    }

    /** Whether the secrets go only with a token: every active lab sends one. */
    public function secretsNeedToken(): bool
    {
        return $this->activeLabsWithoutToken() === 0;
    }

    /** Whether $row is a global_config row of one of the shared secrets. */
    public static function isSecret(mixed $row): bool
    {
        return is_array($row) && in_array($row['name'] ?? null, self::SECRET_CONFIG, true);
    }

    /**
     * @param list<array<string, mixed>> $rows global_config rows
     * @return list<array<string, mixed>>
     */
    public static function withoutSecrets(array $rows): array
    {
        return array_values(array_filter($rows, static fn(array $row): bool => !self::isSecret($row)));
    }
}
