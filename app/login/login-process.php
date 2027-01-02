<?php

use App\Services\RecencySignInCode;
use App\Services\UsersService;
use App\Utilities\MiscUtility;
use App\Utilities\CaptchaUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Utilities\TestModuleUtility;
use App\Services\DatabaseService;
use App\Services\SecurityService;
use App\Services\SystemService;
use App\Exceptions\SystemException;
use App\Services\FacilitiesService;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

if (!empty($request->getQueryParams())) {
    $_GET = _sanitizeInput($request->getQueryParams());
}

$redirect = "/";

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$recency = (array) (SYSTEM_CONFIG['recency'] ?? []);
$recencyUser = $fromRecency = null;
if (isset($_GET['code']) && RecencySignInCode::isSetUp($recency)) {
    // From Recency, without a password. One state checks one code.
    $code = $request->getQueryParams()['code'] ?? null;
    $state = $_SESSION['recencyState'] ?? null;
    unset($_SESSION['recencyState']);
    if ($state === null && !empty($_SESSION['userId'])) {
        // Nobody asked for this code, such as an address that is opened again
        MiscUtility::redirect($_SESSION['landingPage'] ?? '/');
    }
    $fromRecency = RecencySignInCode::open($recency, $code, $state);
    $recencyUser = $fromRecency === null ? null : RecencySignInCode::user($db, $fromRecency);
    if (!empty($_SESSION['userId'])) {
        if ((string) $_SESSION['userId'] !== ($fromRecency['userId'] ?? null)) {
            // Somebody else is signed in here. If this sign-in is refused, the login page
            // would open their account.
            $_SESSION = array_intersect_key($_SESSION, ['APP_LOCALE' => 1, '_systemAdmin' => 1]);
        } elseif ($recencyUser === null) {
            // The pass has ended, but this user is still signed in here
            MiscUtility::redirect($_SESSION['landingPage'] ?? '/');
        }
    }
}

$_SESSION['logged'] = false;

$systemInfo = $general->getSystemConfig();
$ipAddress = $general->getClientIpAddress($request);

SecurityService::checkLoginAttempts();

