<?php

declare(strict_types=1);

namespace App\Services\STS;

use App\Services\DatabaseService;
use App\Utilities\DateUtility;

/**
 * Which metadata requests get the shared secrets, on the STS, and which labs
 * must renew their token with it.
 *
 * Two settings are one secret for every lab: the patient data key and the
 * Smart Connect enrollment key. The STS serves older labs, which ask for
 * metadata without a token, so it cannot ask every request for one.
 *
 * A lab that has once sent its own token with a metadata request runs a
 * release that always does. From then on:
 *
 * - A metadata request for that lab without its token gets no secrets. It
 *   is still answered, so a lab marked by someone else keeps syncing.
 * - get-token gives that lab a token only for its token, not for the API
 *   key, which anyone can work out from the STS address.
 *
 * The secrets go without a token only while an active lab still sends none.
 * A lab is active when its results or requests synced within ACTIVE_DAYS:
 * those requests carry the lab's token. The metadata heartbeat does not
 * count, because any request can write it.
 *
 * This does not stop a caller that gets a lab's token with the API key
 * before the lab sends it. That needs an enrollment step the API key cannot
 * pass.
 */
final class MetadataTokenGate
{
    /** global_config rows that are one secret for every lab. */
    public const array SECRET_CONFIG = ['key', 'smart_connect_enrollment_key'];

    /** A lab that synced within this many days still needs its secrets. */
    public const int ACTIVE_DAYS = 30;

    /** SQL on facility_details: the lab has sent its token with a metadata request. */
    private const string SENDS_TOKEN_SQL = "JSON_EXTRACT(facility_attributes, '$.metadataTokenSince') IS NOT NULL";

    /** A metadata request to answer with the shared secrets. */
    public const string WITH_SECRETS = 'with-secrets';
    /** A metadata request to answer without them. */
    public const string WITHOUT_SECRETS = 'without-secrets';
    /**
     * A request with the lab's token in the first day after its first one:
     * answer with the shared secrets, whatever date the lab asks from. The
     * lab asks for settings changed since its newest one, so a secret held
     * back from an earlier answer, older than a setting it did get, would
     * never reach it otherwise. A day lets a lab whose first answer was lost
     * get them on a later sync.
     */
    public const string FIRST_TOKEN = 'first-token';

    /** How long after its first token a lab gets the secrets whatever its date. */
    public const int FIRST_TOKEN_HOURS = 24;

    public function __construct(
        private readonly DatabaseService $db,
        private readonly TokensService $tokens
    ) {
    }

    /**
     * How to answer a metadata request that names $labId and sends $token.
     *
     * A lab's own token is recorded, so the lab must renew its token with it
     * from then on. The shared secrets go with a token. Without one they go
     * only while an active lab sends none, and never for a lab that sends one.
     * A request that names no lab, or one this STS does not have, never gets
     * them: a lab in setup gets them on its next sync, once it has a lab.
     *
     * @return self::WITH_SECRETS|self::WITHOUT_SECRETS|self::FIRST_TOKEN
     */
    public function answer(?int $labId, ?string $token): string
    {
        if ($labId === null || !$this->isLab($labId)) {
            return self::WITHOUT_SECRETS;
        }
        // The token the STS holds for the lab, expired or not, as get-token takes
        // it. validateToken would replace an expired one here, and this answer
        // does not carry the new one: the lab would then hold no token we accept.
        if ($this->tokens->tokenBelongsToFacility($token, $labId)) {
            $this->recordToken($labId);
            return $this->isNewToToken($labId) ? self::FIRST_TOKEN : self::WITH_SECRETS;
        }
        if ($this->sendsToken($labId)) {
            return self::WITHOUT_SECRETS;
        }
        return $this->secretsNeedToken() ? self::WITHOUT_SECRETS : self::WITH_SECRETS;
    }

    /** What get-token tells a caller with the API key for a lab that sends its token. */
    public static function refusal(): string
    {
        return _translate(
            'This lab must send its STS token. If its machine was replaced, '
            . 'an STS admin can reset the lab\'s STS token on its edit page.'
        );
    }

    /** Whether $labId is a testing lab on this STS. */
    public function isLab(int $labId): bool
    {
        return !empty($this->db->rawQueryOne(
            'SELECT facility_id FROM facility_details WHERE facility_id = ? AND facility_type = 2',
            [$labId]
        ));
    }

    /** Whether the lab has sent its token with a metadata request, so must send it. */
    public function sendsToken(int $labId): bool
    {
        return !empty($this->db->rawQueryOne(
            'SELECT facility_id FROM facility_details WHERE facility_id = ? AND ' . self::SENDS_TOKEN_SQL,
            [$labId]
        ));
    }

