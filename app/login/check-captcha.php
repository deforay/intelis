<?php

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Utilities\CaptchaUtility;

$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

if (CaptchaUtility::matches($_SESSION['captchaCode'] ?? null, $_POST['challenge_field'] ?? null)) {
    // The sign-in checks this code again and uses it up.
    $_SESSION['captchaStatus'] = 'success';
} else {
    // One guess per code: a page that answered every guess could be asked all of them.
    // The login page draws a new image after a wrong guess.
    unset($_SESSION['captchaCode']);
    $_SESSION['captchaStatus'] = 'fail';
}

echo $_SESSION['captchaStatus'];
