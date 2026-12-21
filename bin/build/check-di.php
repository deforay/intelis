<?php

declare(strict_types=1);

// Register and compile every class under app/classes in a throwaway directory, so
// a class the container cannot build -- e.g. a service whose constructor has an
// argument the container cannot guess -- fails here instead of on the page that
// uses it.
//
// Production does not compile the container: it makes each class the first time a
// request asks for it (see app/system/di.php). So nothing there checks every class
// ahead of time, and this harness does. INTELIS_DI_COMPILE_CHECK tells di.php to
// register and compile them all; the output goes to a fresh directory each run,
// because PHP-DI reuses an existing CompiledContainer.php as-is.
//
// Run: composer check-di   (or: php bin/build/check-di.php)
// Exit 0 on a clean compile, 1 on failure.

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

define('APPLICATION_ENV', getenv('APPLICATION_ENV') ?: 'production');
define('ROOT_PATH', dirname(__DIR__, 2));
define('APPLICATION_PATH', ROOT_PATH . '/app');

$compileDir = sys_get_temp_dir() . '/intelis-di-check-' . getmypid();
if (!is_dir($compileDir) && !mkdir($compileDir, 0777, true) && !is_dir($compileDir)) {
    fwrite(STDERR, "check-di: could not create temp compile dir: {$compileDir}\n");
    exit(1);
}
define('CACHE_PATH', $compileDir);

require ROOT_PATH . '/vendor/autoload.php';

// Force di.php to enable compilation even though we are on the CLI.
putenv('INTELIS_DI_COMPILE_CHECK=1');

$cleanup = static function () use ($compileDir): void {
    foreach (glob($compileDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($compileDir);
};

try {
    // Building the container with compilation on resolves every definition to
    // code without instantiating services (factories stay lazy), so no database
    // or runtime environment is required.
    require ROOT_PATH . '/app/system/di.php';
    $cleanup();

    // di.php leaves out a class it cannot build rather than fail the compile.
    // One not named as left out on purpose is probably got from the container
    // somewhere, and would fail there: give its new argument a default, or make
    // it with `new` and add it to AutowireCheck::LEFT_OUT.
    $unexpected = \App\Utilities\AutowireCheck::unexpected($leftOutOfContainer);
    if ($unexpected !== []) {
        fwrite(
            STDERR,
            "check-di: the DI container cannot build these classes:\n  "
                . implode("\n  ", $unexpected)
                . "\n\nGive the constructor argument a default, or, if callers make the class with `new`,"
                . "\nadd it to App\\Utilities\\AutowireCheck::LEFT_OUT.\n"
        );
        exit(1);
    }
    $unbound = \App\Utilities\AutowireCheck::unboundInterfaces(\App\Registries\ContainerRegistry::getContainer());
    if ($unbound !== []) {
        fwrite(
            STDERR,
            "check-di: app/system/di.php binds no class to these interfaces:\n  " . implode("\n  ", $unbound) . "\n"
        );
        exit(1);
    }
    fwrite(STDOUT, "check-di: DI container compiled cleanly.\n");
    exit(0);
} catch (\Throwable $e) {
    $cleanup();
    fwrite(
        STDERR,
        "check-di: DI container failed to compile.\n\n"
            . get_class($e) . ': ' . $e->getMessage() . "\n"
    );
    exit(1);
}
