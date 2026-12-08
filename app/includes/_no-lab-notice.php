<?php

// Included by footer.php on every page.
//
// An operator with no lab assigned sees no sample and saves nothing. Say why on
// every page, not only as "Could not save" when an add form fails.
//
// No "assign a lab" link: only cloud-LIS non-admins see this, and they can only
// give a user their own lab, which they do not have.

use App\Services\CommonService;
use App\Registries\ContainerRegistry;

if (!ContainerRegistry::get(CommonService::class)->hasNoAssignedLab()) {
	return;
}

$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<style>
	.no-lab-notice {
		display: flex;
		gap: 12px;
		align-items: flex-start;
		margin: 0 0 12px;
		padding: 12px 16px;
		background: #fff8e6;
		border: 1px solid #f5d999;
		border-left: 4px solid #f0a500;
		border-radius: 4px;
		color: #5c4400;
		font-size: 14px;
		line-height: 1.45;
	}

	.no-lab-notice>.fa-solid {
		margin-top: 2px;
		color: #d68a00;
		font-size: 18px;
	}

	.no-lab-notice strong {
		display: block;
		color: #4a3700;
		font-size: 15px;
	}

	/* Pages with no .content-header: clear the fixed navbar ourselves. */
	.content-wrapper>.no-lab-notice {
		margin: 65px 15px 0;
	}
</style>
<script type="text/javascript">
	$(function() {
		var $notice = $('<div class="no-lab-notice" role="alert"></div>')
			.append('<em class="fa-solid fa-triangle-exclamation" aria-hidden="true"></em>')
			.append(
				$('<div></div>')
				.append($('<strong></strong>').text(<?= json_encode(_translate('No testing lab is assigned to you'), $jsonFlags); ?>))
				.append(document.createTextNode(<?= json_encode(_translate("You can't see or save samples until an administrator assigns you to a lab."), $jsonFlags); ?>))
			);

		// .content-header is what clears the fixed navbar, so go inside it.
		var $header = $('.content-wrapper .content-header').first();
		if ($header.length) {
			$header.prepend($notice);
		} else {
			$('.content-wrapper').first().prepend($notice);
		}
	});
</script>
