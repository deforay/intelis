<?php

// tasks/remote/results-sender.php
$cliMode = php_sapi_name() === 'cli';

if ($cliMode) {
    require_once __DIR__ . "/../../../bootstrap.php";
}

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

if (!defined('RESULTS_SENDER_DEFAULT_CHUNK_SIZE')) {
    define('RESULTS_SENDER_DEFAULT_CHUNK_SIZE', 1000);
}

// Bound decompressed JSON as well as record count. A single sample stays intact.
if (!defined('RESULTS_SENDER_MAX_PAYLOAD_BYTES')) {
    define('RESULTS_SENDER_MAX_PAYLOAD_BYTES', 2 * 1024 * 1024);
}

// Exit code when --wait-for-lock gives up: the run did not happen and can be retried.
if (!defined('RESULTS_SENDER_EXIT_LOCKED')) {
    define('RESULTS_SENDER_EXIT_LOCKED', 75);
}

// Services & utilities
use App\Services\ApiService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\ResultSyncAcknowledgement;
use App\Services\CommonService;
use App\Services\TestsService;
use App\Utilities\LoggerUtility;
use App\Utilities\SampleStatusUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\LabResultsSenderService;

// Symfony Console
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

$io = new SymfonyStyle(new ArgvInput(), new ConsoleOutput(MiscUtility::verbosityFromArgv($_SERVER['argv'] ?? [])));


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

$labId = $general->getSystemConfig('sc_testing_lab_id');
$isLIS = $general->isLISInstance();

if (false == $isLIS) {
    LoggerUtility::logError("This instance is not configured as LIS. Exiting.");
    if ($cliMode) {
        $io->error(_translate('This instance is not configured as LIS. Exiting.'));
    }
    exit(0);
}


if (null == $labId || '' == $labId) {
    LoggerUtility::logError("Please check if Testing Lab ID is set");
    if ($cliMode) {
        $io->error(_translate('Testing Lab ID is not set in System Config. Exiting.'));
    }
    exit(0);
}

/**
 * Display help/usage information
 */
function showHelp(SymfonyStyle $io): void
{
    $io->title('InteLIS / VLSM — Remote Results Sender');

    $io->section('Description');
    $io->text([
        'Sends test results from the local database to the remote STS server.',
        'Supports modules: VL, EID, COVID-19, Hepatitis, TB, CD4, and Generic Tests.',
    ]);

    $io->section('Usage');
    $io->text('php results-sender.php [MODULE] [<date>|<days>] [silent]');
    $io->text('php results-sender.php [--help|-h|help]');

    $io->section('Positionals / Flags');
    $io->definitionList(
        ['MODULE' => 'Optional. One of: vl, eid, covid19, hepatitis, tb, cd4, generic-tests'],
        ['-t, --test' => 'Optional. Same as MODULE positional; accepts a value (e.g. -t vl)'],
        ['<date>' => 'Optional. Send results modified since date (YYYY-MM-DD), e.g. 2025-01-01'],
        ['<days>' => 'Optional. Send results modified in the last N days, e.g. 7'],
        ['silent' => 'Optional. Suppresses certain notifications / timestamp bumps where applicable'],
        ['--status=NAMES' => 'Optional. Send only these statuses, comma-separated: '
            . implode(', ', array_keys(SampleStatusUtility::SENDABLE_STATUS_NAMES))],
        ['-c, --chunk-size' => 'Optional. Number of records per request (default ' . RESULTS_SENDER_DEFAULT_CHUNK_SIZE . ')'],
        ['--max-payload-bytes' => 'Optional. Maximum JSON bytes before gzip (default '
            . RESULTS_SENDER_MAX_PAYLOAD_BYTES . '). A single sample stays intact'],
        ['--dry-run, dry-run' => 'Optional. Select and chunk rows, report what would be sent, but send nothing and update nothing'],
        ['--wait-for-lock[=seconds]' => 'Optional. If another sync is running, wait for it (default 900 seconds) instead of exiting.'
            . ' Exits ' . RESULTS_SENDER_EXIT_LOCKED . ' if it is still running after that'],
        ['-v' => 'Optional. Also show timings and sizes for each batch'],
        ['-h, --help, help' => 'Show this help and exit']
    );

    $io->section('Examples');
    $io->listing([
        'php results-sender.php',
        'php results-sender.php vl',
        'php results-sender.php -t vl',
        'php results-sender.php 7',
        'php results-sender.php 2025-01-01',
        'php results-sender.php covid19 3',
        'php results-sender.php eid silent',
        'php results-sender.php hepatitis 2025-01-01 silent',
        'php results-sender.php vl -c 500',
        'php results-sender.php vl 400 --status=rejected',
        'php results-sender.php 30 --status=accepted,rejected',
        'php results-sender.php vl 2025-01-01 --dry-run',
    ]);

    $io->section('Notes');
    $io->note([
        'Requires internet connectivity to the STS server.',
        'Lab ID must be configured in System Config.',
        'Only results with result_status != RECEIVED_AT_CLINIC are sent.',
        'Results must have a valid sample_code.',
        'By default, only unsynced results (data_sync = 0) are sent.',
        'When a date/days is specified, data_sync is ignored.',
        'With --dry-run, rows are selected and chunked but nothing is posted, no sync flags change, and nothing is tracked.',
        'All operations are logged and tracked for audit.',
    ]);

    $io->section('Result Status After Successful Sync');
    $io->text([
        '• data_sync is set to 1',
        '• result_sent_to_source is set to "sent"',
        '• last_remote_results_sync is updated',
    ]);

    exit(0);
}

