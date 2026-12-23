<?php

// app/tasks/remote/pending-commands.php
//
// Courier for the remote command plane. On every sync-sts tick:
//   1) Pick up any results queued by earlier ticks (files under
//      var/remote-commands/results/) and post them as statusUpdates.
//   2) Receive any new pending commands for this lab.
//   3) Dispatch each command to its handler (in-PHP for www-data commands;
//      drop a marker file under var/remote-commands/pending/ for root commands
//      so the privileged runner picks them up in a later tick).
//   4) Write the result of in-PHP handlers back to var/remote-commands/results/
//      so the NEXT tick reports them to STS.
//
// Gated behind global_config.remote_commands_enabled. Default: off.
// See docs/remote-command-plane.md.

ini_set('memory_limit', -1);
set_time_limit(0);
ini_set('max_execution_time', 300000);

$cliMode = php_sapi_name() === 'cli';
if ($cliMode) {
    require_once __DIR__ . "/../../../bootstrap.php";
}

use App\Utilities\SyncConsole;
use App\Services\ApiService;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Services\LabCapabilityService;
use App\Registries\ContainerRegistry;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

$io = $cliMode
    ? new SymfonyStyle(new ArgvInput(), new ConsoleOutput(MiscUtility::verbosityFromArgv($_SERVER['argv'] ?? [])))
    : null;
$console = new SyncConsole($io);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

// Only LIS instances consume remote commands.
if ($general->isLISInstance() === false) {
    exit(0);
}

$console->title(_translate('Checking for commands from the STS'));

// Feature gate. Default off until a lab opts in by setting
// global_config.remote_commands_enabled = 'yes' (or 1/true).
$gateRaw = (string) $general->getGlobalConfig('remote_commands_enabled');
$gateEnabled = in_array(strtolower(trim($gateRaw)), ['1', 'true', 'yes', 'on'], true);
if (!$gateEnabled) {
    if ($io) {
        $io->text('Remote commands are off (remote_commands_enabled). Skipping.');
    }
    exit(0);
}

$labId = $general->getSystemConfig('sc_testing_lab_id');
$remoteURL = $general->getRemoteURL();

if (empty($labId) || empty($remoteURL)) {
    LoggerUtility::logError('pending-commands: missing labId or remoteURL');
    exit(0);
}

$stsBearerToken = $general->getSTSToken();
if (empty($stsBearerToken)) {
    LoggerUtility::logError('pending-commands: STS bearer token not available');
    exit(0);
}
$apiService->setBearerToken($stsBearerToken);

// Directory layout for the command plane. These are used by the privileged
// runner too — keep the names in sync with scripts/intelis-runner (step 5).
$baseDir = VAR_PATH . DIRECTORY_SEPARATOR . 'remote-commands';
$pendingDir = $baseDir . DIRECTORY_SEPARATOR . 'pending';   // www-data -> runner
$resultsDir = $baseDir . DIRECTORY_SEPARATOR . 'results';   // runner/handlers -> next tick
MiscUtility::makeDirectory($pendingDir);
MiscUtility::makeDirectory($resultsDir);

// Sync the allow_remote_upgrade kill switch into a filesystem flag the root
// runner can read without DB access. Presence of var/remote-commands/disabled
// disables all root command execution for this instance.
$allowUpgrade = strtolower(trim((string) $general->getGlobalConfig('allow_remote_upgrade')));
$upgradeAllowed = in_array($allowUpgrade, ['1', 'true', 'yes', 'on'], true);

