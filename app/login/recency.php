<?php

// The InteLIS link in Recency opens this page. It asks Recency for a code, and
// Recency sends the browser to login-process.php with one. See RecencySignInCode.

use App\Exceptions\SystemException;
use App\Services\RecencySignInCode;
use App\Utilities\MiscUtility;

$recency = (array) (SYSTEM_CONFIG['recency'] ?? []);
if (!RecencySignInCode::isSetUp($recency)) {
    throw new SystemException(_translate('Page not found'), 404);
}

// The same state for a link that is opened twice, so both end signed in
$_SESSION['recencyState'] ??= bin2hex(random_bytes(16));

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
MiscUtility::redirect(RecencySignInCode::requestAddress($recency, $_SESSION['recencyState']));
