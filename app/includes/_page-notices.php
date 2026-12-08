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
// Levels: blocker (the user cannot work until it is fixed), warning, info.
// Blockers cannot be dismissed. A dismissed notice stays hidden for that user
// until its text changes.

use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use App\Utilities\SchedulerHeartbeat;

if (empty($_SESSION['userId'])) {
	return;
}

/** @var CommonService $noticeGeneral */
$noticeGeneral = ContainerRegistry::get(CommonService::class);
$isAdmin = (int) ($_SESSION['roleId'] ?? 0) === 1;

/** @var list<array{id: string, level: string, title: string, text: string, link: ?array{url: string, label: string}, dismissible: bool}> $pageNotices */
$pageNotices = [];

if ((int) ($_SESSION['forcePasswordReset'] ?? 0) === 1) {
	$pageNotices[] = [
		'id' => 'password-reset',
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
			'dismissible' => false,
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
			'level' => 'warning',
			'title' => $schedulerStale === -1
				? _translate('Scheduled tasks have never run on this server')
				: sprintf(_translate('Scheduled tasks stopped %d minutes ago'), $schedulerStale),
			'text' => _translate('Sync, sample codes, backups and health checks wait until they run again. Ask your system administrator to run: sudo intelis doctor'),
			'link' => null,
			'dismissible' => false,
		];
	}
}

// Setup not finished. Shown only to someone who can do the fix.
if ((int) $noticeGeneral->getNonAdminUsersCount() === 0 && _isAllowed('/users/addUser.php')) {
	$pageNotices[] = [
		'id' => 'setup-users',
		'level' => 'warning',
		'title' => _translate('No users have been added yet'),
		'text' => _translate('Add at least one non-admin user before you start using the system.'),
		'link' => ['url' => '/users/addUser.php', 'label' => _translate('Add user')],
		'dismissible' => true,
	];
}
if (
	$noticeGeneral->isLISInstance()
	&& (int) $noticeGeneral->getInstrumentsCount() === 0
	&& _isAllowed('/instruments/add-instrument.php')
) {
	$pageNotices[] = [
		'id' => 'setup-instruments',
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
		margin: 0 0 12px;
		padding: 12px 16px;
		border: 1px solid;
		border-left-width: 4px;
		border-radius: 4px;
		font-size: 14px;
		line-height: 1.45;
	}

	/* Pages with no .content-header: clear the fixed navbar ourselves. */
	.content-wrapper>.page-notices {
		margin: 65px 15px 0;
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
		var ready = false;

		function storageKey(notice) {
			return (window.IntelisUserKey || 'anonymous') + '.notice.' + notice.id;
		}

		// Dismissed until the words change.
		function fingerprint(notice) {
			var s = notice.title + '|' + notice.text,
				h = 0;
			for (var i = 0; i < s.length; i++) {
				h = ((h << 5) - h + s.charCodeAt(i)) | 0;
			}
			return String(h);
		}

		function isDismissed(notice) {
			if (!notice.dismissible) {
				return false;
			}
			try {
				return localStorage.getItem(storageKey(notice)) === fingerprint(notice);
			} catch (e) {
				return false;
			}
		}

		function dismiss(notice) {
			try {
				localStorage.setItem(storageKey(notice), fingerprint(notice));
			} catch (e) {
				// Private mode: hidden for this page only.
			}
			notice.hidden = true;
			render();
		}

		function item(notice) {
			var level = LEVELS[notice.level] ? notice.level : 'info';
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
			if (notice.dismissible) {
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

		function render() {
			if (!ready) {
				return;
			}
			$('.page-notices').remove();
			var shown = notices.filter(function(n) {
				return !n.hidden && !isDismissed(n);
			}).sort(function(a, b) {
				return (LEVELS[a.level] || LEVELS.info).rank - (LEVELS[b.level] || LEVELS.info).rank;
			});
			if (shown.length === 0) {
				return;
			}
			var top = LEVELS[shown[0].level] ? shown[0].level : 'info';
			var $box = $('<div class="page-notices" role="alert"></div>').addClass('level-' + top);
			if (shown.length > 1) {
				$('<div class="notices-heading"></div>').text(heading.replace('%d', shown.length)).appendTo($box);
			}
			var $list = $('<ul></ul>').appendTo($box);
			shown.forEach(function(n) {
				$list.append(item(n));
			});

			// .content-header is what clears the fixed navbar, so go inside it.
			var $header = $('.content-wrapper .content-header').first();
			if ($header.length) {
				$header.prepend($box);
			} else {
				$('.content-wrapper').first().prepend($box);
			}
		}

		$(function() {
			ready = true;
			render();
		});

		return {
			add: function(notice) {
				notices = notices.filter(function(n) {
					return n.id !== notice.id;
				});
				notices.push($.extend({
					level: 'info',
					text: '',
					link: null,
					dismissible: true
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
