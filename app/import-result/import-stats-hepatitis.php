<?php

// imported in imported-statistics.php

$tsQuery = "SELECT COUNT(temp_sample_id) AS totalCount, SUM(CASE WHEN tsr.result = 'Target Not Detected' OR tsr.result = 'target not detected' THEN 1 ELSE 0 END) AS TargetNotDetected, SUM(CASE WHEN tsr.result > 1000 AND (tsr.result !='Target Not Detected' OR tsr.result != 'target not detected') THEN 1 ELSE 0 END) AS HighViralLoad, SUM(CASE WHEN tsr.result < 1000 AND (tsr.result !='Target Not Detected' OR tsr.result != 'target not detected') THEN 1 ELSE 0 END) AS LowViralLoad,SUM(CASE WHEN tsr.result = 'Invalid' OR tsr.result = 'invalid' THEN 1 ELSE 0 END) AS invalid FROM temp_sample_import as tsr $joinTypeWithTestTable form_hepatitis as vl ON vl.hepatitis_id=tsr.matched_sample_id AND tsr.module = 'hepatitis' WHERE  imported_by ='$importedBy' AND tsr.module = 'hepatitis' ";
$tsResult = $db->rawQuery($tsQuery);

//set print query
$hQuery = "SELECT hsr.sample_code FROM hold_sample_import as hsr $joinTypeWithTestTable form_hepatitis as vl ON vl.sample_code=hsr.sample_code";
$hResult = $db->rawQuery($hQuery);
$holdSample = [];
if ($hResult) {
    foreach ($hResult as $sample) {
        $holdSample[] = $sample['sample_code'];
    }
}
$saQuery = "SELECT tsr.sample_code, tsr.matched_sample_id FROM temp_sample_import as tsr $joinTypeWithTestTable form_hepatitis as vl ON vl.hepatitis_id=tsr.matched_sample_id AND tsr.module = 'hepatitis' WHERE  imported_by ='$importedBy' AND tsr.module = 'hepatitis' ";
$saResult = $db->rawQuery($saQuery);
// The samples the import wrote, by id: a code alone can name other labs' samples too.
$sampleIds = [];
foreach ($saResult as $sample) {
    if (!in_array($sample['sample_code'], $holdSample) && !empty($sample['matched_sample_id'])) {
        $sampleIds[] = (int) $sample['matched_sample_id'];
    }
}
$sampleIdList = implode(',', $sampleIds);
$samplePrintQuery = "SELECT vl.*,s.sample_name,b.*,ts.*,f.facility_name,l.facility_name as labName,f.facility_code,f.facility_state,f.facility_district,u_d.user_name as reviewedBy,a_u_d.user_name as approvedBy ,rs.rejection_reason_name FROM form_hepatitis as vl LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id LEFT JOIN facility_details as l ON vl.lab_id=l.facility_id LEFT JOIN r_hepatitis_sample_type as s ON s.sample_id=vl.specimen_type INNER JOIN r_sample_status as ts ON ts.status_id=vl.result_status LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id LEFT JOIN user_details as u_d ON u_d.user_id=vl.result_reviewed_by LEFT JOIN user_details as a_u_d ON a_u_d.user_id=vl.result_approved_by LEFT JOIN r_hepatitis_sample_rejection_reasons as rs ON rs.rejection_reason_id=vl.reason_for_sample_rejection";
$samplePrintQuery .= ' where vl.hepatitis_id IN (' . ($sampleIdList ?: '0') . ')';
$_SESSION['hepatitisPrintSearchResultQuery'] = $samplePrintQuery;


// We can clear the temp sample import table
// $db->where('imported_by', $_SESSION['userId']);
// $db->delete('temp_sample_import');
// unset($_SESSION['controllertrack']);

?>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><?= _htmlTranslate("Imported Results"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
        </ol>
    </section>
    <!-- Main content -->
    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <div class="box">
                    <div class="box-header">
                    </div>
                    <!-- /.box-header -->
                    <div class="box-body">
                        <table aria-describedby="table" id="vlRequestDataTable" class="table table-bordered table-striped" aria-hidden="true">
                            <thead>
                                <tr>
                                    <th style="width: 13%;">No. of Results imported</th>
                                    <th style="width: 11%;">No. of High Viral Load results</th>
                                    <th style="width: 18%;">No. of Low Viral Load results</th>
                                    <th style="width: 18%;">No. of Target Not Detected</th>
                                    <th style="width: 18%;">No. of Invalid results</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <?php echo $tsResult[0]['totalCount'] ?? 0; ?>
                                    </td>
                                    <td>
                                        <?php echo $tsResult[0]['HighViralLoad'] ?? 0; ?>
                                    </td>
                                    <td>
                                        <?php echo $tsResult[0]['LowViralLoad'] ?? 0; ?>
                                    </td>
                                    <td>
                                        <?php echo $tsResult[0]['TargetNotDetected'] ?? 0; ?>
                                    </td>
                                    <td>
                                        <?php echo $tsResult[0]['invalid'] ?? 0; ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <table aria-describedby="table" class="table" aria-hidden="true" style="margin-left:1%;margin-top:30px;width: 75%;">
                        <tr>
                            <td>
                                <?php
                                if (isset($tsResult[0]['totalCount']) && $tsResult[0]['totalCount'] > 0) { ?>
                                    <input type="button" onclick="convertSearchResultToPdf();return false;" value="Print all results" class="btn btn-success btn-sm">&nbsp;&nbsp;
                                    <a href="/hepatitis/results/hepatitis-print-results.php" class="btn btn-success btn-sm">
                                        <?= _translate("Continue without printing results"); ?>
                                    </a>
                                <?php } else { ?>
                                    <a href="/hepatitis/results/hepatitis-print-results.php" class="btn btn-success btn-sm">
                                        <?= _translate("Continue"); ?>
                                    </a>
                                <?php } ?>
                            </td>
                        </tr>

                    </table>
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

<script>
    function convertSearchResultToPdf() {
        $.blockUI();
        <?php
        $path = '';
        $path = '/hepatitis/results/generate-result-pdf.php';
        ?>
        $.post("<?php echo _jsStringEscape($path); ?>", {
                source: 'print',
                id: ''
            },
            function(data) {
                if (data == "" || data == null || data == undefined) {
                    $.unblockUI();
                    alert("<?= _jsTranslate("Unable to generate download"); ?>");
                } else {
                    $.unblockUI();
                    window.open('/download.php?f=' + data, '_blank');
                    window.location.href = "/hepatitis/results/hepatitis-print-results.php";
                }

            });
    }
</script>
