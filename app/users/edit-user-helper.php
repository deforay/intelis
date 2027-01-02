<?php

use GuzzleHttp\Client;
use App\Services\ApiService;
use App\Utilities\SingleLineText;
use App\Services\RecencySignInCode;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use Slim\Psr7\UploadedFile;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\ContainerRegistry;
use App\Utilities\ImageResizeUtility;

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Only a user who can edit users may reach this helper.
_requirePrivilege('/users/edit-user.php');

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);
$uploadedFiles = $request->getUploadedFiles();

// Only sanitize/validate the signature when a file was actually uploaded. An
// empty file input still arrives as an UploadedFile with UPLOAD_ERR_NO_FILE,
// which would otherwise log a spurious "No file was uploaded" error on every
// save made without changing the signature.
$uploadedSignature = $uploadedFiles['userSignature'] ?? null;
$sanitizedUserSignature = ($uploadedSignature instanceof UploadedFile && $uploadedSignature->getError() === UPLOAD_ERR_OK)
    ? _sanitizeFiles($uploadedSignature, ['png', 'jpg', 'jpeg', 'gif'])
    : null;

// Read before anything is saved, so a damaged list changes nothing.
$uniqueFacilityId = MiscUtility::postedIds($_POST['selectedFacility'] ?? null);

$userId = base64_decode((string) $_POST['userId']);

// Read for this save, not through getUserByID(): it keeps a copy for 20
// seconds across requests, and a login ID changed and changed back within
// them would be taken as unchanged and not saved.
//
// A cloud-LIS lab operator may edit only their own lab's users, so for them
// only those are read, and any other user is refused before anything about
// it is read or compared with what was posted. An integration account is refused
// too: its token opens every lab.
$ownLabOnly = $general->isCloudLisNonAdmin();
$myLab = (int) ($_SESSION['labId'] ?? 0);
if ($ownLabOnly && $myLab <= 0) {
    $userInfo = null;
} elseif ($ownLabOnly) {
    $userInfo = $db->rawQueryOne(
        // Every column: a server without the migration yet has no api_integration_account
        'SELECT * FROM user_details WHERE user_id = ? AND testing_lab_id = ?',
        [(string) $userId, $myLab]
    );
} else {
    $userInfo = $db->rawQueryOne(
        'SELECT * FROM user_details WHERE user_id = ?',
        [(string) $userId]
    );
}
if ($ownLabOnly && (empty($userInfo) || ($userInfo['api_integration_account'] ?? 'no') === 'yes')) {
    $_SESSION['alertMsg'] = _translate("You are not allowed to edit this user.");
    MiscUtility::redirect('users.php');
}
// Only what the form offers: any other status would be saved without the
// token and password being cleared.
if (!in_array($_POST['status'] ?? null, ['active', 'inactive'], true)) {
    $_SESSION['alertMsg'] = _translate("Select the status");
    MiscUtility::redirect('edit-user.php?id=' . rawurlencode((string) $_POST['userId']));
}
// Compared after the save, so the activity log lists what changed.
$activityBefore = $usersService->activitySnapshot((string) $userId);

$signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";
MiscUtility::makeDirectory($signatureImagePath);
$signatureImagePath = realpath($signatureImagePath);

$signatureImage = null;

// Pasted names can carry line breaks and characters nobody sees; see SingleLineText.
foreach (['userName', 'loginId', 'email'] as $field) {
    if (isset($_POST[$field])) {
        $_POST[$field] = SingleLineText::clean((string) $_POST[$field]);
    }
}

