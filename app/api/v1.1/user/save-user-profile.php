<?php

use Slim\Psr7\Request;
use Slim\Psr7\UploadedFile;
use App\Services\ApiService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\ImageResizeUtility;
use App\Middlewares\Api\ApiAuthMiddleware;

try {


    ini_set('memory_limit', -1);
    set_time_limit(0);
    ini_set('max_execution_time', 20000);

    $data = [];

    /** @var DatabaseService $db */
    $db = ContainerRegistry::get(DatabaseService::class);

    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);

    /** @var UsersService $usersService */
    $usersService = ContainerRegistry::get(UsersService::class);

    /** @var FacilitiesService $facilitiesService */
    $facilitiesService = ContainerRegistry::get(FacilitiesService::class);

    /** @var ApiService $apiService */
    $apiService = ContainerRegistry::get(ApiService::class);

    /** @var Request $request */
    $request = AppRegistry::get('request');

    $origJson = $apiService->getJsonFromRequest($request);

    $transactionId = MiscUtility::generateULID();

    $uploadedFiles = $request->getUploadedFiles();
    $sanitizedSignFile = isset($uploadedFiles['sign']) ? _sanitizeFiles($uploadedFiles['sign'], ['png', 'jpg', 'jpeg', 'gif']) : null;

    $authToken = ApiService::extractBearerToken($request);
    $user = $usersService->findUserByApiToken($authToken);
    if ($_REQUEST !== [] && !empty($_REQUEST['post']) && JsonUtility::isJSON($_REQUEST['post'])) {
        $input = _sanitizeInput($_REQUEST);
        $input['post'] = json_decode((string) $input['post'], true);
    } elseif (!empty($origJson) && JsonUtility::isJSON($origJson)) {
        $input = _sanitizeInput($request->getParsedBody());
    } else {
        throw new SystemException("2 Invalid request. Please check your request parameters.");
    }
    $apiKey = empty($input['x-api-key']) ? null : $input['x-api-key'];

    if ((empty($input['post']) || $input['post'] === false) && empty($user)) {
        throw new SystemException("3 Invalid request. Please check your request parameters.");
    } elseif (!empty($user)) {
        $post = $input;
    } else {
        $post = $input['post'];
    }

    if (JsonUtility::isJSON($post)) {
        $post = json_decode((string) $post, true);
    }
    $post['loginId'] ??= null;
    $post['role'] ??= null;
    $post['hashAlgorithm'] ??= 'phb';

    if (!isset($user)) {
        if (!$apiKey) {
            throw new SystemException(_translate("Please check your request parameters."));
        }
        $userId = $post['userId'] ?? null;
        if (MiscUtility::isBase64($userId)) {
            $userId = base64_decode((string) $userId);
        }
    } else {
        $userId = empty($post['userId']) ? null : $post['userId'];
    }

    $aRow = null;
    if (!empty($userId) || !empty($post['email'])) {
        if (!empty($userId)) {
            $db->whereEq("user_id", $userId);
        } elseif (!empty($post['email'])) {
            $db->whereEq("email", $post['email']);
        }
        $aRow = $db->getOne("user_details");
    }

    $data = [
        // A user found by email keeps its id.
        'user_id' => $aRow['user_id'] ?? (empty($userId) ? MiscUtility::generateUUID() : $userId),
        'user_name' => $post['userName'] ?? null,
        'email' => $post['email'] ?? null,
        'interface_user_name' => empty($post['interfaceUserName']) ? null : json_encode(array_map('trim', explode(",", (string) $post['interfaceUserName']))),
        'phone_number' => $post['phoneNo'] ?? null,
        'updated_datetime' => DateUtility::getCurrentDateTime()
    ];

    // A facility's contact is the STS's, which sends it to every lab. Nobody adds
    // or changes one here but the contact, signed in with their own token.
    if (
        (string) $data['user_id'] !== (string) ($user['user_id'] ?? '')
        && $usersService->isFacilityContact((string) $data['user_id'])
    ) {
        throw new SystemException("The user is a facility's contact person, so only the STS can change it");
    }

    // Any x-api-key reaches this route, so it changes no user whose ID can be worked
    // out, and takes no malformed ID.
    if (
        (string) $data['user_id'] !== (string) ($user['user_id'] ?? '')
        && !UsersService::labMaySendUserId((string) $data['user_id'], null)
    ) {
        throw new SystemException("The userId is not valid, or only its lab can change this user");
    }

    if (!empty($post['password'])) {
        $data['password'] = $usersService->passwordHash($post['password']);
    }
    if (!empty($post['role'])) {
        $data['role_id'] = $post['role'];
    }
    if (!empty($post['loginId'])) {
        $data['login_id'] = $post['loginId'];
    }

    if ($sanitizedSignFile instanceof UploadedFile && $sanitizedSignFile->getError() === UPLOAD_ERR_OK && $sanitizedSignFile->getSize() > 0) {
        $signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";
        MiscUtility::makeDirectory($signatureImagePath);

        $extension = MiscUtility::getFileExtension($sanitizedSignFile->getClientFilename());

        $imageName = "usign-" . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $data['user_id']) . "." . $extension;

        $signatureImagePath = realpath($signatureImagePath) . DIRECTORY_SEPARATOR . $imageName;

        // Move the uploaded file to the desired location
        $sanitizedSignFile->moveTo($signatureImagePath);

        // Resize the image
        $resizeObj = new ImageResizeUtility($signatureImagePath);
        $resizeObj->resizeToWidth(250);
        $resizeObj->save($signatureImagePath);

        $data['user_signature'] = basename($signatureImagePath);
    } elseif (!empty($post['signature_image_content']) && !empty($post['signature_image_filename'])) {
        // Accept base64 signatures as a fallback because some remote multipart
        // requests reach the cloud instance without a usable uploaded file part.
        $signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";
        MiscUtility::makeDirectory($signatureImagePath);

        // Never trust the client filename: it picked the name and extension of a
        // file written into a web-served folder, and an invalid upload was left
        // behind. Build the name server-side and stage it until it validates.
        $extension = MiscUtility::getFileExtension((string) $post['signature_image_filename']);
        $bytes = base64_decode((string) $post['signature_image_content'], true);
        if (in_array($extension, ['png', 'jpg', 'jpeg', 'gif'], true) && !empty($bytes)) {
            $imageName = "usign-" . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $data['user_id']) . "." . $extension;
            $signatureImagePath = realpath($signatureImagePath) . DIRECTORY_SEPARATOR . $imageName;
            $stagedPath = $signatureImagePath . '.incoming';
            file_put_contents($stagedPath, $bytes);

            if (MiscUtility::isImageValid($stagedPath) && rename($stagedPath, $signatureImagePath)) {
                $resizeObj = new ImageResizeUtility($signatureImagePath);
                $resizeObj->resizeToWidth(250);
                $resizeObj->save($signatureImagePath);
                $data['user_signature'] = basename($signatureImagePath);
            } else {
                MiscUtility::deleteFile($stagedPath);
            }
        }
    }
    $id = false;
    $data = MiscUtility::arrayEmptyStringsToNull($data);

    foreach (['login_id', 'role_id', 'password'] as $unsetKey) {
        unset($data[$unsetKey]);
    }

    if (isset($aRow['user_id']) && !empty($aRow['user_id']) && $aRow['user_id'] != "") {
        unset($data['status']);
        $db->whereEq('user_id', $aRow['user_id']);
        $id = $db->update("user_details", $data);
    } else {
        // A new user arrives inactive whatever the request says, as on
        // /api/v2/user/profile: this route accepts any x-api-key.
        $data['status'] = 'inactive';
        $id = $db->insert("user_details", $data);
    }

    if ($id != false) {
        $payload = [
            'status' => 'success',
            'timestamp' => time(),
        ];
        if (!empty($user)) {
            // This route can skip the API middleware, so it takes the middleware's
            // token steps itself: renew a token that is due, send it again, or
            // confirm a renewed one is in use from here.
            $newToken = $usersService->tokenToSendAfterCall($authToken);
            if ($newToken !== null) {
                $payload = ApiAuthMiddleware::withRotatedTokenFields($payload, $newToken);
            }
        }
    } else {
        $payload = [
            'status' => 'failed',
            'message' => _translate("Something went wrong. Please try again later."),
            'timestamp' => time(),
            'transactionId' => $transactionId,
        ];
    }

    $payload = JsonUtility::encodeUtf8Json($payload);
} catch (Throwable $exc) {
    $payload = [
        'status' => 'failed',
        'timestamp' => time(),
        'transactionId' => $transactionId,
        'error' => _translate("Something went wrong. Please try again later."),
    ];

    $payload = JsonUtility::encodeUtf8Json($payload);

    LoggerUtility::log("error", "Save User Profile API : " . $exc->getMessage(), [
        'file' => $exc->getFile(),
        'line' => $exc->getLine(),
        'trace' => $exc->getTraceAsString(),
    ]);
}

$trackId = $general->addApiTracking($transactionId, $data['user_id'], count($data ?? []), 'save-user', 'common', $_SERVER['REQUEST_URI'], $input, $payload, 'json', null, null, $authToken);

//echo $payload
echo ApiService::generateJsonResponse($payload, $request);

_invalidateFileCacheByTags(['users_count']);
