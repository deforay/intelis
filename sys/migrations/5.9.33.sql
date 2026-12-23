-- Migration file for version 5.9.33
-- Created on 2026-12-23 15:15:38

-- A manifest is looked up by its code: when a lab receives it, in the filters of
-- the sample lists, and in the sync. Without these indexes each lookup reads
-- every sample. A text column needs a length, and a code is far shorter than 64.
ALTER TABLE `form_vl` ADD INDEX `sample_package_code` (`sample_package_code`);
ALTER TABLE `form_eid` ADD INDEX `sample_package_code` (`sample_package_code`);
ALTER TABLE `form_cd4` ADD INDEX `sample_package_code` (`sample_package_code`);
ALTER TABLE `form_covid19` ADD INDEX `sample_package_code` (`sample_package_code`(64));
ALTER TABLE `form_hepatitis` ADD INDEX `sample_package_code` (`sample_package_code`(64));
ALTER TABLE `form_tb` ADD INDEX `sample_package_code` (`sample_package_code`(64));
ALTER TABLE `form_generic` ADD INDEX `sample_package_code` (`sample_package_code`(64));

-- TB and Custom Tests look for a code in both columns at once.
ALTER TABLE `form_tb` ADD INDEX `referral_manifest_code` (`referral_manifest_code`);
ALTER TABLE `form_generic` ADD INDEX `referral_manifest_code` (`referral_manifest_code`);

ALTER TABLE `specimen_manifests` ADD INDEX `manifest_code` (`manifest_code`);

UPDATE `system_config` SET `value` = '5.9.33' WHERE `system_config`.`name` = 'sc_version';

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
