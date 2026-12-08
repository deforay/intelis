-- Migration file for version 5.9.9
-- Created on 2026-12-08 16:36:39

-- Privileges that name a page that is not there. Renamed pages left their
-- privilege behind, so a role kept a grant for a page that no longer opens.
-- Bare names such as testType.php only worked because pages are also matched
-- by file name. Every privilege now names its page by full path.

-- 1. Upgraded databases lost the Hepatitis request privileges that a fresh
--    install has, so only the superadmin could open those pages. Bring them back.
INSERT INTO `privileges` (`resource_id`, `privilege_name`, `display_name`, `display_order`, `show_mode`)
SELECT 'hepatitis-requests', p.`privilege_name`, p.`display_name`, p.`display_order`, p.`show_mode`
  FROM (SELECT '/hepatitis/requests/hepatitis-requests.php' AS privilege_name, 'View' AS display_name, 1 AS display_order, 'always' AS show_mode
        UNION ALL SELECT '/hepatitis/requests/hepatitis-add-request.php', 'Add', 2, 'always'
        UNION ALL SELECT '/hepatitis/requests/hepatitis-edit-request.php', 'Edit', 3, 'always'
        UNION ALL SELECT '/hepatitis/requests/add-samples-from-manifest.php', 'Add Samples from Manifest', 6, 'lis'
        UNION ALL SELECT '/hepatitis/requests/hepatitis-dhis2.php', 'DHIS2', NULL, 'always') p
 WHERE EXISTS (SELECT 1 FROM `resources` r WHERE r.`resource_id` = 'hepatitis-requests')
   AND NOT EXISTS (SELECT 1 FROM `privileges` x
                    WHERE x.`resource_id` = 'hepatitis-requests' AND x.`privilege_name` = p.`privilege_name`);

