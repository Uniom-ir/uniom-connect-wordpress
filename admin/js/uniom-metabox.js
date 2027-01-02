/**
 * Uniom Connect — Post/Product Editor Metabox Controller.
 *
 * Rules:
 * - Zero window.alert(), window.confirm(), or window.prompt().
 * - Never pass untrusted API or DB values to .html(); always use .text() or DOM builders.
 */
(function ($) {
	'use strict';

	var Cfg = window.UniomMetabox || {};
	var i18n = Cfg.i18n || {};
	var FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

	function locDigits(val) {
		var s = String(val == null ? '' : val);
		if (!Cfg.isFa) {
			return s;
		}
		return s.replace(/\d/g, function (d) {
			return FA_DIGITS[parseInt(d, 10)] || d;
		});
	}

	function postAjax(action, data) {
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
			var errObj = { message: msg };
			if (xhr && xhr.responseJSON && xhr.responseJSON.data) {
				errObj = xhr.responseJSON.data;
				if (!errObj.message) {
					errObj.message = msg;
				}
			}
			return $.Deferred().reject(errObj).promise();
		});
	}

	function initMetabox() {
		var $root = $('#uniom-channel-metabox');
		if (!$root.length || $root.data('uniomMbReady')) {
			return;
		}
		$root.data('uniomMbReady', true);

		var postId = parseInt($root.attr('data-post-id') || Cfg.postId || 0, 10) || 0;
		var $sentWrap = $root.find('[data-role="sent-wrap"]');
		var $sentCount = $root.find('[data-role="sent-count"]');
		var $sentList = $root.find('[data-role="sent-list"]');
		var $updateBtn = $root.find('[data-action="update-all"]');
		var $accountSelect = $root.find('[data-role="account-select"]');
		var $picker = $root.find('[data-role="picker"]');
		var $chips = $picker.find('[data-role="chips"]');
		var $manualInput = $picker.find('[data-role="manual-input"]');
		var $addBtn = $picker.find('[data-action="add-chat"]');
		var $browseBtn = $picker.find('[data-action="browse-dialogs"]');
		var $dropdown = $picker.find('[data-role="dropdown"]');
		var $attachImg = $root.find('[data-role="attach-image"]');
		var $customText = $root.find('[data-role="custom-text"]');
		var $sendBtn = $root.find('[data-action="send-now"]');
		var $previewBtn = $root.find('[data-action="preview-msg"]');
		var $previewBox = $root.find('[data-role="preview-box"]');
		var $previewImgBadge = $root.find('[data-role="preview-img-badge"]');
		var $previewChars = $root.find('[data-role="preview-chars"]');
		var $previewText = $root.find('[data-role="preview-text"]');
		var $status = $root.find('[data-role="status"]');
		var $draftHint = $root.find('[data-role="draft-hint"]');

		var selectedChats = [];
		var labelMap = {};
		var dialogsCache = {};
		var sentItems = Array.isArray(Cfg.initialSent) ? Cfg.initialSent.slice() : [];
		var isBusy = false;
		var lastPreviewSig = null;

		if (Array.isArray(Cfg.initialChats)) {
			Cfg.initialChats.forEach(function (it) {
				if (!it) {
					return;
				}
				var id = typeof it === 'object' ? String(it.id || '').trim() : String(it).trim();
				var label = typeof it === 'object' ? String(it.label || id).trim() : id;
				if (!id) {
					return;
				}
				selectedChats.push({ id: id, label: label || id });
				if (label && label !== id) {
					labelMap[id] = label;
				}
			});
		}

		function showStatus(msg, kind, errors) {
			$status.empty().removeClass('is-ok is-warn is-bad');
			if (!msg) {
				$status.attr('hidden', true);
				return;
			}
			$status.removeAttr('hidden').addClass('is-' + (kind || 'ok'));
			$status.append($('<p>', { 'class': 'uniom-mb-status-msg' }).text(String(msg)));
			if (Array.isArray(errors) && errors.length > 0 && (kind === 'warn' || errors.length > 1)) {
				var $ul = $('<ul>', { 'class': 'uniom-mb-status-errors' });
				errors.forEach(function (errLine) {
					$ul.append($('<li>').text(String(errLine)));
				});
				$status.append($ul);
			}
		}

		function currentCredentialId() {
			if ($accountSelect.length) {
				var v = parseInt($accountSelect.val(), 10);
				if (!isNaN(v) && v > 0) {
					return v;
				}
			}
			return parseInt(Cfg.defaultCid || 0, 10) || 0;
		}

		function updateSendBtnLabel() {
			if ($sendBtn.data('uniomBusy')) {
				return;
			}
			$sendBtn.text(sentItems.length > 0 ? (i18n.resend || 'Resend to channel') : (i18n.send || 'Send to channel'));
		}

		function setBtnBusy($btn, busy, busyLabel, restLabel) {
			if (!$btn || !$btn.length) {
				return;
			}
			if (busy) {
				$btn.data('uniomBusy', true);
				if ($btn.data('uniomOrig') == null) {
					$btn.data('uniomOrig', $btn.text());
				}
				$btn.prop('disabled', true);
				if (busyLabel) {
					$btn.text(busyLabel);
				}
			} else {
				$btn.data('uniomBusy', false);
				$btn.prop('disabled', false);
				$btn.text(restLabel != null ? restLabel : ($btn.data('uniomOrig') || ''));
			}
		}

		/* -------------------------------------------------------------- */
		/* Chips & Mini Dialog Picker                                     */
		/* -------------------------------------------------------------- */

		function renderChips() {
			$chips.empty();
			if (!selectedChats.length) {
				$chips.append($('<span>', { 'class': 'uniom-mb-chips-empty' }).text(i18n.emptyChips || 'No target channels selected.'));
				return;
			}
			selectedChats.forEach(function (it, idx) {
				var $chip = $('<span>', { 'class': 'uniom-mb-chip' });
				var lbl = it.label || it.id;
				$chip.append($('<span>', {
					'class': 'uniom-mb-chip-text',
					dir: 'auto',
					title: it.id
				}).text(lbl));
				var $rm = $('<button>', {
					type: 'button',
					'class': 'uniom-mb-chip-rm',
					'aria-label': (i18n.removeChip || 'Remove') + ' ' + lbl
				}).text('×');
				$rm.on('click', function () {
					selectedChats.splice(idx, 1);
					renderChips();
				});
				$chip.append($rm);
				$chips.append($chip);
			});
		}

		function addChat(id, label) {
			var cleanId = String(id || '').trim();
			var cleanLabel = String(label || cleanId).trim();
			if (!cleanId) {
				return false;
			}
			var exists = selectedChats.some(function (it) {
				return it.id === cleanId;
			});
			if (!exists) {
				selectedChats.push({ id: cleanId, label: cleanLabel });
			}
			if (cleanLabel && cleanLabel !== cleanId) {
				labelMap[cleanId] = cleanLabel;
			}
			renderChips();
			return true;
		}

		function addManualInput() {
			var val = String($manualInput.val() || '').trim();
			if (!val) {
				return;
			}
			addChat(val, val);
			$manualInput.val('');
		}

		$addBtn.on('click', addManualInput);
		$manualInput.on('keydown', function (e) {
			if (e.key === 'Enter') {
				e.preventDefault();
				addManualInput();
			}
		});

		function closeDropdown() {
			$dropdown.attr('hidden', true);
			$browseBtn.attr('aria-expanded', 'false');
		}

		function renderDropdown(dialogs) {
			$dropdown.empty();

			var $search = $('<input>', {
				type: 'search',
				'class': 'uniom-mb-dd-search',
				dir: 'auto',
				placeholder: i18n.filterChats || 'Filter channels & chats…',
				'aria-label': i18n.filterChats || 'Filter channels & chats…'
			});
			var $list = $('<div>', { 'class': 'uniom-mb-dd-list', role: 'listbox' });

			function paint(term) {
				$list.empty();
				var q = String(term || '').trim().toLowerCase();
				var filtered = dialogs.filter(function (d) {
					if (!q) {
						return true;
					}
					var hay = (String(d.label || '') + ' ' + String(d.id || '') + ' ' + String(d.username || '') + ' ' + String(d.type_label || '')).toLowerCase();
					return hay.indexOf(q) !== -1;
				});

				if (!filtered.length) {
					$list.append($('<div>', { 'class': 'uniom-mb-dd-empty' }).text(
						dialogs.length ? (i18n.noMatches || 'No matching chats.') : (i18n.noDialogs || 'No chats found.')
					));
					return;
				}

				filtered.forEach(function (d) {
					var isChosen = selectedChats.some(function (it) { return it.id === d.id; });
					var $item = $('<button>', {
						type: 'button',
						role: 'option',
						'aria-selected': isChosen ? 'true' : 'false',
						'class': 'uniom-mb-dd-item' + (isChosen ? ' is-selected' : '')
					});
					var $top = $('<span>', { 'class': 'uniom-mb-dd-top' });
					$top.append($('<span>', { 'class': 'uniom-mb-dd-title', dir: 'auto' }).text(d.label || d.id));
					if (d.type_label) {
						$top.append($('<span>', { 'class': 'uniom-mb-dd-type is-' + (d.type || 'private') }).text(d.type_label));
					}
					$item.append($top);

					var subText = d.username ? ('@' + String(d.username).replace(/^@+/, '')) : d.id;
					$item.append($('<span>', { 'class': 'uniom-mb-dd-sub', dir: 'ltr' }).text(subText));

					$item.on('click', function () {
						addChat(d.id, d.label || d.id);
						paint($search.val());
					});
					$list.append($item);
				});
			}

			$search.on('input', function () {
				paint($search.val());
			});

			$dropdown.append($search, $list);
			paint('');
			$search.trigger('focus');
		}

		$browseBtn.on('click', function () {
			if (!$dropdown.is('[hidden]')) {
				closeDropdown();
				return;
			}
			var cid = currentCredentialId();
			var cacheKey = String(cid);

			$dropdown.removeAttr('hidden');
			$browseBtn.attr('aria-expanded', 'true');

			if (Array.isArray(dialogsCache[cacheKey])) {
				renderDropdown(dialogsCache[cacheKey]);
				return;
			}

			$dropdown.empty().append($('<div>', { 'class': 'uniom-mb-dd-empty' }).text(i18n.loading || 'Loading chats…'));

			postAjax('uniom_content_dialogs', { credential_id: cid })
				.done(function (data) {
					var dialogs = (data && Array.isArray(data.dialogs)) ? data.dialogs : [];
					dialogsCache[cacheKey] = dialogs;
					renderDropdown(dialogs);
				})
				.fail(function (err) {
					$dropdown.empty().append($('<div>', { 'class': 'uniom-mb-dd-empty is-err' }).text(err.message || i18n.failed));
				});
		});

		$accountSelect.on('change', function () {
			if (!$dropdown.is('[hidden]')) {
				closeDropdown();
			}
		});

		$(document).on('click', function (e) {
			if (!$dropdown.is('[hidden]') && !$(e.target).closest($picker).length) {
				closeDropdown();
			}
		});

		$(document).on('keydown', function (e) {
			if (e.key === 'Escape' && !$dropdown.is('[hidden]')) {
				closeDropdown();
				$browseBtn.trigger('focus');
			}
		});

		/* -------------------------------------------------------------- */
		/* Sent Status List + Inline 2-Click Remove                       */
		/* -------------------------------------------------------------- */

		function renderSent(items) {
			sentItems = Array.isArray(items) ? items.slice() : [];
			$sentList.empty();

			if (!sentItems.length) {
				$sentWrap.attr('hidden', true);
				updateSendBtnLabel();
				return;
			}

			$sentWrap.removeAttr('hidden');
			$sentCount.text(locDigits(sentItems.length));

			sentItems.forEach(function (item) {
				var $li = $('<li>', {
					'class': 'uniom-mb-sent-item',
					'data-entry-key': item.key
				});

				var $info = $('<div>', { 'class': 'uniom-mb-sent-info' });
				$info.append($('<strong>', {
					'class': 'uniom-mb-sent-chat',
					dir: 'auto',
					title: item.chat_id || ''
				}).text(item.chat_label || item.chat_id || ''));

				var metaParts = [];
				if (item.account_label) {
					metaParts.push(item.account_label);
				}
				if (item.sent_at_fmt) {
					metaParts.push(item.sent_at_fmt);
				}
				if (metaParts.length) {
					$info.append($('<span>', { 'class': 'uniom-mb-sent-meta' }).text(metaParts.join(' · ')));
				}

				var $act = $('<div>', { 'class': 'uniom-mb-sent-item-actions' });
				mountRemoveControl($act, item.key);

				$li.append($info, $act);
				$sentList.append($li);
			});

			updateSendBtnLabel();
		}

		function mountRemoveControl($container, entryKey) {
			$container.empty();
			var $btn = $('<button>', {
				type: 'button',
				'class': 'button-link button-link-delete uniom-mb-remove-btn',
				'data-action': 'delete-entry',
				'data-entry-key': entryKey
			}).text(i18n.remove || 'Remove');

			$btn.on('click', function () {
				if (isBusy) {
					return;
				}
				$container.empty();
				var $confirmWrap = $('<span>', { 'class': 'uniom-mb-confirm-row' });
				var $confirmBtn = $('<button>', {
					type: 'button',
					'class': 'button-link button-link-delete uniom-mb-confirm-btn'
				}).text(i18n.confirmRemove || 'Confirm remove');
				var $cancelBtn = $('<button>', {
					type: 'button',
					'class': 'button-link uniom-mb-cancel-btn'
				}).text(i18n.cancel || 'Cancel');

				$cancelBtn.on('click', function () {
					mountRemoveControl($container, entryKey);
				});

				$confirmBtn.on('click', function () {
					if (isBusy) {
						return;
					}
					isBusy = true;
					$confirmBtn.prop('disabled', true).text(i18n.removing || 'Removing…');
					$cancelBtn.prop('disabled', true);
					showStatus('', 'ok');

					postAjax('uniom_content_delete', {
						post_id: postId,
						entry_key: entryKey
					}).done(function (data) {
						renderSent(data.items || []);
						showStatus(data.message || '', 'ok', data.errors);
					}).fail(function (err) {
						if (err && Array.isArray(err.items)) {
							renderSent(err.items);
						} else {
							mountRemoveControl($container, entryKey);
						}
						showStatus(err.message || i18n.failed, 'bad', err.errors);
					}).always(function () {
						isBusy = false;
					});
				});

				$confirmWrap.append($confirmBtn, $cancelBtn);
				$container.append($confirmWrap);
				$confirmBtn.trigger('focus');
			});

			$container.append($btn);
		}

		/* -------------------------------------------------------------- */
		/* Update in Channel                                              */
		/* -------------------------------------------------------------- */

		$updateBtn.on('click', function () {
			if (isBusy || postId <= 0) {
				return;
			}
			isBusy = true;
			var origLabel = $updateBtn.text();
			setBtnBusy($updateBtn, true, i18n.updating || 'Updating…');
			showStatus('', 'ok');

			postAjax('uniom_content_update', {
				post_id: postId,
				custom_text: $customText.val() || ''
			}).done(function (data) {
				if (Array.isArray(data.items)) {
					renderSent(data.items);
				}
				var hasErrors = Array.isArray(data.errors) && data.errors.length > 0;
				showStatus(data.message || '', hasErrors ? 'warn' : 'ok', data.errors);
			}).fail(function (err) {
				showStatus(err.message || i18n.failed, 'bad', err.errors);
			}).always(function () {
				isBusy = false;
				setBtnBusy($updateBtn, false, null, origLabel);
			});
		});

		/* -------------------------------------------------------------- */
		/* Manual Send Now                                                */
		/* -------------------------------------------------------------- */

		$sendBtn.on('click', function () {
			if (isBusy || $sendBtn.prop('disabled') || postId <= 0) {
				return;
			}

			// Flush any unsubmitted text sitting in the manual input box.
			if (String($manualInput.val() || '').trim() !== '') {
				addManualInput();
			}

			if (!selectedChats.length) {
				showStatus(i18n.noChatsError || 'Add at least one target channel first.', 'bad');
				$manualInput.trigger('focus');
				return;
			}

			isBusy = true;
			setBtnBusy($sendBtn, true, i18n.sending || 'Sending…');
			showStatus('', 'ok');

			var chatIds = selectedChats.map(function (it) { return it.id; });
			var credId = $accountSelect.length ? (parseInt($accountSelect.val(), 10) || 0) : 0;

			postAjax('uniom_content_send', {
				post_id: postId,
				chats: chatIds,
				credential_id: credId,
				attach_image: $attachImg.is(':checked') ? 1 : 0,
				custom_text: $customText.val() || '',
				chat_labels_json: JSON.stringify(labelMap)
			}).done(function (data) {
				renderSent(data.items || []);
				var kind = (data.failed_count && data.failed_count > 0) ? 'warn' : 'ok';
				showStatus(data.message || '', kind, data.errors);
			}).fail(function (err) {
				if (err && Array.isArray(err.items)) {
					renderSent(err.items);
				}
				showStatus(err.message || i18n.failed, 'bad', err.errors);
			}).always(function () {
				isBusy = false;
				setBtnBusy($sendBtn, false, null, sentItems.length > 0 ? (i18n.resend || 'Resend to channel') : (i18n.send || 'Send to channel'));
			});
		});

		/* -------------------------------------------------------------- */
		/* Live Preview Bubble                                            */
		/* -------------------------------------------------------------- */

		function currentPreviewSig() {
			return String($customText.val() || '') + '|' + ($attachImg.is(':checked') ? '1' : '0');
		}

		$customText.on('input', function () {
			lastPreviewSig = null;
		});
		$attachImg.on('change', function () {
			lastPreviewSig = null;
		});

		$previewBtn.on('click', function () {
			if ($previewBtn.prop('disabled') || postId <= 0) {
				return;
			}
			var sig = currentPreviewSig();
			if (!$previewBox.is('[hidden]') && lastPreviewSig === sig) {
				$previewBox.attr('hidden', true);
				$previewBtn.attr('aria-expanded', 'false').text(i18n.preview || 'Preview');
				return;
			}

			setBtnBusy($previewBtn, true, i18n.previewLoading || 'Loading preview…');
			showStatus('', 'ok');

			postAjax('uniom_content_preview', {
				post_id: postId,
				custom_text: $customText.val() || '',
				attach_image: $attachImg.is(':checked') ? 1 : 0
			}).done(function (data) {
				lastPreviewSig = sig;
				$previewBox.removeAttr('hidden');
				$previewText.text(data && data.preview ? String(data.preview) : '');
				if (data && data.has_image) {
					$previewImgBadge.removeClass('is-text').addClass('is-img').text(i18n.withImage || 'With featured image');
					$previewChars.text(locDigits(data.char_count || 0) + ' / ' + locDigits(1024));
				} else {
					$previewImgBadge.removeClass('is-img').addClass('is-text').text(i18n.textOnly || 'Text only');
					$previewChars.text(locDigits(data && data.char_count ? data.char_count : 0) + ' ' + (i18n.charsLabel || 'chars'));
				}
				$previewBtn.attr('aria-expanded', 'true');
				setBtnBusy($previewBtn, false, null, i18n.hidePreview || 'Hide preview');
			}).fail(function (err) {
				setBtnBusy($previewBtn, false, null, i18n.preview || 'Preview');
				showStatus(err.message || i18n.failed, 'bad');
			});
		});

		/* -------------------------------------------------------------- */
		/* Block Editor Publish Awareness                                 */
		/* -------------------------------------------------------------- */

		try {
			if (window.wp && wp.data && typeof wp.data.subscribe === 'function' && wp.data.select('core/editor')) {
				var wasPublished = ($root.attr('data-is-published') === '1');
				var wasSavingBoxes = false;
				var $sendOnUpdate = $('#uniom-mb-send-on-update');
				wp.data.subscribe(function () {
					var ed = wp.data.select('core/editor');
					if (!ed || typeof ed.getCurrentPostAttribute !== 'function') {
						return;
					}
					var curId = typeof ed.getCurrentPostId === 'function' ? parseInt(ed.getCurrentPostId(), 10) : 0;
					if (curId > 0 && postId !== curId) {
						postId = curId;
						$root.attr('data-post-id', String(postId));
						$previewBtn.prop('disabled', false);
					}
					var st = ed.getCurrentPostAttribute('status');
					if (st === 'publish' && !wasPublished) {
						wasPublished = true;
						$root.attr('data-is-published', '1');
						$sendBtn.prop('disabled', false);
						$draftHint.attr('hidden', true);
					}
					var ep = wp.data.select('core/edit-post');
					if (ep && typeof ep.isSavingMetaBoxes === 'function') {
						var savingBoxes = !!ep.isSavingMetaBoxes();
						if (wasSavingBoxes && !savingBoxes && $sendOnUpdate.length) {
							$sendOnUpdate.prop('checked', false);
						}
						wasSavingBoxes = savingBoxes;
					}
				});
			}
		} catch (e) {
			// Ignore on Classic Editor / WooCommerce screens without block editor store.
		}

		// Initial render.
		renderChips();
		renderSent(sentItems);
	}

	$(initMetabox);
})(jQuery);
