-- Migration file for version 5.9.11
-- Created on 2026-12-09

-- Menu and privilege names are translation keys. These four were renamed in the
-- code, so the stored names no longer matched a key and showed in English.
UPDATE `s_app_menu` SET `display_text` = 'Email Test Results' WHERE `display_text` = 'E-mail Test Result';
UPDATE `s_app_menu` SET `display_text` = 'COVID-19 QC Data' WHERE `display_text` = 'Covid-19 QC Data';
UPDATE `privileges` SET `display_name` = 'COVID-19 QC Data' WHERE `display_name` = 'Covid-19 QC Data';
UPDATE `privileges` SET `display_name` = 'Add Geographical Division' WHERE `display_name` = 'Add Geographical Divisions';
UPDATE `privileges` SET `display_name` = 'Edit Geographical Division' WHERE `display_name` = 'Edit Geographical Divisions';

UPDATE `system_config` SET `value` = '5.9.11' WHERE `system_config`.`name` = 'sc_version';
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
