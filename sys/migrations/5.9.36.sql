-- Migration file for version 5.9.36
-- Created on 2026-12-24 07:22:14


-- Correct the capitals of a test reason. The date of the change stays as it is: a lab asks
-- the STS for reasons changed after its own newest date, and must not miss one.
UPDATE `r_vl_test_reasons` SET `test_reason_name` = 'Control VL Testing', `updated_datetime` = `updated_datetime` WHERE `test_reason_name` = 'Control Vl Testing';

UPDATE `system_config` SET `value` = '5.9.36' WHERE `system_config`.`name` = 'sc_version';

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
