-- Migration file for version 5.9.28
-- Created on 2026-12-19 09:55:04


-- A sort on a patient's ID or first name treats an encrypted value as empty:
-- each encrypted value carries a random nonce, so its order means nothing.
-- These indexes hold that sort, so a list sorted by either column reads them
-- in order instead of sorting every sample.
ALTER TABLE `form_vl` ADD INDEX `art_no_shown` ((IF(`is_encrypted` = 'yes', NULL, `patient_art_no`)));
ALTER TABLE `form_vl` ADD INDEX `first_name_shown` ((IF(`is_encrypted` = 'yes', NULL, `patient_first_name`)));
ALTER TABLE `form_cd4` ADD INDEX `art_no_shown` ((IF(`is_encrypted` = 'yes', NULL, `patient_art_no`)));
ALTER TABLE `form_cd4` ADD INDEX `first_name_shown` ((IF(`is_encrypted` = 'yes', NULL, `patient_first_name`)));

UPDATE `system_config` SET `value` = '5.9.28' WHERE `system_config`.`name` = 'sc_version';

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
