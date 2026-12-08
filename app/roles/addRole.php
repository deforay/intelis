<?php

use App\Utilities\AccessTypeUtility;
use App\Utilities\RoleCodeRule;
use App\Utilities\RoleNameRule;
use App\Services\CommonService;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;


require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$activeModules = SystemService::getActiveModules();

$resourcesQuery = "SELECT module,
			GROUP_CONCAT(DISTINCT CONCAT(resources.resource_id,',',resources.display_name)
			ORDER BY resources.display_name SEPARATOR '##' ) as 'module_resources'
			FROM `resources` WHERE `module` IN ('" . implode("','", $activeModules) . "') GROUP BY `module` ORDER BY `module` ASC";
$rInfo = $db->query($resourcesQuery);

// The page fills in the Role Code from the name, and keeps it clear of these.
$takenRoleCodes = array_values(array_unique(array_merge(
	array_map(
		static fn($code) => strtoupper(trim((string) $code)),
		array_column($db->rawQuery("SELECT role_code FROM roles WHERE role_code IS NOT NULL"), 'role_code')
	),
	RoleCodeRule::RESERVED
)));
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
			<?php echo _translate("Add Role"); ?>
		</h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
					<?php echo _translate("Home"); ?>
				</a></li>
			<li class="active">
				<?php echo _translate("Add Role"); ?>
			</li>
		</ol>
	</section>

	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
					<?php echo _translate("indicates required fields"); ?> &nbsp;
				</div>
			</div>
			<!-- /.box-header -->
			<div class="box-body">
				<!-- form start -->
				<form class="form-horizontal" method='post' name='roleAddForm' id='roleAddForm' autocomplete="off" action="addRolesHelper.php">
					<div class="box-body">
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="roleName" class="col-lg-4 control-label">
										<?php echo _translate("Role Name"); ?> <span class="mandatory">*</span>
									</label>
									<div class="col-lg-8">
										<input type="text" class="form-control isRequired" id="roleName" data-clean="single-line" name="roleName" maxlength="<?= RoleNameRule::MAX_LENGTH; ?>" placeholder="<?php echo _translate('Role Name'); ?>" title="<?php echo _translate('Please enter a name for this role'); ?>" onblur='checkNameValidation("roles","role_name",this,null,"<?= _jsTranslate("This role name that you entered already exists.Try another role name"); ?>",null)' />
										<p class="help-block"><?= htmlspecialchars(RoleNameRule::hint()); ?></p>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="roleCode" class="col-lg-4 control-label">
										<?php echo _translate("Role Code"); ?> <span class="mandatory">*</span>
									</label>
									<div class="col-lg-8">
										<input type="text" class="form-control isRequired" id="roleCode" data-clean="single-line" name="roleCode" maxlength="<?= RoleCodeRule::MAX_LENGTH; ?>" placeholder="<?php echo _translate('Role Code'); ?>" title="<?php echo _translate('Please enter role code'); ?>" autocomplete="off" />
										<p class="help-block"><?= htmlspecialchars(_translate('Filled in from the role name. You can change it. Use letters, numbers and hyphens.')); ?></p>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="landingPage" class="col-lg-4 control-label">
										<?php echo _translate("Landing Page"); ?>
									</label>
									<div class="col-lg-8">
										<select class="form-control " name='landingPage' id='landingPage' title="<?php echo _translate('Please select landing page'); ?>">
											<option value="">
												<?php echo _translate("-- Select --"); ?>
											</option>
											<option value="/dashboard/index.php">
												<?php echo _translate("Dashboard"); ?>
											</option>
											<?php if ($activeModules !== [] && in_array('vl', $activeModules)) { ?>
												<option value="/vl/requests/addVlRequest.php">
													<?php echo _translate("Add New VL Request"); ?>
												</option>
												<option value="/vl/requests/vl-requests.php">
													<?php echo _translate("VL View Test Requests"); ?>
												</option>
											<?php }
											if ($activeModules !== [] && in_array('eid', $activeModules)) { ?>
												<option value="/eid/requests/eid-add-request.php">
													<?php echo _translate("Add New EID Request"); ?>
												</option>
												<option value="/eid/requests/eid-requests.php">
													<?php echo _translate("EID View Test Requests"); ?>
												</option>
											<?php }
											if ($activeModules !== [] && in_array('covid19', $activeModules)) { ?>
												<option value="/covid-19/requests/covid-19-add-request.php">
													<?php echo _translate("Add New Covid-19 Request"); ?>
												</option>
												<option value="/covid-19/requests/covid-19-requests.php">
													<?php echo _translate("Covid-19 View Test Requests"); ?>
												</option>
											<?php }
											if ($activeModules !== [] && in_array('hepatitis', $activeModules)) { ?>
												<option value="/hepatitis/requests/hepatitis-add-request.php">
													<?php echo _translate("Add New Hepatitis Request"); ?>
												</option>
												<option value='/hepatitis/requests/hepatitis-requests.php'>
													<?php echo _translate("Hepatitis View Test Requests"); ?>
												</option>
											<?php }
											if ($activeModules !== [] && in_array('tb', $activeModules)) { ?>
												<option value=><?php echo _translate("Add New TB Request"); ?></option>
												<option value='/tb/requests/tb-requests.php'>
													<?php echo _translate("TB View Test Requests"); ?>
												</option>
											<?php } ?>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="status" class="col-lg-4 control-label">
										<?php echo _translate("Status"); ?> <span class="mandatory">*</span>
									</label>
									<div class="col-lg-8">
										<select class="form-control isRequired" name='status' id='status' title="<?php echo _translate('Please select the status'); ?>">
											<option value="">
												<?php echo _translate("-- Select --"); ?>
											</option>
											<option value="active">
												<?php echo _translate("Active"); ?>
											</option>
											<option value="inactive">
												<?php echo _translate("Inactive"); ?>
											</option>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<?php if ($general->isSTSInstance()): ?>
								<div class="form-group">
									<label for="accessType" class="col-lg-4 control-label">
										<?php echo _translate("Access Type"); ?> <span class="mandatory">*</span>
									</label>
									<div class="col-lg-8">
										<select class="form-control isRequired" name='accessType' id='accessType' title="<?php echo _translate('Please select access type'); ?>">
											<option value="">
												<?php echo _translate("-- Select --"); ?>
											</option>
											<option value="testing-lab">
												<?php echo _translate("Testing Lab (Cloud LIS access)"); ?>
											</option>
											<option value="collection-site">
												<?php echo _translate("Collection Site (STS access)"); ?>
											</option>
										</select>
										<p class="help-block" style="margin-bottom: 4px;"><strong><?= htmlspecialchars(AccessTypeUtility::accessName(AccessTypeUtility::TESTING_LAB)); ?>:</strong> <?= htmlspecialchars(AccessTypeUtility::description(AccessTypeUtility::TESTING_LAB)); ?></p>
										<p class="help-block" style="margin-top: 0;"><strong><?= htmlspecialchars(AccessTypeUtility::accessName(AccessTypeUtility::COLLECTION_SITE)); ?>:</strong> <?= htmlspecialchars(AccessTypeUtility::description(AccessTypeUtility::COLLECTION_SITE)); ?></p>
									</div>
								</div>
								<?php else: ?>
								<input type="hidden" name="accessType" id="accessType" value="testing-lab">
								<?php endif; ?>
							</div>
						</div>
						<fieldset>
							<hr style="margin: 18px 0 14px;">
							<h4 style="font-weight: bold; margin: 0 0 6px;"><?php echo _translate("Privileges"); ?></h4>
							<p class="text-muted" style="margin: 0 0 14px;">
								<?php echo _translate('Unless you choose the access privilege, the people belonging to this role will not be able to access other privileges like add, edit etc.'); ?>.
							</p>
							<div class="bs bs-tabs">
								<?php require APPLICATION_PATH . '/roles/_privilege-matrix.php'; ?>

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
						<span class=\"priv-summary\" id=\"privSummary\" aria-live=\"polite\"></span>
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
			formId: 'roleAddForm'
		});

		if (flag) {
			$.blockUI();
			document.getElementById('roleAddForm').submit();
		}
	}

	function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
		var removeDots = obj.value.replace(/\./g, "");
		removeDots = removeDots.replace(/\,/g, "");
		//str=obj.value;
		removeDots = removeDots.replace(/\s{2,}/g, ' ');

		if (removeDots.trim() == "") {
			return;
		}

		$.post("/includes/checkDuplicate.php", {
				tableName: tableName,
				fieldName: fieldName,
				value: removeDots.trim(),
				fnct: fnct,
				format: "html"
			},
			function(data) {
				if (data === '1') {
					alert(alrt);
					document.getElementById(obj.id).value = "";
				}
			});
	}

	// Role Code: made from the role name as it is typed ("TB Monitoring" ->
	// TB-MON), until the user types a code of their own. Same rule as
	// RoleCodeRule on the server, which applies it again on save.
	(function() {
		const MAX = <?= (int) RoleCodeRule::MAX_LENGTH; ?>;
		const taken = new Set(<?= json_encode($takenRoleCodes, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>);
		const $name = $('#roleName');
		const $code = $('#roleCode');
		let typedByUser = false;

		const words = function(text) {
			return String(text || '').trim()
				.normalize('NFD').replace(/[\u0300-\u036f]/g, '')
				.toUpperCase().replace(/[^A-Z0-9]+/g, '-').replace(/^-+|-+$/g, '');
		};
		const normalize = function(text) {
			return words(text).slice(0, MAX).replace(/-+$/, '');
		};
		const unique = function(code) {
			if (!taken.has(code)) return code;
			for (let n = 2;; n++) {
				const suffix = '-' + n;
				const candidate = code.slice(0, MAX - suffix.length).replace(/-+$/, '') + suffix;
				if (!taken.has(candidate)) return candidate;
			}
		};
		// Words of up to four letters stay whole, longer ones keep three;
		// a word with a digit stays whole (RoleCodeRule::fromName).
		const shorten = function(text) {
			// Shortened before the length cap, so a long name keeps its last words.
			return words(text).split('-').filter(Boolean)
				.map(function(w) { return (w.length > 4 && /^[A-Z]+$/.test(w)) ? w.slice(0, 3) : w; })
				.join('-').slice(0, MAX).replace(/-+$/, '');
		};
		const fromName = function() {
			const code = shorten($name.val());
			return /[A-Z]/.test(code) ? unique(code) : '';
		};

		$name.on('input', function() {
			if (!typedByUser) $code.val(fromName());
		});
		$code.on('input', function() {
			// Emptying the field hands it back to the name.
			typedByUser = $code.val().trim() !== '';
			if (!typedByUser) $code.val(fromName());
		}).on('blur', function() {
			if (!typedByUser) return;
			const code = normalize($code.val());
			// A code with no letter, such as 123, is replaced by one from the name.
			$code.val(/[A-Z]/.test(code) ? unique(code) : fromName());
			typedByUser = $code.val() !== '';
		});
	})();
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
