-- Migration file for version 5.9.23
-- Created on 2026-12-18 08:21:52

-- API token renewal. A renewed token keeps the one before it working until the
-- client first uses the new one, then for 7 more days, for other phones that
-- share the account. Until then api_token_previous_until stays NULL.
ALTER TABLE `user_details` ADD COLUMN `api_token_previous` MEDIUMTEXT NULL DEFAULT NULL;
ALTER TABLE `user_details` ADD COLUMN `api_token_previous_until` DATETIME NULL DEFAULT NULL;

-- A token older than this many days is renewed on its next successful call.
-- A user's own api_token_exipiration_days wins; 0 there, or here, never renews.
INSERT INTO `global_config` (`display_name`, `name`, `value`, `category`, `remote_sync_needed`, `updated_datetime`, `status`)
VALUES ('Renew API Tokens After Days', 'api_token_renewal_days', '30', 'api', 'no', CURRENT_TIMESTAMP, 'active')
ON DUPLICATE KEY UPDATE `name` = `name`;

UPDATE `system_config` SET `value` = '5.9.23' WHERE `system_config`.`name` = 'sc_version';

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
