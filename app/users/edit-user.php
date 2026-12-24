<?php

use App\Utilities\AccessTypeUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$title = _translate("Edit User");

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

// A cloud-LIS lab operator may edit only their own lab's users, so for them
// only those are read. Any other user is refused before the page shows
// anything about it, such as its login ID.
$ownLabOnly = $general->isCloudLisNonAdmin();
$myLab = (int) ($_SESSION['labId'] ?? 0);
$userInfo = ($ownLabOnly && $myLab <= 0) ? null : $db->rawQueryOne(
     'SELECT ud.*, r.role_id, r.role_name, r.role_code, r.access_type
          FROM user_details as ud LEFT JOIN roles as r ON ud.role_id=r.role_id
          WHERE user_id= ?' . ($ownLabOnly ? ' AND ud.testing_lab_id = ?' : ''),
     $ownLabOnly ? [$id, $myLab] : [$id]
);
if ($ownLabOnly && empty($userInfo)) {
     $_SESSION['alertMsg'] = _translate("You are not allowed to edit this user.");
     MiscUtility::redirect('users.php');
}

require_once APPLICATION_PATH . '/header.php';

$interfaceUsers = "";
if (!empty($userInfo['interface_user_name'])) {
     $interfaceUsers = implode(", ", json_decode((string) $userInfo['interface_user_name'], true));
}

// Cloud-LIS non-admin operators may only assign non-admin, non-API testing-lab
// roles (re-checked server-side in the save helper). No-op otherwise.
$roleScope = $general->isCloudLisNonAdmin()
     ? " AND access_type='testing-lab' AND role_id != 1 AND (role_code IS NULL OR role_code != 'API') "
     : "";
$query = "SELECT * FROM roles WHERE status='active' $roleScope ORDER BY role_name";
$result = $db->rawQuery($query);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

// Testing-lab assignment is STS-only (see add-user.php). Preselect the user's
// current lab; the row is only shown for testing-lab roles.
$testingLabs = [];
if ($general->isSTSInstance()) {
     $testingLabs = $facilitiesService->getTestingLabs();
     // A restricted cloud-LIS operator may only manage their OWN lab's users. Fail
     // closed: no resolved lab -> empty dropdown, never all labs.
     if ($general->isCloudLisNonAdmin()) {
          $testingLabs = array_intersect_key($testingLabs, [(int) ($_SESSION['labId'] ?? 0) => 1]);
     }
}
$initialAccessType = $userInfo['access_type'] ?? '';
// A superadmin (role 1) may have no testing lab, and then works across all labs.
$initialRoleIsSuperadmin = (int) ($userInfo['role_id'] ?? 0) === 1;
$currentTestingLabId = $userInfo['testing_lab_id'] ?? '';

$signatureImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "users-signature";

$activeFacilities = [];
$display = 'display:none';
$facilityMap = '';
$preselectedFacilities = [];
if ($general->isSTSInstance()) {

     $facilityMap = $facilitiesService->getStoredFacilityMap((string) $id);
     $preselectedFacilities = explode(",", (string) $facilityMap);


     $fResult = [];
     $fQuery = "SELECT facility_name,facility_id
                    FROM facility_details
                    WHERE status='active'
                    ORDER BY facility_name ASC";
     $fResult = $db->rawQuery($fQuery);


     foreach ($fResult as $ft) {
          if (in_array($ft['facility_id'], $preselectedFacilities)) {
               $activeFacilities[$ft['facility_id']] = $ft['facility_name'];
          } else {
               $activeFacilitiesNotAdded[$ft['facility_id']] = $ft['facility_name'];
          }
     }


     // A lab user is scoped by lab, not by facility. The map is offered to a lab
     // user only for the mobile app, whose API it scopes. Admins and API users keep one.
     $isLabUser = ContainerRegistry::get(UsersService::class)->isLabUserRole($userInfo['role_id'] ?? null);
     $display = $isLabUser && ($userInfo['app_access'] ?? '') !== 'yes' ? 'display:none' : 'display:block';
}

$geoLocationParentArray = $geolocationService->fetchActiveGeolocations();

?>

<link href="<?= _asset('/assets/css/jasny-bootstrap.min.css') ?>" rel="stylesheet" />

