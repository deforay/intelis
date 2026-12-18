<?php

namespace App\Middlewares\Api;

use Closure;
use Override;
use App\Services\UsersService;
use App\Utilities\LoggerUtility;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Throwable;

readonly class ApiAuthMiddleware implements MiddlewareInterface
{
    /** @var Closure(): (int|false) the status the page set, as http_response_code() gives it */
    private Closure $pageStatus;

    /** @param ?Closure(): (int|false) $pageStatus tests pass the status a page set */
    public function __construct(private UsersService $usersService, ?Closure $pageStatus = null)
    {
        $this->pageStatus = $pageStatus ?? static fn (): int|false => http_response_code();
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->shouldExcludeFromAuthCheck($request)) {
            // Skip the authentication check if the request is an AJAX request,
            // a CLI request, or if the requested URI is excluded from the
            // authentication check
            return $handler->handle($request);
        }
        $authorization = $request->getHeaderLine('Authorization');
        $token = $this->getTokenFromAuthorizationHeader($authorization);

        $tokenValidation = $this->validateToken($token);

        if (false === $tokenValidation) {
            $response = new Response();
            $response->getBody()->write(json_encode([
                'error' => _translate('Unauthorized Access. Please contact your system administrator.'),
                'timestamp' => time()
            ]));
            return $response->withStatus(401);
        }

        // If the token is valid, proceed to the next middleware
        $response = $handler->handle($request);
        $response = $response->withStatus($this->statusOf($response));

        // A new token goes only into a successful answer: clients read it from
        // there, and one in an error was lost, with the client still on the old.
        // The body is read only when the token needs something: an answer can be
        // tens of megabytes.
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300) {
            $newToken = null;
            try {
                if ($this->usersService->tokenNeedsAttention($token) && !self::saysItFailed($response)) {
                    $newToken = $this->usersService->tokenToSendAfterCall($token);
                }
            } catch (Throwable $e) {
                // The page's work is done: a renewal that failed waits for the next call.
                LoggerUtility::logError('Could not renew an API token', ['error' => $e->getMessage()]);
            }
            if ($newToken !== null) {
                $response = self::withRotatedToken($response, $newToken);
            }
        }

        return $response;
    }

    /**
     * Whether an answer sent as 200 says in its body that it failed. Older pages
     * still answer so, with "status": "failed", and some "Failed".
     */
    private static function saysItFailed(ResponseInterface $response): bool
    {
        $body = json_decode((string) $response->getBody(), true);
        $status = is_array($body) ? ($body['status'] ?? null) : null;
        return is_string($status) && strtolower($status) === 'failed';
    }

    /**
     * The status to answer with: the response's own, or the one the page set with
     * http_response_code(). A legacy page's response is always built as 200, and
     * every answer used to be sent as 200, errors too.
     */
    private function statusOf(ResponseInterface $response): int
    {
        if ($response->getStatusCode() !== 200) {
            return $response->getStatusCode();
        }
        $set = ($this->pageStatus)();
        return is_int($set) && $set >= 100 && $set <= 599 ? $set : 200;
    }

    /**
     * Put a rotated token into an already-built JSON response.
     *
     * InteLIS Mobile reads the top-level `token` key; `new_token` and
     * `token_updated` stay for anything written against the older shape. The body
     * is replaced rather than overwritten in place, because writing a longer JSON
     * over the old stream left the old Content-Length behind and the client cut
     * the payload short. A body that is not a JSON object is left untouched.
     */
    public static function withRotatedToken(ResponseInterface $response, string $newToken): ResponseInterface
    {
        $decoded = json_decode((string) $response->getBody(), true);
        if (!is_array($decoded)) {
            return $response;
        }

        $json = json_encode(self::withRotatedTokenFields($decoded, $newToken));
        if ($json === false) {
            return $response;
        }

        return $response
            ->withBody((new StreamFactory())->createStream($json))
            ->withHeader('Content-Length', (string) strlen($json));
    }

    /**
     * An answer's fields with a rotated token in them, under every key a client
     * reads it from. For a page that builds its answer as an array.
     *
     * @param array<mixed> $answer
     * @return array<mixed>
     */
    public static function withRotatedTokenFields(array $answer, string $newToken): array
    {
        $answer['token'] = $newToken;
        $answer['new_token'] = $newToken;
        $answer['token_updated'] = true;
        return $answer;
    }

    private function getTokenFromAuthorizationHeader(string $authorization): ?string
    {
        if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            return $matches[1];
        }
        return null;
    }

    private function validateToken(?string $token): bool
    {
        if ($token === null || $token === '' || $token === '0') {
            return false;
        }

        return $this->usersService->validateAuthToken($token);
    }

    private function shouldExcludeFromAuthCheck(ServerRequestInterface $request): bool
    {
        // Get the requested URI
        $uri = $request->getUri()->getPath();

        // Clean up the URI
        $uri = preg_replace('/([\/.])\1+/', '$1', $uri);

        $excludedRoutes = [
            '/api/v1.1/health',
            '/api/v1.1/user/login.php',
            '/api/v1.1/version.php',
            '/api/version.php',
            // Add other routes to exclude from the authentication check here
        ];


        // The Interface API has independent per-installation authentication.
        // Never route these credentials through legacy user/STS token handling.
        if ($uri === '/api/v1/interface' || str_starts_with($uri, '/api/v1/interface/')) {
            return true;
        }

        // v2 handlers authenticate their own caller: a user token or a lab token.
        if (str_starts_with($uri, '/api/v2/')) {
            return true;
        }


        if (in_array($uri, $excludedRoutes, true)) {
            return true;
        }

        $input = $request->getParsedBody();
        return $uri === '/api/v1.1/user/save-user-profile.php' && !empty($input['x-api-key']);
    }
}
