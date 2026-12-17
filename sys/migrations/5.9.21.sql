-- Migration file for version 5.9.21
-- Created on 2026-12-17 11:38:14


-- Instrument events, and daily usage rows, stored together share one time, so
-- the lab metadata sync pages them by time and then by row id. These hold the
-- id of the last row sent.
ALTER TABLE `s_vlsm_instance` ADD COLUMN `last_instrument_activity_id` BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `s_vlsm_instance` ADD COLUMN `last_instrument_usage_id` BIGINT UNSIGNED NULL DEFAULT NULL;

-- A LIS sent the STS only its active users with a login, so STS reports showed
-- no name for a tester an import added or a user who left. Every user goes now,
-- but only once changed: these are marked changed so the next sync sends them.
UPDATE `user_details` SET `updated_datetime` = CURRENT_TIMESTAMP WHERE (COALESCE(`login_id`, '') = '' OR COALESCE(`status`, '') <> 'active') AND EXISTS (SELECT 1 FROM `system_config` WHERE `name` = 'sc_user_type' AND `value` IN ('vluser', 'lismode'));

UPDATE `system_config` SET `value` = '5.9.21' WHERE `system_config`.`name` = 'sc_version';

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
