-- Migration file for version 5.9.18
-- Created on 2026-12-10 15:40:02

-- Pages renamed to kebab-case (bin/dev/rename-pages.php). A name may carry a
-- query string, which is kept. Role grants link by privilege_id, so they stay.
UPDATE `privileges` SET `privilege_name` = CONCAT('/includes/add-new-field.php', SUBSTRING(`privilege_name`, 26)) WHERE `privilege_name` = '/includes/addNewField.php' OR LEFT(`privilege_name`, 26) = '/includes/addNewField.php?';
UPDATE `privileges` SET `parent_privilege` = CONCAT('/includes/add-new-field.php', SUBSTRING(`parent_privilege`, 26)) WHERE `parent_privilege` = '/includes/addNewField.php' OR LEFT(`parent_privilege`, 26) = '/includes/addNewField.php?';
UPDATE `roles` SET `landing_page` = CONCAT('/includes/add-new-field.php', SUBSTRING(`landing_page`, 26)) WHERE `landing_page` = '/includes/addNewField.php' OR LEFT(`landing_page`, 26) = '/includes/addNewField.php?';
UPDATE `s_app_menu` SET `link` = CONCAT('/includes/add-new-field.php', SUBSTRING(`link`, 26)) WHERE `link` = '/includes/addNewField.php' OR LEFT(`link`, 26) = '/includes/addNewField.php?';
UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',/includes/addNewField.php,', ',/includes/add-new-field.php,'), ',/includes/addNewField.php?', ',/includes/add-new-field.php?')) WHERE FIND_IN_SET('/includes/addNewField.php', `inner_pages`) > 0 OR LOCATE(',/includes/addNewField.php?', CONCAT(',', `inner_pages`)) > 0;
UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '"/includes/addNewField.php"', '"/includes/add-new-field.php"'), '"/includes/addNewField.php?', '"/includes/add-new-field.php?') AS JSON) WHERE CAST(`shared_privileges` AS CHAR) LIKE '%"/includes/addNewField.php%';
UPDATE `privileges` SET `privilege_name` = CONCAT('/includes/check-duplicate.php', SUBSTRING(`privilege_name`, 29)) WHERE `privilege_name` = '/includes/checkDuplicate.php' OR LEFT(`privilege_name`, 29) = '/includes/checkDuplicate.php?';
UPDATE `privileges` SET `parent_privilege` = CONCAT('/includes/check-duplicate.php', SUBSTRING(`parent_privilege`, 29)) WHERE `parent_privilege` = '/includes/checkDuplicate.php' OR LEFT(`parent_privilege`, 29) = '/includes/checkDuplicate.php?';
UPDATE `roles` SET `landing_page` = CONCAT('/includes/check-duplicate.php', SUBSTRING(`landing_page`, 29)) WHERE `landing_page` = '/includes/checkDuplicate.php' OR LEFT(`landing_page`, 29) = '/includes/checkDuplicate.php?';
UPDATE `s_app_menu` SET `link` = CONCAT('/includes/check-duplicate.php', SUBSTRING(`link`, 29)) WHERE `link` = '/includes/checkDuplicate.php' OR LEFT(`link`, 29) = '/includes/checkDuplicate.php?';
UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',/includes/checkDuplicate.php,', ',/includes/check-duplicate.php,'), ',/includes/checkDuplicate.php?', ',/includes/check-duplicate.php?')) WHERE FIND_IN_SET('/includes/checkDuplicate.php', `inner_pages`) > 0 OR LOCATE(',/includes/checkDuplicate.php?', CONCAT(',', `inner_pages`)) > 0;
UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '"/includes/checkDuplicate.php"', '"/includes/check-duplicate.php"'), '"/includes/checkDuplicate.php?', '"/includes/check-duplicate.php?') AS JSON) WHERE CAST(`shared_privileges` AS CHAR) LIKE '%"/includes/checkDuplicate.php%';
UPDATE `privileges` SET `privilege_name` = CONCAT('/includes/get-lab-testing-points.php', SUBSTRING(`privilege_name`, 31)) WHERE `privilege_name` = '/includes/getTestingPoints.php' OR LEFT(`privilege_name`, 31) = '/includes/getTestingPoints.php?';
UPDATE `privileges` SET `parent_privilege` = CONCAT('/includes/get-lab-testing-points.php', SUBSTRING(`parent_privilege`, 31)) WHERE `parent_privilege` = '/includes/getTestingPoints.php' OR LEFT(`parent_privilege`, 31) = '/includes/getTestingPoints.php?';
UPDATE `roles` SET `landing_page` = CONCAT('/includes/get-lab-testing-points.php', SUBSTRING(`landing_page`, 31)) WHERE `landing_page` = '/includes/getTestingPoints.php' OR LEFT(`landing_page`, 31) = '/includes/getTestingPoints.php?';
UPDATE `s_app_menu` SET `link` = CONCAT('/includes/get-lab-testing-points.php', SUBSTRING(`link`, 31)) WHERE `link` = '/includes/getTestingPoints.php' OR LEFT(`link`, 31) = '/includes/getTestingPoints.php?';
UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',/includes/getTestingPoints.php,', ',/includes/get-lab-testing-points.php,'), ',/includes/getTestingPoints.php?', ',/includes/get-lab-testing-points.php?')) WHERE FIND_IN_SET('/includes/getTestingPoints.php', `inner_pages`) > 0 OR LOCATE(',/includes/getTestingPoints.php?', CONCAT(',', `inner_pages`)) > 0;
UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '"/includes/getTestingPoints.php"', '"/includes/get-lab-testing-points.php"'), '"/includes/getTestingPoints.php?', '"/includes/get-lab-testing-points.php?') AS JSON) WHERE CAST(`shared_privileges` AS CHAR) LIKE '%"/includes/getTestingPoints.php%';
UPDATE `privileges` SET `privilege_name` = CONCAT('/includes/site-information-dropdown-options.php', SUBSTRING(`privilege_name`, 45)) WHERE `privilege_name` = '/includes/siteInformationDropdownOptions.php' OR LEFT(`privilege_name`, 45) = '/includes/siteInformationDropdownOptions.php?';
UPDATE `privileges` SET `parent_privilege` = CONCAT('/includes/site-information-dropdown-options.php', SUBSTRING(`parent_privilege`, 45)) WHERE `parent_privilege` = '/includes/siteInformationDropdownOptions.php' OR LEFT(`parent_privilege`, 45) = '/includes/siteInformationDropdownOptions.php?';
UPDATE `roles` SET `landing_page` = CONCAT('/includes/site-information-dropdown-options.php', SUBSTRING(`landing_page`, 45)) WHERE `landing_page` = '/includes/siteInformationDropdownOptions.php' OR LEFT(`landing_page`, 45) = '/includes/siteInformationDropdownOptions.php?';
UPDATE `s_app_menu` SET `link` = CONCAT('/includes/site-information-dropdown-options.php', SUBSTRING(`link`, 45)) WHERE `link` = '/includes/siteInformationDropdownOptions.php' OR LEFT(`link`, 45) = '/includes/siteInformationDropdownOptions.php?';
UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',/includes/siteInformationDropdownOptions.php,', ',/includes/site-information-dropdown-options.php,'), ',/includes/siteInformationDropdownOptions.php?', ',/includes/site-information-dropdown-options.php?')) WHERE FIND_IN_SET('/includes/siteInformationDropdownOptions.php', `inner_pages`) > 0 OR LOCATE(',/includes/siteInformationDropdownOptions.php?', CONCAT(',', `inner_pages`)) > 0;
UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '"/includes/siteInformationDropdownOptions.php"', '"/includes/site-information-dropdown-options.php"'), '"/includes/siteInformationDropdownOptions.php?', '"/includes/site-information-dropdown-options.php?') AS JSON) WHERE CAST(`shared_privileges` AS CHAR) LIKE '%"/includes/siteInformationDropdownOptions.php%';
UPDATE `privileges` SET `privilege_name` = CONCAT('/includes/validate-phone-number.php', SUBSTRING(`privilege_name`, 34)) WHERE `privilege_name` = '/includes/validatePhoneNumber.php' OR LEFT(`privilege_name`, 34) = '/includes/validatePhoneNumber.php?';
UPDATE `privileges` SET `parent_privilege` = CONCAT('/includes/validate-phone-number.php', SUBSTRING(`parent_privilege`, 34)) WHERE `parent_privilege` = '/includes/validatePhoneNumber.php' OR LEFT(`parent_privilege`, 34) = '/includes/validatePhoneNumber.php?';
UPDATE `roles` SET `landing_page` = CONCAT('/includes/validate-phone-number.php', SUBSTRING(`landing_page`, 34)) WHERE `landing_page` = '/includes/validatePhoneNumber.php' OR LEFT(`landing_page`, 34) = '/includes/validatePhoneNumber.php?';
UPDATE `s_app_menu` SET `link` = CONCAT('/includes/validate-phone-number.php', SUBSTRING(`link`, 34)) WHERE `link` = '/includes/validatePhoneNumber.php' OR LEFT(`link`, 34) = '/includes/validatePhoneNumber.php?';
UPDATE `s_app_menu` SET `inner_pages` = TRIM(BOTH ',' FROM REPLACE(REPLACE(CONCAT(',', `inner_pages`, ','), ',/includes/validatePhoneNumber.php,', ',/includes/validate-phone-number.php,'), ',/includes/validatePhoneNumber.php?', ',/includes/validate-phone-number.php?')) WHERE FIND_IN_SET('/includes/validatePhoneNumber.php', `inner_pages`) > 0 OR LOCATE(',/includes/validatePhoneNumber.php?', CONCAT(',', `inner_pages`)) > 0;
UPDATE `privileges` SET `shared_privileges` = CAST(REPLACE(REPLACE(CAST(`shared_privileges` AS CHAR), '"/includes/validatePhoneNumber.php"', '"/includes/validate-phone-number.php"'), '"/includes/validatePhoneNumber.php?', '"/includes/validate-phone-number.php?') AS JSON) WHERE CAST(`shared_privileges` AS CHAR) LIKE '%"/includes/validatePhoneNumber.php%';

UPDATE `system_config` SET `value` = '5.9.18' WHERE `system_config`.`name` = 'sc_version';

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
