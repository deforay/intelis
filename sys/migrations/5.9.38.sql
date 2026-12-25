-- Migration file for version 5.9.38
-- Created on 2026-12-25 06:50:57


-- The "Add" form of form 1 filled in one of these two fields from the other, showed it, and
-- then did not send it. Fill in what the user saw. Only samples typed in that form since the
-- fault came in, and only a blank field: older samples hold answers that do not agree, so
-- their blanks are not known. A lab marks each sample it gets from the STS 'vlsts', also one
-- from the API, so the code that only the API sets must be blank too. The dates of change stay: every instance fills in its own rows.
UPDATE `form_vl` SET `location_of_sample_collection` = 'community'
  WHERE `community_sample` = 'yes' AND COALESCE(`location_of_sample_collection`, '') = ''
  AND `request_created_datetime` >= '2026-04-03' AND COALESCE(`app_sample_code`, '') = ''
  AND `source_of_request` IN ('vlsm', 'vlsts') AND `vlsm_country_id` = 1;
UPDATE `form_vl` SET `community_sample` = 'yes'
  WHERE `location_of_sample_collection` = 'community' AND COALESCE(`community_sample`, '') = ''
  AND `request_created_datetime` >= '2026-04-03' AND COALESCE(`app_sample_code`, '') = ''
  AND `source_of_request` IN ('vlsm', 'vlsts') AND `vlsm_country_id` = 1;

UPDATE `system_config` SET `value` = '5.9.38' WHERE `system_config`.`name` = 'sc_version';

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
