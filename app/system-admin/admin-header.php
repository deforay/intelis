<?php


$logoName = "<img src='/assets/img/flask.png' style='margin-top:-5px;max-width:22px;'> <span style=''>VLSM</span>";
$smallLogoName = "<img src='/assets/img/flask.png'>";
$systemDisplayName = _translate("Viral Load Sample Management");
$skin = "skin-blue";

?>
<!DOCTYPE html>
<html lang="en-US">

<head>
	<meta charset="utf-8" />
	<meta http-equiv="X-UA-Compatible" content="IE=edge" />
	<title><?php echo (isset($title) && $title != null && $title != "") ? $title : "VLSM | Viral Load LIS" ?></title>
	<!-- Tell the browser to be responsive to screen width -->
	<meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/fonts.css') ?>" />

	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui.min.css') ?>" />
	<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui-timepicker-addon.css') ?>" />

	<!-- Bootstrap 3.3.6 -->
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">
	<!-- Font Awesome -->
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">

	<!-- Ionicons -->
	<!--<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/ionicons/2.0.1/css/ionicons.min.css">-->
	<!-- DataTables -->
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.css') ?>">
	<!-- Theme style -->
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/css/AdminLTE.min.css') ?>">
	<!-- AdminLTE Skins. Choose a skin from the css/skins
       folder instead of downloading all of them to reduce the load. -->
	<link rel="stylesheet" type="text/css" href="<?= _asset('/assets/css/skins/_all-skins.min.css') ?>">
	<!-- iCheck -->

	<link href="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.css') ?>" rel="stylesheet" />

	<link href="<?= _asset('/assets/css/select2.min.css') ?>" rel="stylesheet" />
	<link href="<?= _asset('/assets/css/style.css') ?>" rel="stylesheet" />
	<link href="<?= _asset('/assets/css/deforayModal.css') ?>" rel="stylesheet" />
	<link href="<?= _asset('/assets/css/jquery.fastconfirm.css') ?>" rel="stylesheet" />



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

	<!-- Latest compiled and minified JavaScript -->

	<script type="text/javascript" src="<?= _asset('/assets/js/jquery-ui.min.js') ?>"></script>
	<script type="text/javascript" src="<?= _asset('/assets/js/utils.js') ?>"></script>
	<script src="<?= _asset('/assets/js/deforayModal.js') ?>"></script>
	<script src="<?= _asset('/assets/js/jquery.fastconfirm.js') ?>"></script>
	<style>
		.dataTables_wrapper {
			position: relative;
			clear: both;
			overflow-x: scroll !important;
			overflow-y: visible !important;
			padding: 15px 0 !important;
		}

		.select2-selection__choice__remove {
			color: red !important;
		}

		.select2-container--default .select2-selection--multiple .select2-selection__choice {
			background-color: #00c0ef;
			border-color: #00acd6;
			color: #fff !important;
			font-family: helvetica, arial, sans-serif;
		}
	</style>
</head>

