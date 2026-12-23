<?php

/**
 * The Outreach fields of a request form: the tick box, and the place the sample was
 * collected. Each is one column of the row that has the province and district.
 *
 * The including page sets $outreach to OutreachService::formState() and gives the
 * column that holds #facilityId the class outreachClinic. The script is
 * /assets/js/outreach.js.
 *
 * @var array{shown: bool, ready: bool, ticked: bool, place: string} $outreach
 */
if (!$outreach['shown']) {
     return;
}
?>
<div class="col-md-4 outreachChoice" style="<?= $outreach['ticked'] ? '' : 'display:none;' ?>">
     <label class="col-lg-5" for="outreach"><?= _translate("Outreach (no clinic)"); ?></label>
     <div class="col-lg-7">
          <input type="checkbox" id="outreach" name="outreach" value="yes" <?= $outreach['ticked'] ? 'checked' : '' ?>
               <?= $outreach['ready'] ? '' : 'disabled' ?>
               title="<?= _htmlTranslate("Tick when the sample was collected outside any clinic"); ?>">
          <?php if (!$outreach['ready']) { ?>
               <small class="text-muted"><?= _translate("Not received from the STS yet. Sync with the STS, then reload this page."); ?></small>
          <?php } ?>
     </div>
</div>
<div class="col-md-4 outreachPlace" style="<?= $outreach['ticked'] ? '' : 'display:none;' ?>">
     <label class="col-lg-5" for="outreachPlace"><?= _translate("Place of Collection"); ?></label>
     <div class="col-lg-7">
          <input type="text" class="form-control" id="outreachPlace" name="outreachPlace" maxlength="255"
               value="<?= _escapeRequestValue($outreach['place']); ?>"
               placeholder="<?= _htmlTranslate("e.g. school or village"); ?>"
               title="<?= _htmlTranslate("Enter the place where the sample was collected"); ?>" style="width:100%;">
     </div>
</div>
<script src="<?= _asset('/assets/js/outreach.js') ?>"></script>