// Check for help flag early
if ($cliMode) {
    $args = array_slice($_SERVER['argv'], 1);
    if (in_array('-h', $args) || in_array('--help', $args) || in_array('help', $args)) {
        showHelp($io);
    }
    $io->title(_translate('Sending results to the STS'));
}
$remoteURL = $general->getRemoteURL();

if (empty($remoteURL)) {
    LoggerUtility::logError("Please check if STS URL is set");
    if ($cliMode) {
        $io->error(_translate('STS URL is not set in System Config. Exiting.'));
    }
    exit(0);
}


$version = VERSION;
$systemConfig = SYSTEM_CONFIG; // putting this into a variable to make this editable
$stsBearerToken = $general->getSTSToken();
$apiService->setBearerToken($stsBearerToken);

$isSilent = false;
$isDryRun = false;
$waitForLockSeconds = null;
$syncSinceDate = null;
$forceSyncModule = null;
$sampleCode = null;
$statuses = null;
$chunkSize = RESULTS_SENDER_DEFAULT_CHUNK_SIZE;
$maxPayloadBytes = RESULTS_SENDER_MAX_PAYLOAD_BYTES;

if ($cliMode) {
    $validModules = TestsService::getActiveTests();
    if ($validModules === []) {
        $validModules = array_keys(TestsService::getTestTypes());
    }
    $awaitingTestType = false;
    $awaitingChunkSize = false;
    $awaitingPayloadBytes = false;
    $awaitingStatuses = false;

    foreach ($argv as $index => $arg) {
        if ($index === 0) {
            continue;
        }

        $arg = trim($arg);

        if ($awaitingPayloadBytes || str_starts_with($arg, '--max-payload-bytes=')) {
            $value = $awaitingPayloadBytes ? $arg : substr($arg, strlen('--max-payload-bytes='));
            $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validated === false) {
                $io->error(sprintf(_translate('Payload byte limit must be a positive integer. Received: %s'), $value));
                exit(1);
            }
            $maxPayloadBytes = $validated;
            $awaitingPayloadBytes = false;
            continue;
        }

        if ($awaitingStatuses || str_starts_with($arg, '--status=')) {
            $value = $awaitingStatuses ? $arg : substr($arg, strlen('--status='));
            try {
                $statuses = SampleStatusUtility::parseSendableStatuses($value);
            } catch (InvalidArgumentException $e) {
                $io->error($e->getMessage());
                exit(1);
            }
            $awaitingStatuses = false;
            continue;
        }

        if ($awaitingTestType) {
            $moduleCandidate = strtolower($arg);
            if (!in_array($moduleCandidate, $validModules, true)) {
                $io->error(sprintf(_translate('Invalid test type specified for %s: %s'), '-t/--test', $arg));
                exit(1);
            }
            $forceSyncModule = $moduleCandidate;
            $awaitingTestType = false;
            continue;
        }

        if ($awaitingChunkSize) {
            if (!ctype_digit($arg) || (int) $arg < 1) {
                $io->error(sprintf(_translate('Chunk size must be a positive integer. Received: %s'), $arg));
                exit(1);
            }
            $chunkSize = max(1, (int) $arg);
            $awaitingChunkSize = false;
            continue;
        }

        // Verbosity flags were read when $io was built.
        if (isset(MiscUtility::VERBOSITY_FLAGS[$arg])) {
            continue;
        }

        if ($arg === 'silent') {
            $isSilent = true;
        } elseif ($arg === '--dry-run' || $arg === 'dry-run') {
            $isDryRun = true;
        } elseif ($arg === '--wait-for-lock') {
            $waitForLockSeconds = 900;
        } elseif (str_starts_with($arg, '--wait-for-lock=')) {
            $value = substr($arg, strlen('--wait-for-lock='));
            $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validated === false) {
                $io->error(sprintf(_translate('Lock wait must be a positive number of seconds. Received: %s'), $value));
                exit(1);
            }
            $waitForLockSeconds = $validated;
        } elseif ($arg === '--status') {
            $awaitingStatuses = true;
        } elseif ($arg === '--max-payload-bytes') {
            $awaitingPayloadBytes = true;
        } elseif ($arg === '-t' || $arg === '--test') {
            $awaitingTestType = true;
        } elseif ($arg === '-c' || $arg === '--chunk-size') {
            $awaitingChunkSize = true;
        } elseif (str_starts_with($arg, '--test=')) {
            $moduleCandidate = strtolower(substr($arg, strlen('--test=')));
            if (!in_array($moduleCandidate, $validModules, true)) {
                $io->error(sprintf(_translate('Invalid test type specified for %s: %s'), '--test', $moduleCandidate));
                exit(1);
            }
            $forceSyncModule = $moduleCandidate;
        } elseif (str_starts_with($arg, '--chunk-size=')) {
            $value = substr($arg, strlen('--chunk-size='));
            if (!ctype_digit($value) || (int) $value < 1) {
                $io->error(sprintf(_translate('Chunk size must be a positive integer. Received: %s'), $value));
                exit(1);
            }
            $chunkSize = max(1, (int) $value);
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $arg) && DateUtility::isDateFormatValid($arg, 'Y-m-d')) {
            $syncSinceDate ??= DateUtility::getDateTime($arg, 'Y-m-d');
        } elseif (is_numeric($arg)) {
            $syncSinceDate ??= DateUtility::daysAgo((int) $arg);
        } elseif (in_array(strtolower($arg), $validModules, true)) {
            $forceSyncModule = strtolower($arg);
        } else {
            $io->error(sprintf(_translate('Invalid argument: %s'), $arg));
            exit(1);
        }
    }

    if ($awaitingPayloadBytes) {
        $io->error(sprintf(_translate('Missing value after %s'), '--max-payload-bytes'));
        exit(1);
    }

    if ($awaitingStatuses) {
        $io->error(sprintf(_translate('Missing value after %s'), '--status'));
        exit(1);
    }

    if ($awaitingTestType) {
        $io->error(sprintf(_translate('Missing test type value after %s'), '-t/--test'));
        exit(1);
    }

    if ($awaitingChunkSize) {
        $io->error(sprintf(_translate('Missing chunk size value after %s'), '-c/--chunk-size'));
        exit(1);
    }

    if ($syncSinceDate !== null) {
        $syncSinceDate = DateUtility::getDateTime($syncSinceDate, 'Y-m-d H:i:s');
        $io->text(sprintf(_translate('Results changed since: %s'), $syncSinceDate));
    }

    if ($forceSyncModule !== null) {
        $io->text(sprintf(_translate('Test type: %s'), $forceSyncModule));
    }

    if ($statuses !== null) {
        $io->text(_translate('Statuses:') . ' '
            . implode(', ', array_keys(array_intersect(SampleStatusUtility::SENDABLE_STATUS_NAMES, $statuses))));
    }

    $io->text(sprintf(_translate('Up to %d samples per batch'), $chunkSize));
    if ($io->isVerbose()) {
        $io->comment(sprintf(
            _translate('Maximum JSON bytes before gzip: %d (except oversized single samples)'),
            $maxPayloadBytes
        ));
    }

    if ($isDryRun) {
        $io->warning(_translate('Dry run: nothing goes to the STS and no sample is marked as sent.'));
    }
}

