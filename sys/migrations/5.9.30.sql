-- Migration file for version 5.9.30
-- Created on 2026-12-22 18:39:59


-- The EID request form saves the mother's ARV protocol as text, and the infant's
-- weight in kg with decimals. Both columns held whole numbers only: any protocol was
-- saved as 0, and 3.5 kg as 4. One statement, so MySQL rebuilds the table once.
-- An old 0 stays: the app reads it as no protocol.
ALTER TABLE `form_eid`
  MODIFY `mother_arv_protocol` TEXT NULL DEFAULT NULL,
  MODIFY `child_weight` DOUBLE NULL DEFAULT NULL;

UPDATE `system_config` SET `value` = '5.9.30' WHERE `system_config`.`name` = 'sc_version';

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
