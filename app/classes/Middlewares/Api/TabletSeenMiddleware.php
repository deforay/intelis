<?php

declare(strict_types=1);

namespace App\Middlewares\Api;

use Override;
use App\Services\AppTabletService;
use App\Services\UsersService;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;

/**
 * Notes each call of InteLIS Mobile for the Tablets page, and answers a blocked tablet. It runs behind ApiAuthMiddleware, so the token is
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
                $isBlocked = $this->tablets->noteCall($request, (string) $user['user_id']);
                if ($isBlocked && !self::sendsSamples($request)) {
                    return self::blocked();
                }
            }
        }
        return $handler->handle($request);
    }

    /**
     * A blocked tablet still sends the samples it holds, so that no request is lost.
     * Older apps send COVID-19 samples to add-request.php.
     */
    private static function sendsSamples(ServerRequestInterface $request): bool
    {
        return preg_match('#^/api/v1\.1/[a-z0-9-]+/(save|add)-request\.php$#D', $request->getUri()->getPath()) === 1;
    }

    /** The app signs out and removes the patients when it reads deviceBlocked. */
    private static function blocked(): ResponseInterface
    {
        $response = new Response(403);
        $response->getBody()->write(JsonUtility::encodeUtf8Json([
            'status' => 'failed',
            'deviceBlocked' => true,
            'message' => AppTabletService::blockedMessage(),
            'timestamp' => time(),
            'transactionId' => MiscUtility::generateULID(),
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
