<?php

use App\Services\TestsService;
use App\Services\CommonService;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var SystemService $systemService */
$systemService = ContainerRegistry::get(SystemService::class);


if ($db->isConnected() === false) {
  throw new SystemException("Database connection failed. Please check your database settings", 500);
}

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$serverSettings = $systemService->getServerSettings();
$folderPermissions = $systemService->checkFolderPermissions();

// Get locale directory list
$localeLists = $general->getLocaleList(0);

$formQuery = "SELECT * FROM s_available_country_forms ORDER by form_name ASC";
$formResult = $db->query($formQuery);

$globalConfig = $general->getGlobalConfig();

$db->whereEq('role_id', 1);
$count = $db->getValue("user_details", "count(*)");
if ($count != 0) {
  header("Location:/login/login.php");
  exit;
}

$shortName = _translate('Lab Sample Management System');

if ($general->isSTSInstance()) {
  $shortName = 'Sample Tracking';
  $systemDisplayName = "Sample Tracking System";
  $path = '/assets/img/remote-bg.jpg';
} else {
  $path = '/assets/img/bg.jpg';
}

$testName = TestsService::getTestTypes();

// Connected already, as by sts-setup on the command line before the web setup:
// no setup key is asked for, while the STS URL stays the one the token is for.
$connection = ContainerRegistry::get(LabConnectService::class)->connectedLab();
$connectedLab = $connection === null ? null : ($connection['labName'] ?? (string) $connection['labId']);

?>
<!DOCTYPE html>
<html lang="<?= $_SESSION['APP_LOCALE'] ?? 'en_US'; ?>">

<head>
  <meta charset="utf-8">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <title><?= _translate("SYSTEM SETUP"); ?> | VLSM</title>
  <!-- Tell the browser to be responsive to screen width -->
  <meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">
  <meta name="viewport" content="width=1024">

  <?php
  $iconType = !empty($_SESSION['instance']['type']) && $general->isSTSInstance() ? 'sts' : 'lis';
  ?>

  <link rel="apple-touch-icon" sizes="180x180" href="/assets/<?= $iconType; ?>-icons/apple-touch-icon.png">
  <link rel="icon" type="image/png" sizes="32x32" href="/assets/<?= $iconType; ?>-icons/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="/assets/<?= $iconType; ?>-icons/favicon-16x16.png">
  <link rel="manifest" href="/assets/<?= $iconType; ?>-icons/site.webmanifest">


  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/fonts.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui.min.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery-ui-timepicker-addon.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/AdminLTE.min.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/skins/_all-skins.min.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/select2.min.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/deforayModal.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/jquery.fastconfirm.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/components-rounded.min.css') ?>">
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/select2.live.min.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css"
    href="<?= _asset('/assets/css/style.css') ?>" />
  <link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/selectize.css') ?>" />

  <script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
  <script type="text/javascript" src="<?= _asset('/assets/js/jquery-ui.min.js') ?>"></script>
  <script type="text/javascript"
    src="<?= _asset('/assets/js/utils.js') ?>"></script>

  <!-- iCheck -->
  <style>
    /* The stars stand for a saved password: as dark as a filled-in field. */
    #dbPassword.saved::placeholder {
      color: #555;
      opacity: 1;
    }

    body {
      background: #F6F6F6;
      background: #000;

      background: url("<?php echo $path; ?>") center;
      background-size: cover;
      background-repeat: no-repeat;
    }

    a {
      cursor: pointer;
    }

    * {
      box-sizing: border-box;
    }

    body {
      background-color: #f1f1f1;
    }

    .stepwizard-step p {
      margin-top: 0px;
      color: #666;
    }

    .stepwizard-row {
      display: table-row;
    }

    .stepwizard {
      display: table;
      width: 100%;
      position: relative;
    }


    .stepwizard .btn.disabled,
    .stepwizard .btn[disabled],
    .stepwizard fieldset[disabled] .btn {
      opacity: 1 !important;
      color: #bbb;
    }

    .stepwizard-row:before {
      top: 20px;
      bottom: 0;
      position: absolute;
      content: " ";
      width: 100%;
      height: 1px;
      background-color: #ccc;
      z-index: 0;
    }

    .stepwizard-step {
      display: table-cell;
      text-align: center;
      position: relative;
    }

    .stepwizard-step a {
      font-weight: bold;
      font-size: 1.1em;
    }

    .btn-circle {
      width: 40px;
      height: 40px;
      text-align: center;
      padding: 10px 0;
      font-size: 12px;
      line-height: 1.428571429;
      border-radius: 15px;
    }

    .btn-success {
      color: #fff;
    }
  </style>

