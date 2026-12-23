-- Migration file for version 5.9.32
-- Created on 2026-12-23 12:30:12

-- Outreach: a Custom Tests sample collected outside any clinic is saved under the
-- one Outreach facility, which has no district. The sample keeps the district, and
-- the place if one was typed. One statement, so MySQL rebuilds the table once.
ALTER TABLE `form_generic`
  ADD COLUMN `collection_district_id` INT NULL DEFAULT NULL,
  ADD COLUMN `collection_place` VARCHAR(255) NULL DEFAULT NULL;

-- Each Custom Test allows Outreach samples or not.
ALTER TABLE `r_test_types` ADD COLUMN `allow_outreach` VARCHAR(3) NOT NULL DEFAULT 'no';

-- A lab that synced its tests before this column existed asks for all of them again.
UPDATE `r_test_types` SET `updated_datetime` = '2000-01-01 00:00:00' WHERE EXISTS (SELECT 1 FROM `system_config` WHERE `name` = 'sc_user_type' AND `value` IN ('vluser', 'lismode'));

UPDATE `system_config` SET `value` = '5.9.32' WHERE `system_config`.`name` = 'sc_version';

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
