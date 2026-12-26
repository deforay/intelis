<?php

declare(strict_types=1);

namespace App\Middlewares\Api;

use Override;
use App\Services\AppPhoneService;
use App\Services\UsersService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Notes each call of InteLIS Mobile for the Phones page. It runs behind ApiAuthMiddleware, so the token is
 * checked. The sign-in goes by the password and notes its own call, once that is right.
 */
final readonly class PhoneSeenMiddleware implements MiddlewareInterface
{
    public function __construct(private UsersService $usersService, private AppPhoneService $phones)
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
                $this->phones->noteCall($request, (string) $user['user_id']);
            }
        }
        return $handler->handle($request);
    }
}
