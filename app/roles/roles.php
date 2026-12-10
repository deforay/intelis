<?php

use App\Services\CommonService;
use App\Utilities\AccessTypeUtility;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

$title = _translate("Roles");

require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$activeModules = SystemService::getActiveModules();

// Only an STS has two kinds of role: Cloud LIS (testing lab) and STS (collection site).
$showAccess = $general->isSTSInstance();
// The Cloud LIS / STS filter only once there is a Cloud LIS role to filter on.
$showAccessFilter = $showAccess && AccessTypeUtility::hasCloudLisRoles($db);

$mode = " AND (p.show_mode like 'always')";
if ($general->isSTSInstance()) {
    $mode = " AND (p.show_mode like 'sts' or p.show_mode like 'always')";
} elseif ($general->isLISInstance()) {
    $mode = " AND (p.show_mode like 'lis' or p.show_mode like 'always')";
}

$permissions = [];
if ($activeModules !== []) {
    $permQuery = "SELECT p.privilege_id,
                CONCAT(r.display_name, ' - ', p.display_name) as permission_name
                FROM privileges as p
                INNER JOIN resources as r ON r.resource_id = p.resource_id
                WHERE r.module IN ('" . implode("','", $activeModules) . "') $mode
                ORDER BY r.display_name ASC, p.display_order ASC";
    $permissions = $db->rawQuery($permQuery);
}
?>

<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h1><em class="fa-solid fa-user"></em> <?php echo _translate("Roles"); ?></h1>
    <ol class="breadcrumb">
      <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
      <li class="active"><?php echo _translate("Roles"); ?></li>
    </ol>
  </section>

  <!-- Main content -->
  <section class="content">
    <div class="row">
      <div class="col-xs-12">
        <div class="box">
          <div class="box-header with-border">
            <?php if (_isAllowed("/roles/add-role.php")) { ?>
              <a href="add-role.php" class="btn btn-primary pull-right" style="margin-left: 1%;"> <em class="fa-solid fa-plus"></em>
                <?php echo _translate("Add Role"); ?></a>
            <?php } ?>
            <button class="btn btn-ghost btn-icon pull-right" data-toggle="collapse" data-target="#advanceFilter"
              aria-expanded="false" aria-controls="advanceFilter">
              <em class="fa fa-filter"></em><span class="text"><?= _translate("Advanced Search") ?></span>
            </button>
          </div>
          <div id="advanceFilter" class="collapse" style="padding: 10px 10px 0; border-bottom: 1px solid #f4f4f4;">
            <table class="table" aria-describedby="table" aria-hidden="true">
              <tbody>
                <tr>
                  <td><strong><?= _translate("Permission"); ?>&nbsp;:</strong></td>
                  <td colspan="3">
                    <select class="form-control select2-element" id="permission" name="permission"
                      style="width:100%;" title="<?php echo _htmlTranslate('Filter roles having this permission enabled'); ?>">
                      <option value=""><?php echo _translate("-- Select Permission --"); ?></option>
                      <?php foreach ($permissions as $permission) { ?>
                        <option value="<?= _escapeRequestValue($permission['privilege_id']); ?>">
                          <?php echo _translate($permission['permission_name']); ?></option>
                      <?php } ?>
                    </select>
                  </td>
                </tr>
                <tr>
                  <td colspan="4">&nbsp;<input type="button" onclick="searchResultData();" value="<?= _translate("Search"); ?>"
                      class="btn btn-success btn-sm">
                    <button class="btn btn-danger btn-sm"
                      onclick="document.location.href = document.location"><span><?= _translate("Reset"); ?></span></button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <!-- /.box-header -->
          <div class="box-body">
            <?= AccessTypeUtility::filterChipsMarkup('listChips', $showAccessFilter); ?>
            <p class="list-chips-hint" id="listChipsHint" style="display: none;"></p>
            <div style="height: 12px;"></div>
            <table aria-describedby="table" id="roleDataTable" class="table table-bordered table-striped"
              aria-hidden="true">
              <thead>
                <tr>
                  <th><?php echo _translate("Role"); ?></th>
                  <?php if ($showAccess): ?>
                    <th><?php echo _translate("Access"); ?></th>
                  <?php endif; ?>
                  <th scope="row"><?php echo _translate("Status"); ?></th>
                  <th><?php echo _translate("Users"); ?></th>
                  <?php if (_isAllowed("/roles/edit-role.php")) { ?>
                    <th><?php echo _translate("Action"); ?></th>
                  <?php } ?>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td colspan="6" class="dataTables_empty"><?php echo _translate("Loading data from server"); ?></td>
                </tr>
              </tbody>

            </table>
          </div>
          <!-- /.box-body -->
        </div>
        <!-- /.box -->
      </div>
      <!-- /.col -->
    </div>
    <!-- /.row -->
  </section>
  <!-- /.content -->
</div>
<script src="<?= _asset('/assets/js/list-chips.js'); ?>"></script>
<script>
  var oTable = null;
  var accessHints = {
    '': '',
    'testing-lab': <?= json_encode(AccessTypeUtility::accessName(AccessTypeUtility::TESTING_LAB) . ': ' . AccessTypeUtility::description(AccessTypeUtility::TESTING_LAB), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
    'collection-site': <?= json_encode(AccessTypeUtility::accessName(AccessTypeUtility::COLLECTION_SITE) . ': ' . AccessTypeUtility::description(AccessTypeUtility::COLLECTION_SITE), JSON_HEX_TAG | JSON_HEX_AMP); ?>
  };

  $(document).ready(function () {

    var chips = ListChips('#listChips', function () {
      var hint = accessHints[chips.access()] || '';
      $('#listChipsHint').text(hint).toggle(hint !== '');
      oTable.fnDraw();
    });

    var $btn = $('[data-target="#advanceFilter"]');
    $('#advanceFilter').on('shown.bs.collapse', function () {
      $btn.find('.text').text('<?= _jsTranslate("Hide Filters") ?>');
    })
      .on('hidden.bs.collapse', function () {
        $btn.find('.text').text('<?= _jsTranslate("Advanced Search") ?>');
      });

    $("#permission").select2({
      placeholder: "<?php echo _jsTranslate("Select Permission"); ?>",
      allowClear: true
    });

    oTable = $('#roleDataTable').dataTable({
      "bJQueryUI": false,
      "bAutoWidth": false,
      "bInfo": true,
      "bScrollCollapse": true,

      "bRetrieve": true,
      "aoColumns": [{
        "sClass": "center"
      },
      <?php if ($showAccess): ?> {
          "sClass": "center"
        },
      <?php endif; ?>
      {
        "sClass": "center"
      },
      {
        "sClass": "center"
      },
        <?php if (_isAllowed("/roles/edit-role.php")) { ?> {
          "sClass": "center",
          "bSortable": false
        },
        <?php } ?>
      ],
      "aaSorting": [
        [0, "asc"]
      ],
      "bProcessing": true,
      "bServerSide": true,
      "sAjaxSource": "/roles/get-role-details.php",
      "fnServerData": function (sSource, aoData, fnCallback) {
        aoData.push({
          "name": "accessType",
          "value": chips.access()
        });
        aoData.push({
          "name": "status",
          "value": chips.status()
        });
        aoData.push({
          "name": "permission",
          "value": $("#permission").val()
        });
        $.ajax({
          "dataType": 'json',
          "type": "POST",
          "url": sSource,
          "data": aoData,
          "success": fnCallback
        });
      }
    });
  });

  function searchResultData() {
    $.blockUI();
    oTable.fnDraw();
    $.unblockUI();
  }
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
