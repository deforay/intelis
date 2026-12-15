<?php

declare(strict_types=1);

namespace App\Services;

use DomainException;
use InvalidArgumentException;

/**
 * Answers "is this value already in use?" for the add and edit forms, which
 * warn as soon as a code or a name is typed instead of after the save.
 *
 * The browser names a check, never a table or a column. Each check fixes the
 * table and column it reads, the key column that leaves out the record being
 * edited, and the page privileges that may run it. A user who may open none
 * of those pages is refused, so a check cannot look up values the user has
 * no page for.
 *
 * To add a check:
 *
 * 1. Add an entry to CHECKS, named "table-name.column-name" in kebab case.
 * 2. Call warnIfValueInUse('<name>', this, <id of the record being edited>)
 *    from the form field.
 * 3. Run tests/Unit/Services/ValueInUseChecksTest.php. It fails if the table,
 *    column or key does not exist, if a privilege in pages does not exist, or
 *    if the calling page cannot run the check.
 *
 * Every entry needs:
 *
 * table, column  what is read.
 * key     the primary key, which leaves out the record being edited.
 * pages   privileges, any one of which allows the check. {scope} stands for
 *         the scope value the request sends.
 *
 * An entry may also set one of these options:
 *
 * scope   a column the request narrows the check to, such as the test type
 *         of a corrective action. The request must send a value for it.
 * self    the record is the signed-in user's own. The key comes from the
 *         session, never from the request, and any signed-in user may run
 *         the check.
 * list    the value is a comma-separated list, and so is each saved value.
 *         It is in use when any of its items is in any saved list.
 * labAdminScope  the lab column of a lab-administered table (users,
 *         instruments, lab storage). On cloud-LIS only the operator's lab's rows count, as
 *         in their lists (CommonService::labAdminScopeWhere).
 * excludeWithin  the lab column that limits excludeId. The record is left out
 *         only when it belongs to the operator's lab, so leaving out another
 *         lab's record cannot tell whose value it is.
 *
 * Sample tables need no option. A check on a table whose name starts with
 * form_ counts only the samples the user's sample lists show, so one lab, or
 * one collection site, cannot learn what another holds. On an STS that is the
 * user's facilities. On cloud-LIS it is also the user's lab
 * (CommonService::labScopeWhere), as in the patient search modal.
 *
 * Login IDs and batch codes are checked across the instance on purpose. A
 * login ID signs in across it, and batches have no lab, so a narrower check
 * would miss the conflict the save then meets.
 */
