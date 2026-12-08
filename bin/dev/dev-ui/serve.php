<?php

/**
 * composer dev-ui: a page on this computer for the privilege data developers
 * maintain by hand. Today it sets the parent of each privilege, the one it
 * needs first, saved to sys/privileges/parents.json. Commit that file to share
 * the change; php bin/setup/update-privileges.php applies it to a database.
 *
 * It listens on 127.0.0.1 only, behind a one-time link, and starts only on a
 * development copy (with the dev packages), never as root. It reads the
 * database and writes nothing but that file.
 *
 * The page is in English only, on purpose: it is a developer tool, left out of
 * the source tarball labs install (.gitattributes), so no lab user sees it.
 *
 * Usage: composer dev-ui [-- --port=8765]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$root = dirname(__DIR__, 3);
$fail = static function (string $message): never {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
};

if (getenv('APPLICATION_ENV') === 'production') {
    $fail('APPLICATION_ENV is production. The dev UI runs on a development copy only.');
}
if (!is_file("$root/vendor/phpunit/phpunit/phpunit")) {
    $fail('The dev packages are not installed (composer install without --no-dev). The dev UI runs on a development copy only.');
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $fail('Run the dev UI as yourself, not as root.');
}

$port = 8765;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--port=(\d{4,5})$/', $arg, $m) && (int) $m[1] >= 1024 && (int) $m[1] <= 65535) {
        $port = (int) $m[1];
    } else {
        $fail("Unknown option: $arg. Usage: composer dev-ui -- --port=8765");
    }
}
$probe = @stream_socket_server("tcp://127.0.0.1:$port");
if ($probe === false) {
    $fail("Port $port is in use. Pick another: composer dev-ui -- --port=8766");
}
fclose($probe);

$token = bin2hex(random_bytes(32));
$env = getenv();
$env['DEVUI_TOKEN'] = $token;
$env['DEVUI_PORT'] = (string) $port;

fwrite(STDOUT, "Dev UI: http://127.0.0.1:$port/?token=$token" . PHP_EOL
    . 'The link works for this run only. Stop with Ctrl+C.' . PHP_EOL . PHP_EOL);
fflush(STDOUT);

$process = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', __DIR__, __DIR__ . '/router.php'],
    [STDIN, STDOUT, STDERR],
    $pipes,
    $root,
    $env
);
if (!is_resource($process)) {
    $fail('Could not start the PHP web server.');
}
exit(proc_close($process));
