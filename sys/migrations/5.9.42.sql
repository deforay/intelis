-- Migration file for version 5.9.42
-- Created on 2026-12-26 20:07:32


-- One row per tablet with InteLIS Mobile, for the Tablets page. `app_phones` has one row per installation.
CREATE TABLE IF NOT EXISTS `app_devices` (
  `device_id` VARCHAR(100) NOT NULL,
  `app_version` VARCHAR(20) DEFAULT NULL,
  `os_version` VARCHAR(20) DEFAULT NULL,
  `model` VARCHAR(100) DEFAULT NULL,
  `last_user_id` VARCHAR(50) DEFAULT NULL,
  `first_seen_datetime` DATETIME NOT NULL,
  `last_seen_datetime` DATETIME NOT NULL,
  PRIMARY KEY (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `privileges`
(`privilege_id`, `resource_id`, `privilege_name`, `shared_privileges`, `display_name`, `display_order`, `show_mode`)
VALUES
(NULL, 'monitoring', '/admin/monitoring/tablets.php', NULL, 'Tablets', NULL, 'always');

-- A role that sees the API history or the lab sync status also sees the tablets.
INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT m.`role_id`, tablets.`privilege_id`
  FROM `roles_privileges_map` m
  JOIN `privileges` p ON p.`privilege_id` = m.`privilege_id`
   AND p.`privilege_name` IN ('/admin/monitoring/api-sync-history.php', '/admin/monitoring/sync-status.php')
  JOIN `privileges` tablets ON tablets.`privilege_name` = '/admin/monitoring/tablets.php'
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `privilege_id` FROM `roles_privileges_map`) x
                    WHERE x.`role_id` = m.`role_id` AND x.`privilege_id` = tablets.`privilege_id`);

INSERT INTO `s_app_menu`
(`id`, `module`, `sub_module`, `is_header`, `display_text`, `link`, `inner_pages`, `show_mode`,
`icon`, `has_children`, `additional_class_names`, `parent_id`, `display_order`, `status`, `updated_datetime`)
SELECT NULL, 'admin', NULL, 'no', 'Tablets', '/admin/monitoring/tablets.php', NULL,
'always', 'fa-solid fa-tablet-screen-button', 'no', 'allMenu tablets-menu', 7, 6, 'active', NOW()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `s_app_menu` WHERE `link` = '/admin/monitoring/tablets.php');

-- auto: the menu shows the Tablets page once a tablet has connected. Each server has its own choice.
INSERT IGNORE INTO `global_config`
(`display_name`, `name`, `value`, `instance_id`, `category`, `remote_sync_needed`, `updated_datetime`, `updated_by`, `status`)
VALUES
('Show Tablets Page', 'show_tablets_page', 'auto', NULL, 'general', 'no', NOW(), NULL, 'active');

UPDATE `system_config` SET `value` = '5.9.42' WHERE `system_config`.`name` = 'sc_version';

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
