<?php

namespace App\Services;

use function defined;
use const COUNTRY\CAMEROON;
use COUNTRY;
use Exception;
use RuntimeException;
use Throwable;
use App\Utilities\OutputEscapeUtility;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Utilities\StsUrlUtility;
use App\Utilities\CommitShaUtility;
use App\Utilities\ClientIpUtility;
use App\Utilities\SpreadsheetUtility;
use App\Registries\AppRegistry;
use App\Services\ConfigService;
use App\Utilities\HeldBackPatient;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\ArchiveUtility;
use App\Utilities\ApiTrackingStorageUtility;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use GuzzleHttp\Client;
use App\Utilities\FileCacheUtility;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\ContainerRegistry;
use GuzzleHttp\Exception\GuzzleException;


final class CommonService
{
    public function __construct(protected DatabaseService $db, protected FacilitiesService $facilitiesService, protected FileCacheUtility $fileCache)
    {
    }

    public static function isSessionActive()
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * Syncs sub-table data by deleting existing records and inserting new ones.
     * Uses dynamic field detection from DDL for future-proofing across different schema versions.
     *
     * Flow:
     *  1. Bail out early if there's nothing to sync.
     *  2. DELETE all existing rows for this foreign key (full replace strategy).
     *  3. Detect the table's columns from its DDL (excluding auto-increment/internal fields).
     *  4. Loop through $remoteData and build an insert row for each entry:
     *     - If $keyValueMapping is provided, the data is a simple key => value map
     *       (e.g., risk_factor_id => detected_value), handled by buildKeyValueInsertData().
     *     - Otherwise, each entry is an associative array of column values,
     *       handled by buildStandardInsertData().
     *  5. Insert each built row into the table.
     *
     * @param string $tableName Target table name
     * @param string $foreignKey Foreign key column name
     * @param mixed $foreignKeyValue Foreign key value
     * @param array|null $remoteData Data from remote server
     * @param array $excludeFields Fields to exclude from DDL detection (e.g., ['id', 'data_sync'])
     * @param array $keyValueMapping For key-value pair data: ['keyField' => 'col_name', 'valueField' => 'col_name']
     * @param bool $setUpdatedDatetime Whether to set updated_datetime to current time
     */
    public function syncSubTable(
        string $tableName,
        string $foreignKey,
        mixed $foreignKeyValue,
        ?array $remoteData,
        array $excludeFields = ['id'],
        array $keyValueMapping = [],
        bool $setUpdatedDatetime = false
    ): void {
        if (empty($remoteData) || empty($foreignKeyValue)) {
            return;
        }

        // Step 1: Wipe existing child rows for this foreign key
        $this->db->whereEq($foreignKey, $foreignKeyValue);
        $this->db->delete($tableName);

        // Step 2: Get the table's writable columns (auto-increment/internal fields excluded)
        $fields = $this->getTableFieldsAsArray($tableName, $excludeFields);

        // Step 3: Re-insert each remote row
        foreach ($remoteData as $key => $row) {
            // Every row must reference the parent record
            $insertData = [$foreignKey => $foreignKeyValue];

            // Two data shapes are supported:
            //  - Key-value map:  $remoteData = [risk_factor_id => 'yes', ...]
            //  - Standard rows:  $remoteData = [['col1' => val, 'col2' => val], ...]
            $insertData = !empty($keyValueMapping)
                ? $this->buildKeyValueInsertData($insertData, $keyValueMapping, $key, $row)
                : $this->buildStandardInsertData($insertData, $fields, $foreignKey, $row, $setUpdatedDatetime);

            $this->db->insert($tableName, $insertData);
        }
    }

    /**
     * Builds an insert row for key-value pair data.
     *
     * Used when $remoteData is a flat map like [risk_factor_id => detected_value].
     * $keyValueMapping tells us which columns to put the key and value into:
     *   ['keyField' => 'risk_factor', 'valueField' => 'detected_value']
     *
     * Result example: ['sample_id' => 123, 'risk_factor' => 'hep_b', 'detected_value' => 'yes']
     */
    private function buildKeyValueInsertData(array $insertData, array $keyValueMapping, mixed $key, mixed $row): array
    {
        if (isset($keyValueMapping['keyField'])) {
            $insertData[$keyValueMapping['keyField']] = $key;
        }
        if (isset($keyValueMapping['valueField'])) {
            $insertData[$keyValueMapping['valueField']] = $row;
        }
        return $insertData;
    }

    /**
     * Builds an insert row by matching remote data fields to the table's DDL columns.
     *
     * Iterates over every column the table has (from DDL), and if the remote $row
     * contains a value for that column, includes it. Skips the foreign key column
     * (already set by the caller) and optionally stamps updated_datetime.
     */
    private function buildStandardInsertData(array $insertData, array $fields, string $foreignKey, mixed $row, bool $setUpdatedDatetime): array
    {
        foreach ($fields as $field => $default) {
            if ($field === $foreignKey) {
                continue; // Already set by the caller
            }
            if ($setUpdatedDatetime && $field === 'updated_datetime') {
                $insertData[$field] = DateUtility::getCurrentDateTime();
            } elseif (isset($row[$field])) {
                $insertData[$field] = $row[$field];
            }
            // Fields not present in $row are intentionally skipped —
            // the DB will use its column default.
        }
        return $insertData;
    }


    public function getAppVersion($composerFilePath = ROOT_PATH . '/composer.json')
    {
        if (!file_exists(filename: $composerFilePath)) {
            return null;
        }

        $key = hash('sha256', 'appVersion-' . str_replace(DIRECTORY_SEPARATOR, "---", $composerFilePath));
        return $this->fileCache->get($key, function () use ($composerFilePath) {
            $composerJson = trim(file_get_contents($composerFilePath));
            return JsonUtility::extractJsonData($composerJson, 'version');
        });
    }

    /** The git commit of the running code (see CommitShaUtility). Null if unknown. */
    public function getCommitSha(): ?string
    {
        // Not cached: a cached SHA outlives a git pull or a branch switch, and
        // CommitShaUtility already reads it once per request.
        return CommitShaUtility::current();
    }

    /** Short form of getCommitSha() suitable for UI display. Null if unknown. */
    public function getCommitShaShort(): ?string
    {
        $sha = $this->getCommitSha();
        return $sha ? substr($sha, 0, 7) : null;
    }

    /**
     * Compare the running code's VERSION against the schema version the database
     * records, so a half-applied upgrade is visible on screen instead of only in
     * the migration log.
     *
     * bin/migrate.php advances sc_version only after a clean run, so a database
     * left behind by a failed migration reads exactly the same as one nobody has
     * migrated yet. Both mean the same thing to whoever is looking at the screen:
     * the code and the schema do not match.
     *
     * The cached copy of system_config answers the common case for free. Only a
     * mismatch pays for a live read, because migrate.php does not purge that
     * cache and a stale value would otherwise pin a false warning to every page.
     *
     * @return array{dbVersion: string, appVersion: string, pending: bool}|null
     *         Null when the two agree, or when the schema version cannot be read.
     */
    public function getSchemaVersionMismatch(): ?array
    {
        if (!defined('VERSION')) {
            return null;
        }

        $appVersion = trim((string) VERSION);
        $dbVersion = trim((string) ($this->getSystemConfig('sc_version') ?? ''));

        if ($appVersion === '' || $dbVersion === '' || version_compare($appVersion, $dbVersion, '==')) {
            return null;
        }

        // The cached value says the two differ. Confirm against the live row
        // before telling anybody their database is behind.
        try {
            $live = $this->db->rawQueryOne("SELECT value FROM system_config WHERE name = 'sc_version' LIMIT 1");
            $liveVersion = trim((string) ($live['value'] ?? ''));
            if ($liveVersion !== '') {
                $dbVersion = $liveVersion;
            }
        } catch (Throwable) {
            // Keep the cached value. A row that cannot be read right now is not a
            // reason to hide a mismatch there is already evidence for.
        }

        if (version_compare($appVersion, $dbVersion, '==')) {
            return null;
        }

        return [
            'dbVersion' => $dbVersion,
            'appVersion' => $appVersion,
            'pending' => version_compare($appVersion, $dbVersion, '>'),
        ];
    }

    public function getRemoteURL(): ?string
    {
        // Not kept in the file cache: a process started before the address was
        // saved, such as a scheduled task, would put the old one back there, and
        // every page would read it for up to an hour.
        return StsUrlUtility::base(SYSTEM_CONFIG['remoteURL'] ?? null);
    }

    public function getIntelisSyncAPIKey(): string
    {
        return $this->fileCache->get('sts-api-key', function () {
            $stsKey = SYSTEM_CONFIG['sts']['api_key'] ?? '';
            if ($stsKey == '' || empty($stsKey)) {
                /** @var ConfigService $configService */
                $configService = ContainerRegistry::get(ConfigService::class);
                $stsKey = $updatedConfig['sts.api_key'] = $configService->generateAPIKeyForSTS();
                try {
                    $configService->updateConfig($updatedConfig);
                } catch (RuntimeException $e) {
                    // The key is made from the domain, so it is the same next time: labs can still use it.
                    LoggerUtility::logError('Could not save the STS API key: ' . $e->getMessage());
                }
            }
            return $stsKey;
        });
    }

    /**
     * The client's address, for the audit trail, the login history and the logs.
     * Never use it to allow or refuse a request. See ClientIpUtility for which
     * proxies are believed. Null without a request, as from the command line.
     */
    public static function getClientIpAddress(?ServerRequestInterface $request = null): ?string
    {
        if (!$request instanceof ServerRequestInterface) {
            $request = AppRegistry::get('request');
        }
        if (!$request instanceof ServerRequestInterface) {
            return null;
        }

        $proxies = defined('SYSTEM_CONFIG') ? (SYSTEM_CONFIG['security']['trusted_proxies'] ?? []) : [];
        return ClientIpUtility::fromRequest($request, is_array($proxies) || is_string($proxies) ? $proxies : []);
    }


    public function getInstrumentsCount()
    {
        $key = 'instruments_count';
        return $this->fileCache->get($key, function () {
            $this->db->whereEq('status', 'active');
            return $this->db->getValue("instruments", "count(*)");
        }, ['instruments']);
    }

    public function getNonAdminUsersCount()
    {
        $key = 'users_count';
        return $this->fileCache->get($key, function () {
            $this->db->whereNotEq('role_id', 1)->whereEq('status', 'active');
            return $this->db->getValue("user_details", "count(*)");
        }, ['users_count']);
    }

    public function isNonAdmin($userId)
    {
        if (isset($userId) && !empty($userId)) {
            $this->db->whereEq('status', 'active')->whereEq('user_id', $userId);
            return $this->db->getValue("user_details", "role_id");
        } else {
            return false;
        }
    }


    // get data from the system_config table from database
    public function getSystemConfig(?string $name = null): null|array|string
    {
        $cacheKey = 'app_system_config';

        $allConfigs = $this->fileCache->get($cacheKey, function (): array {
            $returnConfig = [];
            $systemConfigResult = $this->db->get('system_config');
            foreach ($systemConfigResult as $config) {
                $returnConfig[$config['name']] = $config['value'];
            }
            return $returnConfig;
        });


        if (session_status() != PHP_SESSION_NONE && empty($_SESSION['instance'])) {
            $instanceResult = $this->db->rawQueryOne("SELECT vlsm_instance_id, instance_facility_name FROM s_vlsm_instance");
            $_SESSION['instance']['type'] = $allConfigs['sc_user_type'] ?? 'standalone';
            $_SESSION['instance']['labId'] = $allConfigs['sc_testing_lab_id'] ?? null;
            // A fresh database has no instance row until setup is done.
            $_SESSION['instance']['facilityName'] = $instanceResult['instance_facility_name'] ?? null;
        }

        return $name ? ($allConfigs[$name] ?? null) : ($allConfigs ?? []);
    }

    // get data from the global_config table from database
    public function getGlobalConfig(?string $name = null): string|array|null
    {
        $cacheKey = 'app_global_config';
        $db = $this->db;
        $allConfigs = $this->fileCache->get($cacheKey, function () use ($db): array {
            $returnConfig = [];
            $configResult = $db->get('global_config');
            foreach ($configResult as $config) {
                $returnConfig[$config['name']] = $config['value'];
            }
            return $returnConfig;
        });

        return $name ? ($allConfigs[$name] ?? null) : ($allConfigs ?? []);
    }

