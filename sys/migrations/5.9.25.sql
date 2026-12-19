-- Migration file for version 5.9.25
-- Created on 2026-12-18 18:08:00


-- r_generic_test_failure_reasons was created on at least one lab with the VL
-- table's columns (failure_id, failure_reason, status) instead of its own. 5.6.2
-- added the columns it lacked, but its id column kept the name failure_id, so
-- every Custom Tests page that looks a reason up by test_failure_reason_id finds
-- none, and intelis check reports the column missing.
--
-- Renaming keeps the ids that form_generic.reason_for_failure and
-- generic_test_failure_reason_map already hold. Adding test_failure_reason_id
-- instead would create a second, empty id. On an install that already has
-- test_failure_reason_id and no failure_id this is skipped. The names and
-- statuses held in the old columns are copied across by
-- run-once/copy-old-generic-failure-reasons.php.
ALTER TABLE `r_generic_test_failure_reasons` CHANGE COLUMN `failure_id` `test_failure_reason_id` INT NOT NULL AUTO_INCREMENT;

UPDATE `system_config` SET `value` = '5.9.25' WHERE `system_config`.`name` = 'sc_version';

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
