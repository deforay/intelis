-- Migration file for version 5.9.10
-- Created on 2026-12-08

-- Installs upgraded from before 5.2.9 show "Freezer/Storage Reports" twice in
-- the VL menu. One copy links to sampleStorageReports.php, a page that is not
-- there. Where the right link exists, the dead copy goes. Otherwise it takes
-- the right link.
DELETE dead FROM `s_app_menu` dead
  JOIN `s_app_menu` good ON good.`link` = '/vl/program-management/sample-storage-reports.php'
 WHERE dead.`link` = '/vl/program-management/sampleStorageReports.php';

UPDATE `s_app_menu` SET `link` = '/vl/program-management/sample-storage-reports.php'
 WHERE `link` = '/vl/program-management/sampleStorageReports.php';

UPDATE `system_config` SET `value` = '5.9.10' WHERE `system_config`.`name` = 'sc_version';