<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
     <!-- Content Header (Page header) -->
     <section class="content-header">
          <h1> <em class="fa-solid fa-user"></em> <?php echo _translate("Edit User"); ?><?= \App\Utilities\ActivityLogUtility::historyLink('user', (string) $id, (string) ($userInfo['user_name'] ?? '')); ?></h1>
          <ol class="breadcrumb">
               <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
               <li class="active"><?php echo _translate("Users"); ?></li>
          </ol>
     </section>

     <!-- Main content -->
     <section class="content">

          <div class="box box-default">
               <div class="box-header with-border">
                    <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
                         <?php echo _translate("indicates required fields"); ?> &nbsp;</div>
               </div>
               <!-- /.box-header -->
               <div class="box-body">
                    <!-- form start -->
                    <form class="form-horizontal" method='post' name='userEditForm' id='userEditForm' autocomplete="off"
                         action="edit-user-helper.php" enctype="multipart/form-data">
                         <div class="box-body">
                              <div class="row">
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="userName"
                                                  class="col-lg-4 control-label"><?php echo _translate("Full Name"); ?>
                                                  <span class="mandatory">*</span></label>
                                             <div class="col-lg-7">
                                                  <input type="text" class="form-control isRequired" id="userName" data-clean="single-line"
                                                       name="userName"
                                                       placeholder="<?php echo _htmlTranslate('Full Name'); ?>"
                                                       title="<?php echo _htmlTranslate('Your Full Name'); ?>"
                                                       value="<?= _escapeRequestValue($userInfo['user_name']); ?>"
                                                       onblur="warnIfValueInUse('user-details.user-name', this, '<?= _jsStringEscape((string) $userInfo['user_id']); ?>','<?= _jsTranslate("A user with this full name already exists. Enter a different name."); ?>',null)" />
                                                  <input type="hidden" name="userId" id="userId"
                                                       value="<?php echo base64_encode((string) $userInfo['user_id']); ?>" />
                                             </div>
                                        </div>
                                   </div>
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="email"
                                                  class="col-lg-4 control-label"><?php echo _translate("Email"); ?>
                                             </label>
                                             <div class="col-lg-7">
                                                  <input type="text" class="form-control" id="email" data-clean="single-line" name="email"
                                                       placeholder="<?php echo _htmlTranslate('Email'); ?>"
                                                       title="<?php echo _htmlTranslate('Enter email'); ?>"
                                                       value="<?= _escapeRequestValue($userInfo['email']); ?>"
                                                       onblur="warnIfValueInUse('user-details.email', this, '<?= _jsStringEscape((string) $userInfo['user_id']); ?>','<?php echo _jsTranslate("This email address is already in use. Enter a different email address."); ?>',null)" />
                                             </div>
                                        </div>
                                   </div>
                              </div>
                              <div class="row">
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="phoneNo"
                                                  class="col-lg-4 control-label"><?php echo _translate("Phone Number"); ?></label>
                                             <div class="col-lg-7">
                                                  <input type="text" class="form-control phone-number" id="phoneNo"
                                                       name="phoneNo"
                                                       placeholder="<?php echo _htmlTranslate('Phone Number'); ?>"
                                                       title="<?php echo _htmlTranslate('Enter phone number'); ?>"
                                                       value="<?= _escapeRequestValue($userInfo['phone_number']); ?>" />
                                             </div>
                                        </div>
                                   </div>

                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="role"
                                                  class="col-lg-4 control-label"><?php echo _translate("Role"); ?> <span
                                                       class="mandatory">*</span></label>
                                             <div class="col-lg-7">
                                                  <select class="form-control isRequired" name='role' id='role'
                                                       title="<?= _htmlTranslate("Select this user's role"); ?>">
                                                       <option value=""><?= _translate("--Select--"); ?></option>
                                                       <?php
                                                       // On an STS, group the roles by what they give: Cloud LIS or STS access.
                                                       $roleGroups = [];
                                                       foreach ($result as $row) {
                                                            $groupName = $general->isSTSInstance() ? AccessTypeUtility::accessName($row['access_type'] ?? null) : '';
                                                            $roleGroups[$groupName][] = $row;
                                                       }
                                                       ksort($roleGroups);
                                                       foreach ($roleGroups as $groupName => $groupRoles) {
                                                            if ($groupName !== '') { ?>
                                                                 <optgroup label="<?= htmlspecialchars($groupName); ?>">
                                                            <?php }
                                                            foreach ($groupRoles as $row) { ?>
                                                            <option value="<?= _escapeRequestValue($row['role_id']); ?>"
                                                                 data-code="<?= $row['role_code']; ?>"
                                                                 data-access-type="<?= $row['access_type'] ?? ''; ?>" <?php echo (isset($userInfo['role_id']) && $userInfo['role_id'] == $row['role_id']) ? "selected='selected'" : ""; ?>>
                                                                 <?= $row['role_name']; ?>
                                                            </option>
                                                       <?php }
                                                            if ($groupName !== '') { ?>
                                                                 </optgroup>
                                                       <?php }
                                                       } ?>
                                                  </select>
                                                  <?php if ($general->isSTSInstance()): ?>
                                                       <p class="help-block" id="roleAccessNote" style="display: none;"></p>
                                                  <?php endif; ?>
                                             </div>
                                        </div>
                                   </div>
                              </div>
                              <?php if ($general->isSTSInstance()): ?>
                                   <div class="row testing-lab-row" id="testingLabRow"
                                        style="display: <?php echo ($initialAccessType === 'testing-lab') ? 'flex' : 'none'; ?>;">
                                        <div class="col-md-6">
                                             <div class="form-group">
                                                  <label for="testingLabId"
                                                       class="col-lg-4 control-label"><?= _translate("Testing Lab"); ?>
                                                       <span class="mandatory" id="testingLabMandatory" style="display: <?= $initialRoleIsSuperadmin ? 'none' : 'inline'; ?>;">*</span></label>
                                                  <div class="col-lg-7">
                                                       <select
                                                            class="form-control<?php echo ($initialAccessType === 'testing-lab' && !$initialRoleIsSuperadmin) ? ' isRequired' : ''; ?>"
                                                            name="testingLabId" id="testingLabId"
                                                            title="<?= _htmlTranslate("Select the testing lab this user operates as"); ?>">
                                                            <?= $general->generateSelectOptions($testingLabs, $currentTestingLabId, _translate("-- Select --")); ?>
                                                       </select>
                                                       <p class="help-block" id="testingLabHint" style="display: <?= $initialRoleIsSuperadmin ? 'block' : 'none'; ?>;"><?= _translate("Leave empty to work across all testing labs."); ?></p>
                                                  </div>
                                             </div>
                                        </div>
                                   </div>
                              <?php endif; ?>


                              <div class="row show-token"
                                   style="display: <?php echo (!empty($userInfo['api_token']) || 'API' == ($userInfo['role_code'])) ? 'block' : 'none'; ?>;">
                                   <div class="col-md-12 col-lg-12">
                                        <div class="form-group">
                                             <label for="authToken"
                                                  class="col-lg-2 control-label"><?php echo _translate("AuthToken"); ?>
                                                  <span class="mandatory">*</span></label>
                                             <div class="col-lg-9">


                                                  <div class="input-group">
                                                       <input type="text" value="<?= _escapeRequestValue($userInfo['api_token']); ?>"
                                                            class="form-control" id="authToken" name="authToken"
                                                            placeholder="<?php echo _htmlTranslate('Auth Token'); ?>"
                                                            title="<?= _htmlTranslate('Generate the auth token'); ?>"
                                                            readonly style="; background-color: #fff;">
                                                       <span class="input-group-btn">
                                                            <button class="btn btn-default" type="button"
                                                                 onclick="generateToken('authToken');"
                                                                 title="Generate Another Token">
                                                                 <i class="fa fa-random"></i>
                                                                 <?= _translate("Generate Another Token"); ?>
                                                            </button>

                                                       </span>
                                                  </div>

                                             </div>
                                        </div>
                                   </div>
                              </div>
                              <?php if (!$general->isCloudLisNonAdmin()) { ?>
                              <div class="row show-token"
                                   style="display: <?php echo (!empty($userInfo['api_token']) || 'API' == ($userInfo['role_code'])) ? 'block' : 'none'; ?>;">
                                   <div class="col-md-12 col-lg-12">
                                        <div class="form-group">
                                             <label for="integrationAccount"
                                                  class="col-lg-2 control-label"><?= _translate("Integration account"); ?></label>
                                             <div class="col-lg-9">
                                                  <select class="form-control" name="integrationAccount" id="integrationAccount"
                                                       title="<?= _htmlTranslate('Is this the account of another system, such as an EMR?'); ?>">
                                                       <option value="no"><?= _translate("No"); ?></option>
                                                       <option value="yes"<?= ($userInfo['api_integration_account'] ?? 'no') === 'yes' ? ' selected="selected"' : ''; ?>><?= _translate("Yes"); ?></option>
                                                  </select>
                                                  <p class="help-block"><?= _translate("Yes: the API gives this account every facility and every testing lab. Use it only for another system, such as an EMR, never for a person."); ?></p>
                                             </div>
                                        </div>
                                   </div>
                              </div>
                              <?php } ?>
                              <div class="row">
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="interfaceUserName"
                                                  class="col-lg-4 control-label"><?= _translate("Interface User Name (from your Molecular testing machine)"); ?></label>
                                             <div class="col-lg-7">
                                                  <input type="text" value="<?= _escapeRequestValue($interfaceUsers); ?>" class="form-control"
                                                       id="interfaceUserName" name="interfaceUserName"
                                                       placeholder="<?= _htmlTranslate('Interface User Name'); ?>"
                                                       title="<?= _htmlTranslate('Enter interface user name'); ?>" />
                                             </div>
                                        </div>
                                   </div>
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="appAccessable"
                                                  class="col-lg-4 control-label"><?= _translate("Mobile App Access"); ?></label>
                                             <div class="col-lg-7">
                                                  <select class="form-control" name='appAccessable' id='appAccessable'
                                                       title="<?= _htmlTranslate('Does this user have Mobile app access?'); ?>">
                                                       <option value=""><?= _translate("--Select--"); ?></option>
                                                       <option value="yes" <?php echo ($userInfo['app_access'] == 'yes') ? "selected='selected'" : "" ?>>
                                                            <?= _translate("Yes"); ?>
                                                       </option>
                                                       <option value="no" <?php echo ($userInfo['app_access'] == 'no') ? "selected='selected'" : "" ?>>
                                                            <?= _translate("No"); ?>
                                                       </option>
                                                  </select>
                                             </div>
                                        </div>
                                   </div>
                              </div>

                              <div class="row">
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for=""
                                                  class="col-lg-4 control-label"><?php echo _translate("Signature"); ?>
                                                  <br><?php echo _translate("(Used to embed in Result PDF)"); ?></label>
                                             <div class="col-lg-8">
                                                  <div class="fileinput fileinput-new userSignature"
                                                       data-provides="fileinput">
                                                       <div class="fileinput-preview thumbnail image-placeholder"
                                                            data-trigger="fileinput" style="width:200px; height:150px;">
                                                            <?php

                                                            if (isset($userInfo['user_signature']) && trim((string) $userInfo['user_signature']) !== '' && MiscUtility::isImageValid($signatureImagePath . DIRECTORY_SEPARATOR . $userInfo['user_signature'])) {
                                                                 $signFileName = basename((string) $userInfo['user_signature']);
                                                                 ?>
                                                                 <img src="/uploads/users-signature/<?php echo $signFileName; ?>"
                                                                      alt="Signature image">
                                                            <?php } else { ?>

                                                            <?php } ?>
                                                       </div>
                                                       <div>
                                                            <span class="btn btn-default btn-file"><span
                                                                      class="fileinput-new"><?php echo _translate("Select Signature Image"); ?></span><span
                                                                      class="fileinput-exists"><?php echo _translate("Change"); ?></span>
                                                                 <input type="file" id="userSignature"
                                                                      name="userSignature"
                                                                      accept="image/png,image/gpg,image/jpeg"
                                                                      title="<?php echo _htmlTranslate('Select user signature'); ?>"
                                                                      onchange="getNewSignatureImage('<?= _jsStringEscape($userInfo['user_signature']); ?>');">
                                                            </span>
                                                            <?php
                                                            if (isset($userInfo['user_signature']) && trim((string) $userInfo['user_signature']) !== '' && file_exists($userInfo['user_signature'])) {
                                                                 ?>
                                                                 <a id="clearUserSignature" href="javascript:void(0);"
                                                                      class="btn btn-default" data-dismiss="fileupload"
                                                                      onclick="clearUserSignature('<?= _jsStringEscape($userInfo['user_signature']); ?>')"><?php echo _translate("Clear"); ?></a>
                                                            <?php } ?>
                                                            <a href="#" class="btn btn-default fileinput-exists"
                                                                 data-dismiss="fileinput"><?php echo _translate("Remove"); ?></a>
                                                       </div>
                                                  </div>
                                                  <div class="box-body">
                                                       <?php echo _translate("Image Size"); ?> :
                                                       <code>100px x 100px</code>
                                                  </div>
                                             </div>
                                        </div>
                                   </div>


                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="loginId"
                                                  class="col-lg-4 control-label"><?php echo _translate("Login ID"); ?>
                                                  <span class="mandatory">*</span></label>
                                             <div class="col-lg-7">
                                                  <input type="text" class="form-control isRequired" id="loginId" data-clean="single-line"
                                                       name="loginId"
                                                       placeholder="<?php echo _htmlTranslate('Login ID'); ?>"
                                                       title="<?php echo _htmlTranslate('Enter Login ID'); ?>"
                                                       value="<?= _escapeRequestValue($userInfo['login_id']); ?>"
                                                       onblur="warnIfValueInUse('user-details.login-id', this, '<?= _jsStringEscape((string) $userInfo['user_id']); ?>','<?php echo _jsTranslate("This login ID is already in use. Enter a different login ID."); ?>',null)" />
                                                  <input type="hidden" id="originalLoginId"
                                                       value="<?php echo htmlspecialchars((string) $userInfo['login_id'], ENT_QUOTES); ?>" />
                                                  <small class="form-text text-muted">
                                                       <?php echo _translate("Only lowercase letters, numbers, hyphens (-), and underscores (_) are allowed. No spaces."); ?>
                                                  </small>
                                             </div>
                                        </div>
                                   </div>

                              </div>



                              <div class=" row">
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="password"
                                                  class="col-lg-4 control-label"><?php echo _translate("Password"); ?>
                                             </label>
                                             <div class="col-lg-7">
                                                  <div class="input-group">
                                                       <input type="password" class="form-control ppwd" id="password"
                                                            name="password"
                                                            placeholder="<?php echo _htmlTranslate('Password'); ?>"
                                                            title="<?php echo _htmlTranslate('Enter the password'); ?>" />
                                                       <span class="input-group-btn">
                                                            <button class="btn btn-default" type="button"
                                                                 id="generatePassword" onclick="passwordType();"
                                                                 title="<?= _htmlTranslate('Generate Password'); ?>">
                                                                 <i class="fa fa-random"></i>
                                                                 <?= _translate("Generate"); ?>
                                                            </button>

                                                       </span>
                                                  </div>
                                                  <small class="form-text text-muted">
                                                       <?= _translate("Password must be at least 8 characters long and must include AT LEAST one number, one alphabet and may have special characters.") ?>
                                                  </small>
                                             </div>
                                        </div>
                                   </div>
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="confirmPassword"
                                                  class="col-lg-4 control-label"><?php echo _translate("Confirm Password"); ?></label>
                                             <div class="col-lg-7">
                                                  <input type="password" class="form-control cpwd confirmPassword"
                                                       id="confirmPassword" name="password"
                                                       placeholder="<?php echo _htmlTranslate('Confirm Password'); ?>"
                                                       title="" />
                                             </div>
                                        </div>
                                   </div>



                                   <div class="row"></div>
                                   <div class="col-md-6">
                                        <div class="form-group">
                                             <label for="status"
                                                  class="col-lg-4 control-label"><?php echo _translate("User Status"); ?>
                                                  <span class="mandatory">*</span></label>
                                             <div class="col-lg-7">
                                                  <select class="form-control isRequired" name='status' id='status'
                                                       title="<?php echo _htmlTranslate('Select the status'); ?>">
                                                       <option value=""> <?php echo _translate("-- Select --"); ?>
                                                       </option>
                                                       <option value="active" <?php echo ($userInfo['status'] == 'active') ? "selected='selected'" : "" ?>>
                                                            <?php echo _translate("Active"); ?>
                                                       </option>
                                                       <option value="inactive" <?php echo ($userInfo['status'] == 'inactive') ? "selected='selected'" : "" ?>><?php echo _translate("Inactive"); ?></option>
                                                  </select>
                                             </div>
                                        </div>
                                   </div>
                              </div>


                              <div class="row facility-map-row" style="margin: 15px;<?php echo $display; ?>">
                                   <div class="col-md-12">
                                        <button type="button" class="btn btn-primary btn-sm pull-left"
                                             style="margin-right:5px;line-height: 2;"
                                             onclick="hideAdvanceSearch();"><span><?= _translate("Show Advanced Search Options"); ?></span></button>
                                   </div>
                              </div>
                              <div class="row facility-map-row" style="margin: 15px;<?php echo $display; ?>">
                                   <div class="col-md-12">
                                        <table aria-describedby="table" id="advanceFilter" class="table"
                                             aria-hidden="true" style="display: none;">
                                             <tr>
                                                  <td><strong>
                                                            <?php echo _translate("Province/State"); ?>&nbsp;:
                                                       </strong></td>
                                                  <td>
                                                       <?php if (count($geoLocationParentArray) > 0) { ?>
                                                            <select name="stateId" id="stateId" class="form-control"
                                                                 title="<?php echo _htmlTranslate('Select province/state'); ?>">
                                                                 <?= $general->generateSelectOptions($geoLocationParentArray, null, _translate("-- Select --")); ?>
                                                            </select>
                                                       <?php } ?>
                                                  </td>
                                                  <td><strong>
                                                            <?php echo _translate("District/County"); ?>&nbsp;:
                                                       </strong></td>
                                                  <td>
                                                       <select name="districtId" id="districtId" class="form-control"
                                                            title="<?php echo _htmlTranslate('Select District/County'); ?>">
                                                            <option value="">
                                                                 <?php echo _translate("-- Select --"); ?>
                                                            </option>
                                                       </select>
                                                  </td>
                                                  <td>
                                                       <input type="button" name="filter" id="filter"
                                                            onclick="getFacilitiesToMap();" value="Search"
                                                            class="btn btn-primary btn-sm" />
                                                       <button class="btn btn-danger btn-sm" type="button"
                                                            onclick="document.location.href = document.location"><span>
                                                                 <?= _translate('Reset'); ?>
                                                            </span></button>
                                                  </td>
                                             </tr>
                                        </table>
                                   </div>
                              </div>
                              <div class="row facility-map-row" style="margin: 15px;<?php echo $display; ?>">

                                   <div class="col-md-12">
                                        <h4 style="font-weight:bold;">
                                             <?php echo _translate("Map User to Selected Facilities (optional)"); ?>
                                        </h4>

                                        <div class="col-md-5">
                                             <select name="mappedFacilities[]" id="search" class="form-control" size="8"
                                                  multiple="multiple">
                                             </select>
                                             <div class="sampleCounterDiv">
                                                  <?= _translate("Number of unselected facilities"); ?> : <span
                                                       id="unselectedCount"></span>
                                             </div>
                                        </div>

                                        <div class="col-md-2">
                                             <button type="button" id="search_rightAll" class="btn btn-block"><em
                                                       class="fa-solid fa-forward"></em></button>
                                             <button type="button" id="search_rightSelected" class="btn btn-block"><em
                                                       class="fa-sharp fa-solid fa-chevron-right"></em></button>
                                             <button type="button" id="search_leftSelected" class="btn btn-block"><em
                                                       class="fa-sharp fa-solid fa-chevron-left"></em></button>
                                             <button type="button" id="search_leftAll" class="btn btn-block"><em
                                                       class="fa-solid fa-backward"></em></button>
                                        </div>

                                        <div class="col-md-5">
                                             <select name="to[]" id="search_to" class="form-control" size="8"
                                                  multiple="multiple">
                                                  <?php foreach ($preselectedFacilities as $value) {
                                                       if ($activeFacilities !== [] && array_key_exists($value, $activeFacilities)) { ?>
                                                            <option value="<?= _escapeRequestValue($value); ?>">
                                                                 <?php echo $activeFacilities[$value]; ?>
                                                            </option>
                                                       <?php }
                                                  } ?>
                                             </select>
                                             <div class="sampleCounterDiv">
                                                  <?= _translate("Number of selected facilities"); ?> : <span
                                                       id="selectedCount"></span>
                                             </div>
                                        </div>
                                   </div>
                              </div>
                         </div>

                         <!-- /.box-body -->
                         <div class="box-footer">
                              <input type="hidden" name="selectedFacility" id="selectedFacility" />
                              <input type="hidden" name="removedSignatureImage" id="removedSignatureImage" />
                              <a class="btn btn-primary" href="javascript:void(0);"
                                   onclick="validateNow();return false;"><?php echo _translate("Submit"); ?></a>
                              <a href="users.php" class="btn btn-default"> <?php echo _translate("Cancel"); ?></a>
                         </div>
                         <!-- /.box-footer -->
                    </form>
                    <!-- /.row -->
               </div>

          </div>
          <!-- /.box -->

     </section>
     <!-- /.content -->
