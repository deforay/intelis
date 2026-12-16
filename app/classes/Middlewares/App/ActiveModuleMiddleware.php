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
    /** @var Closure(): string[] */
    private readonly Closure $activeTests;

    /** @param (Closure(): string[])|null $activeTests a test replaces the active list */
    public function __construct(?Closure $activeTests = null)
    {
        $this->activeTests = $activeTests ?? static fn(): array => SystemService::getAvailableModules(onlyTests: true);
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();
        $target = $uri->getPath() . ($uri->getQuery() !== '' ? '?' . $uri->getQuery() : '');
        if (!TestModuleUtility::isPathAvailable($target, ($this->activeTests)())) {
            $message = _translate('This test is not available on this system.');
            // Shown in production too, in place of the general "not found" text
            $_SESSION['errorDisplayMessage'] = $message;
            throw new SystemException($message, 404);
        }

        return $handler->handle($request);
    }
}
