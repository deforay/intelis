-- Migration file for version 5.9.35
-- Created on 2026-12-23 15:53:16

-- The sample lists look for the start of an External Sample ID. Without an index each
-- search reads every sample. A code is far shorter than 64.
ALTER TABLE `form_vl` ADD INDEX `external_sample_code` (`external_sample_code`);
ALTER TABLE `form_eid` ADD INDEX `external_sample_code` (`external_sample_code`(64));
ALTER TABLE `form_hepatitis` ADD INDEX `external_sample_code` (`external_sample_code`(64));

UPDATE `system_config` SET `value` = '5.9.35' WHERE `system_config`.`name` = 'sc_version';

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
