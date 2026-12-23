<?php


use App\Utilities\CollectionArea;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get('db');

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$formId = (int) $general->getGlobalConfig('vl_form');

if (!is_array($_POST['batch']) || empty($_POST['batch'])) {
  $_POST['batch'] = [];
}
if (!isset($_POST['urgent'])) {
  $_POST['urgent'] = '';
}
$facility = $_POST['facility'];
$sampleType = $_POST['sType'];
$gender = $_POST['gender'];
$pregnant = $_POST['pregnant'];
$urgent = $_POST['urgent'];
$state = $_POST['state'];
$district = $_POST['district'];
$batch = $_POST['batch'];
$mailSentStatus = $_POST['mailSentStatus'];
$type = $_POST['type'];
//print_r($_POST);die;
[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');

$query = "SELECT vl.sample_code,vl.sample_id,vl.facility_id," . CollectionArea::facilityName() . " AS facility_name,f.facility_code
        FROM form_generic as vl LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        WHERE sample_code is not null ";
// Facility isolation: a mapped STS user only sees their own facilities' samples.
// No-op on LIS and for unmapped (all-access) users.
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
  $query .= " AND vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $query .= " AND $labScope";
}
if (!empty($facility)) {
  $query .= " AND vl.facility_id IN (" . $db->inIntList($facility) . ")";
}
if (trim((string) $sampleType) !== '') {
  $query = $query . " AND vl.specimen_type='" . $db->escape((string) $sampleType) . "'";
}
if (trim((string) $gender) !== '') {
  $query = $query . " AND vl.patient_gender='" . $db->escape((string) $gender) . "'";
}
if (trim((string) $pregnant) !== '') {
  $query = $query . " AND vl.is_patient_pregnant='" . $db->escape((string) $pregnant) . "'";
}
if (trim((string) $urgent) !== '') {
  $query = $query . " AND vl.test_urgency='" . $db->escape((string) $urgent) . "'";
}
if (trim((string) $state) !== '') {
  $query = $query . " AND " . CollectionArea::province() . " LIKE '%" . $db->escapeLike((string) $state) . "%' ";
}
if (trim((string) $district) !== '') {
  $query = $query . " AND " . CollectionArea::district() . " LIKE '%" . $db->escapeLike((string) $district) . "%' ";
}
if (isset($batch) && array_filter($batch) !== []) {
  $query = $query . " AND vl.sample_batch_id IN (" . $db->inIntList($batch) . ")";
}
if (isset($_POST['status']) && trim((string) $_POST['status']) !== '') {
  $query = $query . " AND vl.result_status='" . $db->escape((string) $_POST['status']) . "'";
}
if (trim((string) $mailSentStatus) !== '') {
  if (trim((string) $type) === 'request') {
    $query = $query . " AND vl.is_request_mail_sent='" . $db->escape((string) $mailSentStatus) . "'";
  } elseif (trim((string) $type) === 'result') {
    $query = $query . " AND vl.is_result_mail_sent='" . $db->escape((string) $mailSentStatus) . "' AND ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = '')))";
  }
} elseif (trim((string) $type) === 'result') {
  // "All Samples" must still list only approved or rejected results.
  $query = $query . " AND ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = '')))";
}
if (!empty($_POST['sampleCollectionDate'])) {
  $query = $query . ' AND sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
$query .= " ORDER BY f.facility_name ASC LIMIT 2500 ";
//echo $query;die;
$result = $db->rawQuery($query);
?>
<div class="col-md-9">
  <div class="form-group">
    <label for="sample" class="col-lg-3 control-label"><?php echo _translate("Choose Sample(s)"); ?> <span
        class="mandatory">*</span></label>
    <div class="col-lg-9">
      <div style="width:100%;margin:0 auto;clear:both;">
        <a href="#" id="select-all-sample" style="float:left"
          class="btn btn-info btn-xs"><?php echo _translate("Select All"); ?>&nbsp;&nbsp;<em
            class="fa-solid fa-chevron-right"></em></a> <a href="#" id="deselect-all-sample" style="float:right"
          class="btn btn-danger btn-xs"><em
            class="fa-solid fa-chevron-left"></em>&nbsp;<?php echo _translate("Deselect All"); ?></a>
      </div><br /><br />
      <select id="sample" name="sample[]" multiple="multiple" class="search isRequired"
        title="<?php echo _htmlTranslate('Select sample(s)'); ?>">
        <?php
        foreach ($result as $sample) {
          if (trim((string) $sample['sample_code']) !== '') {
            ?>
            <option value="<?= _escapeRequestValue($sample['sample_id']); ?>">
              <?= ($sample['sample_code']) . " - " . ($sample['facility_name']); ?></option>
            <?php
          }
        }
        ?>
      </select>
    </div>
  </div>
</div>
<script>
  $(document).ready(function () {
    $('.search').multiSelect({
      selectableHeader: '<input type="text" class="search-input form-control" autocomplete="off" placeholder="<?php echo _jsTranslate("Enter Sample ID"); ?>">',
      selectionHeader: '<input type="text" class="search-input form-control" autocomplete="off" placeholder="<?php echo _jsTranslate("Enter Sample ID"); ?>">',
      afterInit: function (ms) {
        var that = this,
          $selectableSearch = that.$selectableUl.prev(),
          $selectionSearch = that.$selectionUl.prev(),
          selectableSearchString = '#' + that.$container.attr('id') + ' .ms-elem-selectable:not(.ms-selected)',
          selectionSearchString = '#' + that.$container.attr('id') + ' .ms-elem-selection.ms-selected';

        that.qs1 = $selectableSearch.quicksearch(selectableSearchString)
          .on('keydown', function (e) {
            if (e.which === 40) {
              that.$selectableUl.focus();
              return false;
            }
          });

        that.qs2 = $selectionSearch.quicksearch(selectionSearchString)
          .on('keydown', function (e) {
            if (e.which == 40) {
              that.$selectionUl.focus();
              return false;
            }
          });
      },
      afterSelect: function () {
        if (this.qs2.cache().matchedResultsCount > noOfAllowedSamples) {
          $("#errorMsg").html("<strong><?php echo _jsTranslate("You have selected"); ?> " + this.qs2.cache().matchedResultsCount + " <?php echo _jsTranslate("Samples out of the maximum allowed"); ?> " + noOfAllowedSamples + " <?php echo _jsTranslate("samples"); ?></strong>");
          $("#requestSubmit").attr("disabled", true);
          $("#requestSubmit").css("pointer-events", "none");
        }
        this.qs1.cache();
        this.qs2.cache();
      },
      afterDeselect: function () {
        if (this.qs2.cache().matchedResultsCount > noOfAllowedSamples) {
          $("#errorMsg").html("<strong><?php echo _jsTranslate("You have selected"); ?> " + this.qs2.cache().matchedResultsCount + " <?php echo _jsTranslate("Samples out of the maximum allowed"); ?> " + noOfAllowedSamples + " <?php echo _jsTranslate("samples"); ?></strong>");
          $("#requestSubmit").attr("disabled", true);
          $("#requestSubmit").css("pointer-events", "none");
        } else if (this.qs2.cache().matchedResultsCount <= noOfAllowedSamples) {
          $("#errorMsg").html("");
          $("#requestSubmit").attr("disabled", false);
          $("#requestSubmit").css("pointer-events", "auto");
        }
        this.qs1.cache();
        this.qs2.cache();
      }
    });
    $('#select-all-sample').click(function () {
      $('#sample').multiSelect('select_all');
      return false;
    });
    $('#deselect-all-sample').click(function () {
      $('#sample').multiSelect('deselect_all');
      return false;
    });
  });
</script>