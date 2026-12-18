<?php

// Each redirect ends the page: rendering on would clear the message the next page shows.
if (!empty($_SESSION['_systemAdmin']['userId'])) {
    header("Location:/system-admin/edit-config/index.php");
    return;
}
$adminCount = $db->rawQuery("SELECT * FROM system_admin as ud");
if (count($adminCount) == 0) {
    header("Location:/system-admin/setup/index.php");
    return;
}


function bgGradient($baseColor): string
{
    if ($baseColor === 'red') {
        // Two shades of red
        $color1 = '#FF5733';
        $color2 = '#C70039';
    } elseif ($baseColor === 'blue') {
        // Two shades of blue
        $color1 = '#3B98E5';
        $color2 = '#1F618D';
    } else {
        // Default gradient if no matching color is provided
        $color1 = '#1F618D';
        $color2 = '#3B98E5';
    }

    return "linear-gradient(to right, $color1, $color2)";
}

$bgColor = $general->isSTSInstance() ? 'red' : 'blue';

?>
<!DOCTYPE html>
<html lang="<?= $_SESSION['APP_LOCALE'] ?? 'en_US'; ?>">

<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title>InteLIS | <?php echo _translate("Viral Load LIS"); ?> | <?php echo _translate("Admin Login"); ?></title>
    <!-- Tell the browser to be responsive to screen width -->
    <meta content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no" name="viewport">
    <!-- Bootstrap 3.3.6 -->
    <link rel="stylesheet" href="<?= _asset('/assets/css/fonts.css') ?>">
    <link rel="stylesheet" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">

    <!-- Theme style -->
    <link rel="stylesheet" href="<?= _asset('/assets/css/AdminLTE.min.css') ?>">
    <link href="<?= _asset('/assets/css/deforayModal.css') ?>" rel="stylesheet" />
    <!-- iCheck -->

    <link rel="stylesheet" href="<?= _asset('/assets/css/font-awesome.min.css') ?>">

    <style>
        body {
            background:
                <?= bgGradient($bgColor); ?>
                !important;
        }
    </style>

    <script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
</head>

<body class="">
    <div class="container-fluid">
        <div id="loginbox" style="margin-top:20px;margin-bottom:70px;float:right;margin-right:10px;"
            class="mainbox col-md-3 col-sm-8 ">
            <div class="panel panel-default" style="opacity: 0.93;">
                <div class="panel-heading">
                    <div class="panel-title"><?php echo _translate("System Administrator"); ?></div>
                </div>

                <div style="padding-top:10px;" class="panel-body">
                    <div style="display:none" id="login-alert" class="alert alert-danger col-sm-12"></div>
                    <form id="loginForm" name="loginForm" class="form-horizontal" method="post"
                        action="admin-login-process.php" onsubmit="validateNow();return false;">
                        <?php \App\Services\SecurityService::generateCSRF(); ?>
                        <input type="hidden" name="csrf_token"
                            value="<?= _escapeRequestValue($_SESSION['csrf_token']); ?>" />
                        <div style="margin-bottom: 5px" class="input-group">
                            <span class="input-group-addon"><em class="fa-solid fa-user"></em></span>
                            <input id="login-username" type="text" class="form-control isRequired" name="username"
                                value="" placeholder="<?php echo _htmlTranslate('User Name'); ?>"
                                title="<?php echo _htmlTranslate('Enter the user name'); ?>">
                        </div>
                        <div style="margin-bottom: 5px" class="input-group">
                            <span class="input-group-addon"><em class="fa-solid fa-lock"></em></span>
                            <input id="login-password" type="password" class="form-control isRequired" name="password"
                                placeholder="<?php echo _htmlTranslate('Password'); ?>"
                                title="<?php echo _htmlTranslate('Enter the password'); ?>">
                        </div>
                        <div style="margin-top:10px" class="form-group">
                            <!-- Button -->
                            <div class="col-sm-12 controls">
                                <button class="btn btn-lg btn-success btn-block"
                                    onclick="validateNow();return false;"><?php echo _translate("Login"); ?></button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <script src="<?= _asset('/assets/js/deforayValidation.js') ?>"></script>
    <script src="<?= _asset('/assets/js/jquery.blockUI.js') ?>"></script>
    <script type="text/javascript">
        $.blockUI.defaults.message = '<h3><?= _jsTranslate("Please wait..."); ?></h3>';
    </script>
    <script type="text/javascript">
        function validateNow() {
            flag = deforayValidator.init({
                formId: 'loginForm'
            });

            if (flag) {
                document.getElementById('loginForm').submit();
            }
        }
        $(document).ready(function () {
            <?php
            if (isset($_SESSION['_systemAdmin']['alertMsg']) && trim((string) $_SESSION['_systemAdmin']['alertMsg']) !== "") {
                ?>
                alert(<?= json_encode((string) $_SESSION['_systemAdmin']['alertMsg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>);
                <?php
                unset($_SESSION['_systemAdmin']['alertMsg']);
            }
            ?>
        });
    </script>
</body>

</html>