try {
    if (trim((string) $_POST['userName']) !== '' && trim((string) $_POST['loginId']) !== '' && ($_POST['role']) != '') {
        $submittedLoginId = strtolower(trim((string) $_POST['loginId']));
        $existingLoginId = strtolower(trim((string) ($userInfo['login_id'] ?? '')));

        // Older users may still have login IDs that predate this rule. Keep those
        // unchanged, but validate any newly submitted login ID against the policy.
        if ($submittedLoginId !== $existingLoginId && !preg_match('/^[a-z0-9_-]+$/', $submittedLoginId)) {
            $_SESSION['alertMsg'] = _translate("Login ID can only contain lowercase letters, numbers, hyphens (-), and underscores (_). Spaces are not allowed.");
            header("Location:edit-user.php?id=" . rawurlencode((string) $_POST['userId']));
            exit;
        }

        if ($submittedLoginId !== $existingLoginId && strlen($submittedLoginId) > UsersService::LOGIN_ID_MAX_LENGTH) {
            $_SESSION['alertMsg'] = _translate("Login ID can be at most 255 characters long.");
            MiscUtility::redirect('edit-user.php?id=' . rawurlencode((string) $_POST['userId']));
        }

        $_POST['loginId'] = $submittedLoginId;

        $data = [
            'user_name' => $_POST['userName'],
            'interface_user_name' => (!empty($_POST['interfaceUserName']) && $_POST['interfaceUserName'] != "") ? json_encode(array_map('trim', explode(",", (string) $_POST['interfaceUserName']))) : null,
            'email' => $_POST['email'],
            'phone_number' => $_POST['phoneNo'],
            'login_id' => $_POST['loginId'],
            'role_id' => $_POST['role'],
            'status' => $_POST['status'],
            'app_access' => $_POST['appAccessable'],
            'updated_datetime' => DateUtility::getCurrentDateTime()
        ] + $usersService->integrationAccountColumns($_POST['integrationAccount'] ?? null);

        // A token is for the mobile app, or for another system: an API role or an
        // integration account. Anyone else is left with none, though the form sends
        // back the one it had.
        $roleCode = $db->whereEq('role_id', $_POST['role'])->getValue('roles', 'role_code');
        $integrationAccount = $data['api_integration_account'] ?? $userInfo['api_integration_account'] ?? 'no';
        $mayHaveToken = ($_POST['appAccessable'] ?? '') === 'yes'
            || strtoupper(trim((string) $roleCode)) === 'API'
            || $integrationAccount === 'yes';

        // A token or password kept from while the user was inactive must not start
        // working when they are made active again: they get a new token, and need a
        // new password.
        $wasInactive = strtolower((string) ($userInfo['status'] ?? '')) !== 'active';
        $postedOldToken = $wasInactive
            && !empty($_POST['authToken'])
            && in_array(
                (string) $_POST['authToken'],
                [(string) ($userInfo['api_token'] ?? ''), (string) ($userInfo['api_token_previous'] ?? '')],
                true
            );

        if ($_POST['status'] == 'inactive') {
            unset($_POST['password']);
            unset($_POST['authToken']);
            $data['force_password_reset'] = 0;
            $data['password'] = null;
            $data['api_token'] = null;
            $data['api_token_generated_datetime'] = null;
        } elseif (!$mayHaveToken) {
            $data['api_token'] = null;
        } elseif (!empty($_POST['authToken']) && !$postedOldToken) {
            $data['api_token'] = $_POST['authToken'];
            $data['api_token_generated_datetime'] = DateUtility::getCurrentDateTime();
        } elseif ($wasInactive || $_POST['appAccessable'] === 'yes') {
            $data['api_token'] = ApiService::generateAuthToken();
            $data['api_token_generated_datetime'] = DateUtility::getCurrentDateTime();
        }

        // Resolve the user's testing-lab assignment (distinct from facilityMap).
        // The role's access_type is read from the DB, never trusted from POST.
        $roleAccessType = $db->whereEq('role_id', $_POST['role'])->getValue('roles', 'access_type');
        if ($general->isSTSInstance()) {
            // STS: only a testing-lab user gets a lab, and only a real
            // facility_type=2 facility is accepted; everything else is null.
            $data['testing_lab_id'] = null;
            if ($roleAccessType === 'testing-lab' && !empty($_POST['testingLabId'])) {
                $validLab = $db->whereEq('facility_id', (int) $_POST['testingLabId'])
                    ->whereEq('facility_type', 2)
                    ->getValue('facility_details', 'facility_id');
                $data['testing_lab_id'] = !empty($validLab) ? (int) $validLab : null;
            }
        } else {
            // LIS / standalone: single-lab install. Force the install's lab
            // server-side so the form cannot spoof a different lab.
            $scLab = (int) ($general->getSystemConfig('sc_testing_lab_id') ?? 0);
            $data['testing_lab_id'] = $scLab > 0 ? $scLab : null;
        }

        // Cloud-LIS lab operators may only assign non-admin, non-API testing-lab
        // roles (that the user is in their lab was checked on reading it). Enforced
        // server-side so a tampered/AJAX POST can never escalate one to Admin.
        // No-op for everyone else.
        if ($general->isCloudLisNonAdmin()) {
            $myLab = (int) ($_SESSION['labId'] ?? 0);
            $role = $db->rawQueryOne(
                "SELECT role_id, access_type, role_code, status FROM roles WHERE role_id = ?",
                [(int) ($_POST['role'] ?? 0)]
            );
            $roleOk = !empty($role)
                && $role['status'] === 'active'
                && $role['access_type'] === 'testing-lab'
                && (int) $role['role_id'] !== 1
                && strtoupper((string) ($role['role_code'] ?? '')) !== 'API';
            if (!$roleOk) {
                $_SESSION['alertMsg'] = _translate("You are not allowed to assign this role.");
                MiscUtility::redirect('edit-user.php?id=' . rawurlencode((string) ($_POST['userId'] ?? '')));
            }
            // Force the operator's own lab; ignore any posted lab.
            $data['testing_lab_id'] = $myLab ?: null;
        }

        // Sign-in finds a user by login ID alone, so no two users may share one.
        // Only a changed login ID is checked, and only a changed one is written:
        // two older users who already share one can still be edited, and either
        // can be given a new login ID. The check comes after every permission
        // check, so a refused save never tells the operator whether a login ID
        // exists, and before any file or remote change, so a refused save
        // changes nothing. The lock stops two saves from both finding one login
        // ID free; exit or a redirect releases it with the request.
        $loginIdChanged = $submittedLoginId !== $existingLoginId;
        if (!$loginIdChanged) {
            unset($data['login_id']);
        } elseif (!$usersService->lockLoginIds()) {
            $_SESSION['alertMsg'] = _translate("Another user is being saved. Try again in a moment.");
            MiscUtility::redirect('edit-user.php?id=' . rawurlencode((string) $_POST['userId']));
        } elseif ($usersService->isLoginIdTaken($submittedLoginId, (string) $userId)) {
            $usersService->unlockLoginIds();
            $_SESSION['alertMsg'] = _translate("This login ID is already in use. Enter a different login ID.");
            MiscUtility::redirect('edit-user.php?id=' . rawurlencode((string) $_POST['userId']));
        }

        // Only this user's own signature: any other posted name would delete another
        // user's. basename() pins the delete inside the signature folder.
        $storedSignature = basename((string) ($userInfo['user_signature'] ?? ''));
        if ($storedSignature !== '' && basename((string) ($_POST['removedSignatureImage'] ?? '')) === $storedSignature) {
            $fImagePath = $signatureImagePath . DIRECTORY_SEPARATOR . $storedSignature;
            if (file_exists($fImagePath)) {
                MiscUtility::deleteFile($fImagePath);
            }
            $data['user_signature'] = null;
        }

        $signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";
        if ($sanitizedUserSignature instanceof UploadedFile && $sanitizedUserSignature->getError() === UPLOAD_ERR_OK) {
            MiscUtility::makeDirectory($signatureImagePath);
            $extension = MiscUtility::getFileExtension($sanitizedUserSignature->getClientFilename());
            $signatureImage = "usign-" . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $userId) . ".$extension";
            $signatureImagePath = $signatureImagePath . DIRECTORY_SEPARATOR . $signatureImage;

            // Move the uploaded file to the desired location
            $sanitizedUserSignature->moveTo($signatureImagePath);

            $resizeObj = new ImageResizeUtility($signatureImagePath);
            $resizeObj->resizeToWidth(250);
            $resizeObj->save($signatureImagePath);

            $data['user_signature'] = basename($signatureImagePath);
        } else {
            $signatureImagePath = isset($userInfo['user_signature']) ? $signatureImagePath . DIRECTORY_SEPARATOR . $userInfo['user_signature'] : null;
        }

        // Raw, not sanitized: HTML Purifier would rewrite & as &amp; and drop
        // anything tag-shaped, so the stored hash would be of a password the
        // user never typed and can never log in with. See _rawInput().
        // An inactive user keeps no password, so one typed with that status is not used.
        $newPassword = $_POST['status'] == 'inactive' ? null : _rawInput('password');
        if (isset($newPassword) && trim((string) $newPassword) !== "") {
            $password = $usersService->passwordHash($newPassword);
            $data['password'] = $password;
            $data['force_password_reset'] = 1;
        } elseif ($wasInactive) {
            $data['password'] = null;
        }

        // Persist the core user record. A database-level failure here (e.g. a
        // trigger on user_details rejecting the row) must NOT be swallowed by the
        // outer catch and then fall through to a "success" redirect — surface it
        // to the operator and return them to the edit page.
        if (array_key_exists('api_token', $data)) {
            $tokenColumns = $usersService->newTokenColumns($data['api_token']);
            $db->whereEq('user_id', $userId);
            if ($general->isCloudLisNonAdmin()) {
                $db->whereEq('testing_lab_id', (int) ($_SESSION['labId'] ?? 0));
            }
            $readBack = array_intersect(['api_token', 'api_token_previous'], array_keys($tokenColumns));
            $stored = $db->getOne('user_details', $readBack) ?: [];
            // The form sends back the token it showed. That is the current one, or
            // the one before when the token was renewed while the form was open:
            // neither is a change. Any other token, or none, starts afresh, and
            // the token before stops working with the same write.
            $shown = $data['api_token'] !== null && in_array(
                (string) $data['api_token'],
                [(string) ($stored['api_token'] ?? ''), (string) ($stored['api_token_previous'] ?? '')],
                true
            );
            $data = $shown
                ? array_diff_key($data, $tokenColumns)
                : array_merge($data, $tokenColumns);
        }
        $db->whereEq('user_id', $userId);
        if ($general->isCloudLisNonAdmin()) {
            // Checked again at the write: a user moved to another lab since
            // the check above is left out of the update.
            $db->whereEq('testing_lab_id', (int) ($_SESSION['labId'] ?? 0));
        }
        try {
            $db->update("user_details", $data);
            if ($loginIdChanged) {
                $usersService->unlockLoginIds();
            }
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                $_SESSION['alertMsg'] = _translate("A user with this full name, login ID or email address already exists. Enter different details.");
            } else {
                LoggerUtility::log("error", 'User update failed for user_id ' . $userId . ': ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);
                $_SESSION['alertMsg'] = _translate("The user could not be updated due to a database error. Please contact your administrator.");
            }
            header("Location:edit-user.php?id=" . rawurlencode((string) $_POST['userId']));
            exit;
        }

        // The write above leaves out a user who is no longer in the operator's
        // lab. If it did, stop here rather than replace that user's facility map
        // or send their password to Recency.
        if (
            $general->isCloudLisNonAdmin()
            && (int) $db->whereEq('user_id', $userId)->getValue('user_details', 'testing_lab_id') !== (int) ($_SESSION['labId'] ?? 0)
        ) {
            $_SESSION['alertMsg'] = _translate("You are not allowed to edit this user.");
            MiscUtility::redirect('users.php');
        }

        // Recency keeps its own copy of the password. Sent only once the local
        // save has succeeded, so a refused or failed edit changes nothing there,
        // and a Recency error is logged without undoing the save.
        if (
            isset($newPassword) && trim((string) $newPassword) !== ""
            && RecencySignInCode::sendsPasswords((array) (SYSTEM_CONFIG['recency'] ?? []))
        ) {
            try {
                $client = new Client();
                $url = rtrim((string) SYSTEM_CONFIG['recency']['url'], "/");
                $newCrossLoginPassword = CommonService::encrypt($newPassword, base64_decode((string) SYSTEM_CONFIG['recency']['crossloginSalt']));
                $result = $client->post($url . '/api/update-password', [
                    'form_params' => [
                        'u' => $_POST['loginId'],
                        't' => $newCrossLoginPassword
                    ]
                ]);
                $response = json_decode($result->getBody()->getContents());
                if (($response->status ?? null) !== 'success') {
                    LoggerUtility::logError('Recency profile not updated! for the user ' . $_POST['userName']);
                }
            } catch (Throwable $e) {
                LoggerUtility::logError('Recency password update failed for the user ' . $_POST['userName'] . ': ' . $e->getMessage());
            }
        }

        // Deleting old mapping of user to facilities
        $db->whereEq('user_id', $userId);
        $delId = $db->delete("user_facility_map");

        // A lab user is scoped by lab, not by facility, on the web. The map still
        // scopes the mobile app's API, so a lab user with app access keeps one, as
        // do admins (it can limit an STS admin to a region) and API users.
        $keepsMap = !$usersService->isLabUserRole($_POST['role'] ?? null) || ($_POST['appAccessable'] ?? '') === 'yes';
        if ($userId != '' && $keepsMap) {
            if ($uniqueFacilityId !== []) {
                $data = [];
                foreach ($uniqueFacilityId as $facilityId) {
                    $data[] = [
                        'facility_id' => $facilityId,
                        'user_id' => $userId,
                    ];
                }
                if ($data !== []) {
                    $db->insertMulti("user_facility_map", $data);
                }
            }
        }

        // Drop cached facility map so the edit page reflects the new mapping on reload.
        ContainerRegistry::get(\App\Services\FacilitiesService::class)->clearUserFacilityMapCache($userId);
        $_SESSION['alertMsg'] = _translate("User updated successfully");


        if (!empty($general->getRemoteURL()) && $general->isLISInstance()) {
            // Mirror the profile to the STS. The service drops credentials and role
            // before sending; the STS drops them again on receipt.
            $profile = $_POST;
            $profile['userId'] = $userId;
            ContainerRegistry::get(\App\Services\UserProfileSyncService::class)
                ->push($profile, $signatureImagePath ?? null);
        }
    }


    $general->activityLog(
        'user-update',
        'Updated user ' . ($_POST['userName'] ?? ''),
        'user',
        null,
        $usersService->activityDetails((string) $userId, $activityBefore)
    );
} catch (Throwable $e) {
    LoggerUtility::log("error", $e->getMessage(), [
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'trace' => $e->getTraceAsString(),
    ]);
}


_invalidateFileCacheByTags(['users_count']);
header("Location:users.php");
