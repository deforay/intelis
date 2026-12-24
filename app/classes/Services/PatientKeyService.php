<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\FileCacheUtility;
use App\Utilities\LoggerUtility;
use Throwable;

/**
 * The key behind "Encrypt PII": one key for an STS and all its labs, in global_config.
 *
 * The STS makes it. A lab gets it with the settings the STS sends, and never makes its own:
 * the STS could not read what that lab encrypts. A standalone instance makes its own, and
 * takes the key of an STS it joins later.
 *
 * Losing the key loses every encrypted name, so nothing here replaces a key without first
 * encrypting the instance's patients with the new one.
 */
final class PatientKeyService
{
    public const string SETTING = 'key';

    /**
     * The primary key of each table and the columns "Encrypt PII" encrypts in it. Every page
     * saves by this list. To add a column, give it room for an encrypted text (about 1.4
     * times the plain one, plus 56 characters), and decrypt it in the pages that show it.
     */
    public const array ENCRYPTED = [
        'form_vl' => ['vl_sample_id', self::NAMES_IN_PARTS],
        'form_cd4' => ['cd4_id', self::NAMES_IN_PARTS],
        'form_eid' => [
            'eid_id',
            ['child_id', 'child_name', 'child_surname', 'mother_id', 'mother_name', 'mother_surname'],
        ],
        'form_covid19' => ['covid19_id', self::NAME_AND_SURNAME],
        'form_hepatitis' => ['hepatitis_id', self::NAME_AND_SURNAME],
        'form_tb' => ['tb_id', self::NAME_AND_SURNAME],
        // No page encrypts these yet, but the lists and manifests read them as encrypted.
        'form_generic' => [
            'sample_id',
            ['patient_id', 'patient_first_name', 'patient_middle_name', 'patient_last_name'],
        ],
        'patients' => [
            'system_patient_code',
            ['patient_code', 'patient_first_name', 'patient_middle_name', 'patient_last_name'],
        ],
    ];

    /** The keys a lab had before the STS sent another one. See finishKeyChange(). */
    private const string REPLACED = 'key_replaced';

    /** How many seconds a replaced key is kept. */
    private const int KEEP_REPLACED = 3600;

    private const array NAMES_IN_PARTS = [
        'patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name',
    ];

    private const array NAME_AND_SURNAME = ['patient_id', 'patient_name', 'patient_surname'];

