<?php

/**
 * Role details shared by add-role.php and edit-role.php: name, code, status,
 * landing page and, on an STS, the access type.
 *
 * Expected in scope (set by the including page before require):
 *   $roleInfo       array|null  the role being edited; null when adding
 *   $activeModules  string[]    SystemService::getActiveModules()
 *   $general                    CommonService
 *
 * The access type posts as accessType. On an STS it is chosen with two cards
 * that write the hidden #accessType and fire its change event, which the
 * privilege editor listens to. Elsewhere every role is a Testing Lab role.
 */

use App\Utilities\AccessTypeUtility;
use App\Utilities\RoleCodeRule;
use App\Utilities\RoleNameRule;

$roleInfo = $roleInfo ?? null;
$isEdit = $roleInfo !== null;
$roleId = $isEdit ? (string) $roleInfo['role_id'] : '';
$status = $isEdit ? (string) $roleInfo['status'] : 'active';
$accessType = $isEdit ? (string) ($roleInfo['access_type'] ?? '') : '';
$landingPage = $isEdit ? (string) ($roleInfo['landing_page'] ?? '') : '';
$duplicateScope = $isEdit ? "role_id##$roleId" : '';
$codeHint = $isEdit
    ? _translate('Letters, numbers and hyphens.')
    : _translate('Filled in from the role name. You can change it. Use letters, numbers and hyphens.');
// Edit checks the code is free on blur; Add makes a free one from the name.
$nameCheck = "onblur=\"checkNameValidation('roles','role_name',this," . _jsAttributeEscape($duplicateScope) . ",'"
    . _jsTranslate('This role name already exists. Enter a different name.') . "',null)\"";
$codeCheck = $isEdit
    ? "onblur=\"checkNameValidation('roles','role_code',this," . _jsAttributeEscape($duplicateScope) . ",'"
        . _jsTranslate('This role code already exists. Enter a different code.') . "',null)\""
    : '';

$landingPages = ['/dashboard/index.php' => _translate('Dashboard')];
$moduleLandingPages = [
    'vl' => [
        '/vl/requests/add-vl-request.php' => _translate('Add New VL Request'),
        '/vl/requests/vl-requests.php' => _translate('VL View Test Requests'),
        '/import-result/import-file.php?t=vl' => _translate('Import VL Result'),
    ],
    'eid' => [
        '/eid/requests/eid-add-request.php' => _translate('Add New EID Request'),
        '/eid/requests/eid-requests.php' => _translate('EID View Test Requests'),
    ],
    'covid19' => [
        '/covid-19/requests/covid-19-add-request.php' => _translate('Add New Covid-19 Request'),
        '/covid-19/requests/covid-19-requests.php' => _translate('Covid-19 View Test Requests'),
    ],
    'hepatitis' => [
        '/hepatitis/requests/hepatitis-add-request.php' => _translate('Add New Hepatitis Request'),
        '/hepatitis/requests/hepatitis-requests.php' => _translate('Hepatitis View Test Requests'),
    ],
    'tb' => [
        '/tb/requests/tb-add-request.php' => _translate('Add New TB Request'),
        '/tb/requests/tb-requests.php' => _translate('TB View Test Requests'),
    ],
];
foreach ($moduleLandingPages as $module => $pages) {
    if (in_array($module, $activeModules ?? [], true)) {
        foreach ($pages as $path => $label) {
            $landingPages[$path] = $label;
        }
    }
}
// A page saved earlier stays selectable even if its module is now off.
if ($landingPage !== '' && !isset($landingPages[$landingPage])) {
    $landingPages[$landingPage] = $landingPage;
}

$accessChoices = $general->isSTSInstance()
    ? [AccessTypeUtility::COLLECTION_SITE, AccessTypeUtility::TESTING_LAB]
    : [];
