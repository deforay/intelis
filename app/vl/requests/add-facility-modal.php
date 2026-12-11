<?php


use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;


/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
$_GET = _sanitizeInput($request->getQueryParams());


$type = $_GET['type'];
if (isset($_POST['facilityName']) && trim((string) $_POST['facilityName']) !== "" && trim((string) $_POST['facilityCode']) !== '') {
  $tableName = "facility_details";
  $data = ['facility_name' => $_POST['facilityName'], 'facility_code' => $_POST['facilityCode'], 'vlsm_instance_id' => $_SESSION['instanceId'], 'other_id' => $_POST['otherId'], 'facility_mobile_numbers' => $_POST['phoneNo'], 'address' => $_POST['address'], 'country' => $_POST['country'], 'facility_state' => $_POST['state'], 'facility_district' => $_POST['district'], 'facility_hub_name' => $_POST['hubName'], 'facility_emails' => $_POST['email'], 'contact_person' => $_POST['contactPerson'], 'facility_type' => $_POST['facilityType'], 'status' => 'active'];
  //print_r($data);die;
  $db->insert($tableName, $data);
  ?>
  <script>
    window.parent.location = window.parent.location.href;
  </script>
  <?php
}
$fQuery = "SELECT * FROM facility_type";
$fResult = $db->rawQuery($fQuery);
$pResult = $general->fetchDataFromTable('geographical_divisions', "geo_parent = 0 AND geo_status='active'");
?>
<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui.min.css') ?>" />
<!-- Bootstrap 3.3.6 -->
<link rel="stylesheet" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">
<!-- Font Awesome -->
<link rel="stylesheet" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">
<!-- DataTables -->
<link rel="stylesheet" href="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.css') ?>">
<link href="<?= _asset('/assets/css/deforayModal.css') ?>" rel="stylesheet" />
<style>
  .content-wrapper {
    padding: 2%;
  }
</style>
<script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/jquery-ui.min.js') ?>"></script>
<script src="<?= _asset('/assets/js/deforayModal.js') ?>"></script>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h3><?= _htmlTranslate("Add Facility"); ?></h3>
  </section>

  <!-- Main content -->
  <section class="content">

    <div class="box box-default">
      <div class="box-header with-border">
        <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
          <?= _translate("indicates required fields"); ?> &nbsp;</div>
      </div>
      <!-- /.box-header -->
      <div class="box-body">
        <!-- form start -->
        <form class="form-vertical" method='post' name='addFacilityModalForm' id='addFacilityModalForm'
          autocomplete="off" action="#">
          <div class="box-body">
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="facilityName" class="col-lg-4 control-label">Facility Name <span
                      class="mandatory">*</span></label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control isRequired" id="facilityName" name="facilityName"
                      placeholder="<?= _htmlTranslate("Facility Name"); ?>" title="<?= _htmlTranslate("Enter facility name"); ?>" />
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="facilityCode" class="col-lg-4 control-label">Facility Code</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="facilityCode" name="facilityCode"
                      placeholder="<?= _htmlTranslate("Facility Code"); ?>" title="<?= _htmlTranslate("Enter facility code"); ?>"
                      onblur="checkNameValidation('facility_details','facility_code',this,null,'<?= _jsTranslate("This facility code already exists. Enter a different code."); ?>',null)" />
                  </div>
                </div>
              </div>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="otherId" class="col-lg-4 control-label">Other ID </label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="otherId" name="otherId" placeholder="<?= _htmlTranslate("Other ID"); ?>" />
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="facilityType" class="col-lg-4 control-label">Clinic Type <span class="mandatory">*</span>
                  </label>
                  <div class="col-lg-7">
                    <?php if ($type == 'all') { ?>
                      <select class="form-control isRequired" id="facilityType" name="facilityType"
                        title="<?= _htmlTranslate("Select the clinic type"); ?>">
                        <option value=""> -- Select -- </option>
                        <?php
                        foreach ($fResult as $type) {
                          ?>
                          <option value="<?= _escapeRequestValue($type['facility_type_id']); ?>">
                            <?php echo ($type['facility_type_name']); ?></option>
                          <?php
                        }
                        ?>
                      </select>
                    <?php } else { ?>
                      <input type="hidden" class="form-control" id="facilityType" name="facilityType" value="2" />
                      <input type="text" class="form-control readonly" id="facilityTypeName" name="facilityTypeName"
                        value="Lab" readonly="readonly" style="background-color: #fff;" />
                    <?php } ?>
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="email" class="col-lg-4 control-label">Email </label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control isEmail" id="email" name="email" placeholder="<?= _htmlTranslate("Email"); ?>" />
                  </div>
                </div>
              </div>

            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="contactPerson" class="col-lg-4 control-label">Contact Person</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="contactPerson" name="contactPerson"
                      placeholder="<?= _htmlTranslate("Contact Person"); ?>" />
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="phoneNo" class="col-lg-4 control-label">Phone Number</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control phone-number" id="phoneNo" name="phoneNo"
                      placeholder="<?= _htmlTranslate("Phone Number"); ?>" />
                  </div>
                </div>
              </div>

            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="state" class="col-lg-4 control-label">State/Province</label>
                  <div class="col-lg-7">
                    <select name="state" id="state" class="form-control isRequired"
                      title="<?= _htmlTranslate("Select the state or province"); ?>">
                      <option value=""> -- Select -- </option>
                      <?php
                      foreach ($pResult as $province) {
                        ?>
                        <option value="<?= _escapeRequestValue($province['geo_name']); ?>"><?php echo $province['geo_name']; ?></option>
                        <?php
                      }
                      ?>
                    </select>
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="state" class="col-lg-4 control-label">District</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="district" name="district" placeholder="<?= _htmlTranslate("District"); ?>" />
                  </div>
                </div>
              </div>
            </div>

            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="hubName" class="col-lg-4 control-label">Linked Hub Name (If Applicable)</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="hubName" name="hubName" placeholder="<?= _htmlTranslate("Hub Name"); ?>"
                      title="<?= _htmlTranslate("Enter hub name"); ?>" />
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="address" class="col-lg-4 control-label">Address</label>
                  <div class="col-lg-7">
                    <textarea class="form-control" name="address" id="address" placeholder="<?= _htmlTranslate("Address"); ?>"></textarea>
                  </div>
                </div>
              </div>
            </div>
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="country" class="col-lg-4 control-label">Country</label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control" id="country" name="country" placeholder="<?= _htmlTranslate("Country"); ?>" />
                  </div>
                </div>
              </div>
            </div>

          </div>
          <!-- /.box-body -->
          <div class="box-footer">
            <a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Submit"); ?></a>
            <a href="javascript:void(0);" class="btn btn-default" onclick="goBack();"> <?= _htmlTranslate("Cancel"); ?></a>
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
<!-- Bootstrap 3.3.6 -->
<script src="<?= _asset('/assets/js/bootstrap.min.js') ?>"></script>
<!-- DataTables -->
<script src="<?= _asset('/assets/plugins/datatables/jquery.dataTables.min.js') ?>"></script>
<script src="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.min.js') ?>"></script>
<script src="<?= _asset('/assets/js/deforayValidation.js') ?>"></script>
<script type="text/javascript">
  function validateNow() {
    flag = deforayValidator.init({
      formId: 'addFacilityModalForm'
    });

    if (flag) {
      document.getElementById('addFacilityModalForm').submit();
    }
  }

  function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
    let removeDots = obj.value.replace(/\./g, "");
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

  function goBack() {
    window.parent.location = window.parent.location.href;
  }
</script>