</div>

<script type="text/javascript" src="<?= _asset('/assets/js/jasny-bootstrap.js') ?>"></script>

<script type="text/javascript">
     function normalizeLoginId(value) {
          value = value.toLowerCase();
          value = value.replace(/\s+/g, '');
          return value.replace(/[^a-z0-9_-]/g, '');
     }

     function clearUserSignature(img) {
          $(".userSignature").fileinput("clear");
          $("#clearUserSignature").addClass("hide");
          $("#removedSignatureImage").val(img);
     }

     function getNewSignatureImage(img) {
          $("#clearUserSignature").addClass("hide");
          $("#removedSignatureImage").val(img);
     }


     jQuery(document).ready(function ($) {

          $('#loginId').on('input', function () {
               const originalLoginId = $('#originalLoginId').val();
               if ($(this).val() === originalLoginId) {
                    return;
               }
               $(this).val(normalizeLoginId($(this).val()));
          });


          <?php if ($general->isSTSInstance()) { ?>
               getFacilitiesToMap();
          <?php } ?>

          $('#search').deforayDualBox({
               search: {
                    left: '<input type="text" name="q" class="form-control" placeholder="<?php echo _jsTranslate("Search"); ?>..." />',
                    right: '<input type="text" name="q" class="form-control" placeholder="<?php echo _jsTranslate("Search"); ?>..." />'
               },
               fireSearch: function (value) {
                    return value.length > 2;
               },
               autoSelectNext: true,
               keepRenderingSort: true
          });

          $("#showFilter").click(function () {
               $("#showFilter").hide();
               $("#facilityFilter,#hideFilter").fadeIn();
          });

          $("#hideFilter").click(function () {
               $("#facilityFilter,#hideFilter").hide();
               $("#showFilter").fadeIn();
          });

          // A lab user is scoped by lab; the map is offered only for the mobile app.
          function showFacilityMap() {
               <?php if ($general->isSTSInstance()) { ?>
                    var role = $('#role').find('option:selected');
                    var labUser = role.attr('data-access-type') === 'testing-lab' && role.val() != '1'
                         && String(role.attr('data-code') || '').trim().toUpperCase() !== 'API';
                    $('.facility-map-row').toggle(!labUser || $('#appAccessable').val() === 'yes');
               <?php } ?>
          }
          $('#appAccessable').change(showFacilityMap);

          $('#role').change(function (e) {
               var selectedOption = $(this).find("option:selected");
               var selectedText = selectedOption.attr('data-code');
               if (selectedText == "API") {
                    $('.show-token').show();
                    $('#authToken').addClass('isRequired');
               } else {
                    $('.show-token').hide();
                    $('#authToken').removeClass('isRequired');
               }

               // Testing Lab applies only to testing-lab roles (STS / cloud-LIS).
               var accessType = selectedOption.attr('data-access-type');
               showFacilityMap();
               if (accessType === 'testing-lab') {
                    $('#testingLabRow').show();
                    // A superadmin's testing lab is optional: with none, they work across all labs.
                    var allLabsAllowed = selectedOption.val() == '1';
                    $('#testingLabId').toggleClass('isRequired', !allLabsAllowed);
                    $('#testingLabMandatory').toggle(!allLabsAllowed);
                    $('#testingLabHint').toggle(allLabsAllowed);
               } else {
                    $('#testingLabRow').hide();
                    $('#testingLabId').removeClass('isRequired').val('').trigger('change');
               }
          });

          // What the chosen role gives the user. Edit form: also say when a save
          // moves the user between Cloud LIS access and STS access.
          var roleAccessNames = {
               'testing-lab': <?= json_encode(AccessTypeUtility::accessName(AccessTypeUtility::TESTING_LAB), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
               'collection-site': <?= json_encode(AccessTypeUtility::accessName(AccessTypeUtility::COLLECTION_SITE), JSON_HEX_TAG | JSON_HEX_AMP); ?>
          };
          var roleAccessDescriptions = {
               'testing-lab': <?= json_encode(AccessTypeUtility::description(AccessTypeUtility::TESTING_LAB), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
               'collection-site': <?= json_encode(AccessTypeUtility::description(AccessTypeUtility::COLLECTION_SITE), JSON_HEX_TAG | JSON_HEX_AMP); ?>
          };
          var savedAccessType = <?= json_encode((string) ($userInfo['access_type'] ?? ''), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
          function updateRoleAccessNote() {
               var $note = $('#roleAccessNote');
               if (!$note.length) {
                    return;
               }
               var accessType = $('#role').find('option:selected').attr('data-access-type') || '';
               if (!roleAccessNames[accessType]) {
                    $note.hide().empty();
                    return;
               }
               var description = ($('#role').val() == '1' && accessType === 'testing-lab')
                    ? <?= json_encode(AccessTypeUtility::superadminDescription(), JSON_HEX_TAG | JSON_HEX_AMP); ?>
                    : roleAccessDescriptions[accessType];
               $note.empty()
                    .append($('<strong>').text(roleAccessNames[accessType] + ': '))
                    .append(document.createTextNode(description));
               if (savedAccessType && roleAccessNames[savedAccessType] && savedAccessType !== accessType) {
                    var moveText = <?= json_encode(_translate('Saving moves this user from %1$s to %2$s.'), JSON_HEX_TAG | JSON_HEX_AMP); ?>;
                    $note.append($('<span class="text-warning" style="display: block; margin-top: 4px;">')
                         .text(moveText.replace('%1$s', roleAccessNames[savedAccessType]).replace('%2$s', roleAccessNames[accessType])));
               }
               $note.show();
          }
          $('#role').on('change', updateRoleAccessNote);
          updateRoleAccessNote();

          $('#userSignature').change(function (e) {
               const file = this.files[0];
               const fileType = file['type'];
               const validImageTypes = ['image/jpg', 'image/jpeg', 'image/png'];
               if (!validImageTypes.includes(fileType)) {
                    $('#userSignature').val('');
                    alert("<?= _translate("Invalid file type. Please upload correct image format like JPG or JPEG or PNG", true); ?>");
                    return false;
               }
          });

          $("#stateId").select2({
               placeholder: '<?php echo _translate("Select Province", true); ?>',
               allowClear: true,
               width: '100%'
          });

          $("#districtId").select2({
               placeholder: '<?php echo _translate("Select District", true); ?>',
               allowClear: true,
               width: '100%'
          });

          $("#role").select2({
               placeholder: '<?php echo _translate("Select Role", true); ?>',
               allowClear: true,
               width: '100%'
          });

          $("#testingLabId").select2({
               placeholder: '<?php echo _translate("Select Testing Lab", true); ?>',
               allowClear: true,
               width: '100%'
          });

          $("#stateId").change(function () {
               if ($(this).val() == 'other') {
                    $('#provinceNew').show();
               } else {
                    $('#provinceNew').hide();
                    $('#state').val($("#stateId option:selected").text());
               }
               $.blockUI();
               var pName = $(this).val();
               if ($.trim(pName) != '') {
                    $.post("/internal/site-options", {
                         pName: pName,
                    },
                         function (data) {
                              if (data != "") {
                                   details = data.split("###");
                                   $("#districtId").html(details[1]);
                                   $("#districtId").append('<option value="other"><?php echo _jsTranslate("Other"); ?></option>');
                              }
                         });
               }
               $.unblockUI();
          });
     });
     pwdflag = true;

     function hideAdvanceSearch() {
          $('#advanceFilter').toggle();
     }

     function getFacilitiesToMap() {
          $.blockUI({
               message: '<h3><?= _translate("Trying to get mapped facilities", true); ?> <br><?php echo _translate("Please wait", true); ?>...</h3>'
          });
          $.post("get-facilities-helper.php", {
               provinceId: $('#stateId').val(),
               districtId: $('#districtId').val(),
               selectedFacility: '<?php echo _jsStringEscape($facilityMap); ?>'
          },
               function (toAppend) {
                    if (toAppend != "" && toAppend != null && toAppend != undefined) {
                         $('#search').html(toAppend)
                         setTimeout(function () {
                              $("#search_rightSelected").trigger('click');
                         }, 10);
                         var count = $('#search option').length;
                         $("#unselectedCount").html(count);

                    } else {
                         $('#search').html("");
                         //alert("<?= _translate("No facilities found for the selected facility type. Please add a new facility or edit an existing facility.", true); ?>");
                         $("#unselectedCount").html(0);
                    }
                    $.unblockUI();
               });
     }

     function validateNow() {
          $("#search").val(""); // THIS IS IMPORTANT. TO REDUCE NUMBER OF PHP VARIABLES
          var selVal = [];
          $('#search_to option').each(function (i, selected) {
               selVal[i] = $(selected).val();
          });
          const sqids = new Sqids()
          $("#selectedFacility").val(sqids.encode(selVal));

          flag = deforayValidator.init({
               formId: 'userEditForm'
          });

          if (flag) {
               if ($('.ppwd').val() != '') {
                    pwdflag = checkPasswordLength();
               }
               if (pwdflag) {
                    $.blockUI();
                    document.getElementById('userEditForm').submit();
               }
          }
     }

     function checkPasswordLength() {
          var pwd = $('#confirmPassword').val();
          var regex = /^(?=.*[0-9])(?=.*[a-zA-Z])([a-zA-Z0-9!@#\$%\^\&*\)\(+=. _-]+){8,}$/;
          if (regex.test(pwd) == false) {
               alert("<?= _jsTranslate("Password must be at least 8 characters long and must include AT LEAST one number, one alphabet and may have special characters.") ?>");
               $('.ppwd').focus();
          }
          return regex.test(pwd);
     }

     function getProvinceDistricts() {
          $.blockUI();
          var pName = $("#province").val();
          if (pName != '') {
               $.post("/internal/site-options", {
                    pName: pName,
                    fType: $("#facilityType").val(),
                    comingFromUser: 'yes'
               },
                    function (data) {
                         if (data != "") {
                              details = data.split("###");
                              $("#district").html(details[1]);
                              $("#search").html(details[0]);
                         }
                    });
          }
          $.unblockUI();
     }

     function getFacilities() {
          $.blockUI();
          var dName = $("#district").val();
          if (dName != '') {
               $.post("/internal/site-options", {
                    dName: dName,
                    fType: $("#facilityType").val(),
                    comingFromUser: 'yes'
               },
                    function (data) {
                         if (data != "") {
                              details = data.split("###");
                              $("#search").html(details[0]);
                         }
                    });
          }
          $.unblockUI();
     }

     function getFacility() {
          $.blockUI();
          var pName = $("#province").val();
          var dName = $("#district").val();
          var fType = $("#facilityType").val();
          if (dName != '') {
               getFacilities();
          } else if (pName != '') {
               getProvinceDistricts();
          } else if (fType != '') {
               $.post("/internal/site-options", {
                    fType: fType,
                    comingFromUser: 'yes'
               },
                    function (data) {
                         $("#search").html(data);
                    });
          }
          $.unblockUI();
     }

     function generateToken(id) {
          $.post("/includes/generate-auth-token.php", {
               s: 8
          },
               function (data) {
                    if (data != "") {
                         $("#" + id).val(data);
                    }
               });
     }

     async function passwordType() {
          document.getElementById('password').type = "text";
          document.getElementById('confirmPassword').type = "text";
          const data = await $.post("/includes/generate-password.php", {
               size: 32
          });
          $("#password").val(data);
          $("#confirmPassword").val(data);
          try {
               const success = await Utilities.copyToClipboard(data);
               if (success) {
                    toast.success("<?= _translate("Password generated and copied to clipboard", true); ?>");
               } else {
                    console.log('Failed to copy text');
               }
          } catch (error) {
               console.log(error);
          }
     }
</script>
<?php
$pageLibraries = ['sqids'];
include APPLICATION_PATH . '/footer.php';