</head>

<body class="">

  <div class="container-fluid">

    <div id="loginbox" style="margin-top:80px;float:left;" class="mainbox col-md-6 col-sm-8 ">
      <div class="panel panel-default" style="opacity: 0.98;">

        <div style="padding-top:10px;" class="panel-body">
          <div class="container" style="width:100%;">

            <table aria-describedby="table" class="table table-striped" aria-hidden="true" style="width:100%">
              <ta>
                <tr>
                  <th scope="col" colspan="5">
                    <h3><?= _translate("Server Settings"); ?></h3>
                  </th>
                </tr>
                <tr>
                  <th scope="col"><?= _translate("Memory Limit"); ?></th>
                  <td>
                    <?php echo $serverSettings['memory_limit']; ?>
                  </td>
                  <th scope="col"><?= _translate("Maximum Upload Filesize"); ?></th>
                  <td><?php echo $serverSettings['upload_max_filesize']; ?></td>
                </tr>
                <tr>
                  <th scope="col"><?= _translate("Maximum POST size"); ?></th>
                  <td><?php echo $serverSettings['post_max_size']; ?></td>
                  <th scope="col"><?= _translate("Maximum Time of Execution"); ?></th>
                  <td><?php echo $serverSettings['max_execution_time']; ?></td>
                </tr>
            </table>
            <br><br>
            <table aria-describedby="table" class="table table-striped" aria-hidden="true" style="width:100%">
              <tr>
                <th scope="col" colspan="5">
                  <h3><?= _translate("Folder Permissions"); ?></h3>
                </th>
              </tr>
              <tr>
                <th scope="col"><?= _translate("Folder"); ?></th>
                <th scope="col"><?= _translate("Exists?"); ?></th>
                <th scope="col"><?= _translate("Readable? / Writeable?"); ?></th>
              </tr>
              <tr>
                <td><?php echo CACHE_PATH; ?></td>
                <td>
                  <?php
                  echo ($folderPermissions['CACHE_PATH']['exists'] == 1) ? "Yes" : "No";
                  ?>
                </td>
                <td><?php echo ($folderPermissions['CACHE_PATH']['readable'] == 1) ? "Yes" : "No"; ?>
                  <?php echo ($folderPermissions['CACHE_PATH']['writable'] == 1) ? " / Yes" : " / No"; ?>
                </td>
              </tr>
              <tr>
                <td><?php echo UPLOAD_PATH; ?></td>
                <td>
                  <?php
                  echo ($folderPermissions['UPLOAD_PATH']['exists'] == 1) ? "Yes" : "No";
                  ?>
                </td>
                <td><?php echo ($folderPermissions['UPLOAD_PATH']['readable'] == 1) ? "Yes" : "No"; ?>
                  <?php echo ($folderPermissions['UPLOAD_PATH']['writable'] == 1) ? " / Yes" : " / No"; ?>
                </td>
              </tr>
              <tr>
                <td><?php echo TEMP_PATH; ?></td>
                <td>
                  <?php
                  echo ($folderPermissions['TEMP_PATH']['exists'] == 1) ? "Yes" : "No";
                  ?>
                </td>
                <td><?php echo ($folderPermissions['TEMP_PATH']['readable'] == 1) ? "Yes" : "No"; ?>
                  <?php echo ($folderPermissions['TEMP_PATH']['writable'] == 1) ? " / Yes" : " / No"; ?>
                </td>
              </tr>
              <tr>
                <td><?php echo LOG_PATH; ?></td>
                <td>
                  <?php
                  echo ($folderPermissions['LOG_PATH']['exists'] == 1) ? "Yes" : "No";
                  ?>
                </td>
                <td><?php echo ($folderPermissions['LOG_PATH']['readable'] == 1) ? "Yes" : "No"; ?>
                  <?php echo ($folderPermissions['LOG_PATH']['writable'] == 1) ? " / Yes" : " / No"; ?>
                </td>
              </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>


    <div style="margin-top:80px;float:right;" class="mainbox col-md-6 col-sm-8 ">
      <div class="panel panel-default" style="opacity: 0.98;">

        <div style="padding-top:10px;" class="panel-body">

          <div class="container" style="width:100%;">
            <div class="stepwizard">
              <div class="stepwizard-row setup-panel">
                <div class="stepwizard-step col-xs-4">
                  <a href="#step-1" type="button" class="btn btn-success btn-circle">1</a>
                  <p><span><?= _translate("Database Setup"); ?></span></p>
                </div>
                <div class="stepwizard-step col-xs-4">
                  <a href="#step-2" type="button" class="btn btn-default btn-circle" disabled="disabled">2</a>
                  <p><span><?= _translate("Instance Setup"); ?></span></p>
                </div>
                <div class="stepwizard-step col-xs-4">
                  <a href="#step-3" type="button" class="btn btn-default btn-circle" disabled="disabled">3</a>
                  <p><span><?= _translate("Admin Setup"); ?></span></p>
                </div>
              </div>
            </div>

            <form id="registerForm" name="registerForm" method="post" action="/setup/register-process.php"
              onsubmit="validateNow();return false;">
              <div class="panel panel-primary setup-content" id="step-1">
                <div class="panel-heading">
                  <h3 class="panel-title"><?= _translate("Database Setup"); ?></h3>
                </div>
                <div class="panel-body">
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-server"></em></span>
                    <input id="dbHostName" type="text" class="form-control" name="dbHostName"
                      placeholder="<?= _htmlTranslate("Enter database host name"); ?>"
                      title="<?= _htmlTranslate("Enter database host name"); ?>"
                      value="<?= SYSTEM_CONFIG['database']['host'] ?? ''; ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-user"></em></span>
                    <input id="dbUserName" type="text" class="form-control" name="dbUserName"
                      placeholder="<?= _htmlTranslate("Enter database user name"); ?>"
                      title="<?= _htmlTranslate("Enter database user name"); ?>"
                      value="<?= SYSTEM_CONFIG['database']['username'] ?? ''; ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-key"></em></span>
                    <?php // Anyone on the network can open this page: it never holds the saved password. ?>
                    <input id="dbPassword" type="password" name="dbPassword"
                      class="form-control<?= empty(SYSTEM_CONFIG['database']['password']) ? '' : ' saved'; ?>"
                      autocomplete="new-password"
                      placeholder="<?= empty(SYSTEM_CONFIG['database']['password'])
                        ? _htmlTranslate("Enter database password") : '********'; ?>"
                      title="<?= empty(SYSTEM_CONFIG['database']['password'])
                        ? _htmlTranslate("Enter database password")
                        : _htmlTranslate("Password already saved. Leave empty to keep it."); ?>">
                    <span class="input-group-btn">
                      <button class="btn btn-default" type="button" id="showDbPassword" aria-pressed="false" disabled
                        aria-label="<?= _htmlTranslate("Show the password typed"); ?>"
                        title="<?= _htmlTranslate("Show the password typed"); ?>"><em class="fa-solid fa-eye"></em></button>
                    </span>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-database"></em></span>
                    <input id="dbName" type="text" class="form-control" name="dbName"
                      placeholder="<?= _htmlTranslate("Enter database name"); ?>"
                      title="<?= _htmlTranslate("Enter database name"); ?>"
                      value="<?= SYSTEM_CONFIG['database']['db'] ?? ''; ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-network-wired"
                        style="font-size:12px;"></em></span>
                    <input id="dbPort" type="text" class="form-control" name="dbPort"
                      placeholder="<?= _htmlTranslate("Enter database port"); ?>"
                      title="<?= _htmlTranslate("Enter database port"); ?>"
                      value="<?= SYSTEM_CONFIG['database']['port'] ?? ''; ?>">
                  </div>
                  <button class="btn btn-primary nextBtn pull-right" type="button"><?= _translate("Next"); ?></button>
                </div>
              </div>

              <div class="panel panel-primary setup-content" id="step-2">
                <div class="panel-heading">
                  <h3 class="panel-title"><?= _translate("Instance Setup"); ?></h3>
                </div>
                <div class="panel-body">
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-circle-nodes"></em></span>
                    <select name="instanceType" id="instanceType" title="<?= _htmlTranslate("Select the user type"); ?>"
                      class="form-control" onchange="changeLabType(this.value);" style=" background: aliceblue; ">
                      <option value=""><?= _translate("-- Select Instance Type --"); ?></option>
                      <option value="lismode" selected="selected"><?= _translate("LIS with Remote Ordering Enabled"); ?>
                      </option>
                      <option value="stsmode"><?= _translate("Sample Tracking System(STS)"); ?></option>
                      <option value="standalone"><?= _translate("Standalone (no Remote Ordering)"); ?></option>
                    </select>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group lis">
                    <span class="input-group-addon"><em class="fa-solid fa-link"></em></span>
                    <div class="input-group">
                      <input id="remoteURL" type="text" class="form-control lis-input" name="remoteURL"
                        value="<?= $general->getRemoteUrl(); ?>" placeholder="<?= _htmlTranslate("STS URL"); ?>"
                        title="<?= _htmlTranslate("Enter the STS URL"); ?>" onchange="checkSTSUrl(this.value);"
                        value="<?= $general->getRemoteURL() ?? ''; ?>">
                    </div>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group lis">
                    <span class="input-group-addon"><em class="fa-solid fa-key"></em></span>
                    <input id="setupKey" type="text" class="form-control" name="setupKey" autocomplete="off"
                      inputmode="numeric" placeholder="<?= _htmlTranslate("Setup key, from your STS admin"); ?>"
                      title="<?= _htmlTranslate("Enter the setup key your STS admin gave you"); ?>">
                    <span class="input-group-btn">
                      <button class="btn btn-default" type="button" id="connectStsButton"
                        onclick="connectSts();return false;"><?= _translate("Connect"); ?></button>
                    </span>
                  </div>
                  <p class="lis text-success" id="stsConnected" style="display:none;"></p>
                  <p class="lis" id="retryMetadataRow" style="display:none;">
                    <button class="btn btn-default" type="button" onclick="retryMetadata();return false;">
                      <?= _translate("Download the STS lists again"); ?></button>
                  </p>
                  <div style="margin-bottom: 5px; display:none;" class="input-group lis-picker">
                    <span class="input-group-addon"><em class="fa-solid fa-flask-vial"></em></span>
                    <select class="form-control select2" id="testingLab" name="testingLab"
                      title="<?php echo _htmlTranslate('Select Testing Lab'); ?>">
                      <?php // getTestingLabs() fills it once the STS lists have downloaded. ?>
                    </select>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-flask"></em></span>
                    <select class="" name="enabledModules[]" id="enabledModules"
                      title="<?php echo _htmlTranslate('Select the tests'); ?>" multiple="multiple">
                      <option value=""><?= _translate("-- Choose Modules to Enable --"); ?></option>
                      <?php foreach ($testName as $key => $val) {
                        ?>
                        <option value="<?= _escapeRequestValue($key); ?>"><?= $val['testName']; ?></option>
                        <?php
                      } ?>
                    </select>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-flag"></em></span>
                    <select class="form-control isRequired readPage select2" name="vl_form" id="vl_form"
                      title="<?php echo _htmlTranslate('Select the country of installation'); ?>">
                      <option value=""></option>
                      <?php
                      foreach ($formResult as $val) {
                        ?>
                        <option value="<?= _escapeRequestValue($val['vlsm_country_id']); ?>" <?php echo ($val['vlsm_country_id'] == $globalConfig['vl_form']) ? "selected='selected'" : "" ?>>
                          <?php echo $val['form_name']; ?>
                        </option>
                        <?php
                      }
                      ?>
                    </select>
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-clock"></em></span>
                    <select class="form-control readPage select2 isRequired" id="default_time_zone"
                      name="default_time_zone" placeholder="<?php echo _htmlTranslate('Timezone'); ?>"
                      title="<?php echo _htmlTranslate('Select Timezone'); ?>">
                      <option value=""></option>
                      <?php

                      $timezone_identifiers = DateTimeZone::listIdentifiers();
                      //$systemTimezone = $systemService->getTimezone();
                      
                      foreach ($timezone_identifiers as $value) {
                        ?>
                        <option value='<?= _escapeRequestValue($value); ?>'> <?= $value; ?></option>;
                        <?php
                      }
                      ?>
                    </select>
                  </div>

                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-language"></em></span>
                    <select class="form-control isRequired readPage" name="app_locale" id="app_locale"
                      title="<?php echo _htmlTranslate('Select the System Locale'); ?>">
                      <option value=""><?= _translate("-- Choose System Language --"); ?></option>
                      <?php foreach ($localeLists as $locale => $localeName) { ?>
                        <option value="<?= _escapeRequestValue($locale); ?>" <?php echo (isset($globalConfig['app_locale']) && $globalConfig['app_locale'] == $locale) ? 'selected="selected"' : ''; ?>><?= $localeName; ?>
                        </option>
                      <?php } ?>
                    </select>
                  </div>
                  <button class="btn btn-primary nextBtn pull-right" type="button"><?= _translate("Next"); ?></button>
                </div>
              </div>

              <div class="panel panel-primary setup-content" id="step-3">
                <div class="panel-heading">
                  <h3 class="panel-title"><?= _translate("Admin Setup"); ?></h3>
                </div>
                <div class="panel-body">
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-envelope"></em></span>
                    <input id="login-email" type="text" class="form-control isRequired" name="email" value=""
                      placeholder="<?= _htmlTranslate("Email ID"); ?>" title="<?= _htmlTranslate("Enter your email address"); ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-user"></em></span>
                    <input id="login-username" type="text" class="form-control isRequired" name="userName" value=""
                      placeholder="<?= _htmlTranslate("Full Name"); ?>" title="<?= _htmlTranslate("Enter your name"); ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-right-to-bracket"></em></span>
                    <input id="login-id" type="text" class="form-control isRequired" name="loginId" value=""
                      placeholder="<?= _htmlTranslate("Login ID"); ?>" title="<?= _htmlTranslate("Enter your login ID"); ?>">
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-lock"></em></span>
                    <input type="password" class="form-control ppwd isRequired" id="password" name="password"
                      placeholder="<?= _htmlTranslate("Password"); ?>" title="<?= _htmlTranslate("Enter your password"); ?>" />
                  </div>
                  <div style="margin-bottom: 5px" class="input-group">
                    <span class="input-group-addon"><em class="fa-solid fa-lock"></em></span>
                    <input type="password" class="form-control cpwd confirmPassword" id="confirmPassword"
                      name="password" placeholder="<?= _htmlTranslate("Confirm Password"); ?>" title="" />
                  </div>
                  <button class="btn btn-success pull-right" type="submit"><?= _translate("Finish"); ?></button>

                </div>
              </div>


            </form>
          </div>


        </div>

      </div>
    </div>


    <script src="<?= _asset('/assets/js/jquery.blockUI.js') ?>"></script>
    <script type="text/javascript" src="<?= _asset('/assets/js/select2.min.js') ?>"></script>
    <script type="text/javascript" src="<?= _asset('/assets/js/selectize.js') ?>"></script>

    <?php require_once(WEB_ROOT . '/assets/js/main.js.php'); ?>

    <script type="text/javascript">
      let pwdflag = true;

      function validateNow() {
        flag = deforayValidator.init({
          formId: 'registerForm'
        });

        if (flag) {
          if ($('.ppwd').val() != '') {
            pwdflag = checkPasswordLength();
          }
          if (pwdflag) {
            $.blockUI();
            document.getElementById('registerForm').submit();
          }
        }
      }

      function checkPasswordLength() {
        let pwd = $('#confirmPassword').val();
        let regex = /^(?=.*[0-9])(?=.*[a-zA-Z])([a-zA-Z0-9!@#\$%\^\&*\)\(+=. _-]+){8,}$/;
        if (regex.test(pwd) == false) {
          alert("<?= _jsTranslate("Password must be at least 8 characters long and must include AT LEAST one number, one alphabet and may have special characters.") ?>");
          $('.ppwd').focus();
        }
        return regex.test(pwd);
      }

      function checkSTSUrl(url) {
        // A new address is not yet the connected STS: nothing of that connection shows.
        $('#stsConnected, #retryMetadataRow, .lis-picker').hide();
        $('#setupKey').closest('.input-group').show();
        if (url == '') {
          return false;
        }
        $.post("/setup/check-sts-url.php", {
          remoteURL: url,
        },
          function (data) {
            if (data == 0 || data == '0' || data == 'false') {
              alert("<?= _translate("This STS URL appears to be invalid. Please check and enter a valid STS URL.", true); ?>");
              $('#remoteURL').focus();
              return false;
            }
            showStsConnection();
          });
      }

      function changeLabType(value) {
        if (value == '') {
          return false;
        }
        if (value == 'stsmode' || value == 'standalone') {
          $('.lis, .lis-picker').hide();
          $('.lis-input').removeClass('isRequired');
        } else if (value == 'lismode') {
          $('.lis').show();
          $('#stsConnected').hide();
          $('.lis-input').addClass('isRequired');
          showStsConnection();
        } else {
          $('.lis, .sts').addClass('hide');
          $('.lis-input,sts-input').removeClass('isRequired');
          $('.lis-input,sts-input').val('').trigger('change');
        }
      }

      // The lab this LIS is connected as, and the STS its token is for.
      var connectedLab = <?= json_encode($connectedLab, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
      var connectedStsUrl = <?= json_encode((string) $general->getRemoteUrl(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

      // One STS, however its address is typed. As on the server, an STS is
      // its scheme, host and port: case, a default port and a path do not count.
      function sameStsUrl(a, b) {
        function key(url) {
          url = String(url).trim();
          if (url === '') {
            return '';
          }
          if (!/^(?:f|ht)tps?:\/\//i.test(url)) {
            url = 'https://' + url;
          }
          try {
            return new URL(url).origin;
          } catch (e) {
            return '';
          }
        }
        return key(a) !== '' && key(a) == key(b);
      }

      // A connection holds for its own STS only: any other address needs a key.
      function showStsConnection() {
        if (connectedLab !== null && sameStsUrl($('#remoteURL').val(), connectedStsUrl)) {
          $('.lis-picker').hide();
          // Whether the lists came down is not known here: downloading again does no harm.
          $('#retryMetadataRow').show();
          $('#setupKey').closest('.input-group').hide();
          $('#stsConnected').text("<?= _jsTranslate("Connected to the STS as lab:"); ?> " + connectedLab).show();
        } else {
          $('#stsConnected').hide();
          probeSts();
        }
      }
      var setupCsrfToken = <?= json_encode((string) ($_SESSION['csrf_token'] ?? ''), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

      // Wrong database details would stop every page once saved.
      function checkDatabase(onOk) {
        $.blockUI();
        $.ajax({
          url: "/setup/check-database.php",
          method: 'POST',
          dataType: 'json',
          data: $('#step-1 :input').serialize(),
          headers: {'X-CSRF-Token': setupCsrfToken}
        }).done(function (data) {
          $.unblockUI();
          if (data.result == 'ok') {
            onOk();
            return;
          }
          alert(data.message);
          $(data.result == 'refused' || data.result == 'password-needed' ? '#dbPassword' : '#dbHostName').focus();
        }).fail(function () {
          $.unblockUI();
          alert("<?= _jsTranslate("Could not check the database details. Reload the page and try again."); ?>");
        });
      }

      // The setup key names the lab. An STS older than setup keys does not
      // know them, and then the lab is picked from the STS's list instead.
      function connectSts() {
        if ($('#remoteURL').val() == '' || $('#setupKey').val() == '') {
          alert("<?= _jsTranslate("Enter the STS URL and the setup key."); ?>");
          return false;
        }
        $.blockUI();
        $.ajax({
          url: "/setup/connect-sts.php",
          method: 'POST',
          dataType: 'json',
          data: {
            remoteURL: $('#remoteURL').val(),
            setupKey: $('#setupKey').val()
          },
          headers: {'X-CSRF-Token': setupCsrfToken}
        }).done(function (data) {
          if (data.result == 'connected') {
            connectedLab = data.labName;
            connectedStsUrl = $('#remoteURL').val();
            $('#stsConnected').text("<?= _jsTranslate("Connected to the STS as lab:"); ?> " + data.labName).show();
            $('#setupKey').val('').closest('.input-group').hide();
            downloadMetadata(null);
            return;
          }
          $.unblockUI();
          if (data.result == 'unsupported') {
            showLabPicker();
          } else if (data.result == 'refused') {
            alert("<?= _jsTranslate("This setup key is wrong, used or expired. Check it, or ask your STS admin for a new one."); ?>");
            $('#setupKey').focus();
          } else {
            alert("<?= _jsTranslate("Could not connect to the STS. Check the STS URL and try again."); ?>");
          }
        }).fail(function () {
          $.unblockUI();
          alert("<?= _jsTranslate("Could not connect to the STS. Check the STS URL and try again."); ?>");
        });
      }

      // An STS older than setup keys cannot make one: then the lab is picked
      // from its list, and no key is asked for.
      function probeSts() {
        // A new address starts over: the key, unless this STS turns out older.
        $('.lis-picker, #retryMetadataRow').hide();
        $('#setupKey').closest('.input-group').show();
        var probedUrl = $('#remoteURL').val();
        if ($('#instanceType').val() != 'lismode' || probedUrl == '') {
          return;
        }
        $.ajax({
          url: "/setup/connect-sts.php",
          method: 'POST',
          dataType: 'json',
          data: {remoteURL: $('#remoteURL').val()},
          headers: {'X-CSRF-Token': setupCsrfToken}
        }).done(function (data) {
          // An answer about an address since changed is no answer.
          if (probedUrl == $('#remoteURL').val() && data.result == 'unsupported') {
            showLabPicker();
          }
        });
      }

      // With the lab picker showing, the retry fills it too.
      function retryMetadata() {
        if ($('.lis-picker').is(':visible')) {
          getTestingLabs();
        } else {
          downloadMetadata(null);
        }
      }

      function showLabPicker() {
        $('#setupKey').closest('.input-group').hide();
        $('.lis-picker').show();
        $("#testingLab").select2();
        getTestingLabs();
      }

      // Downloads the STS's lists. With a lab picker to fill, onDone fills it.
      // A failed download can be run again: the saved connection still holds.
      function downloadMetadata(onDone) {
        $.blockUI();
        $('#retryMetadataRow').hide();
        $.post("/tasks/remote/sts-metadata-receiver.php", {
          remoteURL: $('#remoteURL').val()
        }).done(function () {
          if (onDone) {
            onDone();
          } else {
            // A connected lab: the way to download the lists again stays.
            $.unblockUI();
            $('#retryMetadataRow').show();
          }
        }).fail(function () {
          $.unblockUI();
          $('#retryMetadataRow').show();
          alert("<?= _jsTranslate("Could not download the lists from the STS. Check the network, then download them again."); ?>");
        });
      }

      function getTestingLabs() {

        if ($('#instanceType').val() == 'lismode' && $('#remoteURL').val() != "") {
          $.blockUI();
          downloadMetadata(function () {
            $.post("/setup/get-testing-lab-options.php",
              function (data) {
                if (data != 0) {
                  $("#testingLab").html(data);
                }
                $.unblockUI();
              });
          });
        }
      }

      $(document).ready(function () {

        $(".lis, .lis-picker").hide();

        changeLabType($('#instanceType').val());

        $('#login-id').on('input', function () {
          let val = $(this).val();
          val = val.toLowerCase(); // convert to lowercase
          val = val.replace(/\s+/g, ''); // remove all spaces
          val = val.replace(/[^a-z0-9_-]/g, ''); // allow only a-z, 0-9, _ and -
          $(this).val(val); // set sanitized value back
        });

        /** For Step form */
        var navListItems = $('div.setup-panel div a'),
          allWells = $('.setup-content'),
          allNextBtn = $('.nextBtn');

        allWells.hide();

        navListItems.click(function (e) {
          e.preventDefault();
          var $target = $($(this).attr('href')),
            $item = $(this);

          if (!$item.hasClass('disabled')) {
            navListItems.removeClass('btn-success').addClass('btn-default');
            $item.addClass('btn-success');
            allWells.hide();
            $target.show();
            $target.find('input:eq(0)').focus();
          }
        });

        allNextBtn.click(function () {
          var curStep = $(this).closest(".setup-content"),
            curStepBtn = curStep.attr("id"),
            nextStepWizard = $('div.setup-panel div a[href="#' + curStepBtn + '"]').parent().next().children("a"),
            curInputs = curStep.find("input[type='text'],input[type='url']"),
            isValid = true;

          $(".form-group").removeClass("has-error");
          for (var i = 0; i < curInputs.length; i++) {
            if (!curInputs[i].validity.valid) {
              isValid = false;
              $(curInputs[i]).closest(".form-group").addClass("has-error");
            }
          }

          if (!isValid) {
            return;
          }
          function goOn() {
            nextStepWizard.removeAttr('disabled').trigger('click');
          }
          if (curStepBtn === 'step-1') {
            checkDatabase(goOn);
          } else {
            goOn();
          }
        });

        // The stars stand for the saved password, which the page does not have.
        $('#dbPassword').on('input', function () {
          $('#showDbPassword').prop('disabled', this.value === '');
        });
        $('#showDbPassword').on('click', function () {
          var show = $('#dbPassword').attr('type') === 'password';
          $('#dbPassword').attr('type', show ? 'text' : 'password').focus();
          $(this).attr('aria-pressed', show ? 'true' : 'false')
            .find('em').toggleClass('fa-eye', !show).toggleClass('fa-eye-slash', show);
        });

        $('div.setup-panel div a.btn-success').trigger('click');

        /** Step form script end */
        <?php
        if (isset($_SESSION['alertMsg']) && trim((string) $_SESSION['alertMsg']) !== "") {
          ?>
          alert(<?= json_encode((string) $_SESSION['alertMsg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>);
          <?php
          $_SESSION['alertMsg'] = '';
          unset($_SESSION['alertMsg']);
        }
        ?>

        $('#vl_form').select2({
          placeholder: "<?= _translate("-- Choose Country of Installation --", true); ?>",
          width: '100%',
        });
        $('#default_time_zone').select2({
          placeholder: "<?= _translate("-- Select Timezone --", true); ?>",
          width: '100%',
        });
        $("#enabledModules").selectize({
          plugins: ["restore_on_backspace", "remove_button", "clear_button"],
        });
      });
    </script>
</body>

</html>