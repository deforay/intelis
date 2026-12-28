-- Migration file for version 5.9.43
-- Created on 2026-12-27 17:55:30


-- The app on a blocked tablet signs out and removes the patients.
ALTER TABLE `app_devices` ADD `blocked_datetime` DATETIME DEFAULT NULL AFTER `last_seen_datetime`;

INSERT IGNORE INTO `privileges`
(`privilege_id`, `resource_id`, `privilege_name`, `shared_privileges`, `display_name`, `display_order`, `show_mode`)
VALUES
(NULL, 'monitoring', '/admin/monitoring/block-tablet.php', NULL, 'Block Tablets', NULL, 'always');

-- A role that can make a user inactive can also block a tablet, if it sees the Tablets page.
INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT m.`role_id`, block.`privilege_id`
  FROM `roles_privileges_map` m
  JOIN `privileges` p ON p.`privilege_id` = m.`privilege_id` AND p.`privilege_name` = '/users/edit-user.php'
  JOIN `roles_privileges_map` seen ON seen.`role_id` = m.`role_id`
  JOIN `privileges` page ON page.`privilege_id` = seen.`privilege_id`
   AND page.`privilege_name` = '/admin/monitoring/tablets.php'
  JOIN `privileges` block ON block.`privilege_name` = '/admin/monitoring/block-tablet.php'
 WHERE NOT EXISTS (SELECT 1 FROM (SELECT `role_id`, `privilege_id` FROM `roles_privileges_map`) x
                    WHERE x.`role_id` = m.`role_id` AND x.`privilege_id` = block.`privilege_id`);

UPDATE `system_config` SET `value` = '5.9.43' WHERE `system_config`.`name` = 'sc_version';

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
