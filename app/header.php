<?php
// header.php
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\AppMenuService;
use App\Services\TestSettingsMenu;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Utilities\JsonUtility;
use App\Utilities\MemoUtility;
use App\Utilities\RenamedPages;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);
// Reset query counters on page reload
$db->forgetCachedCounts();

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

if ($db->isConnected() === false) {
	throw new SystemException("Database connection failed. Please check your database settings", 500);
}

// Page usage tracking. Only real pages include header.php, so this counts
// pages and not AJAX round trips. The call never throws.
(ContainerRegistry::get(App\Services\PageUsageService::class))->recordPageOpen();
$_SESSION['modules'] ??= [];
$arr = $general->getGlobalConfig();
$sarr = $general->getSystemConfig();

$skin = "skin-blue";


$shortCode = 'LIS';
$logoName = "<img src='/assets/img/flask.png' style='margin-top:-5px;max-width:22px;'> <span style=''>$shortCode</span>";
$smallLogoName = "<img src='/assets/img/flask.png'>";
$systemDisplayName = _translate("Lab Sample Management Module");
$shortName = _translate("Sample Management");
if ($general->isSTSInstance()) {
	$skin = "skin-red";
	$shortCode = 'STS';
	$systemDisplayName = _translate("Sample Tracking System");
	$logoName = "<span class='fa fa-medkit'></span> $shortCode";
	$smallLogoName = "<span class='fa fa-medkit'></span>";
	$shortName = _translate("Sample Tracking");

	// A testing-lab user works the lab (LIS) side of the STS. Give it a
	// distinct skin so it reads apart from both the red STS-admin view and
	// the blue standalone LIS.
	if (($_SESSION['accessType'] ?? '') === 'testing-lab') {
		$skin = "skin-purple";
		$shortCode = "Cloud LIS";
		$logoName = "<img src='/assets/img/flask.png' style='margin-top:-5px;max-width:22px;'> <span style=''>$shortCode</span>";
		$smallLogoName = "<img src='/assets/img/flask.png'>";
		$systemDisplayName = _translate("Lab Sample Management Module");
		$shortName = _translate("Sample Management");
	}
}

$systemDisplayName = (SYSTEM_CONFIG['instance-name'] != null || SYSTEM_CONFIG['instance-name'] != '') ? SYSTEM_CONFIG['instance-name'] : $systemDisplayName;


/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');

$countryCode = $arr['default_phone_prefix'] ?? '';
$maxPhoneLength = $_SESSION['maxPhoneLength'] ??= strlen((string) $countryCode) + (_castVariable($arr['max_phone_length'] ?? null, 'int') ?? 15);

$_SESSION['menuItems'] ??= (ContainerRegistry::get(AppMenuService::class))->getMenu();

// Test Settings and its pages show their own menu in place of the main one.
$testSettingsMenu = TestSettingsMenu::fromMenu($_SESSION['menuItems']);
$testSettingsPlace = $testSettingsMenu?->locate(
	(string) parse_url((string) (AppRegistry::get('currentRequestURI') ?? ''), PHP_URL_PATH),
	is_string($_GET['testType'] ?? null) ? $_GET['testType'] : ''
);

$locale = $_SESSION['APP_LOCALE'] ?? 'en_US';
$langCode = explode('_', (string) $locale)[0]; // Gets 'en' from 'en_US'
?>
<!DOCTYPE html>
<html lang="<?= $langCode; ?>" translate="no">

