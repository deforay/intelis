-- Migration file for version 5.9.4
-- Created on 2026-11-30 10:55:06

-- A failed run replaced by a run tested at another time is a re-test, whichever path
-- brought the new result in. Until 5.9.4 only the Retest button filed it as one, so an
-- invalid result followed by the repeat run's result (from the analyzer, a result file,
-- the API or the result form) was left out of every re-test figure. This relabels those
-- kept runs by the same rule the code now applies (TestAttemptService::isRetestOfFailedRun):
-- the run that replaced the failure is the next kept attempt, or the sample itself when
-- there is none, and the two tested times differ to the minute. Runs with no tested time
-- on either side cannot be told apart from a correction and keep their label.

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_vl` AS live ON live.`vl_sample_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_vl'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_eid` AS live ON live.`eid_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_eid'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_covid19` AS live ON live.`covid19_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_covid19'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_hepatitis` AS live ON live.`hepatitis_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_hepatitis'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_tb` AS live ON live.`tb_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_tb'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_cd4` AS live ON live.`cd4_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_cd4'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');

UPDATE `test_result_attempts` AS a
  LEFT JOIN `test_result_attempts` AS nxt
         ON nxt.`form_table` = a.`form_table`
        AND nxt.`record_id` = a.`record_id`
        AND nxt.`attempt_number` = a.`attempt_number` + 1
  LEFT JOIN `form_generic` AS live ON live.`sample_id` = a.`record_id`
   SET a.`superseded_by` = 'retest'
 WHERE a.`form_table` = 'form_generic'
   AND a.`result_failed` = 1
   AND a.`superseded_by` IN ('interface', 'import', 'api', 'result-edit')
   AND a.`sample_tested_datetime` > '1000-01-01'
   AND IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`) > '1000-01-01'
   AND DATE_FORMAT(IF(nxt.`record_id` IS NULL, live.`sample_tested_datetime`, nxt.`sample_tested_datetime`), '%Y-%m-%d %H:%i')
       <> DATE_FORMAT(a.`sample_tested_datetime`, '%Y-%m-%d %H:%i');


-- Repeated Tests: one row per sample whose test failed and was run again, under
-- REPORTS. The roles that can open Lab Performance Indicators, where the re-test
-- counts are, get the list behind them too.
INSERT IGNORE INTO `privileges`
  (`privilege_id`, `resource_id`, `privilege_name`, `shared_privileges`, `display_name`, `display_order`, `show_mode`)
VALUES
  (NULL, 'reports', '/reports/repeated-tests.php', NULL, 'Repeated Tests', NULL, 'always');

INSERT INTO `roles_privileges_map` (`role_id`, `privilege_id`)
SELECT DISTINCT rp.`role_id`, np.`privilege_id`
  FROM `roles_privileges_map` rp
  JOIN `privileges` sp ON sp.`privilege_id` = rp.`privilege_id`
                      AND sp.`privilege_name` = '/reports/lab-performance-indicators.php'
  JOIN `privileges` np ON np.`privilege_name` = '/reports/repeated-tests.php'
 WHERE NOT EXISTS (
     SELECT 1 FROM `roles_privileges_map` x
      WHERE x.`role_id` = rp.`role_id` AND x.`privilege_id` = np.`privilege_id`
 );

INSERT INTO `s_app_menu`
  (`module`, `sub_module`, `is_header`, `display_text`, `link`, `inner_pages`, `show_mode`,
   `icon`, `has_children`, `additional_class_names`, `parent_id`, `display_order`, `status`,
   `updated_datetime`)
SELECT 'reports', NULL, 'no', 'Repeated Tests', '/reports/repeated-tests.php', NULL, 'always',
       'fa-solid fa-caret-right', 'no', 'allMenu repeatedTestsReport', parent.`id`,
       (SELECT IFNULL(MAX(c.`display_order`), 0) + 1 FROM `s_app_menu` c WHERE c.`parent_id` = parent.`id`),
       'active', CURRENT_TIMESTAMP
  FROM `s_app_menu` parent
 WHERE parent.`id` = (SELECT p.`id` FROM `s_app_menu` p WHERE p.`link` = '#reports' ORDER BY p.`id` LIMIT 1)
   AND NOT EXISTS (SELECT 1 FROM `s_app_menu` x WHERE x.`link` = '/reports/repeated-tests.php');


UPDATE `system_config` SET `value` = '5.9.4' WHERE `system_config`.`name` = 'sc_version';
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
