#!/usr/bin/env php
<?php

// Test Apache config and reload gracefully. Skips the reload if `apachectl -t`
// fails (so a broken config doesn't take the site down on deploy).

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

if (PHP_SAPI !== 'cli') {
    exit(0);
}

use Symfony\Component\Process\Process;

// --- helpers ---
function run(string $cmd): array
{
    $process = Process::fromShellCommandline($cmd);
    $process->setTimeout(null);
    $process->run();

    $out = $process->getOutput();
    $err = $process->getErrorOutput();

    return [
        $process->getExitCode() ?? 1,
        $out !== '' ? $out : $err,
        $err,
    ];
}
function ok(string $cmd): bool
{
    return run($cmd)[0] === 0;
}
/**
 * The PHP-FPM branches Apache hands requests to: enabled php<ver>-fpm confs and
 * sites that name a php-fpm socket themselves.
 *
 * @return list<string>
 */
function fpm_branches(): array
{
    $branches = [];
    foreach ((array) glob('/etc/apache2/conf-enabled/php*-fpm.conf') as $conf) {
        if (preg_match('/php([0-9]+\.[0-9]+)-fpm\.conf$/', (string) $conf, $m) === 1) {
            $branches[] = $m[1];
        }
    }
    // A site's own SetHandler, ProxyPass or ProxyPassMatch to a php-fpm
    // socket. The unversioned php-fpm.sock counts as the branch it points to.
    $directive = '~^\s*(?:SetHandler|ProxyPass|ProxyPassMatch)\s.*unix:((?:/var)?/run/php/php[0-9.]*-?fpm\.sock)(?:[|"\s\\\\]|$)~i';
    foreach ((array) glob('/etc/apache2/sites-enabled/*.conf') as $site) {
        foreach ((array) @file((string) $site) as $line) {
            if (preg_match($directive, (string) $line, $m) !== 1) {
                continue;
            }
            $target = realpath($m[1]);
            $name = basename($target !== false ? $target : $m[1]);
            if (preg_match('/^php([0-9]+\.[0-9]+)-fpm\.sock$/', $name, $v) === 1) {
                $branches[] = $v[1];
            }
        }
    }
    return array_values(array_unique($branches));
}
function is_root(): bool
{
    return function_exists('posix_geteuid') ? posix_geteuid() === 0 : false;
}

$ts = date('Y-m-d H:i:s');
echo "🔁 [$ts] Reloading Apache gracefully... ";

// 1) Preflight: config must be valid, else skip
$testCmds = PHP_OS_FAMILY === 'Darwin'
    ? ['apachectl -t']
    : ['apache2ctl -t', 'apachectl -t'];

$cfgOk = false;
foreach ($testCmds as $t) {
    if (ok($t)) {
        $cfgOk = true;
        break;
    }
}
if (!$cfgOk) {
    echo "⚠️  config test failed; fix 'apachectl -t' first. Skipping reload.\n";
    exit(0);
}

// 2) Build attempts based on OS + privilege
$cmds = (PHP_OS_FAMILY === 'Darwin')
    ? ['apachectl -k graceful', 'apachectl graceful', 'brew services restart httpd']
    : (is_root()
        // root: systemctl/service are allowed
        ? [
            'apache2ctl -k graceful',
            'apache2ctl graceful',
            'systemctl --no-pager --quiet reload apache2',
            'service apache2 reload',
            'systemctl --no-pager --quiet reload httpd',
            'service httpd reload',
        ]
        // non-root: avoid noisy systemctl/service calls that will require auth
        : [
            'apache2ctl -k graceful',
            'apache2ctl graceful',
        ]
    );

// 3) Try in order. Under PHP-FPM the PHP workers and their OPcache live in
// php-fpm, which an Apache reload leaves as it was, so root reloads the php-fpm
// branches Apache hands requests to. Under mod_php nothing else is reloaded.
foreach ($cmds as $c) {
    if (ok($c)) {
        echo "✅ done ($c)\n";
        if (PHP_OS_FAMILY === 'Linux' && is_root() && glob('/etc/apache2/mods-enabled/php*.load') === []) {
            foreach (fpm_branches() as $ver) {
                $unit = "php{$ver}-fpm";
                echo ok('systemctl --no-pager --quiet reload ' . escapeshellarg($unit))
                    ? "✅ reloaded {$unit}\n"
                    : "⚠️  could not reload {$unit}\n";
            }
        }
        exit(0);
    }
}

// 4) Last resort: if you want, you can allow sudo-no-prompt. Commented by default.
// $sudoCmds = ['sudo -n systemctl reload apache2', 'sudo -n systemctl reload httpd'];
// foreach ($sudoCmds as $c) { if (ok($c)) { echo "✅ done ($c)\n"; exit(0); } }

echo "⚠️  could not reload Apache (insufficient privileges or no supported command)\n";
exit(0);
