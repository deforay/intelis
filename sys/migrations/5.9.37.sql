-- Migration file for version 5.9.37
-- Created on 2026-12-24 14:20:00


-- An encrypted text is longer than the plain one: 64 characters held 8 bytes, and 100 held
-- 35. A longer name or patient ID was cut, and nothing can decrypt a cut text. The change
-- of length keeps the rows where they are, and samples can be saved while it runs.
-- 512 and not less: 5.2.4 gave form_vl that length, and an instance may still have it.
ALTER TABLE `form_cd4` MODIFY `patient_first_name` varchar(512) DEFAULT NULL, MODIFY `patient_middle_name` varchar(512) DEFAULT NULL, MODIFY `patient_last_name` varchar(512) DEFAULT NULL, MODIFY `patient_art_no` varchar(512) DEFAULT NULL;
ALTER TABLE `form_vl` MODIFY `patient_first_name` varchar(512) DEFAULT NULL, MODIFY `patient_middle_name` varchar(512) DEFAULT NULL, MODIFY `patient_last_name` varchar(512) DEFAULT NULL, MODIFY `patient_art_no` varchar(512) DEFAULT NULL;

-- "Encrypt PII" on an instance with no encryption key saved the patient as plain text, but
-- marked the sample encrypted, so its patient showed blank. Take the mark off a row when
-- none of its patient columns holds an encrypted text: 55 or more characters of base64.
-- The dates of change stay as they are: every instance repairs its own rows.
-- Not on form 4: its users chose the option on purpose, to keep these patients from view.
UPDATE `form_vl` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_art_no`, `patient_first_name`, `patient_middle_name`, `patient_last_name`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_cd4` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_art_no`, `patient_first_name`, `patient_middle_name`, `patient_last_name`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_eid` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `child_id`, `child_name`, `child_surname`, `mother_id`, `mother_name`, `mother_surname`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_covid19` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_id`, `patient_name`, `patient_surname`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_hepatitis` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_id`, `patient_name`, `patient_surname`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_tb` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_id`, `patient_name`, `patient_surname`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `form_generic` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_id`, `patient_first_name`, `patient_middle_name`, `patient_last_name`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');
UPDATE `patients` SET `is_encrypted` = 'no' WHERE `is_encrypted` = 'yes'
  AND CONCAT_WS(' ', `patient_code`, `patient_first_name`, `patient_middle_name`, `patient_last_name`) NOT REGEXP '(^| )[A-Za-z0-9_-]{55,}={0,2}( |$)'
  AND NOT EXISTS (SELECT 1 FROM `global_config` WHERE `name` = 'vl_form' AND TRIM(`value`) = '4');

UPDATE `system_config` SET `value` = '5.9.37' WHERE `system_config`.`name` = 'sc_version';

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
