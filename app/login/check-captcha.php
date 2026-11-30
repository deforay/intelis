<?php

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;

$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$guess = htmlspecialchars((string) ($_POST['challenge_field'] ?? ''), ENT_QUOTES);
$captchaCode = (string) ($_SESSION['captchaCode'] ?? '');
if ($captchaCode !== '' && $guess !== '' && hash_equals($captchaCode, $guess)) {
    // The sign-in checks this code again and uses it up.
    $_SESSION['captchaStatus'] = 'success';
} else {
    // One guess per code: a page that answered every guess could be asked all of them.
    // The login page draws a new image after a wrong guess.
    unset($_SESSION['captchaCode']);
    $_SESSION['captchaStatus'] = 'fail';
}

echo $_SESSION['captchaStatus'];
