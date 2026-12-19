-- Migration file for version 5.9.26
-- Created on 2026-12-19 02:19:21


-- sample_batch_id holds batch_details.batch_id, an INT. VL, CD4 and Custom Tests
-- kept it as VARCHAR(11), so MySQL compared it with the batch id as a number and
-- could not look a batch up in the sample_batch_id index: every "samples in this
-- batch" query read the whole index. The other tests already use INT.
--
-- A batch id is a whole number from 1 to 2147483647, the largest INT. 0, an empty
-- string or any other value that is not one means "no batch". Each becomes NULL
-- first, so the change of type keeps every real batch id and never stores 0.
UPDATE `form_vl` SET `sample_batch_id` = NULL
  WHERE `sample_batch_id` NOT REGEXP '^0*[1-9][0-9]{0,9}$' OR CAST(`sample_batch_id` AS UNSIGNED) > 2147483647;
UPDATE `form_cd4` SET `sample_batch_id` = NULL
  WHERE `sample_batch_id` NOT REGEXP '^0*[1-9][0-9]{0,9}$' OR CAST(`sample_batch_id` AS UNSIGNED) > 2147483647;
UPDATE `form_generic` SET `sample_batch_id` = NULL
  WHERE `sample_batch_id` NOT REGEXP '^0*[1-9][0-9]{0,9}$' OR CAST(`sample_batch_id` AS UNSIGNED) > 2147483647;
ALTER TABLE `form_vl` MODIFY `sample_batch_id` INT NULL DEFAULT NULL;
ALTER TABLE `form_cd4` MODIFY `sample_batch_id` INT NULL DEFAULT NULL;
ALTER TABLE `form_generic` MODIFY `sample_batch_id` INT NULL DEFAULT NULL;

-- Without strict mode, MySQL stored an empty string sent to the INT columns as 0.
UPDATE `form_eid` SET `sample_batch_id` = NULL WHERE `sample_batch_id` <= 0;
UPDATE `form_covid19` SET `sample_batch_id` = NULL WHERE `sample_batch_id` <= 0;
UPDATE `form_tb` SET `sample_batch_id` = NULL WHERE `sample_batch_id` <= 0;
UPDATE `form_hepatitis` SET `sample_batch_id` = NULL WHERE `sample_batch_id` <= 0;

-- Only VL and CD4 had an index on sample_batch_id, so finding the samples of a
-- batch read the whole table for every other test. The runner skips each of these
-- where an index on the column is already present, under any name.
ALTER TABLE `form_eid` ADD INDEX `sample_batch_id` (`sample_batch_id`);
ALTER TABLE `form_covid19` ADD INDEX `sample_batch_id` (`sample_batch_id`);
ALTER TABLE `form_tb` ADD INDEX `sample_batch_id` (`sample_batch_id`);
ALTER TABLE `form_hepatitis` ADD INDEX `sample_batch_id` (`sample_batch_id`);
ALTER TABLE `form_generic` ADD INDEX `sample_batch_id` (`sample_batch_id`);

UPDATE `system_config` SET `value` = '5.9.26' WHERE `system_config`.`name` = 'sc_version';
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