    private const int BATCH = 500;

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general,
        private readonly FileCacheUtility $fileCache
    ) {
    }

    /**
     * The 32 bytes of a saved key, or null when it is not one. A key is saved as base64.
     * One set by hand as 32 plain characters counts too: the request pages used it so.
     */
    public static function bytes(?string $key): ?string
    {
        $key = (string) $key;
        if (strlen($key) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return $key;
        }
        $decoded = base64_decode(trim($key), true);
        return $decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES ? $decoded : null;
    }

    /** Whether this instance can encrypt a patient. */
    public function isReady(): bool
    {
        return self::bytes($this->general->getGlobalConfig(self::SETTING)) !== null;
    }

    /** Whether this instance makes the key, and does not get it from an STS. */
    public function makesTheKey(): bool
    {
        return $this->general->isSTSInstance() || $this->general->isStandaloneInstance();
    }

    /** Makes the key when this instance is the one to make it and has none. True when it did. */
    public function createIfMissing(): bool
    {
        if (!$this->makesTheKey()) {
            return false;
        }
        $this->db->rawQuery(
            'INSERT IGNORE INTO global_config (display_name, name, value, category, remote_sync_needed, status)
                VALUES (?, ?, NULL, ?, ?, ?)',
            ['Key', self::SETTING, 'general', 'yes', 'active']
        );
        // One statement, so of two runs at once only the first sets a key.
        $this->db->rawQuery(
            "UPDATE global_config SET value = ?, remote_sync_needed = 'yes', updated_datetime = ?
                WHERE name = ? AND TRIM(COALESCE(value, '')) = ''",
            [
                base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)),
                DateUtility::getCurrentDateTime(),
                self::SETTING,
            ]
        );
        $made = $this->db->count > 0;
        // A key set by hand reaches the labs too: the STS sends only settings marked so.
        if (!$made && self::bytes($this->lockedKey()['value'] ?? null) !== null) {
            $this->db->rawQuery(
                "UPDATE global_config SET remote_sync_needed = 'yes', updated_datetime = ?
                    WHERE name = ? AND COALESCE(remote_sync_needed, 'no') <> 'yes'",
                [DateUtility::getCurrentDateTime(), self::SETTING]
            );
        }
        $this->fileCache->delete('app_global_config');
        return $made;
    }

    /**
     * The settings an STS sent, as this lab may save them. Without a valid key in them the
     * lab keeps its own. When the key differs, the lab's encrypted patients are encrypted
     * with the new one and marked to be sent again.
     *
     * Call it in the transaction that saves the settings: the key and the patients change
     * together or not at all.
     *
     * @param array<array-key, mixed> $settings global_config rows
     * @return array<array-key, mixed>
     */
    public function acceptFromSts(array $settings): array
    {
        foreach ($settings as $index => $row) {
            if (!is_array($row) || ($row['name'] ?? null) !== self::SETTING) {
                continue;
            }
            $new = self::bytes($row['value'] ?? null);
            if ($new === null) {
                unset($settings[$index]);
                continue;
            }
            $saved = $this->lockedKey();
            $current = self::bytes($saved['value'] ?? null);
            if ($current !== null && !hash_equals($current, $new)) {
                $replaced = [...$this->replacedKeys(), ['key' => base64_encode($current), 'at' => time()]];
                $changed = $this->encryptWithNewKey($replaced, $new);
                $this->saveReplacedKeys($replaced);
                LoggerUtility::logInfo("The STS sent another encryption key. $changed rows are encrypted with it.");
            }
        }
        return $settings;
    }

    /**
     * Encrypts the patients that a page saved with a replaced key while the key changed.
     * Each metadata sync calls it. An hour after a change no page can still hold the key
     * it replaced, so that key is deleted.
     */
    public function finishKeyChange(): void
    {
        if ($this->replacedKeys() === []) {
            return;
        }
        $this->db->beginTransaction();
        try {
            $saved = $this->lockedKey();
            $replaced = $this->replacedKeys();
            $key = self::bytes($saved['value'] ?? null);
            if ($key !== null) {
                $this->encryptWithNewKey($replaced, $key);
                $this->saveReplacedKeys(array_filter(
                    $replaced,
                    static fn(array $old): bool => $old['at'] > time() - self::KEEP_REPLACED
                ));
            }
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
    }

    /**
     * The saved key, read from the table, because the cache can be behind. Locked, so of two
     * syncs that bring different keys the second one sees the key of the first.
     *
     * @return array{value?: ?string}
     */
    private function lockedKey(): array
    {
        return $this->db->rawQueryOne(
            'SELECT value FROM global_config WHERE name = ? FOR UPDATE',
            [self::SETTING]
        ) ?: [];
    }

    /** @return list<array{key: string, at: int}> the keys of this lab that the STS replaced, and when */
    private function replacedKeys(): array
    {
        $row = $this->db->rawQueryOne('SELECT value FROM global_config WHERE name = ?', [self::REPLACED]);
        return json_decode((string) ($row['value'] ?? ''), true) ?: [];
    }

    /** @param array<array{key: string, at: int}> $replaced */
    private function saveReplacedKeys(array $replaced): void
    {
        $this->db->rawQuery('DELETE FROM global_config WHERE name = ?', [self::REPLACED]);
        if ($replaced !== []) {
            // No updated_datetime: the lab asks the STS for what changed after its latest one.
            $this->db->rawQuery(
                'INSERT INTO global_config
                    (display_name, name, value, category, remote_sync_needed, status, updated_datetime)
                    VALUES (?, ?, ?, ?, ?, ?, NULL)',
                ['Replaced keys', self::REPLACED, json_encode(array_values($replaced)), 'general', 'no', 'active']
            );
        }
    }

    /** @param array<array{key: string, at: int}> $replaced */
    private function encryptWithNewKey(array $replaced, string $new): int
    {
        $changed = 0;
        foreach ($replaced as $old) {
            $bytes = self::bytes($old['key']);
            if ($bytes !== null && !hash_equals($bytes, $new)) {
                $changed += $this->encryptAgain($bytes, $new);
            }
        }
        return $changed;
    }

    /** Encrypts every encrypted patient of this instance with another key. */
    private function encryptAgain(string $old, string $new): int
    {
        $changed = 0;
        foreach (self::ENCRYPTED as $table => [$primaryKey, $columns]) {
            $list = '`' . implode('`, `', $columns) . '`';
            $last = '';
            do {
                $rows = $this->db->rawQuery(
                    "SELECT `$primaryKey` AS row_key, $list FROM `$table`
                        WHERE is_encrypted = 'yes' AND `$primaryKey` > ?
                        ORDER BY `$primaryKey` LIMIT " . self::BATCH . ' FOR UPDATE',
                    [$last]
                ) ?: [];
                foreach ($rows as $row) {
                    $last = $row['row_key'];
                    $changed += $this->encryptRowAgain($table, $primaryKey, $row, $old, $new);
                }
            } while (count($rows) === self::BATCH);
        }
        return $changed;
    }

    /** @param array<string, mixed> $row row_key and the patient columns */
    private function encryptRowAgain(string $table, string $primaryKey, array $row, string $old, string $new): int
    {
        $values = [];
        foreach (array_diff_key($row, ['row_key' => true]) as $column => $value) {
            // Empty for text this key does not open: it stays as it is.
            $plain = CommonService::decrypt((string) $value, $old);
            if ($plain !== '') {
                $values[$column] = CommonService::encryptOrFail($plain, $new);
            }
        }
        if ($values === []) {
            return 0;
        }
        $set = implode(', ', array_map(static fn(string $column): string => "`$column` = ?", array_keys($values)));
        $this->db->rawQuery(
            "UPDATE `$table` SET $set, data_sync = 0 WHERE `$primaryKey` = ?",
            [...array_values($values), $row['row_key']]
        );
        return 1;
    }
}
