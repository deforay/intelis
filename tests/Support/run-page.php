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
use Slim\Psr7\Headers;
use Slim\Psr7\Request;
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
// A test may hand a page a configs folder of its own, for a page that saves the
// configuration file. Such a page must never change the repository's configs/.
if ((string) getenv('INTELIS_PAGE_TEST_CONFIG_PATH') !== '') {
    define('CONFIG_PATH', (string) getenv('INTELIS_PAGE_TEST_CONFIG_PATH'));
    define('APPLICATION_ENV', 'testing');
}
// bootstrap.php sets it for a served request. Here it is a folder of the test run.
if (!defined('UPLOAD_PATH')) {
    define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
}
$db = LegacyAppHarness::attach((string) $input['database'], (array) $input['config']);
$_SESSION = (array) $input['session'];
$_GET = (array) $input['query'];
$request = LegacyAppHarness::withPost((array) $input['post'], (string) $input['path'])
    ->withQueryParams($_GET)
    ->withHeader('X-Requested-With', 'XMLHttpRequest');
if (!empty($input['unreadableBody'])) {
    // The same request, but reading its parsed body throws.
    $request = new class (
        $request->getMethod(),
        $request->getUri(),
        new Headers($request->getHeaders()),
        $request->getCookieParams(),
        $request->getServerParams(),
        $request->getBody()
    ) extends Request {
        #[\Override]
        public function getParsedBody(): never
        {
            throw new RuntimeException('The request body could not be read.');
        }
    };
}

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
