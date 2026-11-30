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


UPDATE `system_config` SET `value` = '5.9.4' WHERE `system_config`.`name` = 'sc_version';
