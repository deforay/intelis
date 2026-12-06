#!/usr/bin/env php
<?php

/**
 * Checks that the mail server for result and support emails accepts a login.
 *
 * Connects to the mail server in the config file (adminEmail*), logs in and
 * disconnects. It sends no email. intelis doctor runs it.
 *
 * Prints one line and exits with:
 *   0  the mail server accepted the login
 *   1  the mail server could not be reached, or refused the login
 *   3  no mail server is set up: no host in the config file, or no address
 *      on Edit Test Result Email Configuration
 *
 * Usage: php bin/check-mail-server.php
 */

declare(strict_types=1);

use App\Services\MailService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(CLI\ERROR);
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

if (!MailService::isSetUp($db)) {
    echo _translate('No mail server is set up.'), "\n";
    exit(3);
}

$host = (string) SYSTEM_CONFIG['adminEmailHost'] . ':' . (string) (SYSTEM_CONFIG['adminEmailPort'] ?? 465);
$failure = MailService::fromSystemConfig()->check();
if ($failure !== null) {
    echo sprintf(_translate('The mail server %s did not accept the login:'), $host), ' ', $failure, "\n";
    exit(1);
}

echo sprintf(_translate('The mail server %s accepted the login.'), $host), "\n";
exit(0);
