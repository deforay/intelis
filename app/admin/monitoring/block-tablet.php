<?php

// Blocks or unblocks one tablet with InteLIS Mobile. TabletSeenMiddleware tells the tablet.

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\AppTabletService;
use App\Services\CommonService;
use App\Utilities\JsonUtility;
use App\Utilities\LoggerUtility;

header('Content-Type: application/json');

$answer = static function (int $status, ?string $error = null): never {
    http_response_code($status);
    echo JsonUtility::encodeUtf8Json($error === null ? ['status' => 'success'] : ['status' => 'error', 'error' => $error]);
    exit;
};

/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
if ($request->getMethod() !== 'POST') {
    $answer(405, _translate('Invalid request'));
}
// AclMiddleware lets AJAX requests through, so the privilege is checked here.
if (!_isAllowed('/admin/monitoring/block-tablet.php')) {
    $answer(403, _translate('You do not have permission to perform this action.'));
}

$post = (array) $request->getParsedBody();
$deviceId = $post['deviceId'] ?? null;
$block = $post['block'] ?? null;
if (!is_string($deviceId) || !in_array($block, ['yes', 'no'], true)) {
    $answer(400, _translate('Invalid request'));
}

try {
    if (!ContainerRegistry::get(AppTabletService::class)->setBlocked($deviceId, $block === 'yes')) {
        $answer(404, _translate('Tablet not found'));
    }
    ContainerRegistry::get(CommonService::class)->activityLog(
        $block === 'yes' ? 'block-tablet' : 'unblock-tablet',
        ($_SESSION['userName'] ?? '') . ($block === 'yes' ? ' blocked' : ' unblocked') . ' the tablet ' . $deviceId,
        'tablets'
    );
} catch (Throwable $e) {
    LoggerUtility::logError('Could not block or unblock a tablet: ' . $e->getMessage(), ['deviceId' => $deviceId]);
    $answer(500, _translate('Could not save the change. Try again.'));
}
$answer(200);
