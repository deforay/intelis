<?php

declare(strict_types=1);

namespace App\Middlewares\App;

use Closure;
use Override;
use App\Services\SystemService;
use App\Exceptions\SystemException;
use App\Utilities\TestModuleUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Answers 404 for a page of a test that is off: off in the config, or off
 * for the session because it has no request form for this country (see
 * login-process.php). The menu hides such a test, so this stops a typed or
 * bookmarked address. It reads only the active list, never the disk.
 */
final class ActiveModuleMiddleware implements MiddlewareInterface
{
    /**
     * Pages in one test's folder that other tests use. Each one is allowed
     * while its own test is off.
     */
    private const array SHARED_PAGES = [
        // The Burkina Faso VL request and result forms load provinces and districts from here.
        '/covid-19/requests/get-province-district-list.php',
        // The CD4 and TB email-results pages link to the result email settings.
        '/vl/result-mail/test-result-email-config.php',
        '/vl/result-mail/edit-test-result-email-config.php',
        '/vl/result-mail/edit-test-result-email-config-helper.php',
        '/vl/result-mail/get-result-email-config-details.php',
        // The CD4 request list sends and receives through VL's FHIR pages.
        '/vl/interop/fhir/vl-receive.php',
        '/vl/interop/fhir/vl-send.php',
    ];

    /** @var Closure(): string[] */
    private readonly Closure $activeTests;

    /** @param (Closure(): string[])|null $activeTests a test replaces the active list */
    public function __construct(?Closure $activeTests = null)
    {
        $this->activeTests = $activeTests ?? static fn(): array => SystemService::getActiveModules(onlyTests: true);
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $rawPath = $request->getUri()->getPath();
        $path = TestModuleUtility::normalizePath($rawPath);
        $module = TestModuleUtility::moduleForPath($rawPath);

        if (
            $module !== null
            && !in_array($path, self::SHARED_PAGES, true)
            && !in_array($module, ($this->activeTests)(), true)
        ) {
            $message = _translate('This test is not available on this system.');
            // Shown in production too, in place of the general "not found" text
            $_SESSION['errorDisplayMessage'] = $message;
            throw new SystemException($message, 404);
        }

        return $handler->handle($request);
    }
}
