<?php

use App\Services\DatabaseService;
use App\Utilities\AccessTypeUtility;
use App\Registries\ContainerRegistry;

$title = _translate("Users");

require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// A cloud-LIS lab operator only manages non-admin, non-API testing-lab users, so
// the role filter shows just those roles (matches the add/edit form). The list
// itself is lab-scoped in get-user-details.php. No-op for everyone else.
$roleScope = $general->isCloudLisNonAdmin()
     ? " AND access_type='testing-lab' AND role_id != 1 AND (role_code IS NULL OR role_code != 'API') "
     : "";
// Every role is listed, inactive ones last, so the Users link on the roles list can
// preselect any role. Grouping by role_code used to drop roles that share a code,
// or have none.
$roles = $db->rawQuery("SELECT role_id, role_name, status FROM roles WHERE 1=1 $roleScope ORDER BY (status = 'inactive'), role_name ASC");

// The roles list links here with ?role=<id> to show that role's users.
$preselectedRole = (int) ($_GET['role'] ?? 0);

// Only an STS has Cloud LIS and STS users.
$showAccess = $general->isSTSInstance();
// The Cloud LIS / STS filter only once there is a Cloud LIS role to filter on.
$showAccessFilter = $showAccess && AccessTypeUtility::hasCloudLisRoles($db);
?>

<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h1><em class="fa-solid fa-user"></em> <?php echo _translate("Users"); ?></h1>
    <ol class="breadcrumb">
      <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
      <li class="active"><?php echo _translate("Users"); ?></li>
    </ol>
  </section>

  <!-- Main content -->
  <section class="content">
    <div class="row">
      <div class="col-xs-12">
        <div class="box">

          <div class="box-header with-border">

            <?php if (_isAllowed("/users/add-user.php")) { ?>
              <a href="add-user.php" class="btn btn-primary pull-right" style="margin-left: 1%;"> <em class="fa-solid fa-plus"></em>
                <?php echo _translate("Add User"); ?></a>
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
                  <td><strong><?= _translate("Role"); ?>&nbsp;:</strong></td>
                  <td>
                    <select class="form-control select2-element" id="role" name="role"
                      title="<?php echo _htmlTranslate('Select Role'); ?>">
                      <option value=""><?php echo _translate("-- Select --"); ?></option>
                      <?php foreach ($roles as $role) { ?>
                        <option value="<?= _escapeRequestValue($role['role_id']); ?>" <?= (int) $role['role_id'] === $preselectedRole ? 'selected' : ''; ?>><?php echo $role['role_name'] . ($role['status'] === 'active' ? '' : ' (' . _translate("Inactive") . ')'); ?></option>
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
            <table aria-describedby="table" id="userListTable" class="table table-bordered table-striped"
              aria-hidden="true">
              <thead>
                <tr>
                  <th><?php echo _translate("User"); ?></th>
                  <th><?php echo _translate("Email"); ?></th>
                  <?php if ($showAccess): ?>
                    <th><?php echo _translate("Access"); ?></th>
                  <?php endif; ?>
                  <th><?php echo _translate("Role"); ?></th>
                  <?php if ($showAccess): ?>
                    <th><?php echo _translate("Lab or facilities"); ?></th>
                  <?php endif; ?>
                  <th scope="row"><?php echo _translate("Status"); ?></th>
                  <?php if (_isAllowed("/users/edit-user.php")) { ?>
                    <th><?php echo _translate("Action"); ?></th>
                  <?php } ?>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <td colspan="8" class="dataTables_empty"><?php echo _translate("Loading data from server"); ?></td>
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
    <?php if ($preselectedRole > 0): ?>
      $('#advanceFilter').addClass('in');
    <?php endif; ?>

    var $btn = $('[data-target="#advanceFilter"]');
    $('#advanceFilter').on('shown.bs.collapse', function () {
      $btn.find('.text').text('<?= _jsTranslate("Hide Filters") ?>');
    })
      .on('hidden.bs.collapse', function () {
        $btn.find('.text').text('<?= _jsTranslate("Advanced Search") ?>');
      });

    $("#role").select2({
      placeholder: "<?php echo _jsTranslate("Select Role"); ?>"
    });

    oTable = $('#userListTable').dataTable({
      "bJQueryUI": false,
      "bAutoWidth": false,
      "bInfo": true,
      "bScrollCollapse": true,
      "bStateSave": true,
      "bRetrieve": true,
      "aoColumns": [{
        "sClass": "center"
      },
      {
        "sClass": "center"
      },
      <?php if ($showAccess): ?> {
          "sClass": "center"
        },
      <?php endif; ?>
      {
        "sClass": "center"
      },
      <?php if ($showAccess): ?> {
          "sClass": "center",
          "bSortable": false
        },
      <?php endif; ?>
      {
        "sClass": "center"
      },
        <?php if (_isAllowed("/users/edit-user.php")) { ?> {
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
      "sAjaxSource": "/users/get-user-details.php",
      "fnServerData": function (sSource, aoData, fnCallback) {
        aoData.push({
          "name": "accessType",
          "value": chips.access()
        });
        aoData.push({
          "name": "role",
          "value": $("#role").val()
        });
        aoData.push({
          "name": "status",
          "value": chips.status()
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
