<?php

// Pages whose file was renamed: old path => new path, from the app folder.
//
// Written by bin/dev/rename-pages.php. Never remove an entry: a bookmark, an
// open browser tab or a form opened before the upgrade can still ask for the
// old path. RenamedPageMiddleware sends those requests to the new path, and
// UsersService::isAllowed() accepts a privilege held under the old name, so a
// user signed in before the upgrade keeps access without signing in again.

return [
    '/common/reference/geographical-divisions-details.php' => '/common/reference/geographical-divisions.php',
    '/covid-19/reference/getCovid19ComorbiditiesDetails.php' => '/covid-19/reference/get-covid19-comorbidities-details.php',
    '/covid-19/reference/getCovid19SampleRejectionDetails.php' => '/covid-19/reference/get-covid19-sample-rejection-details.php',
    '/covid-19/reference/getCovid19SampleTypeDetails.php' => '/covid-19/reference/get-covid19-sample-type-details.php',
    '/covid-19/reference/getCovid19SymptomDetails.php' => '/covid-19/reference/get-covid19-symptom-details.php',
    '/covid-19/reference/getCovid19TestReasonsDetails.php' => '/covid-19/reference/get-covid19-test-reasons-details.php',
    '/facilities/addFacility.php' => '/facilities/add-facility.php',
    '/facilities/addFacilityHelper.php' => '/facilities/add-facility-helper.php',
    '/facilities/checkFacilityCode.php' => '/facilities/check-facility-code.php',
    '/facilities/checkFacilityName.php' => '/facilities/check-facility-name.php',
    '/facilities/editFacility.php' => '/facilities/edit-facility.php',
    '/facilities/editFacilityHelper.php' => '/facilities/edit-facility-helper.php',
    '/facilities/facilityExportInExcel.php' => '/facilities/facility-export-in-excel.php',
    '/facilities/getFacilityDetails.php' => '/facilities/get-facility-details.php',
    '/facilities/getSampleType.php' => '/facilities/get-sample-type.php',
    '/facilities/getTestTypeFacilitiesHelper.php' => '/facilities/get-test-type-facilities-helper.php',
    '/facilities/interfaceConnectionAction.php' => '/facilities/interface-connection-action.php',
    '/facilities/mapTestType.php' => '/facilities/map-test-type.php',
    '/facilities/mapTestTypeHelper.php' => '/facilities/map-test-type-helper.php',
    '/generic-tests/configuration/addTestTypeHelper.php' => '/generic-tests/configuration/add-test-type-helper.php',
    '/generic-tests/configuration/editTestTypeHelper.php' => '/generic-tests/configuration/edit-test-type-helper.php',
    '/generic-tests/configuration/getTestTypeDetails.php' => '/generic-tests/configuration/get-test-type-details.php',
    '/global-config/editGlobalConfig.php' => '/global-config/edit-global-config.php',
    '/global-config/getGlobalConfigDetails.php' => '/global-config/get-global-config-details.php',
    '/global-config/getJsFileContent.php' => '/global-config/get-js-file-content.php',
    '/global-config/globalConfigHelper.php' => '/global-config/global-config-helper.php',
    '/hepatitis/reference/getHepatitisComorbiditiesDetails.php' => '/hepatitis/reference/get-hepatitis-comorbidities-details.php',
    '/other-config/editOtherConfig.php' => '/other-config/edit-other-config.php',
    '/other-config/otherConfig.php' => '/other-config/other-config.php',
    '/other-config/otherConfigHelper.php' => '/other-config/other-config-helper.php',
    '/reports/patientTimelineInexcel.php' => '/reports/patient-timeline-export.php',
    '/roles/addRole.php' => '/roles/add-role.php',
    '/roles/addRolesHelper.php' => '/roles/add-role-helper.php',
    '/roles/editRole.php' => '/roles/edit-role.php',
    '/roles/editRolesHelper.php' => '/roles/edit-role-helper.php',
    '/roles/getRoleDetails.php' => '/roles/get-role-details.php',
    '/tb/reference/getTbSampleRejectionDetails.php' => '/tb/reference/get-tb-sample-rejection-details.php',
    '/tb/reference/getTbSampleTypeDetails.php' => '/tb/reference/get-tb-sample-type-details.php',
    '/tb/reference/getTbTestReasonsDetails.php' => '/tb/reference/get-tb-test-reasons-details.php',
    '/users/addUser.php' => '/users/add-user.php',
    '/users/addUserHelper.php' => '/users/add-user-helper.php',
    '/users/editUser.php' => '/users/edit-user.php',
    '/users/editUserHelper.php' => '/users/edit-user-helper.php',
    '/users/getFacilitiesHelper.php' => '/users/get-facilities-helper.php',
    '/users/getUserDetails.php' => '/users/get-user-details.php',
];
