<?php

declare(strict_types=1);

namespace App\Middlewares\App;

use Override;
use App\Http\ApiV2Response;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The gate in front of every /internal route: the endpoints this
 * application's own pages call, which no other client may call.
 *
 * A request passes only when all of these hold:
 *   - a user is signed in (the session, never a token or an API key)
 *   - it comes from a page of this site: Origin, or else Referer, has this host
 *   - it carries the session's CSRF token, whatever csrf_enforce says
 *
 * What a signed-in user may then do is each route's own decision: the ACL
 * middleware leaves /internal alone, so every handler checks the privilege
 * it needs before it does anything.
 */
final class InternalRequestGuardMiddleware implements MiddlewareInterface
{
    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (empty($_SESSION['userId'])) {
            return ApiV2Response::error('session_expired', _translate('Your session has expired. Please sign in again.'), 401);
        }

        if (!CommonService::isSameOriginRequest($request)) {
            return $this->refuse($request, 'cross_origin');
        }

        $token = $request->getHeaderLine('X-CSRF-Token');
        $expected = $_SESSION['csrf_token'] ?? '';
        if ($token === '' || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)) {
            return $this->refuse($request, 'csrf');
        }

        return $handler->handle($request);
    }

    private function refuse(ServerRequestInterface $request, string $reason): ResponseInterface
    {
        LoggerUtility::logWarning('Internal request refused', [
            'reason' => $reason,
            'path' => $request->getUri()->getPath(),
            'user' => $_SESSION['userId'] ?? null,
            'origin' => $request->getHeaderLine('Origin'),
            'referer' => $request->getHeaderLine('Referer'),
            'ip' => CommonService::getClientIpAddress($request),
        ]);

        return ApiV2Response::error(
            'forbidden',
            _translate('You do not have permission to perform this action.'),
            403
        );
    }
}