// Whether upgrade.sh can do its job here, asked directly rather than inferred
// from whether this is a container.
//
// upgrade.sh manages the operating system around the application: apt packages,
// the PHP version, service restarts, and MySQL's configuration and data
// directory. The part that decides it is the database. When MySQL runs on
// another machine — as it does in a compose stack, where it is a second
// container — upgrade.sh reaches a chown against a mysql user that does not
// exist here, then tries to restart a service that was never local, and fails
// after several minutes of real work.
//
// "Is this a container?" was the first version of this check and it is the
// wrong question. A container running systemd with MySQL alongside the
// application is upgradeable, and is exactly how these scripts get tested;
// meanwhile an Ubuntu host pointed at a remote database is not. What matters is
// whether the things upgrade.sh manages are on this machine.
$dbHost = strtolower(trim((string) (SYSTEM_CONFIG['database']['host'] ?? '')));
$databaseIsLocal = in_array($dbHost, ['localhost', '127.0.0.1', '::1', ''], true)
    || $dbHost === strtolower((string) gethostname());

// Service management, because upgrade.sh restarts Apache and MySQL through it.
$hasServiceManager = is_file('/run/systemd/system')
    || is_dir('/run/systemd/system')
    || trim((string) @shell_exec('command -v systemctl 2>/dev/null')) !== '';

if ($upgradeAllowed && (!$databaseIsLocal || !$hasServiceManager)) {
    $upgradeAllowed = false;
    $reason = !$databaseIsLocal
        ? "the database is on another host ({$dbHost})"
        : 'this machine has no service manager';
    if ($io) {
        $io->note("Remote upgrade commands are not advertised: {$reason}. "
            . 'Upgrade this installation the way it was installed.');
    }
}

$disabledFlag = $baseDir . DIRECTORY_SEPARATOR . 'disabled';
if ($upgradeAllowed) {
    if (is_file($disabledFlag)) {
        @unlink($disabledFlag);
    }
} else {
    if (!is_file($disabledFlag)) {
        @file_put_contents($disabledFlag, "Set global_config.allow_remote_upgrade = 'yes' to enable root commands.\n");
    }
}

// Handlers that run in this same PHP process (www-data). Anything requiring
// root (upgrade, refresh-perms, restart-apache) is NOT dispatched here — we
// drop a marker file under $pendingDir and the runner picks it up.
$inProcessHandlers = [
    'ping' => __DIR__ . '/command-handlers/ping.php',
    'resend-results' => __DIR__ . '/command-handlers/resend-results.php',
    'resend-requests' => __DIR__ . '/command-handlers/resend-requests.php',
    'metadata-resync' => __DIR__ . '/command-handlers/metadata-resync.php',
    'refresh-cache' => __DIR__ . '/command-handlers/refresh-cache.php',
    'rotate-token' => __DIR__ . '/command-handlers/rotate-token.php',
    'sample-history' => __DIR__ . '/command-handlers/sample-history.php',
    // Queued by Move Manifest on the STS, never by hand.
    'withdraw-samples' => __DIR__ . '/command-handlers/withdraw-samples.php',
];
$rootRunnerCommands = ['upgrade', 'upgrade-prepare', 'upgrade-apply', 'rollback', 'refresh-perms', 'restart-apache'];

/**
 * Atomically write a status file for a command. Overwriting is intentional —
 * the LAST state is what the next tick reports.
 */
$writeStatusFile = static function (string $commandId, array $payload) use ($resultsDir): void {
    $tmp = tempnam($resultsDir, '.tmp-');
    if ($tmp === false) {
        return;
    }
    file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    @rename($tmp, $resultsDir . DIRECTORY_SEPARATOR . $commandId . '.json');
};

// -----------------------------------------------------------------------
// Step 1: collect status updates to send from var/remote-commands/results/
// -----------------------------------------------------------------------
$statusUpdates = [];
$resultFiles = [];
foreach ((glob($resultsDir . '/*.json') ?: []) as $file) {
    $decoded = json_decode((string) file_get_contents($file), true);
    if (!is_array($decoded) || empty($decoded['commandId']) || empty($decoded['status'])) {
        continue;
    }
    $statusUpdates[] = $decoded;
    $resultFiles[$decoded['commandId']] = $file;
}