try {

    if (!empty($_POST['labname'])) {
        http_response_code(403);
        throw new SystemException(_translate("Invalid Login Credentials"));
    }

    if (isset($_GET['code'])) {
        $_POST['username'] = (string) ($recencyUser['login_id'] ?? '');
        if ($recencyUser === null) {
            throw new SystemException(_translate("The sign-in from Recency did not work. Sign in here."));
        }
    } elseif (isset($_GET['u']) && isset($_GET['t']) && SYSTEM_CONFIG['recency']['crosslogin']) {
        $_POST['username'] = base64_decode((string) $_GET['u']);

        $decryptedPassword = CommonService::decrypt($_GET['t'], base64_decode((string) SYSTEM_CONFIG['recency']['crossloginSalt']));
        $_POST['password'] = $decryptedPassword;
    }

    /* Crosss Login Block End */

    // As typed, not the sanitized $_POST copy: HTML Purifier turns & into &amp; and
    // drops anything tag-shaped. See UsersService::passwordVerify().
    $typedPassword = isset($decryptedPassword) ? (string) $decryptedPassword : (string) (_rawInput('password') ?? '');

    if (!empty($_POST['username']) && ($recencyUser !== null || $typedPassword !== '')) {

        if (_isPotentiallyMalicious($_POST['username'])) {
            LoggerUtility::logError("Potential malicious login attempt blocked for user: " . $_POST['username']);
            throw new SystemException(_translate("Invalid Login Credentials"));
        }


        if ($recencyUser === null && $usersService->continuousFailedLogins($_POST['username']) >= 3) {
            // The captcha image puts its code in the session. A session with no code
            // never loaded the image, so it cannot pass. One code checks one sign-in.
            $captchaCode = $_SESSION['captchaCode'] ?? null;
            unset($_SESSION['captchaCode']);
            // A refusal is not recorded as a failure. It never checks the password, and
            // counted, anyone could lock a login id out by posting it without a code.
            if (!CaptchaUtility::matches($captchaCode, $_POST['captcha'] ?? null)) {
                throw new SystemException(_translate("Please enter the code shown in the image."));
            }
        }

        $userRow = $recencyUser ?? $db->rawQueryOne(
            "SELECT * FROM user_details as ud
                                        INNER JOIN roles as r ON ud.role_id=r.role_id
                                        WHERE ud.login_id = ? AND ud.status = ?",
            [$_POST['username'], 'active']
        );


        $loginId = (string) $_POST['username'];
        $storedHash = (string) ($userRow['password'] ?? '');
        $verified = $recencyUser !== null || (!empty($userRow)
            && $usersService->passwordVerify($loginId, $typedPassword, $storedHash, (string) $userRow['user_id']));
        if (!$verified) {
            $usersService->recordLoginAttempt($_POST['username'], 'failed', $userRow['user_id']);
            throw new SystemException(_translate("Please check your login credentials"));
        }

        // regenerate session id
        $appLocale = $_SESSION['APP_LOCALE'] ?? 'en_US';
        session_regenerate_id(true);
        $_SESSION = [];
        $_SESSION['APP_LOCALE'] = $appLocale;

        // The result-entry lists remember their filters in cookies set by page
        // script (no path given, so each lands on its module's /results path).
        // Drop them so the next user on a shared browser starts unfiltered.
        $resultFilterPaths = ['/vl/results', '/eid/results', '/covid-19/results', '/cd4/results',
            '/tb/results', '/hepatitis/results', '/generic-tests/results'];
        foreach ($resultFilterPaths as $path) {
            foreach (['collectionDate', 'batchCode', 'sampleType', 'facilityName', 'gender', 'status'] as $name) {
                setcookie($name, '', ['expires' => time() - 3600, 'path' => $path]);
            }
        }
        $usersService->recordLoginAttempt($_POST['username'], 'successful', $userRow['user_id']);
        $instanceResult = $db->rawQueryOne("SELECT vlsm_instance_id, instance_facility_name FROM s_vlsm_instance");

        if (!empty($instanceResult['vlsm_instance_id'])) {
            $_SESSION['instanceId'] = $instanceResult['vlsm_instance_id'];
        } else {
            $id = MiscUtility::generateRandomString();
            $db->insert('s_vlsm_instance', ['vlsm_instance_id' => $id]);
            $_SESSION['instanceId'] = $id;
        }

        $_SESSION['formId'] = (int) $general->getGlobalConfig('vl_form');
        // A sign-in from Recency keeps its pass. A new one would let the user go on without
        // ever typing the password again.
        $_SESSION['recencyPass'] = $fromRecency['pass'] ?? RecencySignInCode::passFor(
            $usersService,
            $db,
            $recency,
            (string) $userRow['user_id'],
            $typedPassword
        );
        $_SESSION['userId'] = $userRow['user_id'];
        $_SESSION['loginId'] = $userRow['login_id'];
        $_SESSION['userName'] = $userRow['user_name'];
        $_SESSION['roleCode'] = $userRow['role_code'];
        $_SESSION['roleId'] = $userRow['role_id'];
        $_SESSION['roleName'] = $userRow['role_name'] ?? $userRow['role_code'];
        $_SESSION['accessType'] = $userRow['access_type'];
        // The single testing lab this user operates as -- a distinct axis from
        // facilityMap (data scope). Resolve the effective operating lab once,
        // here, so every consumer can just read $_SESSION['labId']:
        //   LIS / standalone -> sc_testing_lab_id (install's single lab; covers
        //                       users whose column is still NULL pre-feature)
        //   cloud-LIS (STS + testing-lab) -> the admin-assigned per-user lab
        //   STS + collection-site -> null (does not act as a lab)
        if ($general->isLISInstance() || $general->isStandaloneInstance()) {
            $scLab = (int) ($general->getSystemConfig('sc_testing_lab_id') ?? 0);
            $_SESSION['labId'] = $scLab > 0 ? $scLab : null;
        } elseif ($general->isCloudLISMode()) {
            $_SESSION['labId'] = !empty($userRow['testing_lab_id']) ? (int) $userRow['testing_lab_id'] : null;
        } else {
            $_SESSION['labId'] = null;
        }
        $_SESSION['email'] = $userRow['email'];
        $_SESSION['forcePasswordReset'] = $userRow['force_password_reset'] ?? 0;
        // Not for a lab user, who is scoped by lab: see FacilitiesService::getUserFacilityMap().
        $_SESSION['facilityMap'] = $general->isLabUserSession()
            ? null
            : $facilitiesService->getUserFacilityMap($userRow['user_id']);
        $_SESSION['userLocale'] = $userRow['user_locale'] ?? null;
        $_SESSION['mappedProvinces'] = null;

        if (!empty($_SESSION['facilityMap'])) {
            $provinceResult = $db->rawQuery("SELECT DISTINCT f.facility_state_id
                                                    FROM facility_details as f
                                                    WHERE f.facility_id IN (" . $_SESSION['facilityMap'] . ")");
            $_SESSION['mappedProvinces'] = implode(',', array_column($provinceResult, 'facility_state_id'));
        }
        //Add event log
        $eventType = 'login';
        $action = $userRow['user_name'] . ' logged in';
        $resource = 'user-login';
        $general->activityLog($eventType, $action, $resource);

        [$_SESSION['modules'], $_SESSION['privileges']] = $usersService->getAllPrivileges($userRow['role_id']);

        // A test with no request form for this country cannot be used, so it is
        // off for this session: no menu, no dashboard tab, and its pages answer
        // 404 (ActiveModuleMiddleware). Checked once here, not on every page.
        $_SESSION['modulesWithoutForm'] = TestModuleUtility::modulesWithoutRequestForm(
            array_keys(array_filter((array) (SYSTEM_CONFIG['modules'] ?? []))),
            $_SESSION['formId'],
            APPLICATION_PATH
        );
        if ($_SESSION['modulesWithoutForm'] !== []) {
            $_SESSION['modules'] = array_diff_key($_SESSION['modules'], array_flip($_SESSION['modulesWithoutForm']));
            LoggerUtility::logWarning(
                'Tests turned off for this session because they have no request form for this country: '
                    . implode(', ', $_SESSION['modulesWithoutForm']),
                ['formId' => $_SESSION['formId']]
            );
        }
        $availableTests = SystemService::getAvailableModules(onlyTests: true);
        $landingPage = empty($userRow['landing_page']) ? '/dashboard/index.php' : $userRow['landing_page'];
        // A landing page in a test that is off would answer 404: use the dashboard
        // for this session. The role's saved landing page stays as it is.
        if (!TestModuleUtility::isPathAvailable($landingPage, $availableTests)) {
            $landingPage = '/dashboard/index.php';
        }
        $redirect = $_SESSION['landingPage'] = $landingPage;

        if (!empty($_SESSION['forcePasswordReset']) && $_SESSION['forcePasswordReset'] == 1) {
            $redirect = "/users/edit-profile.php";
        } elseif (isset($_SESSION['requestedURI'])) {
            if (!TestModuleUtility::isPathAvailable($_SESSION['requestedURI'], $availableTests)) {
                // A page in a test that is off would answer 404
                $redirect = '/dashboard/index.php';
            } elseif (_isAllowed($_SESSION['requestedURI'])) {
                $redirect = $_SESSION['requestedURI'];
            }
            unset($_SESSION['requestedURI']);
        }
    } else {
        $_SESSION['alertMsg'] = _translate("Please check your login credentials");
        throw new SystemException(_translate("Please check your login credentials"));
    }
} catch (Throwable $e) {
    $_SESSION['alertMsg'] = $e->getMessage();
    LoggerUtility::logError($e->getMessage() . " | " . $ipAddress . " | " . $_POST['username'], [
        'errorType' => 'login',
        'exception' => $e,
        'code' => $e->getCode(),
        'last_db_error' => $db->getLastError(),
        'last_db_query' => $db->getLastQuery(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);
    $redirect = "/login/login.php";
}

MiscUtility::redirect($redirect);