<head>
	<meta charset="utf-8" />
	<meta http-equiv="X-UA-Compatible" content="IE=edge" />
	<title>
		<?= _escapeRequestValue($title ?? $shortCode) . " | " . "InteLIS | " . _escapeRequestValue($shortName); ?>
	</title>
	<meta name="google" content="notranslate">
	<meta name="google-translate-customization" content="0">
	<meta http-equiv="Content-Language" content="<?= $langCode; ?>">
	<meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">
	<meta name="viewport" content="width=1024">

	<?php
	$iconType = $general->isSTSInstance() ? 'sts' : 'lis';
	?>

	<link rel="apple-touch-icon" sizes="180x180" href="<?= _asset('/assets/' . $iconType . '-icons/apple-touch-icon.png') ?>">
	<link rel="icon" type="image/png" sizes="32x32" href="<?= _asset('/assets/' . $iconType . '-icons/favicon-32x32.png') ?>">
	<link rel="icon" type="image/png" sizes="16x16" href="<?= _asset('/assets/' . $iconType . '-icons/favicon-16x16.png') ?>">
	<link rel="manifest" href="<?= _asset('/assets/' . $iconType . '-icons/site.webmanifest') ?>">

	<!-- First, so it also sees a stylesheet or script below that fails to load. -->
	<script type="text/javascript" src="<?= _asset('/assets/js/error-logger.js') ?>"></script>
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/fonts.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui.min.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui-timepicker-addon.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/AdminLTE.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/skins/_all-skins.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/select2.min.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/deforayModal.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery.fastconfirm.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/components-rounded.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/select2.live.min.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css"
		href="<?= _asset('/assets/css/style.css') ?>" />
	<link rel="stylesheet" type="text/css"
		href="<?= _asset('/assets/css/toastify.min.css') ?>">
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/css/summernote.min.css') ?>">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/selectize.css') ?>" />

	<script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
	<script type="text/javascript">
		// Until the page's tables start, an empty table shows a grey line instead
		// of its "Loading" text (style.css). Some grids start on window load, not
		// on ready, so the class goes one tick after the page has loaded.
		document.documentElement.classList.add('dt-booting');
		window.addEventListener('load', function() {
			setTimeout(function() {
				document.documentElement.classList.remove('dt-booting');
			}, 0);
		});
	</script>
	<script type="text/javascript" src="<?= _asset('/assets/js/jquery-ui.min.js') ?>"></script>
	<script type="text/javascript"
		src="<?= _asset('/assets/js/deforayModal.js') ?>"></script>
	<script type="text/javascript" src="<?= _asset('/assets/js/jquery.fastconfirm.js') ?>"></script>
	<script type="text/javascript"
		src="<?= _asset('/assets/js/utils.js') ?>"></script>
	<script type="text/javascript">
		// Prefix for anything a page keeps in localStorage that belongs to the
		// signed-in user (dismissals, saved filters), so the next user on a shared
		// browser starts clean.
		window.IntelisUserKey = <?= json_encode(empty($_SESSION['userId']) ? 'anonymous' : hash('sha256', 'browser-storage|' . $_SESSION['userId'])) ?>;
	</script>

</head>
<style>
	.content-header {
		margin-top: 50px;
	}

	/* Names the module on pages every module shares (batches, manifests, result
	   import), so a user on the CD4 batch page can see it is not the TB one. */
	.content-header>h1>small.module-heading-tag {
		display: inline-block;
		margin-left: 8px;
		padding: 3px 9px;
		border-radius: 3px;
		background: #3c8dbc;
		color: #fff;
		font-size: 14px;
		font-weight: 600;
		vertical-align: middle;
	}

	input.checkNum:invalid {
		border: 1px solid red;
	}

	/* The theme draws a dropdown's pointer at its left edge unless the menu is
	   "pull-right"; the Exports menu opens to the left, so point at its icon. */
	#exportJobsMenu > .dropdown-menu:before {
		left: auto;
		right: 15px;
	}

	#exportJobsMenu > .dropdown-menu:after {
		left: auto;
		right: 16px;
	}
</style>