    /** When the lab first sent its token with a metadata request, or null. */
    public function tokenSince(int $labId): ?string
    {
        $row = $this->db->rawQueryOne(
            "SELECT facility_attributes->>'$.metadataTokenSince' AS since FROM facility_details
                WHERE facility_id = ? AND " . self::SENDS_TOKEN_SQL,
            [$labId]
        );
        return empty($row['since']) ? null : (string) $row['since'];
    }

    /** Whether the lab first sent its token within FIRST_TOKEN_HOURS. */
    private function isNewToToken(int $labId): bool
    {
        return !empty($this->db->rawQueryOne(
            "SELECT facility_id FROM facility_details
                WHERE facility_id = ?
                AND STR_TO_DATE(facility_attributes->>'$.metadataTokenSince', '%Y-%m-%d %H:%i:%s')
                    >= DATE_SUB(?, INTERVAL " . self::FIRST_TOKEN_HOURS . ' HOUR)',
            [$labId, DateUtility::getCurrentDateTime()]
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
     * The global_config rows $rows, the ones the lab asked for, as an answer of
     * answer() sends them: without the shared secrets, as asked, or with the
     * secrets whatever their date, in the lab's first day with its token.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function globalConfigFor(string $answer, array $rows): array
    {
        if ($answer === self::FIRST_TOKEN) {
            $secretRows = $this->db->rawQuery(
                "SELECT * FROM global_config
                    WHERE COALESCE(remote_sync_needed, 'no') = 'yes'
                    AND name IN (" . implode(', ', array_fill(0, count(self::SECRET_CONFIG), '?')) . ')',
                self::SECRET_CONFIG
            );
            return self::withSecretRows($rows, $secretRows ?: []);
        }
        return self::sendsSecrets($answer) ? $rows : self::withoutSecrets($rows);
    }

    /** Whether an answer of answer() carries the shared secrets. */
    public static function sendsSecrets(string $answer): bool
    {
        return $answer === self::WITH_SECRETS || $answer === self::FIRST_TOKEN;
    }

    /**
     * $rows, the global_config rows a lab asked for, with $secretRows in place
     * of any secret among them.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $secretRows
     * @return list<array<string, mixed>>
     */
    public static function withSecretRows(array $rows, array $secretRows): array
    {
        $secretRows = array_filter(
            $secretRows,
            static fn(array $row): bool => in_array($row['name'] ?? null, self::SECRET_CONFIG, true)
        );
        return array_merge(self::withoutSecrets($rows), array_values($secretRows));
    }

    /**
     * Active labs that have never sent a token: they still need the secrets
     * without one. A lab is active when its results or requests, which carry
     * its token, synced within ACTIVE_DAYS.
     */
    public function activeLabsWithoutToken(): int
    {
        $synced = static fn(string $key): string
            => "COALESCE(STR_TO_DATE(facility_attributes->>'$.$key', '%Y-%m-%d %H:%i:%s'), '1970-01-01')";
        $row = $this->db->rawQueryOne(
            'SELECT COUNT(*) AS labs FROM facility_details
                WHERE facility_type = 2 AND status = \'active\'
                AND NOT (' . self::SENDS_TOKEN_SQL . ')
                AND GREATEST(' . $synced('lastResultsSync') . ', ' . $synced('lastRequestsSync') . ')
                    >= DATE_SUB(?, INTERVAL ' . self::ACTIVE_DAYS . ' DAY)',
            [DateUtility::getCurrentDateTime()]
        );
        return (int) ($row['labs'] ?? 0);
    }

    /** Whether the secrets go only with a token: every active lab sends one. */
    public function secretsNeedToken(): bool
    {
        return $this->activeLabsWithoutToken() === 0;
    }

    /**
     * @param list<array<string, mixed>> $rows global_config rows
     * @return list<array<string, mixed>>
     */
    public static function withoutSecrets(array $rows): array
    {
        return array_values(array_filter(
            $rows,
            static fn(array $row): bool => !in_array($row['name'] ?? null, self::SECRET_CONFIG, true)
        ));
    }

    /**
     * Forget the lab's token, and that it sends one. For a lab whose machine was
     * replaced without its token: the new machine then gets one as a new lab
     * does, with the API key.
     */
    public function reset(int $labId): void
    {
        $this->db->rawQuery(
            "UPDATE facility_details
                SET sts_token = NULL, sts_token_expiry = NULL,
                    facility_attributes = JSON_REMOVE(
                        COALESCE(facility_attributes, '{}'),
                        '$.metadataTokenSince',
                        '$." . TokensService::PREVIOUS_TOKEN_KEY . "'
                    )
                WHERE facility_id = ? AND facility_type = 2",
            [$labId]
        );
    }
}