<body class="hold-transition <?php echo $skin; ?> sidebar-mini">
	<div class="wrapper">
		<header class="main-header">
			<!-- Logo -->
			<a href="#" class="logo">
				<!-- mini logo for sidebar mini 50x50 pixels -->
				<span class="logo-mini"><strong><?php echo $smallLogoName; ?></strong></span>
				<!-- logo for regular state and mobile devices -->
				<span class="logo-lg" style="font-weight:bold;"><?php echo $logoName; ?></span>
			</a>
			<!-- Header Navbar: style can be found in header.less -->
			<nav class="navbar navbar-static-top">
				<!-- Sidebar toggle button-->
				<a href="#" class="sidebar-toggle" data-toggle="offcanvas" role="button">
					<span class="sr-only">Toggle navigation</span>
				</a>
				<ul class="nav navbar-nav">
					<li>
						<a href="javascript:void(0);return false;"><span style="text-transform: uppercase;font-weight:600;"><?php echo $systemDisplayName; ?></span></a>
					</li>
				</ul>
				<div class="navbar-custom-menu">
					<ul class="nav navbar-nav">
						<li class="dropdown user user-menu">
							<a href="#" class="dropdown-toggle" data-toggle="dropdown">
								<img src="/assets/img/default-user.png" class="user-image" alt="User Image">
								<span class="hidden-xs"><?php if (isset($_SESSION['_systemAdmin']['userName'])) {
															echo _escapeRequestValue($_SESSION['_systemAdmin']['userName']);
														} ?></span>
							</a>
							<ul class="dropdown-menu">
								<!-- Menu Footer-->
								<li class="user-footer">
									<a href="/system-admin/edit-config/reset-password.php" class=""><?php echo _translate("Change Password"); ?></a>
								</li>
								<li class="user-footer">
									<a href="/system-admin/login/logout.php" class=""><?php echo _translate("Sign out"); ?></a>
								</li>
							</ul>
						</li>
					</ul>
				</div>
			</nav>
		</header>
		<!-- Left side column. contains the logo and sidebar -->
		<aside class="main-sidebar">
			<!-- sidebar: style can be found in sidebar.less -->
			<section class="sidebar">
				<!-- sidebar menu: : style can be found in sidebar.less -->
				<!-- Sidebar user panel -->
				<ul class="sidebar-menu">
					<li class="treeview manage">
						<a href="#">
							<em class="fa-solid fa-gears"></em>
							<span><?php echo _translate("Admin"); ?></span>
							<span class="pull-right-container">
								<em class="fa-solid fa-angle-left pull-right"></em>
							</span>
						</a>
						<ul class="treeview-menu">
							<li class="allMenu systemConfigmenu">
								<a href="/system-admin/edit-config/index.php"><em class="fa-regular fa-circle"></em> <?php echo _translate("System Configuration"); ?></a>
							</li>
						</ul>
						<ul class="treeview-menu">
							<li class="allMenu instanceOverviewMenu">
								<a href="/system-admin/instance-overview/instance-index.php"><em class="fa-regular fa-circle"></em> <?php echo _translate("Instance Overview"); ?></a>
							</li>
						</ul>
						<ul class="treeview-menu">
							<li class="allMenu apiStatsMenu">
								<a href="/system-admin/api-stats/api-stats.php"><em class="fa-regular fa-circle"></em> <?php echo _translate("API Stats"); ?></a>
							</li>
						</ul>
						<ul class="treeview-menu">
							<li class="allMenu userLoginMenu">
								<a href="/system-admin/user-login-history/user-login-index.php"><em class="fa-regular fa-circle"></em> <?php echo _translate("User Login History"); ?></a>
							</li>
						</ul>
						<ul class="treeview-menu">
							<li class="allMenu resetPasswordMenu">
								<a href="/system-admin/reset-password/reset-password.php"><em class="fa-regular fa-circle"></em> <?php echo _translate("Reset Password"); ?></a>
							</li>
						</ul>
						<ul class="treeview-menu">
							<li class="allMenu logoutMenu">
								<a href="/system-admin/login/logout.php" class=""><em class="fa-regular fa-circle"></em> <?php echo _translate("Sign out"); ?></a>
							</li>
						</ul>
					</li>
					<!---->
				</ul>
			</section>
			<!-- /.sidebar -->
		</aside>
		<!-- content-wrapper -->
		<!-- content-wrapper -->
		<div id="dDiv" class="dialog" hidden>
			<div class="dfy-modal" role="dialog" aria-modal="true">
				<button type="button" class="dfy-modal__close" aria-label="Close" onclick="closeModal()">×</button>
				<iframe id="dFrame" src="" title="LIS Content" class="dfy-modal__iframe" loading="lazy" referrerpolicy="no-referrer"></iframe>
				<div id="dfy-modal-fallback" class="dfy-modal__fallback" hidden>
					<?= _translate("Unable to load this page or resource"); ?>
				</div>
			</div>
		</div>