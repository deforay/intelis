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

/** @var list<array{id: string, everywhere: bool, level: string, title: string, text: string, link: ?array{url: string, label: string}, dismissible: bool, dismissKey?: string}> $pageNotices */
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
				_translate('App version %s, database version %s. Ask your system administrator to run: sudo intelis doctor'),
				$schemaMismatch['appVersion'],
				$schemaMismatch['dbVersion']
			),
			'link' => null,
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
			'text' => _translate('Sync, sample codes, backups and health checks wait until they run again. Ask your system administrator to run: sudo intelis doctor'),
			'link' => null,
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
		padding: 12px 16px;
		border: 1px solid;
		border-left-width: 4px;
		border-radius: 4px;
		font-size: 14px;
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
		padding: 15px 15px 0;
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
		background: #fff8e6;
		border-color: #f5d999;
		border-left-color: #f0a500;
		color: #5c4400;
	}

	.page-notices.level-info {
		background: #eaf4fb;
		border-color: #bcdcf0;
		border-left-color: #3c8dbc;
		color: #1d4560;
	}

	.page-notices .notices-heading {
		margin-bottom: 6px;
		font-size: 15px;
		font-weight: 700;
	}

	.page-notices ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}

	.page-notices li {
		display: flex;
		gap: 10px;
		align-items: flex-start;
	}

	.page-notices li+li {
		margin-top: 8px;
		padding-top: 8px;
		border-top: 1px solid rgba(0, 0, 0, 0.08);
	}

	.page-notices .notice-icon {
		margin-top: 2px;
		font-size: 16px;
	}

	.page-notices .level-blocker>.notice-icon {
		color: #c9302c;
	}

	.page-notices .level-warning>.notice-icon {
		color: #d68a00;
	}

	.page-notices .level-info>.notice-icon {
		color: #3c8dbc;
	}

	.page-notices .notice-body {
		flex: 1;
	}

	.page-notices .notice-body strong {
		display: block;
	}

	.page-notices .notice-link {
		align-self: center;
		white-space: nowrap;
		padding: 4px 10px;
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
		font-size: 18px;
		line-height: 1;
		opacity: 0.6;
	}

	.page-notices .notice-dismiss:hover {
		opacity: 1;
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

		function item(notice, withActions) {
			var level = levelOf(notice);
			var $li = $('<li></li>').addClass('level-' + level);
			$('<em class="fa-solid notice-icon" aria-hidden="true"></em>').addClass(LEVELS[level].icon).appendTo($li);
			$('<div class="notice-body"></div>')
				.append($('<strong></strong>').text(notice.title))
				.append(document.createTextNode(notice.text || ''))
				.appendTo($li);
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

		// The tray: notices about this page, under the navbar.
		function renderTray() {
			$('.page-notices-wrap').remove();
			var shown = notices.filter(function(n) {
				return (n.everywhere || onDashboard) && !n.hidden && !(n.dismissible && stored(n, 'notice'));
			}).sort(bySeverity);
			if (shown.length === 0) {
				return;
			}
			var $box = $('<div class="page-notices" role="alert"></div>').addClass('level-' + levelOf(shown[0]));
			var $wrap = $('<div class="page-notices-wrap"></div>').append($box);
			if (shown.length > 1) {
				$('<div class="notices-heading"></div>').text(heading.replace('%d', shown.length)).appendTo($box);
			}
			var $list = $('<ul></ul>').appendTo($box);
			shown.forEach(function(n) {
				$list.append(item(n, true));
			});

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
					$ul.append(item(n, false));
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
