<?php

use App\Services\TestSettingsMenu;

// Test Settings and the pages it leads to show this menu in place of the main
// one. header.php includes it.

/** @var TestSettingsMenu $testSettingsMenu */
/** @var array{test: ?string, link: ?string} $testSettingsPlace */
$testSettingsHash = $testSettingsPlace['test'] === null ? '' : '#' . $testSettingsPlace['test'];
?>
<ul class="sidebar-menu" data-widget="tree">
	<li class="ts-main-menu">
		<a href="<?= _escapeRequestValue($_SESSION['landingPage'] ?? '/'); ?>">
			<i class="fa-solid fa-arrow-left"></i>
			<span><?= _htmlTranslate("Back to main menu"); ?></span>
		</a>
	</li>
	<li class="ts-title">
		<a href="<?= TestSettingsMenu::PAGE . _escapeRequestValue($testSettingsHash); ?>">
			<i class="fa-solid fa-sliders"></i>
			<span><?= _htmlTranslate("Test Settings"); ?></span>
		</a>
	</li>
	<?php foreach ($testSettingsMenu->tests as $test) {
		$isOpen = $test['code'] === $testSettingsPlace['test']; ?>
		<li class="treeview ts-test<?= $isOpen ? ' active menu-open' : ''; ?>" data-test="<?= _escapeRequestValue($test['code']); ?>">
			<a href="<?= TestSettingsMenu::PAGE . '#' . _escapeRequestValue($test['code']); ?>">
				<i class="<?= _escapeRequestValue($test['icon']); ?>"></i>
				<span><?= _htmlTranslate($test['text']); ?></span>
				<span class="pull-right-container"><i class="fa fa-angle-left pull-right"></i></span>
			</a>
			<ul class="treeview-menu">
				<?php foreach ($test['items'] as $item) {
					$isCurrent = $item['link'] === $testSettingsPlace['link']; ?>
					<li class="<?= $isCurrent ? 'active' : ''; ?>">
						<a href="<?= _escapeRequestValue($item['link']); ?>" <?= $isCurrent ? 'aria-current="page"' : ''; ?>>
							<i class="<?= TestSettingsMenu::icon($item['text']); ?>"></i>
							<?= _htmlTranslate($item['text']); ?>
						</a>
					</li>
				<?php } ?>
			</ul>
		</li>
	<?php } ?>
</ul>
