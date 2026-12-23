<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\ApiService;
use App\Utilities\SingleLineText;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use Slim\Psr7\UploadedFile;
use App\Registries\ContainerRegistry;
use App\Utilities\ImageResizeUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Only a user who can add users may reach this helper.
_requirePrivilege('/users/add-user.php');

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);
// Trim only strings: a blank field is already null and stays null.
$_POST = array_map(static fn($value) => is_string($value) ? trim($value) : $value, $_POST);

$uploadedFiles = $request->getUploadedFiles();

// Only sanitize/validate the signature when a file was actually uploaded — an
// empty file input arrives as an UploadedFile with UPLOAD_ERR_NO_FILE, which
// would otherwise log a spurious "No file was uploaded" error on every add.
$uploadedSignature = $uploadedFiles['userSignature'] ?? null;
$sanitizedUserSignature = ($uploadedSignature instanceof UploadedFile && $uploadedSignature->getError() === UPLOAD_ERR_OK)
    ? _sanitizeFiles($uploadedSignature, ['png', 'jpg', 'jpeg', 'gif'])
    : null;

$signatureImage = null;

// Pasted names can carry line breaks and characters nobody sees; see SingleLineText.
foreach (['userName', 'loginId', 'email'] as $field) {
    if (isset($_POST[$field])) {
        $_POST[$field] = SingleLineText::clean((string) $_POST[$field]);
    }
}

