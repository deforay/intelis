<?php

// Included by footer.php on every page.
//
// Every message that tells a signed-in user something needs attention (no lab,
// a password to change, setup not finished, a half-applied upgrade, a stopped
// scheduler, training mode) shows here, in one place under the navbar. One
// message is one callout. Two or more are one card with a count, the most
// serious first, so they never stack or hide behind the fixed navbar.
//
// A page script can add one later with IntelisNotices.add({...}), and take it
// away with IntelisNotices.remove(id). main.js.php does that for the STS check.
//
// Where: a notice that explains the page in front of you (no lab, a password
// to change, training mode) is "everywhere" and shows on every page. The rest
// (setup, upgrade, scheduler, STS reachability) show in the tray on the
// dashboard only, so they do not follow an admin round every page.
//
// The bell in the navbar (header.php) lists every notice on every page, and
// rings while an important one (blocker or warning) is unread. Opening it
// marks them read.
//
// A notice may carry a fix: a command for the system administrator. The
// tray shows it as a code chip with a copy button, once at the bottom when
// every notice shown has the same one, so it is not repeated per row.
//
// Two or more notices start folded into one line on the dashboard, unless one
// is a blocker. The user's choice to open or fold it is remembered.
//
// Levels: blocker (the user cannot work until it is fixed), warning, info.
// Blockers and training mode cannot be dismissed. Every dashboard notice can.
// A dismissed notice stays hidden for that user until its text changes, or
// until its dismissKey does when the text changes on its own (the scheduler's
// minutes).

use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use App\Utilities\SchedulerHeartbeat;

if (empty($_SESSION['userId'])) {
	return;
}

/** @var CommonService $noticeGeneral */
$noticeGeneral = ContainerRegistry::get(CommonService::class);
// Server health and setup notices are for the administrator (role 1) only.
// They are left out of the page entirely for anyone else, not hidden in it.
$isAdmin = (int) ($_SESSION['roleId'] ?? 0) === 1;
$onDashboard = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) === '/dashboard/index.php';

/** @var list<array{id: string, everywhere: bool, level: string, title: string, text: string, link: ?array{url: string, label: string}, fix?: string, dismissible: bool, dismissKey?: string}> $pageNotices */
$pageNotices = [];

if ((int) ($_SESSION['forcePasswordReset'] ?? 0) === 1) {
	$pageNotices[] = [
		'id' => 'password-reset',
		'everywhere' => true,
		'level' => 'blocker',
		'title' => _translate('Change your password to continue'),
		'text' => _translate('Set a new password below. Other pages open once it is saved.'),
		'link' => null,
		'dismissible' => false,
	];
}

if ($noticeGeneral->hasNoAssignedLab()) {
	// No "assign a lab" link: only cloud-LIS non-admins see this, and they can
	// only give a user their own lab, which they do not have.
	$pageNotices[] = [
		'id' => 'no-lab',
		'everywhere' => true,
		'level' => 'blocker',
		'title' => _translate('No testing lab is assigned to you'),
		'text' => _translate("You can't see or save samples until an administrator assigns you to a lab."),
		'link' => null,
		'dismissible' => false,
	];
}

