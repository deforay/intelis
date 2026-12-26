<?php

declare(strict_types=1);

namespace App\Middlewares\Api;

use Override;
use App\Services\AppTabletService;
use App\Services\UsersService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Notes each call of InteLIS Mobile for the Tablets page. It runs behind ApiAuthMiddleware, so the token is
 * checked. The sign-in goes by the password and notes its own call, once that is right.
 */
final readonly class TabletSeenMiddleware implements MiddlewareInterface
{
    public function __construct(private UsersService $usersService, private AppTabletService $tablets)
    {
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (
            $request->getHeaderLine('deviceId') !== ''
            && !str_ends_with($request->getUri()->getPath(), '/user/login.php')
            && preg_match('/^Bearer\s+(.+)$/i', $request->getHeaderLine('Authorization'), $matches) === 1
        ) {
            $user = $this->usersService->findUserByApiToken($matches[1]);
            if ($user !== null) {
                $this->tablets->noteCall($request, (string) $user['user_id']);
            }
        }
        return $handler->handle($request);
    }
}
