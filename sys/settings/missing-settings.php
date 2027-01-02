<?php

/**
 * What bin/setup/fix-settings.php does about a global_config row that a server lacks.
 *
 * Every setting of sql/init.sql is on one of these lists. MissingSettingsListTest fails
 * for a new one that is not, so add it here in the same change.
 *
 * A server must work the same after the repair. To choose the list, look at what the code
 * does when the row is missing, and not only at the value in sql/init.sql.
 *
 * bin/preflight.php reads this file too, without the application. Keep it plain data.
 */

return [
    // A missing row works like the value in sql/init.sql, or no code reads the setting.
    'same_as_new_installation' => [
        'api_skip_unchanged_updates',
        'backup_encryption_enabled',
        'backup_key_recovery_enabled',
        'bar_code_printing',
        'barcode_format',
        'batch_pdf_layout',
        'cd4_copy_request_save_and_next',
        'cd4_min_patient_id_length',
        'cd4_sample_code',
        'cd4_sample_code_prefix',
        'cd4_show_participant_name_in_manifest',
        'covid19_auto_approve_api_results',
        'covid19_copy_request_save_and_next',
        'covid19_generate_patient_code',
        'covid19_min_patient_id_length',
        'covid19_report_qr_code',
        'covid19_report_type',
        'covid19_sample_code',
        'covid19_sample_code_prefix',
        'covid19_tests_table_in_results_pdf',
        'data_sync_interval',
        'default_csv_delimiter',
        'default_csv_enclosure',
        'default_phone_prefix',
        'default_time_zone',
        'display_encrypt_pii_option',
        'eid_auto_approve_api_results',
        'eid_copy_request_save_and_next',
        'eid_min_patient_id_length',
        'eid_sample_code',
        'eid_sample_code_prefix',
        'generic_copy_request_save_and_next',
        'generic_min_patient_id_length',
        'generic_sample_code',
        'generic_show_participant_name_in_manifest',
        'generic_tests_table_in_results_pdf',
        'gui_date_format',
        'h_vl_msg',
        'hepatitis_copy_request_save_and_next',
        'hepatitis_min_patient_id_length',
        'hepatitis_sample_code',
        'hepatitis_sample_code_prefix',
        'interface_api_enabled',
        'l_vl_msg',
        'logo',
        'max_length',
        'max_phone_length',
        'min_app_version',
        'min_length',
        'min_phone_length',
        'patient_name_pdf',
        'r_mandatory_fields',
        'report_format',
        'sample_code',
        'sample_code_prefix',
        'sample_expiry_after_days',
        'sample_lock_after_days',
        // Only the CD4 report of Rwanda prints no face without the row. All others print it.
        'show_smiley',
        'show_tablets_page',
        'support_email',
        'tb_auto_approve_api_results',
        'tb_copy_request_save_and_next',
        'tb_interface_release_negative_pools',
        'tb_min_patient_id_length',
        'tb_sample_code',
        'tb_sample_code_prefix',
        'track_page_usage',
        'training_mode',
        // Without the row the same person may review and approve, but gets no question first.
        'user_review_approve',
        'viral_load_threshold_limit',
        'vl_auto_approve_api_results',
        'vl_copy_request_save_and_next',
        'vl_excel_export_format',
        'vl_interpret_and_convert_results',
        'vl_lab_id',
        'vl_min_patient_id_length',
        'vl_monthly_target',
        'vl_show_participant_name_in_manifest',
        'vldashboard_url',
    ],

    // A missing row works differently from sql/init.sql. These values keep what the server does now.
    'other_value' => [
        'allow_remote_upgrade' => 'no',
        // The exception: migration 5.9.46 already switched this on for every server.
        'api_facility_scope_enforce' => 'yes',
        'api_token_renewal_days' => '0',
        'app_locale' => 'en_US',
        'app_menu_name' => '',
        'auto_approve_interface_results' => 'no',
        'covid19_patient_code_prefix' => '',
        'covid19_positive_confirmatory_tests_required_by_central_lab' => 'no',
        'covid19_show_participant_name_in_manifest' => 'no',
        'edit_profile' => 'no',
        'eid_report_qr_code' => 'no',
        'eid_show_participant_name_in_manifest' => 'no',
        'header' => '',
        'hepatitis_report_qr_code' => 'no',
        'hepatitis_show_participant_name_in_manifest' => 'no',
        'import_non_matching_sample' => 'yes',
        'remote_commands_enabled' => 'no',
        'sample_type' => 'disabled',
        'tb_show_participant_name_in_manifest' => 'no',
        'training_mode_text' => '',
        'vl_display_log_result' => 'no',
        'vl_report_qr_code' => 'no',
    ],

    // Only a person knows the value. intelis check shows the text.
    'needs_a_person' => [
        'vl_form' => 'vl_form is the country form. Ask the InteLIS support team to add it',
    ],

    // Never added, and no warning. An STS sends these keys to its labs whatever their date, so an
    // empty row could replace the key of a lab. InteLIS works without the rows, and PatientKeyService
    // makes its own.
    'never_added' => [
        'key',
        'smart_connect_enrollment_key',
    ],

    // These are also on a list above, but have no field on the General Configuration page.
    // When only these were missing, the repair does not point to that page.
    'not_on_the_page' => [
        'allow_remote_upgrade',
        'api_facility_scope_enforce',
        'api_skip_unchanged_updates',
        'api_token_renewal_days',
        'auto_approve_interface_results',
        'backup_encryption_enabled',
        'backup_key_recovery_enabled',
        'covid19_generate_patient_code',
        'covid19_patient_code_prefix',
        'covid19_report_type',
        'covid19_tests_table_in_results_pdf',
        'data_sync_interval',
        'generic_tests_table_in_results_pdf',
        'interface_api_enabled',
        'max_length',
        'min_length',
        'r_mandatory_fields',
        'remote_commands_enabled',
        'sample_type',
        'vl_lab_id',
    ],
];
