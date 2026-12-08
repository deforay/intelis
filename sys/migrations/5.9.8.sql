-- Migration file for version 5.9.8
-- Created on 2026-12-08 13:48:05

-- The privilege each privilege needs first, by privilege_name (Edit needs the
-- list page). bin/setup/update-privileges.php fills it on every update; a role
-- saved with a privilege gets its parents too.
ALTER TABLE `privileges` ADD COLUMN `parent_privilege` VARCHAR(255) NULL DEFAULT NULL AFTER `shared_privileges`;


-- 5.2.9 renamed the CD4 manifest list privilege to view-manifests.php, but where
-- both rows existed the unique key stopped the rename, leaving two "View CD4
-- Manifests". Move the old row's grants to the right one, then remove it.
INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT m.`role_id`, good.`privilege_id`
  FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id`
       AND bad.`privilege_name` = '/specimen-referral-manifest/view-manifest.php?t=cd4'
  JOIN `privileges` good ON good.`privilege_name` = '/specimen-referral-manifest/view-manifests.php?t=cd4'
 WHERE NOT EXISTS (SELECT 1 FROM `roles_privileges_map` x
                    WHERE x.`role_id` = m.`role_id` AND x.`privilege_id` = good.`privilege_id`);
DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id`
       AND bad.`privilege_name` = '/specimen-referral-manifest/view-manifest.php?t=cd4'
  JOIN `privileges` good ON good.`privilege_name` = '/specimen-referral-manifest/view-manifests.php?t=cd4';
DELETE bad FROM `privileges` bad
  JOIN `privileges` good ON good.`privilege_name` = '/specimen-referral-manifest/view-manifests.php?t=cd4'
 WHERE bad.`privilege_name` = '/specimen-referral-manifest/view-manifest.php?t=cd4';
UPDATE `privileges` SET `privilege_name` = '/specimen-referral-manifest/view-manifests.php?t=cd4'
 WHERE `privilege_name` = '/specimen-referral-manifest/view-manifest.php?t=cd4';

UPDATE `system_config` SET `value` = '5.9.8' WHERE `system_config`.`name` = 'sc_version';

