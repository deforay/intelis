<?php

use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Utilities\MiscUtility;


$title = _translate("COVID-19 | Confirmation Manifest");

require_once APPLICATION_PATH . '/header.php';


$module = 'C19';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$packageNo = strtoupper($module) . date('ymd') .  MiscUtility::generateRandomString(6);
?>
<style>
  .select2-selection__choice {
    color: #000000 !important;
  }

  .showFemaleSection {
    display: none;
  }

  #sortableRow {
    list-style-type: none;
    margin: 30px 0px 30px 0px;
    padding: 0;
    width: 100%;
    text-align: center;
  }

  #sortableRow li {
    color: #333 !important;
    font-size: 16px;
  }

  #alertText {
    text-shadow: 1px 1px #eee;
  }
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("Positive Confirmation Manifest"); ?></h1>
    <ol class="breadcrumb">
      <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
      <li><a href="/covid-19/results/covid-19-confirmation-manifest.php"> <?= _htmlTranslate("Manage Positive Confirmation Manifests"); ?></a></li>
      <li class="active"><?= _htmlTranslate("Add Positive Confirmation Manifest"); ?></li>
    </ol>
  </section>

  <!-- Main content -->
  <section class="content">

    <div class="box box-default">
      <div class="box-header with-border">
        <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate("indicates required fields"); ?> &nbsp;</div>
      </div>
      <!-- /.box-header -->
      <div class="box-body">
        <!-- form start -->
        <form class="form-horizontal" method="post" name="addConfirmManifestForm" id="addConfirmManifestForm" autocomplete="off" action="covid-19-add-confirmation-manifest-helper.php">
          <div class="box-body">
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="packageCode" class="col-lg-4 control-label">Confirm Manifest Code <span class="mandatory">*</span></label>
                  <div class="col-lg-7" style="margin-left:3%;">
                    <input type="text" class="form-control isRequired" id="packageCode" name="packageCode" placeholder="<?= _htmlTranslate("Manifest Code"); ?>" title="<?= _htmlTranslate("Enter manifest code"); ?>" readonly value="<?php echo strtoupper(htmlspecialchars($packageNo)); ?>" />
                    <input type="hidden" class="form-control isRequired" id="module" name="module" placeholder="" title="" readonly value="<?= htmlspecialchars($module); ?>" />
                  </div>
                </div>

              </div>
            </div>
          </div>
          <br>
          <div class="row" id="sampleDetails">
            <div class="col-md-12">
              <div class="form-group">
                <div class="col-md-12">
                  <div class="col-md-12">
                    <select id="sampleCode" name="sampleCode" data-submit-as="json" size="12" multiple="multiple"
                      aria-label="<?= _htmlTranslate('Selected samples'); ?>"></select>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="row" id="alertText" style="font-size:18px;"></div>
      </div>
      <!-- /.box-body -->
      <div class="box-footer">
        <a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();"><?= _htmlTranslate("Save"); ?></a>
        <a href="/covid-19/results/covid-19-confirmation-manifest.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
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
    const samples = $('#sampleCode').val() ?? [];
    if (samples.length === 0) {
      alert("<?= _jsTranslate("Please select at least one sample"); ?>");
      return false;
    }
    if (samples.length > 100) {
      alert("<?= _jsTranslate("Please select maximum 100 samples"); ?>");
      return false;
    }
    flag = deforayValidator.init({
      formId: 'addConfirmManifestForm'
    });
    if (flag) {
      $.blockUI();
      document.getElementById('addConfirmManifestForm').submit();
    }
  }
  $(function() {
    $('#sampleCode').dualbox({
      texts: {
        available: "<?= _jsTranslate('Available samples'); ?>",
        selected: "<?= _jsTranslate('Selected samples'); ?>",
      },
    });
    getSampleCodeDetails();
  });

  function getSampleCodeDetails() {
    $.blockUI();
    $.post("/covid-19/results/get-covid-19-confirmation-manifest.php", {
      module: $("#module").val()
    }, (options) => $('#sampleCode').html(options)).always(() => $.unblockUI());
  }
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
