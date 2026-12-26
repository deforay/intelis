-- Migration file for version 5.9.41
-- Created on 2026-12-26 05:59:30


-- A new sample has no answer to Is Sample Rejected? until the lab gives one. Saved samples keep theirs.
ALTER TABLE `form_vl` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_eid` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_covid19` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_tb` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_hepatitis` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_cd4` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;
ALTER TABLE `form_generic` CHANGE `is_sample_rejected` `is_sample_rejected` ENUM('yes','no') CHARACTER SET utf8mb4 NULL DEFAULT NULL;

UPDATE `system_config` SET `value` = '5.9.41' WHERE `system_config`.`name` = 'sc_version';

