-- Migration file for version 5.9.2
-- Created on 2026-11-29 14:26:55

-- Result emails record who queued them. Email Results checks the samples
-- against that user's facilities and lab before it queues an email, and
-- bin/send-email.php sends only an email that records its sender. A pending
-- email queued before this version has none: the sender holds it (status
-- 'held') until site staff check its recipients and release it with
-- --release-held. Nothing is deleted.
--
-- samples was VARCHAR(256), about 40 sample ids. An email for more samples
-- could not be queued.
--
-- One action per statement: migrate.php treats a duplicate column error as
-- already applied.

ALTER TABLE `temp_mail` ADD COLUMN `queued_by` VARCHAR(64) NULL DEFAULT NULL;
ALTER TABLE `temp_mail` MODIFY `samples` TEXT NULL DEFAULT NULL;

UPDATE `system_config` SET `value` = '5.9.2' WHERE `system_config`.`name` = 'sc_version';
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
