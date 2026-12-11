<?php

use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\SampleAccessService;


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$contactInfo = "SELECT * from vl_contact_notes where treament_contact_id=" . (int) $id;
$contact = $db->query($contactInfo);
//get patient info
$vlInfo = "SELECT sample_code,patient_first_name,patient_last_name,patient_art_no,sample_collection_date,facility_id,lab_id
             FROM form_vl WHERE vl_sample_id=" . (int) $id;
$vlResult = $db->query($vlInfo);

// The id is in the link, so the user must be allowed to open this sample: the
// user's facilities and, in cloud-LIS, the user's lab.
if (!empty($vlResult[0])) {
    ContainerRegistry::get(SampleAccessService::class)->assertCanOpen($vlResult[0]);
}

if (isset($vlResult[0]['sample_collection_date']) && trim((string) $vlResult[0]['sample_collection_date']) !== '' && $vlResult[0]['sample_collection_date'] != '0000-00-00 00:00:00') {
  $vlResult[0]['sample_collection_date'] = DateUtility::humanReadableDateFormat($vlResult[0]['sample_collection_date']);
} else {
  $vlResult[0]['sample_collection_date'] = '';
}

?>
<div class="content-wrapper" style="padding: 20px;">
  <!-- Content Header (Page header) -->
  <section class="content-header">
    <h4>Add Contact Notes</h4>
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
        <div class="form-horizontal" id="contactNotes">
          <div class="box-body">
            <table aria-describedby="table" class="table" aria-hidden="true">
              <tr>
                <td><strong>Sample ID:<small><?php echo $vlResult[0]['sample_code']; ?></small></strong></td>
                <td><strong>Contacted Date:<small><?php echo $vlResult[0]['sample_collection_date']; ?></small></strong>
                </td>
                <td><strong>Patient
                    Name:<small><?php echo $vlResult[0]['patient_first_name'] . " " . $vlResult[0]['patient_last_name']; ?></small></strong>
                </td>
                <td><strong>Patient Code:<small><?php echo $vlResult[0]['patient_art_no']; ?></small></strong></td>
              </tr>
            </table>
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label for="address" class="col-lg-4 control-label">Contact Notes<span
                      class="mandatory">*</span></label>
                  <div class="col-lg-7">
                    <textarea class="form-control isRequired" name="notes" id="notes" title="<?= _htmlTranslate("Enter the contact notes"); ?>"
                      placeholder="<?= _htmlTranslate("Contact notes"); ?>"></textarea>
                    <input type="hidden" name="treamentId" id="treamentId"
                      value="<?= htmlspecialchars((string) $id); ?>" />
                  </div>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label for="address" class="col-lg-4 control-label">Contacted On<span
                      class="mandatory">*</span></label>
                  <div class="col-lg-7">
                    <input type="text" class="form-control date readonly" readonly='readonly' id="date" name="date"
                      placeholder="<?= _htmlTranslate("Contacted on"); ?>" title="Enter Contacted on" />
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="box-footer">
            <a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Submit"); ?></a>
            <a href="javascript:void(0)" class="btn btn-default" onclick="window.parent.closeModal()"> <?= _htmlTranslate("Cancel"); ?></a>
          </div>
        </div>
        <hr />

        <!--histroy of contact notes-->
        <div class="col-md-12">
          <h4><a id="history" href="javascript:void(0);" style="text-decoration: none;" onclick="formToggler('+');">Show
              History <em class="fa-solid fa-plus"></em></a></h4>
        </div>
        <div class="row" id="showHistory" style="display: none;">
          <div class="col-xs-12">
            <div class="box">
              <!-- /.box-header -->
              <div class="box-body">
                <h3>Contact Notes History</h3>
                <table aria-describedby="table" id="contactNotesDetails" class="table table-bordered table-striped"
                  aria-hidden="true">
                  <thead>
                    <tr>
                      <th>Contact Notes</th>
                      <th>Contacted On</th>
                      <th>Added On</th>
                    </tr>
                  </thead>
                  <tbody>
                    <?php
                    if (count($contact) > 0) {
                      foreach ($contact as $notes) {
                        $date = explode(" ", (string) $notes['added_on']);
                        $collectDate = DateUtility::humanReadableDateFormat($notes['collected_on']);
                        $humanDate = DateUtility::humanReadableDateFormat($date[0]);
                        ?>
                        <tr>
                          <td><?php echo $notes['contact_notes']; ?></td>
                          <td><?php echo $collectDate; ?></td>
                          <td><?php echo $humanDate . " " . $date[1]; ?></td>
                        </tr>
                        <?php
                      }
                    } else {
                      ?>
                      <tr>
                        <td colspan="3" class="dataTables_empty">Loading data from server</td>
                      </tr>
                    <?php } ?>
                  </tbody>
                </table>
              </div>
              <!-- /.box-body -->
            </div>
            <!-- /.box -->
          </div>
          <!-- /.col -->
        </div>
      </div>
    </div>
  </section>
</div>
<script src="<?= _asset('/assets/js/bootstrap.min.js') ?>"></script>
<!-- DataTables -->
<script src="<?= _asset('/assets/plugins/datatables/jquery.dataTables.min.js') ?>"></script>
<script src="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.min.js') ?>"></script>
<script type="text/javascript">
  var oTable = null;
  $(document).ready(function () {
    $('.date').datepicker({
      changeMonth: true,
      changeYear: true,
      dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
      timeFormat: "HH:mm",
      yearRange: <?= (date('Y') - 100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
    });
    <?php if (count($contact) > 0) { ?>
      oTable = $('#contactNotesDetails').dataTable({
        "aaSorting": [
          [1, "desc"]
        ]
      });
    <?php } ?>
  });

  function validateNow() {
    notes = $("#notes").val();
    dateVal = $("#date").val();
    if (notes != '' && dateVal != '') {
      $.post("/vl/program-management/add-contact-notes-helper.php", {
        notes: $("#notes").val(),
        dateVal: $("#date").val(),
        treamentId: $("#treamentId").val(),
      },
        function (data) {
          if (data > 0) {
            alert("Notes Added Successfully");
            $("#notes").val("");
            $("#date").val("");
            window.location.reload();
          }
        });
    } else {
      alert("Please enter Notes and Date");
    }
  }

  function formToggler(symbol) {
    if (symbol == "+") {
      $("#showHistory").slideToggle();
      $("#history").html('Hide History <em class="fa-solid fa-minus"></em>');
      $("#history").attr("onclick", "formToggler('-')");
    } else {
      $("#showHistory").slideToggle();
      $("#history").html('Show History <em class="fa-solid fa-plus"></em>');
      $("#history").attr("onclick", "formToggler('-')");
    }
  }
</script>