try {
    if (trim((string) $_POST['userName']) !== '' && trim((string) $_POST['loginId']) !== '' && ($_POST['role']) != '' && ($_POST['password']) != '') {
        $userId = MiscUtility::generateUUID();

        $_POST['loginId'] = strtolower(trim((string) $_POST['loginId']));
        if (!preg_match('/^[a-z0-9_-]+$/', $_POST['loginId'])) {
            $_SESSION['alertMsg'] = _translate("Login ID can only contain lowercase letters, numbers, hyphens (-), and underscores (_). Spaces are not allowed.");
            header("Location:add-user.php");
            exit;
        }
        if (strlen((string) $_POST['loginId']) > UsersService::LOGIN_ID_MAX_LENGTH) {
            $_SESSION['alertMsg'] = _translate("Login ID can be at most 255 characters long.");
            MiscUtility::redirect('add-user.php');
        }

        $data = [
            'user_id' => $userId,
            'user_name' => $_POST['userName'],
            'interface_user_name' => (!empty($_POST['interfaceUserName']) && $_POST['interfaceUserName'] != "") ? json_encode(array_map('trim', explode(",", (string) $_POST['interfaceUserName']))) : null,
            'email' => $_POST['email'],
            'login_id' => $_POST['loginId'],
            'phone_number' => $_POST['phoneNo'],
            'role_id' => $_POST['role'],
            'status' => 'active',
            'app_access' => $_POST['appAccessable'],
            'force_password_reset' => 1
        ] + $usersService->integrationAccountColumns($_POST['integrationAccount'] ?? null);

        // Hash the raw password. The sanitized copy has been through HTML
        // Purifier, which rewrites & as &amp; and eats anything tag-shaped, so
        // hashing it would lock the user out of an account they can never
        // log in to (the login form reads $_POST directly). See _rawInput().
        $password = $usersService->passwordHash(_rawInput('password'));
        $data['password'] = $password;

        if ($_POST['status'] == 'inactive') {
            unset($_POST['password']);
            unset($_POST['authToken']);
            $data['force_password_reset'] = 0;
            $data['password'] = null;
            $data['api_token'] = null;
            $data['api_token_generated_datetime'] = null;
        }

        if (!empty($_POST['authToken'])) {
            $data['api_token'] = $_POST['authToken'];
            $data['api_token_generated_datetime'] = DateUtility::getCurrentDateTime();
        } elseif (!empty($_POST['appAccessable']) && $_POST['appAccessable'] == 'yes') {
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

        // Cloud-LIS lab operators are confined to their own lab and to non-admin,
        // non-API testing-lab roles. Enforced here server-side (the dropdown filter
        // is cosmetic) so a tampered or AJAX POST can NEVER escalate -- e.g. mint an
        // Admin user -- or assign a user to another lab. No-op for everyone else.
        if ($general->isCloudLisNonAdmin()) {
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
                MiscUtility::redirect('add-user.php');
            }
            // Force the operator's own lab; ignore any posted lab.
            $data['testing_lab_id'] = (int) ($_SESSION['labId'] ?? 0) ?: null;
        }

        // Sign-in finds a user by login ID alone, so no two users may share one.
        // Checked after every permission check, so a refused save never tells
        // the operator whether a login ID exists. The lock stops two saves
        // from both finding one login ID free; exit or a redirect releases it
        // with the request.
        if (!$usersService->lockLoginIds()) {
            $_SESSION['alertMsg'] = _translate("Another user is being saved. Try again in a moment.");
            MiscUtility::redirect('add-user.php');
        }
        if ($usersService->isLoginIdTaken($_POST['loginId'])) {
            $usersService->unlockLoginIds();
            $_SESSION['alertMsg'] = _translate("This login ID is already in use. Enter a different login ID.");
            MiscUtility::redirect('add-user.php');
        }

        // The signature is stored only once nothing can refuse the save.
        $signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";
        if ($sanitizedUserSignature instanceof UploadedFile && $sanitizedUserSignature->getError() === UPLOAD_ERR_OK) {
            MiscUtility::makeDirectory($signatureImagePath);
            $extension = MiscUtility::getFileExtension($sanitizedUserSignature->getClientFilename());
            $signatureImage = "usign-" . $userId . "." . $extension;
            $signatureImagePath = $signatureImagePath . DIRECTORY_SEPARATOR . $signatureImage;

            // Move the uploaded file to the desired location
            $sanitizedUserSignature->moveTo($signatureImagePath);

            $resizeObj = new ImageResizeUtility($signatureImagePath);
            $resizeObj->resizeToWidth(250);
            $resizeObj->save($signatureImagePath);

            $data['user_signature'] = basename($signatureImagePath);
        }

        // user_details has no unique index on user_name, login_id or email
        // today: the login ID is checked above. A duplicate-key error can still
        // come from an instance that kept an old index, and the outer catch
        // would swallow it, leaving the operator with a silent no-op. Surface it
        // clearly and send them back to the form.
        try {
            $id = $db->insert('user_details', $data);
            $usersService->unlockLoginIds();
        } catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry')) {
                $_SESSION['alertMsg'] = _translate("A user with this full name, login ID or email address already exists. Enter different details.");
            } else {
                LoggerUtility::logError('User add failed: ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString(),
                ]);
                $_SESSION['alertMsg'] = _translate("The user could not be added due to a database error. Please contact your administrator.");
            }
            header("Location:add-user.php");
            exit;
        }


        // A lab user is scoped by lab, not by facility, on the web. The map still
        // scopes the mobile app's API, so a lab user with app access keeps one, as
        // do admins (it can limit an STS admin to a region) and API users.
        $keepsMap = !$usersService->isLabUserRole($_POST['role'] ?? null) || ($_POST['appAccessable'] ?? '') === 'yes';
        if ($id === true && $keepsMap && trim((string) ($_POST['selectedFacility'] ?? '')) !== '') {
            $selectedFacility = MiscUtility::desqid($_POST['selectedFacility'], returnArray: true);
            $uniqueFacilityId = array_unique($selectedFacility);
            if ($uniqueFacilityId !== []) {
                $facilityUser = [];
                foreach ($uniqueFacilityId as $facilityId) {
                    $facilityUser[] = [
                        'facility_id' => $facilityId,
                        'user_id' => $data['user_id'],
                    ];
                }

                if ($facilityUser !== []) {
                    $db->insertMulti('user_facility_map', $facilityUser);
                }
            }

            // Drop any cached facility map for this new user so lookups are fresh.
            ContainerRegistry::get(\App\Services\FacilitiesService::class)->clearUserFacilityMapCache($data['user_id']);
        }

        $_SESSION['alertMsg'] = _translate("User saved successfully!");
    }

    if (!empty($general->getRemoteURL()) && $general->isLISInstance()) {
        // Mirror the profile to the STS. The service drops credentials and role
        // before sending; the STS drops them again on receipt.
        $profile = $_POST;
        $profile['userId'] = $data['user_id'];
        ContainerRegistry::get(\App\Services\UserProfileSyncService::class)
            ->push($profile, $signatureImagePath ?? null);
    }
    $general->activityLog(
        'user-add',
        'Added user ' . ($_POST['userName'] ?? ''),
        'user',
        null,
        empty($data['user_id']) ? [] : $usersService->activityDetails((string) $data['user_id'], null)
    );
} catch (Throwable $exc) {
    LoggerUtility::logError($exc->getMessage(), [
        'exception' => $exc->getMessage(),
        'file' => $exc->getFile(),
        'line' => $exc->getLine()
    ]);
}
_invalidateFileCacheByTags(['users_count']);
header("Location:users.php");
