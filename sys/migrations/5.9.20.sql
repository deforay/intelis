-- Migration file for version 5.9.20
-- Created on 2026-12-17 10:18:07


-- COVID-19 instrument control counts are saved as covid19, as the Add and
-- Edit Instrument pages save them since #915. Rows saved as covid-19 move to
-- covid19. A save writes one spelling, so an instrument has both only through
-- sync: its row saved last stays, and its covid19 row when both were saved at
-- the same time.
DELETE `new` FROM `instrument_controls` AS `new` INNER JOIN `instrument_controls` AS `old` ON `old`.`instrument_id` = `new`.`instrument_id` AND `old`.`test_type` = 'covid-19' WHERE `new`.`test_type` = 'covid19' AND COALESCE(`old`.`updated_datetime`, '1000-01-01') > COALESCE(`new`.`updated_datetime`, '1000-01-01');
DELETE `old` FROM `instrument_controls` AS `old` INNER JOIN `instrument_controls` AS `new` ON `new`.`instrument_id` = `old`.`instrument_id` AND `new`.`test_type` = 'covid19' WHERE `old`.`test_type` = 'covid-19';
-- STS replaces an instrument's controls with the rows it is sent, and the sync
-- sends rows changed since the last one. One statement renames the COVID-19 row
-- and marks every row of its instrument as changed, all at the same time, so
-- STS gets all of the instrument's controls, not only the COVID-19 row.
UPDATE `instrument_controls` SET `test_type` = IF(`test_type` = 'covid-19', 'covid19', `test_type`), `updated_datetime` = CURRENT_TIMESTAMP WHERE `instrument_id` IN (SELECT `instrument_id` FROM (SELECT DISTINCT `instrument_id` FROM `instrument_controls` WHERE `test_type` = 'covid-19') AS `renamed`);

UPDATE `system_config` SET `value` = '5.9.20' WHERE `system_config`.`name` = 'sc_version';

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
