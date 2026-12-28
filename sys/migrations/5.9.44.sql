-- Migration file for version 5.9.44
-- Created on 2026-12-28 08:54:58

-- These settings came with version 4.5.1. Some servers do not have them, and the settings page
-- changes existing rows only. A missing setting counts as no, so nothing changes. A saved value stays.
INSERT INTO `global_config`
(`display_name`, `name`, `value`, `category`, `remote_sync_needed`, `updated_datetime`, `updated_by`, `status`)
SELECT s.`display_name`, s.`name`, 'no', s.`category`, 'no', NOW(), NULL, 'active'
  FROM (
    SELECT 'VL Auto Approve API Results' AS `display_name`, 'vl_auto_approve_api_results' AS `name`, 'vl' AS `category`
    UNION ALL SELECT 'EID Auto Approve API Results', 'eid_auto_approve_api_results', 'eid'
    UNION ALL SELECT 'COVID-19 Auto Approve API Results', 'covid19_auto_approve_api_results', 'covid19'
    UNION ALL SELECT 'TB Auto Approve API Results', 'tb_auto_approve_api_results', 'tb'
  ) s
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT `name` FROM `global_config`) x WHERE x.`name` = s.`name`);

UPDATE `system_config` SET `value` = '5.9.44' WHERE `system_config`.`name` = 'sc_version';

-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
-- END OF VERSION --
