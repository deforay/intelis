<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\STS\MetadataTokenGate;

/**
 * The rules of the General Configuration page: what a field may hold, and which changes of an
 * STS go to all its labs. The page asks for these changes before it saves, and the save checks
 * them again, so a request that does not come from the page cannot skip the confirmation.
 */
final readonly class GlobalConfigFormService
{
    /** What the user types before a save that changes all labs. It is the same in each language. */
    public const string CONFIRMATION = 'ALL LABS';

    private const array YES_OR_NO = [
        'allow_remote_upgrade', 'api_facility_scope_enforce', 'auto_approve_interface_results',
        'covid19_tests_table_in_results_pdf', 'generic_tests_table_in_results_pdf',
        'interface_api_enabled', 'remote_commands_enabled',
    ];

    /** The smallest number of days of each setting. 0 days turns the renewal of API tokens off. */
    public const array DAYS = ['api_token_renewal_days' => 0, 'data_sync_interval' => 1];

    public const int MOST_DAYS = 3650;

    /** The tests of a report template. Each is also the name of a folder. */
    public const array TEMPLATE_TESTS = ['vl', 'eid', 'covid19', 'hepatitis', 'tb', 'cd4', 'generic-tests'];

    /** The name of each uploaded template. The request never names a file to write. */
    public const string TEMPLATE_FILE = 'default.pdf';

    public function __construct(private DatabaseService $db, private CommonService $general)
    {
    }

    /** MySQL takes "KEY" for "key", so the names are compared without their case. */
    public static function isAllowed(string $name, mixed $value): bool
    {
        $name = strtolower($name);
        if (in_array($name, self::YES_OR_NO, true)) {
            return in_array($value, ['yes', 'no'], true);
        }
        if (isset(self::DAYS[$name])) {
            $range = ['min_range' => self::DAYS[$name], 'max_range' => self::MOST_DAYS];
            return filter_var($value, FILTER_VALIDATE_INT, ['options' => $range]) !== false;
        }
        return true;
    }

    /** Whether a Yes/No setting is on. Three of them can have another word for yes. */
    public static function isOn(string $name, ?string $value): bool
    {
        return match ($name) {
            'remote_commands_enabled', 'allow_remote_upgrade'
                => in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true),
            'interface_api_enabled' => strtolower((string) $value) === 'yes',
            default => $value === 'yes',
        };
    }

    /**
     * What an untouched switch sends. The save accepts only yes or no for some settings, and an
     * older server can hold another word for them. isSame() sees that as no change.
     */
    public static function switchValue(string $name, ?string $saved): string
    {
        return in_array($name, self::YES_OR_NO, true)
            ? (self::isOn($name, $saved) ? 'yes' : 'no')
            : (string) $saved;
    }

    /**
     * Whether a save leaves a setting as it is. A browser sends no value as '', and a new line as
     * two characters. A Sample ID prefix saved as '' means no prefix, and none at all means the
     * code of the test, so these two differ.
     */
    public static function isSame(string $name, ?string $saved, mixed $new): bool
    {
        if (in_array($name, self::YES_OR_NO, true)) {
            return self::isOn($name, $saved) === self::isOn($name, (string) $new);
        }
        if ($saved === null && str_ends_with($name, '_code_prefix')) {
            return false;
        }
        $plain = static fn(mixed $value): string => str_replace("\r\n", "\n", (string) $value);

        return $plain($saved) === $plain($new);
    }

    /**
     * The report templates of a report_format value, in one order, to compare two of them.
     *
     * @return array<string, array{file: string, mtop: string}> by test
     */
    public static function templates(mixed $reportFormat): array
    {
        $templates = [];
        foreach (is_array($reportFormat) ? $reportFormat : [] as $test => $row) {
            $file = is_array($row) ? (string) ($row['file'] ?? '') : '';
            if ((string) $test !== '' && $file !== '') {
                $templates[$test] = ['file' => $file, 'mtop' => (string) ($row['mtop'] ?? '')];
            }
        }
        ksort($templates);
        return $templates;
    }

    /**
     * The settings that an STS sends to its labs. The keys are not here: no field changes them.
     *
     * @return array<string, ?string> the saved value of each
     */
    public function sharedSettings(): array
    {
        $rows = $this->db->rawQuery(
            "SELECT name, value FROM global_config WHERE COALESCE(remote_sync_needed, 'no') = 'yes' ORDER BY name"
        ) ?: [];

        return array_diff_key(
            array_change_key_case(array_column($rows, 'value', 'name')),
            array_flip(MetadataTokenGate::SECRET_CONFIG)
        );
    }

    /**
     * What a save changes on all labs. Nothing, unless this is an STS.
     *
     * @param array<string, ?string> $saved lower-case name => saved value, as the save compares them
     * @param array<string, mixed> $new lower-case name => value, as the save writes them
     * @return array<string, array{old: string, new: string}>
     */
    public function sharedChanges(array $saved, array $new): array
    {
        if (!$this->general->isSTSInstance()) {
            return [];
        }
        $changes = [];
        foreach (array_keys(array_intersect_key($this->sharedSettings(), $saved, $new)) as $name) {
            if (self::isAllowed($name, $new[$name]) && !self::isSame($name, $saved[$name], $new[$name])) {
                $changes[$name] = ['old' => (string) $saved[$name], 'new' => (string) $new[$name]];
            }
        }
        return $changes;
    }

    /**
     * Names a list of changes. The page sends it back with the confirmation, so a save changes the
     * labs only as the box said, also when somebody else saved in the meantime.
     *
     * @param array<string, array{old: string, new: string}> $changes
     * @param list<string> $files the files that the save replaces or adds, so another PDF is another list
     * @param array<mixed> $templates the template records, of which the box shows only a part
     */
    public static function changesId(array $changes, array $files = [], array $templates = []): string
    {
        ksort($changes);

        $ids = array_map(static fn(string $f): string => is_file($f) ? (string) hash_file('sha256', $f) : '', $files);

        return hash('sha256', json_encode([$changes, $ids, $templates], JSON_THROW_ON_ERROR));
    }

    /**
     * A name for a key, to compare two servers without showing the key. Null when there is none.
     */
    public static function keyId(?string $key): ?string
    {
        $key = trim((string) $key);
        if ($key === '') {
            return null;
        }
        return implode('-', str_split(strtoupper(substr(hash('sha256', "key id:$key"), 0, 8)), 4));
    }

    /** What the page and the list of changes show of a key. */
    public static function maskedKey(?string $key): string
    {
        return trim((string) $key) === '' ? '' : '••••••••' . self::keyEnd($key);
    }

    /** Whether an STS sends the Smart Connect key to its labs. A row that is added here is sent. */
    public function isSmartConnectKeySent(): bool
    {
        $row = $this->db->rawQueryOne(
            "SELECT remote_sync_needed FROM global_config WHERE name = 'smart_connect_enrollment_key'"
        );
        return $this->general->isSTSInstance() && (empty($row) || $row['remote_sync_needed'] === 'yes');
    }

    /** Saves the one key that this page can change. A lab gets it from its STS instead. */
    public function saveSmartConnectKey(string $key, string $now, ?string $userId): void
    {
        $this->db->rawQuery(
            "INSERT INTO global_config
                (display_name, name, value, category, remote_sync_needed, updated_datetime, updated_by, status)
             VALUES ('Smart Connect Enrollment Key', 'smart_connect_enrollment_key', ?, 'general', 'yes', ?, ?, 'active')
             ON DUPLICATE KEY UPDATE
                value = VALUES(value), updated_datetime = VALUES(updated_datetime), updated_by = VALUES(updated_by)",
            [$key, $now, $userId]
        );
    }

    /** The last two characters, only of a key too long to guess from them. */
    public static function keyEnd(?string $key): string
    {
        $key = trim((string) $key);

        return strlen($key) >= 16 ? substr($key, -2) : '';
    }
}
