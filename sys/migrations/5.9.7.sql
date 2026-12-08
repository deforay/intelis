-- Migration file for version 5.9.7
-- Created on 2026-12-06 10:17:22

-- The support form now sends through the same mail server and From address as
-- result emails. Its own mailbox settings (System Admin > SMTP Settings) are gone,
-- so remove the stored address and password.
DELETE FROM `system_config` WHERE `name` IN ('sup_email', 'sup_password');

UPDATE `system_config` SET `value` = '5.9.7' WHERE `system_config`.`name` = 'sc_version';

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