?>
<style>
    .role-details-head {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        margin: 0 0 14px;
    }

    .role-details-head h4,
    .role-section-title {
        margin: 0;
        font-size: 17px;
        font-weight: 700;
        color: #2c3e50;
    }

    .role-details-head .required-note {
        color: #777;
        font-size: 13px;
    }

    .role-details {
        display: grid;
        grid-template-columns: minmax(0, 2fr) minmax(0, 1.2fr) minmax(0, 1fr);
        gap: 6px 24px;
    }

    .role-details .rd-field {
        margin: 0;
    }

    .role-details .rd-wide {
        grid-column: span 2;
    }

    .role-details label,
    .access-choice legend {
        display: block;
        font-weight: 600;
        margin: 0 0 5px;
        font-size: 14px;
        border: 0;
        color: #333;
    }

    .role-details .help-block {
        margin: 5px 0 10px;
        font-size: 12.5px;
    }

    .access-choice {
        margin: 6px 0 0;
        padding: 0;
        border: 0;
        min-width: 0;
    }

    .access-cards {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .access-card {
        display: flex;
        gap: 10px;
        align-items: flex-start;
        margin: 0;
        padding: 12px 14px;
        border: 1px solid #d2d6de;
        border-radius: 6px;
        background: #fff;
        cursor: pointer;
        font-weight: normal;
    }

    .access-card:hover {
        border-color: #3c8dbc;
    }

    .access-card input {
        margin: 3px 0 0;
        width: 16px;
        height: 16px;
        flex: 0 0 auto;
    }

    .access-card strong {
        display: block;
        margin-bottom: 2px;
        color: #2c3e50;
    }

    .access-card span {
        font-weight: 400;
        color: #666;
        font-size: 13px;
        line-height: 1.4;
    }

    .access-card:has(input:checked) {
        border-color: #3c8dbc;
        background: #f2f8fc;
        box-shadow: inset 0 0 0 1px #3c8dbc;
    }

    .access-card:has(input:focus-visible) {
        outline: 2px solid #3c8dbc;
        outline-offset: 2px;
    }

    .access-choice.has-error .access-card {
        border-color: #d9534f;
    }

    .access-error {
        color: #a94442;
        font-size: 13px;
        margin: 6px 0 0;
    }

    .role-section {
        border-top: 1px solid #e3e6ea;
        margin-top: 18px;
        padding-top: 16px;
    }

    .role-section-lead {
        color: #666;
        margin: 4px 0 14px;
    }

    @media (max-width: 991px) {
        .role-details {
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
    }

    @media (max-width: 600px) {

        .role-details,
        .access-cards {
            grid-template-columns: minmax(0, 1fr);
        }

        .role-details .rd-wide {
            grid-column: auto;
        }
    }
</style>

<div class="role-details-head">
    <h4><?= _translate('Role details'); ?></h4>
    <span class="required-note"><span class="mandatory">*</span> <?= _translate('required'); ?></span>
</div>

<div class="role-details">
    <?php if ($isEdit) { ?>
        <input type="hidden" name="roleId" id="roleId" value="<?= base64_encode($roleId); ?>" />
    <?php } ?>
    <div class="rd-field">
        <label for="roleName"><?= _translate('Role Name'); ?> <span class="mandatory">*</span></label>
        <input type="text" class="form-control isRequired" id="roleName" data-clean="single-line" name="roleName"
            maxlength="<?= RoleNameRule::MAX_LENGTH; ?>"
            placeholder="<?= _htmlTranslate('e.g. Lab Technician'); ?>"
            title="<?= _htmlTranslate('Enter a name for this role'); ?>"
            value="<?= $isEdit ? _escapeRequestValue($roleInfo['role_name']) : ''; ?>"
            <?= $nameCheck; ?> />
        <p class="help-block"><?= htmlspecialchars(RoleNameRule::hint()); ?></p>
    </div>
    <div class="rd-field">
        <label for="roleCode"><?= _translate('Role Code'); ?> <span class="mandatory">*</span></label>
        <input type="text" class="form-control isRequired" id="roleCode" data-clean="single-line" name="roleCode"
            maxlength="<?= RoleCodeRule::MAX_LENGTH; ?>" autocomplete="off"
            placeholder="<?= _htmlTranslate('e.g. LAB-TEC'); ?>"
            title="<?= _htmlTranslate('Enter role code'); ?>"
            value="<?= $isEdit ? _escapeRequestValue($roleInfo['role_code']) : ''; ?>"
            <?= $codeCheck; ?> />
        <p class="help-block"><?= htmlspecialchars($codeHint); ?></p>
    </div>
    <div class="rd-field">
        <label for="status"><?= _translate('Status'); ?> <span class="mandatory">*</span></label>
        <select class="form-control isRequired" name="status" id="status"
            title="<?= _htmlTranslate('Select the status'); ?>">
            <option value="active" <?= $status === 'active' ? 'selected' : ''; ?>><?= _translate('Active'); ?></option>
            <option value="inactive" <?= $status === 'inactive' ? 'selected' : ''; ?>>
                <?= _translate('Inactive'); ?>
            </option>
        </select>
    </div>
    <div class="rd-field rd-wide">
        <label for="landingPage"><?= _translate('Landing Page'); ?></label>
        <select class="form-control" name="landingPage" id="landingPage"
            title="<?= _htmlTranslate('Select landing page'); ?>">
            <option value=""><?= _translate('-- Select --'); ?></option>
            <?php foreach ($landingPages as $path => $label) { ?>
                <option value="<?= htmlspecialchars($path, ENT_QUOTES); ?>"
                    <?= $path === $landingPage ? 'selected' : ''; ?>>
                    <?= htmlspecialchars((string) $label); ?>
                </option>
            <?php } ?>
        </select>
        <p class="help-block"><?= _translate('The page people in this role see after they log in.'); ?></p>
    </div>
</div>

<?php if ($accessChoices !== []) { ?>
    <fieldset class="access-choice" id="accessChoice">
        <legend><?= _translate('Access Type'); ?> <span class="mandatory">*</span></legend>
        <input type="hidden" name="accessType" id="accessType"
            value="<?= htmlspecialchars($accessType, ENT_QUOTES); ?>">
        <div class="access-cards">
            <?php foreach ($accessChoices as $choice) { ?>
                <label class="access-card">
                    <input type="radio" name="accessTypeChoice"
                        value="<?= htmlspecialchars($choice, ENT_QUOTES); ?>"
                        <?= $choice === $accessType ? 'checked' : ''; ?>>
                    <div>
                        <strong><?= htmlspecialchars(AccessTypeUtility::accessName($choice)); ?></strong>
                        <span><?= htmlspecialchars(AccessTypeUtility::description($choice)); ?></span>
                    </div>
                </label>
            <?php } ?>
        </div>
        <p class="access-error" id="accessTypeError" hidden><?= _translate('Choose an Access Type.'); ?></p>
    </fieldset>
    <script>
        (function () {
            var field = document.getElementById('accessType');
            var box = document.getElementById('accessChoice');
            var error = document.getElementById('accessTypeError');
            box.addEventListener('change', function (event) {
                if (event.target.name !== 'accessTypeChoice') { return; }
                field.value = event.target.value;
                box.classList.remove('has-error');
                error.hidden = true;
                field.dispatchEvent(new Event('change'));
            });
            // Called by the page before it submits.
            window.roleAccessTypeChosen = function () {
                var ok = field.value !== '';
                box.classList.toggle('has-error', !ok);
                error.hidden = ok;
                if (!ok) { box.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
                return ok;
            };
        })();
    </script>
<?php } else { ?>
    <input type="hidden" name="accessType" id="accessType" value="testing-lab">
<?php } ?>
