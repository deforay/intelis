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

-- 5.2.0 filed Lab Tests "Edit Locked Samples" and "Export Requests" under
-- generic-tests-requests, a resource that does not exist, so the role editor
-- never offered them. They belong with the other Lab Tests request privileges.
UPDATE IGNORE `privileges` SET `resource_id` = 'generic-requests' WHERE `resource_id` = 'generic-tests-requests';
-- Where generic-requests already has the same page, move the grants and remove the copy.
INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT m.`role_id`, good.`privilege_id`
  FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id` AND bad.`resource_id` = 'generic-tests-requests'
  JOIN `privileges` good ON good.`resource_id` = 'generic-requests' AND good.`privilege_name` = bad.`privilege_name`
 WHERE NOT EXISTS (SELECT 1 FROM `roles_privileges_map` x
                    WHERE x.`role_id` = m.`role_id` AND x.`privilege_id` = good.`privilege_id`);
DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` bad ON bad.`privilege_id` = m.`privilege_id` AND bad.`resource_id` = 'generic-tests-requests';
DELETE FROM `privileges` WHERE `resource_id` = 'generic-tests-requests';

-- 5.2.0 removed these three resources but left their privileges, which name
-- pages that no longer exist.
DELETE m FROM `roles_privileges_map` m
  JOIN `privileges` p ON p.`privilege_id` = m.`privilege_id`
  LEFT JOIN `resources` r ON r.`resource_id` = p.`resource_id`
 WHERE r.`resource_id` IS NULL
   AND p.`resource_id` IN ('common-sample-type', 'common-symptoms', 'common-testing-reason');
DELETE p FROM `privileges` p
  LEFT JOIN `resources` r ON r.`resource_id` = p.`resource_id`
 WHERE r.`resource_id` IS NULL
   AND p.`resource_id` IN ('common-sample-type', 'common-symptoms', 'common-testing-reason');

-- Some databases lost the Hepatitis requests resource, which hides its
-- privileges from the role editor.
INSERT IGNORE INTO `resources` (`resource_id`, `module`, `display_name`)
VALUES ('hepatitis-requests', 'hepatitis', 'Hepatitis Request Management');

-- The Dashboard privilege was named just index.php. Pages are also matched by
-- file name, so it opened every index.php page, not only the dashboard. Name it
-- by its full path. Every signed-in user may now open the dashboard
-- (UsersService::ALWAYS_ALLOWED_PAGES).
UPDATE `privileges` SET `privilege_name` = '/dashboard/index.php'
 WHERE `resource_id` = 'home' AND `privilege_name` = 'index.php';

UPDATE `system_config` SET `value` = '5.9.8' WHERE `system_config`.`name` = 'sc_version';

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
