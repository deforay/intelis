#!/usr/bin/env php
<?php

// Interactive setup for connecting this LIS instance to an STS server.

declare(strict_types=1);

use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\ConfigService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\FileCacheUtility;
use App\Utilities\CliPickerUtility;
use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

$cliMode = PHP_SAPI === 'cli';

// --- graceful Ctrl+C (if pcntl available)
if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, function (): void {
        echo PHP_EOL . "⚠️  Setup cancelled by user." . PHP_EOL;
        exit(CLI\SIGINT); // Standard exit code for SIGINT
    });
}

try {
    require __DIR__ . '/../lib/help.php';
    bin_help_if_requested(__FILE__);

    require_once __DIR__ . "/../../bootstrap.php";
    ini_set('memory_limit', '-1');
    set_time_limit(0);

    $input = new ArgvInput();
    // Don't prompt for the STS URL when:
    //   - INTELIS_NONINTERACTIVE=1 is set (setup.sh's post-install: the URL was
    //     already collected upfront, so re-asking here is redundant), or
    //   - there is no interactive terminal (unattended run) — otherwise Symfony
    //     throws "Aborted." on EOF.
    // In both cases honour whatever is already in config; it can be (re)configured
    // later from Admin → System Config or by running `composer sts-setup` directly.
    $stsNoPrompt = getenv('INTELIS_NONINTERACTIVE') === '1'
        || !function_exists('stream_isatty')
        || !@stream_isatty(STDIN);
    $input->setInteractive(!$stsNoPrompt);
    $io = new SymfonyStyle($input, new ConsoleOutput());

    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    /** @var ConfigService $configService */
    $configService = ContainerRegistry::get(ConfigService::class);
    /** @var DatabaseService $db */
    $db = ContainerRegistry::get(DatabaseService::class);

    $isLIS = $general->isLISInstance();
    if (!$cliMode) {
        $io->error("STS setup can only be run in CLI mode.");
        exit(CLI\ERROR);
    }
    if (!$isLIS) {
        $io->error("STS setup can only be run for LIS instances.");
        exit(CLI\OK);
    }


    $io->title('STS Configuration Setup');

    // In a non-interactive / setup-driven run, skip the interactive STS wizard and
    // keep whatever is already configured. STS setup is optional and can be run on
    // demand later with `composer sts-setup`.
    if ($stsNoPrompt) {
        $configuredStsUrl = rtrim((string) $general->getRemoteURL(), '/');
        if ($configuredStsUrl === '') {
            $io->note('Non-interactive run — no STS URL configured; skipping STS setup. Configure it later from Admin → System Config or run `composer sts-setup`.');
        } else {
            $io->text("Non-interactive run — keeping the configured STS URL: <info>{$configuredStsUrl}</info>.");
        }
        exit(CLI\OK);
    }

    // ---- helpers -----------------------------------------------------------
    /**
     * Read user input from CLI. Returns null on EOF.
     */
    function readUserInput(string $prompt = ''): ?string
    {
        echo $prompt;
        $h = fopen('php://stdin', 'r');
        if ($h === false) {
            return null;
        }
        $line = fgets($h);
        fclose($h);
        if ($line === false) {
            return null;
        }
        return trim($line);
    }

    function isValidUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /**
     * Try https, then http for STS; verify via CommonService::validateStsUrl().
     */
    function normalizeUrl(string $url, ?int $labId = null): string
    {
        $url = trim($url);
        if ($url === '') {
            return $url;
        }

        // If full URL given, test as-is first, then flip scheme
        if (preg_match('/^https?:\/\//i', $url)) {
            $testUrl = rtrim($url, '/');
            if (CommonService::validateStsUrl($testUrl, $labId)) {
                return $testUrl;
            }
            $domain = preg_replace('/^https?:\/\//i', '', $url);
        } else {
            $domain = $url;
        }

        $https = 'https://' . rtrim((string) $domain, '/');
        if (CommonService::validateStsUrl($https, $labId)) {
            return $https;
        }

        $http = 'http://' . rtrim((string) $domain, '/');
        if (CommonService::validateStsUrl($http, $labId)) {
            return $http;
        }

        // default to https (later validation may still fail)
        return $https;
    }

    /**
     * Fetch active testing labs and sanitize names.
     * @return array<int,array{facility_id:int|string,facility_name:string}>
     */
    function fetchActiveLabs(DatabaseService $db): array
    {
        $labs = $db->rawQuery("
            SELECT facility_id, facility_name
            FROM facility_details
            WHERE facility_type = 2 AND status = 'active'
            ORDER BY facility_name
        ");
        foreach ($labs as &$l) {
            $name = str_replace(["\r", "\n", "\t"], ' ', (string) $l['facility_name']);
            $name = preg_replace('/\s+/', ' ', $name);
            $l['facility_name'] = trim((string) $name);
        }
        unset($l);
        return $labs;
    }

    // ------------------------------------------------------------------------

    // Clear file cache
    (ContainerRegistry::get(FileCacheUtility::class))->clear();

    // Parse CLI options (kept for future use)
    $options = getopt('k', ['key:']);
    $apiKey = $options['key'] ?? null;

    echo "=== STS Configuration Setup ===" . PHP_EOL . PHP_EOL;

    // ---- Step 1: STS URL ---------------------------------------------------
    $currentRemoteURL = rtrim((string) $general->getRemoteURL(), '/');
    $urlChanged = false;
    $newRemoteURL = $currentRemoteURL;
    $currentLabId = (int) ($general->getSystemConfig('sc_testing_lab_id') ?? 0);

    if ($currentRemoteURL === '') {
        $io->warning('No STS URL is currently configured.');
        $io->note('Press Enter to skip (you can set it later from Admin → System Config).');

        $attempts = 0;
        do {
            $attempts++;
            $userInput = $io->ask('Enter STS URL (or press Enter to skip)');
            if ($userInput === null || $userInput === '') {
                $io->text('Skipping STS URL setup for now.');
                $newRemoteURL = '';
                break;
            }

            $candidate = normalizeUrl($userInput, $currentLabId);
            if (!isValidUrl($candidate)) {
                $io->warning('Invalid URL. Try again or press Enter to skip.');
                continue;
            }
            if (false == CommonService::validateStsUrl($candidate, $currentLabId)) {
                $io->error('Cannot connect to STS at this URL. Try again or press Enter to skip.');
                continue;
            }

            $newRemoteURL = $candidate;
            $urlChanged = true;
            $io->text("Using: <info>$newRemoteURL</info>");
            break;
        } while ($attempts < 5);
    } else {
        $io->section('Current Configuration');
        $io->text("Current STS URL: <info>$currentRemoteURL</info>");

        // confirm() returns bool — use it directly
        $ok = $io->confirm('Is this STS URL correct?', true);

        if ($ok) {
            // Keep as-is; do NOT ask again
            $newRemoteURL = $currentRemoteURL;
        } else {
            $io->note('Press Enter to skip (you can set it later).');
            $attempts = 0;
            do {
                $attempts++;
                $userInput = $io->ask('Enter new STS URL (or press Enter to skip)', '');
                if ($userInput === null || $userInput === '') {
                    $io->text('Skipping change; keeping the previous value.');
                    $newRemoteURL = $currentRemoteURL;
                    break;
                }

                $candidate = normalizeUrl($userInput, $currentLabId);
                if (!isValidUrl($candidate)) {
                    $io->warning('Invalid URL. Try again or press Enter to skip.');
                    continue;
                }
                if (!CommonService::validateStsUrl($candidate, $currentLabId)) {
                    $io->error('Cannot connect to STS at this URL. Try again or press Enter to skip.');
                    continue;
                }

                $newRemoteURL = $candidate;
                $urlChanged = ($newRemoteURL !== $currentRemoteURL);
                $io->text("Using: <info>$newRemoteURL</info>");
                break;
            } while ($attempts < 5);
        }
    }

    if (!empty($newRemoteURL) && str_starts_with((string) $newRemoteURL, 'http://')) {
        $io->warning([
            'This STS URL uses plain HTTP — the connection is NOT encrypted.',
            'The auth token and all synced data would travel in cleartext over the network.',
            'Use an https:// URL as soon as the STS has a TLS certificate.',
        ]);
        LoggerUtility::logError('STS configured over insecure HTTP: ' . $newRemoteURL);
    }

    if ($urlChanged && $newRemoteURL !== '') {
        // The old STS's token is no connection to another STS, and is never sent to one.
        // With no address before, the token's STS is unknown: it goes too. It goes before
        // the address changes, so a sync or a stop in between never pairs the two.
        $oldToken = null;
        if (!LabConnectService::sameSts($currentRemoteURL, $newRemoteURL)) {
            $oldToken = $db->getValue('s_vlsm_instance', 'sts_token');
            $db->update('s_vlsm_instance', ['sts_token' => null]);
        }
        $io->text('Updating STS URL in configuration…');
        try {
            $configService->updateConfig(['remoteURL' => $newRemoteURL]);
            // A failed write only warns: read the address back, past any cached copy.
            if (function_exists('opcache_invalidate')) {
                opcache_invalidate($configService->getConfigFile(), true);
            }
            if (($configService->getConfig()['remoteURL'] ?? null) !== $newRemoteURL) {
                throw new RuntimeException(_translate('The STS URL was not saved to the configuration file.'));
            }
            $io->success('STS URL updated successfully to: ' . $newRemoteURL);
        } catch (Throwable $e) {
            // The address did not change, so the token is still its STS's.
            if ($oldToken !== null) {
                $db->update('s_vlsm_instance', ['sts_token' => $oldToken]);
            }
            LoggerUtility::logError("Error updating STS URL: " . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
            $io->error('Error updating STS URL. Check logs.');
            throw $e;
        }
    }

    // ---- Step 2: Connect the lab ---------------------------------------------
    $io->section(_translate('Lab Connection'));

    $effectiveRemoteURL = $newRemoteURL !== '' ? $newRemoteURL : rtrim((string) $general->getRemoteURL(), '/');
    if ($effectiveRemoteURL === '') {
        echo PHP_EOL
            . "⚠️  No STS URL configured; skipping metadata refresh and lab configuration." . PHP_EOL
            . "   Login as System Admin → System Config, then run: composer setup-sts" . PHP_EOL
            . PHP_EOL . "✅ Setup complete. Configure STS URL before proceeding." . PHP_EOL;
        exit(CLI\ERROR);
    }

    // A lab that already gets its token from the STS is connected: nothing to ask.
    $currentLabId = (int) ($general->getSystemConfig('sc_testing_lab_id') ?? 0);
    $connected = false;
    if ($currentLabId > 0) {
        $tokenCommand = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_PATH . '/bin/token.php') . ' --strict';
        $tokenOutput = [];
        exec($tokenCommand . ' 2>&1', $tokenOutput, $tokenExit);
        $connected = $tokenExit === 0;
    }

    $usePicker = false;
    if ($connected) {
        $labName = (string) ($db->rawQueryOne(
            'SELECT facility_name FROM facility_details WHERE facility_id = ?',
            [$currentLabId]
        )['facility_name'] ?? '');
        $io->text(sprintf(_translate('This LIS is connected to the STS as lab: %s (ID %d)'), $labName, $currentLabId));
        // To correct a wrong lab, connect again with a setup key for the right one.
        $connected = $io->confirm(_translate('Is this the correct lab?'), true);
    } elseif ($currentLabId > 0) {
        $io->text(sprintf(_translate('The STS gave no token for lab ID %d. Connect it with a setup key.'), $currentLabId));
    }
    /** @var LabConnectService $labConnect */
    $labConnect = ContainerRegistry::get(LabConnectService::class);
    // An STS older than setup keys cannot make one: then the lab is picked from its list.
    if (!$connected && $labConnect->probe($effectiveRemoteURL) === LabConnectService::UNSUPPORTED) {
        $usePicker = true;
        $io->note(_translate('This STS does not use setup keys yet. Pick the lab from its list.'));
    }
    if (!$connected && !$usePicker) {
        $io->text([
            _translate('Enter the setup key your STS admin gave you. It looks like 4821-0937-5562-1048.'),
            _translate('The STS admin creates it on the lab\'s edit page.'),
        ]);
        for ($attempt = 1; $attempt <= 5 && !$connected && !$usePicker; $attempt++) {
            $setupKey = trim((string) $io->ask(_translate('Setup key (or press Enter to stop)'), ''));
            if ($setupKey === '') {
                $io->note(_translate('Stopped. When you have the setup key, run: sudo intelis sts-setup'));
                exit(CLI\OK);
            }
            $connection = $labConnect->connect($effectiveRemoteURL, $setupKey);
            switch ($connection['result']) {
                case LabConnectService::CONNECTED:
                    $connected = true;
                    $io->success(sprintf(
                        _translate('Connected to the STS as lab: %s (ID %d)'),
                        $connection['labName'],
                        $connection['labId']
                    ));
                    break;
                case LabConnectService::UNSUPPORTED:
                    $usePicker = true;
                    $io->note(_translate('This STS does not use setup keys yet. Pick the lab from its list.'));
                    break;
                case LabConnectService::REFUSED:
                    $io->warning(_translate(
                        'This setup key is wrong, used or expired. Check it, or ask your STS admin for a new one.'
                    ));
                    break;
                default:
                    $io->error(_translate('Could not connect to the STS. Check the STS URL and the network, then try again.'));
            }
        }
        if (!$connected && !$usePicker) {
            $io->error(_translate('The lab is not connected. Run sudo intelis sts-setup to try again.'));
            exit(CLI\ERROR);
        }
    }

    // Metadata Refresh: with a token now, the STS's whole set.
    $io->section('Refreshing Database Metadata');
    $io->text('Executing metadata sync…');

    $metadataScriptPath = APPLICATION_PATH . "/tasks/remote/sts-metadata-receiver.php";
    if (!file_exists($metadataScriptPath)) {
        echo "❌ Metadata script not found at: $metadataScriptPath" . PHP_EOL;
        echo "Run: php app/tasks/remote/sts-metadata-receiver.php -ft" . PHP_EOL;
        echo "Or:  ./intelis reset-metadata" . PHP_EOL;
        throw new RuntimeException("Metadata script missing");
    }

    $metadataCommand = "php " . escapeshellarg($metadataScriptPath) . " -ft";
    echo "Executing: $metadataCommand" . PHP_EOL . PHP_EOL;

    // Stream the receiver's native output (title, per-table progress, errors)
    // straight to the terminal so the user sees live progress. The initial STS
    // request is silent until the server responds, so flag that up front.
    $io->text('<comment>Requesting metadata from STS — the first/forced sync downloads everything and can take a while with no output until the server responds…</comment>');
    echo PHP_EOL;

    $returnCode = 0;
    passthru($metadataCommand, $returnCode);
    echo PHP_EOL;

    if ($returnCode !== 0) {
        $io->text([
            "❌ <error>Metadata refresh failed with return code: $returnCode</error>",
            '<info>Run manually: php app/tasks/remote/sts-metadata-receiver.php -ft</info>',
        ]);
        throw new RuntimeException("Metadata refresh failed");
    }

    $io->text("✅ <success>Metadata refresh completed successfully.</success>");

    // Lab Selection, only from an STS that does not know setup keys.
    if ($usePicker) {
        $io->section('Selecting Lab');

        $labFetchBar = MiscUtility::spinnerStart(1, 'Fetching available labs…');
        $testingLabs = fetchActiveLabs($db);
        MiscUtility::spinnerAdvance($labFetchBar, 1);
        MiscUtility::spinnerFinish($labFetchBar);

        if ($testingLabs === []) {
            $io->error('No active testing labs found. Please ensure facilities are properly configured.');
            throw new RuntimeException('No active labs found');
        }

        if (count($testingLabs) === 1) {
            $selectedLab = $testingLabs[0];
            $io->note("Only one lab found, auto-selecting: [ID: {$selectedLab['facility_id']}] {$selectedLab['facility_name']}");
        } else {
            $io->text([
                'Please select your lab:',
                '• Type to search by name',
                '• Use ↑/↓ to move',
                '• Press Enter to confirm',
            ]);

            $selectedLab = CliPickerUtility::pick(
                $testingLabs,
                ['facility_id', 'facility_name'],
                'Select lab',
                'ID | Name'
            );
            if ($selectedLab === null) {
                $io->error('No lab selected. Setup cancelled.');
                exit(CLI\ERROR);
            }
        }

        $io->text("Selected Lab: <info>[InteLIS Lab ID: {$selectedLab['facility_id']}] {$selectedLab['facility_name']}</info>");
        $io->text('Updating lab configuration…');

        try {
            $db->whereEq('name', 'sc_testing_lab_id');
            $ok = $db->update('system_config', ['value' => $selectedLab['facility_id']]);
            if ($ok) {
                $io->success('Lab ID updated successfully.');
            } else {
                $io->error('Failed to update lab ID in system configuration.');
                throw new RuntimeException('Failed to update lab ID');
            }
        } catch (Throwable $e) {
            LoggerUtility::logError("Error updating lab ID: " . $e->getMessage(), [
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
            $io->error('Error updating lab ID. Check logs.');
            throw $e;
        }
    }

    $io->success('STS setup complete!');

    exit(CLI\OK);
} catch (Throwable $e) {
    $io->error("❌ Setup failed: " . $e->getMessage());
    LoggerUtility::logError("STS setup failure: " . $e->getMessage(), [
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString(),
    ]);
    $io->info("<info>Please check logs for details.</info>");
    exit(CLI\ERROR);
}
