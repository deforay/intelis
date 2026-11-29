<?php

namespace App\Services;

use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;
use App\Utilities\FileCacheUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleCountUtility;

final class InstrumentsService
{
    /** Folder under app/instruments that holds each test type's import scripts. */
    public const IMPORT_FOLDERS = [
        'vl' => 'vl',
        'eid' => 'eid',
        'covid19' => 'covid-19',
        'hepatitis' => 'hepatitis',
        'tb' => 'tb',
        'cd4' => 'cd4',
    ];

    protected string $table = 'instruments';

    public function __construct(protected DatabaseService $db)
    {
    }

    public function getInstruments($testType = null, $dropDown = false, $withFacility = false)
    {
        $this->db->whereEq('ins.status', 'active');
        if (!empty($testType)) {
            $this->db->whereRaw("JSON_SEARCH(ins.supported_tests, 'all', ?) IS NOT NULL", [(string) $testType]);
        }

        if ($withFacility) {
            $this->db->leftJoin("facility_details l", "l.facility_id = ins.lab_id");
        }

        $this->db->orderBy('ins.machine_name', 'ASC');
        $result = $this->db->get($this->table . ' ins');
        if ($dropDown) {
            $response = [];
            foreach ($result as $row) {
                $response[$row['instrument_id']] = $withFacility ? $row['machine_name'] . ' - ' . $row['facility_name'] : $row['machine_name'];
            }
            return $response;
        } else {
            return $result;
        }
    }
    public function getInstrumentByName($instrumentName)
    {
        $this->db->whereEq('machine_name', (string) $instrumentName);
        return $this->db->getOne($this->table);
    }

    public function getSingleInstrument(string $instrumentId, string|array $columns = '*')
    {
        if ($instrumentId === '' || $instrumentId === '0' || $instrumentId === '') {
            return null;
        }

        $this->db->whereEq('instrument_id', $instrumentId);
        return $this->db->getOne($this->table, $columns ?? '*');
    }

    /**
     * The instruments each lab has actually run this test on, over the samples
     * registered in the period, most used first.
     *
     * Read off the lab's finished work, not the instruments table: a central
     * system does not hold every lab's configured machines, but it does hold
     * their results. Rows written since instruments became a managed list carry
     * an instrument_id and take the configured name; older rows carry only the
     * typed-in platform, which stands in where there is no configured name, so
     * one machine is not listed twice under two spellings.
     *
     * One query for every lab asked about, not one per lab.
     *
     * @param list<int> $labIds
     * @return array<int, string> lab id => instrument names, comma separated
     */
    public function labInstrumentNames(string $testKey, array $labIds, string $startDate = '', string $endDate = ''): array
    {
        $labIds = array_values(array_filter(array_map('intval', $labIds), static fn(int $id): bool => $id > 0));
        if ($labIds === []) {
            return [];
        }

        $table = TestsService::getTestTableName($testKey);
        $result = 't.' . TestsService::getResultColumn($testKey);
        $platform = 't.' . TestsService::getTestPlatformColumn($testKey);
        $name = "COALESCE(NULLIF(TRIM(i.machine_name), ''), TRIM(COALESCE($platform, '')))";

        $where = [
            "t.lab_id IN (" . $this->db->inIntList($labIds) . ")",
            "TRIM(COALESCE($result, '')) <> ''",
            "$name <> ''",
        ];
        if ($startDate !== '' && $endDate !== '') {
            $where[] = SampleCountUtility::registeredBetween('t', $startDate, $endDate);
        }
        if ($discriminator = SampleFlowService::testTypeDiscriminator($testKey, 't')) {
            $where[] = $discriminator;
        }

        $rows = $this->db->rawQuery(
            "SELECT t.lab_id AS lab_id, $name AS instrument, COUNT(*) AS tests
               FROM $table AS t
               LEFT JOIN instruments AS i ON i.instrument_id = t.instrument_id
              WHERE " . implode(' AND ', $where) . "
              GROUP BY t.lab_id, instrument
              ORDER BY t.lab_id, tests DESC, instrument ASC"
        ) ?: [];

        $out = [];
        foreach ($rows as $row) {
            $labId = (int) $row['lab_id'];
            $out[$labId] = isset($out[$labId])
                ? $out[$labId] . ', ' . (string) $row['instrument']
                : (string) $row['instrument'];
        }
        return $out;
    }

