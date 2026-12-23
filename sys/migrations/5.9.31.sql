-- Migration file for version 5.9.31
-- Created on 2026-12-23 10:08:21


-- An integration account, such as an EMR's, serves every site: the API never scopes
-- it. Until now nothing told it apart from a person's account with an API token and no
-- facilities, so every account that uses the API today with no facility map is marked,
-- and no client loses access. A user with a testing lab is not marked: the API scopes
-- them to that lab. API calls are kept for a year; one in the last 60 days counts as in
-- use.
--
-- The column is added empty and then filled, so that running this file again keeps what
-- an admin has set since.
ALTER TABLE `user_details` ADD `api_integration_account` VARCHAR(3) NULL DEFAULT NULL AFTER `app_access`;

UPDATE `user_details` AS u
   SET u.`api_integration_account` = 'yes'
 WHERE u.`api_integration_account` IS NULL
   AND u.`status` = 'active'
   AND u.`testing_lab_id` IS NULL
   AND NOT EXISTS (SELECT 1 FROM `user_facility_map` AS m WHERE m.`user_id` = u.`user_id`)
   AND u.`user_id` IN (
        SELECT t.`requested_by` FROM `track_api_requests` AS t
         WHERE t.`requested_on` >= NOW() - INTERVAL 60 DAY
   );

UPDATE `user_details` SET `api_integration_account` = 'no' WHERE `api_integration_account` IS NULL;

ALTER TABLE `user_details` MODIFY `api_integration_account` VARCHAR(3) NOT NULL DEFAULT 'no';

UPDATE `system_config` SET `value` = '5.9.31' WHERE `system_config`.`name` = 'sc_version';

