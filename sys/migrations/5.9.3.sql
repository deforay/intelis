-- Migration file for version 5.9.3
-- Created on 2026-11-29 21:19:24


-- Move Samples is removed: it never moved a sample (app/move-samples/ is deleted).
-- Its move_samples tables stay: Move Manifest's repair reads move_samples_map.
DELETE rpm FROM `roles_privileges_map` AS rpm
  JOIN `privileges` AS p ON p.`privilege_id` = rpm.`privilege_id`
 WHERE p.`resource_id` = 'move-samples';
DELETE FROM `privileges` WHERE `resource_id` = 'move-samples';
DELETE FROM `resources` WHERE `resource_id` = 'move-samples';

UPDATE `system_config` SET `value` = '5.9.3' WHERE `system_config`.`name` = 'sc_version';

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