// -----------------------------------------------------------------------
// Step 2: call the STS pending-commands endpoint
// -----------------------------------------------------------------------
$transactionId = MiscUtility::generateULID();
$url = rtrim((string) $remoteURL, '/') . '/remote/v2/pending-commands.php';

// Heartbeat freshness tells STS which layer is healthy. The courier's own
// heartbeat is the previous tick's success (we haven't finished this one).
// The runner's heartbeat comes straight from the root runner — if it's
// missing or stale, the runner is dead / disabled and root commands will
// never execute regardless of what the courier does.
$courierHeartbeatFile = $baseDir . DIRECTORY_SEPARATOR . 'courier.heartbeat';
$runnerHeartbeatFile = $baseDir . DIRECTORY_SEPARATOR . 'runner.heartbeat';

$heartbeats = [
    'courier' => is_file($courierHeartbeatFile) ? date('c', filemtime($courierHeartbeatFile)) : null,
    'runner' => is_file($runnerHeartbeatFile) ? date('c', filemtime($runnerHeartbeatFile)) : null,
];

// Self-report which command verbs this courier can actually dispatch. STS
// uses this to hide the Queue UI for labs that don't speak the plane and
// to filter the command-type dropdown per lab. Root verbs are only
// advertised when allow_remote_upgrade is on — otherwise the runner
// refuses to act on them anyway (var/remote-commands/disabled).
$supportedCommands = array_keys($inProcessHandlers);
$supportedCommands[] = LabCapabilityService::RESEND_RESULTS_BY_STATUS;
if ($upgradeAllowed) {
    $supportedCommands = array_merge($supportedCommands, $rootRunnerCommands);
}

$payload = [
    'labId' => $labId,
    'instanceId' => $general->getInstanceId(),
    'currentVersion' => defined('VERSION') ? VERSION : null,
    'commitSha' => $general->getCommitSha(),
    'statusUpdates' => $statusUpdates,
    'heartbeats' => $heartbeats,
    'capabilities' => [
        'commandPlane' => true,
        'version' => '1.0',
        'supports' => array_values(array_unique($supportedCommands)),
    ],
];

