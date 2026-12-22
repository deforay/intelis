<?php

declare(strict_types=1);

// Setup wizard: tells whether InteLIS can work with the database details typed,
// before the wizard goes on. Saves nothing. Closed once an administrator exists.

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\SetupDatabaseService;
use Psr\Http\Message\ServerRequestInterface;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');

/** @var SetupDatabaseService $setupDatabase */
$setupDatabase = ContainerRegistry::get(SetupDatabaseService::class);

// The raw body: sanitizing changes a password that holds & or <.
$check = $setupDatabase->check((array) $request->getParsedBody(), SYSTEM_CONFIG['database'] ?? []);

echo json_encode([
    'result' => $check['result'],
    'message' => SetupDatabaseService::message($check['result']),
], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