// One sender at a time: cron, the "sync this sample" button and remote commands
// can all start it. flock() belongs to this process, not a database connection,
// so a reconnect cannot silently release it; the OS releases it when we exit.
// Cron and the button skip a busy run (the next cron run covers them). A remote
// resend passes --wait-for-lock: its command status is final, so it must either
// run or exit non-zero, never report "completed" for work it skipped.
$senderLockPath = VAR_PATH . DIRECTORY_SEPARATOR . 'results-sender.lock';
// Whoever did not create the file (root's cron or the web user) opens it
// read-only; flock() works on a read-only handle, so no chmod is needed.
$senderLock = @fopen($senderLockPath, 'c') ?: @fopen($senderLockPath, 'r');
$lockAcquired = $senderLock !== false && flock($senderLock, LOCK_EX | LOCK_NB);
if ($senderLock !== false && !$lockAcquired && $waitForLockSeconds !== null) {
    if ($cliMode) {
        $io->text(sprintf(
            _translate('Another results sending run is in progress. Waiting up to %ds...'),
            $waitForLockSeconds
        ));
    }
    $deadline = time() + $waitForLockSeconds;
    while (!$lockAcquired && time() < $deadline) {
        sleep(2);
        $lockAcquired = flock($senderLock, LOCK_EX | LOCK_NB);
    }
}
if ($senderLock === false) {
    // Never block syncing over an unwritable lock file; just run unguarded.
    LoggerUtility::logWarning("Results sender could not open its lock file: $senderLockPath");
} elseif (!$lockAcquired) {
    $waited = $waitForLockSeconds !== null;
    LoggerUtility::logInfo('Results sender is already running. ' . ($waited ? 'Gave up waiting.' : 'Exiting.'));
    if ($cliMode) {
        $io->warning($waited
            ? _translate('Another results sending run is still in progress. Nothing was sent. Try again later.')
            : _translate('Another results sending run is already in progress. Exiting.'));
    }
    exit($waited ? RESULTS_SENDER_EXIT_LOCKED : 0);
}

