<?php

use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\SecurityService;
use App\Services\SystemService;
use App\Registries\ContainerRegistry;

/** @var CommonService|null $commonService */
$commonService = null;

if (isset($_SESSION['userId'])) {
	SecurityService::redirect("/dashboard/index.php");
} else {
	$alertMessage = null;
	if (!empty($_SESSION['alertMsg'])) {
		$alertMessage = $_SESSION['alertMsg'];
	}
	$currentLocale = $_SESSION['APP_LOCALE'] ?? 'en_US';

	/** @var CommonService $commonService */
	$commonService = ContainerRegistry::get(CommonService::class);
	$ipAddress = $commonService->getClientIpAddress();
	$ipSessionData = $_SESSION[$ipAddress] ?? null;

	SecurityService::resetSession();
	SecurityService::restartSession();

	$_SESSION['APP_LOCALE'] = $currentLocale;

	/** @var SystemService $systemService */
	$systemService = ContainerRegistry::get(SystemService::class);
	$systemService->setLocale($currentLocale);

	if ($ipSessionData !== null) {
		$_SESSION[$ipAddress] = $ipSessionData;
	}
	if (!empty($alertMessage)) {
		$_SESSION['alertMsg'] = $alertMessage;
	}
}


// Get request parameters
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$logoutReason = $_GET['e'] ?? '';
if ($logoutReason === 'timeout') {
	// Message shown once; translate if you want
	$_SESSION['alertMsg'] = _translate('Your session expired due to inactivity. Please log in again.');
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

if (!($db instanceof DatabaseService) || $db->isConnected() === false) {
	$_SESSION['alertMsg'] = _translate("Database connection failed. Please check your database settings");
} else {

	// If there are NO users, then we need to register an admin user
	// This happens during first setup typically
	$db->whereEq('role_id', 1);
	$count = $db->getValue("user_details", "count(*)");
	if ($count == 0) {
		header("Location:/setup/index.php");
	}
}

SecurityService::generateCSRF();


/** @var CommonService $general */
$general = $commonService ?? ContainerRegistry::get(CommonService::class);

$ipAddress = $general->getClientIpAddress();

if (!isset($_SESSION[$ipAddress])) {
	$_SESSION[$ipAddress] = [
		'failedAttempts' => 0,
		'lastFailedLogin' => null
	];
}

SecurityService::checkLoginAttempts($ipAddress);

$logo = $general->getGlobalConfig('logo');
$systemInfo = $general->getSystemConfig();

if (!empty(SYSTEM_CONFIG['instance-name']) && SYSTEM_CONFIG['instance-name'] != '') {
	$systemDisplayName = SYSTEM_CONFIG['instance-name'];
} else {
	$systemDisplayName = _translate("Lab Sample Management Module");
}

$shortName = _translate('Sample Management System');

if (isset($_SESSION['instance']['type']) && $general->isSTSInstance()) {
	$shortName = 'Sample Tracking';
	$systemDisplayName = "Sample Tracking System";
	$path = '/assets/img/remote-bg.jpg';
} else {
	$path = '/assets/img/bg.jpg';
}

if (file_exists(WEB_ROOT . DIRECTORY_SEPARATOR . "uploads/bg.jpg")) {
	$path = '/uploads/bg.jpg';
} elseif (file_exists(WEB_ROOT . DIRECTORY_SEPARATOR . "uploads/bg.png")) {
	$path = '/uploads/bg.png';
}


?>

<!-- LOGIN PAGE -->
<?php $_SESSION['csrf_token'] ??= MiscUtility::generateRandomString(); ?>
<!DOCTYPE html>
<html lang="<?= $currentLocale; ?>">

<head>
	<meta charset="utf-8">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<title><?= $shortName; ?> | <?= _translate("Login"); ?></title>
	<!-- Tell the browser to be responsive to screen width -->
	<meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">


	<?php if (!empty($_SESSION['instance']['type']) && $general->isSTSInstance()) { ?>
		<link rel="apple-touch-icon" sizes="180x180" href="/assets/sts-icons/apple-touch-icon.png">
		<link rel="icon" type="image/png" sizes="32x32" href="/assets/sts-icons/favicon-32x32.png">
		<link rel="icon" type="image/png" sizes="16x16" href="/assets/sts-icons/favicon-16x16.png">
		<link rel="manifest" href="/assets/sts-icons/site.webmanifest">
	<?php } else { ?>
		<link rel="apple-touch-icon" sizes="180x180" href="/assets/lis-icons/apple-touch-icon.png">
		<link rel="icon" type="image/png" sizes="32x32" href="/assets/lis-icons/favicon-32x32.png">
		<link rel="icon" type="image/png" sizes="16x16" href="/assets/lis-icons/favicon-16x16.png">
		<link rel="manifest" href="/assets/lis-icons/site.webmanifest">
	<?php } ?>


	<!-- Bootstrap 3.3.6 -->
	<link rel="stylesheet" href="<?= _asset('/assets/css/fonts.css') ?>">
	<link rel="stylesheet" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">

	<link rel="stylesheet" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">

	<!-- Theme style -->
	<link rel="stylesheet" href="<?= _asset('/assets/css/AdminLTE.min.css') ?>">
	<link rel="stylesheet" href="<?= _asset('/assets/css/deforayModal.css') ?>" />
	<!-- iCheck -->
	<style>
		body {
			background: #F6F6F6;
			background: #000;

			background: url("<?= $path; ?>") center;
			background-size: cover;
			background-repeat: no-repeat;
		}

		a {
			cursor: pointer;
		}

		.hpot {
			display: none;
		}

		@keyframes shake {
			0% {
				transform: translateX(0);
			}

			20% {
				transform: translateX(-12px);
			}

			40% {
				transform: translateX(12px);
			}

			60% {
				transform: translateX(-8px);
			}

			80% {
				transform: translateX(8px);
			}

			100% {
				transform: translateX(0);
			}
		}

		#loginPanel.shake {
			animation: shake 0.45s ease;
		}
	</style>

	<script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
