<?php

// Signs the user in to Recency. Recency opens this page with a state, and gets a
// code for the signed-in user back. See RecencySignInCode.

use App\Exceptions\SystemException;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\RecencySignInCode;
use App\Utilities\MiscUtility;

$recency = (array) (SYSTEM_CONFIG['recency'] ?? []);
// A system administrator can be signed in without a login of this kind
$loginId = (string) ($_SESSION['loginId'] ?? '');

if ($loginId === '' || !RecencySignInCode::isSetUp($recency)) {
    throw new SystemException(_translate('Page not found'), 404);
}

// After this user signed in, the login ID can change or go to somebody else, and an
// administrator can ask for a new password
$users = ContainerRegistry::get(DatabaseService::class)->rawQuery(
    "SELECT user_id, password, force_password_reset FROM user_details WHERE login_id = ? AND status = 'active'",
    [$loginId]
);
if (
    count($users) !== 1
    || (string) $users[0]['user_id'] !== (string) ($_SESSION['userId'] ?? '')
    || (int) $users[0]['force_password_reset'] === 1
) {
    throw new SystemException(_translate('Sign out, sign in again, and then open Recency.'), 403);
}

// Without a state, Recency starts the sign-in and comes back with one
$state = AppRegistry::get('request')->getQueryParams()['state'] ?? null;
$code = null;
if (RecencySignInCode::isState($state)) {
    // With the pass, Recency can open InteLIS again after this session ends
    $pass = $_SESSION['recencyPass'] ?? null;
    if (!is_string($pass) || !RecencySignInCode::isGood($pass, $users[0]['user_id'], (string) $users[0]['password'])) {
        $pass = null;
    }
    $code = RecencySignInCode::create($recency, $loginId, $state, $pass);
}

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
MiscUtility::redirect(RecencySignInCode::address($recency, $code));
