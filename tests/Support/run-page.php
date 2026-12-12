<?php

/**
 * Runs one page for LegacyAppHarness::runPageInProcess().
 *
 * Reads a JSON request from stdin: the database the test booted, its config, the
 * page path, the POST fields and the session. Writes the page's output to stdout
 * and "status:<code>" to stderr, also when the page ends with exit.
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use Tests\Support\LegacyAppHarness;

require dirname(__DIR__) . '/bootstrap.php';
// Pages that draw the full layout print the release, as a served request does.
require_once dirname(__DIR__, 2) . '/app/system/version.php';

$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

register_shutdown_function(static function (): void {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    $code = http_response_code();
    fwrite(STDERR, 'status:' . ($code === false ? 200 : $code) . PHP_EOL);
});

// The configuration a served request reads from configs/config.production.php.
if (!defined('SYSTEM_CONFIG')) {
    define('SYSTEM_CONFIG', (array) $input['config'] + ['database' => ['db' => (string) $input['database']]]);
}
$db = LegacyAppHarness::attach((string) $input['database'], (array) $input['config']);
$_SESSION = (array) $input['session'];
$_GET = (array) $input['query'];
$request = LegacyAppHarness::withPost((array) $input['post'], (string) $input['path'])
    ->withQueryParams($_GET)
    ->withHeader('X-Requested-With', 'XMLHttpRequest');

try {
    $response = (new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class)))->handle($request);
} catch (Throwable $e) {
    // A page that refuses by throwing: the code it set, or the exception's own.
    $code = http_response_code();
    $thrown = $e->getCode() >= 400 && $e->getCode() < 600 ? $e->getCode() : 500;
    http_response_code(is_int($code) && $code !== 200 ? $code : $thrown);
    echo get_class($e) . ': ' . $e->getMessage();
    exit;
}
http_response_code($response->getStatusCode() !== 200 ? $response->getStatusCode() : (http_response_code() ?: 200));
echo (string) $response->getBody();
