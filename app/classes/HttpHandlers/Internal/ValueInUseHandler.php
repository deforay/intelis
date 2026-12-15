<?php

declare(strict_types=1);

namespace App\HttpHandlers\Internal;

use Throwable;
use App\Http\ApiV2Response;
use App\Utilities\LoggerUtility;
use App\Services\ValueInUseService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * POST /internal/value-in-use
 *
 * Tells an add or edit form whether a code or a name it was given is already
 * held by another record. Replaces the old includes/ duplicate check, which
 * read any table and column the browser named.
 *
 * Body (form fields):
 *   check      one of ValueInUseService::CHECKS
 *   value      what was typed
 *   excludeId  optional: the key of the record being edited
 *   scope      the scope value, for a check that has one
 *
 * 200 {"data": {"inUse": true|false}}
 * 400 unknown check, or a scoped check without its scope
 * 403 the user may open none of the check's pages, or must change their
 *     password first and asks for anything but their profile email
 */
final readonly class ValueInUseHandler
{
    public function __construct(private ValueInUseService $values)
    {
    }

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];

        $check = self::field($body, 'check');
        $scope = self::field($body, 'scope');

        if (!ValueInUseService::exists($check)) {
            return ApiV2Response::error('invalid_request', _translate('Unknown check.'), 400);
        }
        if ($scope === '' && isset(ValueInUseService::CHECKS[$check]['scope'])) {
            return ApiV2Response::error('invalid_request', _translate('This check needs a scope.'), 400);
        }
        // A user who must change their password may use edit-profile.php only
        $mustChangePassword = (int) ($_SESSION['forcePasswordReset'] ?? 0) === 1;
        if (($mustChangePassword && $check !== 'my-profile.email') || !ValueInUseService::mayRun($check, $scope)) {
            return ApiV2Response::error(
                'forbidden',
                _translate('You do not have permission to perform this action.'),
                403
            );
        }

        try {
            $value = self::field($body, 'value');
            $inUse = $this->values->isInUse($check, $value, self::field($body, 'excludeId'), $scope);
        } catch (\InvalidArgumentException $e) {
            return ApiV2Response::error('invalid_request', $e->getMessage(), 400);
        } catch (Throwable $e) {
            LoggerUtility::logError('value-in-use: ' . $e->getMessage(), [
                'check' => $check,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return ApiV2Response::error('server_error', _translate('The check could not be done.'), 500);
        }

        return ApiV2Response::success(['inUse' => $inUse]);
    }

    /**
     * A body field as a string, empty when missing or not a scalar. Sanitized as the
     * saves sanitize what they store, so the value compares with the saved one.
     *
     * @param array<array-key, mixed> $body
     */
    private static function field(array $body, string $name): string
    {
        $value = $body[$name] ?? '';
        return is_scalar($value) ? trim((string) _sanitizeInput((string) $value)) : '';
    }
}