    /**
     * Active instruments that can import results for this test type: they support
     * the test and have a non-empty import script for it. Any other one would fail
     * with "Import Script not found". A cloud-LIS operator gets only their own
     * lab's instruments, as on the Instruments page.
     *
     * @return list<array<string, mixed>>
     */
    public function getForResultImport(string $testType): array
    {
        if (!isset(self::IMPORT_FOLDERS[$testType])) {
            return [];
        }
        $scriptDir = APPLICATION_PATH . DIRECTORY_SEPARATOR . 'instruments' . DIRECTORY_SEPARATOR
            . self::IMPORT_FOLDERS[$testType] . DIRECTORY_SEPARATOR;

        $general = ContainerRegistry::get(CommonService::class);
        if ($general->isCloudLisNonAdmin()) {
            $labId = (int) ($_SESSION['labId'] ?? 0);
            if ($labId <= 0) {
                return [];
            }
            $this->db->whereEq('lab_id', $labId);
        }
        $this->db->whereEq('status', 'active');
        $this->db->orderBy('machine_name', 'ASC');
        $instruments = $this->db->get($this->table) ?: [];

        $list = [];
        foreach ($instruments as $instrument) {
            // Instruments saved before supported tests existed have none set: they
            // imported every test, so they still show for every test.
            $supportedTests = json_decode((string) ($instrument['supported_tests'] ?? ''), true);
            if (is_array($supportedTests) && $supportedTests !== [] && !in_array($testType, $supportedTests, true)) {
                continue;
            }
            $scriptName = basename((string) ($instrument['import_machine_file_name'] ?? ''));
            $script = $scriptDir . $scriptName;
            if ($scriptName === '' || !is_file($script) || trim((string) file_get_contents($script)) === '') {
                continue;
            }
            $list[] = $instrument;
        }
        return $list;
    }

    /**
     * The posted import script name when it is a bare file name of a script in one of
     * the IMPORT_FOLDERS; null otherwise, so a path never gets saved as file_name.
     */
    public static function knownImportScript(mixed $posted): ?string
    {
        if (!is_string($posted) || $posted === '' || basename($posted) !== $posted) {
            return null;
        }
        foreach (self::IMPORT_FOLDERS as $folder) {
            if (is_file(APPLICATION_PATH . DIRECTORY_SEPARATOR . 'instruments' . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $posted)) {
                return $posted;
            }
        }
        return null;
    }

    /**
     * Full path for a new result-import upload, always inside UPLOAD_PATH/imported-results.
     * The name is built from the import script's name, never trusted as a path.
     */
    public static function importedResultPath(string $scriptName, string $extension): string
    {
        $base = preg_replace('/[^A-Za-z0-9_-]/', '', pathinfo(basename($scriptName), PATHINFO_FILENAME));
        if ($base === '' || $base === null) {
            $base = 'import';
        }
        $extension = (string) preg_replace('/[^A-Za-z0-9]/', '', $extension);

        $folder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'imported-results';
        if (!is_dir($folder)) {
            MiscUtility::makeDirectory($folder);
        }
        $realFolder = realpath($folder);

        $path = $realFolder . DIRECTORY_SEPARATOR . $base . '-' . MiscUtility::generateRandomString(12) . '.' . $extension;
        if ($realFolder === false || dirname($path) !== $realFolder) {
            throw new SystemException('Could not build the path for the imported result file');
        }
        return $path;
    }
}
