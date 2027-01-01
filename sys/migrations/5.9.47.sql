-- Migration file for version 5.9.47
-- Created on 2027-01-02 02:00:00

-- Controls that instruments send through the Interface Tool, for all tests. The older
-- *_imported_controls tables hold controls from imported files. They do not say which
-- instrument a control belongs to, and cannot tell that a control was saved already.
CREATE TABLE IF NOT EXISTS `instrument_control_results` (
  `control_result_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `control_uid` char(36) NOT NULL COMMENT 'The ID that the Interface Tool gave the result',
  `lab_id` int NOT NULL COMMENT 'Derived from the credential or system config, never the payload',
  `received_via` varchar(16) NOT NULL DEFAULT 'api' COMMENT 'api, importer or relay',
  `instrument_id` varchar(128) DEFAULT NULL,
  `test_type` varchar(255) DEFAULT NULL,
  `control_name` varchar(128) DEFAULT NULL COMMENT 'The sample ID of the control, as the instrument sent it',
  `control_type` varchar(20) NOT NULL DEFAULT 'other' COMMENT 'negative, low_positive, high_positive, positive or other',
  `result` varchar(255) DEFAULT NULL,
  `result_value` double DEFAULT NULL COMMENT 'The number in the result, not for log values',
  `test_unit` varchar(64) DEFAULT NULL,
  `result_notes` varchar(1000) DEFAULT NULL,
  `lot_number` varchar(128) DEFAULT NULL,
  `lot_expiration_date` date DEFAULT NULL,
  `tested_by` varchar(255) DEFAULT NULL,
  `tested_at` datetime DEFAULT NULL,
  `received_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`control_result_id`),
  UNIQUE KEY `uniq_instrument_control_lab_uid` (`lab_id`,`control_uid`),
  KEY `idx_instrument_control_type_time` (`control_type`,`tested_at`),
  KEY `idx_instrument_control_received` (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- What the last lab metadata sync sent of them, as for the instrument activity.
ALTER TABLE `s_vlsm_instance` ADD COLUMN `last_instrument_control_sync` DATETIME NULL DEFAULT NULL;
ALTER TABLE `s_vlsm_instance` ADD COLUMN `last_instrument_control_id` BIGINT UNSIGNED NULL DEFAULT NULL;

UPDATE `system_config` SET `value` = '5.9.47' WHERE `system_config`.`name` = 'sc_version';
