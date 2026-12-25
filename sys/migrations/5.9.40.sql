-- Migration file for version 5.9.40
-- Created on 2026-12-25 19:34:32


-- The mobile app sent true or false for Sample Reordered, and the column kept "tru" or "fal".
UPDATE `form_vl` SET `sample_reordered` = 'yes' WHERE `sample_reordered` IN ('tru', '1');
UPDATE `form_vl` SET `sample_reordered` = 'no' WHERE `sample_reordered` IN ('fal', '0', '');
UPDATE `form_tb` SET `sample_reordered` = 'yes' WHERE `sample_reordered` IN ('tru', '1');
UPDATE `form_tb` SET `sample_reordered` = 'no' WHERE `sample_reordered` IN ('fal', '0', '');
UPDATE `form_generic` SET `sample_reordered` = 'yes' WHERE `sample_reordered` IN ('tru', '1');
UPDATE `form_generic` SET `sample_reordered` = 'no' WHERE `sample_reordered` IN ('fal', '0', '');

UPDATE `system_config` SET `value` = '5.9.40' WHERE `system_config`.`name` = 'sc_version';

