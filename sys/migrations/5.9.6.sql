-- Migration file for version 5.9.6
-- Created on 2026-11-30 16:12:12

-- Custom Tests had two result-mail menu entries. "Send Result Mail" opened the old
-- mail page, which posted to an empty page, so it sent nothing. The pages are removed,
-- and so is the entry. "E-mail Test Result" sends Custom Tests results.
DELETE FROM `s_app_menu` WHERE `link` = '/generic-tests/mail/mail-generic-tests-results.php';


UPDATE `system_config` SET `value` = '5.9.6' WHERE `system_config`.`name` = 'sc_version';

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