final readonly class ValueInUseService
{
    /**
     * @var array<string, array{
     *     table: string, column: string, key: string, scope?: string, self?: bool, list?: bool,
     *     labAdminScope?: string, excludeWithin?: string, pages: list<string>
     * }>
     */
    public const CHECKS = [
        'batch-details.batch-code' => [
            'table' => 'batch_details',
            'column' => 'batch_code',
            'key' => 'batch_id',
            'pages' => [
                '/batch/add-batch.php?type=cd4',
                '/batch/add-batch.php?type=covid19',
                '/batch/add-batch.php?type=eid',
                '/batch/add-batch.php?type=generic-tests',
                '/batch/add-batch.php?type=hepatitis',
                '/batch/add-batch.php?type=tb',
                '/batch/add-batch.php?type=vl',
                '/batch/edit-batch.php?type=cd4',
                '/batch/edit-batch.php?type=covid19',
                '/batch/edit-batch.php?type=eid',
                '/batch/edit-batch.php?type=generic-tests',
                '/batch/edit-batch.php?type=hepatitis',
                '/batch/edit-batch.php?type=tb',
                '/batch/edit-batch.php?type=vl',
            ],
        ],
        'facility-details.facility-code' => [
            'table' => 'facility_details',
            'column' => 'facility_code',
            'key' => 'facility_id',
            'pages' => [
                '/covid-19/requests/covid-19-add-request.php',
                '/covid-19/requests/covid-19-edit-request.php',
            ],
        ],
        'facility-details.facility-mobile-numbers' => [
            'table' => 'facility_details',
            'column' => 'facility_mobile_numbers',
            'key' => 'facility_id',
            'pages' => [
                '/covid-19/requests/covid-19-add-request.php',
                '/covid-19/requests/covid-19-edit-request.php',
                '/facilities/add-facility.php',
                '/facilities/edit-facility.php',
            ],
        ],
        'facility-details.facility-name' => [
            'table' => 'facility_details',
            'column' => 'facility_name',
            'key' => 'facility_id',
            'pages' => [
                '/covid-19/requests/covid-19-add-request.php',
                '/covid-19/requests/covid-19-edit-request.php',
            ],
        ],
        'form-cd4.patient-art-no' => [
            'table' => 'form_cd4',
            'column' => 'patient_art_no',
            'key' => 'cd4_id',
            'pages' => [
                '/cd4/requests/cd4-add-request.php',
                '/cd4/requests/cd4-edit-request.php',
            ],
        ],
        'form-eid.lab-assigned-code' => [
            'table' => 'form_eid',
            'column' => 'lab_assigned_code',
            'key' => 'eid_id',
            'pages' => [
                '/eid/requests/eid-add-request.php',
                '/eid/requests/eid-edit-request.php',
                '/eid/results/eid-update-result.php',
            ],
        ],
        'form-generic.patient-id' => [
            'table' => 'form_generic',
            'column' => 'patient_id',
            'key' => 'sample_id',
            'pages' => [
                '/generic-tests/requests/add-request.php',
                '/generic-tests/requests/edit-request.php',
                '/generic-tests/results/update-generic-test-result.php',
            ],
        ],
        'form-tb.lab-assigned-code' => [
            'table' => 'form_tb',
            'column' => 'lab_assigned_code',
            'key' => 'tb_id',
            'pages' => [
                '/tb/requests/tb-add-request.php',
                '/tb/requests/tb-edit-request.php',
            ],
        ],
        'form-vl.lab-assigned-code' => [
            'table' => 'form_vl',
            'column' => 'lab_assigned_code',
            'key' => 'vl_sample_id',
            'pages' => [
                '/vl/requests/add-vl-request.php',
                '/vl/requests/edit-vl-request.php',
                '/vl/results/update-vl-test-result.php',
            ],
        ],
        'form-vl.patient-art-no' => [
            'table' => 'form_vl',
            'column' => 'patient_art_no',
            'key' => 'vl_sample_id',
            'pages' => [
                '/vl/requests/add-vl-request.php',
                '/vl/requests/edit-vl-request.php',
            ],
        ],
        'form-vl.remote-sample-code' => [
            'table' => 'form_vl',
            'column' => 'remote_sample_code',
            'key' => 'vl_sample_id',
            'pages' => [
                '/vl/results/update-vl-test-result.php',
            ],
        ],
        'form-vl.sample-code' => [
            'table' => 'form_vl',
            'column' => 'sample_code',
            'key' => 'vl_sample_id',
            'pages' => [
                '/vl/results/update-vl-test-result.php',
            ],
        ],
        'geographical-divisions.geo-code' => [
            'table' => 'geographical_divisions',
            'column' => 'geo_code',
            'key' => 'geo_id',
            'pages' => [
                '/common/reference/add-geographical-divisions.php',
                '/common/reference/edit-geographical-divisions.php',
            ],
        ],
        'geographical-divisions.geo-name' => [
            'table' => 'geographical_divisions',
            'column' => 'geo_name',
            'key' => 'geo_id',
            'pages' => [
                '/common/reference/add-geographical-divisions.php',
                '/common/reference/edit-geographical-divisions.php',
            ],
        ],
        'instruments.machine-name' => [
            'table' => 'instruments',
            'column' => 'machine_name',
            'key' => 'instrument_id',
            'labAdminScope' => 'lab_id',
            'pages' => [
                '/instruments/add-instrument.php',
                '/instruments/edit-instrument.php',
            ],
        ],
        'lab-storage.storage-code' => [
            'table' => 'lab_storage',
            'column' => 'storage_code',
            'key' => 'storage_id',
            'labAdminScope' => 'lab_id',
            'pages' => [
                '/common/reference/add-lab-storage.php',
                '/common/reference/edit-lab-storage.php',
            ],
        ],
        'my-profile.email' => [
            'table' => 'user_details',
            'column' => 'email',
            'key' => 'user_id',
            'labAdminScope' => 'testing_lab_id',
            'self' => true,
            'pages' => [],
        ],
        'cd4-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_cd4_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/cd4/reference/add-cd4-sample-rejection-reasons.php',
            ],
        ],
        'cd4-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_cd4_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/cd4/reference/add-cd4-sample-rejection-reasons.php',
            ],
        ],
        'cd4-sample-types.sample-name' => [
            'table' => 'r_cd4_sample_types',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/cd4/reference/add-cd4-sample-type.php',
            ],
        ],
        'cd4-test-reasons.test-reason-name' => [
            'table' => 'r_cd4_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/cd4/reference/add-cd4-test-reasons.php',
            ],
        ],
        'covid19-comorbidities.comorbidity-name' => [
            'table' => 'r_covid19_comorbidities',
            'column' => 'comorbidity_name',
            'key' => 'comorbidity_id',
            'pages' => [
                '/covid-19/reference/add-covid19-comorbidities.php',
            ],
        ],
        'covid19-qc-testkits.testkit-name' => [
            'table' => 'r_covid19_qc_testkits',
            'column' => 'testkit_name',
            'key' => 'testkit_id',
            'pages' => [
                '/covid-19/reference/add-covid19-qc-test-kit.php',
                '/covid-19/reference/edit-covid19-qc-test-kit.php',
            ],
        ],
        'covid19-results.result' => [
            'table' => 'r_covid19_results',
            'column' => 'result',
            'key' => 'result_id',
            'pages' => [
                '/covid-19/reference/add-covid19-results.php',
            ],
        ],
        'covid19-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_covid19_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/covid-19/reference/add-covid19-sample-rejection-reason.php',
            ],
        ],
        'covid19-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_covid19_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/covid-19/reference/add-covid19-sample-rejection-reason.php',
            ],
        ],
        'covid19-sample-type.sample-name' => [
            'table' => 'r_covid19_sample_type',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/covid-19/reference/add-covid19-sample-type.php',
            ],
        ],
        'covid19-symptoms.symptom-name' => [
            'table' => 'r_covid19_symptoms',
            'column' => 'symptom_name',
            'key' => 'symptom_id',
            'pages' => [
                '/covid-19/reference/add-covid19-symptoms.php',
            ],
        ],
        'covid19-test-reasons.test-reason-name' => [
            'table' => 'r_covid19_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/covid-19/reference/add-covid19-test-reasons.php',
            ],
        ],
        'eid-results.result' => [
            'table' => 'r_eid_results',
            'column' => 'result',
            'key' => 'result_id',
            'pages' => [
                '/eid/reference/add-eid-results.php',
            ],
        ],
        'eid-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_eid_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/eid/reference/add-eid-sample-rejection-reasons.php',
            ],
        ],
        'eid-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_eid_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/eid/reference/add-eid-sample-rejection-reasons.php',
            ],
        ],
        'eid-sample-type.sample-name' => [
            'table' => 'r_eid_sample_type',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/eid/reference/add-eid-sample-type.php',
            ],
        ],
        'eid-test-reasons.test-reason-name' => [
            'table' => 'r_eid_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/eid/reference/add-eid-test-reasons.php',
            ],
        ],
        'funding-sources.funding-source-name' => [
            'table' => 'r_funding_sources',
            'column' => 'funding_source_name',
            'key' => 'funding_source_id',
            'pages' => [
                '/common/reference/add-funding-sources.php',
            ],
        ],
        'generic-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_generic_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/generic-tests/configuration/sample-rejection-reasons/generic-add-sample-rejection-reasons.php',
                '/generic-tests/configuration/sample-rejection-reasons/generic-edit-sample-rejection-reasons.php',
            ],
        ],
        'generic-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_generic_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/generic-tests/configuration/sample-rejection-reasons/generic-add-sample-rejection-reasons.php',
                '/generic-tests/configuration/sample-rejection-reasons/generic-edit-sample-rejection-reasons.php',
            ],
        ],
        'generic-sample-types.sample-type-code' => [
            'table' => 'r_generic_sample_types',
            'column' => 'sample_type_code',
            'key' => 'sample_type_id',
            'pages' => [
                '/generic-tests/configuration/sample-types/generic-add-sample-type.php',
                '/generic-tests/configuration/sample-types/generic-edit-sample-type.php',
            ],
        ],
        'generic-sample-types.sample-type-name' => [
            'table' => 'r_generic_sample_types',
            'column' => 'sample_type_name',
            'key' => 'sample_type_id',
            'pages' => [
                '/generic-tests/configuration/sample-types/generic-add-sample-type.php',
                '/generic-tests/configuration/sample-types/generic-edit-sample-type.php',
            ],
        ],
        'generic-symptoms.symptom-code' => [
            'table' => 'r_generic_symptoms',
            'column' => 'symptom_code',
            'key' => 'symptom_id',
            'pages' => [
                '/generic-tests/configuration/symptoms/generic-add-symptoms.php',
                '/generic-tests/configuration/symptoms/generic-edit-symptoms.php',
            ],
        ],
        'generic-symptoms.symptom-name' => [
            'table' => 'r_generic_symptoms',
            'column' => 'symptom_name',
            'key' => 'symptom_id',
            'pages' => [
                '/generic-tests/configuration/symptoms/generic-add-symptoms.php',
                '/generic-tests/configuration/symptoms/generic-edit-symptoms.php',
            ],
        ],
        'generic-test-categories.test-category-name' => [
            'table' => 'r_generic_test_categories',
            'column' => 'test_category_name',
            'key' => 'test_category_id',
            'pages' => [
                '/generic-tests/configuration/test-categories/generic-add-test-categories.php',
                '/generic-tests/configuration/test-categories/generic-edit-test-categories.php',
            ],
        ],
        'generic-test-failure-reasons.test-failure-reason' => [
            'table' => 'r_generic_test_failure_reasons',
            'column' => 'test_failure_reason',
            'key' => 'test_failure_reason_id',
            'pages' => [
                '/generic-tests/configuration/test-failure-reasons/generic-add-test-failure-reason.php',
                '/generic-tests/configuration/test-failure-reasons/generic-edit-test-failure-reason.php',
            ],
        ],
        'generic-test-failure-reasons.test-failure-reason-code' => [
            'table' => 'r_generic_test_failure_reasons',
            'column' => 'test_failure_reason_code',
            'key' => 'test_failure_reason_id',
            'pages' => [
                '/generic-tests/configuration/test-failure-reasons/generic-add-test-failure-reason.php',
                '/generic-tests/configuration/test-failure-reasons/generic-edit-test-failure-reason.php',
            ],
        ],
        'generic-test-methods.test-method-name' => [
            'table' => 'r_generic_test_methods',
            'column' => 'test_method_name',
            'key' => 'test_method_id',
            'pages' => [
                '/generic-tests/configuration/test-methods/generic-add-test-methods.php',
                '/generic-tests/configuration/test-methods/generic-edit-test-methods.php',
            ],
        ],
        'generic-test-reasons.test-reason' => [
            'table' => 'r_generic_test_reasons',
            'column' => 'test_reason',
            'key' => 'test_reason_id',
            'pages' => [
                '/generic-tests/configuration/testing-reasons/generic-add-testing-reason.php',
                '/generic-tests/configuration/testing-reasons/generic-edit-testing-reason.php',
            ],
        ],
        'generic-test-reasons.test-reason-code' => [
            'table' => 'r_generic_test_reasons',
            'column' => 'test_reason_code',
            'key' => 'test_reason_id',
            'pages' => [
                '/generic-tests/configuration/testing-reasons/generic-add-testing-reason.php',
                '/generic-tests/configuration/testing-reasons/generic-edit-testing-reason.php',
            ],
        ],
        'generic-test-result-units.unit-name' => [
            'table' => 'r_generic_test_result_units',
            'column' => 'unit_name',
            'key' => 'unit_id',
            'pages' => [
                '/generic-tests/configuration/test-result-units/generic-add-test-result-units.php',
                '/generic-tests/configuration/test-result-units/generic-edit-test-result-units.php',
            ],
        ],
        'hepatitis-comorbidities.comorbidity-name' => [
            'table' => 'r_hepatitis_comorbidities',
            'column' => 'comorbidity_name',
            'key' => 'comorbidity_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-comorbidities.php',
            ],
        ],
        'hepatitis-results.result' => [
            'table' => 'r_hepatitis_results',
            'column' => 'result',
            'key' => 'result_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-results.php',
            ],
        ],
        'hepatitis-risk-factors.riskfactor-name' => [
            'table' => 'r_hepatitis_risk_factors',
            'column' => 'riskfactor_name',
            'key' => 'riskfactor_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-risk-factors.php',
            ],
        ],
        'hepatitis-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_hepatitis_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-sample-rejection-reasons.php',
            ],
        ],
        'hepatitis-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_hepatitis_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-sample-rejection-reasons.php',
            ],
        ],
        'hepatitis-sample-type.sample-name' => [
            'table' => 'r_hepatitis_sample_type',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-sample-type.php',
            ],
        ],
        'hepatitis-test-reasons.test-reason-name' => [
            'table' => 'r_hepatitis_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/hepatitis/reference/add-hepatitis-test-reasons.php',
            ],
        ],
        'implementation-partners.i-partner-name' => [
            'table' => 'r_implementation_partners',
            'column' => 'i_partner_name',
            'key' => 'i_partner_id',
            'pages' => [
                '/common/reference/add-implementation-partners.php',
            ],
        ],
        'recommended-corrective-actions.recommended-corrective-action-name' => [
            'table' => 'r_recommended_corrective_actions',
            'column' => 'recommended_corrective_action_name',
            'key' => 'recommended_corrective_action_id',
            'scope' => 'test_type',
            'pages' => [
                '/common/reference/add-recommended-corrective-action.php?testType={scope}',
                '/common/reference/edit-recommended-corrective-action.php?testType={scope}',
            ],
        ],
        'tb-results.result' => [
            'table' => 'r_tb_results',
            'column' => 'result',
            'key' => 'result_id',
            'pages' => [
                '/tb/reference/add-tb-results.php',
            ],
        ],
        'tb-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_tb_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/tb/reference/add-tb-sample-rejection-reason.php',
            ],
        ],
        'tb-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_tb_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/tb/reference/add-tb-sample-rejection-reason.php',
            ],
        ],
        'tb-sample-type.sample-name' => [
            'table' => 'r_tb_sample_type',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/tb/reference/add-tb-sample-type.php',
            ],
        ],
        'tb-test-reasons.test-reason-name' => [
            'table' => 'r_tb_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/tb/reference/add-tb-test-reasons.php',
            ],
        ],
        'test-types.test-generic-name' => [
            'table' => 'r_test_types',
            'column' => 'test_generic_name',
            'key' => 'test_type_id',
            'pages' => [
                '/generic-tests/configuration/add-test-type.php',
                '/generic-tests/configuration/clone-test-type.php',
                '/generic-tests/configuration/edit-test-type.php',
            ],
        ],
        'test-types.test-loinc-code' => [
            'table' => 'r_test_types',
            'column' => 'test_loinc_code',
            'key' => 'test_type_id',
            'list' => true,
            'pages' => [
                '/generic-tests/configuration/add-test-type.php',
                '/generic-tests/configuration/clone-test-type.php',
                '/generic-tests/configuration/edit-test-type.php',
            ],
        ],
        'test-types.test-short-code' => [
            'table' => 'r_test_types',
            'column' => 'test_short_code',
            'key' => 'test_type_id',
            'pages' => [
                '/generic-tests/configuration/add-test-type.php',
                '/generic-tests/configuration/clone-test-type.php',
                '/generic-tests/configuration/edit-test-type.php',
            ],
        ],
        'test-types.test-standard-name' => [
            'table' => 'r_test_types',
            'column' => 'test_standard_name',
            'key' => 'test_type_id',
            'pages' => [
                '/generic-tests/configuration/add-test-type.php',
                '/generic-tests/configuration/clone-test-type.php',
                '/generic-tests/configuration/edit-test-type.php',
            ],
        ],
        'vl-art-regimen.art-code' => [
            'table' => 'r_vl_art_regimen',
            'column' => 'art_code',
            'key' => 'art_id',
            'pages' => [
                '/vl/reference/add-vl-art-code-details.php',
            ],
        ],
        'vl-results.result' => [
            'table' => 'r_vl_results',
            'column' => 'result',
            'key' => 'result_id',
            'pages' => [
                '/vl/reference/add-vl-results.php',
                '/vl/reference/edit-vl-results.php',
            ],
        ],
        'vl-sample-rejection-reasons.rejection-reason-code' => [
            'table' => 'r_vl_sample_rejection_reasons',
            'column' => 'rejection_reason_code',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/vl/reference/add-vl-sample-rejection-reasons.php',
            ],
        ],
        'vl-sample-rejection-reasons.rejection-reason-name' => [
            'table' => 'r_vl_sample_rejection_reasons',
            'column' => 'rejection_reason_name',
            'key' => 'rejection_reason_id',
            'pages' => [
                '/vl/reference/add-vl-sample-rejection-reasons.php',
            ],
        ],
        'vl-sample-type.sample-name' => [
            'table' => 'r_vl_sample_type',
            'column' => 'sample_name',
            'key' => 'sample_id',
            'pages' => [
                '/vl/reference/add-vl-sample-type.php',
            ],
        ],
        'vl-test-failure-reasons.failure-reason' => [
            'table' => 'r_vl_test_failure_reasons',
            'column' => 'failure_reason',
            'key' => 'failure_id',
            'pages' => [
                '/vl/reference/edit-vl-test-failure-reason.php',
                '/vl/reference/vl-test-failure-reasons.php',
            ],
        ],
        'vl-test-reasons.test-reason-name' => [
            'table' => 'r_vl_test_reasons',
            'column' => 'test_reason_name',
            'key' => 'test_reason_id',
            'pages' => [
                '/vl/reference/add-vl-test-reasons.php',
            ],
        ],
        'roles.role-code' => [
            'table' => 'roles',
            'column' => 'role_code',
            'key' => 'role_id',
            'pages' => [
                '/roles/add-role.php',
                '/roles/edit-role.php',
            ],
        ],
        'roles.role-name' => [
            'table' => 'roles',
            'column' => 'role_name',
            'key' => 'role_id',
            'pages' => [
                '/roles/add-role.php',
                '/roles/edit-role.php',
            ],
        ],
        'user-details.email' => [
            'table' => 'user_details',
            'column' => 'email',
            'key' => 'user_id',
            'labAdminScope' => 'testing_lab_id',
            'pages' => [
                '/users/add-user.php',
                '/users/edit-user.php',
            ],
        ],
        'user-details.login-id' => [
            'table' => 'user_details',
            'column' => 'login_id',
            'key' => 'user_id',
            'excludeWithin' => 'testing_lab_id',
            'pages' => [
                '/users/add-user.php',
                '/users/edit-user.php',
            ],
        ],
        'user-details.user-name' => [
            'table' => 'user_details',
            'column' => 'user_name',
            'key' => 'user_id',
            'labAdminScope' => 'testing_lab_id',
            'pages' => [
                '/users/add-user.php',
                '/users/edit-user.php',
            ],
        ],
    ];

    public function __construct(private DatabaseService $db, private CommonService $general)
    {
    }

    public static function exists(string $check): bool
    {
        return isset(self::CHECKS[$check]);
    }

    /**
     * Whether the signed-in user may run a known check.
     *
     * @param ?string $scope the request's scope value, for a check with {scope} pages
     */
    public static function mayRun(string $check, ?string $scope = null): bool
    {
        $definition = self::CHECKS[$check] ?? null;
        if ($definition === null) {
            return false;
        }
        if (!empty($definition['self'])) {
            return !empty($_SESSION['userId']);
        }
        foreach ($definition['pages'] as $page) {
            if (str_contains($page, '{scope}')) {
                if ($scope === null || $scope === '') {
                    continue;
                }
                $page = str_replace('{scope}', rawurlencode($scope), $page);
            }
            if (_isAllowed($page)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether another record already holds the value.
     *
     * @param ?string $excludeId the key of the record being edited: its own value does not count
     * @param ?string $scope required by a check with a scope column, ignored otherwise
     * @throws InvalidArgumentException for an unknown check, or a scoped check sent without its scope
     * @throws DomainException for a self check without a signed-in user
     */
    public function isInUse(string $check, string $value, ?string $excludeId = null, ?string $scope = null): bool
    {
        $definition = self::CHECKS[$check] ?? throw new InvalidArgumentException("Unknown check: $check");

        $value = self::normalize($value);
        if ($value === '') {
            return false;
        }

        if (!empty($definition['self'])) {
            $excludeId = (string) ($_SESSION['userId'] ?? '');
            if ($excludeId === '') {
                throw new DomainException('A signed-in user is required.');
            }
        }

        $scopeColumn = $definition['scope'] ?? null;
        if ($scopeColumn !== null && ($scope === null || $scope === '')) {
            throw new InvalidArgumentException("Check $check needs a scope.");
        }

        $items = [$value];
        if (!empty($definition['list'])) {
            $items = array_values(array_unique(array_filter(
                array_map(self::normalize(...), explode(',', $value)),
                static fn(string $item): bool => $item !== ''
            )));
            if ($items === []) {
                return false;
            }
        }

        // Before the conditions below: these lookups can run queries of their own
        // on the same builder, which would take the pending conditions with them.
        $scopeSql = $this->visibilitySql($definition);
        $excludeScope = isset($definition['excludeWithin'])
            ? trim($this->general->labAdminScopeWhere((string) $definition['excludeWithin']))
            : '';

        $this->db->reset();
        if (!empty($definition['list'])) {
            // A saved value is a list too: any code in it may be one typed
            $column = $definition['column'];
            $this->db->whereRaw(
                implode(' OR ', array_fill(0, count($items), "FIND_IN_SET(?, REPLACE($column, ' ', '')) > 0")),
                array_map(static fn(string $item): string => str_replace(' ', '', $item), $items)
            );
        } else {
            $this->db->whereEq($definition['column'], $value);
        }
        if ($excludeId !== null && $excludeId !== '') {
            if ($excludeScope === '') {
                $this->db->whereNotEq($definition['key'], $excludeId);
            } else {
                // Still counted when the record is not the operator's lab's
                $key = $definition['key'];
                $this->db->whereRaw("($key != ? OR NOT COALESCE(($excludeScope), FALSE))", [$excludeId]);
            }
        }
        if ($scopeColumn !== null) {
            $this->db->whereEq($scopeColumn, (string) $scope);
        }
        foreach ($scopeSql as [$sql, $params]) {
            $this->db->whereRaw($sql, $params);
        }

        return $this->db->getValue($definition['table'], '1') !== null;
    }

    /**
     * The conditions that keep the check to the rows the user's own lists show:
     * the user's facilities and lab for a sample table, the user's lab for a
     * lab-administered one. Each is SQL with its bound values.
     *
     * @param array<string, mixed> $definition
     * @return list<array{string, list<int>}>
     */
    private function visibilitySql(array $definition): array
    {
        $conditions = [];
        if (str_starts_with($definition['table'], 'form_')) {
            if ($this->general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
                $facilityIds = array_values(array_filter(
                    array_map('intval', explode(',', (string) $_SESSION['facilityMap'])),
                    static fn(int $id): bool => $id > 0
                ));
                if ($facilityIds !== []) {
                    $placeholders = implode(', ', array_fill(0, count($facilityIds), '?'));
                    $conditions[] = ["facility_id IN ($placeholders)", $facilityIds];
                }
            }
            $labScope = trim($this->general->labScopeWhere(''));
            if ($labScope !== '') {
                $conditions[] = [$labScope, []];
            }
        }
        if (!empty($definition['labAdminScope'])) {
            $labScope = trim($this->general->labAdminScopeWhere((string) $definition['labAdminScope']));
            if ($labScope !== '') {
                $conditions[] = [$labScope, []];
            }
        }
        return $conditions;
    }

    /**
     * Trimmed, as the saves trim what they store. Spaces inside are kept: a
     * saved value keeps them, and evening them out would stop it matching.
     */
    public static function normalize(string $value): string
    {
        return trim($value);
    }
}
