-- Migration file for version 5.9.48
-- Created on 2027-01-02 16:00:00

-- New installations got en_EN, which is not a language of InteLIS. They show English, so nothing
-- changes for the users.
UPDATE `global_config` SET `value` = 'en_US' WHERE `name` = 'app_locale' AND `value` = 'en_EN';

UPDATE `system_config` SET `value` = '5.9.48' WHERE `system_config`.`name` = 'sc_version';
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
