<?php

// The note that a result printed for this instrument shows, on the add and edit pages.
// $resultNote is the saved HTML, or null for a new instrument.

use App\Utilities\InputSanitizer;

$hint = _htmlTranslate("Enter Description or Comment to be added in Test Result");
$buttons = [
    'bold' => ['fa-bold', _htmlTranslate("Bold")],
    'italic' => ['fa-italic', _htmlTranslate("Italic")],
    'underline' => ['fa-underline', _htmlTranslate("Underline")],
    'subscript' => ['fa-subscript', _htmlTranslate("Subscript")],
];
?>
<link href="<?= _asset('/assets/css/text-box.css') ?>" rel="stylesheet">
<div class="row additionalText">
    <div class="col-md-12">
        <div class="form-group">
            <label for="additionalText" class="col-lg-2 control-label">
                <?= _translate("Description/Comment to add in Test Result"); ?>
            </label>
            <div class="col-lg-7">
                <div class="text-box" hidden>
                    <div class="text-box-buttons">
                        <?php foreach ($buttons as $command => [$icon, $name]) { ?>
                            <button type="button" class="btn btn-default btn-sm" data-command="<?= $command; ?>"
                                title="<?= $name; ?>" aria-label="<?= $name; ?>" aria-pressed="false">
                                <i class="fa-solid <?= $icon; ?>"></i>
                            </button>
                        <?php } ?>
                    </div>
                    <div class="text-box-text" contenteditable="true" role="textbox" aria-multiline="true"
                        aria-label="<?= $hint; ?>" data-hint="<?= $hint; ?>"></div>
                </div>
                <textarea class="form-control" id="additionalText" name="additionalText" rows="6"
                    placeholder="<?= $hint; ?>"
                    title="<?= $hint; ?>"><?= htmlspecialchars(InputSanitizer::richText($resultNote ?? ''), ENT_QUOTES, 'UTF-8'); ?></textarea>
            </div>
        </div>
    </div>
</div>
<script src="<?= _asset('/assets/js/text-box.js') ?>"></script>
