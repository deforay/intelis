<?php

use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

require_once APPLICATION_PATH . '/header.php';

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

$isSuperAdmin = false;
if ((int) $id === 1) {
	$isSuperAdmin = true;
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$roleQuery = "SELECT * FROM roles WHERE role_id= ?";
$roleInfo = $db->rawQueryOne($roleQuery, [$id]);
/* Not allowed to edit the API role or the superadmin role (id 1) */
if ($isSuperAdmin || (isset($roleInfo['role_code']) && $roleInfo['role_code'] == 'API')) {
	header("Location:roles.php");
	return;
}
$activeModules = SystemService::getActiveModules();

$resourcesQuery = "SELECT module,
					GROUP_CONCAT( DISTINCT CONCAT(resources.resource_id,',',resources.display_name)
									ORDER BY resources.display_name SEPARATOR '##' ) as 'module_resources'
					FROM `resources`
					WHERE `module` IN ('" . implode("','", $activeModules) . "')
					GROUP BY `module` ORDER BY `module` ASC";
$rInfo = $db->query($resourcesQuery);

$currentRoleId = (int) $roleInfo['role_id'];
$priQuery = "SELECT * from roles_privileges_map where role_id=" . (int) $id;
$priInfo = $db->query($priQuery);
$priId = [];
if ($priInfo) {
	foreach ($priInfo as $id) {
		$priId[] = $id['privilege_id'];
	}
}
?>
<style>
	.labelName {
		font-size: 13px;
	}


	/* This is just for CodePen. */
	.form {
		max-width: 600px;
		font-family: "Lucida Grande", Tahoma, Verdana, sans-serif;
		font-weight: normal;
		line-height: 1.625;
		margin: 8px auto;
		padding: 16px;
	}

	h2 {
		font-size: 18px;
		margin-bottom: 8px;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-user"></em>
			<?php echo _translate("Edit Role"); ?>
		</h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
					<?php echo _translate("Home"); ?>
				</a></li>
			<li class="active">
				<?php echo _translate("Roles"); ?>
			</li>
		</ol>
	</section>

	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-body">
				<!-- form start -->
				<form method='post' name='roleEditForm' id='roleEditForm' autocomplete="off"
					action="edit-role-helper.php">
					<div class="box-body">
						<?php require APPLICATION_PATH . '/roles/_role-details.php'; ?>
						<div class="role-section">
							<h4 class="role-section-title"><?php echo _translate("Privileges"); ?></h4>
							<p class="role-section-lead"><?php echo _translate("Tick what people in this role can do. Ticking a privilege also ticks the privileges it needs, such as its list page."); ?></p>
							<div class="bs bs-tabs">
								<?php require APPLICATION_PATH . '/roles/_privilege-matrix.php'; ?>
							</div>
						</div>

					</div>
					<!-- /.box-body -->
					<div class="box-footer role-sticky-footer">
						<a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;">
							<?php echo _translate("Submit"); ?>
						</a>
						<a href="roles.php" class="btn btn-default">
							<?php echo _translate("Cancel"); ?>
						</a>
						<span class="priv-summary" id="privSummary" aria-live="polite"></span>
					</div>
					<!-- /.box-footer -->
				</form>
				<!-- /.row -->
			</div>
		</div>
		<!-- /.box -->
	</section>
	<!-- /.content -->
</div>


<script type="text/javascript">
	function validateNow() {
		flag = deforayValidator.init({
			formId: 'roleEditForm'
		});
		if (flag && typeof window.roleAccessTypeChosen === 'function') {
			flag = window.roleAccessTypeChosen();
		}

		if (flag) {
			$.blockUI();
			document.getElementById('roleEditForm').submit();
		}
	}

	function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
		var removeDots = obj.value.replace(/\./g, "");
		removeDots = removeDots.replace(/\,/g, "");
		//str=obj.value;
		removeDots = removeDots.replace(/\s{2,}/g, ' ');

		$.post("/includes/check-duplicate.php", {
			tableName: tableName,
			fieldName: fieldName,
			value: removeDots.trim(),
			fnct: fnct,
			format: "html"
		},
			function (data) {
				if (data === '1') {
					alert(alrt);
					document.getElementById(obj.id).value = "";
				}
			});
	}
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
