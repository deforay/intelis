<?php

namespace App\Utilities;

use ReflectionClass;
use ReflectionNamedType;

/**
 * Which classes the DI container can build on its own (app/system/di.php).
 *
 * The container registers every class under app/classes and, in production,
 * compiles them all up front. One whose constructor needs a value it cannot
 * guess -- a string, a number, an array, an untyped parameter, with no default --
 * failed that compilation, and every page and API call with it. Such a class is
 * made with `new` by its callers and is left out of the container.
 */
final class AutowireCheck
{
    /**
     * Classes left out on purpose. bin/build/check-di.php fails on any other one,
     * so a class callers get from the container that gains such an argument is
     * caught in CI, not on the page that asks for it.
     */
    public const LEFT_OUT = [
        \App\Interop\Dhis2::class,
        \App\Interop\Fhir::class,
        \App\Utilities\ImageResizeUtility::class,
        // Built per sync run with a query callable
        \App\Utilities\ResultSyncBatch::class,
        // Made by SyncConsole for one wait, or one run through records
        \App\Utilities\SyncConsoleWait::class,
        \App\Utilities\SyncConsoleProgress::class,
        // Made by a result print page with its module's table and columns
        \App\Services\ResultPrintRecorder::class,
        // Made with the mail server its caller reads (result emails, support form)
        \App\Services\MailService::class,
        // Made with `new` from a folder or a caller map (ACL)
        \App\Utilities\PageCallerScanner::class,
        \App\Services\PageAccessRule::class,
        // Defined by hand in app/system/di.php with the debug flag
        \App\ErrorHandlers\ErrorResponseGenerator::class,
        // Made with `new` in public/index.php with the page's Content Security Policy
        \App\Middlewares\SecurityHeadersMiddleware::class,
        // Made by TaskRunRecords::inVar() for var/, or a test folder
        \App\Utilities\TaskRunRecords::class,
        // Made by CustomTestAnalyzerImport from one Custom Test's settings
        \App\Services\CustomTestAnalyzerSetup::class,
        // A value: each report makes its own with `new`
        \App\Helpers\Pdf\PrintDocument::class,
    ];

    /**
     * Interfaces code gets from the container. Each needs a binding in
     * app/system/di.php: autowiring cannot build an interface, and a report
     * whose PdfRenderer or PdfJoiner is missing would print nothing.
     */
    public const BOUND_INTERFACES = [
        \App\Contracts\InterfaceApi\InterfaceInstallationRepositoryInterface::class,
        \App\Helpers\Pdf\PdfJoiner::class,
        \App\Helpers\Pdf\PdfRenderer::class,
    ];

    /**
     * @return list<string> the BOUND_INTERFACES $container has no binding for
     */
    public static function unboundInterfaces(\Psr\Container\ContainerInterface $container): array
    {
        return array_values(array_filter(
            self::BOUND_INTERFACES,
            static fn(string $interface): bool => !$container->has($interface)
        ));
    }

    /**
     * @param list<string> $leftOut
     * @return list<string> those AutowireCheck::LEFT_OUT does not name
     */
    public static function unexpected(array $leftOut): array
    {
        return array_values(array_diff($leftOut, self::LEFT_OUT));
    }

    /** @param ReflectionClass<object> $reflection */
    public static function needsUnguessableArgument(ReflectionClass $reflection): bool
    {
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isDefaultValueAvailable() || $parameter->isVariadic()) {
                continue;
            }
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                return true;
            }
        }
        return false;
    }
}
