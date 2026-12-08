<?php

/**
 * The dev UI's web server router. composer dev-ui runs it with PHP's built-in
 * server; never put it behind Apache or nginx.
 *
 * Every request passes DevUiGuard before anything else runs. The UI reads the
 * database and writes one file only: sys/privileges/parents.json.
 */

declare(strict_types=1);

use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Utilities\PrivilegeParents;
use App\Utilities\PrivilegeTree;

require __DIR__ . '/DevUiGuard.php';

if (PHP_SAPI !== 'cli-server') {
    exit(1);
}

$guard = new DevUiGuard((string) getenv('DEVUI_TOKEN'), (int) getenv('DEVUI_PORT'));
foreach (DevUiGuard::headers() as $header) {
    header($header);
}

$verdict = $guard->decide($_SERVER, $_GET, $_COOKIE);
if ($verdict['action'] === 'deny') {
    http_response_code($verdict['status']);
    header('Content-Type: text/plain; charset=utf-8');
    echo $verdict['message'], "\n";
    return true;
}
if ($verdict['action'] === 'login') {
    setcookie($guard->cookieName(), (string) getenv('DEVUI_TOKEN'), [
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    header('Location: /', true, 303);
    return true;
}

$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = (string) $_SERVER['REQUEST_METHOD'];
$assets = [
    '/app.js' => ['app.js', 'text/javascript; charset=utf-8'],
    '/app.css' => ['app.css', 'text/css; charset=utf-8'],
];

if ($path === '/' && $method === 'GET') {
    header('Content-Type: text/html; charset=utf-8');
    echo str_replace('{{CSRF}}', $guard->csrfToken(), (string) file_get_contents(__DIR__ . '/page.html'));
    return true;
}
if (isset($assets[$path]) && $method === 'GET') {
    header('Content-Type: ' . $assets[$path][1]);
    readfile(__DIR__ . '/' . $assets[$path][0]);
    return true;
}
if (!in_array([$method, $path], [['GET', '/api/privileges'], ['POST', '/api/parents']], true)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    return true;
}

require_once dirname(__DIR__, 3) . '/bootstrap.php';

/** @param array<string, mixed> $body */
$json = static function (int $status, array $body): bool {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    return true;
};

$db = ContainerRegistry::get(DatabaseService::class);
$file = PrivilegeParents::defaultFile();
$rows = $db->rawQuery("SELECT privilege_id, resource_id, privilege_name, display_name, show_mode FROM privileges
                        ORDER BY display_order IS NULL, display_order, privilege_id") ?: [];
$hashOf = static fn(): string => is_file($file) ? hash('sha256', (string) file_get_contents($file)) : '';

$state = static function (array $exceptions, string $fileError = '') use ($db, $rows, $hashOf): array {
    $resources = $db->rawQuery("SELECT resource_id, module, display_name FROM resources ORDER BY module, display_name") ?: [];
    $byResource = [];
    foreach ($rows as $row) {
        $byResource[(string) $row['resource_id']][] = $row;
    }
    $nameOf = array_column($rows, 'privilege_name', 'privilege_id');
    $rule = PrivilegeParents::ruleParents($rows);
    $parents = PrivilegeParents::resolve($rows, $exceptions);
    $out = [];
    foreach ($resources as $resource) {
        $list = $byResource[(string) $resource['resource_id']] ?? [];
        if ($list === []) {
            continue;
        }
        $items = [];
        foreach (PrivilegeTree::order($list, array_filter($parents, fn($p) => $p !== null)) as $p) {
            $id = (int) $p['privilege_id'];
            $page = (string) $p['privilege_name'];
            $items[] = [
                'name' => (string) $p['display_name'],
                'page' => $page,
                'mode' => (string) ($p['show_mode'] ?: 'always'),
                'depth' => $p['depth'],
                'ruleParent' => isset($rule[$id]) ? $nameOf[$rule[$id]] : null,
                'parent' => isset($parents[$id]) ? $nameOf[$parents[$id]] : null,
                'exception' => array_key_exists($page, $exceptions),
                'why' => $exceptions[$page]['why'] ?? '',
            ];
        }
        $out[] = [
            'id' => (string) $resource['resource_id'],
            'name' => (string) $resource['display_name'],
            'module' => (string) $resource['module'],
            'items' => $items,
        ];
    }
    return [
        'resources' => $out,
        'hash' => $hashOf(),
        'file' => PrivilegeParents::RELATIVE_FILE,
        'fileError' => $fileError,
        // The whole file, including entries for pages this database lacks, so a save keeps them.
        'exceptions' => (object) $exceptions,
        'problems' => PrivilegeParents::problems($rows, $exceptions),
    ];
};

if ($method === 'GET') {
    try {
        return $json(200, $state(PrivilegeParents::load($file)));
    } catch (InvalidArgumentException $e) {
        return $json(200, $state([], $e->getMessage()));
    }
}

// POST /api/parents: {"base": "<hash the page loaded>", "exceptions": {...}}
$raw = (string) file_get_contents('php://input', false, null, 0, 524289);
if (strlen($raw) > 524288) {
    return $json(413, ['error' => 'Too much to save at once.']);
}
$body = json_decode($raw, true);
if (!is_array($body) || !is_string($body['base'] ?? null) || !is_array($body['exceptions'] ?? null)) {
    return $json(400, ['error' => 'Send {"base": ..., "exceptions": {...}}.']);
}
try {
    $exceptions = PrivilegeParents::normalize($body['exceptions']);
} catch (InvalidArgumentException $e) {
    return $json(422, ['error' => $e->getMessage()]);
}
try {
    PrivilegeParents::load($file);
} catch (InvalidArgumentException $e) {
    return $json(409, ['error' => PrivilegeParents::RELATIVE_FILE . ' cannot be read, so saving would lose what is in it. '
        . 'Fix it by hand first (look for git conflict markers): ' . $e->getMessage()]);
}
if (!hash_equals($hashOf(), $body['base'])) {
    return $json(409, ['error' => PrivilegeParents::RELATIVE_FILE
        . ' changed after this page loaded, perhaps by a git pull. Reload, then make your changes again.']);
}

// An exception that only repeats the rule is not needed.
$rule = PrivilegeParents::ruleParents($rows);
$nameOf = array_column($rows, 'privilege_name', 'privilege_id');
$needed = [];
foreach ($rows as $row) {
    $page = (string) $row['privilege_name'];
    $ruleId = $rule[(int) $row['privilege_id']] ?? null;
    if (isset($exceptions[$page]) && $exceptions[$page]['parent'] !== ($ruleId === null ? null : $nameOf[$ruleId])) {
        $needed[$page] = true;
    }
}
$known = array_flip(array_map('strval', $nameOf));
foreach (array_keys($exceptions) as $page) {
    // Unknown names stay, so problems() reports them instead of their vanishing.
    if (isset($known[$page]) && !isset($needed[$page])) {
        unset($exceptions[$page]);
    }
}
$problems = PrivilegeParents::problems($rows, $exceptions);
if ($problems !== []) {
    return $json(422, ['error' => 'Nothing was saved.', 'problems' => $problems]);
}

// Written beside the file, then renamed over it, so a failed write never leaves half a file.
// The new file gets this user's usual permissions (umask), as any file they save does.
$temp = dirname($file) . '/.parents-' . bin2hex(random_bytes(8)) . '.tmp';
$text = PrivilegeParents::encode($exceptions);
$handle = @fopen($temp, 'x');
// A full disk can write part of the text: only every byte, flushed and closed, counts.
$written = $handle !== false && fwrite($handle, $text) === strlen($text) && fflush($handle);
if ($handle !== false) {
    $written = fclose($handle) && $written;
}
if (!$written || !rename($temp, $file)) {
    if (is_file($temp)) {
        unlink($temp);
    }
    return $json(500, ['error' => 'Could not write ' . PrivilegeParents::RELATIVE_FILE . '.']);
}
return $json(200, $state($exceptions) + ['saved' => true]);
