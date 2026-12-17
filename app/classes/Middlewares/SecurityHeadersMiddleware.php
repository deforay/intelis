<?php

declare(strict_types=1);

namespace App\Middlewares;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The Content Security Policy and the other security headers, on every response
 * the web app sends. It runs outside ErrorHandlerMiddleware, so an error page,
 * which can show text the request carried, gets them as well.
 */
final readonly class SecurityHeadersMiddleware implements MiddlewareInterface
{
    public function __construct(private string $contentSecurityPolicy)
    {
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)
            ->withAddedHeader('Content-Security-Policy', $this->contentSecurityPolicy)
            ->withAddedHeader('X-Frame-Options', 'SAMEORIGIN')
            ->withAddedHeader('X-Content-Type-Options', 'nosniff');
    }
}
