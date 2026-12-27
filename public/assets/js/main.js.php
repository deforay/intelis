<?php

// The scripts that nearly every page uses. A page that needs one of the larger
// libraries names it before it includes the footer:
//
//   $pageLibraries = ['charts', 'csv-download'];
$pageLibraries ??= [];

require_once WEB_ROOT . '/assets/js/settings.js.php';
?>
<script type="text/javascript" src="<?= _asset('/assets/js/toasts.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/mentat.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/ui-controls.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/datatables/jquery.dataTables.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/dayjs.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/dayjs.customParseFormat.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/dayjs.utc.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/dayjs.timezone.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/intelis-date.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/page-frame.js') ?>"></script>
<?php require_once APPLICATION_PATH . '/includes/_form-checks.php'; ?>
<script type="text/javascript" src="<?= _asset('/assets/js/jquery.maskedinput.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/date-entry.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/date-picker.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/suggestions.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/blockblock.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/please-wait.js') ?>"></script>
<?php if (in_array('charts', $pageLibraries, true)) { ?>
<script type="text/javascript" src="<?= _asset('/assets/js/highcharts.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/highcharts-exporting.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/highcharts-offline-exporting.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/highcharts-accessibility.js') ?>"></script>
<?php } ?>
<?php if (in_array('csv-download', $pageLibraries, true)) { ?>
<script type="text/javascript" src="<?= _asset('/assets/js/csv-cell.js') ?>"></script>
<?php } ?>
<script type="text/javascript" src="<?= _asset('/assets/js/storage.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/dualbox.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/main.js') ?>"></script>
<?php // Date pickers and the sample date-order checks. They read intelisSettings, printed above. ?>
<script type="text/javascript" src="<?= _asset('/assets/js/dates.js') ?>"></script>