</head>

<body class="">
	<div class="container-fluid">
		<?php



		if (!empty($logo) && trim((string) $logo) !== "" && MiscUtility::isImageValid(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $logo)) {
			?>
			<div style="margin-top:15px;float:left;">
				<img src="/uploads/logo/<?= $logo; ?>" alt="Logo image" style="max-width:120px;">
			</div>
			<?php
		}

		$filePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'login-logos';
		if (is_dir($filePath) && count(scandir($filePath)) > 2) {
			$dir = scandir($filePath);
			$loginLogoFiles = [];
			foreach ($dir as $fileName) {
				if ($fileName !== '.' && $fileName !== '..' && MiscUtility::isImageValid($filePath . DIRECTORY_SEPARATOR . $fileName)) {
					$loginLogoFiles[] = $fileName;
				}
			}
			?>
			<div style="margin-top:15px;float:left;">
				<?php foreach ($loginLogoFiles as $fileName) { ?>
					&nbsp;<img src="/uploads/login-logos/<?= $fileName; ?>" alt="Logo image" style="max-width:80px;">
				<?php } ?>
			</div>
			<?php
		}

		?>
		<div id="loginbox" style="margin-top:20px;margin-bottom:70px;float:right;margin-right:10px;"
			class="mainbox col-md-3 col-sm-8 ">
			<div class="panel panel-default" id="loginPanel" style="opacity: 0.93;">
				<div class="panel-heading">
					<div class="panel-title"><?= $systemDisplayName; ?></div>
				</div>

				<div style="padding-top:10px;" class="panel-body">
					<?php
					// Check if setup credentials need to be flashed
					$setupCredentials = null;
					if (!empty($_SESSION['setup_credentials'])) {
						$setupCredentials = $_SESSION['setup_credentials'];
						// Clear immediately so it only shows once
						unset($_SESSION['setup_credentials']);
					}

					$initialAlert = '';
					if (!empty($_SESSION['alertMsg'])) {
						$initialAlert = trim((string) $_SESSION['alertMsg']);
						// Clear it so it doesn't persist across refreshes
						$_SESSION['alertMsg'] = '';
						unset($_SESSION['alertMsg']);
					}

					// Display setup credentials if available
					if ($setupCredentials !== null) { ?>
						<div class="alert alert-success col-sm-12" style="background-color: #dff0d8; border-color: #d6e9c6; padding: 15px; margin-bottom: 15px;">
							<h4 style="margin-top: 0; color: #3c763d;"><em class="fa-solid fa-check-circle"></em> <?= _translate("Setup Complete!"); ?></h4>
							<p style="margin-bottom: 10px; color: #3c763d;"><?= _translate("Please save your login credentials:"); ?></p>
							<div style="background: #fff; padding: 10px; border-radius: 4px; border: 1px solid #d6e9c6;">
								<p style="margin: 5px 0; font-size: 14px;"><strong><?= _translate("Login ID:"); ?></strong> <code style="background: #f5f5f5; padding: 2px 6px; border-radius: 3px;"><?= htmlspecialchars($setupCredentials['loginId'], ENT_QUOTES, 'UTF-8'); ?></code></p>
								<p style="margin: 5px 0; font-size: 14px;"><strong><?= _translate("Password:"); ?></strong> <code style="background: #f5f5f5; padding: 2px 6px; border-radius: 3px;"><?= htmlspecialchars($setupCredentials['password'], ENT_QUOTES, 'UTF-8'); ?></code></p>
							</div>
							<p style="margin-top: 10px; margin-bottom: 0; font-size: 12px; color: #8a6d3b;"><em class="fa-solid fa-warning"></em> <?= _translate("This message will only be shown once. Please note down your credentials."); ?></p>
						</div>
					<?php }
					?>
					<div id="login-alert"
						class="alert <?= $initialAlert !== '' && $initialAlert !== '0' ? 'alert-warning' : 'alert-danger' ?> col-sm-12"
						style="<?= $initialAlert !== '' && $initialAlert !== '0' ? '' : 'display:none' ?>">
						<?= htmlspecialchars($initialAlert ?: '', ENT_QUOTES, 'UTF-8'); ?>
					</div>
					<form id="loginForm" name="loginForm" class="form-horizontal" method="post"
						action="/login/login-process.php" onsubmit="validateNow();return false;">
						<input type="hidden" name="csrf_token" value="<?= _escapeRequestValue($_SESSION['csrf_token']); ?>" />
						<div style="margin-bottom: 5px" class="input-group hpot">
							<span class="input-group-addon"><em class="fa-solid fa-x"></em></span>
							<input id="labname_<?= MiscUtility::generateRandomNumber(4) ?>" type="text"
								class="form-control" name="labname" value=""
								placeholder="<?= _htmlTranslate('Lab Name'); ?>"
								title="<?= _htmlTranslate('Enter your lab name'); ?>"
								onchange="$('#captcha').show();">
						</div>
						<div style="margin-bottom: 5px" class="input-group">
							<span class="input-group-addon"><em class="fa-solid fa-user"></em></span>
							<input id="username" type="text" class="form-control isRequired" name="username" value=""
								placeholder="<?= _htmlTranslate('Login ID'); ?>"
								title="<?= _htmlTranslate('Enter the login id'); ?>">
						</div>

						<div style="margin-bottom: 5px" class="input-group">
							<span class="input-group-addon"><em class="fa-solid fa-lock"></em></span>
							<input id="password" type="password" class="form-control isRequired" name="password"
								placeholder="<?= _htmlTranslate('Password'); ?>"
								title="<?= _htmlTranslate('Enter your password'); ?>">
						</div>
						<div style="margin-bottom: 5px;display:none" id="captcha">
							<div>
								<img id="capChaw" width="180px" alt="verification" src="/includes/captcha.php" />
								<a onclick="getCaptcha('capChaw');return false;" class="mandatory"><em
										class="fa-solid fa-arrows-rotate"></em> <?= _translate("Get New Image"); ?></a>
							</div>

							<div style="margin-bottom: 5px" class="input-group">
								<span class="input-group-addon"><em class="fa-solid fa-shield-halved"></em></span>
								<input type="text" id="challengeResponse" name="captcha"
									placeholder="<?= _htmlTranslate('Enter the text from the image'); ?>"
									class="form-control"
									title="<?= _htmlTranslate('Enter the text from the image'); ?>." maxlength="40">
							</div>
						</div>

						<div style="margin-top:10px" class="form-group">
							<!-- Button -->
							<div class="col-sm-12 controls">
								<button class="btn btn-lg btn-success btn-block"
									onclick="validateNow();return false;"><?= _translate("Login"); ?></button>
							</div>
						</div>
					</form>
				</div>
			</div>
		</div>
	</div>
	<div style="padding:1% 2%;width:100%;position:absolute;bottom:1.5%;color:#fff;background:rgba(0,0,0,0.1);">
		<small class="pull-right" style="font-weight:bold;">v <?= VERSION; ?></small>
	</div>
	<script type="text/javascript" src="<?= _asset('/assets/js/deforayValidation.js') ?>"></script>
	<script type="text/javascript" src="<?= _asset('/assets/js/jquery.blockUI.js') ?>"></script>
	<script type="text/javascript">
		$.blockUI.defaults.message = '<h3><?= _jsTranslate("Please wait..."); ?></h3>';
	</script>
	<script type="text/javascript">
		let idleTime = 0;

		function resetIdleTimer() {
			idleTime = 0;
		}

		function refreshIfIdle() {
			idleTime++;
			if (idleTime >= 30) { // 30 minutes
				location.reload();
			}
		}
		window.additionalXHRParams = {
			layout: 0,
			'X-CSRF-Token': '<?= _jsStringEscape($_SESSION['csrf_token'] ??= MiscUtility::generateRandomString()); ?>'
		};

		$.ajaxSetup({
			headers: window.additionalXHRParams
		});

		const hasInitialAlert = <?= $initialAlert !== '' && $initialAlert !== '0' ? 'true' : 'false'; ?>;
		let captchaflag = false;
		let captchaLoaded = false;
		let loginInProgress = false;

		function getCaptcha(captchaDivId) {
			captchaLoaded = true;
			$("#" + captchaDivId).attr("src", '/includes/captcha.php?x=' + Math.random());
		}

		// Show the captcha block. The image is fetched only once, so a repeated
		// "captcha required" response does not replace the image the user is reading.
		function showCaptcha() {
			captchaflag = true;
			$('#captcha').show();
			$("#challengeResponse").addClass("isRequired");
			if (!captchaLoaded) {
				getCaptcha('capChaw');
			}
		}

		function triggerShake() {
			const panel = document.getElementById('loginPanel');
			if (!panel) return;
			panel.classList.remove('shake');
			// Force reflow so removing the class resets the animation,
			// allowing repeated shakes.
			void panel.offsetWidth;
			panel.classList.add('shake');
		}

		function validateNow() {
			if (loginInProgress) {
				return false;
			}

			const flag = deforayValidator.init({
				formId: 'loginForm'
			});

			if (!flag) {
				return false;
			}

			loginInProgress = true;

			// WAIT for the server to tell us whether a captcha is needed
			// before deciding whether to submit the form.
			checkLoginAttempts().always(function () {
				const challengeField = $.trim($("#challengeResponse").val());

				if (captchaflag === true) {
					if (challengeField === "") {
						loginInProgress = false;
						alert("<?= _translate("Please enter the code shown in the image.", true); ?>");
						$("#challengeResponse").focus();
						return;
					}

					$.post('/login/check-captcha.php', {
						challenge_field: challengeField,
						format: "html"
					})
						.done(function (data) {
							if (data == 'fail') {
								loginInProgress = false;
								alert("<?= _translate("Text you entered from the image is incorrect. Please try again", true); ?>");
								getCaptcha('capChaw');
								$("#challengeResponse").val("");
							} else {
								$.blockUI();
								document.getElementById('loginForm').submit();
							}
						})
						.fail(function () {
							loginInProgress = false;
							alert("<?= _translate("Could not check the code. Please try again.", true); ?>");
						});
				} else {
					$.blockUI();
					document.getElementById('loginForm').submit();
				}
			});

			return false;
		}

		$(document).ready(function () {
			// Increment the idle time counter every minute.
			setInterval(refreshIfIdle, 60000); // 1 minute

			// Zero the idle timer on mouse movement.
			$(this).mousemove(resetIdleTimer);
			$(this).keypress(resetIdleTimer);

			<?php if (isset(SYSTEM_CONFIG['recency']) && SYSTEM_CONFIG['recency']['crosslogin']) { ?>
				if (sessionStorage.getItem("crosslogin") == "true") {
					<?php $_SESSION['logged'] = false; ?>
					sessionStorage.setItem("crosslogin", "false");
					$('<iframe src="<?= _jsStringEscape(rtrim((string) SYSTEM_CONFIG['recency']['url'], "/") . '/logout'); ?>" frameborder="0" scrolling="no" id="myFrame" style="display:none;"></iframe>').appendTo('body');
				}
			<?php }
			if (isset($_SESSION['alertMsg']) && trim((string) $_SESSION['alertMsg']) !== "") { ?>
				alert(<?= json_encode((string) $_SESSION['alertMsg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>);
				triggerShake();
				<?php $_SESSION['alertMsg'] = '';
				unset($_SESSION['alertMsg']);
			} ?>

			checkLoginAttempts();
			// Check as soon as the user finishes typing the login id, so the captcha
			// shows up BEFORE they press Login. Only "change": leaving the field after
			// typing also fires "blur", which would send a second check.
			$("#username").on('change', function () {
				checkLoginAttempts();
			});
			if (hasInitialAlert) {
				triggerShake();
			}
		});



		function checkLoginAttempts() {
			const loginId = $.trim($("#username").val());
			if (loginId === '') {
				return $.Deferred().resolve().promise();
			}

			// Returns the jqXHR so callers can wait for the result (.always / .done)
			return $.post("/login/check-login-attempts.php", {
				loginId: loginId,
				format: "html"
			})
				.done(function (data) {
					let response = data;
					if (typeof data === "string") {
						try {
							response = JSON.parse(data);
						} catch (e) {
							console.error("Invalid JSON response:", data);
							return;
						}
					}

					if (response.captchaRequired) {
						showCaptcha();
					} else {
						captchaflag = false;
						$("#challengeResponse").removeClass("isRequired");
					}

					if (response.error) {
						alert(response.error);
					}
				})
				.fail(function (jqXHR, textStatus, errorThrown) {
					console.error("Error details:", errorThrown);
				});
		}
	</script>
</body>

</html>