    /**
     * Keep the barcode label of a sample that was just saved, for the next page to print.
     * It stays in the session: the label names the patient, and a page address is logged.
     *
     * @return string the token the next page's address carries as "label", so that two
     *                tabs saving at once each print their own label. Empty when none prints.
     */
    public function keepBarcodeLabel(string $table, string $idColumn, int $sampleId, ?string $patientId): string
    {
        if (in_array($this->getGlobalConfig('bar_code_printing'), [null, '', 'off'], true)) {
            return '';
        }
        $sample = $this->db->rawQueryOne(
            "SELECT s.sample_code, s.remote_sample_code, s.sample_collection_date, f.facility_name
                FROM $table AS s
                LEFT JOIN facility_details AS f ON f.facility_id = s.facility_id
                WHERE s.$idColumn = ?",
            [$sampleId]
        );
        // The same code as the request list shows.
        $code = $sample[$this->isSTSInstance() ? 'remote_sample_code' : 'sample_code'] ?? '';
        if ($code === '') {
            return '';
        }
        $collected = DateUtility::humanReadableDateFormat($sample['sample_collection_date'] ?? '', true);
        $token = bin2hex(random_bytes(8));
        $_SESSION['barcodeLabels'][$token] = [
            $code,
            ($sample['facility_name'] ?? '') . " | $collected",
            (string) $patientId,
        ];
        // A label whose page never opened is dropped in the end.
        $_SESSION['barcodeLabels'] = array_slice($_SESSION['barcodeLabels'], -10, null, true);
        return $token;
    }

    /**
     * Emit the barcode-printing script tags based on global configuration.
     * The label from keepBarcodeLabel() that the page's address names is printed once.
     * Usage: <?= CommonService::barcodeScripts(); ?>
     */
    public static function barcodeScripts(): string
    {
        /** @var CommonService $commonService */
        $commonService = ContainerRegistry::get(self::class);
        $barCodePrintingMode = $commonService->getGlobalConfig('bar_code_printing');

        if (empty($barCodePrintingMode) || strtolower((string) $barCodePrintingMode) === 'off') {
            return '';
        }

        $scripts = [];

        if ($barCodePrintingMode === 'dymo-labelwriter-450') {
            $scripts[] = sprintf(
                '<script src="/assets/js/DYMO.Label.Framework.js?v=%s"></script>',
                self::getAssetVersion('/assets/js/DYMO.Label.Framework.js')
            );
            $scripts[] = sprintf(
                '<script src="/uploads/barcode-formats/dymo-format.js?v=%s"></script>',
                self::getAssetVersion('/uploads/barcode-formats/dymo-format.js')
            );
            $scripts[] = sprintf(
                '<script src="/assets/js/dymo-print.js?v=%s"></script>',
                self::getAssetVersion('/assets/js/dymo-print.js')
            );
        } elseif ($barCodePrintingMode === 'zebra-printer') {
            $messages = [
                'noPrinter' => _translate('No printer selected. Please select a printer first.'),
                'noBarcode' => _translate('Invalid barcode data. Please provide a valid barcode.'),
                'noFormat' => _translate('Label format is not defined. Please ensure the format template is loaded.'),
                'failed' => _translate(
                    'The label did not print. Please check your printer connection and try again.'
                ),
            ];
            $texts = [];
            foreach ($messages as $name => $text) {
                $texts[] = "$name: " . _jsEscape($text);
            }
            $scripts[] = '<script>window.zebraMessages = {' . implode(', ', $texts) . '};</script>';
            $scripts[] = sprintf(
                '<script src="/assets/js/zebra-browserprint.js?v=%s"></script>',
                self::getAssetVersion('/assets/js/zebra-browserprint.js')
            );
            $scripts[] = sprintf(
                '<script src="/uploads/barcode-formats/zebra-format.js?v=%s"></script>',
                self::getAssetVersion('/uploads/barcode-formats/zebra-format.js')
            );
            $scripts[] = sprintf(
                '<script src="/assets/js/zebra-print.js?v=%s"></script>',
                self::getAssetVersion('/assets/js/zebra-print.js')
            );
        }

        $token = is_string($_GET['label'] ?? null) ? $_GET['label'] : '';
        $label = $_SESSION['barcodeLabels'][$token] ?? null;
        unset($_SESSION['barcodeLabels'][$token]);
        if ($scripts !== [] && is_array($label)) {
            $scripts[] = '<script>printSavedLabel(' . implode(', ', array_map(_jsEscape(...), $label)) . ');</script>';
        }

        return implode(PHP_EOL, $scripts) . PHP_EOL;
    }

    private static function getAssetVersion(string $relativePath): int
    {
        $absolutePath = rtrim(WEB_ROOT, DIRECTORY_SEPARATOR) . $relativePath;
        return file_exists($absolutePath) ? (int) filemtime($absolutePath) : time();
    }



    public function getDataByTableAndFields($table, $fields, $option = true, $condition = null, $group = null): mixed
    {
        return MemoUtility::remember(function () use ($table, $fields, $option, $condition, $group) {
            $response = [];
            if (!is_array($fields)) {
                $fields = [$fields];
            }

            $query = "SELECT " . implode(",", $fields) . " FROM " . $table;
            if ($condition) {
                $query .= " WHERE $condition";
            }

            if (!empty($group)) {
                $query .= " GROUP BY $group";
            }
            $results = $this->db->rawQuery($query);
            if ($option) {
                foreach ($results as $row) {
                    $response[$row[$fields[0]]] = $row[$fields[1]];
                }
            } else {
                $response = $results;
            }
            return $response;
        });
    }


    /**
     *
     * @param string $tableName
     * @param string|array|null $conditions
     * @param string|array|null $columns
     * @param int|array|null $numRows number of rows to fetch
     * @return array|null
     * @throws Exception
     */
    public function fetchDataFromTable(string $tableName, string|array|null $conditions = [], string|array|null $columns = '*', $numRows = null): ?array
    {
        return MemoUtility::remember(function () use ($tableName, $conditions, $columns, $numRows) {
            if ($this->db == null || ($tableName === '' || $tableName === '0')) {
                return null;
            }

            if (!isset($columns) || $columns == '' || ($columns === '' || $columns === '0' || $columns === [])) {
                $columns = '*';
            }

            if ($conditions !== '' && ($conditions !== '' && $conditions !== '0' && $conditions !== [])) {
                $conditions = is_array($conditions) ? $conditions : [$conditions];
                foreach ($conditions as $where) {
                    // Each condition is SQL written by the caller, with no '?' in it.
                    if ($where !== null && trim((string) $where) !== '') {
                        $this->db->whereRaw((string) $where);
                    }
                }
            }

            return $this->db->get($tableName, $numRows, $columns);
        });
    }