// A previous run that stopped between sending and its acknowledgment left rows in
// flight (data_sync = 2). The STS may not have them, so they go back to pending.
// Only while holding the lock: with it, no other run can have rows out.
if ($lockAcquired && !$isDryRun) {
    foreach (ResultSyncAcknowledgement::TABLES as $syncTable => $syncPrimaryKey) {
        try {
            $released = ResultSyncAcknowledgement::releaseInFlight($db, $syncTable);
            if ($released > 0) {
                LoggerUtility::logInfo("Results sender released $released row(s) a previous run left in flight in $syncTable");
            }
        } catch (Throwable $e) {
            LoggerUtility::logError("Results sender could not release in-flight rows in $syncTable: " . $e->getMessage());
        }
    }
}

// Keep the operator's requested size as a ceiling throughout adaptive batching.
$maxChunkSize = max(1, $chunkSize);

// Web fallback: the request pages' "sync this sample" button passes both values.
// Without the module, the sample filter never applies and every module syncs.
if (!$cliMode) {
    $forceSyncModule ??= is_string($_GET['forceSyncModule'] ?? null) ? $_GET['forceSyncModule'] : null;
    $sampleCode ??= is_string($_GET['sampleCode'] ?? null) ? trim($_GET['sampleCode']) : null;
}
$forceSyncModule = $forceSyncModule ? strtolower(trim($forceSyncModule)) : null;
if ($forceSyncModule !== null && !in_array($forceSyncModule, TestsService::getActiveTests() ?: array_keys(TestsService::getTestTypes()), true)) {
    LoggerUtility::logError("Results sync requested for an inactive or unknown module: $forceSyncModule");
    exit(0);
}
// If module is forced, override modules config
if ($forceSyncModule !== null && $forceSyncModule !== '' && $forceSyncModule !== '0') {
    unset($systemConfig['modules']);
    $systemConfig['modules'][$forceSyncModule] = true;
}