if ($isAdmin) {
	// A half-applied upgrade. A migration that stops on an error leaves
	// sc_version behind the code and says so only in the migration log.
	$schemaMismatch = $noticeGeneral->getSchemaVersionMismatch();
	if (!empty($schemaMismatch)) {
		$pageNotices[] = [
			'id' => 'schema-version',
			'everywhere' => false,
			'level' => 'warning',
			'title' => $schemaMismatch['pending']
				? _translate('The database is not fully upgraded')
				: _translate('This code is older than the database'),
			'text' => sprintf(
				_translate('App version %s, database version %s.'),
				$schemaMismatch['appVersion'],
				$schemaMismatch['dbVersion']
			),
			'link' => null,
			'fix' => 'sudo intelis doctor',
			'dismissible' => true,
			// Back when the versions change, not before.
			'dismissKey' => $schemaMismatch['appVersion'] . '|' . $schemaMismatch['dbVersion'],
		];
	}

	// A stopped scheduler stops sync, sample codes, backups and the health
	// checks, and the health check cannot report it because it is one of the
	// stopped tasks. On a machine that never runs the scheduler (a developer's)
	// this would be noise.
	$schedulerStale = defined('APPLICATION_ENV') && APPLICATION_ENV === 'production' ? SchedulerHeartbeat::staleMinutes(VAR_PATH) : null;
	if ($schedulerStale !== null) {
		$pageNotices[] = [
			'id' => 'scheduler',
			'everywhere' => false,
			'level' => 'warning',
			'title' => $schedulerStale === -1
				? _translate('Scheduled tasks have never run on this server')
				: sprintf(_translate('Scheduled tasks stopped %d minutes ago'), $schedulerStale),
			'text' => _translate('Sync, sample codes, backups and health checks wait until they run again.'),
			'link' => null,
			'fix' => 'sudo intelis doctor',
			'dismissible' => true,
			// The minutes in the title change on every page, so dismissing it
			// snoozes it until tomorrow instead of until the words change.
			'dismissKey' => ($schedulerStale === -1 ? 'never' : 'stopped') . '|' . date('Y-m-d'),
		];
	}
}

// Setup not finished. Admins only, like everything else about the server:
// a privilege alone (a lab user who may add instruments) is not enough.
if ($isAdmin && (int) $noticeGeneral->getNonAdminUsersCount() === 0) {
	$pageNotices[] = [
		'id' => 'setup-users',
		'everywhere' => false,
		'level' => 'warning',
		'title' => _translate('No users have been added yet'),
		'text' => _translate('Add at least one non-admin user before you start using the system.'),
		'link' => ['url' => '/users/add-user.php', 'label' => _translate('Add user')],
		'dismissible' => true,
	];
}
if ($isAdmin && $noticeGeneral->isLISInstance() && (int) $noticeGeneral->getInstrumentsCount() === 0) {
	$pageNotices[] = [
		'id' => 'setup-instruments',
		'everywhere' => false,
		'level' => 'warning',
		'title' => _translate('No instruments have been added yet'),
		'text' => _translate('Add at least one instrument before you start using the LIS.'),
		'link' => ['url' => '/instruments/add-instrument.php', 'label' => _translate('Add instrument')],
		'dismissible' => true,
	];
}

if (trim((string) ($noticeGeneral->getGlobalConfig('training_mode') ?? '')) === 'yes') {
	$trainingText = trim((string) ($noticeGeneral->getGlobalConfig('training_mode_text') ?? ''));
	$pageNotices[] = [
		'id' => 'training-mode',
		'everywhere' => true,
		'level' => 'info',
		'title' => _translate('Training mode'),
		'text' => $trainingText !== '' ? $trainingText : _translate('Data entered here is for training only.'),
		'link' => null,
		'dismissible' => false,
	];
}

$noticeJsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<style>
	.page-notices {
		padding: 8px 12px;
		border: 1px solid;
		border-left-width: 3px;
		border-radius: 4px;
		font-size: 13px;
		line-height: 1.45;
	}

	/* The tray goes above .content-header, not inside it: the header's
	   breadcrumb is absolutely placed at its top right and would sit on top of
	   the tray. So the tray clears the fixed navbar, and the header that
	   follows it gives up the margin that used to. */
	/* The wrapper's 50px margin hides under the fixed navbar, as the page
	   header's did. The gap below the navbar is padding, not margin: a margin
	   there runs through .content-wrapper and shows the dark page background
	   as a bar under the navbar. */
	.page-notices-wrap {
		margin-top: 50px;
		padding: 12px 15px 0;
	}

	.page-notices-wrap+.content-header {
		margin-top: 0;
	}

	.page-notices.level-blocker {
		background: #fdecea;
		border-color: #f3c1bd;
		border-left-color: #d9534f;
		color: #6e1c19;
	}

	.page-notices.level-warning {
		background: #fffaf0;
		border-color: #f3e0b5;
		border-left-color: #f0a500;
		color: #5c4400;
	}

	.page-notices.level-info {
		background: #f3f8fc;
		border-color: #cfe3f1;
		border-left-color: #3c8dbc;
		color: #1d4560;
	}

	/* The summary line: icon, count, the titles while folded, then the
	   Details toggle and dismiss-all. */
	.page-notices .notices-summary {
		display: flex;
		gap: 10px;
		align-items: center;
	}

	.page-notices .notices-summary-text {
		flex: 1;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}

	.page-notices .notices-summary-text strong {
		font-weight: 600;
	}

	.page-notices .notices-summary-titles {
		opacity: 0.85;
	}

	.page-notices .notices-toggle {
		padding: 0 4px;
		border: 0;
		background: none;
		color: inherit;
		font-weight: 600;
		white-space: nowrap;
	}

	.page-notices .notices-toggle:hover,
	.page-notices .notices-toggle:focus {
		text-decoration: underline;
	}

	.page-notices ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	.page-notices .notices-summary+ul {
		margin-top: 6px;
		padding-left: 26px;
	}

	.page-notices li {
		display: flex;
		gap: 10px;
		align-items: flex-start;
	}

	.page-notices li+li {
		margin-top: 4px;
		padding-top: 4px;
		border-top: 1px solid rgba(0, 0, 0, 0.06);
	}

	/* In a list under the summary, the summary's icon covers the rows. */
	.page-notices .notices-summary+ul .notice-icon {
		display: none;
	}

	.page-notices .notice-icon {
		margin-top: 2px;
		font-size: 14px;
	}

	.page-notices .level-blocker>.notice-icon,
	.page-notices.level-blocker .notices-summary>.notice-icon {
		color: #c9302c;
	}

	.page-notices .level-warning>.notice-icon,
	.page-notices.level-warning .notices-summary>.notice-icon {
		color: #d68a00;
	}

	.page-notices .level-info>.notice-icon,
	.page-notices.level-info .notices-summary>.notice-icon {
		color: #3c8dbc;
	}

	/* Title on the left, detail beside it; stacked on a narrow screen. */
	.page-notices .notice-body {
		display: flex;
		flex: 1;
		flex-wrap: wrap;
		gap: 2px 16px;
	}

	.page-notices .notice-body strong {
		/* Shrinks below its width on a narrow screen, where the detail has
		   already wrapped under it. */
		flex: 0 1 340px;
		min-width: 0;
		font-weight: 600;
	}

	.page-notices .notice-detail {
		flex: 1 1 260px;
		opacity: 0.85;
	}

	.page-notices .notice-link {
		align-self: center;
		white-space: nowrap;
		padding: 2px 8px;
		border: 1px solid currentColor;
		border-radius: 3px;
		background: #fff;
		color: inherit;
		font-weight: 600;
	}

	.page-notices .notice-dismiss {
		align-self: center;
		padding: 0 4px;
		border: 0;
		background: none;
		color: inherit;
		font-size: 16px;
		line-height: 1;
		opacity: 0.5;
	}

	.page-notices .notice-dismiss:hover,
	.page-notices .notice-dismiss:focus {
		opacity: 1;
	}

	/* Under a summary line, its ✕ dismisses everything; a row's own ✕ shows
	   only while the row is pointed at or tabbed to. Touch screens cannot
	   point, so they keep it. */
	@media (hover: hover) {
		.page-notices .notices-summary+ul .notice-dismiss {
			opacity: 0;
		}

		.page-notices .notices-summary+ul li:hover .notice-dismiss {
			opacity: 0.5;
		}

		.page-notices .notices-summary+ul .notice-dismiss:hover,
		.page-notices .notices-summary+ul .notice-dismiss:focus {
			opacity: 1;
		}
	}

	/* The fix: once at the bottom when shared, else under its row. */
	.page-notices .notices-fix {
		display: flex;
		flex-wrap: wrap;
		gap: 6px 10px;
		align-items: center;
		margin-top: 6px;
		padding-top: 6px;
		border-top: 1px solid rgba(0, 0, 0, 0.08);
	}

	/* Lined up with the titles, past the icon. */
	.page-notices .notices-summary~.notices-fix,
	.page-notices ul+.notices-fix {
		margin-left: 24px;
	}

	.page-notices .notices-summary~.notices-fix {
		margin-left: 26px;
	}

	.page-notices li .notices-fix {
		margin-top: 4px;
		padding-top: 0;
		border-top: 0;
		flex-basis: 100%;
	}

	.notice-fix-chip {
		display: inline-flex;
		align-items: center;
		gap: 8px;
		padding: 2px 4px 2px 8px;
		border-radius: 3px;
		background: rgba(255, 255, 255, 0.9);
		color: #333;
	}

	/* The app's own code style draws a second box inside the chip. */
	.notice-fix-chip code {
		padding: 0;
		border: 0;
		border-radius: 0;
		box-shadow: none;
		background: none;
		color: inherit;
		font-size: 12px;
		white-space: nowrap;
	}

	.notice-fix-copy {
		padding: 1px 6px;
		border: 0;
		border-radius: 2px;
		background: none;
		color: #666;
		font-size: 12px;
	}

	.notice-fix-copy:hover,
	.notice-fix-copy:focus {
		background: #eee;
		color: #333;
	}

	/* The bell in the navbar (header.php). */
	#noticesMenu .notices-count {
		display: none;
	}

	#noticesMenu.has-unread .notices-bell {
		display: inline-block;
		transform-origin: 50% 0;
		animation: notices-ring 2.4s ease-in-out infinite;
	}

	@keyframes notices-ring {

		0%,
		60%,
		100% {
			transform: rotate(0);
		}

		10%,
		30% {
			transform: rotate(14deg);
		}

		20%,
		40% {
			transform: rotate(-14deg);
		}

		50% {
			transform: rotate(6deg);
		}
	}

	@media (prefers-reduced-motion: reduce) {
		#noticesMenu.has-unread .notices-bell {
			animation: none;
		}
	}

	#noticesMenu .notices-dropdown {
		width: 380px;
		max-width: calc(100vw - 32px);
		padding: 0;
	}

	#noticesMenu .notices-dropdown-header {
		padding: 10px 14px;
		border-bottom: 1px solid #eee;
		color: #666;
		font-size: 12px;
		font-weight: 600;
		letter-spacing: 0.5px;
		text-transform: uppercase;
	}

	#noticesMenu .notices-dropdown-list {
		max-height: 60vh;
		overflow-y: auto;
	}

	#noticesMenu .notices-dropdown-list ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	#noticesMenu .notices-dropdown-list li {
		display: flex;
		gap: 10px;
		align-items: flex-start;
		padding: 10px 14px;
		color: #333;
		font-size: 13px;
		line-height: 1.4;
		white-space: normal;
	}

	#noticesMenu .notices-dropdown-list li+li {
		border-top: 1px solid #f2f2f2;
	}

	#noticesMenu .notices-dropdown-list .notice-body {
		flex: 1;
	}

	#noticesMenu .notices-dropdown-list .notice-body strong {
		display: block;
	}

	#noticesMenu .notices-dropdown-list .level-blocker>.notice-icon {
		color: #c9302c;
	}

	#noticesMenu .notices-dropdown-list .level-warning>.notice-icon {
		color: #d68a00;
	}

	#noticesMenu .notices-dropdown-list .level-info>.notice-icon {
		color: #3c8dbc;
	}

	#noticesMenu .notices-dropdown-list .notice-link {
		align-self: center;
		padding: 0;
		background: none;
		color: #3c8dbc;
		font-weight: 600;
		white-space: nowrap;
	}

	#noticesMenu .notices-dropdown-list .notices-fix {
		margin-top: 4px;
	}

	#noticesMenu .notices-empty {
		margin: 0;
		padding: 16px 14px;
		color: #777;
	}
