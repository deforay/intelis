-- Migration file for version 5.9.29
-- Created on 2026-12-21 08:20:32

-- The token before a renewal stops working once no client has used it for 30
-- days. A client that keeps calling with it keeps working: each day's first
-- successful call writes the date here. Tokens already kept get today, so
-- each has its full 30 days from this upgrade.
ALTER TABLE `user_details` ADD COLUMN `api_token_previous_last_used` DATETIME NULL DEFAULT NULL;
UPDATE `user_details` SET `api_token_previous_last_used` = NOW()
 WHERE `api_token_previous` IS NOT NULL AND `api_token_previous_last_used` IS NULL;

UPDATE `system_config` SET `value` = '5.9.29' WHERE `system_config`.`name` = 'sc_version';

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