    public static function encrypt($message, $key): string
    {
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

            $cipher = sodium_bin2base64(
                $nonce .
                sodium_crypto_secretbox(
                    (string) $message,
                    $nonce,
                    (string) $key
                ),
                SODIUM_BASE64_VARIANT_URLSAFE
            );
            sodium_memzero($message);
            sodium_memzero($key);
            return $cipher;
        } catch (Throwable) {
            return $message;
        }
    }

    public static function decrypt($encrypted, $key): string
    {
        try {
            $decoded = sodium_base642bin((string) $encrypted, SODIUM_BASE64_VARIANT_URLSAFE);
            if ($decoded === '' || $decoded === '0') {
                throw new SystemException('The message encoding failed');
            }
            if (strlen($decoded) < (SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES)) {
                throw new SystemException('The message was truncated');
            }
            $nonce = substr($decoded, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = substr($decoded, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

            $plain = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
            if ($plain === false) {
                throw new SystemException('The message was tampered with in transit');
            }
            sodium_memzero($ciphertext);
            sodium_memzero($key);
            return $plain;
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * Encrypts a patient's details for saving, and marks the row encrypted. With no valid
     * key the row stays as it is, marked 'no': a row marked encrypted that holds plain
     * text shows a blank patient. On the Cameroon form the mark stays 'yes', because its
     * users choose the option to keep these patients from view.
     *
     * @param array<string, mixed> $row
     * @param key-of<PatientKeyService::ENCRYPTED> $table
     * @return array<string, mixed>
     */
    public static function encryptPatientDetails(array $row, string $table, string $key): array
    {
        $key = PatientKeyService::bytes($key);
        if ($key === null) {
            LoggerUtility::logWarning('Encrypt PII was chosen, but this instance has no valid encryption key.');
            $form = (int) ContainerRegistry::get(self::class)->getGlobalConfig('vl_form');
            return ['is_encrypted' => $form === CAMEROON ? 'yes' : 'no'] + $row;
        }
        $mark = 'no';
        foreach (PatientKeyService::ENCRYPTED[$table][1] as $column) {
            if (($row[$column] ?? '') !== '') {
                $row[$column] = self::encryptOrFail((string) $row[$column], $key);
                $mark = 'yes';
            }
        }
        return ['is_encrypted' => $mark] + $row;
    }

    /** encrypt() gives the plain text back when it fails. This stops the save instead. */
    public static function encryptOrFail(string $text, string $key): string
    {
        $encrypted = self::encrypt($text, $key);
        if ($encrypted === $text) {
            throw new SystemException('The patient details could not be encrypted.');
        }
        return $encrypted;
    }

    /** The form field of each patient detail that "Encrypt PII" encrypts. */
    private const array PATIENT_FIELDS = [
        'patient_art_no' => 'artNo', 'patient_id' => 'patientId', 'patient_code' => 'patientCode',
        'patient_first_name' => 'patientFirstName', 'patient_middle_name' => 'patientMiddleName',
        'patient_last_name' => 'patientLastName', 'patient_name' => 'firstName', 'patient_surname' => 'lastName',
        'child_id' => 'childId', 'child_name' => 'childName', 'child_surname' => 'childSurname',
        'mother_id' => 'mothersId', 'mother_name' => 'mothersName', 'mother_surname' => 'mothersSurname',
    ];

    /**
     * The form fields of the patient details that the key does not open. The edit form shows
     * them blank, and they can stay blank: keepHiddenPatientDetails() keeps the saved text.
     *
     * @param array<string, mixed> $saved the row as saved, marked encrypted
     * @return list<string>
     */
    public function hiddenPatientFields(array $saved): array
    {
        $key = (string) $this->getGlobalConfig('key');
        return array_values(array_filter(
            self::PATIENT_FIELDS,
            static fn(string $column): bool => ($saved[$column] ?? '') !== ''
                && self::crypto('decrypt', (string) $saved[$column], $key) === '',
            ARRAY_FILTER_USE_KEY
        ));
    }

    /**
     * Keeps the patient details that the edit form could not show. A row marked encrypted
     * can hold text its key does not open. The form shows it as a blank field, and a blank
     * that comes back must not erase the saved text.
     *
     * @param array<string, mixed> $row the row to save
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    public function keepHiddenPatientDetails(
        array $row,
        string $table,
        string $idColumn,
        mixed $id,
        array $columns
    ): array {
        $list = '`' . implode('`, `', $columns) . '`';
        $saved = $this->db->rawQueryOne("SELECT is_encrypted, $list FROM `$table` WHERE `$idColumn` = ?", [$id]);
        if (($saved['is_encrypted'] ?? null) !== 'yes') {
            return $row;
        }
        $key = (string) $this->getGlobalConfig('key');
        $kept = false;
        foreach ($columns as $column) {
            $text = (string) $saved[$column];
            $isBlank = trim((string) ($row[$column] ?? '')) === '';
            // The key can arrive while the form is open: the form says what it could not show.
            $wasHidden = in_array(self::PATIENT_FIELDS[$column] ?? '', (array) ($_POST['hiddenFields'] ?? []), true);
            if ($text !== '' && $isBlank && ($wasHidden || self::crypto('decrypt', $text, $key) === '')) {
                unset($row[$column]);
                $kept = true;
            }
        }
        if (!$kept) {
            return $row;
        }
        // The kept text needs the mark, so what was typed beside it is encrypted too.
        if (($row['is_encrypted'] ?? null) !== 'yes') {
            $row = self::encryptPatientDetails($row, $table, $key);
        }
        return ['is_encrypted' => 'yes'] + $row;
    }

    /**
     * An API update of a row marked encrypted keeps it encrypted. The API has no "Encrypt PII"
     * answer, so the saved mark stands, and what the post brings is encrypted like the rest.
     *
     * The API used to send the encrypted text itself. A client can still hold it and post it
     * back, alone or joined with a name it changed. It is opened first, or encrypted twice.
     * Without the key that opens it, the saved patient details all stay.
     *
     * @param array<string, mixed> $row the columns to update
     * @param array<string, mixed> $saved the row as saved
     * @param key-of<PatientKeyService::ENCRYPTED> $table
     * @return array<string, mixed>
     */
    public function keepPatientEncrypted(array $row, array $saved, string $table): array
    {
        if (($saved['is_encrypted'] ?? null) !== 'yes') {
            return $row;
        }
        unset($row['is_encrypted']);
        $columns = array_flip(PatientKeyService::ENCRYPTED[$table][1]);
        $savedKey = (string) $this->getGlobalConfig('key');
        foreach (array_keys(array_intersect_key($row, $columns)) as $column) {
            // The API sent this one blank, because the key does not open it.
            $isHidden = ($saved[$column] ?? '') !== '' && self::crypto('decrypt', $saved[$column], $savedKey) === '';
            if ($isHidden && trim((string) $row[$column]) === '') {
                unset($row[$column]);
            }
        }
        $key = PatientKeyService::bytes($savedKey);
        if ($key === null) {
            $isPlain = preg_match(self::ENCRYPTED_WORD, implode(' ', array_intersect_key($saved, $columns))) !== 1;
            return $isPlain ? $row : array_diff_key($row, $columns);
        }
        foreach (array_keys(array_intersect_key($row, $columns)) as $column) {
            $text = trim((string) $row[$column]);
            if ($text === '') {
                continue;
            }
            if ($text === ($saved[$column] ?? null)) {
                unset($row[$column]);
                continue;
            }
            $isOpened = true;
            $text = preg_replace_callback(self::ENCRYPTED_WORD, static function (array $word) use ($key, &$isOpened) {
                $plain = (string) self::decrypt($word[0], $key);
                $isOpened = $isOpened && $plain !== '';
                return $plain;
            }, $text);
            if (!$isOpened) {
                LoggerUtility::logWarning('An API update kept the saved patient details: the key does not open them.');
                return array_diff_key($row, $columns);
            }
            $row[$column] = self::encryptOrFail((string) $text, $key);
        }
        return $row;
    }

    /** A word that encrypt() made: none is shorter than 56 characters. */
    private const string ENCRYPTED_WORD = '/(?<!\S)[A-Za-z0-9_-]{55,}={0,2}(?!\S)/';

    /**
     * A lab without a key saves the patient of a marked row as plain text. The lab sees its
     * own patients. The STS does not. No text that encrypt() made is shorter than 56 characters.
     */
    private static function isPlainInTheLab(string $text): bool
    {
        if (preg_match('/^[A-Za-z0-9_-]{55,}={0,2}$/D', $text) === 1) {
            return false;
        }
        $general = ContainerRegistry::get(self::class);
        return $general->isLISInstance() || $general->isStandaloneInstance();
    }

    public static function crypto(?string $action, ?string $inputString, $key = null): ?string
    {
        if ($inputString === null || $inputString === '') {
            return $inputString;
        }
        return match ($action) {
            'encrypt' => self::encrypt($inputString, PatientKeyService::bytes($key)),
            'decrypt' => self::isPlainInTheLab($inputString)
                ? $inputString
                : self::decrypt($inputString, PatientKeyService::bytes($key) ?? ''),
            'doNothing' => $inputString,
            default => null,
        };
    }

    /**
     * Writes one user activity log entry. See ActivityLogService for $extra:
     * the record the entry is about, what changed, and whether it is important.
     *
     * @param string|null $userId Who did it, for a call with no web session (the
     *                            mobile API); a web request takes the session's user.
     * @param array<string, mixed> $extra
     */
    public function activityLog($eventType, $action, $resource, ?string $userId = null, array $extra = []): void
    {
        ContainerRegistry::get(ActivityLogService::class)
            ->record((string) $eventType, (string) $action, $resource === null ? null : (string) $resource, $extra, $userId);
    }

    /** See ActivityLogService::sessionHash(). */
    public function sessionHash(): string
    {
        return ActivityLogService::sessionHash();
    }

    /** See ActivityLogService::userAgent(). */
    public function userAgent(): string
    {
        return ActivityLogService::userAgent();
    }

    public function getUserMappedProvinces($facilityMap = null): mixed
    {
        return MemoUtility::remember(function () use ($facilityMap): string {
            $facilityMap ??= $_SESSION['facilityMap'] ?? null;

            $query = "SELECT DISTINCT gd.geo_name, gd.geo_id, gd.geo_code
                        FROM geographical_divisions as gd";

            if (!empty($facilityMap)) {
                $query .= " JOIN facility_details as f ON f.facility_state_id=gd.geo_id
                    WHERE gd.geo_parent = 0 AND
                    gd.geo_status='active' AND
                    f.facility_id IN (" . $this->db->inIntList($facilityMap) . ")
                    ORDER BY gd.geo_name ASC";
                $result = $this->db->rawQuery($query);
            } else {
                $query .= " WHERE gd.geo_parent = 0 AND gd.geo_status='active' ORDER BY gd.geo_name ASC";
                $result = $this->db->rawQuery($query);
            }

            $options = array_map(static function (array $row): string {
                $id = (int) $row['geo_id'];
                $code = OutputEscapeUtility::requestValue($row['geo_code']);
                $name = OutputEscapeUtility::requestValue($row['geo_name']);
                return "<option data-code='$code' data-province-id='$id' data-name='$name' value='$id##$code'> $name </option>";
            }, $result);

            array_unshift($options, "<option value=''>" . _translate("-- Select --") . " </option>");

            return implode('', $options);
        });
    }

    public function generateSelectOptions($optionList, $selectedOptions = [], $emptySelectText = false): mixed
    {
        return MemoUtility::remember(function () use ($optionList, $selectedOptions, $emptySelectText): string {

            $response = '';

            if (empty($optionList)) {
                return '';
            }
            if ($emptySelectText !== false) {
                $response .= "<option value=''>" . htmlspecialchars((string) $emptySelectText) . "</option>";
            }

            foreach ($optionList as $optId => $optName) {
                $selectedText = '';
                if (
                    // A stored "0" is a value: empty() would leave it unselected.
                    (!empty($selectedOptions) || $selectedOptions === '0') &&
                    (
                        ($optId == $selectedOptions) ||
                        (is_array($selectedOptions) && in_array($optId, $selectedOptions))
                    )
                ) {
                    $selectedText = "selected='selected'";
                }
                $response .= "<option value='" . htmlspecialchars($optId) . "' $selectedText>" . htmlspecialchars($optName) . "</option>";
            }
            return $response;
        });
    }

    public function getLastModifiedDateTime($tableName, $modifiedDateTimeColName = 'updated_datetime')
    {
        $query = "SELECT $modifiedDateTimeColName
                    FROM $tableName
                    ORDER BY $modifiedDateTimeColName DESC
                    LIMIT 1";

        $result = $this->db->rawQueryOne($query);

        if (DateUtility::isDateValid($result[$modifiedDateTimeColName] ?? null)) {
            return $result[$modifiedDateTimeColName];
        } else {
            return null;
        }
    }

    public function getTestingPlatforms($testType = null, bool $scopeToLab = false): mixed
    {
        // When asked to scope (e.g. the batch instrument picker), restrict to the
        // current user's lab. $_SESSION['labId'] is only non-null for a user who
        // acts as a single lab, so a non-lab user contributes 0 = no scoping. The
        // captured $labScopeId is part of the memo cache key, so per-lab results
        // never bleed across labs.
        $labScopeId = $scopeToLab ? (int) ($_SESSION['labId'] ?? 0) : 0;
        return MemoUtility::remember(function () use ($testType, $labScopeId) {
            $this->db->whereEq('status', 'active');
            if (!empty($testType)) {
                // whereRaw() wraps the OR in parentheses. Without them the status and
                // lab conditions applied only to "supported_tests IS NULL", and every
                // instrument that lists the test type showed, inactive or in another lab.
                $this->db->whereRaw(
                    "JSON_SEARCH(supported_tests, 'all', ?) IS NOT NULL OR supported_tests IS NULL",
                    [(string) $testType]
                );
            }
            // Lab axis (NULL-tolerant): own lab's instruments plus any not bound to a
            // lab, so existing installs (instruments with no lab_id) are unaffected.
            if ($labScopeId > 0) {
                $this->db->whereRaw('lab_id = ? OR lab_id IS NULL', [$labScopeId]);
            }
            $this->db->orderBy('machine_name', "ASC");
            return $this->db->get('instruments');
        });
    }

    /**
     * Adds the testing platforms a saved record uses to an edit form's platform list.
     *
     * getTestingPlatforms() lists active instruments only. If a record was saved with
     * an instrument that is now inactive, its platform is missing from the list, the
     * field renders blank and the next save clears it. Each missing value is added
     * with the label "<name> (Inactive)", so it stays selected.
     *
     * A value is the option value the form selects: "<name>##<instrument id>", or the
     * name alone on forms keyed by name. A value with no instrument id is skipped.
     *
     * @param array<string, string> $platformList Option value => label.
     * @param iterable<string|null> $savedValues The option values the record selects.
     * @return array<string, string>
     */
    public function withSavedPlatforms(array $platformList, iterable $savedValues): array
    {
        foreach ($savedValues as $value) {
            // Keep the value exactly as stored: the form selects on it byte for byte.
            $value = (string) $value;
            if (trim($value) === '' || str_ends_with($value, '##') || isset($platformList[$value])) {
                continue;
            }
            $name = explode('##', $value, 2)[0];
            $platformList[$value] = trim($name . ' (' . _translate('Inactive') . ')');
        }
        return $platformList;
    }

    public function getDataFromOneFieldAndValue($tablename, $fieldname, $fieldValue, $condition = null): mixed
    {
        return MemoUtility::remember(function () use ($tablename, $fieldname, $fieldValue, $condition) {
            $query = "SELECT * FROM $tablename WHERE $fieldname = ?";
            if (!empty($condition) && $condition != '') {
                $query .= " AND $condition";
            }
            return $this->db->rawQueryOne($query, [$fieldValue]);
        });
    }

    public function getRejectionReasons($testType): array
    {
        return MemoUtility::remember(function () use ($testType): array {
            $rejectionReasons = [];
            $rejArray = ['general', 'whole blood', 'plasma', 'dbs', 'testing'];
            if (in_array($testType, ['vl', 'eid', 'covid19', 'hepatitis', 'tb', 'generic-tests'])) {
                foreach ($rejArray as $rej) {
                    $rejectionReasons[$rej] = $rej;
                }
            }
            return $rejectionReasons;
        });
    }

    public function getValueByName($fieldValue = null, $fieldName = null, $tableName = null, $returnFieldName = null)
    {

        if (empty($fieldValue) || empty($fieldName) || empty($tableName) || empty($returnFieldName)) {
            return null;
        }


        // A JSON payload can carry true, a list or an object here. where() matched
        // the first row for true. Nothing matches any of them.
        if (is_bool($fieldValue) || !is_scalar($fieldValue)) {
            return null;
        }

        return MemoUtility::remember(function () use ($fieldValue, $fieldName, $tableName, $returnFieldName) {
            $this->db->whereEq($fieldName, $fieldValue);
            return $this->db->getValue($tableName, $returnFieldName);
        });
    }


    public function getLocaleList(?int $formId = null): mixed
    {
        return MemoUtility::remember(function () use ($formId): array {
            if ($formId === null || $formId === 0 || $formId == 0) {
                $formId = (int) $this->getGlobalConfig('vl_form') ?? 0;
            }
            // Locale mapping
            $localeMap = [
                'en_US' => 'English',
                'fr_FR' => 'French',
                'en_CM' => 'English_Cameroon',
                'fr_CM' => 'French_Cameroon'
            ];

            // Define Cameroon locales
            $cameroonLocales = ['en_CM', 'fr_CM'];

            if ($formId === CAMEROON) {
                // Keep only Cameroon locales
                $localeMap = array_intersect_key($localeMap, array_flip($cameroonLocales));
            } elseif ($formId !== 0) {
                // Remove Cameroon locales for other specific countries
                $localeMap = array_diff_key($localeMap, array_flip($cameroonLocales));
            }
            // If 0, keep all locales in $localeMap

            return $localeMap;
        });
    }

    public function activeReportFormats($module): array
    {
        $countryShortCode = $this->getCountryShortCode();

        $pdfFormatPaths = glob(APPLICATION_PATH . "/$module/results/pdf/result-pdf-$countryShortCode*.{php}", GLOB_BRACE);

        if ($pdfFormatPaths === [] || $pdfFormatPaths === false) {
            return [];
        }

        return array_map(function ($formatPath) use ($countryShortCode) {
            $baseName = pathinfo($formatPath, PATHINFO_BASENAME);
            $formatName = str_replace(['.php', "result-pdf-$countryShortCode"], '', $baseName);

            if ($baseName == "result-pdf-$countryShortCode.php") {
                return ["pdf/$baseName" => "Default"];
            }

            return ["pdf/$baseName" => $countryShortCode . strtoupper($formatName)];
        }, $pdfFormatPaths);
    }


    public function getCountryShortCode(): string
    {
        $this->db->whereEq('vlsm_country_id', (int) $this->getGlobalConfig('vl_form'));
        return $this->db->getValue("s_available_country_forms", "short_name");
    }

    public function trackQRPageViews($type, $typeId, $sampleCode): void
    {

        /** @var ServerRequestInterface $request */
        $request = AppRegistry::get('request');

        $data = [
            'test_type' => $type,
            'test_type_id' => $typeId,
            'sample_code' => $sampleCode,
            'browser' => $this->getClientBrowser($request),
            'operating_system' => $this->getClientOS($request),
            'date_time' => DateUtility::getCurrentDateTime(),
            'ip_address' => self::getClientIpAddress($request),
        ];

        $this->db->insert('track_qr_code_page', $data);
    }

    public function getClientOS(?ServerRequestInterface $request = null): string
    {
        if (!$request instanceof ServerRequestInterface) {
            $request = AppRegistry::get('request');
        }

        $userAgent = (string) ($request->getServerParams()['HTTP_USER_AGENT'] ?? '');

        if ($userAgent === '') {
            return "Unknown OS";
        }

        $osArray = [
            '/windows nt 10/i' => 'Windows 10',
            '/windows nt 6.3/i' => 'Windows 8.1',
            '/windows nt 6.2/i' => 'Windows 8',
            '/windows nt 6.1/i' => 'Windows 7',
            '/windows nt 6.0/i' => 'Windows Vista',
            '/windows nt 5.2/i' => 'Windows Server 2003/XP x64',
            '/windows nt 5.1/i' => 'Windows XP',
            '/windows xp/i' => 'Windows XP',
            '/windows nt 5.0/i' => 'Windows 2000',
            '/windows me/i' => 'Windows ME',
            '/win98/i' => 'Windows 98',
            '/win95/i' => 'Windows 95',
            '/win16/i' => 'Windows 3.11',
            '/macintosh|mac os x/i' => 'Mac OS X',
            '/mac_powerpc/i' => 'Mac OS 9',
            '/linux/i' => 'Linux',
            '/ubuntu/i' => 'Ubuntu',
            '/iphone/i' => 'iPhone',
            '/ipod/i' => 'iPod',
            '/ipad/i' => 'iPad',
            '/android/i' => 'Android',
            '/blackberry/i' => 'BlackBerry',
            '/webos/i' => 'Mobile',
            '/fedora/i' => 'Fedora',
            '/debian/i' => 'Debian',
            '/freebsd/i' => 'FreeBSD',
            '/openbsd/i' => 'OpenBSD',
            '/netbsd/i' => 'NetBSD',
            '/sunos/i' => 'SunOS',
            '/solaris/i' => 'Solaris',
            '/aix/i' => 'AIX'
        ];

        foreach ($osArray as $regex => $value) {
            if (preg_match($regex, $userAgent)) {
                return $value;
            }
        }

        // Return fallback message
        return "Unknown OS";
    }



    public function getClientBrowser(?ServerRequestInterface $request = null): string
    {
        if (!$request instanceof ServerRequestInterface) {
            $request = AppRegistry::get('request');
        }

        $userAgent = (string) ($request->getServerParams()['HTTP_USER_AGENT'] ?? '');

        if ($userAgent === '') {
            return "Unknown Browser";
        }

        $browserArray = [
            '/brave/i' => 'Brave',
            '/edge/i' => 'Edge',
            '/chrome/i' => 'Chrome', // Must come before Safari
            '/safari/i' => 'Safari',
            '/firefox/i' => 'Firefox',
            '/opera|opr/i' => 'Opera', // Include OPR for modern Opera
            '/msie|trident/i' => 'Internet Explorer',
            '/netscape/i' => 'Netscape',
            '/maxthon/i' => 'Maxthon',
            '/konqueror/i' => 'Konqueror',
            '/mobile/i' => 'Mobile Browser',
            '/applewebkit/i' => 'Webkit Browser',
        ];

        foreach ($browserArray as $regex => $value) {
            if (preg_match($regex, $userAgent)) {
                return $value;
            }
        }

        return "Unknown Browser";
    }

    public static function isAjaxRequest(ServerRequestInterface $request): bool
    {
        // Treat as AJAX only when explicitly marked and coming from same origin
        $xrw = strtolower($request->getHeaderLine('X-Requested-With'));
        if ($xrw !== 'xmlhttprequest') {
            return false;
        }

        // Same-origin guard to avoid easy bypass with forged header
        return self::isSameOriginRequest($request);
    }

    /**
     * Whether the page that sent this request is of this site: its Origin, or
     * else its Referer, has the scheme, host and port the request was sent to.
     *
     * Behind a proxy that ends TLS, the request reaches PHP over plain HTTP. The
     * scheme the browser used is then read from X-Forwarded-Proto, and a port
     * the proxy left out of Host from X-Forwarded-Port. A page on another site
     * cannot set either header on a signed-in request: the CORS rules allow
     * neither, and send no credentials.
     */
    public static function isSameOriginRequest(ServerRequestInterface $request): bool
    {
        // Slim sets the Host header to the URI's host alone, without the port.
        // The Host the browser sent, port and all, is still in HTTP_HOST.
        $hostHeader = strtolower(trim((string) ($request->getServerParams()['HTTP_HOST'] ?? '')))
            ?: strtolower(trim($request->getHeaderLine('Host')));
        if ($hostHeader === '') {
            return false;
        }

        [$reqHost, $reqPortFromHost] = self::splitHostAndPort($hostHeader);
        if ($reqHost === '') {
            return false;
        }

        $forwardedScheme = self::firstForwardedValue($request, 'X-Forwarded-Proto', '/^https?$/');
        $reqScheme = $forwardedScheme ?? self::inferRequestScheme($request);
        // Behind a proxy, the URI's port is the one the proxy sent to, not the
        // one the browser used, so it counts only for a request sent directly.
        $reqPort = $reqPortFromHost
            ?? self::firstForwardedValue($request, 'X-Forwarded-Port', '/^\d{1,5}$/')
            ?? ($forwardedScheme === null ? $request->getUri()->getPort() : null)
            ?? self::defaultPort($reqScheme);

        $reference = $request->getHeaderLine('Origin') ?: $request->getHeaderLine('Referer');
        if ($reference === '' || strtolower($reference) === 'null') {
            return false;
        }

        $referenceParts = parse_url($reference);
        if ($referenceParts === false || empty($referenceParts['host'])) {
            return false;
        }

        $refScheme = strtolower($referenceParts['scheme'] ?? '');
        if ($refScheme !== 'http' && $refScheme !== 'https') {
            return false;
        }
        $refHost = strtolower($referenceParts['host']);
        $refPort = isset($referenceParts['port']) ? (int) $referenceParts['port'] : self::defaultPort($refScheme);

        return $reqScheme === $refScheme && $reqHost === $refHost && (int) $reqPort === $refPort;
    }

    public static function isCliRequest(): bool
    {
        return php_sapi_name() === 'cli';
    }

    // Helper function to check if the current URI is in the excluded list
    public static function isExcludedUri(string $uri, $excludedUris): bool
    {
        foreach ($excludedUris as $excludedUri) {
            if (fnmatch($excludedUri, $uri)) {
                return true;
            }
        }
        return false;
    }

    private static function splitHostAndPort(string $hostHeader): array
    {
        $host = $hostHeader;
        $port = null;
        // An IPv6 address is written in brackets, and has colons of its own.
        if (str_starts_with($hostHeader, '[')) {
            $end = strpos($hostHeader, ']');
            if ($end === false) {
                return ['', null];
            }
            $rest = substr($hostHeader, $end + 1);
            $port = str_starts_with($rest, ':') && $rest !== ':' ? (int) substr($rest, 1) : null;
            return [substr($hostHeader, 0, $end + 1), $port];
        }
        if (str_contains($hostHeader, ':')) {
            [$host, $portPart] = explode(':', $hostHeader, 2);
            if ($portPart !== '') {
                $port = (int) $portPart;
            }
        }

        return [trim($host), $port];
    }

    /** The scheme of a request sent directly, not through a proxy: https or http. */
    private static function inferRequestScheme(ServerRequestInterface $request): string
    {
        $uriScheme = strtolower($request->getUri()->getScheme());
        if ($uriScheme === 'https' || $uriScheme === 'http') {
            return $uriScheme;
        }

        $https = $request->getServerParams()['HTTPS'] ?? null;
        return (!empty($https) && $https !== 'off' && $https !== '0') ? 'https' : 'http';
    }

    /**
     * The first value of a forwarded header that a chain of proxies may have
     * extended, such as "https, http". Null when absent or not of $pattern.
     */
    private static function firstForwardedValue(
        ServerRequestInterface $request,
        string $header,
        string $pattern
    ): ?string {
        $first = strtolower(trim(explode(',', $request->getHeaderLine($header))[0]));
        return preg_match($pattern, $first) === 1 ? $first : null;
    }

    private static function defaultPort(string $scheme): int
    {
        return $scheme === 'https' ? 443 : 80;
    }


    // Returns the current Instance ID
    public function getInstanceId(): ?string
    {
        return $this->db->getValue("s_vlsm_instance", "vlsm_instance_id");
    }
    public function getSTSToken(): ?string
    {
        return $this->db->getValue("s_vlsm_instance", "sts_token");
    }

    public function getInstanceType(): ?string
    {
        return $_SESSION['instance']['type'] ?? $this->getSystemConfig('sc_user_type');
    }

    public function isSTSInstance(): bool
    {
        return ($this->getInstanceType() === 'remoteuser' || $this->getInstanceType() === 'stsmode');
    }

    public function isLISInstance(): bool
    {
        return ($this->getInstanceType() === 'vluser' || $this->getInstanceType() === 'lismode');
    }

    public function isStandaloneInstance(): bool
    {
        return $this->getInstanceType() === 'standalone';
    }

    public function isCloudLISMode(): bool
    {
        return $this->isSTSInstance() && (($_SESSION['accessType'] ?? null) === 'testing-lab');
    }

    public function treatAsLIS(): bool
    {
        return $this->isLISInstance() || $this->isCloudLISMode();
    }

    /**
     * The lab this session operates AS, when acting as a LIS (treatAsLIS):
     * $_SESSION['labId'] is the effective lab resolved at login (per-user on
     * cloud-LIS). On a LIS install ONLY, fall back to the install's configured
     * lab (sc_testing_lab_id) so a session predating the per-user lab feature
     * still resolves. Null when not acting as a lab, or when nothing resolves --
     * a cloud-LIS operator with no assigned testing lab included.
     *
     * Route every "which lab am I?" decision (e.g. constraining Testing Lab
     * dropdowns) through this method so the resolution lives in one place.
     */
    public function getOwnLabId(): ?int
    {
        if (!$this->treatAsLIS()) {
            return null;
        }
        $sessionLabId = (int) ($_SESSION['labId'] ?? 0);
        if ($sessionLabId > 0) {
            return $sessionLabId;
        }
        // sc_testing_lab_id identifies the operating lab only on a real single-lab
        // LIS install. Cloud-LIS is many labs sharing ONE STS install, so there it
        // is that install's setup value and not this user's lab -- applying it
        // invented a lab for an unassigned operator and stamped it onto the
        // requests they edited. login-process.php already draws this line: it uses
        // the fallback for LIS/standalone only and leaves cloud-LIS null when the
        // user has no testing_lab_id. Keep the two in agreement.
        return $this->isLISInstance()
            ? (((int) ($this->getSystemConfig('sc_testing_lab_id') ?? 0)) ?: null)
            : null;
    }

    /**
     * getOwnLabId() for the API, which has no session: the lab of the install on a
     * LIS, the assigned lab of a lab user on an STS, and null for everyone else. An
     * integration account sees every lab, so it works for none.
     *
     * @param array<string, mixed> $user from UsersService::findUserByApiToken()
     */
    public function labOfUser(array $user): ?int
    {
        if (UsersService::isIntegrationAccount($user)) {
            return null;
        }
        if ($this->isLISInstance()) {
            $labId = $this->getSystemConfig('sc_testing_lab_id');
        } elseif ($this->isSTSInstance() && ($user['access_type'] ?? null) === 'testing-lab') {
            $labId = $user['testing_lab_id'] ?? null;
        }
        return ((int) ($labId ?? 0)) ?: null;
    }

    /**
     * A cloud-LIS operator, not the super-admin, with no testing lab assigned.
     *
     * They work as no lab, so no lab's samples, manifests or referrals are
     * theirs: every lab-scoped read matches nothing and every lab-scoped write
     * is refused. Use this, not getOwnLabId() === null, to tell them from an
     * all-labs user such as an STS admin.
     */
    public function hasNoAssignedLab(): bool
    {
        return $this->isCloudLisNonAdmin() && (int) ($_SESSION['labId'] ?? 0) <= 0;
    }

    /**
     * Whether this session is a lab user's, who is scoped by lab and has no
     * facility map: a cloud-LIS operator who is neither the admin nor an API user.
     * The session form of UsersService::isLabUserRole().
     */
    public function isLabUserSession(): bool
    {
        return $this->isCloudLisNonAdmin() && strtoupper(trim((string) ($_SESSION['roleCode'] ?? ''))) !== 'API';
    }

    /**
     * A cloud-LIS operator who is NOT the super-admin (roleId 1).
     *
     * These users get a restricted, lab-scoped admin surface: only User
     * management and Instruments, both limited to their own lab. The super-admin
     * (role 1) is exempt by design and keeps full access. Returns false for every
     * LIS/standalone user and every STS collection-site user, so any gating built
     * on it is a strict no-op outside cloud-LIS. This is the single chokepoint for
     * the cloud-LIS admin restrictions -- grep it to find every gated surface.
     */
    public function isCloudLisNonAdmin(): bool
    {
        return $this->isCloudLISMode() && (int) ($_SESSION['roleId'] ?? 0) !== 1;
    }

    /**
     * Whether the signed-in user may send a lab commands and read its answers. A cloud-LIS
     * operator works as one lab, and only for that one. Others are held by privileges alone.
     */
    public function mayActForLab(int $labId): bool
    {
        return !$this->isCloudLisNonAdmin()
            || ($labId > 0 && $labId === (int) ($_SESSION['labId'] ?? 0));
    }

    /**
     * The testing lab a request may actually be saved against.
     *
     * When acting as a LIS (treatAsLIS) the lab is not a free choice: this
     * install IS one lab, so a request it creates must name that lab. The forms
     * already constrain the Testing Lab dropdown, but AJAX endpoints bypass ACL
     * and a POST can be replayed with any labId, so the rule only holds if it
     * holds server-side.
     *
     * Why it matters beyond tidiness: sample codes are minted per install with
     * no lab component, so one install writing requests under another install's
     * lab_id puts two counters' codes under one lab -- which is what collides on
     * UNIQUE (sample_code, lab_id) when results sync back. See the collision
     * absorber in STS\ResultsService for the other end of the same problem.
     *
     * One exception, mirroring the dropdown rule in _request-form-body.php: a
     * record already saved against a different lab keeps that lab on edit, so
     * editing an unrelated field never silently reassigns someone else's sample.
     * Pass $table/$primaryKey/$recordId on edit to enable that; omit them on add.
     *
     * On every install, an edit never changes the lab of a sample that is on a
     * manifest (see below). Otherwise a no-op for STS, standalone, and any LIS
     * session with no resolved lab, so it never blanks a lab that used to save fine.
     */
    public function resolveRequestLabId($postedLabId, ?string $table = null, ?string $primaryKey = null, $recordId = null): ?int
    {
        // An operator with no lab assigned saves no request: no lab is theirs.
        if ($this->hasNoAssignedLab()) {
            throw new SystemException(_translate('No testing lab is assigned to you. Ask an administrator to assign one.'), 403);
        }
        $posted = ((int) $postedLabId) ?: null;
        $saved = null;
        $savedLabId = null;
        if (!empty($table) && !empty($primaryKey) && !empty($recordId)) {
            // Only what the checks below need: this runs before the save checks
            // the user may see the sample.
            $saved = $this->db->rawQueryOne(
                "SELECT lab_id, facility_id, sample_package_id, sample_package_code
                   FROM `$table` WHERE `$primaryKey` = ?",
                [$recordId]
            );
            $savedLabId = ((int) ($saved['lab_id'] ?? 0)) ?: null;
        }

        // On every install: a sample on a manifest keeps the manifest's lab. An
        // edit picking another lab left the manifest naming one lab and the sample
        // another; the sample then went to a lab that never received the package.
        // Moving it is Move Manifest's job.
        $onManifest = (int) ($saved['sample_package_id'] ?? 0) > 0
            || trim((string) ($saved['sample_package_code'] ?? '')) !== '';
        if ($savedLabId !== null && $posted !== $savedLabId && $onManifest) {
            LoggerUtility::logWarning('Testing lab kept on a sample that is on a manifest', [
                'table' => $table,
                'record_id' => $recordId,
                'posted' => $posted,
                'kept' => $savedLabId,
                'manifest' => $saved['sample_package_code'] ?? null,
            ]);
            // Told only to someone who may see the sample: this runs before the
            // save checks access, and the notice alone would say it is on a manifest.
            $ownLab = $this->getOwnLabId();
            $facilityMap = trim((string) ($_SESSION['facilityMap'] ?? ''));
            $visible = ($ownLab === null || $ownLab === $savedLabId)
                && ($facilityMap === '' || in_array(
                    (int) ($saved['facility_id'] ?? 0),
                    array_map('intval', explode(',', $facilityMap)),
                    true
                ));
            if ($visible && isset($_SESSION) && is_array($_SESSION)) {
                $_SESSION['labKeptOnManifest'] = _translate(
                    'The testing lab was not changed: this sample is on a manifest. Use Move Manifest to move it to another lab.'
                );
            }
            return $savedLabId;
        }

        $ownLabId = $this->getOwnLabId();
        if ($ownLabId === null) {
            return $posted;
        }
        if ($posted === $ownLabId) {
            return $posted;
        }
        // Keep an existing foreign lab as-is; otherwise this install's own lab.
        $resolved = $savedLabId ?? $ownLabId;
        if ($posted !== null && $posted !== $resolved) {
            // Worth knowing about: the form should not have offered this lab. Either
            // a dropdown somewhere is still unconstrained, or the POST was crafted.
            LoggerUtility::logWarning('Testing lab discarded on a LIS request', [
                'posted' => $posted,
                'resolved' => $resolved,
                'ownLab' => $ownLabId,
            ]);
        }
        return $resolved;
    }

    /**
     * Per-test card labs on the multi-test forms (TB, Custom Tests), aligned to the
     * lab already resolved for the request by resolveRequestLabId().
     *
     * On a LIS a NEW test can only be recorded for this install's own lab, so a card
     * naming some other lab is discarded exactly like the parent lab is. Two things
     * are deliberately left alone:
     *  - a lab already recorded against this sample's tests -- TB samples referred in
     *    carry the referring lab's tests, and an edit here must not rewrite them;
     *  - blank cards, because an empty card means "no test" and filling one in would
     *    create a phantom test row.
     * Pass $testTable/$idColumn/$recordId to enable the first exception.
     *
     * A no-op when not acting as a LIS, or when the request has no resolved lab.
     */
    public function resolveTestCardLabIds(
        array $postedLabIds,
        $requestLabId,
        ?string $testTable = null,
        ?string $idColumn = null,
        $recordId = null
    ): array {
        $labId = ((int) $requestLabId) ?: null;
        if ($labId === null || $this->getOwnLabId() === null) {
            return $postedLabIds;
        }
        $savedLabIds = [];
        if (!empty($testTable) && !empty($idColumn) && !empty($recordId)) {
            $rows = $this->db->rawQuery(
                "SELECT DISTINCT lab_id FROM `$testTable` WHERE `$idColumn` = ?",
                [$recordId]
            );
            $savedLabIds = array_filter(array_map(static fn($r) => (int) ($r['lab_id'] ?? 0), $rows));
        }
        $keep = array_merge([$labId], $savedLabIds);
        return array_map(
            static fn($posted) => ((int) $posted) && !in_array((int) $posted, $keep, true) ? $labId : $posted,
            $postedLabIds
        );
    }

    /**
     * Lab scope for the admin LIST surfaces (users, instruments) on a lab column.
     * Three cases, by design:
     *  - LIS install:        own lab + legacy unassigned -> (col = labId OR col IS NULL)
     *  - cloud-LIS operator: strictly own lab, FAIL CLOSED -> col = labId (or 1=0 if no lab)
     *  - STS admin / collection-site / standalone: no scope (show all) -> ''
     *
     * Distinct from labScopeWhere() (the sample axis, NULL-tolerant for both LIS and
     * cloud-LIS): here cloud-LIS is strict so a shared-STS lab operator never sees
     * another lab's -- or legacy unassigned -- users/instruments.
     *
     * @param string $column the lab column (e.g. 'testing_lab_id' for users, 'lab_id')
     * @param string $alias  table alias holding it; '' for an unaliased single-table query
     */
    public function labAdminScopeWhere(string $column, string $alias = ''): string
    {
        $col = $alias !== '' ? "$alias.$column" : $column;
        $labId = (int) ($_SESSION['labId'] ?? 0);
        if ($this->isLISInstance()) {
            return $labId > 0 ? " ($col = $labId OR $col IS NULL) " : '';
        }
        if ($this->isCloudLisNonAdmin()) {
            return $labId > 0 ? " $col = $labId " : ' 1=0 ';
        }
        return '';
    }

    /**
     * SQL predicate that scopes a sample query to the current user's testing lab.
     *
     * This is the lab axis (which testing lab owns/processes the sample), a
     * distinct concern from the facilityMap axis (which collection sites' data a
     * user may see). Apply it IN ADDITION to any facilityMap filter.
     *
     * Returns '' (no scoping) for everyone who does not act as a single lab, and
     * on a LIS install whose session has no resolved lab id (a session predating
     * the per-user lab feature). It narrows results for a user with a concrete
     * operating lab (LIS install, or a testing-lab user on STS = cloud-LIS).
     *
     * A cloud-LIS operator with no lab assigned matches nothing (' 1=0 '). They
     * work as no lab, so no lab's samples are theirs. A super-admin is exempt,
     * as in labAdminScopeWhere().
     *
     * NULL-tolerant by design: lab_id is only populated once a sample is
     * processed/activated at a lab, so ~half of pre-result samples have none.
     * Including `lab_id IS NULL` keeps a single-lab LIS seeing freshly-registered
     * and in-progress samples (its worklist), while never exposing another lab's
     * assigned (non-NULL, different-lab) samples.
     *
     * @param string $alias table alias that holds lab_id (e.g. 'vl'); '' for none
     */
    public function labScopeWhere(string $alias = 'vl'): string
    {
        if (!$this->treatAsLIS()) {
            return '';
        }
        $labId = (int) ($_SESSION['labId'] ?? 0);
        if ($labId <= 0) {
            return $this->hasNoAssignedLab() ? ' 1=0 ' : '';
        }
        $col = $alias !== '' ? "$alias.lab_id" : 'lab_id';
        return " ($col = $labId OR $col IS NULL) ";
    }

    /**
     * Whether a cloud-LIS operator's lab may open this sample row. The row form of
     * labScopeWhere(), so a link opens every sample the lists show.
     *
     * - True for everyone who is not a cloud-LIS non-admin. LIS installs hold one
     *   lab's samples, and STS collection-site users have no lab.
     * - False when the operator has no lab assigned, as labScopeWhere() then
     *   shows no sample.
     * - True when lab_id is the operator's lab, or NULL (not yet at a lab).
     * - True when the sample was referred to or by the operator's lab. A referral
     *   keeps the sending lab in lab_id, so the receiving lab needs
     *   referred_to_lab_id. Only form_tb and form_generic have these columns.
     *
     * @param array<string, mixed> $sample
     */
    public function sampleInLabScope(array $sample): bool
    {
        if (!$this->isCloudLisNonAdmin()) {
            return true;
        }
        $labId = (int) ($_SESSION['labId'] ?? 0);
        if ($labId <= 0) {
            return false;
        }
        $sampleLab = (int) ($sample['lab_id'] ?? 0);
        return $sampleLab === 0
            || $sampleLab === $labId
            || (int) ($sample['referred_to_lab_id'] ?? 0) === $labId
            || (int) ($sample['referred_by_lab_id'] ?? 0) === $labId;
    }

    /**
     * Whether the current user may act as the testing lab for $facilityId.
     *
     * LIS: single-lab install — true iff $facilityId equals sc_testing_lab_id.
     * STS: multi-lab — user must have access_type='testing-lab' AND the
     *      facility must be in their session facilityMap.
     *
     * Route every "acts as lab" UI/business decision through this method so
     * the rule can be tightened (e.g. to a per-facility lab designation table)
     * in one place without touching call sites.
     */
    public function userActsAsLabForFacility(int $facilityId): bool
    {
        if ($facilityId <= 0) {
            return false;
        }
        if ($this->isLISInstance()) {
            return $facilityId === (int) ($this->getSystemConfig('sc_testing_lab_id') ?? 0);
        }
        if ($this->isSTSInstance()) {
            if (($_SESSION['accessType'] ?? null) !== 'testing-lab') {
                return false;
            }
            $facilityMap = $_SESSION['facilityMap'] ?? '';
            if ($facilityMap === '') {
                return false;
            }
            return in_array(
                $facilityId,
                array_map('intval', explode(',', (string) $facilityMap)),
                true
            );
        }
        return false;
    }

    /**
     * Whether the API refuses what is outside the user's scope (see ApiUserScope).
     * Migration 5.9.46 switches it on. With 'no' in global_config, the API only
     * logs a warning and goes on.
     */
    public function isApiFacilityScopeEnforced(): bool
    {
        return ($this->getGlobalConfig('api_facility_scope_enforce') ?? 'no') === 'yes';
    }

    /**
     * Whether an API user may name this facility or lab. Only an STS limits this.
     * Logs a warning when the user may not. The caller refuses, and only when
     * isApiFacilityScopeEnforced().
     *
     * @param array<string, mixed>|null $user the row UsersService::findUserByApiToken() returns
     */
    public function checkApiFacilityAllowed(int $facilityId, ?string $facilityMap, ?array $user, string $context = ''): bool
    {
        if (!$this->isSTSInstance() || ApiUserScope::of($user, $facilityMap)->allowsFacility($facilityId)) {
            return true;
        }
        $this->logOutOfApiScope($user, $facilityMap, $context, ['facilityId' => $facilityId]);
        return false;
    }

    /**
     * The same for a sample that an API user sends, changes or cancels. A sample
     * that is saved already must be theirs too: a client names it by its lab and
     * appSampleCode, whatever facility it posts.
     *
     * The IDs come as the client sent them. MySQL saves 5.9 as 6, so only a whole
     * number counts as an ID.
     *
     * @param array<string, mixed>|null $user the row UsersService::findUserByApiToken() returns
     * @param array<string, mixed>|null $savedSample its row, with facility_id and lab_id
     */
    public function checkApiSampleAllowed(
        mixed $facilityId,
        mixed $labId,
        ?array $savedSample,
        ?string $facilityMap,
        ?array $user,
        string $context = ''
    ): bool {
        if (!$this->isSTSInstance()) {
            return true;
        }
        $scope = ApiUserScope::of($user, $facilityMap);
        [$facilityId, $labId] = array_map(
            static fn(mixed $id): int => is_scalar($id) && ctype_digit((string) $id) ? (int) $id : 0,
            [$facilityId, $labId]
        );
        $savedFacilityId = (int) ($savedSample['facility_id'] ?? 0);
        if (
            ($facilityId > 0 || $scope->seesEverything())
            && $scope->allowsSample($facilityId, $labId)
            && ($savedSample === null || $scope->allowsSample($savedFacilityId, (int) ($savedSample['lab_id'] ?? 0)))
        ) {
            return true;
        }
        $this->logOutOfApiScope($user, $facilityMap, $context, [
            'facilityId' => $facilityId,
            'labId' => $labId,
            'savedFacilityId' => $savedSample === null ? null : $savedFacilityId,
        ]);
        return false;
    }

    /** @param array<string, int|null> $asked */
    private function logOutOfApiScope(?array $user, ?string $facilityMap, string $context, array $asked): void
    {
        LoggerUtility::logWarning('API facility-scope check failed', [
            'userId' => $user['user_id'] ?? null,
            ...$asked,
            'facilityMap' => $facilityMap,
            'context' => $context,
            'enforce' => $this->isApiFacilityScopeEnforced() ? 'yes' : 'no',
        ]);
    }

    /**
     * Defense-in-depth guard for handlers that accept a facility/lab id from
     * the client. No-op in LIS (single-lab install) and for system admins;
     * in STS the facility must be in the session facilityMap or the request
     * is rejected with 403.
     */
    public function assertFacilityAllowed(int $facilityId): void
    {
        if ($this->isLISInstance()) {
            return;
        }
        if ((int) ($_SESSION['roleId'] ?? 0) === 1) {
            return;
        }
        if (!$this->isSTSInstance()) {
            return;
        }
        // No facility supplied means there is nothing to scope. facility_id is
        // nullable -- a sample can legitimately be saved without a facility
        // (e.g. lab-entered samples) -- so a 0/empty id must NOT be treated as
        // "facility #0" and rejected. A real cross-facility write always carries
        // a facility id > 0, which is still checked below.
        if ($facilityId <= 0) {
            return;
        }
        $facilityMap = $_SESSION['facilityMap'] ?? '';
        // Unmapped users have access to all facilities, so there is nothing to
        // assert. This mirrors the list-view behaviour, which only adds the
        // facility_id filter when a facilityMap is actually present.
        if (empty($facilityMap)) {
            return;
        }
        $allowed = in_array(
            $facilityId,
            array_map('intval', explode(',', (string) $facilityMap)),
            true
        );
        if (!$allowed) {
            throw new SystemException(_translate('You are not authorized for this facility'), 403);
        }
    }

    public function getInstanceName(): ?string
    {
        // Show the operating lab's name when the user is acting as a lab (LIS,
        // or a testing-lab user on STS = cloud-LIS); otherwise the STS label.
        // getOwnLabId() resolves the effective lab (session labId, else the
        // install's configured lab). It is per-user on STS, so the cache key
        // must include the lab id -- a single global key would leak one lab's
        // name to another.
        $labId = $this->getOwnLabId();
        $cacheKey = 'lisLabName_' . ($labId ?? ($this->isSTSInstance() ? 'sts' : 'plain'));
        return $this->fileCache->get($cacheKey, function () use ($labId) {
            $instanceName = [];
            if (!empty($labId)) {
                $lab = $this->facilitiesService->getFacilityById($labId);
                if (!empty($lab['facility_name'])) {
                    $instanceName[] = $lab['facility_name'];
                }
            } elseif ($this->isSTSInstance()) {
                $instanceName[] = _translate("Sample Tracking System");
            }
            $instanceName[] = 'InteLIS';
            return implode(' | ', $instanceName) ?: null;
        });
    }

    public function getLastSTSSyncDateTime()
    {
        if ($this->isSTSInstance()) {
            $dateTime = $this->db->rawQueryOne("SELECT MAX(`requested_on`) AS `dateTime`
                                                    FROM `track_api_requests`");
        } else {
            $lastSyncQuery = "SELECT GREATEST(COALESCE(last_remote_requests_sync, 0),
                                                COALESCE(last_remote_results_sync, 0),
                                                COALESCE(last_remote_reference_data_sync, 0)
                                            ) AS dateTime
                                FROM s_vlsm_instance";
            $dateTime = $this->db->rawQueryOne($lastSyncQuery);
        }
        return (isset($dateTime['dateTime']) && $dateTime['dateTime'] != "") ?
            DateUtility::humanReadableDateFormat($dateTime['dateTime'], false, 'd-M-Y h:i:s a')
            : null;
    }

    // Returns false if string not matched, and returns string if matched
    public function checkIfStringExists(string $sourceString, array $itemsToSearch, int $offset = 0)
    {
        $response = false;
        foreach ($itemsToSearch as $needle) {
            if (stripos($sourceString, (string) $needle, $offset) !== false) {
                return $needle; // stop on first true result
            }
        }
        return $response;
    }

    public function getLastApiSyncByType(string $syncType): ?string
    {
        $lastSyncQuery = "SELECT MAX(`requested_on`) AS `dateTime`
                            FROM `track_api_requests`
                            WHERE `request_type` = ?";
        $dateTime = $this->db->rawQueryOne($lastSyncQuery, [$syncType]);
        return $dateTime['dateTime'] ?? null;
    }

    /**
     * The newest call of one type and test type that moved data. Read newest first
     * along idx_track_api_type_test_requested, stopping at the first that qualifies:
     * MAX() over the same rows read every one of them, which on a lab with 200,000
     * rows on a slow disk took 102 seconds.
     */
    public function getLastApiSyncByTypeAndModule(string $syncType, string $testType): ?string
    {
        $lastSyncQuery = "SELECT `requested_on` AS `dateTime`
                            FROM `track_api_requests`
                            WHERE `request_type` = ? AND `test_type` = ? AND `requested_on` IS NOT NULL
                                AND (`response_data` IS NOT NULL OR `number_of_records` IS NOT NULL)
                            ORDER BY `requested_on` DESC
                            LIMIT 1";
        $dateTime = $this->db->rawQueryOne($lastSyncQuery, [$syncType, $testType]);
        return $dateTime['dateTime'] ?? null;
    }

    /**
     * Record a tracked API call: a track_api_requests row, plus the request and
     * response bodies as compressed files under var/track-api.
     *
     * Sync traffic is most of what passes through here, and most of it moves
     * nothing: every lab asks for requests, commands and metadata on every tick
     * whether or not there is anything to hand over. On an STS serving 41 labs
     * that was 7,000 calls and 14,000 files an hour, and the files alone kept the
     * disk busy most of the time. So:
     *
     *  - $emptyPoll marks a call that moved no data. It is recorded only when
     *    SYSTEM_CONFIG['system']['api_tracking_bodies'] is 'all'. A lab being
     *    alive is already recorded as its heartbeat on facility_details.
     *  - $keepRow keeps the row for an empty poll anyway, for the callers whose
     *    row is read back (the LIS uses its last receive-requests row as the
     *    next pull's since-date). Its bodies are still skipped.
     *  - Bodies that are empty once encoded ({}, [], null) are never written.
     *
     * api_tracking_bodies: 'data' (default) writes bodies for calls that moved
     * data; 'all' records everything, for debugging a single server; 'off' keeps
     * rows but never writes bodies.
     */
    /**
     * @param string|null $responseFile the response body already written to a file, kept
     *     in place of $responseData when the body is too big to hold in memory. It is
     *     compressed as it is, without redaction: pass only bodies that hold no secret.
     */
    public function addApiTracking($transactionId, $user, $numberOfRecords, $requestType, $testType, $url = null, $requestData = null, $responseData = null, $format = null, $labId = null, $facilityId = null, $apiToken = null, bool $emptyPoll = false, bool $keepRow = false, ?string $responseFile = null)
    {
        $transactionId = ApiTrackingStorageUtility::safeTransactionId($transactionId);
        $bodiesMode = $this->getApiTrackingBodiesMode();
        $captureAll = $bodiesMode === 'all';

        if ($emptyPoll && !$keepRow && !$captureAll) {
            return 0;
        }

        try {
            // One timestamp for the row and the day folder its bodies go in, so the
            // viewer finds them from requested_on even across midnight.
            $requestedOn = DateUtility::getCurrentDateTime();

            if ($captureAll || ($bodiesMode === 'data' && !$emptyPoll)) {
                $bodies = [
                    'requests' => $requestData,
                    'responses' => $responseData,
                ];
                foreach ($bodies as $folder => $body) {
                    // A body that cannot be written must not cost the row: a
                    // root-owned day folder once dropped every web call's row
                    // for a month on an STS.
                    try {
                        if ($folder === 'responses' && $responseFile !== null) {
                            $dir = ApiTrackingStorageUtility::ensureDayDirectory($folder, $requestedOn);
                            $file = ArchiveUtility::compressFile($responseFile, "$dir/$transactionId.json");
                            @chmod($file, 0640);
                            continue;
                        }
                        $json = JsonUtility::encodeUtf8Json(ApiTrackingStorageUtility::redactSecrets($body ?? '{}'));
                        if (self::isEmptyTrackingBody($json)) {
                            continue;
                        }

                        $dir = ApiTrackingStorageUtility::ensureDayDirectory($folder, $requestedOn);

                        // Use ArchiveUtility with auto-backend selection
                        $file = ArchiveUtility::compressContent($json, "$dir/$transactionId.json");
                        // Keep archives readable to the app group without exposing them to all local users.
                        @chmod($file, 0640);
                    } catch (Throwable $exc) {
                        LoggerUtility::logError("Could not keep the API $folder body: " . $exc->getMessage());
                    }
                }
            }

            $this->db->reset();
            $data = [
                'transaction_id' => $transactionId ?? null,
                'requested_by' => $user ?? 'system',
                'requested_on' => $requestedOn,
                'number_of_records' => $numberOfRecords ?? 0,
                'request_type' => $requestType ?? null,
                'test_type' => $testType ?? null,
                'api_url' => $url ?? null,
                'facility_id' => $labId ?? null,
                'data_format' => $format ?? null,
                'api_token' => $apiToken ?? null
            ];

            return $this->db->insert("track_api_requests", $data);
        } catch (Throwable $exc) {
            if (!empty($this->db->getLastError())) {
                LoggerUtility::logError('Error in track_api_requests : ' . $this->db->getLastErrno() . ':' . $this->db->getLastError());
            }
            LoggerUtility::logError($exc->getFile() . ":" . $exc->getLine() . " - " . $exc->getMessage());
            return 0;
        }
    }

    private function getApiTrackingBodiesMode(): string
    {
        $mode = defined('SYSTEM_CONFIG') ? (SYSTEM_CONFIG['system']['api_tracking_bodies'] ?? null) : null;
        return in_array($mode, ['off', 'data', 'all'], true) ? $mode : 'data';
    }

    private static function isEmptyTrackingBody(?string $json): bool
    {
        $json = trim((string) $json);
        return in_array($json, ['', '0', '[]', '{}', 'null', '""'], true);
    }

    public function updateSyncDateTime($testType, $facilityIds, $labId, $syncType): void
    {
        try {


            if ($testType == 'generic-tests') {
                $testType = 'genericTests';
            }

            $currentDateTime = DateUtility::getCurrentDateTime();

            if (is_array($facilityIds)) {
                $facilityIds = array_values(array_unique(array_filter($facilityIds)));
            }
            if (!empty($facilityIds)) {

                $facilityAttributes = [
                    "remote{$syncType}Sync" => $currentDateTime,
                    "{$testType}Remote{$syncType}Sync" => $currentDateTime
                ];

                $facilityAttributes = JsonUtility::jsonToSetString(json_encode($facilityAttributes), 'facility_attributes');

                $data = [
                    'facility_attributes' => $this->db->func($facilityAttributes)
                ];

                if (is_array($facilityIds)) {
                    $this->db->whereIn('facility_id', $facilityIds);
                } else {
                    $this->db->whereEq('facility_id', $facilityIds);
                }

                $this->db->update('facility_details', $data);
            }

            if (is_array($labId)) {
                $labId = array_values(array_unique(array_filter($labId)));
            }
            if (!empty($labId)) {
                $facilityAttributes = [
                    "last{$syncType}Sync" => $currentDateTime,
                    "{$testType}Last{$syncType}Sync" => $currentDateTime
                ];
                $facilityAttributes = JsonUtility::jsonToSetString(json_encode($facilityAttributes), 'facility_attributes');
                $data = [
                    'facility_attributes' => $this->db->func($facilityAttributes)
                ];

                if (is_array($labId)) {
                    $this->db->whereIn('facility_id', $labId);
                } else {
                    $this->db->whereEq('facility_id', $labId);
                }
                $this->db->update('facility_details', $data);
            }
        } catch (Throwable $e) {
            LoggerUtility::logError("Error while updating timestamps : " . $e->getFile() . ':' . $e->getLine() . ":" . $this->db->getLastError());
            LoggerUtility::logError("Error while updating timestamps : " . $e->getFile() . ':' . $e->getLine() . ":" . $this->db->getLastQuery());
            LoggerUtility::logError("Error while updating timestamps : " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    public function updateTestRequestsSyncDateTime($testType, $facilityIds, $labId): void
    {
        $this->updateSyncDateTime($testType, $facilityIds, $labId, 'Requests');
    }

    public function updateResultSyncDateTime($testType, $facilityIds, $labId): void
    {
        $this->updateSyncDateTime($testType, $facilityIds, $labId, 'Results');
    }

    public function stringToCamelCase($string, $character = "_", $capitalizeFirstCharacter = false): ?string
    {
        $str = str_replace($character, '', ucwords((string) $string, $character));
        return ($capitalizeFirstCharacter) ? null : lcfirst($str);
    }

    public function getPrimaryKeyField($table)
    {
        if (empty($table)) {
            return null;
        }

        $table = $this->db->escape($table);
        $response = $this->db->rawQueryOne("SHOW KEYS FROM $table WHERE Key_name = 'PRIMARY'");
        return $response['Column_name'] ?? null;
    }

    public function getImplementationPartners()
    {
        $key = 'implementation_partners_list';
        return $this->fileCache->get($key, function () {
            $this->db->whereEq('i_partner_status', 'active');
            $this->db->orderBy('i_partner_name', "ASC");
            return $this->db->get('r_implementation_partners');
        }, ['r_implementation_partners']);
    }

    public function getFundingSources()
    {
        $key = 'funding_sources_list';
        return $this->fileCache->get($key, function () {
            $this->db->whereEq('funding_source_status', 'active');
            $this->db->orderBy('funding_source_name', "ASC");
            return $this->db->get('r_funding_sources');
        }, ['r_funding_sources']);
    }

    /**
     * The stored source_of_request values behind one source, as a filter sees it.
     * LIS and STS rows were written under two names over the years ('vlsm'/'lis',
     * 'vlsts'/'sts'); filtering on one name alone would drop the other half.
     *
     * @return string[]
     */
    public static function storedSourcesOfRequest(string $source): array
    {
        $source = strtolower(trim($source));
        return match ($source) {
            'vlsm', 'lis' => ['vlsm', 'lis'],
            'vlsts', 'sts' => ['vlsts', 'sts'],
            default => [$source],
        };
    }

    /**
     * What a report shows for a source of request: one name per source, whichever
     * name the row was stored under. 'unrecorded' stands for rows with no source.
     */
    public static function sourceOfRequestLabel(string $source): string
    {
        $source = self::storedSourcesOfRequest($source)[0];
        return match ($source) {
            '', 'unrecorded' => _translate('Not Recorded'),
            'vlsm' => 'LIS',
            'vlsts' => 'STS',
            'app' => _translate('Tablet'),
            'api', 'dhis2', 'fhir' => strtoupper($source),
            default => $source,
        };
    }

    /**
     * Where the samples of a table came from, such as "api".
     *
     * Reading every sample takes seconds on a large table, so that happens once a day.
     * Each hour the samples changed in the last day add any new source.
     */
    public function getSourcesOfTestRequests($table, $asNameValuePair = false)
    {
        $sources = [];
        foreach (
            [
                ...$this->storedSourcesIn($table, 'all', '', 86400),
                ...$this->storedSourcesIn($table, 'recent', ' AND last_modified_datetime >= NOW() - INTERVAL 1 DAY', 3600),
            ] as $source
        ) {
            // MySQL finds "API" and "api" alike, so they are one source here too.
            $sources[strtolower((string) $source)] ??= (string) $source;
        }
        $sources = array_values($sources);
        if (!$asNameValuePair) {
            return array_map(static fn(string $source): array => ['source_of_request' => $source], $sources);
        }
        $commonSources = [
            'vlsm' => 'LIS',
            'lis' => 'LIS',
            'vlsts' => 'STS',
            'sts' => 'STS',
            'app' => 'Tablet',
            'api' => 'API',
            'dhis2' => 'DHIS2'
        ];
        $names = [];
        foreach ($sources as $source) {
            $names[$source] = $commonSources[$source] ?? $source;
        }
        return $names;
    }

    /** @return list<string> */
    private function storedSourcesIn(string $table, string $which, string $condition, int $seconds): array
    {
        return $this->fileCache->get("sources_of_test_requests_{$table}_$which", fn(): array => array_column(
            $this->db->rawQuery("SELECT DISTINCT source_of_request FROM $table
                WHERE IFNULL(source_of_request, '') != ''$condition") ?: [],
            'source_of_request'
        ), ['sources_of_test_requests_list', $table], $seconds);
    }

    public function getSampleStatus($api = false)
    {
        return MemoUtility::remember(function () use ($api) {
            $this->db->whereEq('status', 'active');
            $this->db->orderBy('status_name', "ASC");
            $result = $this->db->get('r_sample_status');
            $response = [];
            if ($api) {
                foreach ($result as $row) {
                    $response[$row['status_id']] = $row['status_name'];
                }
            } else {
                $response = $result;
            }
            return $response;
        }, 3600);
    }
    public function getSampleControls()
    {
        return MemoUtility::remember(function () {
            $this->db->orderBy('r_sample_control_name', "DESC");
            return $this->db->get('r_sample_controls');
        }, 3600);
    }



    /**
     * The WHERE fragment for a listing's search box, or null when there is
     * nothing to search.
     *
     * Without $splitSearch the whole text must appear in one column. With it,
     * every word must appear, each in any column: "john smith" finds John Smith
     * and not every John or every Smith.
     */
    public function multipleColumnSearch(?string $searchText, ?array $allColumns, bool $splitSearch = false): ?string
    {
        $searchText = trim((string) $searchText);
        $columns = array_filter((array) $allColumns, static fn($column): bool => !empty($column));
        if ($searchText === '' || $columns === []) {
            return null;
        }

        $terms = $splitSearch ? preg_split('/\s+/', $searchText) : [$searchText];
        $groups = [];
        foreach ($terms as $term) {
            if ($term === '') {
                continue;
            }
            $escaped = $this->db->escapeLike($term);
            $likes = array_map(static fn($column): string => "$column LIKE '%$escaped%'", $columns);
            $groups[] = ' (' . implode(' OR ', $likes) . ') ';
        }

        return $groups === [] ? null : implode(' AND ', $groups);
    }


    public function generateSelectOptionsAPI($options): array
    {
        $i = 0;
        $response = [];
        foreach ($options as $key => $show) {
            $response[$i] = [];
            $response[$i]['value'] = $key;
            $response[$i]['show'] = $show;
            $i++;
        }
        return $response;
    }

    public function getTestingLabsAPI($testType = null, $user = null, $onlyActive = false, $module = false, $activeModule = null, $updatedDateTime = null): array
    {

        $query = "SELECT tl.test_type,
                        f.facility_id,
                        f.facility_name,
                        f.facility_code,
                        f.other_id,
                        f.facility_state_id,
                        f.facility_state,
                        f.facility_district_id,
                        f.facility_district,
                        f.testing_points,
                        f.status,
                        gd.geo_id,
                        gd.geo_name
                    FROM testing_labs AS tl
                    INNER JOIN facility_details as f ON tl.facility_id=f.facility_id
                    LEFT JOIN geographical_divisions as gd ON gd.geo_id=f.facility_state_id";
        $where = [];
        if (!empty($user)) {
            $facilityMap = $this->facilitiesService->getStoredFacilityMap((string) $user);
            if (!empty($facilityMap)) {
                $where[] = " f.facility_id IN ($facilityMap)";
            }
        }
        if (!$module && !empty($activeModule)) {
            $where[] = " tl.test_type IN (" . $this->db->inTextList(explode(",", (string) $activeModule)) . ")";
        }

        if (!empty($testType)) {
            $where[] = " tl.test_type like " . $this->db->quote($testType);
        }

        if ($onlyActive) {
            $where[] = " f.status like 'active'";
        }

        if ($updatedDateTime) {
            $where[] = " f.updated_datetime >= " . $this->db->quote($updatedDateTime);
        }
        $whereStr = "";
        if ($where !== []) {
            $whereStr = " WHERE " . implode(" AND ", $where);
        }
        if (!empty($activeModule)) {
            $query .= $whereStr . ' ORDER BY facility_name ASC';
        } else {
            $query .= $whereStr . ' GROUP BY facility_name ORDER BY facility_name ASC';
        }
        $result = $this->db->rawQuery($query);
        $response = [];
        foreach ($result as $key => $row) {
            $response[$key] = [];
            $response[$key]['value'] = $row['facility_id'];
            $response[$key]['show'] = $row['facility_name'] . ' (' . $row['facility_code'] . ')';
            $response[$key]['state'] = $row['facility_state'];
            $response[$key]['district'] = $row['facility_district'];
            if (!$module) {
                $response[$key]['test_type'] = $row['test_type'];
                $response[$key]['monthly_target'] = $row['monthly_target'] ?? 0;
                $response[$key]['suppressed_monthly_target'] = $row['suppressed_monthly_target'] ?? 0;
            }
        }
        return $response;
    }

    /**
     * @return array<mixed, array<'districtDetails'|'show'|'value', mixed>>
     */
    public function getProvinceDetailsApi($user = null, $onlyActive = false, $updatedDateTime = null): array
    {
        // Query to get provinces (top-level geographical divisions)
        $query = "
        SELECT DISTINCT
            p.geo_id as province_id,
            p.geo_name as province_name
        FROM
            geographical_divisions p
        LEFT JOIN
            geographical_divisions d ON d.geo_parent = p.geo_id
        LEFT JOIN
            facility_details f ON d.geo_id = f.facility_district_id
        WHERE
            p.geo_parent = 0";  // Only get top-level provinces

        $where = [];

        // Add user facility mapping filter if user is provided
        if (!empty($user)) {
            $facilityMap = $this->facilitiesService->getStoredFacilityMap((string) $user);
            if (!empty($facilityMap)) {
                $where[] = " f.facility_id IN ($facilityMap)";
            }
        }

        // Add active status filter if requested
        if ($onlyActive) {
            $where[] = " f.status = 'active'";
        }

        // Add last update datetime filter if provided
        if ($updatedDateTime) {
            $where[] = " p.updated_datetime >= " . $this->db->quote($updatedDateTime);
        }

        // Combine all WHERE conditions
        if ($where !== []) {
            $query .= " AND " . implode(" AND ", $where);
        }

        // Order by province name
        $query .= " ORDER BY p.geo_name ASC";

        // Execute the query
        $result = $this->db->rawQuery($query);

        $response = [];
        foreach ($result as $key => $row) {
            $response[$key]['value'] = $row['province_id'];
            $response[$key]['show'] = $row['province_name'];

            // Get districts in this province
            $response[$key]['districtDetails'] = $this->getSubFields(
                'geographical_divisions',
                'geo_id',
                'geo_name',
                "geo_parent = {$row['province_id']}"
            );
        }

        return $response;
    }

    /**
     * @return array<mixed, array<'facilityDetails'|'provinceDetails'|'show'|'value', mixed>>
     */
    public function getDistrictDetailsApi($user = null, $onlyActive = false, $updatedDateTime = null): array
    {
        // Districts with their province, limited to districts that have a facility
        // the user can see when a user is given.
        $query = "
        SELECT DISTINCT
            d.geo_id as district_id,
            d.geo_name as district_name,
            p.geo_id as province_id,
            p.geo_name as province_name
        FROM
            geographical_divisions d
        JOIN
            geographical_divisions p ON d.geo_parent = p.geo_id
        LEFT JOIN
            facility_details f ON d.geo_id = f.facility_district_id
        WHERE
            p.geo_parent = 0";  // Ensure p is a province

        $where = [];

        if (!empty($user)) {
            $facilityMap = $this->facilitiesService->getStoredFacilityMap((string) $user);
            if (!empty($facilityMap)) {
                $where[] = " f.facility_id IN ($facilityMap)";
            }
        }

        if ($onlyActive) {
            $where[] = " f.status = 'active'";
        }

        if ($updatedDateTime) {
            $where[] = " d.updated_datetime >= " . $this->db->quote($updatedDateTime);
        }

        if ($where !== []) {
            $query .= " AND " . implode(" AND ", $where);
        }

        $query .= " ORDER BY d.geo_name ASC";

        $districts = $this->db->rawQuery($query);
        if ($districts === []) {
            return [];
        }

        // Every facility of every listed district in one query, grouped here.
        // This used to be one query per district: 440 round trips on a national
        // instance, and most of the time the app waited for init.php.
        $districtIds = $this->db->inIntList(array_column($districts, 'district_id'));
        $facilityRows = $this->db->rawQuery(
            "SELECT facility_id, facility_name, facility_district_id
             FROM facility_details
             WHERE facility_district_id IN ($districtIds)
             ORDER BY facility_name ASC"
        );
        $facilitiesByDistrict = [];
        foreach ($facilityRows as $facility) {
            $facilitiesByDistrict[$facility['facility_district_id']][] = [
                'value' => $facility['facility_id'],
                'show' => $facility['facility_name'],
            ];
        }

        $response = [];
        foreach ($districts as $key => $row) {
            $response[$key]['value'] = $row['district_id'];
            $response[$key]['show'] = $row['district_name'];
            $response[$key]['facilityDetails'] = $facilitiesByDistrict[$row['district_id']] ?? [];
            $response[$key]['provinceDetails'] = [
                [
                    'value' => $row['province_id'],
                    'show' => $row['province_name']
                ]
            ];
        }

        return $response;
    }

    public function getAppHealthFacilitiesAPI($testType = null, $user = null, $onlyActive = false, $facilityType = 0, $module = false, $activeModule = null, $updatedDateTime = null): array
    {

        $query = "SELECT hf.test_type,
                        f.facility_id,
                        f.facility_name,
                        f.facility_code, f.other_id,
                        f.facility_state_id,
                        f.facility_state,
                        f.facility_district_id,
                        f.facility_district,
                        f.testing_points,
                        f.status,
                        gd.geo_id as province_id,
                        gd.geo_name as province_name
                    FROM health_facilities AS hf
                    INNER JOIN facility_details as f ON hf.facility_id=f.facility_id
                    INNER JOIN geographical_divisions as gd ON gd.geo_id=f.facility_state_id";
        $where = [];
        if (!empty($user)) {
            $facilityMap = $this->facilitiesService->getStoredFacilityMap((string) $user);
            if (!empty($facilityMap)) {
                $where[] = " f.facility_id IN ($facilityMap)";
            }
        }

        if (!$module && $facilityType == 1 && !empty($activeModule)) {
            $where[] = " hf.test_type IN (" . $this->db->inTextList(explode(",", (string) $activeModule)) . ")";
        }

        if (!empty($testType)) {
            $where[] = " hf.test_type like " . $this->db->quote($testType);
        }

        if ($onlyActive) {
            $where[] = " f.status like 'active'";
        }

        if ($facilityType > 0) {
            $where[] = " f.facility_type = '" . (int) $facilityType . "'";
        }
        if ($updatedDateTime) {
            $where[] = " f.updated_datetime >= " . $this->db->quote($updatedDateTime);
        }
        $whereStr = "";
        if ($where !== []) {
            $whereStr = " WHERE " . implode(" AND ", $where);
        }
        $query .= "$whereStr GROUP BY facility_name ORDER BY facility_name ASC ";
        $result = $this->db->rawQuery($query);
        $response = [];
        foreach ($result as $key => $row) {
            // $condition1 = " province_name like '" . $row['province_name'] . "%'";
            // $condition2 = " (facility_state like '" . $row['province_name'] . "%' OR facility_district_id like )";
            if ($module) {
                $response[$key]['value'] = $row['facility_id'];
                $response[$key]['show'] = $row['facility_name'] . ' (' . $row['facility_code'] . ')';
            } else {
                $response[$key]['facility_id'] = $row['facility_id'];
                $response[$key]['facility_name'] = $row['facility_name'];
                $response[$key]['facility_code'] = $row['facility_code'];
                $response[$key]['other_id'] = $row['other_id'];
                $response[$key]['facility_state_id'] = $row['facility_state_id'];
                $response[$key]['facility_state'] = $row['facility_state'];
                $response[$key]['facility_district_id'] = $row['facility_district_id'];
                $response[$key]['facility_district'] = $row['facility_district'];
                $response[$key]['testing_points'] = $row['testing_points'];
                $response[$key]['status'] = $row['status'];
            }
            if (!$module && $facilityType == 1) {
                $response[$key]['test_type'] = $row['test_type'];
            }
        }
        return $response;
    }

    /**
     * @return array<mixed, array<'show'|'value', mixed>>
     */
    public function getSubFields($tableName, $primary, $name, $condition = null): array
    {

        if (!empty($condition)) {
            $this->db->whereRaw($condition);
        }
        $this->db->orderBy($name, "ASC");
        $result = $this->db->get($tableName);

        $response = [];
        foreach ($result as $key => $row) {
            $response[$key]['value'] = $row[$primary];
            $response[$key]['show'] = $row[$name];
        }
        return $response;
    }

    /**
     * Function to check if STS URL is working by hitting the version API
     */
    public static function validateStsUrl($url, $labId = null): bool
    {
        // Get VERSION constant or default
        $version = defined('VERSION') ? VERSION : '1.0';

        // Append the build (commit SHA from VERSION.txt / .git) so STS knows
        // exactly which build a lab is on, not just the semver. Format: "5.5.14+abc1234".
        try {
            /** @var CommonService $general */
            $general = ContainerRegistry::get(CommonService::class);
            $build = $general->getCommitShaShort();
            if (!empty($build)) {
                $version .= '+' . $build;
            }
        } catch (Throwable $e) {
            // Non-fatal: fall back to the bare semver if the build can't be resolved.
        }

        // Use current lab ID if available
        $testLabId = $labId ?: 'unset';

        $apiUrl = rtrim((string) $url, '/') . "/api/version.php?labId=" . urlencode((string) $testLabId) . "&version=" . urlencode($version);

        try {
            $client = new Client([
                'timeout' => 5,
                'connect_timeout' => 3,
                'allow_redirects' => true,
                'verify' => false, // match previous cURL behaviour
                'http_errors' => false,
            ]);

            $response = $client->get($apiUrl);
            $httpCode = $response->getStatusCode();
            $body = $response->getBody()->getContents();

            if ($httpCode !== 200) {
                LoggerUtility::logError('Error while Validating STS URL : unexpected status code', [
                    'url' => $apiUrl,
                    'labId' => $testLabId,
                    'version' => $version,
                    'http_code' => $httpCode,
                    'response_snippet' => substr((string) $body, 0, 500),
                ]);
                return false;
            }

            return true;
        } catch (GuzzleException $e) {
            LoggerUtility::logError('Error while Validating STS URL : HTTP failure: ' . $e->getMessage(), [
                'url' => $apiUrl ?? $url,
                'labId' => $testLabId ?? $labId,
                'version' => $version,
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        } catch (Throwable $e) {
            LoggerUtility::logError('Error while Validating STS URL : Exception: ' . $e->getMessage(), [
                'url' => $apiUrl ?? $url,
                'labId' => $testLabId ?? $labId,
                'version' => $version,
                'trace' => $e->getTraceAsString(),
            ]);
            return false;
        }
    }

    /**
     * The STS page that shows a result, for the QR code on its report: see
     * _view-result-by-qr.php. Null with no STS address, or for a sample with no
     * unique ID, and the report then prints without a code.
     *
     * @param string $test the test's folder under app/, such as "vl"
     */
    public function getResultViewLink(string $test, ?string $uniqueId): ?string
    {
        $url = $this->getRemoteURL();
        if (empty($url) || empty($uniqueId)) {
            return null;
        }
        return "$url/$test/results/view.php?q=" . urlencode(self::encryptViewQRCode($uniqueId));
    }

    public static function encryptViewQRCode(string $uniqueId): string
    {
        $ciphering = "AES-128-CTR";
        $options = 0;
        $simple_string = $uniqueId . "&&&qr";
        $encryption_iv = random_bytes(openssl_cipher_iv_length($ciphering));
        $encryption_key = SYSTEM_CONFIG['tryCrypt'];
        return openssl_encrypt(
            $simple_string,
            $ciphering,
            $encryption_key,
            $options,
            $encryption_iv
        ) . '#' . bin2hex($encryption_iv);
    }

    /**
     * The sample unique_id a result QR code points to, or null.
     *
     * Printed reports carry two token formats: encryptViewQRCode()'s
     * "<ciphertext>#<hex iv>" of "<unique_id>&&&qr", and -- on the Rwanda COVID-19,
     * EID and hepatitis reports -- encrypt() of the bare unique_id under the
     * instance key. Several reports wrote the token into the link without
     * urlencode(), so a + arrives as a space; it is put back first. (Their # is
     * lost for good: the browser keeps everything after it to itself.)
     *
     * $instanceKey is the base64 global_config 'key' the Rwanda reports used.
     */
    public static function uniqueIdFromViewQRCode(?string $token, ?string $instanceKey): ?string
    {
        // Put the + back before trimming: a token can start with one.
        $token = trim(str_replace(' ', '+', (string) $token));
        if ($token === '') {
            return null;
        }

        if (!str_contains($token, '#')) {
            $key = base64_decode((string) $instanceKey);
            $uniqueId = $key === '' ? '' : self::decrypt($token, $key);
            if ($uniqueId !== '') {
                return $uniqueId;
            }
        }

        // AES-CTR turns any input into some plaintext, so a token only counts when
        // it decrypts to the "&&&qr" marker every one of these tokens was made with.
        $plain = @self::decryptViewQRCode($token);
        [$uniqueId, $marker] = array_pad(explode('&&&', urldecode((string) $plain), 2), 2, null);

        return $plain !== false && $marker === 'qr' && $uniqueId !== '' ? $uniqueId : null;
    }

    public static function decryptViewQRCode($viewId): string|false
    {
        $ciphering = "AES-128-CTR";
        $options = 0;
        if (str_contains((string) $viewId, '#')) {
            [$encryptedData, $ivHex] = explode('#', (string) $viewId, 2);
            // Convert the hex string back to binary for the IV
            $decryption_iv = hex2bin($ivHex);
        } else {
            // Use the fixed IV from config
            $encryptedData = $viewId;
            $decryption_iv = SYSTEM_CONFIG['tryCrypt'];
        }

        $decryption_key = SYSTEM_CONFIG['tryCrypt'];
        return openssl_decrypt(
            $encryptedData,
            $ciphering,
            $decryption_key,
            $options,
            $decryption_iv
        );
    }

    public function getTableFieldsAsArray(string $tableName, array $unwantedColumns = []): array
    {
        return MemoUtility::remember(function () use ($tableName, $unwantedColumns): array {
            $tableFieldsAsArray = [];
            if ($tableName !== '' && $tableName !== '0' && $tableName !== '') {
                try {
                    $tableFieldsAsArray = $this->db->getTableFieldsAsArray($tableName, $unwantedColumns);
                } catch (Throwable $e) {
                    $tableFieldsAsArray = [];
                    LoggerUtility::logError($e->getMessage(), [
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                        'last_db_error' => $this->db->getLastError(),
                        'last_db_query' => $this->db->getLastQuery(),
                        'trace' => $e->getTraceAsString(),
                    ]);
                }
            }

            return $tableFieldsAsArray;
        });
    }

    public function updateCurrentDateTime($tables)
    {
        $status = false;

        if (!isset($tables) || empty($tables)) {
            return false;
        }
        if (is_array($tables)) {
            foreach ($tables as $table) {
                $status = $this->db->update($table, ["updated_datetime" => DateUtility::getCurrentDateTime()]);
            }
        } else {
            $status = $this->db->update($tables, ["updated_datetime" => DateUtility::getCurrentDateTime()]);
        }
        return $status;
    }

    public function getMaxSampleBatchId($table): int
    {
        $maxSampleBatchIdQuery = "SELECT MAX(CONVERT(sample_batch_id, UNSIGNED)) AS max_sample_batch_id FROM $table";
        $result = $this->db->rawQuery($maxSampleBatchIdQuery);
        return isset($result[0]['max_sample_batch_id']) ? (int) $result[0]['max_sample_batch_id'] : 0;
    }
    public function getMaxBatchId($table): int
    {
        $maxBatchIdQuery = "SELECT MAX(CONVERT(batch_id, UNSIGNED)) AS max_batch_id FROM $table";
        $result = $this->db->rawQuery($maxBatchIdQuery);
        return isset($result[0]['max_batch_id']) ? (int) $result[0]['max_batch_id'] : 0;
    }

    public function updateNullColumnsWithDefaults($tableName, $columnsDefaults): void
    {
        // Construct the SET clause of the update query
        $setClauses = [];
        foreach ($columnsDefaults as $column => $defaultValue) {
            $setClauses[] = "$column = CASE WHEN $column IS NULL THEN " . $this->db->quote($defaultValue) . " ELSE $column END";
        }
        $setClause = implode(", ", $setClauses);

        // Construct the full update query
        $updateQuery = "UPDATE $tableName SET $setClause;";

        // Execute the update query
        $this->db->rawQuery($updateQuery);
    }

    /**
     * Whether the uploaded .xlsx has the same column headings as the template,
     * ignoring case and spaces.
     *
     * @throws \InvalidArgumentException when the upload is not an .xlsx file
     */
    public static function validateUploadedFile(string $uploadedFilePath, string $formatFilePath): bool
    {
        $normalize = static fn(array $headings): array => array_map(
            static fn(?string $heading): string => strtolower(preg_replace('/\s+/', '', (string) $heading)),
            $headings
        );

        return $normalize(SpreadsheetUtility::readHeadingRow($uploadedFilePath))
            === $normalize(SpreadsheetUtility::readHeadingRow($formatFilePath));
    }

    public static function validateM2MToken(ServerRequestInterface $request, string $path): bool
    {
        // Temporary: always true while we decide final model
        return true;
    }
}
