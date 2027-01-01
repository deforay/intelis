<?php
$title = _translate("VL Control Report");

require_once APPLICATION_PATH . '/header.php';

use App\Services\CommonService;
use App\Services\ControlChartService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$sQuery = "SELECT * FROM r_sample_controls where r_sample_control_name!='s'";
$sResult = $db->rawQuery($sQuery);
$choices = ContainerRegistry::get(ControlChartService::class)->choices();
?>
<style>
  .select2-selection__choice {
    color: #000000 !important;
  }

  .center {
    text-align: center;
  }
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h1><em class="fa-solid fa-pen-to-square"></em>
      <?php echo _translate("VL Control Report"); ?>
    </h1>
    <ol class="breadcrumb">
      <li><a href="/"><em class="fa-solid fa-chart-pie"></em>
          <?php echo _translate("Home"); ?>
        </a></li>
      <li class="active">
        <?php echo _translate("VL Control Report"); ?>
      </li>
    </ol>
  </section>
  <!-- Main content -->
  <section class="content">
    <div class="row">
      <div class="col-xs-12">
        <div class="box">
          <div class="box-header with-border">
            <a href="upload-vl-control.php" class="btn btn-primary pull-right"> <em class="fa-solid fa-plus"></em> <?php echo _translate("Bulk Upload"); ?></a>
          </div>
          <table aria-describedby="table" class="table pageFilters" aria-hidden="true" style="margin-left:1%;width:80%;">
            <tr>
              <td><strong>
                  <?php echo _translate("Sample Tested Date"); ?>&nbsp;
                </strong><span class="mandatory">*</span></td>
              <td><input type="text" id="sampleTestDate" name="sampleTestDate" class="form-control" placeholder="<?php echo _htmlTranslate('Select Tested Date'); ?>" style="width:220px;background:#fff;" />
              </td>
              <td><strong>
                  <?php echo _translate("Control Type"); ?>&nbsp;
                </strong><span class="mandatory">*</span></td>
              <td>
                <select id="cType" name="cType" class="form-control" title="<?php echo _htmlTranslate('Choose control type'); ?>">
                  <option value="">
                    <?php echo _translate("-- Select --"); ?>
                  </option>
                  <?php
                  foreach ($sResult as $control) {
                  ?>
                    <option value="<?= _escapeRequestValue($control['r_sample_control_name']); ?>"><?php echo _escapeRequestValue($control['r_sample_control_name']); ?></option>
                  <?php
                  }
                  $hasPositive = in_array(ControlChartService::POSITIVE, array_column($sResult, 'r_sample_control_name'), true);
                  if ($choices['positive'] && !$hasPositive) {
                  ?>
                    <option value="<?= ControlChartService::POSITIVE; ?>"><?= ControlChartService::POSITIVE; ?></option>
                  <?php
                  }
                  foreach ($choices['names'] as $name) {
                  ?>
                    <option value="<?= _escapeRequestValue(ControlChartService::NAME_PREFIX . $name); ?>"><?= _escapeRequestValue($name); ?></option>
                  <?php
                  }
                  ?>
                </select>
              </td>
            </tr>
            <tr>
              <td><strong><?= _translate("Instrument"); ?></strong></td>
              <td>
                <select id="instrument" name="instrument" class="form-control" style="width:220px;">
                  <option value=""><?= _translate("All"); ?></option>
                  <?php foreach ($choices['instruments'] as $key => $label) { ?>
                    <option value="<?= _escapeRequestValue($key); ?>"><?= _escapeRequestValue($label); ?></option>
                  <?php } ?>
                </select>
              </td>
              <td><strong><?= _translate("Test Type"); ?></strong></td>
              <td>
                <select id="testType" name="testType" class="form-control">
                  <option value=""><?= _translate("All"); ?></option>
                  <?php foreach ($choices['tests'] as $test) { ?>
                    <option value="<?= _escapeRequestValue($test); ?>"><?= _escapeRequestValue($test); ?></option>
                  <?php } ?>
                </select>
              </td>
            </tr>
            <tr>
              <td colspan="6">&nbsp;<input type="button" onclick="loadControlChart();" value="<?= _translate('Search'); ?>" class="btn btn-success btn-sm">
                &nbsp;<button class="btn btn-danger btn-sm" onclick="document.location.href = document.location"><span>
                    <?= _translate('Reset'); ?>
                  </span></button>
              </td>
            </tr>
          </table>
          <!-- /.box-header -->
          <div class="box-body" style="margin-top:-30px;" id="chart">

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
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>

<script type="text/javascript">
  var startDate = "";
  var endDate = "";
  $(document).ready(function() {
    initDateRangeFilter('#sampleTestDate', {
        startDate: moment().subtract(28, 'days'),
        endDate: moment()
    }, function(start, end) {
        startDate = start.format('YYYY-MM-DD');
        endDate = end.format('YYYY-MM-DD');
    });
    $('#sampleTestDate').val("");
  });

  function loadControlChart() {
    if ($("#sampleTestDate").val() != '' && $("#cType").val() != '') {
      $.blockUI();
      $.post("/vl/program-management/get-control-chart.php", {
          sampleTestDate: $("#sampleTestDate").val(),
          cType: $("#cType").val(),
          instrument: $("#instrument").val(),
          testType: $("#testType").val()
        },
        function(data) {
          $("#chart").html(data);
        });
      $.unblockUI();
    } else {
      alert("<?php echo _translate("Please choose Sample Test Date Range and Control Type to generate the report", true); ?>");
    }
  }
</script>
<?php
$pageLibraries = ['charts'];
require_once APPLICATION_PATH . '/footer.php';
