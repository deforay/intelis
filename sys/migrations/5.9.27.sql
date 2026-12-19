-- Migration file for version 5.9.27
-- Created on 2026-12-19 04:01:12


-- Result Status, approval and manual result entry filter samples by
-- result_status, and the queue of results waiting for review is a few hundred
-- samples among every sample received. VL and CD4 index result_status, so the
-- lists find that queue in the index. The other tests had no index on it, and
-- MySQL read the whole table to find the queue. Each test now has one.
--
-- The migration runner skips an index that already exists, by name or by
-- definition, so an install that added one by hand is left as it is.
ALTER TABLE `form_eid` ADD INDEX `result_status` (`result_status`);
ALTER TABLE `form_covid19` ADD INDEX `result_status` (`result_status`);
ALTER TABLE `form_hepatitis` ADD INDEX `result_status` (`result_status`);
ALTER TABLE `form_tb` ADD INDEX `result_status` (`result_status`);
ALTER TABLE `form_generic` ADD INDEX `result_status` (`result_status`);

UPDATE `system_config` SET `value` = '5.9.27' WHERE `system_config`.`name` = 'sc_version';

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
