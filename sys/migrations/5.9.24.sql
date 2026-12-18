-- Migration file for version 5.9.24
-- Created on 2026-12-18 08:42:32


-- On a LIS: the lab's name as the STS gave it when the lab connected, kept with
-- the lab id it was given for, so the web setup never shows a name left from
-- another STS's lists.
INSERT IGNORE INTO `system_config` (`display_name`, `name`, `value`) VALUES ('Testing Lab Name', 'sc_testing_lab_name', NULL);

UPDATE `system_config` SET `value` = '5.9.24' WHERE `system_config`.`name` = 'sc_version';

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
