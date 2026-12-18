-- Migration file for version 5.9.22
-- Created on 2026-12-17 16:07:26


-- Setup keys: a one-time key an STS admin gives a lab to connect a new or
-- reinstalled LIS. Only a hash of each key is kept, and this table never
-- leaves the STS.
CREATE TABLE IF NOT EXISTS `sts_setup_keys` (
  `setup_key_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `key_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `facility_id` int NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `revoked_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `created_by` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`setup_key_id`),
  UNIQUE KEY `uniq_sts_setup_key_hash` (`key_hash`),
  KEY `idx_sts_setup_key_facility` (`facility_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- On a LIS: when the STS last refused this lab's token, so the lab is told to
-- ask its STS admin for a setup key. Cleared once a token is saved again.
ALTER TABLE `s_vlsm_instance` ADD COLUMN `sts_token_refused_at` DATETIME NULL DEFAULT NULL;

UPDATE `system_config` SET `value` = '5.9.22' WHERE `system_config`.`name` = 'sc_version';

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
