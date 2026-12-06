#!/usr/bin/env php
<?php

// Send the result emails queued from Email Results.
//
//   php bin/send-email.php                  send the pending emails
//   php bin/send-email.php --release-held   also send the held emails
//
// An email queued before 5.9.2 does not record who queued it, so it was never
// checked against that user's facilities and lab. It is held, not sent. Check
// the recipients of the held rows in temp_mail (status 'held') before you
// release them. See ResultEmailService.

use App\Registries\ContainerRegistry;
use App\Services\ResultEmailService;

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

require_once __DIR__ . '/../bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.' . PHP_EOL);
}

$releaseHeld = in_array('--release-held', array_slice($argv, 1), true);

$summary = ContainerRegistry::get(ResultEmailService::class)->sendQueued($releaseHeld);

echo sprintf(
    'Sent %d, held %d, failed %d, kept for the next run %d.' . PHP_EOL,
    $summary['sent'],
    $summary['held'],
    $summary['failed'],
    $summary['deferred']
);
if ($summary['held'] > 0) {
    echo "Check the recipients of the held emails, then run with --release-held to send them." . PHP_EOL;
}
