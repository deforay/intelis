-- Migration file for version 5.9.5
-- Created on 2026-11-30 14:49:46

-- One manifest, one row. Saving a manifest twice left two rows under one code, the
-- older one usually empty. Rows of one code, module, type and lab are one manifest,
-- and its newest row is kept. An older row goes only when no sample is on it and its
-- status is pending or the kept row's. Its print and change history first moves to
-- the kept row, leaving out entries the kept row already has, and the row goes only
-- once the kept row holds all of it. Each statement checks for itself, so a run cut
-- short loses nothing and a second run finishes the job.
-- Rows of the same code for another lab or module are another manifest and stay.

UPDATE `specimen_manifests` AS keep_row
  JOIN (SELECT e.keep_id, JSON_ARRAYAGG(e.entry) AS entries
          FROM (SELECT DISTINCT k.keep_id, j.entry
          FROM `specimen_manifests` AS m
          JOIN (SELECT `manifest_code`, `module`, `manifest_type`, `lab_id`, MAX(`manifest_id`) AS keep_id
                  FROM `specimen_manifests`
                 WHERE `manifest_code` IS NOT NULL AND `manifest_code` <> ''
                 GROUP BY `manifest_code`, `module`, `manifest_type`, `lab_id`
                HAVING COUNT(*) > 1) AS k
            ON m.`manifest_code` = k.`manifest_code`
           AND m.`module` <=> k.`module`
           AND m.`manifest_type` <=> k.`manifest_type`
           AND m.`lab_id` <=> k.`lab_id`
           AND m.`manifest_id` < k.keep_id
          JOIN `specimen_manifests` AS kk ON kk.`manifest_id` = k.keep_id
          JOIN JSON_TABLE(m.`manifest_print_history`, '$[*]' COLUMNS (entry JSON PATH '$')) AS j
         WHERE (COALESCE(m.`manifest_status`, 'pending') = 'pending' OR m.`manifest_status` <=> kk.`manifest_status`)
           AND (m.`manifest_print_history` IS NULL OR JSON_TYPE(m.`manifest_print_history`) = 'ARRAY')
           AND (kk.`manifest_print_history` IS NULL OR JSON_TYPE(kk.`manifest_print_history`) = 'ARRAY')
           AND (m.`manifest_change_history` IS NULL OR JSON_TYPE(m.`manifest_change_history`) = 'ARRAY')
           AND (kk.`manifest_change_history` IS NULL OR JSON_TYPE(kk.`manifest_change_history`) = 'ARRAY')
           AND NOT EXISTS (SELECT 1 FROM `form_vl` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_eid` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_covid19` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_hepatitis` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_tb` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_cd4` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_generic` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT JSON_CONTAINS(COALESCE(kk.`manifest_print_history`, JSON_ARRAY()), JSON_ARRAY(j.entry))
         ) AS e
         GROUP BY e.keep_id) AS o
    ON keep_row.`manifest_id` = o.keep_id
   SET keep_row.`manifest_print_history` = JSON_MERGE_PRESERVE(o.entries, COALESCE(keep_row.`manifest_print_history`, JSON_ARRAY()));

UPDATE `specimen_manifests` AS keep_row
  JOIN (SELECT e.keep_id, JSON_ARRAYAGG(e.entry) AS entries
          FROM (SELECT DISTINCT k.keep_id, j.entry
          FROM `specimen_manifests` AS m
          JOIN (SELECT `manifest_code`, `module`, `manifest_type`, `lab_id`, MAX(`manifest_id`) AS keep_id
                  FROM `specimen_manifests`
                 WHERE `manifest_code` IS NOT NULL AND `manifest_code` <> ''
                 GROUP BY `manifest_code`, `module`, `manifest_type`, `lab_id`
                HAVING COUNT(*) > 1) AS k
            ON m.`manifest_code` = k.`manifest_code`
           AND m.`module` <=> k.`module`
           AND m.`manifest_type` <=> k.`manifest_type`
           AND m.`lab_id` <=> k.`lab_id`
           AND m.`manifest_id` < k.keep_id
          JOIN `specimen_manifests` AS kk ON kk.`manifest_id` = k.keep_id
          JOIN JSON_TABLE(m.`manifest_change_history`, '$[*]' COLUMNS (entry JSON PATH '$')) AS j
         WHERE (COALESCE(m.`manifest_status`, 'pending') = 'pending' OR m.`manifest_status` <=> kk.`manifest_status`)
           AND (m.`manifest_print_history` IS NULL OR JSON_TYPE(m.`manifest_print_history`) = 'ARRAY')
           AND (kk.`manifest_print_history` IS NULL OR JSON_TYPE(kk.`manifest_print_history`) = 'ARRAY')
           AND (m.`manifest_change_history` IS NULL OR JSON_TYPE(m.`manifest_change_history`) = 'ARRAY')
           AND (kk.`manifest_change_history` IS NULL OR JSON_TYPE(kk.`manifest_change_history`) = 'ARRAY')
           AND NOT EXISTS (SELECT 1 FROM `form_vl` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_eid` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_covid19` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_hepatitis` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_tb` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_cd4` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_generic` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT JSON_CONTAINS(COALESCE(kk.`manifest_change_history`, JSON_ARRAY()), JSON_ARRAY(j.entry))
         ) AS e
         GROUP BY e.keep_id) AS o
    ON keep_row.`manifest_id` = o.keep_id
   SET keep_row.`manifest_change_history` = JSON_MERGE_PRESERVE(o.entries, COALESCE(keep_row.`manifest_change_history`, JSON_ARRAY()));

DELETE m
  FROM `specimen_manifests` AS m
  JOIN (SELECT `manifest_code`, `module`, `manifest_type`, `lab_id`, MAX(`manifest_id`) AS keep_id
                  FROM `specimen_manifests`
                 WHERE `manifest_code` IS NOT NULL AND `manifest_code` <> ''
                 GROUP BY `manifest_code`, `module`, `manifest_type`, `lab_id`
                HAVING COUNT(*) > 1) AS k
            ON m.`manifest_code` = k.`manifest_code`
           AND m.`module` <=> k.`module`
           AND m.`manifest_type` <=> k.`manifest_type`
           AND m.`lab_id` <=> k.`lab_id`
           AND m.`manifest_id` < k.keep_id
          JOIN `specimen_manifests` AS kk ON kk.`manifest_id` = k.keep_id
 WHERE (COALESCE(m.`manifest_status`, 'pending') = 'pending' OR m.`manifest_status` <=> kk.`manifest_status`)
           AND (m.`manifest_print_history` IS NULL OR JSON_TYPE(m.`manifest_print_history`) = 'ARRAY')
           AND (kk.`manifest_print_history` IS NULL OR JSON_TYPE(kk.`manifest_print_history`) = 'ARRAY')
           AND (m.`manifest_change_history` IS NULL OR JSON_TYPE(m.`manifest_change_history`) = 'ARRAY')
           AND (kk.`manifest_change_history` IS NULL OR JSON_TYPE(kk.`manifest_change_history`) = 'ARRAY')
           AND NOT EXISTS (SELECT 1 FROM `form_vl` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_eid` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_covid19` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_hepatitis` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_tb` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_cd4` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND NOT EXISTS (SELECT 1 FROM `form_generic` AS f WHERE f.`sample_package_id` = m.`manifest_id`)
           AND JSON_CONTAINS(COALESCE(kk.`manifest_print_history`, JSON_ARRAY()), COALESCE(m.`manifest_print_history`, JSON_ARRAY()))
           AND JSON_CONTAINS(COALESCE(kk.`manifest_change_history`, JSON_ARRAY()), COALESCE(m.`manifest_change_history`, JSON_ARRAY()));

UPDATE `system_config` SET `value` = '5.9.5' WHERE `system_config`.`name` = 'sc_version';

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
