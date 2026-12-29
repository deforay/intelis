-- Migration file for version 5.9.46
-- Created on 2026-12-29 16:30:00

-- The API of an STS now refuses a sample that is outside the user's clinics and lab. Until now
-- it only logged a warning. Integration accounts, such as an EMR's, send for every clinic as before.
-- To go back to warnings on a server, set the value to 'no'. No later version changes it.
UPDATE `global_config` SET `value` = 'yes' WHERE `name` = 'api_facility_scope_enforce';

INSERT INTO `global_config` (`name`, `display_name`, `value`, `category`, `status`)
SELECT 'api_facility_scope_enforce', 'Enforce API facility scope (vs observe-only)', 'yes', 'api', 'active'
  FROM (SELECT COUNT(*) AS saved FROM `global_config` WHERE `name` = 'api_facility_scope_enforce') AS n
 WHERE n.saved = 0;

UPDATE `system_config` SET `value` = '5.9.46' WHERE `system_config`.`name` = 'sc_version';
