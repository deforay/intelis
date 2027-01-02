-- Migration file for version 5.9.49
-- Created on 2027-01-02 18:00:00

-- InteLIS does not read these settings, and no page shows them.
DELETE FROM `global_config` WHERE `name` IN (
    'auto_approval',
    'enable_duplicate_detection',
    'enable_qr_mechanism',
    'instance_type',
    'lock_approved_covid19_samples',
    'lock_approved_eid_samples',
    'lock_approved_tb_samples',
    'lock_approved_vl_samples',
    'low_vl_text_results',
    'manager_email',
    'show_date',
    'testing_status',
    'vl_display_page_no_in_footer',
    'vl_display_signature_table'
);

UPDATE `system_config` SET `value` = '5.9.49' WHERE `system_config`.`name` = 'sc_version';
