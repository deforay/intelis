<?php

// app/system/di.php
use App\Contracts\InterfaceApi\InterfaceInstallationRepositoryInterface;
use App\ErrorHandlers\ErrorResponseGenerator;
use App\Helpers\Pdf\MpdfJoiner;
use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\Pdf\PdfJoiner;
use App\Helpers\Pdf\PdfRenderer;
use App\Exceptions\SystemException;
use App\Factories\DatabaseFactory;
use App\Registries\ContainerRegistry;
use App\Repositories\InterfaceApi\MySqlInterfaceInstallationRepository;
use App\Services\DatabaseService;
use App\Utilities\AutowireCheck;
use DI\ContainerBuilder;

use function DI\autowire;
use function DI\create;
use function DI\factory;
use function DI\get;

try {
    // Load configuration
    $configFile = ROOT_PATH . "/configs/config." . APPLICATION_ENV . ".php";
    if (!file_exists($configFile)) {
        $configFile = ROOT_PATH . "/configs/config.production.php";
    }

    // Load configuration directly using PHP's include
    $systemConfig = include $configFile;

    // Detect if debug mode is enabled
    $debugMode = $systemConfig['system']['debug_mode'] ?? false;
} catch (Exception $e) {
    throw new SystemException("Error loading configuration file: Please ensure the config file is present", 500, $e);
}

// The container is built with autowiring and no compilation: each class is made
// the first time a request asks for it, from its constructor. A request uses a few
// dozen classes, which costs about a millisecond.
//
// It used to register every class under app/classes and compile them into
// var/cache/CompiledContainer.php. The registering ran on every request, compiled or
// not, and loaded all of app/classes to do it (12 ms with OPcache on a fast machine,
// several times that on a lab server). And a class that could not be compiled took
// every page down. The APCu definition cache is not used either: without
// compilation it would keep a class's constructor across an update that changed it.
// The `cache_di` setting is no longer read.
//
// bin/build/check-di.php sets INTELIS_DI_COMPILE_CHECK to register and compile every
// class here anyway, into a throwaway directory, so a class the container cannot
// build fails in CI instead of on the page that uses it.
$compileCheck = getenv('INTELIS_DI_COMPILE_CHECK') === '1';

// Classes left out of the compile check; bin/build/check-di.php fails on any that
// AutowireCheck::LEFT_OUT does not name.
$leftOutOfContainer = [];

$builder = new ContainerBuilder();
$builder->useAutowiring(true);

if ($compileCheck) {
    if (!is_dir(CACHE_PATH)) {
        mkdir(CACHE_PATH, 0777, true);
    }
    $builder->enableCompilation(CACHE_PATH);

    $classesDir = APPLICATION_PATH . '/classes';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($classesDir));
    $regex = new RegexIterator($iterator, '/^.+\.php$/i', RecursiveRegexIterator::GET_MATCH);

    foreach ($regex as $file) {
        $relativePath = str_replace($classesDir . '/', '', $file[0]);
        $className = 'App\\' . str_replace(['/', '.php'], ['\\', ''], $relativePath);

        if (!class_exists($className)) {
            continue;
        }
        $reflection = new ReflectionClass($className);

        // Exceptions are thrown with explicit arguments, and interfaces, traits and
        // abstract classes are never made by the container.
        if ($reflection->isSubclassOf(Throwable::class) || !$reflection->isInstantiable()) {
            continue;
        }
        // A constructor needing a value the container cannot guess (a string, a
        // number, an array, no type, with no default) cannot be autowired. Such a
        // class is made with `new` by its callers.
        if (AutowireCheck::needsUnguessableArgument($reflection)) {
            $leftOutOfContainer[] = $className;
            continue;
        }
        $builder->addDefinitions([$className => autowire()]);
    }
}

// Configuration and DB
$builder->addDefinitions([
    'applicationConfig' => $systemConfig,
    'db' => factory(DatabaseFactory::class),
    DatabaseService::class => get('db')
]);

// Services
$builder->addDefinitions([
    InterfaceInstallationRepositoryInterface::class => get(MySqlInterfaceInstallationRepository::class),
]);

// Utilities, Helpers and Other Classes
$builder->addDefinitions([
    ErrorResponseGenerator::class => create(ErrorResponseGenerator::class)
        ->constructor($debugMode),
    // The library that prints reports. A report builds HTML and never names it.
    PdfRenderer::class => get(MpdfRenderer::class),
    PdfJoiner::class => get(MpdfJoiner::class),
]);

$container = $builder->build();

// Putting $container into a singleton registry for access across the application
ContainerRegistry::setContainer($container);
