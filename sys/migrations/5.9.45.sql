-- Migration file for version 5.9.45
-- Created on 2026-12-28 15:04:36

-- These settings came with versions 4.4.3 and 5.1.3. Some servers do not have them, and the settings
-- page changes existing rows only. A missing setting prints no QR code, so nothing changes. A saved
-- value stays.
INSERT INTO `global_config`
(`display_name`, `name`, `value`, `category`, `remote_sync_needed`, `updated_datetime`, `updated_by`, `status`)
SELECT s.`display_name`, s.`name`, 'no', s.`category`, 'no', NOW(), NULL, 'active'
  FROM (
    SELECT 'VL Report QR Code' AS `display_name`, 'vl_report_qr_code' AS `name`, 'vl' AS `category`
    UNION ALL SELECT 'EID Report QR Code', 'eid_report_qr_code', 'EID'
    UNION ALL SELECT 'Hepatitis Report QR Code', 'hepatitis_report_qr_code', NULL
    UNION ALL SELECT 'COVID-19 Report QR Code', 'covid19_report_qr_code', NULL
  ) s
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT `name` FROM `global_config`) x WHERE x.`name` = s.`name`);

UPDATE `system_config` SET `value` = '5.9.45' WHERE `system_config`.`name` = 'sc_version';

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
