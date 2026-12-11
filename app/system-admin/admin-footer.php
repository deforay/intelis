<footer class="main-footer">
  <?php
  /** @var \App\Services\CommonService $commonServiceForFooter */
  $commonServiceForFooter = \App\Registries\ContainerRegistry::get(\App\Services\CommonService::class);
  $commitShaShort = $commonServiceForFooter->getCommitShaShort();
  ?>
  <span class="pull-right">
    v <?php echo VERSION; ?><?php if ($commitShaShort): ?> <small class="text-muted">(<?= htmlspecialchars($commitShaShort, ENT_QUOTES, 'UTF-8'); ?>)</small><?php endif; ?>
  </span>
</footer>
</div>
<!-- ./wrapper -->



<!-- Resolve conflict in jQuery UI tooltip with Bootstrap tooltip -->
<script type="text/javascript" src="<?= _asset('/assets/js/jquery-ui-timepicker-addon.js') ?>"></script>

<script type="text/javascript" src="<?= _asset('/assets/js/select2.min.js') ?>"></script>
<!-- Bootstrap 3.3.6 -->
<script type="text/javascript" src="<?= _asset('/assets/js/bootstrap.min.js') ?>"></script>
<!-- DataTables -->
<script type="text/javascript" src="<?= _asset('/assets/plugins/datatables/jquery.dataTables.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.min.js') ?>"></script>

<!-- AdminLTE App -->
<script type="text/javascript" src="<?= _asset('/assets/js/app.min.js') ?>"></script>

<script type="text/javascript" src="<?= _asset('/assets/js/jquery.maskedinput.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/jquery.blockUI.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<?php require_once(WEB_ROOT . '/assets/js/main.js.php'); ?>
<script type="text/javascript">
  $(document).ready(function() {
    <?php
    if (isset($_SESSION['_systemAdmin']['alertMsg']) && trim((string) $_SESSION['_systemAdmin']['alertMsg']) !== "") {
    ?>
      alert(<?= json_encode((string) $_SESSION['_systemAdmin']['alertMsg'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>);
    <?php
      unset($_SESSION['_systemAdmin']['alertMsg']);
    }
    ?>
  });
  str = $(location).attr('pathname');
  splitsUrl = str.substr(str.lastIndexOf('/') + 1);
  if (splitsUrl == 'index.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".systemConfigmenu").addClass('active');
  } else if (splitsUrl == 'instance-index.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".instanceOverviewMenu").addClass('active');
  } else if (splitsUrl == 'api-stats.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".apiStatsMenu").addClass('active');
  } else if (splitsUrl == 'user-login-index.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".userLoginMenu").addClass('active');
  } else if (splitsUrl == 'log-files.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".logFileMenu").addClass('active');
  } else if (splitsUrl == 'reset-password.php') {
    $(".treeview").addClass('active');
    $(".allMenu").removeClass('active');
    $(".resetPasswordMenu").addClass('active');
  } else {
    $(".allMenu").removeClass('active');
    $(".dashboardMenu").addClass('active');
  }
</script>
</body>

</html>