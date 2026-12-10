<?php

use App\Utilities\RoleCodeRule;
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
			<div class="box-body">
				<!-- form start -->
				<form method='post' name='roleAddForm' id='roleAddForm' autocomplete="off" action="add-role-helper.php">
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
			formId: 'roleAddForm'
		});
		if (flag && typeof window.roleAccessTypeChosen === 'function') {
			flag = window.roleAccessTypeChosen();
		}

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

		$.post("/includes/check-duplicate.php", {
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
