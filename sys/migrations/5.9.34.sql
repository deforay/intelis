-- Migration file for version 5.9.34
-- Created on 2026-12-23 15:30:41

-- 5.9.31 marks the accounts of other systems, such as an EMR, as integration accounts.
-- On a server whose tables had different collations it failed after it set every account
-- to 'no'. This marks them again.
--
-- It must not undo an admin's choice, so it runs only where no account is marked. It uses
-- only the API calls made before 5.9.31 shipped, and skips every account saved since.
UPDATE `user_details` AS u
  JOIN (SELECT COUNT(*) AS marked FROM `user_details` WHERE `api_integration_account` = 'yes') AS n
   SET u.`api_integration_account` = 'yes'
 WHERE n.marked = 0
   AND u.`status` = 'active'
   AND u.`testing_lab_id` IS NULL
   AND u.`updated_datetime` < '2026-12-23 00:00:00'
   AND CONVERT(u.`user_id` USING utf8mb4) COLLATE utf8mb4_unicode_ci NOT IN (
        SELECT m.`user_id` FROM `user_facility_map` AS m WHERE m.`user_id` IS NOT NULL
   )
   AND CONVERT(u.`user_id` USING utf8mb4) COLLATE utf8mb4_unicode_ci IN (
        SELECT t.`requested_by` FROM `track_api_requests` AS t
         WHERE t.`requested_on` >= '2026-10-24 00:00:00' AND t.`requested_on` < '2026-12-24 00:00:00'
   );

UPDATE `system_config` SET `value` = '5.9.34' WHERE `system_config`.`name` = 'sc_version';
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
