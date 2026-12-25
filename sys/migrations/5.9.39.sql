-- Migration file for version 5.9.39
-- Created on 2026-12-25 18:24:58


-- The number of each installation of the mobile app. The app puts it into its sample codes.
CREATE TABLE IF NOT EXISTS `app_phones` (
  `phone_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `installation_id` VARCHAR(64) NOT NULL,
  `device_id` VARCHAR(100) DEFAULT NULL,
  `created_datetime` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`phone_id`),
  UNIQUE KEY `installation_id` (`installation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

UPDATE `system_config` SET `value` = '5.9.39' WHERE `system_config`.`name` = 'sc_version';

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
