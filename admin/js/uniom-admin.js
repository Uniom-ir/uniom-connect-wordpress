/**
 * Uniom Connect v3.0.0 — Admin JavaScript.
 *
 * Rules:
 * - Zero window.alert(), window.confirm(), or window.prompt().
 * - Never pass untrusted API or DB values to .html(); always use .text() or DOM builders.
 */
(function ($) {
	'use strict';

	var Cfg = window.UniomAdmin || {};
	var i18n = Cfg.i18n || {};
	var FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

	/* ------------------------------------------------------------------ */
	/* Core Helpers                                                       */
	/* ------------------------------------------------------------------ */

	function locDigits(val) {
		var s = String(val == null ? '' : val);
		if (!Cfg.isFa) {
			return s;
		}
		return s.replace(/\d/g, function (d) {
			return FA_DIGITS[parseInt(d, 10)] || d;
		});
	}

	function fmtNum(val) {
		if (val == null || isNaN(Number(val))) {
			return '—';
		}
		var n = Number(val);
		var str;
		try {
			str = n.toLocaleString(Cfg.isFa ? 'fa-IR' : 'en-US');
		} catch (e) {
			str = String(n);
		}
		return Cfg.isFa ? locDigits(str) : str;
	}

	function post(action, data) {
		var payload = $.extend({}, data || {}, {
			action: action,
			nonce: Cfg.nonce || ''
		});
		return $.ajax({
			url: Cfg.ajaxUrl,
			method: 'POST',
			dataType: 'json',
			data: payload
		}).then(function (res) {
			if (!res || !res.success) {
				var err = (res && res.data) ? res.data : { message: i18n.failed || 'Request failed.' };
				if (!err.message) {
					err.message = i18n.failed || 'Request failed.';
				}
				return $.Deferred().reject(err).promise();
			}
			return res.data;
		}, function (xhr) {
			var msg = i18n.failed || 'Request failed.';
			if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
				msg = xhr.responseJSON.data.message;
			}
			return $.Deferred().reject({ message: msg }).promise();
		});
	}

	function showMsg($el, msg, kind) {
		if (!$el || !$el.length) {
			return;
		}
		if (!msg) {
			$el.attr('hidden', true).text('').removeClass('is-ok is-warn is-bad');
			return;
		}
		$el.removeAttr('hidden')
			.removeClass('is-ok is-warn is-bad')
			.addClass('is-' + (kind || 'ok'))
			.text(String(msg));
	}

	function setBusy($btn, busy, busyLabel) {
		if (!$btn || !$btn.length) {
			return;
		}
		if (busy) {
			if ($btn.data('origLabel') == null) {
				$btn.data('origLabel', $btn.text());
			}
			$btn.prop('disabled', true);
			if (busyLabel) {
				$btn.text(busyLabel);
			}
		} else {
			$btn.prop('disabled', false);
			if ($btn.data('origLabel') != null) {
				$btn.text($btn.data('origLabel'));
			}
		}
	}

	function makePlatformIcon(url, label, cls) {
		if (url) {
			return $('<img>', {
				src: url,
				alt: '',
				'class': cls || 'uniom-mini-icon',
				loading: 'lazy'
			});
		}
		var letter = String(label || '?').trim().charAt(0).toUpperCase() || '?';
		return $('<span>', { 'class': 'uniom-platform-fallback', 'aria-hidden': 'true' }).text(letter);
	}

	/* ------------------------------------------------------------------ */
	/* Accessible Modal Helper                                            */
	/* ------------------------------------------------------------------ */

	var modalTriggers = {};

	function openModal(id) {
		var $m = $('#' + id);
		if (!$m.length) {
			return;
		}
		modalTriggers[id] = document.activeElement;
		$m.removeAttr('hidden');
		var $focusable = $m.find('button, input, select, textarea, a[href]').filter(':visible').not('[disabled]');
		if ($focusable.length) {
			$focusable.first().trigger('focus');
		}
	}

	function closeModal(id) {
		var $m = $('#' + id);
		if (!$m.length) {
			return;
		}
		$m.attr('hidden', true);
		if (modalTriggers[id] && typeof modalTriggers[id].focus === 'function') {
			modalTriggers[id].focus();
		}
		delete modalTriggers[id];
	}

	$(document).on('click', '[data-close-modal]', function () {
		var id = $(this).attr('data-close-modal');
		if (id === 'uniom-add-account-modal' && modalLinkFlow) {
			modalLinkFlow.stopPolling();
		}
		closeModal(id);
	});

	$(document).on('keydown', function (e) {
		if (e.key === 'Escape') {
			var $openDropdowns = $('.uniom-picker-dropdown').not('[hidden]');
			if ($openDropdowns.length) {
				var $focusedPicker = $(document.activeElement).closest('.uniom-chat-picker');
				$openDropdowns.attr('hidden', true);
				if ($focusedPicker.length) {
					$focusedPicker.find('[data-action="browse-dialogs"]').trigger('focus');
				}
				return;
			}
			$('.uniom-modal').not('[hidden]').each(function () {
				var id = this.id;
				if (id === 'uniom-add-account-modal' && modalLinkFlow) {
					modalLinkFlow.stopPolling();
				}
				closeModal(id);
			});
		}
	});

	/* ------------------------------------------------------------------ */
	/* Dismissible Scoped Notices                                         */
	/* ------------------------------------------------------------------ */

	$(document).on('click', '.uniom-dismissible .notice-dismiss', function () {
		var $notice = $(this).closest('.uniom-dismissible');
		var key = $notice.attr('data-dismiss-notice');
		$notice.fadeOut(150, function () {
			$notice.remove();
		});
		if (key) {
			post('uniom_dismiss_notice', { notice: key });
		}
	});

	/* ------------------------------------------------------------------ */
	/* ChatPicker Component                                               */
	/* ------------------------------------------------------------------ */

	var labelMap = {};

	function syncLabelHidden() {
		var $hidden = $('#uniom-chat-labels-json');
		if ($hidden.length) {
			$hidden.val(JSON.stringify(labelMap));
		}
	}

	function initChatPicker($root) {
		if ($root.data('pickerReady')) {
			return $root.data('pickerApi');
		}
		$root.data('pickerReady', true);

		var pickerId = $root.attr('data-picker-id') || '';
		var preferChannels = $root.attr('data-prefer-channels') === '1' ||
			pickerId === 'default-channels' ||
			pickerId === 'wizard-channels';
		var inputName = $root.attr('data-input-name') || 'chats[]';
		var $chips = $root.find('[data-role="chips"]');
		var $manual = $root.find('[data-role="manual-input"]');
		var $dropdown = $root.find('[data-role="dropdown"]');
		var items = [];

		try {
			var parsed = JSON.parse($root.attr('data-initial') || '[]');
			if (Array.isArray(parsed)) {
				items = parsed.map(function (it) {
					if (it && typeof it === 'object') {
						return { id: String(it.id || ''), label: String(it.label || it.id || '') };
					}
					return { id: String(it || ''), label: String(it || '') };
				}).filter(function (it) { return !!it.id; });
			}
		} catch (e) {
			items = [];
		}

		items.forEach(function (it) {
			if (it.label && it.label !== it.id) {
				labelMap[it.id] = it.label;
			}
		});
		syncLabelHidden();

		function renderChips() {
			$chips.empty();
			items.forEach(function (it, idx) {
				var $chip = $('<span>', { 'class': 'uniom-chip' });
				var displayText = it.label || it.id;
				$chip.append($('<span>', { 'class': 'uniom-chip-label', dir: 'auto', title: it.id }).text(displayText));
				if (inputName) {
					$chip.append($('<input>', { type: 'hidden', name: inputName, value: it.id }));
				}
				var $rm = $('<button>', {
					type: 'button',
					'class': 'uniom-chip-remove',
					'aria-label': (i18n.remove || 'Remove') + ' ' + displayText
				}).text('×');
				$rm.on('click', function () {
					items.splice(idx, 1);
					renderChips();
				});
				$chip.append($rm);
				$chips.append($chip);
			});
		}

		function addItem(id, label) {
			var cleanId = String(id || '').trim();
			if (!cleanId) {
				return;
			}
			var exists = items.some(function (it) { return it.id === cleanId; });
			if (exists) {
				return;
			}
			var cleanLabel = String(label || cleanId).trim();
			items.push({ id: cleanId, label: cleanLabel });
			if (cleanLabel && cleanLabel !== cleanId) {
				labelMap[cleanId] = cleanLabel;
				syncLabelHidden();
			}
			renderChips();
		}

		function dialogTypeRank(d) {
			var t = String((d && d.type) || '').toLowerCase();
			if (t === 'channel') {
				return 0;
			}
			if (t === 'supergroup' || t === 'group') {
				return 1;
			}
			return 2;
		}

		function formatDialogMeta(d) {
			var t = String((d && d.type) || '').toLowerCase();
			var handle = d && d.username ? '@' + String(d.username).replace(/^@/, '') : '';
			if (handle && t) {
				return handle + ' · ' + t;
			}
			return handle || t;
		}

		function renderDropdownList(dialogs) {
			$dropdown.empty();
			var sourceList = Array.isArray(dialogs) ? dialogs.slice() : [];
			if (preferChannels && sourceList.length > 1) {
				sourceList = sourceList.map(function (d, idx) {
					return { item: d, idx: idx, rank: dialogTypeRank(d) };
				}).sort(function (a, b) {
					if (a.rank !== b.rank) {
						return a.rank - b.rank;
					}
					return a.idx - b.idx;
				}).map(function (entry) {
					return entry.item;
				});
			}

			var $search = $('<input>', {
				type: 'search',
				'class': 'uniom-picker-search',
				placeholder: i18n.filterChats || 'Filter chats…',
				dir: 'auto'
			});
			var $list = $('<div>');
			$dropdown.append($search, $list);

			function draw(filter) {
				$list.empty();
				var q = String(filter || '').toLowerCase();
				var filtered = sourceList.filter(function (d) {
					if (!q) { return true; }
					return String(d.label || '').toLowerCase().indexOf(q) > -1 ||
						String(d.id || '').toLowerCase().indexOf(q) > -1 ||
						String(d.username || '').toLowerCase().indexOf(q) > -1 ||
						String(d.type || '').toLowerCase().indexOf(q) > -1;
				});
				if (!filtered.length) {
					$list.append($('<div>', { 'class': 'uniom-picker-empty' }).text(i18n.noDialogs || 'No chats found.'));
					return;
				}
				filtered.forEach(function (d) {
					var $btn = $('<button>', { type: 'button', 'class': 'uniom-picker-item' });
					var $left = $('<span>', { dir: 'auto' }).text(d.label || d.id);
					var meta = formatDialogMeta(d);
					var $right = $('<small>', { dir: 'ltr' }).text(meta);
					$btn.append($left, $right);
					$btn.on('click', function () {
						addItem(d.id, d.label || d.id);
						$dropdown.attr('hidden', true);
					});
					$list.append($btn);
				});
			}

			$search.on('input', function () {
				draw($search.val());
			});
			draw('');
			$dropdown.removeAttr('hidden');
			$search.trigger('focus');
		}

		function commitManualInput() {
			var v = String($manual.val() || '').trim();
			if (v) {
				addItem(v, v);
				$manual.val('');
			}
		}

		$root.find('[data-action="add-manual"]').on('click', function () {
			commitManualInput();
			$manual.trigger('focus');
		});

		$manual.on('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				commitManualInput();
			}
		});

		$root.find('[data-action="browse-dialogs"]').on('click', function () {
			var $btn = $(this);
			if (!$dropdown.attr('hidden')) {
				$dropdown.attr('hidden', true);
				return;
			}
			var credId = parseInt($root.attr('data-credential-id') || '0', 10) || Cfg.defaultCid || 0;
			setBusy($btn, true, i18n.loading || 'Loading…');
			post('uniom_dialogs', { credential_id: credId }).done(function (data) {
				renderDropdownList((data && data.dialogs) || []);
			}).fail(function (err) {
				$dropdown.empty().append($('<div>', { 'class': 'uniom-picker-empty uniom-error-text' }).text(err.message)).removeAttr('hidden');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		renderChips();

		var api = {
			getItems: function () { return items.slice(); },
			setCredentialId: function (cid) { $root.attr('data-credential-id', String(cid || 0)); }
		};
		$root.data('pickerApi', api);
		return api;
	}

	$('.uniom-chat-picker').each(function () {
		initChatPicker($(this));
	});

	$(document).on('click', function (e) {
		if (!$(e.target).closest('.uniom-chat-picker').length) {
			$('.uniom-picker-dropdown').not('[hidden]').attr('hidden', true);
		}
	});

	/* ------------------------------------------------------------------ */
	/* Reusable LinkFlow (Wizard Step 2 + Add Account Modal)              */
	/* ------------------------------------------------------------------ */

	function createLinkFlow($root, opts) {
		opts = opts || {};
		var onConnected = opts.onConnected || function () {};
		var pollTimer = null;
		var pollCount = 0;
		var maxPolls = 60;
		var selectedPlatform = null;
		var selectedAuthType = null;
		var loaded = false;
		var loadSeq = 0;

		var $existingWrap = $root.find('.uniom-link-existing');
		var $existingList = $root.find('[data-role="existing-creds"]');
		var $stagePick = $root.find('[data-stage="pick"]');
		var $stageCfg = $root.find('[data-stage="configure"]');
		var $platLoading = $root.find('[data-role="platforms-loading"]');
		var $platGrid = $root.find('[data-role="platform-grid"]');
		var $platError = $root.find('[data-role="platform-error"]');
		var $reloadBtn = $root.find('[data-action="reload-platforms"]');
		var $selPlat = $root.find('[data-role="selected-platform"]');
		var $authWrap = $root.find('[data-role="auth-types"]');
		var $authSelect = $root.find('[data-role="auth-type-select"]');
		var $authDesc = $root.find('[data-role="auth-type-desc"]');
		var $feedback = $root.find('[data-role="link-feedback"]');
		var $dupWrap = $root.find('[data-role="dup-wrap"]');
		var $dupCheck = $root.find('[data-role="allow-duplicate"]');

		function stopPolling() {
			if (pollTimer) {
				window.clearTimeout(pollTimer);
				pollTimer = null;
			}
			pollCount = 0;
		}

		function showPanel(name) {
			$root.find('.uniom-link-panel').attr('hidden', true);
			if (name) {
				$root.find('.uniom-link-panel[data-panel="' + name + '"]').removeAttr('hidden');
			}
		}

		function showStage(stage) {
			$stagePick.attr('hidden', stage !== 'pick');
			$stageCfg.attr('hidden', stage !== 'configure');
			if (stage === 'pick') {
				stopPolling();
				showMsg($feedback, '');
			}
		}

		function renderExistingCreds(creds) {
			$existingList.empty();
			if (!creds || !creds.length) {
				$existingWrap.attr('hidden', true);
				return;
			}
			creds.forEach(function (c) {
				var $card = $('<button>', { type: 'button', 'class': 'uniom-cred-card' });
				$card.append(makePlatformIcon(c.icon_url, c.platform_name || c.platform));
				var $info = $('<span>');
				$info.append($('<strong>').text(c.display_name || c.platform_name));
				var $sub = $('<small>', { dir: 'auto' });
				$sub.append(document.createTextNode(c.platform_name || c.platform));
				if (c.phone_masked) {
					$sub.append(document.createTextNode(' · '));
					$sub.append($('<span>', { dir: 'ltr', 'class': 'uniom-bidi-ltr' }).text(c.phone_masked));
				}
				$info.append($sub);
				$card.append($info);
				$card.on('click', function () {
					setBusy($card, true);
					showMsg($feedback, '');
					post('uniom_wizard_select_credential', { credential_id: c.id }).done(function (data) {
						stopPolling();
						onConnected(data.credential, data.message);
					}).fail(function (err) {
						$stageCfg.removeAttr('hidden');
						showMsg($feedback, err.message, 'bad');
					}).always(function () {
						setBusy($card, false);
					});
				});
				$existingList.append($card);
			});
			$existingWrap.removeAttr('hidden');
		}

		function applyAuthType(at) {
			selectedAuthType = at;
			$authDesc.text(at && at.description ? at.description : '');
			showMsg($feedback, '');
			$dupWrap.attr('hidden', true);
			$dupCheck.prop('checked', false);

			if (!at) {
				showPanel('');
				return;
			}
			if (at.kind === 'token') {
				$root.find('[data-role="link-token"]').val('');
				showPanel('token');
			} else if (at.kind === 'otp') {
				showPanel('otp');
			} else {
				var $optPhoneWrap = $root.find('[data-role="optional-phone-wrap"]');
				$optPhoneWrap.attr('hidden', !at.requires_phone);
				var desc = at.description || '';
				if (!desc && at.kind === 'qr') {
					desc = i18n.qrPrompt || 'Scan a QR code with your messenger app.';
				} else if (!desc && at.kind === 'pair_code') {
					desc = i18n.pairCodePrompt || 'Generate a pairing code to link your device.';
				} else if (!desc && at.kind === 'redirect') {
					desc = i18n.redirectPrompt || 'Authorize via browser login.';
				}
				$root.find('[data-role="start-non-otp-desc"]').text(desc);
				showPanel('start-non-otp');
			}
		}

		function selectPlatform(p) {
			stopPolling();
			selectedPlatform = p;
			$selPlat.empty();
			$selPlat.append(makePlatformIcon(p.icon_url, p.label));
			var $txt = $('<div>');
			$txt.append($('<strong>').text(p.label));
			if (p.description) {
				$txt.append($('<div>', { 'class': 'description' }).text(p.description));
			}
			$selPlat.append($txt);

			var types = Array.isArray(p.auth_types) ? p.auth_types : [];
			$authSelect.empty();
			types.forEach(function (at, idx) {
				$authSelect.append($('<option>', { value: String(idx) }).text(at.label || at.type));
			});
			if (types.length > 1) {
				$authWrap.removeAttr('hidden');
			} else {
				$authWrap.attr('hidden', true);
			}
			showStage('configure');
			applyAuthType(types[0] || null);
		}

		function loadPlatforms(force) {
			if (loaded && !force) {
				return;
			}
			$platLoading.removeAttr('hidden');
			$platGrid.attr('hidden', true).empty();
			$platError.attr('hidden', true);
			$reloadBtn.attr('hidden', true);

			var seq = ++loadSeq;
			post('uniom_wizard_platforms', {}).done(function (data) {
				if (seq !== loadSeq) {
					return;
				}
				loaded = true;
				$platGrid.empty();
				var platforms = (data && data.platforms) || [];
				if (opts.showExisting !== false) {
					renderExistingCreds((data && data.credentials) || []);
				}
				if (!platforms.length) {
					showMsg($platError, i18n.noPlatforms || 'No platforms available.', 'warn');
					$reloadBtn.removeAttr('hidden');
					return;
				}
				platforms.forEach(function (p) {
					var $card = $('<button>', { type: 'button', 'class': 'uniom-platform-card' });
					$card.append(makePlatformIcon(p.icon_url, p.label));
					var $t = $('<span>', { 'class': 'uniom-platform-card-text' });
					$t.append($('<strong>').text(p.label));
					if (p.auth_types && p.auth_types.length) {
						$t.append($('<small>').text(p.auth_types.map(function (a) { return a.label || a.type; }).join(' / ')));
					}
					$card.append($t);
					$card.on('click', function () { selectPlatform(p); });
					$platGrid.append($card);
				});
				$platGrid.removeAttr('hidden');
			}).fail(function (err) {
				showMsg($platError, err.message, 'bad');
				$reloadBtn.removeAttr('hidden');
			}).always(function () {
				$platLoading.attr('hidden', true);
			});
		}

		function schedulePoll() {
			stopPolling();
			pollCount = 0;
			function tick() {
				pollCount++;
				if (pollCount > maxPolls) {
					stopPolling();
					showMsg($feedback, i18n.qrTimeout || 'Pairing timed out.', 'warn');
					return;
				}
				post('uniom_wizard_link_verify', {}).done(function (data) {
					if (data.status === 'connected') {
						stopPolling();
						onConnected(data.credential, data.message);
					} else if (data.status === 'password_required') {
						stopPolling();
						$root.find('[data-role="link-password"]').val('');
						showPanel('password');
						showMsg($feedback, data.message, 'warn');
					} else {
						pollTimer = window.setTimeout(tick, 3000);
					}
				}).fail(function (err) {
					if (err.expired) {
						stopPolling();
						showMsg($feedback, err.message, 'bad');
					} else {
						pollTimer = window.setTimeout(tick, 4000);
					}
				});
			}
			pollTimer = window.setTimeout(tick, 3000);
		}

		function startLink(phoneVal, $btn) {
			if (!selectedPlatform || !selectedAuthType) {
				return;
			}
			showMsg($feedback, '');
			setBusy($btn, true, i18n.sending || 'Starting…');
			post('uniom_wizard_link_start', {
				platform: selectedPlatform.slug,
				kind: selectedAuthType.kind,
				start_method: selectedAuthType.start_method || '',
				api_endpoint: selectedAuthType.api_endpoint || '',
				resend_endpoint: selectedAuthType.resend_endpoint || '',
				requires_phone: selectedAuthType.requires_phone ? 1 : 0,
				phone: phoneVal || '',
				allow_duplicate: $dupCheck.is(':checked') ? 1 : 0,
				make_default: opts.makeDefault ? 1 : 0
			}).done(function (data) {
				if (data.flow === 'connected') {
					stopPolling();
					onConnected(data.credential, data.message);
					return;
				}
				if (data.flow === 'otp') {
					$root.find('[data-role="link-otp"]').val('');
					showPanel('otp-verify');
					showMsg($feedback, data.instructions || i18n.reauthOtpSent || 'Code sent.', 'ok');
				} else if (data.flow === 'password') {
					$root.find('[data-role="link-password"]').val('');
					showPanel('password');
				} else if (data.flow === 'qr' || data.flow === 'pair_code') {
					var $img = $root.find('[data-role="qr-img"]');
					var $qdata = $root.find('[data-role="qr-data"]');
					var $pcode = $root.find('[data-role="pair-code"]');
					$img.attr('hidden', true).attr('src', '');
					$qdata.attr('hidden', true).text('');
					$pcode.attr('hidden', true).text('');
					if (data.qr_image) {
						$img.attr('src', data.qr_image).removeAttr('hidden');
					} else if (data.qr_data) {
						$qdata.text(data.qr_data).removeAttr('hidden');
					}
					if (data.pair_code) {
						$pcode.text(data.pair_code).removeAttr('hidden');
					}
					$root.find('[data-role="qr-instructions"]').text(
						data.instructions || (data.flow === 'pair_code' ? (i18n.pairCodePrompt || '') : (i18n.qrPrompt || ''))
					);
					showPanel('qr');
					schedulePoll();
				} else if (data.flow === 'redirect') {
					$root.find('[data-role="redirect-instructions"]').text(data.instructions || i18n.redirectPrompt || '');
					if (data.redirect_url) {
						$root.find('[data-role="redirect-btn"]').attr('href', data.redirect_url).removeAttr('hidden');
					} else {
						$root.find('[data-role="redirect-btn"]').attr('hidden', true);
					}
					showPanel('redirect');
					if (data.session_id) {
						schedulePoll();
					}
				}
			}).fail(function (err) {
				if (err.can_dup) {
					$dupWrap.removeAttr('hidden');
				}
				showMsg($feedback, err.message, err.status === 504 ? 'warn' : 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		}

		// Events.
		$reloadBtn.on('click', function () { loadPlatforms(true); });
		$root.find('[data-action="link-back"]').on('click', function () {
			post('uniom_wizard_link_cancel', {});
			showStage('pick');
		});
		$authSelect.on('change', function () {
			var idx = parseInt($(this).val(), 10);
			if (selectedPlatform && selectedPlatform.auth_types && selectedPlatform.auth_types[idx]) {
				applyAuthType(selectedPlatform.auth_types[idx]);
			}
		});
		$root.find('[data-action="link-start"]').on('click', function () {
			startLink($root.find('[data-role="link-phone"]').val(), $(this));
		});
		$root.find('[data-action="link-start-alt"]').on('click', function () {
			startLink($root.find('[data-role="link-opt-phone"]').val(), $(this));
		});
		$root.find('[data-action="link-verify-otp"]').on('click', function () {
			var $btn = $(this);
			var otp = String($root.find('[data-role="link-otp"]').val() || '').trim();
			setBusy($btn, true, i18n.loading || 'Verifying…');
			showMsg($feedback, '');
			post('uniom_wizard_link_verify', { otp: otp }).done(function (data) {
				if (data.status === 'password_required') {
					// Never resend consumed OTP on 2FA step!
					$root.find('[data-role="link-otp"]').val('');
					$root.find('[data-role="link-password"]').val('');
					showPanel('password');
					showMsg($feedback, data.message, 'warn');
				} else if (data.status === 'connected') {
					stopPolling();
					onConnected(data.credential, data.message);
				} else {
					showMsg($feedback, data.message || i18n.waitingConfirm, 'warn');
				}
			}).fail(function (err) {
				showMsg($feedback, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
		$root.find('[data-action="link-verify-password"]').on('click', function () {
			var $btn = $(this);
			var pw = String($root.find('[data-role="link-password"]').val() || '');
			setBusy($btn, true, i18n.loading || 'Verifying…');
			showMsg($feedback, '');
			// Explicitly set password_step=1 and omit otp.
			post('uniom_wizard_link_verify', { password_step: 1, password: pw }).done(function (data) {
				if (data.status === 'connected') {
					stopPolling();
					onConnected(data.credential, data.message);
				} else {
					showMsg($feedback, data.message || i18n.failed, 'warn');
				}
			}).fail(function (err) {
				showMsg($feedback, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
		$root.find('[data-action="link-resend"]').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true, i18n.sending || 'Sending…');
			post('uniom_wizard_link_resend', {}).done(function (data) {
				showMsg($feedback, data.message, 'ok');
			}).fail(function (err) {
				showMsg($feedback, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
		$root.find('[data-action="link-submit-bot"]').on('click', function () {
			if (!selectedPlatform || !selectedAuthType) {
				return;
			}
			var $btn = $(this);
			var token = String($root.find('[data-role="link-token"]').val() || '').trim();
			setBusy($btn, true, i18n.loading || 'Connecting…');
			showMsg($feedback, '');
			post('uniom_wizard_link_bot', {
				platform: selectedPlatform.slug,
				token: token,
				api_endpoint: selectedAuthType.api_endpoint || '',
				api_body_field: selectedAuthType.api_body_field || 'bot_token',
				make_default: opts.makeDefault ? 1 : 0
			}).done(function (data) {
				$root.find('[data-role="link-token"]').val('');
				onConnected(data.credential, data.message);
			}).fail(function (err) {
				showMsg($feedback, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
		$root.find('[data-action="link-poll-now"]').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			post('uniom_wizard_link_verify', {}).done(function (data) {
				if (data.status === 'connected') {
					stopPolling();
					onConnected(data.credential, data.message);
				} else if (data.status === 'password_required') {
					stopPolling();
					showPanel('password');
					showMsg($feedback, data.message, 'warn');
				} else {
					showMsg($feedback, data.message || i18n.waitingConfirm, 'warn');
				}
			}).fail(function (err) {
				showMsg($feedback, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
		$root.find('[data-action="link-cancel"]').on('click', function () {
			stopPolling();
			post('uniom_wizard_link_cancel', {});
			showStage('pick');
		});

		return {
			load: loadPlatforms,
			reset: function () {
				stopPolling();
				showStage('pick');
				loadPlatforms(true);
			},
			stopPolling: stopPolling
		};
	}

	/* ------------------------------------------------------------------ */
	/* Setup Wizard                                                       */
	/* ------------------------------------------------------------------ */

	var wizardLinkFlow = null;
	var $wizard = $('#uniom-wizard');

	if ($wizard.length) {
		var wizGo = function (step) {
			$wizard.find('.uniom-wizard-panel').attr('hidden', true);
			$wizard.find('.uniom-wizard-panel[data-step-panel="' + step + '"]').removeAttr('hidden');
			$wizard.find('.uniom-steps li').each(function () {
				var s = parseInt($(this).attr('data-step'), 10);
				$(this).toggleClass('is-active', s === step).toggleClass('is-done', s < step);
			});
			if (step === 2 && wizardLinkFlow) {
				wizardLinkFlow.load(false);
			}
		};

		wizardLinkFlow = createLinkFlow($wizard.find('[data-link-flow="wizard"]'), {
			showExisting: true,
			makeDefault: true,
			onConnected: function (cred) {
				if (cred) {
					var $sum = $('#uniom-wiz-summary').empty();
					var $pill = $('<div>', { 'class': 'uniom-account-pill' });
					$pill.append(makePlatformIcon(cred.icon_url, cred.platform_name));
					$pill.append($('<strong>').text(cred.platform_name || cred.platform));
					$pill.append($('<span>', { dir: 'auto' }).text(cred.display_name || cred.phone_masked || ''));
					$pill.append($('<span>', { 'class': 'uniom-badge is-ok' }).text(i18n.defaultBadge || 'Default'));
					$sum.append($pill);
					$wizard.find('.uniom-chat-picker').each(function () {
						var pApi = $(this).data('pickerApi');
						if (pApi) {
							pApi.setCredentialId(cred.credential_id);
						}
					});
					Cfg.defaultCid = cred.credential_id;
				}
				wizGo(3);
			}
		});

		if (parseInt($wizard.attr('data-initial-step'), 10) === 2) {
			wizardLinkFlow.load(false);
		}

		// Gateway radio toggle.
		$wizard.find('input[name="uniom_wiz_gateway"]').on('change', function () {
			$('#uniom-wiz-custom-url-wrap').attr('hidden', $(this).val() !== 'custom');
		});

		// Auth mode segmented tabs with arrow key support.
		$wizard.find('.uniom-seg-btn').on('click', function () {
			var mode = $(this).attr('data-auth-mode');
			$wizard.find('.uniom-seg-btn').removeClass('is-active').attr('aria-selected', 'false');
			$(this).addClass('is-active').attr('aria-selected', 'true');
			$('#uniom-wiz-auth-otp').attr('hidden', mode !== 'otp');
			$('#uniom-wiz-auth-pat').attr('hidden', mode !== 'pat');
			showMsg($('#uniom-wiz-step1-msg'), '');
		}).on('keydown', function (e) {
			if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
				var $btns = $wizard.find('.uniom-seg-btn');
				var nextIdx = ($btns.index(this) + 1) % $btns.length;
				$btns.eq(nextIdx).trigger('focus').trigger('click');
			}
		});

		function wizGatewayPayload() {
			return {
				api_gateway: $wizard.find('input[name="uniom_wiz_gateway"]:checked').val() || 'iran',
				api_base: $('#uniom-wiz-api-base').val() || ''
			};
		}

		function sendLoginOtp($btn) {
			var payload = wizGatewayPayload();
			payload.phone = $('#uniom-wiz-phone').val() || '';
			showMsg($('#uniom-wiz-step1-msg'), '');
			setBusy($btn, true, i18n.sending || 'Sending…');
			post('uniom_wizard_send_otp', payload).done(function (data) {
				$('#uniom-wiz-otp-row').removeAttr('hidden');
				$('#uniom-wiz-otp').trigger('focus');
				showMsg($('#uniom-wiz-step1-msg'), data.message, 'ok');
			}).fail(function (err) {
				showMsg($('#uniom-wiz-step1-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		}

		$('#uniom-wiz-send-otp').on('click', function () { sendLoginOtp($(this)); });
		$('#uniom-wiz-resend-otp').on('click', function () { sendLoginOtp($(this)); });

		$('#uniom-wiz-verify-otp').on('click', function () {
			var $btn = $(this);
			showMsg($('#uniom-wiz-step1-msg'), '');
			setBusy($btn, true, i18n.loading || 'Signing in…');
			post('uniom_wizard_verify_otp', { otp: $('#uniom-wiz-otp').val() || '' }).done(function () {
				Cfg.hasPat = true;
				wizGo(2);
				wizardLinkFlow.load(true);
			}).fail(function (err) {
				showMsg($('#uniom-wiz-step1-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$('#uniom-wiz-save-pat').on('click', function () {
			var $btn = $(this);
			var payload = wizGatewayPayload();
			payload.pat = $('#uniom-wiz-pat').val() || '';
			showMsg($('#uniom-wiz-step1-msg'), '');
			setBusy($btn, true, i18n.loading || 'Verifying…');
			post('uniom_wizard_save_pat', payload).done(function () {
				$('#uniom-wiz-pat').val('');
				Cfg.hasPat = true;
				wizGo(2);
				wizardLinkFlow.load(true);
			}).fail(function (err) {
				showMsg($('#uniom-wiz-step1-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$wizard.on('click', '[data-wiz-goto]', function () {
			wizGo(parseInt($(this).attr('data-wiz-goto'), 10));
		});

		function finishWizard(nextTarget, $btn) {
			var adminApi = $wizard.find('[data-picker-id="wizard-admin"]').data('pickerApi');
			var channelApi = $wizard.find('[data-picker-id="wizard-channels"]').data('pickerApi');
			var adminItems = adminApi ? adminApi.getItems() : [];
			var channelItems = channelApi ? channelApi.getItems() : [];
			setBusy($btn, true, i18n.saving || 'Saving…');
			showMsg($('#uniom-wiz-step3-msg'), '');
			post('uniom_wizard_finish', {
				save_destinations: 1,
				admin_chats: adminItems,
				default_channels: channelItems,
				next: nextTarget
			}).done(function (data) {
				window.location.href = (data && data.redirect) || (Cfg.urls && Cfg.urls.dashboard) || window.location.href;
			}).fail(function (err) {
				showMsg($('#uniom-wiz-step3-msg'), err.message, 'bad');
				setBusy($btn, false);
			});
		}

		$('#uniom-wiz-finish').on('click', function () { finishWizard('dashboard', $(this)); });
		$('#uniom-wiz-finish-notifs').on('click', function () { finishWizard('notifications', $(this)); });
	}

	/* ------------------------------------------------------------------ */
	/* Dashboard: Queue, Usage & Billing, Test Message                    */
	/* ------------------------------------------------------------------ */

	$('#uniom-process-queue-btn').on('click', function () {
		var $btn = $(this);
		setBusy($btn, true, i18n.loading || 'Processing…');
		showMsg($('#uniom-queue-msg'), '');
		post('uniom_queue_process', {}).done(function (data) {
			var st = data.stats || {};
			var cts = data.counts || {};
			$('#uniom-dash-queue-pending').text(locDigits(cts.pending != null ? cts.pending : 0));
			$('#uniom-dash-queue-failed').text(locDigits(cts.failed != null ? cts.failed : 0));
			$('#uniom-dash-queue-uncertain').text(locDigits(data.uncertain != null ? data.uncertain : 0));
			var msg = (i18n.queueProcessed || 'Processed: %1$s sent, %2$s retried, %3$s failed, %4$s uncertain.')
				.replace('%1$s', locDigits(st.sent || 0))
				.replace('%2$s', locDigits(st.retried || 0))
				.replace('%3$s', locDigits(st.failed || 0))
				.replace('%4$s', locDigits(st.uncertain || 0));
			showMsg($('#uniom-queue-msg'), msg, 'ok');
		}).fail(function (err) {
			showMsg($('#uniom-queue-msg'), err.message, 'bad');
		}).always(function () {
			setBusy($btn, false);
		});
	});

	$('#uniom-test-send-btn').on('click', function () {
		var $btn = $(this);
		setBusy($btn, true, i18n.sending || 'Sending…');
		showMsg($('#uniom-test-send-msg'), '');
		post('uniom_test_send', {
			credential_id: $('#uniom-test-account').val() || 0,
			chat_id: $('#uniom-test-to').val() || '',
			text: $('#uniom-test-text').val() || ''
		}).done(function (data) {
			showMsg($('#uniom-test-send-msg'), data.message, data.kind || 'ok');
		}).fail(function (err) {
			showMsg($('#uniom-test-send-msg'), err.message, 'bad');
		}).always(function () {
			setBusy($btn, false);
		});
	});

	var $usageCard = $('#uniom-usage-card');
	if ($usageCard.length && $usageCard.attr('data-has-pat') === '1') {
		var $usageBody = $('#uniom-usage-body');
		var $usagePeriod = $('#uniom-usage-period');

		var loadUsage = function (force, period) {
			$usageBody.empty().append(
				$('<p>', { 'class': 'uniom-muted-text' }).append(
					$('<span>', { 'class': 'spinner is-active', 'aria-hidden': 'true' }),
					' ',
					i18n.loading || 'Loading…'
				)
			);
			post('uniom_usage', { force: force ? 1 : 0, period: period || '' }).done(function (d) {
				$usageBody.empty();

				// Populate period dropdown.
				if (Array.isArray(d.periods) && d.periods.length) {
					$usagePeriod.empty();
					d.periods.forEach(function (p) {
						$usagePeriod.append($('<option>', {
							value: p.key,
							selected: p.key === d.period
						}).text(p.label || p.key));
					});
					$usagePeriod.removeAttr('hidden');
				}

				if (d.billing_suspended) {
					$usageBody.append($('<div>', { 'class': 'uniom-usage-banner is-bad', role: 'alert' }).text(i18n.billingSuspended || 'Billing suspended.'));
				}
				if (d.billing_disabled) {
					$usageBody.append($('<div>', { 'class': 'uniom-usage-banner is-warn' }).text(i18n.billingDisabled || 'Billing disabled on this gateway.'));
				}

				// Plan badge row.
				var plan = d.plan || {};
				var planBadgeText = plan.is_payg ? (i18n.paygPlan || 'Pay-as-you-go') : (plan.name || (plan.is_free ? (i18n.freePlan || 'Free') : ''));
				if (planBadgeText) {
					$usageBody.append(
						$('<div>', { style: 'margin-bottom:10px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;' }).append(
							$('<span>', { 'class': 'uniom-badge ' + (plan.is_payg ? 'is-brand' : 'is-neutral') }).text(planBadgeText),
							d.cached_at ? $('<span>', { 'class': 'description' }).text(d.cached_at) : ''
						)
					);
				}

				// Metric boxes.
				var u = d.usage || {};
				var $metrics = $('<div>', { 'class': 'uniom-usage-metrics' });

				var $msgBox = $('<div>', { 'class': 'uniom-metric-box' });
				$msgBox.append($('<div>', { 'class': 'uniom-metric-title' }).text(i18n.messages || 'Messages'));
				var limitLabel = (u.messages_limit == null) ? (i18n.unlimited || 'Unlimited') : fmtNum(u.messages_limit);
				$msgBox.append($('<div>', { 'class': 'uniom-metric-val' }).text(fmtNum(u.messages_sent || 0) + ' / ' + limitLabel));
				if (u.messages_limit != null && u.messages_limit > 0) {
					var pct = Math.min(100, Math.round(((u.messages_sent || 0) / u.messages_limit) * 100));
					var mCls = pct >= 95 ? 'is-bad' : (pct >= 80 ? 'is-warn' : '');
					$msgBox.append($('<div>', { 'class': 'uniom-meter ' + mCls }).append($('<span>').css('width', pct + '%')));
				}
				$metrics.append($msgBox);

				var $voiceBox = $('<div>', { 'class': 'uniom-metric-box' });
				$voiceBox.append($('<div>', { 'class': 'uniom-metric-title' }).text(i18n.voiceMinutes || 'Voice minutes'));
				var vLim = u.voice_limit != null ? ' / ' + fmtNum(u.voice_limit) : '';
				$voiceBox.append($('<div>', { 'class': 'uniom-metric-val' }).text(fmtNum(u.voice_minutes || 0) + vLim));
				$metrics.append($voiceBox);

				if (u.api_ops > 0) {
					var $opsBox = $('<div>', { 'class': 'uniom-metric-box' });
					$opsBox.append($('<div>', { 'class': 'uniom-metric-title' }).text(i18n.apiOps || 'API calls'));
					$opsBox.append($('<div>', { 'class': 'uniom-metric-val' }).text(fmtNum(u.api_ops)));
					$metrics.append($opsBox);
				}

				if (!d.billing_disabled && d.wallet && d.wallet.balance != null) {
					var $wBox = $('<div>', { 'class': 'uniom-metric-box' });
					$wBox.append($('<div>', { 'class': 'uniom-metric-title' }).text(i18n.walletBalance || 'Wallet balance'));
					$wBox.append($('<div>', { 'class': 'uniom-metric-val' }).text(fmtNum(d.wallet.balance) + ' ' + (d.wallet.currency || '')));
					$metrics.append($wBox);
				}

				if (!d.billing_disabled && d.money && d.money.total != null) {
					var $mBox = $('<div>', { 'class': 'uniom-metric-box' });
					$mBox.append($('<div>', { 'class': 'uniom-metric-title' }).text(i18n.periodCost || 'Period cost'));
					$mBox.append($('<div>', { 'class': 'uniom-metric-val' }).text(fmtNum(d.money.total) + ' ' + (d.money.currency || '')));
					$metrics.append($mBox);
				}

				$usageBody.append($metrics);

				// Per-account connection costs table.
				if (Array.isArray(d.accounts) && d.accounts.length) {
					$usageBody.append($('<h3>', { 'class': 'uniom-subheading' }).text(i18n.accountCosts || 'Per-account costs'));
					var $scroll = $('<div>', { 'class': 'uniom-table-scroll' });
					var $tbl = $('<table>', { 'class': 'widefat striped', style: 'border:0;' });
					$tbl.append($('<thead>').append($('<tr>').append(
						$('<th>').text(i18n.account || 'Account'),
						$('<th>').text(i18n.messages || 'Messages'),
						$('<th>').text(i18n.dailyCost || 'Daily cost'),
						$('<th>').text(i18n.totalCost || 'Total cost')
					)));
					var $tb = $('<tbody>');
					d.accounts.forEach(function (a) {
						var $ac = $('<div>', { 'class': 'uniom-log-account' })
							.append(makePlatformIcon(a.icon_url, a.platform_name))
							.append($('<span>', { dir: 'auto' }).text(a.label || a.platform_name));
						$tb.append($('<tr>').append(
							$('<td>').append($ac),
							$('<td>').text(fmtNum(a.messages || 0)),
							$('<td>').text(a.daily_cost != null ? (fmtNum(a.daily_cost) + ' ' + (a.currency || '')) : '—'),
							$('<td>').text(a.total_cost != null ? (fmtNum(a.total_cost) + ' ' + (a.currency || '')) : '—')
						));
					});
					$tbl.append($tb);
					$scroll.append($tbl);
					$usageBody.append($scroll);
				}
			}).fail(function (err) {
				$usageBody.empty().append($('<div>', { 'class': 'uniom-inline-msg is-bad' }).text(err.message));
			});
		};

		loadUsage(false, '');
		$('#uniom-usage-refresh').on('click', function () {
			loadUsage(true, $usagePeriod.val() || '');
		});
		$usagePeriod.on('change', function () {
			loadUsage(false, $usagePeriod.val() || '');
		});
	}

	/* ------------------------------------------------------------------ */
	/* Connected Accounts                                                 */
	/* ------------------------------------------------------------------ */

	var modalLinkFlow = null;
	var $accountsList = $('#uniom-accounts-list');

	if ($accountsList.length) {
		var $acctMsg = $('#uniom-accounts-msg');

		var loadAccounts = function () {
			$accountsList.empty().append(
				$('<p>', { 'class': 'uniom-muted-text' }).append(
					$('<span>', { 'class': 'spinner is-active', 'aria-hidden': 'true' }),
					' ',
					i18n.loading || 'Loading…'
				)
			);
			post('uniom_accounts_list', {}).done(function (data) {
				var list = (data && data.accounts) || [];
				var hasPat = !!(data && data.has_pat);
				$accountsList.empty();

				if (!list.length) {
					$accountsList.append(
						$('<div>', { 'class': 'uniom-empty-state' }).append(
							$('<strong>').text(i18n.noAccounts || 'No accounts connected yet.'),
							$('<span>').text(i18n.noAccountsHint || '')
						)
					);
					return;
				}

				list.forEach(function (a) {
					var $row = $('<div>', { 'class': 'uniom-account-row' });
					var $main = $('<div>', { 'class': 'uniom-account-main' });
					$main.append(makePlatformIcon(a.icon_url, a.platform_name));

					var $info = $('<div>', { 'class': 'uniom-account-info' });
					var $title = $('<strong>');
					$title.append($('<span>', { dir: 'auto' }).text(a.display_name || a.platform_name));
					if (a.is_default) {
						$title.append($('<span>', { 'class': 'uniom-badge is-brand' }).text(i18n.defaultBadge || 'Default'));
					}
					if (!a.enabled || a.status === 'paused') {
						$title.append($('<span>', { 'class': 'uniom-badge is-warn' }).text(i18n.pausedBadge || 'Paused'));
					} else if (a.status === 'expired' || a.status === 'unauthorized' || a.status === 'needs_reauth') {
						$title.append($('<span>', { 'class': 'uniom-badge is-bad' }).text(i18n.expiredBadge || 'Needs re-auth'));
					} else if (!a.has_key) {
						$title.append($('<span>', { 'class': 'uniom-badge is-warn' }).text(i18n.noKeyBadge || 'No API key'));
					} else {
						$title.append($('<span>', { 'class': 'uniom-badge is-ok' }).text(i18n.activeBadge || 'Active'));
					}
					$info.append($title);

					var $meta = $('<div>', { 'class': 'uniom-account-meta' });
					$meta.append($('<span>').text(a.platform_name || a.platform));
					if (a.phone_masked) {
						$meta.append($('<span>', { dir: 'ltr' }).text(a.phone_masked));
					}
					if (a.key_masked) {
						$meta.append($('<code>', { dir: 'ltr' }).text(a.key_masked));
					}
					$info.append($meta);
					$main.append($info);
					$row.append($main);

					var $actions = $('<div>', { 'class': 'uniom-account-actions' });

					if (hasPat) {
						var $pwr = $('<button>', { type: 'button', 'class': 'button button-small' + (a.enabled ? '' : ' uniom-btn-resume') })
							.text(a.enabled ? (i18n.powerOff || 'Pause') : (i18n.powerOn || 'Resume'));
						$pwr.on('click', function () {
							setBusy($pwr, true);
							post('uniom_account_power', { credential_id: a.id, enabled: a.enabled ? 0 : 1 }).done(function (res) {
								showMsg($acctMsg, res.message, 'ok');
								loadAccounts();
							}).fail(function (err) {
								showMsg($acctMsg, err.message, 'bad');
								setBusy($pwr, false);
							});
						});
						$actions.append($pwr);
					}

					var $test = $('<button>', { type: 'button', 'class': 'button button-small' }).text(i18n.test || 'Test');
					$test.on('click', function () {
						setBusy($test, true);
						post('uniom_account_test', { credential_id: a.id }).done(function (res) {
							showMsg($acctMsg, res.message, 'ok');
						}).fail(function (err) {
							showMsg($acctMsg, err.message, 'bad');
						}).always(function () {
							setBusy($test, false);
						});
					});
					$actions.append($test);

					if (hasPat) {
						var $reauth = $('<button>', { type: 'button', 'class': 'button button-small' }).text(i18n.reauth || 'Re-auth');
						$reauth.on('click', function () {
							$('#uniom-reauth-cid').val(a.id);
							$('#uniom-reauth-platform').val(a.platform);
							$('#uniom-reauth-account-label').text((a.platform_name || a.platform) + ' · ' + (a.display_name || '#' + a.id));
							$('#uniom-reauth-bot-pane').attr('hidden', !a.is_bot);
							$('#uniom-reauth-otp-pane').attr('hidden', !!a.is_bot);
							$('#uniom-reauth-verify-wrap').attr('hidden', true);
							$('#uniom-reauth-2fa-wrap').attr('hidden', true);
							$('#uniom-reauth-otp, #uniom-reauth-password, #uniom-reauth-bot-token').val('');
							showMsg($('#uniom-reauth-msg'), '');
							openModal('uniom-reauth-modal');
						});
						$actions.append($reauth);
					}

					if (!a.is_default) {
						var $def = $('<button>', { type: 'button', 'class': 'button button-small' }).text(i18n.setDefault || 'Set default');
						$def.on('click', function () {
							setBusy($def, true);
							post('uniom_account_default', { credential_id: a.id }).done(function (res) {
								showMsg($acctMsg, res.message, 'ok');
								loadAccounts();
							}).fail(function (err) {
								showMsg($acctMsg, err.message, 'bad');
								setBusy($def, false);
							});
						});
						$actions.append($def);
					}

					// Inline unlink confirm (zero window.confirm).
					var $confirmWrap = $('<span>', { 'class': 'uniom-inline-confirm-wrap' });
					var $unlink = $('<button>', { type: 'button', 'class': 'button button-small uniom-btn-danger' }).text(i18n.unlink || 'Unlink');
					var $confirmBar = $('<span>', { 'class': 'uniom-inline-confirm', hidden: true });
					$confirmBar.append($('<span>').text(i18n.confirmUnlink || 'Unlink this account?'));
					var $yes = $('<button>', { type: 'button', 'class': 'button button-small button-link-delete' }).text(i18n.confirmBtn || 'Confirm');
					var $no = $('<button>', { type: 'button', 'class': 'button-link' }).text(i18n.cancelBtn || 'Cancel');
					$confirmBar.append($yes, $no);
					$unlink.on('click', function () {
						$unlink.attr('hidden', true);
						$confirmBar.removeAttr('hidden');
						$no.trigger('focus');
					});
					$no.on('click', function () {
						$confirmBar.attr('hidden', true);
						$unlink.removeAttr('hidden').trigger('focus');
					});
					$yes.on('click', function () {
						setBusy($yes, true);
						post('uniom_account_delete', { credential_id: a.id }).done(function (res) {
							showMsg($acctMsg, res.message, 'ok');
							loadAccounts();
						}).fail(function (err) {
							showMsg($acctMsg, err.message, 'bad');
							setBusy($yes, false);
						});
					});
					$confirmWrap.append($unlink, $confirmBar);
					$actions.append($confirmWrap);

					$row.append($actions);
					$accountsList.append($row);
				});
			}).fail(function (err) {
				$accountsList.empty().append($('<div>', { 'class': 'uniom-inline-msg is-bad' }).text(err.message));
			});
		};

		loadAccounts();
		$('#uniom-accounts-refresh').on('click', loadAccounts);

		// Add Account Modal reusing Wizard LinkFlow.
		var $modalFlowEl = $('#uniom-add-account-modal [data-link-flow="modal"]');
		if ($modalFlowEl.length) {
			modalLinkFlow = createLinkFlow($modalFlowEl, {
				showExisting: false,
				makeDefault: false,
				onConnected: function (cred, msg) {
					closeModal('uniom-add-account-modal');
					showMsg($acctMsg, msg || i18n.connected || 'Connected.', 'ok');
					loadAccounts();
				}
			});
		}

		$('#uniom-add-account-btn, #uniom-add-account-top').on('click', function () {
			openModal('uniom-add-account-modal');
			if (modalLinkFlow) {
				modalLinkFlow.reset();
			}
		});

		// Re-auth Modal actions.
		$('#uniom-reauth-bot-submit').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			post('uniom_account_reauth_token', {
				credential_id: $('#uniom-reauth-cid').val(),
				platform: $('#uniom-reauth-platform').val(),
				bot_token: $('#uniom-reauth-bot-token').val()
			}).done(function (res) {
				$('#uniom-reauth-bot-token').val('');
				closeModal('uniom-reauth-modal');
				showMsg($acctMsg, res.message, 'ok');
				loadAccounts();
			}).fail(function (err) {
				showMsg($('#uniom-reauth-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$('#uniom-reauth-start-btn').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			showMsg($('#uniom-reauth-msg'), '');
			post('uniom_account_reauth_start', {
				credential_id: $('#uniom-reauth-cid').val(),
				platform: $('#uniom-reauth-platform').val(),
				phone: $('#uniom-reauth-phone').val()
			}).done(function (res) {
				if (res.password_required) {
					$('#uniom-reauth-2fa-wrap').removeAttr('hidden');
				} else {
					$('#uniom-reauth-verify-wrap').removeAttr('hidden');
				}
				showMsg($('#uniom-reauth-msg'), res.message, 'ok');
			}).fail(function (err) {
				showMsg($('#uniom-reauth-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$('#uniom-reauth-verify-btn').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			post('uniom_account_reauth_verify', {
				credential_id: $('#uniom-reauth-cid').val(),
				otp: $('#uniom-reauth-otp').val()
			}).done(function (res) {
				if (res.status === 'password_required') {
					$('#uniom-reauth-otp').val('');
					$('#uniom-reauth-verify-wrap').attr('hidden', true);
					$('#uniom-reauth-2fa-wrap').removeAttr('hidden');
					showMsg($('#uniom-reauth-msg'), res.message, 'warn');
				} else {
					closeModal('uniom-reauth-modal');
					showMsg($acctMsg, res.message, 'ok');
					loadAccounts();
				}
			}).fail(function (err) {
				showMsg($('#uniom-reauth-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$('#uniom-reauth-resend-btn').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			post('uniom_account_reauth_resend', {
				credential_id: $('#uniom-reauth-cid').val()
			}).done(function (res) {
				showMsg($('#uniom-reauth-msg'), res.message, 'ok');
			}).fail(function (err) {
				showMsg($('#uniom-reauth-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		$('#uniom-reauth-2fa-btn').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			// password_step=1: never resend consumed OTP.
			post('uniom_account_reauth_verify', {
				credential_id: $('#uniom-reauth-cid').val(),
				password_step: 1,
				password: $('#uniom-reauth-password').val()
			}).done(function (res) {
				$('#uniom-reauth-password').val('');
				closeModal('uniom-reauth-modal');
				showMsg($acctMsg, res.message, 'ok');
				loadAccounts();
			}).fail(function (err) {
				showMsg($('#uniom-reauth-msg'), err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* Notifications: Accordions, Templates, Live Preview, Dry-Run        */
	/* ------------------------------------------------------------------ */

	function renderSampleTemplate(tpl) {
		var sample = Cfg.sampleData || {};
		var out = String(tpl || '').replace(/\{([a-z0-9_]+)\}/gi, function (match, key) {
			return Object.prototype.hasOwnProperty.call(sample, key) ? String(sample[key]) : '';
		});
		out = out.replace(/\n{3,}/g, '\n\n').trim();
		return out || (i18n.emptyPreview || '(empty)');
	}

	function updateAccordionPreview($acc) {
		var activePane = $acc.find('.uniom-tpl-tab.is-active').attr('data-tpl-target') || 'team';
		var $ta = $acc.find('textarea[data-preview-role="' + activePane + '"]');
		var $bubble = $acc.find('[data-role="preview-bubble"]');
		if ($ta.length && $bubble.length) {
			$bubble.text(renderSampleTemplate($ta.val()));
		}
	}

	$(document).on('click', '.uniom-accordion-toggle', function () {
		var $btn = $(this);
		var expanded = $btn.attr('aria-expanded') === 'true';
		var targetId = $btn.attr('aria-controls');
		var $body = $('#' + targetId);
		$btn.attr('aria-expanded', expanded ? 'false' : 'true');
		if (expanded) {
			$body.attr('hidden', true);
		} else {
			$body.removeAttr('hidden');
			updateAccordionPreview($btn.closest('.uniom-accordion'));
		}
	});

	$(document).on('change', '.uniom-event-account-select', function () {
		var cid = parseInt($(this).val(), 10) || Cfg.defaultCid || 0;
		var $picker = $(this).closest('.uniom-accordion-body').find('.uniom-chat-picker');
		var api = $picker.data('pickerApi');
		if (api) {
			api.setCredentialId(cid);
		}
	});

	$(document).on('click', '.uniom-tpl-tab', function () {
		var $tab = $(this);
		var $acc = $tab.closest('.uniom-accordion');
		var target = $tab.attr('data-tpl-target');
		$acc.find('.uniom-tpl-tab').removeClass('is-active').attr('aria-selected', 'false');
		$tab.addClass('is-active').attr('aria-selected', 'true');
		$acc.find('[data-tpl-pane]').attr('hidden', true);
		$acc.find('[data-tpl-pane="' + target + '"]').removeAttr('hidden');
		$acc.find('[data-role="preview-source"]').text('');
		updateAccordionPreview($acc);
	}).on('keydown', '.uniom-tpl-tab', function (e) {
		if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
			var $tabs = $(this).closest('[role="tablist"]').find('.uniom-tpl-tab');
			if ($tabs.length > 1) {
				var idx = ($tabs.index(this) + 1) % $tabs.length;
				$tabs.eq(idx).trigger('focus').trigger('click');
			}
		}
	});

	$(document).on('input', '.uniom-tpl-textarea', function () {
		updateAccordionPreview($(this).closest('.uniom-accordion'));
	});

	$(document).on('click', '.uniom-token-chip', function () {
		var token = $(this).attr('data-token') || '';
		var $acc = $(this).closest('.uniom-accordion');
		var activePane = $acc.find('.uniom-tpl-tab.is-active').attr('data-tpl-target') || 'team';
		var ta = $acc.find('textarea[data-preview-role="' + activePane + '"]').get(0);
		if (!ta || !token) {
			return;
		}
		var start = ta.selectionStart || 0;
		var end = ta.selectionEnd || 0;
		var val = ta.value;
		ta.value = val.slice(0, start) + token + val.slice(end);
		ta.focus();
		if (ta.setSelectionRange) {
			ta.setSelectionRange(start + token.length, start + token.length);
		}
		updateAccordionPreview($acc);
	});

	$(document).on('click', '[data-action="dry-run-preview"]', function () {
		var $btn = $(this);
		var $acc = $btn.closest('.uniom-accordion');
		var ev = $btn.attr('data-event');
		var activePane = $acc.find('.uniom-tpl-tab.is-active').attr('data-tpl-target') || 'team';
		setBusy($btn, true, i18n.loading || 'Loading…');
		post('uniom_event_preview', {
			event: ev,
			template_team: $acc.find('textarea[data-preview-role="team"]').val() || '',
			template_customer: $acc.find('textarea[data-preview-role="customer"]').val() || ''
		}).done(function (data) {
			var txt = activePane === 'customer' ? data.customer : data.team;
			$acc.find('[data-role="preview-bubble"]').text(txt || (i18n.emptyPreview || '(empty)'));
			$acc.find('[data-role="preview-source"]').text((i18n.previewSource || 'Source:') + ' ' + (data.source || ''));
		}).fail(function (err) {
			$acc.find('[data-role="preview-source"]').text(err.message);
		}).always(function () {
			setBusy($btn, false);
		});
	});

	/* ------------------------------------------------------------------ */
	/* Logs Table                                                         */
	/* ------------------------------------------------------------------ */

	var $logsTbody = $('#uniom-logs-tbody');
	if ($logsTbody.length) {
		var logState = { page: 1, totalPages: 1 };
		var $logsMsg = $('#uniom-logs-msg');

		var statusBadgeClass = function (status, dstate) {
			if (status === 'sent' || dstate === 'delivered' || dstate === 'read' || dstate === 'seen') {
				return 'is-ok';
			}
			if (status === 'failed') {
				return 'is-bad';
			}
			if (status === 'uncertain' || status === 'retrying') {
				return 'is-warn';
			}
			return 'is-neutral';
		};

		var loadLogs = function (page) {
			logState.page = Math.max(1, page || 1);
			$logsTbody.empty().append(
				$('<tr>').append($('<td>', { colspan: 8, 'class': 'uniom-muted-text' }).text(i18n.loading || 'Loading…'))
			);
			post('uniom_logs_query', {
				status: $('#uniom-log-status').val() || 'all',
				event: $('#uniom-log-event').val() || 'all',
				credential_id: $('#uniom-log-account').val() || 0,
				search: $('#uniom-log-search').val() || '',
				page: logState.page,
				per_page: 25
			}).done(function (data) {
				var items = (data && data.items) || [];
				logState.page = data.page || 1;
				logState.totalPages = data.total_pages || 1;

				$('#uniom-logs-total').text((i18n.totalItems || '%s items').replace('%s', locDigits(data.total || 0)));
				$('#uniom-logs-page-info').text(
					(i18n.pageOf || 'Page %1$s of %2$s')
						.replace('%1$s', locDigits(logState.page))
						.replace('%2$s', locDigits(logState.totalPages))
				);

				$('[data-log-page="first"], [data-log-page="prev"]').prop('disabled', logState.page <= 1);
				$('[data-log-page="next"], [data-log-page="last"]').prop('disabled', logState.page >= logState.totalPages);

				$logsTbody.empty();
				if (!items.length) {
					$logsTbody.append(
						$('<tr>').append($('<td>', { colspan: 8, 'class': 'uniom-muted-text' }).text(i18n.noLogs || 'No log entries.'))
					);
					return;
				}

				items.forEach(function (row) {
					var $tr = $('<tr>');
					$tr.append($('<td>').text(row.created_fmt || ''));
					$tr.append($('<td>').text(row.event_label || row.event));

					// Status + read ticks + uncertain tooltip.
					var stKey = (row.status === 'sent' && (row.delivery_state === 'read' || row.delivery_state === 'seen'))
						? 'read'
						: ((row.status === 'sent' && row.delivery_state === 'delivered') ? 'delivered' : row.status);
					var stLabel = (i18n.statusLabels && i18n.statusLabels[stKey]) || stKey;
					var $stBadge = $('<span>', {
						'class': 'uniom-badge ' + statusBadgeClass(row.status, row.delivery_state)
					}).text(stLabel);
					if (row.status === 'uncertain') {
						$stBadge.attr('title', i18n.uncertainTip || '');
					}
					var $stTd = $('<td>').append($stBadge);
					if (row.status === 'sent' && i18n.statusIcons && i18n.statusIcons[stKey]) {
						$stTd.append($('<span>', {
							'class': 'uniom-ticks' + (stKey === 'read' ? ' is-read' : ''),
							'aria-hidden': 'true'
						}).text(i18n.statusIcons[stKey]));
					}
					$tr.append($stTd);

					// Account.
					var $acct = $('<div>', { 'class': 'uniom-log-account' });
					if (row.account_icon) {
						$acct.append($('<img>', { src: row.account_icon, alt: '', loading: 'lazy' }));
					}
					$acct.append($('<span>', { dir: 'auto' }).text(row.account_label || ''));
					$tr.append($('<td>').append($acct));

					// Recipient (dir="auto").
					var $recTd = $('<td>');
					$recTd.append($('<div>', { dir: 'auto' }).text(row.recipient || ''));
					if (row.recipient_sub) {
						$recTd.append($('<div>', { 'class': 'description', dir: 'ltr' }).text(row.recipient_sub));
					}
					$tr.append($recTd);

					// Expandable message cell (accessible button).
					var $msgTd = $('<td>');
					$msgTd.append($('<div>', { dir: 'auto' }).text(row.text_snippet || ''));
					if (row.text && row.text.length > (row.text_snippet || '').length) {
						var fullId = 'uniom-log-msg-' + row.id;
						var $full = $('<div>', { id: fullId, 'class': 'uniom-msg-full', dir: 'auto', hidden: true }).text(row.text);
						var $exp = $('<button>', {
							type: 'button',
							'class': 'uniom-msg-expand-btn',
							'aria-expanded': 'false',
							'aria-controls': fullId
						}).text(i18n.showMessage || 'View message');
						$exp.on('click', function () {
							var isOpen = $exp.attr('aria-expanded') === 'true';
							$exp.attr('aria-expanded', isOpen ? 'false' : 'true');
							$exp.text(isOpen ? (i18n.showMessage || 'View message') : (i18n.hideMessage || 'Hide message'));
							$full.attr('hidden', isOpen);
						});
						$msgTd.append($exp, $full);
					}
					$tr.append($msgTd);

					// Error.
					$tr.append($('<td>').append(row.error ? $('<span>', { 'class': 'uniom-error-text', dir: 'auto' }).text(row.error) : ''));

					// Actions (1-click Retry).
					var $actTd = $('<td>');
					if (row.can_retry) {
						var $retry = $('<button>', { type: 'button', 'class': 'button button-small' }).text(i18n.retry || 'Retry');
						$retry.on('click', function () {
							setBusy($retry, true);
							post('uniom_log_retry', { log_id: row.id }).done(function (res) {
								showMsg($logsMsg, res.message, 'ok');
								loadLogs(logState.page);
							}).fail(function (err) {
								showMsg($logsMsg, err.message, 'bad');
								setBusy($retry, false);
							});
						});
						$actTd.append($retry);
					}
					$tr.append($actTd);
					$logsTbody.append($tr);
				});
			}).fail(function (err) {
				$logsTbody.empty().append($('<tr>').append($('<td>', { colspan: 8, 'class': 'uniom-error-text' }).text(err.message)));
			});
		};

		loadLogs(1);
		$('#uniom-logs-apply').on('click', function () { loadLogs(1); });
		$('#uniom-log-status, #uniom-log-event, #uniom-log-account').on('change', function () { loadLogs(1); });
		$('#uniom-log-search').on('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				loadLogs(1);
			}
		});

		$('[data-log-page]').on('click', function () {
			var dir = $(this).attr('data-log-page');
			if (dir === 'first') { loadLogs(1); }
			else if (dir === 'prev') { loadLogs(logState.page - 1); }
			else if (dir === 'next') { loadLogs(logState.page + 1); }
			else if (dir === 'last') { loadLogs(logState.totalPages); }
		});

		$('#uniom-logs-refresh-states').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true, i18n.loading || 'Refreshing…');
			post('uniom_logs_refresh_states', {}).done(function (res) {
				showMsg($logsMsg, res.message, 'ok');
				loadLogs(logState.page);
			}).fail(function (err) {
				showMsg($logsMsg, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});

		// Inline confirm for Clear old logs.
		$('#uniom-logs-clear-trigger').on('click', function () {
			$(this).attr('hidden', true);
			$('#uniom-logs-clear-confirm').removeAttr('hidden');
			$('#uniom-logs-clear-no').trigger('focus');
		});
		$('#uniom-logs-clear-no').on('click', function () {
			$('#uniom-logs-clear-confirm').attr('hidden', true);
			$('#uniom-logs-clear-trigger').removeAttr('hidden').trigger('focus');
		});
		$('#uniom-logs-clear-yes').on('click', function () {
			var $btn = $(this);
			setBusy($btn, true);
			post('uniom_logs_clear', { days: 30 }).done(function (res) {
				$('#uniom-logs-clear-confirm').attr('hidden', true);
				$('#uniom-logs-clear-trigger').removeAttr('hidden');
				showMsg($logsMsg, res.message, 'ok');
				loadLogs(1);
			}).fail(function (err) {
				showMsg($logsMsg, err.message, 'bad');
			}).always(function () {
				setBusy($btn, false);
			});
		});
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                           */
	/* ------------------------------------------------------------------ */

	$('input[name="api_gateway"]').on('change', function () {
		$('#uniom-set-custom-url-wrap').attr('hidden', $(this).val() !== 'custom');
	});

	$('#uniom-health-check-btn').on('click', function () {
		var $btn = $(this);
		setBusy($btn, true, i18n.loading || 'Checking…');
		post('uniom_health_check', {}).done(function (res) {
			showMsg($('#uniom-health-msg'), res.message, 'ok');
		}).fail(function (err) {
			showMsg($('#uniom-health-msg'), err.message, 'bad');
		}).always(function () {
			setBusy($btn, false);
		});
	});

	$('#uniom-webhook-toggle-btn').on('click', function () {
		var $btn = $(this);
		var cur = $btn.attr('data-mode') || 'poll';
		var enable = cur !== 'webhook';
		setBusy($btn, true, i18n.loading || 'Updating…');
		showMsg($('#uniom-webhook-msg'), '');
		post('uniom_webhook_set', { enable: enable ? 1 : 0 }).done(function (res) {
			var newMode = res.mode || (enable ? 'webhook' : 'poll');
			$btn.attr('data-mode', newMode);
			$btn.data('origLabel', newMode === 'webhook' ? (i18n.disableWebhook || 'Switch to polling') : (i18n.enableWebhook || 'Switch to webhook'));
			$('#uniom-webhook-badge')
				.removeClass('is-ok is-neutral')
				.addClass(newMode === 'webhook' ? 'is-ok' : 'is-neutral')
				.text(newMode === 'webhook' ? (i18n.webhookActive || 'Webhook active') : (i18n.pollingActive || 'Polling active'));
			if (res.url) {
				$('#uniom-webhook-url').val(res.url);
			}
			showMsg($('#uniom-webhook-msg'), res.message, 'ok');
		}).fail(function (err) {
			showMsg($('#uniom-webhook-msg'), err.message, 'bad');
		}).always(function () {
			setBusy($btn, false);
		});
	});

	$('#uniom-webhook-copy-btn').on('click', function () {
		var input = document.getElementById('uniom-webhook-url');
		if (!input) {
			return;
		}
		var url = input.value;
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(url).then(function () {
				showMsg($('#uniom-webhook-msg'), i18n.copied || 'Copied!', 'ok');
			}, function () {
				input.select();
				showMsg($('#uniom-webhook-msg'), i18n.copyFailed || 'Copy manually.', 'warn');
			});
		} else {
			input.select();
			try {
				document.execCommand('copy');
				showMsg($('#uniom-webhook-msg'), i18n.copied || 'Copied!', 'ok');
			} catch (e) {
				showMsg($('#uniom-webhook-msg'), i18n.copyFailed || 'Copy manually.', 'warn');
			}
		}
	});

	// Storefront floating widget channel rows editor.
	var widgetIdx = $('#uniom-widget-channels .uniom-widget-row').length;
	$('#uniom-add-widget-row').on('click', function () {
		var tpl = $('#uniom-widget-row-tpl').html() || '';
		if (!tpl) {
			return;
		}
		var html = tpl.replace(/__IDX__/g, String(widgetIdx++));
		$('#uniom-widget-channels').append($(html));
	});

	$(document).on('click', '.uniom-remove-widget-row', function () {
		$(this).closest('.uniom-widget-row').remove();
	});

	// Danger zone inline Disconnect confirm.
	$('#uniom-disconnect-trigger').on('click', function () {
		$(this).attr('hidden', true);
		$('#uniom-disconnect-confirm').removeAttr('hidden');
		$('#uniom-disconnect-no').trigger('focus');
	});
	$('#uniom-disconnect-no').on('click', function () {
		$('#uniom-disconnect-confirm').attr('hidden', true);
		$('#uniom-disconnect-trigger').removeAttr('hidden').trigger('focus');
	});
	$('#uniom-disconnect-yes').on('click', function () {
		var $btn = $(this);
		setBusy($btn, true);
		post('uniom_disconnect', {}).done(function (res) {
			showMsg($('#uniom-disconnect-msg'), res.message || i18n.disconnected, 'ok');
			window.location.href = res.redirect || (Cfg.urls && Cfg.urls.wizard) || window.location.href;
		}).fail(function (err) {
			showMsg($('#uniom-disconnect-msg'), err.message, 'bad');
			setBusy($btn, false);
		});
	});

})(jQuery);
