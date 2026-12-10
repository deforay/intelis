<?php

// app/tb/results/tb-referral-list.php

$referralListPage = [
    'testType'   => 'tb',
    'title'      => "TB | Referral List",
    'heading'    => _translate("TB Referral List"),
    'referUrl'   => '/tb/results/add-tb-referral.php',
    'ajaxSource' => 'get-tb-referral-details.php',
    'updateUrl'  => 'update-tb-referral-helper.php',
    'pdfUrl'     => '/tb/results/pdf/generate-tb-manifest.php',
];

require APPLICATION_PATH . '/manifests/_referral-list-body.php';