// Sending results to /v2/results.php for all test types
$url = "$remoteURL/remote/v2/results.php";

try {
    // Check network
    $io?->text(_translate('Checking the connection to the STS...'));
    if (false == CommonService::validateStsUrl($remoteURL, $labId)) {
        LoggerUtility::logError("No network connectivity while trying remote sync.");
        $io?->error(sprintf(
            _translate('Cannot reach the STS at %s. Check the internet connection. The next run tries again.'),
            $remoteURL
        ));
        return false;
    }

    $transactionId = MiscUtility::generateULID();

    /** @var LabResultsSenderService $resultsSender */
    $resultsSender = ContainerRegistry::get(LabResultsSenderService::class);
    foreach (array_keys(LabResultsSenderService::MODULES) as $testType) {
        if (!isset($systemConfig['modules'][$testType]) || $systemConfig['modules'][$testType] !== true) {
            continue;
        }
        // One module failing, a missing table on an older schema say, leaves the
        // others to send. Its rows stay pending for the next run.
        try {
            $resultsSender->sendModule($testType, [
                'labId' => $labId,
                'url' => $url,
                'remoteUrl' => $remoteURL,
                'transactionId' => $transactionId,
                'syncSinceDate' => $syncSinceDate,
                // The "sync this sample" button names the module; the sample filter applies to that one.
                'sampleCode' => $forceSyncModule === $testType ? $sampleCode : null,
                'maxChunkSize' => $maxChunkSize,
                'maxPayloadBytes' => $maxPayloadBytes,
                'statuses' => $statuses,
                'dryRun' => $isDryRun,
                'silent' => $isSilent,
            ], $chunkSize, $cliMode ? $io : null);
        } catch (Throwable $e) {
            LoggerUtility::logError("Results sync for $testType failed: " . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'last_db_error' => $db->getLastError(),
            ]);
            if ($cliMode) {
                $io->error(sprintf(
                    _translate('%s sending failed: %s. The next run sends these results again.'
                        . ' Moving on to the next test type.'),
                    strtoupper($testType),
                    rtrim($e->getMessage(), '.')
                ));
            }
        }
    }

    // Final sync timestamp update
    if ($isDryRun) {
        if ($cliMode) {
            $io->success(_translate('Dry run complete. Nothing was sent and nothing was updated.'));
        }
    } else {
        if ($cliMode) {
            $io->section(_translate('Finishing'));
            $io->text(_translate('Saving the time of this run...'));
        }
        $tFinal = MiscUtility::startTimer();
        $instanceId = $general->getInstanceId();
        $db->whereEq('vlsm_instance_id', (string) $instanceId);
        $db->update('s_vlsm_instance', ['last_remote_results_sync' => DateUtility::getCurrentDateTime()]);
        if ($cliMode) {
            $io->text(sprintf(_translate('Done in %ss.'), MiscUtility::elapsedTime($tFinal)));
        }
    }
} catch (Exception $e) {
    LoggerUtility::logError($e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery(),
    ]);
}
