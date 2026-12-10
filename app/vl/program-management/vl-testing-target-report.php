<?php

// The vl Testing Target Report. app/reports/_testing-target-report.php is the page.

$testType = 'vl';
$title = _translate("Viral Load - Testing Target Report");
$dataUrl = '/vl/program-management/get-vl-monthly-threshold-report.php';
$exportUrl = '/vl/program-management/vl-testing-target-in-excel.php';

require APPLICATION_PATH . '/reports/_testing-target-report.php';
