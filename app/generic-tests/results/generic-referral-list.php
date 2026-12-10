<?php

// app/generic-tests/results/generic-referral-list.php

$referralListPage = [
    'testType'   => 'generic-tests',
    'title'      => "Other Lab Tests | Referral List",
    'heading'    => _translate("Other Lab Tests Referral List"),
    'referUrl'   => '/generic-tests/results/add-generic-referral.php',
    'ajaxSource' => 'get-generic-referral-details.php',
    'updateUrl'  => 'update-generic-referral-helper.php',
    'pdfUrl'     => '/generic-tests/results/pdf/generate-generic-manifest.php',
];

require APPLICATION_PATH . '/manifests/_referral-list-body.php';