try {
    if ($io && !empty($statusUpdates)) {
        $io->text('Sending ' . count($statusUpdates) . ' command status update(s) to the STS.');
    }

    $console->line(_translate('Asking the STS for commands...'));
    $wait = $console->wait();
    $response = $apiService->post($url, $payload, gzip: true, onProgress: $io ? $wait->track() : null);
    $wait->done();
    $parsed = is_array($response) ? $response : json_decode((string) $response, true);

    if (!is_array($parsed) || ($parsed['status'] ?? null) !== 'success') {
        LoggerUtility::logError('pending-commands: STS rejected the request', [
            'response' => is_string($response) ? mb_substr($response, 0, 1000) : null,
        ]);
        $console->fail(_translate('The STS did not answer the request for commands. The next run asks again.'));
        $console->stsError((string) $url, $response);
        exit(0);
    }

    // STS acknowledged these commandIds — safe to discard the local result files.
    foreach ((array) ($parsed['acknowledged'] ?? []) as $ackId) {
        if (isset($resultFiles[$ackId])) {
            @unlink($resultFiles[$ackId]);
        }
    }

    $newCommands = is_array($parsed['commands'] ?? null) ? $parsed['commands'] : [];

    // -------------------------------------------------------------------
    // Step 3 + 4: dispatch new commands
    // -------------------------------------------------------------------
    foreach ($newCommands as $cmd) {
        $commandId = $cmd['commandId'] ?? null;
        $commandName = $cmd['command'] ?? null;
        $nonce = $cmd['nonce'] ?? null;
        $params = is_array($cmd['params'] ?? null) ? $cmd['params'] : [];

        if (empty($commandId) || empty($commandName)) {
            continue;
        }

        // Idempotency: if we already have a result file for this commandId,
        // the previous report just hasn't landed yet. Skip re-running.
        if (is_file($resultsDir . DIRECTORY_SEPARATOR . $commandId . '.json')) {
            continue;
        }

        if ($io) {
            $io->section("Starting {$commandName} ({$commandId})");
        }

        // Root-privileged commands — drop a marker and let the runner do the work.
        if (in_array($commandName, $rootRunnerCommands, true)) {
            $markerPath = $pendingDir . DIRECTORY_SEPARATOR . $commandId . '.json';
            if (!is_file($markerPath)) {
                file_put_contents($markerPath, json_encode([
                    'commandId' => $commandId,
                    'command' => $commandName,
                    'nonce' => $nonce,
                    'params' => $params,
                    'notBefore' => $cmd['notBefore'] ?? null,
                    'expiresAt' => $cmd['expiresAt'] ?? null,
                    'dependsOn' => $cmd['dependsOn'] ?? null,
                    'queuedAt' => date('Y-m-d H:i:s'),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            $writeStatusFile($commandId, [
                'commandId' => $commandId,
                'nonce' => $nonce,
                'status' => 'picked',
                'result' => ['note' => 'Queued for privileged runner'],
            ]);
            continue;
        }

        // In-process www-data handler.
        if (!isset($inProcessHandlers[$commandName])) {
            $writeStatusFile($commandId, [
                'commandId' => $commandId,
                'nonce' => $nonce,
                'status' => 'failed',
                'lastError' => "Unknown or unavailable command: {$commandName}",
            ]);
            continue;
        }

        $handlerPath = $inProcessHandlers[$commandName];
        if (!is_file($handlerPath)) {
            $writeStatusFile($commandId, [
                'commandId' => $commandId,
                'nonce' => $nonce,
                'status' => 'failed',
                'lastError' => "Handler file missing: {$commandName}",
            ]);
            continue;
        }

        try {
            $command = $cmd;
            $handlerResult = (static function () use ($handlerPath, $params, $command) {
                return require $handlerPath;
            })();

            if (!is_array($handlerResult)) {
                $handlerResult = ['status' => 'completed'];
            }

            $finalStatus = $handlerResult['status'] ?? 'completed';
            unset($handlerResult['status']);

            $statusPayload = [
                'commandId' => $commandId,
                'nonce' => $nonce,
                'status' => $finalStatus,
                'result' => $handlerResult,
            ];
            if (!empty($handlerResult['error'])) {
                $statusPayload['lastError'] = (string) $handlerResult['error'];
            }
            $writeStatusFile($commandId, $statusPayload);
        } catch (Throwable $e) {
            LoggerUtility::logError('pending-commands handler exception', [
                'command' => $commandName,
                'commandId' => $commandId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            $writeStatusFile($commandId, [
                'commandId' => $commandId,
                'nonce' => $nonce,
                'status' => 'failed',
                'lastError' => $e->getMessage(),
            ]);
        }
    }

    $general->addApiTracking(
        $transactionId,
        'intelis-system',
        count($newCommands),
        'pending-commands',
        'system',
        $url,
        $payload,
        $parsed,
        'json',
        $labId,
        emptyPoll: $newCommands === [] && $statusUpdates === []
    );

    // Mark this tick successful by touching the courier heartbeat.
    // STS uses mtime to decide whether the courier is alive.
    @touch($courierHeartbeatFile);

    if ($io) {
        $io->success(sprintf(
            'Remote commands checked. Sent %d status update(s), received %d new command(s).',
            count($statusUpdates),
            count($newCommands)
        ));
    }
} catch (Throwable $e) {
    LoggerUtility::logError('pending-commands: network or processing error', [
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    if ($io) {
        $io->error(sprintf(
            _translate('Could not check remote commands: %s. The next run tries again.'),
            rtrim($e->getMessage(), '.')
        ));
    }
    exit(0);
}