<body class="hold-transition <?= $skin; ?> sidebar-mini notranslate" id="lis-body" translate="no">
	<script>
		// Open with the sidebar collapsed if the user collapsed it last time
		// (main.js.php saves the choice). Runs before the page paints, so the
		// sidebar does not open and then snap shut.
		try {
			if (localStorage.getItem('sidebarCollapsed') === 'yes' && window.innerWidth > 767) {
				document.body.classList.add('sidebar-collapse');
			}
		} catch (e) { /* storage blocked: open expanded */ }
	</script>

	<div class="wrapper">

		<header class="main-header">

			<a href="<?= $_SESSION['landingPage']; ?>" class="logo" style="position:fixed;top:10;">
				<span class="logo-mini"><strong>
						<?= $smallLogoName; ?>
					</strong></span>
				<span class="logo-lg" style="font-weight:bold;">
					<?= $logoName; ?>
				</span>
			</a>

			<nav class="navbar" style="position:fixed;top:10;left:0;right:0;">
				<!-- Sidebar toggle button-->
				<a href="#" class="sidebar-toggle" data-toggle="push-menu" role="button">
					<span class="sr-only">Toggle navigation</span>
				</a>

				<ul class="nav navbar-nav">
					<li>
						<a href="javascript:void(0);return false;">
							<span style="text-transform: uppercase;font-weight:600;">
								<?= $systemDisplayName; ?>
							</span>
						</a>
					</li>
				</ul>
				<div class="navbar-custom-menu">
					<ul class="nav navbar-nav">
						<?php if (!empty(SYSTEM_CONFIG['recency']['crosslogin']) && SYSTEM_CONFIG['recency']['crosslogin'] === true && !empty(SYSTEM_CONFIG['recency']['url'])) {
							?>
							<li class="user-menu">
								<a onclick="setCrossLogin();"
									href="<?= rtrim((string) SYSTEM_CONFIG['recency']['url'], "/") . '/login?u=' . base64_encode((string) $_SESSION['loginId']) . '&t=' . ($_SESSION['crossLoginPass']) . '&name=' . base64_encode((string) $_SESSION['userName']); ?>"
									class="btn btn-link"><i class="fa-solid fa-arrow-up-right-from-square"></i>
									<?= _translate('Recency'); ?>
								</a>
							</li>
						<?php } ?>

						<?php // Background export progress; filled in and shown by /assets/js/export-jobs.js. ?>
						<li class="dropdown" id="exportJobsMenu" style="display:none;">
							<a href="#" class="dropdown-toggle" data-toggle="dropdown" title="<?= _htmlTranslate('Exports'); ?>">
								<i class="fa-solid fa-file-arrow-down" id="exportJobsIcon"></i>
								<span class="label label-warning" id="exportJobsCount"></span>
							</a>
							<ul class="dropdown-menu dropdown-menu-right" style="width:340px;max-width:calc(100vw - 32px);padding:0;">
								<li class="header" style="padding:8px 12px;font-weight:600;border-bottom:1px solid #f4f4f4;display:flex;justify-content:space-between;align-items:center;">
									<span><?= _htmlTranslate('Exports'); ?></span>
									<?php // Wrapped in a span so the dropdown's "li > a" menu-item styling does not make it a block button. ?>
									<span>
										<a href="javascript:void(0);" id="exportJobsClearAll" style="display:none;font-weight:normal;font-size:12px;padding:0;background:none;color:#3c8dbc;text-decoration:underline;">
											<?= _htmlTranslate('Clear all'); ?>
										</a>
									</span>
								</li>
								<li id="exportJobsList" style="padding:8px;max-height:60vh;overflow-y:auto;"></li>
							</ul>
						</li>

						<?php // Filled by includes/_page-notices.php: every notice for this user, on every page. ?>
						<li class="dropdown notices-menu" id="noticesMenu" style="display:none;">
							<a href="#" class="dropdown-toggle" data-toggle="dropdown" title="<?= _htmlTranslate('Notifications'); ?>" aria-label="<?= _htmlTranslate('Notifications'); ?>">
								<i class="fa-regular fa-bell notices-bell"></i>
								<span class="label notices-count"></span>
							</a>
							<ul class="dropdown-menu dropdown-menu-right notices-dropdown">
								<li class="notices-dropdown-header"><?= _htmlTranslate('Waiting for you'); ?></li>
								<li class="notices-dropdown-list"></li>
							</ul>
						</li>
						<li class="dropdown user user-menu">
							<?php
							// The role under the name, to help when troubleshooting a user's view.
							// The navbar logo already shows Cloud LIS or STS.
							$navRoleLine = trim((string) ($_SESSION['roleName'] ?? ''));
							?>
							<a href="#" class="dropdown-toggle<?= $navRoleLine !== '' ? ' has-identity' : ''; ?>" data-toggle="dropdown">
								<i class="fa-solid fa-hospital-user"></i>
								<span class="hidden-xs user-identity">
									<span class="user-identity-name"><?= _escapeRequestValue($_SESSION['userName'] ?? ''); ?></span>
									<?php if ($navRoleLine !== ''): ?>
										<span class="user-identity-role"><?= _escapeRequestValue($navRoleLine); ?></span>
									<?php endif; ?>
								</span>
								<i class="fa-solid fa-circle is-remote-server-reachable"
									style="font-size:1em;display:none;"></i>
							</a>
							<ul class="dropdown-menu">
								<?php
								if (!empty($arr['edit_profile']) && $arr['edit_profile'] == 'yes') {
									?>
									<li class="user-footer">
										<a href="/users/edit-profile.php">
											<i class="fa-solid fa-user-pen" aria-hidden="true"></i>
											<?= _htmlTranslate("Edit Profile"); ?>
										</a>
									</li>
								<?php } ?>
								<li class="user-footer">
									<a href="/users/change-password.php">
										<i class="fa-solid fa-key" aria-hidden="true"></i>
										<?= _htmlTranslate("Change Password"); ?>
									</a>
								</li>
								<li class="user-footer">
									<a href="/login/logout.php">
										<i class="fa-solid fa-right-from-bracket" aria-hidden="true"></i>
										<?= _htmlTranslate("Sign out"); ?>
									</a>
								</li>
							</ul>
						</li>
					</ul>
				</div>
			</nav>

		</header>

		<!-- Left side column. contains the logo and sidebar -->
		<aside class="main-sidebar<?= $testSettingsPlace === null ? '' : ' ts-sidebar'; ?>" style="top:0 !important;">
			<section class="sidebar">
				<?php if (isset($arr['logo']) && trim((string) $arr['logo']) !== "" && file_exists('uploads' . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $arr['logo'])) { ?>
					<div class="user-panel">
						<div>
							<img src="/uploads/logo/<?= $arr['logo']; ?>" alt="Logo" style="max-width:120px;">
						</div>
					</div>
				<?php } ?>
				<?php if ($testSettingsPlace !== null) {
					require APPLICATION_PATH . '/_test-settings-menu.php';
				} else { ?>
				<ul class="sidebar-menu" data-widget="tree">
					<?php
					foreach ($_SESSION['menuItems'] as $menu) {
						if ($menu['has_children'] == 'yes' && empty($menu['children'])) {
							// Supposed to have children but does not have?
							// Continue to next menu. We dont need this one
							continue;
						}
						$classNames = trim((string) ($menu['additional_class_names'] ?? '' . ($menu['has_children'] == "yes" ? ' treeview' : '')));

						if ($menu['is_header'] == 'yes') {
							// data-module gives the section its short tag in the collapsed sidebar (main.js.php).
							echo '<li class="header" data-module="' . _escapeRequestValue($menu['module'] ?? '') . '">' . _translate($menu['display_text']);
						} else {
							?>

							<li class="<?= $classNames; ?>">
								<?php
								$href = ($menu['has_children'] === 'yes') ? '#' : RenamedPages::currentLink((string) $menu['link']);
								?>
								<a href="<?= $href ?>">
									<i class="<?= $menu['icon'] ?>"></i>
									<span><?= _translate($menu['display_text']); ?></span>
									<?php if ($menu['has_children'] === 'yes') { ?>
										<span class="pull-right-container">
											<i class="fa fa-angle-left pull-right"></i>
										</span>
									<?php } ?>
								</a>

							<?php } ?>
							<?php if ($menu['has_children'] == "yes") {
								if ($menu['is_header'] == 'no') { ?>
									<ul class="treeview-menu">
										<?php
								}

								foreach ($menu['children'] as $subMenu) {
									$subMenuHasChildren = false;
									if ($subMenu['has_children'] == 'yes' && !empty($subMenu['children'])) {
										$subMenuHasChildren = true;
									}
									$innerPages = '';
									if (!empty($subMenu['inner_pages'])) {
										$dataInnerPages = array_map(RenamedPages::currentLink(...), explode(',', (string) $subMenu['inner_pages']));
										$dataInnerPages = implode(';', array_map('base64_encode', $dataInnerPages));
										$innerPages = "data-inner-pages='$dataInnerPages'";
									} ?>
										<li class="<?= $subMenuHasChildren ? 'treeview' : ''; ?>">
											<?php $subHref = $subMenuHasChildren ? '#' : RenamedPages::currentLink((string) $subMenu['link']); ?>
											<a href="<?= $subHref; ?>" <?= $innerPages; ?>>
												<i class="<?= $subMenu['icon'] ?>"></i>&nbsp;
												<span>
													<?= _translate($subMenu['display_text']); ?>
												</span>
												<?php if ($subMenuHasChildren) { ?>
													<span class="pull-right-container">
														<i class="fa-solid fa-angle-left pull-right"></i>
													</span>
												<?php } ?>
											</a>
											<?php if ($subMenuHasChildren) { ?>
												<ul class="treeview-menu">
													<?php
													foreach ($subMenu['children'] as $childMenu) {
														$innerPages = '';
														if (!empty($childMenu['inner_pages'])) {
															$dataInnerPages = array_map(RenamedPages::currentLink(...), explode(',', (string) $childMenu['inner_pages']));
															$dataInnerPages = implode(';', array_map('base64_encode', $dataInnerPages));
															$innerPages = "data-inner-pages='$dataInnerPages'";
														}
														?>
														<li class="<?= $childMenu['additional_class_names'] ?>">
															<a href="<?= RenamedPages::currentLink((string) $childMenu['link']) ?>" <?= $innerPages; ?>>
																<i class="<?= $childMenu['icon'] ?>"></i>
																<?= _translate($childMenu['display_text']); ?>
															</a>
														</li>
														<?php
													}
													?>
												</ul>
											<?php } ?>
										</li>
										<?php

								} ?>
									<?php if ($menu['is_header'] == 'no') { ?>
									</ul>
								<?php } ?>
							<?php } ?>

						</li>

					<?php }

					?>
				</ul>
				<?php } ?>

			</section>
			<!-- /.sidebar -->
		</aside>

		<!-- content-wrapper -->
		<div id="dDiv" class="dialog" hidden>
			<div class="dfy-modal" role="dialog" aria-modal="true">
				<button type="button" class="dfy-modal__close" aria-label="Close" onclick="closeModal()">×</button>
				<iframe id="dFrame" src="" title="LIS Content" class="dfy-modal__iframe" loading="lazy"
					referrerpolicy="no-referrer"></iframe>
				<div id="dfy-modal-fallback" class="dfy-modal__fallback" hidden>
					<?= _translate("Unable to load this page or resource"); ?>
				</div>
			</div>
		</div>