</style>
<script type="text/javascript">
	window.IntelisNotices = (function() {
		var LEVELS = {
			blocker: {
				rank: 0,
				icon: 'fa-circle-exclamation'
			},
			warning: {
				rank: 1,
				icon: 'fa-triangle-exclamation'
			},
			info: {
				rank: 2,
				icon: 'fa-circle-info'
			}
		};
		var notices = <?= json_encode($pageNotices, $noticeJsonFlags); ?>;
		var heading = <?= json_encode(_translate('%d things need your attention'), $noticeJsonFlags); ?>;
		var dismissLabel = <?= json_encode(_translate('Dismiss'), $noticeJsonFlags); ?>;
		var nothingWaiting = <?= json_encode(_translate('Nothing waiting for you.'), $noticeJsonFlags); ?>;
		var dismissAllLabel = <?= json_encode(_translate('Dismiss all'), $noticeJsonFlags); ?>;
		var detailsLabel = <?= json_encode(_translate('Details'), $noticeJsonFlags); ?>;
		var hideLabel = <?= json_encode(_translate('Hide'), $noticeJsonFlags); ?>;
		var fixOneLabel = <?= json_encode(_translate('To fix this, ask your system administrator to run on the server:'), $noticeJsonFlags); ?>;
		var fixAllLabel = <?= json_encode(_translate('To fix these, ask your system administrator to run on the server:'), $noticeJsonFlags); ?>;
		var fixSomeLabel = <?= json_encode(_translate('For the server problems, ask your system administrator to run:'), $noticeJsonFlags); ?>;
		var copyLabel = <?= json_encode(_translate('Copy'), $noticeJsonFlags); ?>;
		var copiedLabel = <?= json_encode(_translate('Copied'), $noticeJsonFlags); ?>;
		var onDashboard = <?= $onDashboard ? 'true' : 'false'; ?>;
		var ready = false;

		function levelOf(notice) {
			return LEVELS[notice.level] ? notice.level : 'info';
		}

		function key(notice, what) {
			return (window.IntelisUserKey || 'anonymous') + '.' + what + '.' + notice.id;
		}

		// Dismissed or read until the words change.
		function fingerprint(notice) {
			var s = notice.dismissKey || (notice.title + '|' + notice.text),
				h = 0;
			for (var i = 0; i < s.length; i++) {
				h = ((h << 5) - h + s.charCodeAt(i)) | 0;
			}
			return String(h);
		}

		function stored(notice, what) {
			try {
				return localStorage.getItem(key(notice, what)) === fingerprint(notice);
			} catch (e) {
				return false;
			}
		}

		function store(notice, what) {
			try {
				localStorage.setItem(key(notice, what), fingerprint(notice));
			} catch (e) {
				// Private mode: remembered for this page only.
			}
		}

		function bySeverity(a, b) {
			return LEVELS[levelOf(a)].rank - LEVELS[levelOf(b)].rank;
		}

		function dismiss(notice) {
			store(notice, 'notice');
			notice.hidden = true;
			render();
		}

		// Lab servers are often plain http, where navigator.clipboard is
		// missing, so fall back to a hidden textarea.
		function copyText(text, done) {
			if (navigator.clipboard && window.isSecureContext) {
				navigator.clipboard.writeText(text).then(done, function() {});
				return;
			}
			var $t = $('<textarea readonly></textarea>').val(text)
				.css({
					position: 'fixed',
					top: '-1000px'
				})
				.appendTo('body');
			$t[0].select();
			try {
				if (document.execCommand('copy')) {
					done();
				}
			} catch (e) {
				// The command stays selectable in the chip.
			}
			$t.remove();
		}

		function fixChip(command) {
			var $chip = $('<span class="notice-fix-chip"></span>');
			$('<code></code>').text(command).appendTo($chip);
			$('<button type="button" class="notice-fix-copy"></button>')
				.attr({
					'aria-label': copyLabel + ': ' + command,
					title: copyLabel
				})
				.append('<em class="fa-regular fa-copy" aria-hidden="true"></em>')
				.on('click', function() {
					var $btn = $(this);
					copyText(command, function() {
						$btn.attr('title', copiedLabel)
							.find('em').removeClass('fa-regular fa-copy').addClass('fa-solid fa-check');
						setTimeout(function() {
							$btn.attr('title', copyLabel)
								.find('em').removeClass('fa-solid fa-check').addClass('fa-regular fa-copy');
						}, 1500);
					});
				})
				.appendTo($chip);
			return $chip;
		}

		function fixLine(command, label) {
			return $('<div class="notices-fix"></div>')
				.append($('<span></span>').text(label))
				.append(fixChip(command));
		}

		// The one fix the notices have between them, or null when there is
		// none or more than one. A notice with no fix does not count against it.
		function sharedFix(list) {
			var fixes = [];
			list.forEach(function(n) {
				if (n.fix && fixes.indexOf(n.fix) === -1) {
					fixes.push(n.fix);
				}
			});
			return fixes.length === 1 ? fixes[0] : null;
		}

		// showFix: put the notice's own fix under it (false when the tray shows
		// one shared fix at the bottom).
		function item(notice, withActions, showFix) {
			var level = levelOf(notice);
			var $li = $('<li></li>').addClass('level-' + level);
			$('<em class="fa-solid notice-icon" aria-hidden="true"></em>').addClass(LEVELS[level].icon).appendTo($li);
			var $body = $('<div class="notice-body"></div>')
				.append($('<strong></strong>').text(notice.title))
				.append($('<span class="notice-detail"></span>').text(notice.text || ''))
				.appendTo($li);
			if (showFix && notice.fix) {
				$body.append(fixLine(notice.fix, fixOneLabel));
			}
			if (notice.link && notice.link.url) {
				$('<a class="notice-link"></a>')
					.attr('href', notice.link.url)
					.text(notice.link.label + ' →')
					.appendTo($li);
			}
			if (withActions && notice.dismissible) {
				$('<button type="button" class="notice-dismiss">&times;</button>')
					.attr({
						'aria-label': dismissLabel,
						title: dismissLabel
					})
					.on('click', function() {
						dismiss(notice);
					})
					.appendTo($li);
			}
			return $li;
		}

		function expandedKey() {
			return (window.IntelisUserKey || 'anonymous') + '.notices-expanded';
		}

		function isExpanded() {
			try {
				return localStorage.getItem(expandedKey()) === '1';
			} catch (e) {
				return false;
			}
		}

		function setExpanded(open) {
			try {
				localStorage.setItem(expandedKey(), open ? '1' : '0');
			} catch (e) {
				// Private mode: this page only.
			}
		}

		// The tray: notices about this page, under the navbar. One notice is
		// one row. Two or more get a summary line; folded, it lists the titles,
		// and a blocker keeps it open.
		function renderTray() {
			$('.page-notices-wrap').remove();
			var shown = notices.filter(function(n) {
				return (n.everywhere || onDashboard) && !n.hidden && !(n.dismissible && stored(n, 'notice'));
			}).sort(bySeverity);
			if (shown.length === 0) {
				return;
			}
			var top = levelOf(shown[0]);
			var shared = sharedFix(shown);
			var $box = $('<div class="page-notices" role="alert"></div>').addClass('level-' + top);
			var $wrap = $('<div class="page-notices-wrap"></div>').append($box);
			var $list = $('<ul></ul>');
			shown.forEach(function(n) {
				$list.append(item(n, true, !shared));
			});
			var fixCount = shown.filter(function(n) {
				return n.fix === shared;
			}).length;
			var fixLabel = fixCount < shown.length ? fixSomeLabel : (fixCount > 1 ? fixAllLabel : fixOneLabel);
			var $fix = shared ? fixLine(shared, fixLabel) : $();

			if (shown.length === 1) {
				$box.append($list, $fix);
			} else {
				var hasBlocker = top === 'blocker';
				var open = hasBlocker || isExpanded();
				var $summary = $('<div class="notices-summary"></div>').appendTo($box);
				$('<em class="fa-solid notice-icon" aria-hidden="true"></em>').addClass(LEVELS[top].icon).appendTo($summary);
				var $text = $('<div class="notices-summary-text"></div>')
					.append($('<strong></strong>').text(heading.replace('%d', shown.length)))
					.appendTo($summary);
				var $titles = $('<span class="notices-summary-titles"></span>')
					.text(': ' + shown.map(function(n) {
						return n.title;
					}).join(' · '))
					.appendTo($text);
				$box.append($list, $fix);

				var apply = function(isOpen) {
					$list.toggle(isOpen);
					$fix.toggle(isOpen);
					$titles.toggle(!isOpen);
					$toggle.attr('aria-expanded', isOpen ? 'true' : 'false')
						.text(isOpen ? hideLabel + ' ▴' : detailsLabel + ' ▾');
				};
				var $toggle = $();
				if (!hasBlocker) {
					$toggle = $('<button type="button" class="notices-toggle"></button>')
						.on('click', function() {
							open = !open;
							setExpanded(open);
							apply(open);
						})
						.appendTo($summary);
				}
				if (shown.some(function(n) {
						return n.dismissible;
					})) {
					$('<button type="button" class="notice-dismiss">&times;</button>')
						.attr({
							'aria-label': dismissAllLabel,
							title: dismissAllLabel
						})
						.on('click', function() {
							shown.forEach(function(n) {
								if (n.dismissible) {
									store(n, 'notice');
									n.hidden = true;
								}
							});
							render();
						})
						.appendTo($summary);
				}
				apply(open);
			}

			// Just above .content-header, which then drops its navbar margin (see
			// the CSS). Inside it, the breadcrumb would sit on top of the tray.
			var $header = $('.content-wrapper .content-header').first();
			if ($header.length) {
				$header.before($wrap);
			} else {
				$('.content-wrapper').first().prepend($wrap);
			}
		}

		// The bell: every notice, on every page. Rings while an important one
		// is unread; opening it marks them all read.
		function renderBell() {
			var $menu = $('#noticesMenu');
			if (!$menu.length) {
				return;
			}
			var all = notices.slice().sort(bySeverity);
			var unread = all.filter(function(n) {
				return levelOf(n) !== 'info' && !stored(n, 'notice-read');
			});
			var $list = $menu.find('.notices-dropdown-list').empty();
			if (all.length === 0) {
				$('<p class="notices-empty"></p>').text(nothingWaiting).appendTo($list);
			} else {
				var $ul = $('<ul></ul>').appendTo($list);
				all.forEach(function(n) {
					$ul.append(item(n, false, true));
				});
			}
			$menu.find('.notices-count')
				.text(all.length ? String(all.length) : '')
				.toggle(all.length > 0)
				.toggleClass('label-danger', levelOf(all[0] || {}) === 'blocker')
				.toggleClass('label-warning', levelOf(all[0] || {}) === 'warning')
				.toggleClass('label-info', levelOf(all[0] || {}) === 'info');
			$menu.toggleClass('has-unread', unread.length > 0).show();
		}

		function render() {
			if (!ready) {
				return;
			}
			renderTray();
			renderBell();
		}

		$(function() {
			ready = true;
			$('#noticesMenu').on('shown.bs.dropdown', function() {
				notices.forEach(function(n) {
					store(n, 'notice-read');
				});
				$(this).removeClass('has-unread');
			});
			render();
		});

		return {
			// everywhere: false keeps a notice out of the tray except on the
			// dashboard. The bell lists it on every page either way.
			add: function(notice) {
				notices = notices.filter(function(n) {
					return n.id !== notice.id;
				});
				notices.push($.extend({
					level: 'info',
					text: '',
					link: null,
					dismissible: true,
					everywhere: false
				}, notice));
				render();
			},
			remove: function(id) {
				notices = notices.filter(function(n) {
					return n.id !== id;
				});
				render();
			}
		};
	})();
</script>
