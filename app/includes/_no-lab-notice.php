<?php

// Included by footer.php on every page.
//
// An operator with no lab assigned sees no sample and saves nothing. Say why on
// every page, not only as "Could not save" when an add form fails.

use App\Services\CommonService;
use App\Registries\ContainerRegistry;

if (!ContainerRegistry::get(CommonService::class)->hasNoAssignedLab()) {
	return;
}
?>
<script type="text/javascript">
	$(function() {
		$('<div class="alert alert-warning no-lab-notice" role="alert" style="margin: 15px 15px 0;"></div>')
			.text(<?= json_encode(_translate('No testing lab is assigned to you. Ask an administrator to assign one.'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)
			.prependTo($('.content-wrapper').first());
	});
</script>
