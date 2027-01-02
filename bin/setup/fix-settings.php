#!/usr/bin/env php
<?php

// Adds the settings that a new installation has and this server lacks.
//
//   php bin/setup/fix-settings.php
//
// The General Configuration page changes existing settings only, so a missing one could
// never be saved. Each setting gets a value that keeps the server working as it does now.
// A saved setting is never changed. Runs at every update, and is safe to run often.

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../../bootstrap.php';

use App\Registries\ContainerRegistry;
use App\Services\MissingSettingsService;
use App\Utilities\LoggerUtility;

if (PHP_SAPI !== 'cli') {
    exit(CLI\ERROR);
}

try {
    /** @var MissingSettingsService $settings */
    $settings = ContainerRegistry::get(MissingSettingsService::class);
    $added = $settings->addMissing();
    if ($added !== []) {
        // Say what was done, so that nobody reads the values as something they have to enter.
        echo PHP_EOL . (count($added) === 1
            ? _translate('This update added 1 setting that was missing on this server:')
            : sprintf(_translate('This update added %d settings that were missing on this server:'), count($added)))
            . PHP_EOL . PHP_EOL;
        foreach ($added as $name => $value) {
            echo '  - ' . ($value === null || $value === ''
                ? sprintf(_translate('%s was left empty'), $name)
                : sprintf(_translate('%1$s was set to %2$s'), $name, $value)) . PHP_EOL;
        }
        echo PHP_EOL . _translate('You do not need to do anything. Your other settings did not change.') . PHP_EOL;
        if (array_diff(array_keys($added), MissingSettingsService::rules()['not_on_the_page']) !== []) {
            echo _translate('You can change settings in Admin > Settings > General Configuration.') . PHP_EOL;
        }
        echo PHP_EOL;
    }
} catch (Throwable $e) {
    // The update goes on: the server works without these rows, as it did before.
    LoggerUtility::logError('Could not add the missing settings: ' . $e->getMessage());
    echo _translate('Could not add the missing settings. The error log has the details.') . PHP_EOL;
}
exit(CLI\OK);
