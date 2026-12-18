#!/usr/bin/env php
<?php

// Generate / refresh the STS API auth token. No-op on non-LIS instances.

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . "/../bootstrap.php";

use App\Services\ApiService;
use App\Utilities\JsonUtility;
use App\Services\CommonService;
use App\Services\ConfigService;
use App\Utilities\LoggerUtility;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SyncConsole;
use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;

use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

ini_set('memory_limit', -1);
set_time_limit(0);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var ApiService $apiService */
$apiService = ContainerRegistry::get(ApiService::class);

$cliMode = PHP_SAPI === 'cli';
// --strict exits with an error when no token was saved, also when there is no
// STS to ask. Without it the script exits 0 then, because install, upgrade and
// sync-sts run it first and must go on.
$strict = in_array('--strict', $_SERVER['argv'] ?? [], true);
$saved = false;
$isLIS = $general->isLISInstance();

if (!$isLIS) {
    //LoggerUtility::logError("Token not generated. This script is only for LIS instances.");
    exit($strict ? CLI\ERROR : CLI\OK);
}

if (!$cliMode) {
    // LoggerUtility::logError("Token generation script can only be run in CLI mode.");
    exit(CLI\ERROR);
}


$io = new SymfonyStyle(new ArgvInput(), new ConsoleOutput(MiscUtility::verbosityFromArgv($_SERVER['argv'] ?? [])));
$console = new SyncConsole($io);
$console->title(_translate('Getting a token from the STS'));

// Set the URL for the token generation endpoint
$remoteURL = rtrim((string) $general->getRemoteURL(), '/');

// No STS URL configured — there is nothing to generate a token against. This is
// not an error: a LIS may run standalone or have STS configured later, and this
// script runs from install/upgrade post hooks that must not fail because of it.
// (Mirrors the no-op-on-non-LIS behavior above.)
if ($remoteURL === '' || $remoteURL === '0') {
    $io->note('The STS URL is not set. Skipping the STS token.');
    exit($strict ? CLI\ERROR : CLI\OK);
}

// Parse CLI arguments to get the API key using either `-key` or `--key`
$options = getopt('', ['key:', 'strict']);
$apiKey = $options['key'] ?? null;

if ($apiKey === '' || $apiKey === '0' || $apiKey === [] || $apiKey === false || $apiKey === null) {
    $apiKey = ConfigService::generateAPIKeyForSTS($remoteURL);
}
if (!$cliMode) {
    $io->info("Run this from the command line: php bin/token.php --key <API_KEY>");
    exit(CLI\ERROR);
}

$tokenURL = "$remoteURL/remote/v2/get-token.php";

// When the STS last refused this lab's token. Kept apart from the token, so a
// database that has not had the column added yet still saves the token.
$markRefused = static function (?string $when) use ($db): void {
    try {
        $db->update('s_vlsm_instance', ['sts_token_refused_at' => $when]);
    } catch (Throwable) {
        // Only the monitoring page's notice is lost.
    }
};

// Prepare payload with lab ID
$labId = $general->getSystemConfig('sc_testing_lab_id');
$payload = [
    'labId' => $labId,
];

// Send the request to generate a token
try {
    // Always send the legacy X-API-KEY so an older STS still authorises us. A newer
    // STS prefers stronger proof: if we already hold an sts_token, present it in
    // X-STS-Token (possession proof) so we no longer depend on the derivable key.
    // Both are automatic -- nothing for the operator to enter.
    $headers = [
        'X-API-KEY' => $apiKey,
        'Content-Type' => 'application/json',
    ];
    $existingToken = trim((string) ($general->getSTSToken() ?? ''));
    if ($existingToken !== '') {
        $headers['X-STS-Token'] = $existingToken;
    }

    $apiService->setHeaders($headers);

    $console->line(_translate('Asking the STS for a token...'));
    $wait = $console->wait();
    $answer = $apiService->post(
        $tokenURL,
        json_encode($payload),
        gzip: true,
        returnWithStatusCode: true,
        onProgress: $wait->track()
    );
    $wait->done();
    $jsonResponse = (string) ($answer['body'] ?? '');
    if (($answer['httpStatusCode'] ?? 0) === 403) {
        // The lab is connected, and this LIS holds none of its tokens: lost in a
        // reinstall, or older than the lab's, as after a restore of an old backup.
        // Only a setup key connects it again, so say so here and on the
        // monitoring page.
        $markRefused(DateUtility::getCurrentDateTime());
        $io->error([
            _translate('The STS refused this lab\'s token, so this LIS cannot sync.'),
            _translate('Ask your STS admin for a setup key, then run: sudo intelis sts-setup'),
        ]);
    } elseif ($jsonResponse === '' || $jsonResponse == "[]") {
        $console->warn(_translate('The STS sent no answer. The next run asks again.'));
    } else {
        $response = JsonUtility::decodeJson($jsonResponse);

        // Handle the response
        $newToken = trim((string) ($response['token'] ?? ''));
        if (($response['status'] ?? '') === 'success' && $newToken !== '') {
            // sts-setup may have moved this lab to another STS since the address
            // above was read: it removes the old STS's token, then saves the new
            // address. Read the address again from the config file, past any
            // cached copy, and keep only a token of the STS still configured.
            /** @var ConfigService $configService */
            $configService = ContainerRegistry::get(ConfigService::class);
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($configService->getConfigFile(), true);
            }
            $configuredNow = (string) ($configService->getConfig()['remoteURL'] ?? '');
            if (!LabConnectService::sameSts($remoteURL, $configuredNow)) {
                LoggerUtility::logError('The STS address changed during renewal. The token was not saved.');
                $io->error(_translate('The STS address changed during renewal. The token was not saved.'));
                // Like every other renewal that saves no token: install, upgrade and
                // sync-sts must go on, so only --strict makes this an error.
                exit($strict ? CLI\ERROR : CLI\OK);
            }
            ContainerRegistry::get(LabConnectService::class)->saveToken($newToken);
            // Saved is what reads back, not a statement that ran.
            $saved = (string) $db->getValue('s_vlsm_instance', 'sts_token') === $newToken;
            if ($saved) {
                $markRefused(null);
                // The first characters are enough to tell tokens apart; the rest stays
                // off the screen, out of terminal scrollback and screenshots.
                $io->success(sprintf(_translate('STS token created: %s'), substr($newToken, 0, 8) . '…'));
            } else {
                LoggerUtility::logError('token.php: the STS token did not read back after saving it.');
                $io->error(_translate('The STS sent a token, but this LIS could not save it. The error log has the details.'));
            }
        } else {
            // An answer without a token never replaces the token this lab holds.
            // The STS sends its error as text, or as a list from older versions.
            $error = implode(' | ', array_map('strval', (array) ($response['error'] ?? [])))
                ?: _translate('no token was sent');
            $io->error(_translate('Could not get an STS token:') . ' ' . $error);
        }
    }
} catch (Throwable $e) {
    LoggerUtility::logError(
        "Error in token generation: " . $e->getMessage(),
        [
            'line' => $e->getLine(),
            'file' => $e->getFile(),
            'trace' => $e->getTraceAsString(),
        ]
    );
    $io->error("Could not get an STS token. The error log has the details.");
}

if ($strict && !$saved) {
    exit(CLI\ERROR);
}
