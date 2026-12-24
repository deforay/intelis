#!/usr/bin/env php
<?php

// Makes the key that encrypts patient details ("Encrypt PII"), when there is none.
//
//   php bin/setup/encryption-key.php
//
// An STS makes one key and sends it to its labs. A standalone instance makes its own. A
// lab never makes one: it gets the key from its STS. A key that is there already is never
// changed, because nothing encrypted with it could be read again. Safe to run often.

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../../bootstrap.php';

use App\Registries\ContainerRegistry;
use App\Services\PatientKeyService;
use App\Utilities\LoggerUtility;

if (PHP_SAPI !== 'cli') {
    exit(CLI\ERROR);
}

try {
    /** @var PatientKeyService $patientKey */
    $patientKey = ContainerRegistry::get(PatientKeyService::class);

    if ($patientKey->createIfMissing()) {
        echo _translate('Made a new key for encrypting patient details.') . PHP_EOL;
    } elseif ($patientKey->isReady()) {
        echo _translate('This instance has a key for encrypting patient details.') . PHP_EOL;
    } elseif ($patientKey->makesTheKey()) {
        echo _translate('The saved encryption key is not valid. Encrypt PII stays off. Nothing was changed.') . PHP_EOL;
    } else {
        echo _translate('This lab has no encryption key yet. It comes from the STS with the next sync.') . PHP_EOL;
    }
} catch (Throwable $e) {
    // Install and update go on without a key: only Encrypt PII needs it.
    LoggerUtility::logError('Could not check the encryption key: ' . $e->getMessage());
    echo _translate('Could not check the encryption key. The error log has the details.') . PHP_EOL;
}
exit(CLI\OK);