-- 2. Privileges whose page moved, or that name it without its folder.
--    Where the right privilege already exists, its copy's grants move to it,
--    without granting anything twice, and the copy goes. Otherwise the
--    privilege takes the right name and keeps its grants. The monthly
--    threshold reports became the testing target reports in 2020.
--    The test type list now opens add, edit, clone, export and import too.
--    The old list privilege (testType.php) opened nothing, so only a role
--    that could add or edit test types keeps it.
DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` p ON p.`privilege_id` = m.`privilege_id`
 WHERE p.`privilege_name` = 'testType.php'
   AND NOT EXISTS (SELECT 1 FROM (SELECT x.`role_id`
                                    FROM `roles_privileges_map` x
                                    JOIN `privileges` xp ON xp.`privilege_id` = x.`privilege_id`
                                   WHERE xp.`privilege_name` IN ('add-test-type.php', 'edit-test-type.php',
                                         '/generic-tests/configuration/add-test-type.php',
                                         '/generic-tests/configuration/edit-test-type.php',
                                         '/generic-tests/configuration/test-type.php')) w
                    WHERE w.`role_id` = m.`role_id`);

INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT m.`role_id`, good.`privilege_id`
  FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id`
  JOIN (SELECT '/admin/monitoring/systemSettings.php' AS old_name, '/admin/monitoring/system-settings.php' AS new_name, NULL AS new_resource, NULL AS new_display
        UNION ALL SELECT '/vl/program-management/storage-reports.php', '/vl/program-management/sample-storage-reports.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlResultAllFieldExportInExcel.php', '/vl/program-management/vl-export-data.php', NULL, 'Export VL Data'
        UNION ALL SELECT '/hepatitis/results/add-samples-from-manifest.php', '/hepatitis/requests/add-samples-from-manifest.php', 'hepatitis-requests', NULL
        UNION ALL SELECT '/tb/management/tb-sample-type.php', '/tb/reference/tb-sample-type.php', 'tb-reference', NULL
        UNION ALL SELECT '/covid-19/results//import-result/import-file.php?t=covid19', '/import-result/import-file.php?t=covid19', NULL, 'Import COVID-19 Results from Files'
        UNION ALL SELECT 'testType.php', '/generic-tests/configuration/test-type.php', 'generic-tests-config', 'Add/Edit Test Types'
        UNION ALL SELECT 'add-test-type.php', '/generic-tests/configuration/add-test-type.php', 'generic-tests-config', 'Add Test Type'
        UNION ALL SELECT 'edit-test-type.php', '/generic-tests/configuration/edit-test-type.php', 'generic-tests-config', 'Edit Test Type'
        UNION ALL SELECT 'covid-19-confirmation-manifest.php', '/covid-19/results/covid-19-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-add-confirmation-manifest.php', '/covid-19/results/covid-19-add-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-edit-confirmation-manifest.php', '/covid-19/results/covid-19-edit-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'generate-confirmation-manifest.php', '/covid-19/results/generate-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/can-record-confirmatory-tests.php', '/covid-19/results/can-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/update-record-confirmatory-tests.php', '/covid-19/results/update-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19Comorbidities.php', '/covid-19/reference/add-covid19-comorbidities.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19SampleRejectionReason.php', '/covid-19/reference/add-covid19-sample-rejection-reason.php', NULL, NULL
        UNION ALL SELECT 'generic-tests-clinic-report.php', '/generic-tests/program-management/generic-tests-clinic-report.php', NULL, NULL
        UNION ALL SELECT 'testResultEmailConfig.php', '/vl/result-mail/testResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT 'editTestResultEmailConfig.php', '/vl/result-mail/editTestResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlMonthlyThresholdReport.php', '/vl/program-management/vlTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/eid/management/eidMonthlyThresholdReport.php', '/eid/management/eidTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/covid-19/management/covid19MonthlyThresholdReport.php', '/covid-19/management/covid19TestingTargetReport.php', NULL, 'Testing Target Report') c
       ON c.`old_name` = bad.`privilege_name`
  JOIN `privileges` good ON good.`privilege_name` = c.`new_name`
       AND good.`resource_id` = COALESCE(c.`new_resource`, bad.`resource_id`)
 WHERE NOT EXISTS (SELECT 1 FROM `roles_privileges_map` x
                    WHERE x.`role_id` = m.`role_id` AND x.`privilege_id` = good.`privilege_id`);

DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id`
  JOIN (SELECT '/admin/monitoring/systemSettings.php' AS old_name, '/admin/monitoring/system-settings.php' AS new_name, NULL AS new_resource, NULL AS new_display
        UNION ALL SELECT '/vl/program-management/storage-reports.php', '/vl/program-management/sample-storage-reports.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlResultAllFieldExportInExcel.php', '/vl/program-management/vl-export-data.php', NULL, 'Export VL Data'
        UNION ALL SELECT '/hepatitis/results/add-samples-from-manifest.php', '/hepatitis/requests/add-samples-from-manifest.php', 'hepatitis-requests', NULL
        UNION ALL SELECT '/tb/management/tb-sample-type.php', '/tb/reference/tb-sample-type.php', 'tb-reference', NULL
        UNION ALL SELECT '/covid-19/results//import-result/import-file.php?t=covid19', '/import-result/import-file.php?t=covid19', NULL, 'Import COVID-19 Results from Files'
        UNION ALL SELECT 'testType.php', '/generic-tests/configuration/test-type.php', 'generic-tests-config', 'Add/Edit Test Types'
        UNION ALL SELECT 'add-test-type.php', '/generic-tests/configuration/add-test-type.php', 'generic-tests-config', 'Add Test Type'
        UNION ALL SELECT 'edit-test-type.php', '/generic-tests/configuration/edit-test-type.php', 'generic-tests-config', 'Edit Test Type'
        UNION ALL SELECT 'covid-19-confirmation-manifest.php', '/covid-19/results/covid-19-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-add-confirmation-manifest.php', '/covid-19/results/covid-19-add-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-edit-confirmation-manifest.php', '/covid-19/results/covid-19-edit-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'generate-confirmation-manifest.php', '/covid-19/results/generate-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/can-record-confirmatory-tests.php', '/covid-19/results/can-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/update-record-confirmatory-tests.php', '/covid-19/results/update-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19Comorbidities.php', '/covid-19/reference/add-covid19-comorbidities.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19SampleRejectionReason.php', '/covid-19/reference/add-covid19-sample-rejection-reason.php', NULL, NULL
        UNION ALL SELECT 'generic-tests-clinic-report.php', '/generic-tests/program-management/generic-tests-clinic-report.php', NULL, NULL
        UNION ALL SELECT 'testResultEmailConfig.php', '/vl/result-mail/testResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT 'editTestResultEmailConfig.php', '/vl/result-mail/editTestResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlMonthlyThresholdReport.php', '/vl/program-management/vlTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/eid/management/eidMonthlyThresholdReport.php', '/eid/management/eidTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/covid-19/management/covid19MonthlyThresholdReport.php', '/covid-19/management/covid19TestingTargetReport.php', NULL, 'Testing Target Report') c
       ON c.`old_name` = bad.`privilege_name`
  JOIN `privileges` good ON good.`privilege_name` = c.`new_name`
       AND good.`resource_id` = COALESCE(c.`new_resource`, bad.`resource_id`);

DELETE bad FROM `privileges` bad
  JOIN (SELECT '/admin/monitoring/systemSettings.php' AS old_name, '/admin/monitoring/system-settings.php' AS new_name, NULL AS new_resource, NULL AS new_display
        UNION ALL SELECT '/vl/program-management/storage-reports.php', '/vl/program-management/sample-storage-reports.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlResultAllFieldExportInExcel.php', '/vl/program-management/vl-export-data.php', NULL, 'Export VL Data'
        UNION ALL SELECT '/hepatitis/results/add-samples-from-manifest.php', '/hepatitis/requests/add-samples-from-manifest.php', 'hepatitis-requests', NULL
        UNION ALL SELECT '/tb/management/tb-sample-type.php', '/tb/reference/tb-sample-type.php', 'tb-reference', NULL
        UNION ALL SELECT '/covid-19/results//import-result/import-file.php?t=covid19', '/import-result/import-file.php?t=covid19', NULL, 'Import COVID-19 Results from Files'
        UNION ALL SELECT 'testType.php', '/generic-tests/configuration/test-type.php', 'generic-tests-config', 'Add/Edit Test Types'
        UNION ALL SELECT 'add-test-type.php', '/generic-tests/configuration/add-test-type.php', 'generic-tests-config', 'Add Test Type'
        UNION ALL SELECT 'edit-test-type.php', '/generic-tests/configuration/edit-test-type.php', 'generic-tests-config', 'Edit Test Type'
        UNION ALL SELECT 'covid-19-confirmation-manifest.php', '/covid-19/results/covid-19-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-add-confirmation-manifest.php', '/covid-19/results/covid-19-add-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-edit-confirmation-manifest.php', '/covid-19/results/covid-19-edit-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'generate-confirmation-manifest.php', '/covid-19/results/generate-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/can-record-confirmatory-tests.php', '/covid-19/results/can-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/update-record-confirmatory-tests.php', '/covid-19/results/update-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19Comorbidities.php', '/covid-19/reference/add-covid19-comorbidities.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19SampleRejectionReason.php', '/covid-19/reference/add-covid19-sample-rejection-reason.php', NULL, NULL
        UNION ALL SELECT 'generic-tests-clinic-report.php', '/generic-tests/program-management/generic-tests-clinic-report.php', NULL, NULL
        UNION ALL SELECT 'testResultEmailConfig.php', '/vl/result-mail/testResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT 'editTestResultEmailConfig.php', '/vl/result-mail/editTestResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlMonthlyThresholdReport.php', '/vl/program-management/vlTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/eid/management/eidMonthlyThresholdReport.php', '/eid/management/eidTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/covid-19/management/covid19MonthlyThresholdReport.php', '/covid-19/management/covid19TestingTargetReport.php', NULL, 'Testing Target Report') c
       ON c.`old_name` = bad.`privilege_name`
  JOIN `privileges` good ON good.`privilege_name` = c.`new_name`
       AND good.`resource_id` = COALESCE(c.`new_resource`, bad.`resource_id`);

UPDATE IGNORE `privileges` p
  JOIN (SELECT '/admin/monitoring/systemSettings.php' AS old_name, '/admin/monitoring/system-settings.php' AS new_name, NULL AS new_resource, NULL AS new_display
        UNION ALL SELECT '/vl/program-management/storage-reports.php', '/vl/program-management/sample-storage-reports.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlResultAllFieldExportInExcel.php', '/vl/program-management/vl-export-data.php', NULL, 'Export VL Data'
        UNION ALL SELECT '/hepatitis/results/add-samples-from-manifest.php', '/hepatitis/requests/add-samples-from-manifest.php', 'hepatitis-requests', NULL
        UNION ALL SELECT '/tb/management/tb-sample-type.php', '/tb/reference/tb-sample-type.php', 'tb-reference', NULL
        UNION ALL SELECT '/covid-19/results//import-result/import-file.php?t=covid19', '/import-result/import-file.php?t=covid19', NULL, 'Import COVID-19 Results from Files'
        UNION ALL SELECT 'testType.php', '/generic-tests/configuration/test-type.php', 'generic-tests-config', 'Add/Edit Test Types'
        UNION ALL SELECT 'add-test-type.php', '/generic-tests/configuration/add-test-type.php', 'generic-tests-config', 'Add Test Type'
        UNION ALL SELECT 'edit-test-type.php', '/generic-tests/configuration/edit-test-type.php', 'generic-tests-config', 'Edit Test Type'
        UNION ALL SELECT 'covid-19-confirmation-manifest.php', '/covid-19/results/covid-19-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-add-confirmation-manifest.php', '/covid-19/results/covid-19-add-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'covid-19-edit-confirmation-manifest.php', '/covid-19/results/covid-19-edit-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT 'generate-confirmation-manifest.php', '/covid-19/results/generate-confirmation-manifest.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/can-record-confirmatory-tests.php', '/covid-19/results/can-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/requests/update-record-confirmatory-tests.php', '/covid-19/results/update-record-confirmatory-tests.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19Comorbidities.php', '/covid-19/reference/add-covid19-comorbidities.php', NULL, NULL
        UNION ALL SELECT '/covid-19/reference/addCovid19SampleRejectionReason.php', '/covid-19/reference/add-covid19-sample-rejection-reason.php', NULL, NULL
        UNION ALL SELECT 'generic-tests-clinic-report.php', '/generic-tests/program-management/generic-tests-clinic-report.php', NULL, NULL
        UNION ALL SELECT 'testResultEmailConfig.php', '/vl/result-mail/testResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT 'editTestResultEmailConfig.php', '/vl/result-mail/editTestResultEmailConfig.php', NULL, NULL
        UNION ALL SELECT '/vl/program-management/vlMonthlyThresholdReport.php', '/vl/program-management/vlTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/eid/management/eidMonthlyThresholdReport.php', '/eid/management/eidTestingTargetReport.php', NULL, 'Testing Target Report'
        UNION ALL SELECT '/covid-19/management/covid19MonthlyThresholdReport.php', '/covid-19/management/covid19TestingTargetReport.php', NULL, 'Testing Target Report') c
       ON c.`old_name` = p.`privilege_name`
   SET p.`privilege_name` = c.`new_name`,
       p.`resource_id` = COALESCE(c.`new_resource`, p.`resource_id`),
       p.`display_name` = COALESCE(c.`new_display`, p.`display_name`);

-- 3. Pages removed with nothing in their place.
DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` p ON p.`privilege_id` = m.`privilege_id`
 WHERE p.`privilege_name` IN ('/covid-19/reference/editCovid19Comorbidities.php',
                              '/covid-19/reference/editCovid19SampleRejectionReason.php',
                              '/covid-19/requests/covid-19-sync-request.php', '/covid-19/requests/record-final-result.php',
                              '/generic-tests/program-management/generic-monthly-threshold-report.php',
                              '/generic-tests/requests/clone-request.php', '/vl/program-management/vlTestResultStatus.php',
                              'testRequestEmailConfig.php', 'editTestRequestEmailConfig.php');
DELETE FROM `privileges`
 WHERE `privilege_name` IN ('/covid-19/reference/editCovid19Comorbidities.php',
                            '/covid-19/reference/editCovid19SampleRejectionReason.php',
                            '/covid-19/requests/covid-19-sync-request.php', '/covid-19/requests/record-final-result.php',
                            '/generic-tests/program-management/generic-monthly-threshold-report.php',
                            '/generic-tests/requests/clone-request.php', '/vl/program-management/vlTestResultStatus.php',
                            'testRequestEmailConfig.php', 'editTestRequestEmailConfig.php');
-- Their resources are left with no privileges.
DELETE r FROM `resources` r
 WHERE r.`resource_id` IN ('test-type', 'test-request-email-config')
   AND NOT EXISTS (SELECT 1 FROM `privileges` p WHERE p.`resource_id` = r.`resource_id`);

-- 4. CD4 had no "Edit Locked Samples" privilege, so only the superadmin could
--    edit a locked CD4 sample. Every other test type has one.
INSERT INTO `privileges` (`resource_id`, `privilege_name`, `display_name`, `display_order`, `show_mode`)
SELECT 'cd4-requests', '/cd4/requests/edit-locked-cd4-samples', 'Edit Locked Samples', 5, 'always'
  FROM DUAL
 WHERE EXISTS (SELECT 1 FROM `resources` WHERE `resource_id` = 'cd4-requests')
   AND NOT EXISTS (SELECT 1 FROM `privileges` WHERE `privilege_name` = '/cd4/requests/edit-locked-cd4-samples');

-- 5. VL and COVID-19 had no "Email Test Result" privilege. Their pages opened
--    only for a role that could email another module's results. No role gets
--    the new privileges here: an administrator grants them.
INSERT INTO `privileges` (`resource_id`, `privilege_name`, `display_name`, `display_order`, `show_mode`)
SELECT p.`resource_id`, p.`privilege_name`, 'Email Test Result', NULL, 'always'
  FROM (SELECT 'vl-results' AS resource_id, '/vl/results/email-results.php' AS privilege_name
        UNION ALL SELECT 'covid-19-results', '/covid-19/results/email-results.php') p
 WHERE EXISTS (SELECT 1 FROM `resources` r WHERE r.`resource_id` = p.`resource_id`)
   AND NOT EXISTS (SELECT 1 FROM `privileges` x WHERE x.`privilege_name` = p.`privilege_name`);

UPDATE `system_config` SET `value` = '5.9.9' WHERE `system_config`.`name` = 'sc_version';
