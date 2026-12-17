/**
 * Uniom Connect — inbox thread list, chat state and settings drawer.
 *
 * Task 5 of the inbox parity program. Everything attaches to
 * `window.UniomInboxCtx`; the core keeps its flat list when this file is
 * missing (`renderThreads` simply stays unclaimed).
 *
 * What lives here:
 *   - folder tabs (All / Unread / Private / Groups / Channels) with counts,
 *     client-side filtering and one remembered scroll offset per folder;
 *   - a keyed row renderer: a poll tick patches rows, it never rebuilds the
 *     list, and the search box keeps its focus;
 *   - pin / mute / archive and "delete for me" persisted per user through
 *     `unium_inbox_chat_state` / `unium_inbox_set_chat_state`;
 *   - a right-side settings drawer (theme, density, font size, send key,
 *     privacy, notifications, media gate, sync now).
 *
 * Security contract: user data is only ever set as text or attribute values;
 * the only HTML strings are the static icon markup defined in this file.
 */
(function ($) {
	'use strict';

	var CTX = window.UniomInboxCtx;
	if (!CTX || !CTX.hooks) { return; }

	var ADMIN = window.UniomAdmin || {};
	var I18N = CTX.i18n || {};

	/** Translated string, English source as the fallback. */
	function T(key, fallback) {
		var v = I18N[key];
		return (v === undefined || v === null || v === '') ? fallback : String(v);
	}

	/** sprintf-lite for "%d" / "%s". */
	function F(template, value) {
		return String(template).replace(/%[ds]/, String(value));
	}

	function num(n) {
		return CTX.number ? CTX.number(n) : String(n);
	}

	/* ------------------------------------------------------------------ */
	/* State                                                              */
	/* ------------------------------------------------------------------ */

	var FOLDER_IDS = ['all', 'unread', 'private', 'group', 'channel'];

	var state = {
		threads: [],
		chats: {},        // "cred|chat" -> { pinned, muted, archived }
		hidden: {},       // "cred|chat" -> { rowId: true }
		active: '',
		folder: 'all',
		archived: false,  // the pseudo-folder is open
		scroll: { all: 0, unread: 0, private: 0, group: 0, channel: 0, archived: 0 },
		rows: {},         // key -> element
		open: null,       // latest open() callback from the core
		prefs: null,
		mediaAllowed: true,
		mediaSite: 'images',
		failed: {},       // "cred|chat" -> true (a send failed this session)
		lastSeen: {},     // "cred|chat" -> last_at of the previous render
		inbound: {},      // thread signature -> highest inbound row id seen
		shell: null,
		drawer: null,
		menu: null,
		saveTimer: null,
		savedTimer: null,
		rendered: false
	};

	var PIN_SVG = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3l7 7-2 2-1.6-1.6-3.4 3.4.5 3.2-1.4 1.4-3.2-3.2-5.4 5.4-1.4-1.4 5.4-5.4-3.2-3.2L7 9.1l3.2.5L13.6 6A8 8 0 0 1 12 3z"/></svg>';
	var MUTE_SVG = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 9h4l5-4v14l-5-4H4zM16 8.5l5 7M21 8.5l-5 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>';
	var GEAR_SVG = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8.5A3.5 3.5 0 1 0 12 15.5 3.5 3.5 0 0 0 12 8.5zm9 3.5l-2.1-.6a7 7 0 0 0-.7-1.7l1.1-1.9-2.1-2.1-1.9 1.1a7 7 0 0 0-1.7-.7L13 4h-2l-.6 2.1a7 7 0 0 0-1.7.7L6.8 5.7 4.7 7.8l1.1 1.9a7 7 0 0 0-.7 1.7L3 12v2l2.1.6a7 7 0 0 0 .7 1.7l-1.1 1.9 2.1 2.1 1.9-1.1a7 7 0 0 0 1.7.7L11 22h2l.6-2.1a7 7 0 0 0 1.7-.7l1.9 1.1 2.1-2.1-1.1-1.9a7 7 0 0 0 .7-1.7L21 14z"/></svg>';
	var KEBAB_SVG = '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="5.5" r="1.7"/><circle cx="12" cy="12" r="1.7"/><circle cx="12" cy="18.5" r="1.7"/></svg>';

	/* ------------------------------------------------------------------ */
	/* Small helpers                                                      */
	/* ------------------------------------------------------------------ */

	function el(tag, cls) {
		var node = document.createElement(tag);
		if (cls) { node.className = cls; }
		return node;
	}

	function keyOf(t) {
		return String(parseInt(t && t.credential_id, 10) || 0) + '|' + String((t && t.chat_id) || '');
	}

	function flagsOf(key) {
		return state.chats[key] || { pinned: false, muted: false, archived: false, unread: false };
	}

	/** Unread count, raised to 1 by a persisted "mark as unread" flag. */
	function unreadOf(t) {
		var n = Math.max(0, parseInt(t && t.unread, 10) || 0);
		if (flagsOf(keyOf(t)).unread) { return Math.max(1, n); }
		return n;
	}

	function titleOf(t) {
		var title = String((t && t.chat_title) || '');
		if (title) { return title; }
		return (I18N.chatFallback || 'Chat') + ' ' + String((t && t.chat_id) || '');
	}

	function threadSig(t) {
		return String(parseInt(t && t.credential_id, 10) || 0) + '|' + String((t && t.chat_id) || '') + '|all';
	}

	function typeGroup(t) {
		var g = String((t && t.type_group) || '');
		if (g) { return g; }
		var raw = String((t && t.chat_type) || '').toLowerCase();
		if (raw === 'group' || raw === 'supergroup') { return 'group'; }
		if (raw === 'channel') { return 'channel'; }
		return 'private';
	}

	function iconFor(platform) {
		var icons = ADMIN.icons || {};
		var n = String(platform || '').toLowerCase().replace(/[^a-z]/g, '');
		if (!n) { return ''; }
		if (n.indexOf('eitaa') !== -1) { return icons.eitaa || ''; }
		if (n.indexOf('soroush') !== -1 || n.indexOf('splus') !== -1) { return icons.soroushplus || ''; }
		if (n.indexOf('bale') !== -1) { return icons.bale || ''; }
		if (n.indexOf('rubika') !== -1) { return icons.rubika || ''; }
		if (n.indexOf('telegram') !== -1) { return icons.telegram || ''; }
		if (n.indexOf('whatsapp') !== -1) { return icons.whatsapp || ''; }
		if (n.indexOf('instagram') !== -1) { return icons.instagram || ''; }
		return '';
	}

	function initialsOf(title) {
		var words = String(title || '').trim().split(/\s+/).filter(Boolean);
		if (!words.length) { return '?'; }
		if (words.length === 1) { return words[0].slice(0, 1).toUpperCase(); }
		return (words[0].slice(0, 1) + words[1].slice(0, 1)).toUpperCase();
	}

	/** Stable avatar colour class from the title (0-7). */
	function colourClass(title) {
		var s = String(title || '');
		var h = 0;
		for (var i = 0; i < s.length; i++) {
			h = ((h << 5) - h + s.charCodeAt(i)) | 0;
		}
		return 'is-c' + (Math.abs(h) % 8);
	}

	function isArchived(t) {
		return !!flagsOf(keyOf(t)).archived;
	}

	function isMuted(t) {
		return !!flagsOf(keyOf(t)).muted;
	}

	/** Rows visible in the current folder (archived excluded from the rest). */
	function visibleThreads() {
		var out = [];
		$.each(state.threads, function (i, t) {
			var arch = isArchived(t);
			if (state.archived) {
				if (arch) { out.push(t); }
				return;
			}
			if (arch) { return; }
			if (state.folder === 'unread' && unreadOf(t) <= 0) { return; }
			if (state.folder !== 'all' && state.folder !== 'unread' && typeGroup(t) !== state.folder) { return; }
			out.push(t);
		});

		out.sort(function (a, b) {
			var pa = flagsOf(keyOf(a)).pinned ? 1 : 0;
			var pb = flagsOf(keyOf(b)).pinned ? 1 : 0;
			if (pa !== pb) { return pb - pa; }
			var ta = String(a.last_at || '');
			var tb = String(b.last_at || '');
			if (ta === tb) { return 0; }
			return ta < tb ? 1 : -1;
		});
		return out;
	}

	function folderCounts() {
		var counts = { all: 0, unread: 0, private: 0, group: 0, channel: 0, archived: 0 };
		$.each(state.threads, function (i, t) {
			var key = keyOf(t);
			var arch = !!flagsOf(key).archived;
			if (arch) {
				counts.archived++;
				return;
			}
			counts.all++;
			if (unreadOf(t) > 0) { counts.unread++; }
			var group = typeGroup(t);
			if (counts[group] !== undefined) { counts[group]++; }
		});
		return counts;
	}

	/* ------------------------------------------------------------------ */
	/* Draft preview (same storage the composer writes)                   */
	/* ------------------------------------------------------------------ */

	var DRAFT_PREFIX = 'uniomcmp:draft:';
	var DRAFT_INDEX = 'uniomcmp:drafts';

	function lsJson(key) {
		try {
			var raw = window.localStorage ? window.localStorage.getItem(key) : null;
			return raw ? JSON.parse(raw) : null;
		} catch (e) {
			return null;
		}
	}

	function draftFor(t) {
		var list = lsJson(DRAFT_INDEX);
		if (!Array.isArray(list)) { return ''; }
		var prefix = DRAFT_PREFIX + String(parseInt(t.credential_id, 10) || 0) + '|' + String(t.chat_id) + '|';
		var best = null;
		var bestAt = -1;
		$.each(list, function (i, entry) {
			if (!entry || typeof entry.k !== 'string' || entry.k.indexOf(prefix) !== 0) { return; }
			if (Number(entry.at) >= bestAt) {
				bestAt = Number(entry.at);
				best = entry.k;
			}
		});
		if (!best) { return ''; }
		var rec = lsJson(best);
		return (rec && typeof rec.t === 'string' && rec.t) ? String(rec.t).replace(/\s+/g, ' ') : '';
	}

	/* ------------------------------------------------------------------ */
	/* Shell: folder tabs + scroll container + archived pseudo-row        */
	/* ------------------------------------------------------------------ */

	function buildShell() {
		var holder = document.getElementById('uniom-threads');
		if (!holder) { return null; }
		if (state.shell && state.shell.holder === holder && document.body.contains(state.shell.scroll)) {
			return state.shell;
		}

		// The core's skeleton and loading row are moved into the scroller so
		// they stay visible until the first payload lands.
		var carry = [];
		Array.prototype.slice.call(holder.children).forEach(function (child) {
			if (child.classList.contains('uniom-inbox-skeleton') || child.classList.contains('uniom-loading')) {
				carry.push(child);
			}
		});
		holder.textContent = '';
		holder.classList.add('uniom-tl');

		var tabs = el('div', 'uniom-tl-tabs');
		tabs.setAttribute('role', 'tablist');
		tabs.setAttribute('aria-label', T('t5Folders', 'Inbox folders'));

		var scroll = el('div', 'uniom-tl-scroll');
		scroll.setAttribute('role', 'list');

		carry.forEach(function (child) { scroll.appendChild(child); });

		holder.appendChild(tabs);
		holder.appendChild(scroll);

		var shell = { holder: holder, tabs: tabs, scroll: scroll, built: false };
		state.shell = shell;
		renderTabs();
		bindShellEvents(shell);
		return shell;
	}

	function renderTabs() {
		var shell = state.shell;
		if (!shell) { return; }
		var counts = folderCounts();
		var showCounts = !state.prefs || state.prefs.showCounts;
		var focused = document.activeElement && shell.tabs.contains(document.activeElement)
			? document.activeElement.getAttribute('data-folder')
			: null;

		var list = [
			{ id: 'all', label: T('t5All', 'All') },
			{ id: 'unread', label: T('t5Unread', 'Unread') },
			{ id: 'private', label: T('t5Private', 'Private') },
			{ id: 'group', label: T('t5Groups', 'Groups') },
			{ id: 'channel', label: T('t5Channels', 'Channels') }
		];

		// Rebuilding the tab bar on every poll would steal focus from a
		// keyboard user; only do it when something actually changed.
		var sig = list.map(function (item) {
			return item.id + ':' + (counts[item.id] || 0);
		}).join('|') + '#' + (state.archived ? 'arch' : (state.folder || 'all')) + '#' + (showCounts ? '1' : '0');
		if (state.tabsSig === sig && shell.tabs.children.length) { return; }
		state.tabsSig = sig;

		shell.tabs.textContent = '';
		list.forEach(function (item) {
			var active = !state.archived && state.folder === item.id;
			var tab = el('button', 'uniom-tl-tab' + (active ? ' is-active' : ''));
			tab.type = 'button';
			tab.setAttribute('role', 'tab');
			tab.setAttribute('aria-selected', active ? 'true' : 'false');
			tab.setAttribute('tabindex', active ? '0' : '-1');
			tab.setAttribute('data-folder', item.id);
			var label = el('span', 'uniom-tl-tab-label');
			label.textContent = item.label;
			tab.appendChild(label);
			var badge = el('span', 'uniom-tl-count');
			badge.textContent = num(counts[item.id] || 0);
			if (!showCounts) { badge.setAttribute('hidden', 'hidden'); }
			tab.appendChild(badge);
			shell.tabs.appendChild(tab);
		});

		if (focused) {
			var again = shell.tabs.querySelector('[data-folder="' + focused + '"]');
			if (again) { again.focus(); }
		}
	}

	function bindShellEvents(shell) {
		// One delegated click handler for rows and the archived pseudo-row.
		shell.scroll.addEventListener('click', function (e) {
			var target = e.target;
			if (!target || !target.closest) { return; }

			var archToggle = target.closest('.uniom-tl-archived-row');
			if (archToggle) {
				saveScroll();
				state.archived = !state.archived;
				if (!state.archived) { state.folder = 'all'; }
				renderTabs();
				reconcile({ keepScroll: false });
				restoreScroll();
				return;
			}

			var row = target.closest('.uniom-inbox-thread-btn[data-chat]');
			if (!row) { return; }
			var key = String(row.getAttribute('data-credential') || '0') + '|' + String(row.getAttribute('data-chat') || '');
			var thread = null;
			$.each(state.threads, function (i, t) {
				if (keyOf(t) === key) { thread = t; return false; }
			});
			if (!thread) { return; }
			selectThread(thread);
		});

		shell.tabs.addEventListener('click', function (e) {
			var tab = e.target && e.target.closest ? e.target.closest('[data-folder]') : null;
			if (!tab) { return; }
			switchFolder(tab.getAttribute('data-folder'));
		});

		// Real tabs: arrow keys move and activate, Home/End jump.
		shell.tabs.addEventListener('keydown', function (e) {
			var tabs = Array.prototype.slice.call(shell.tabs.querySelectorAll('[data-folder]'));
			var index = tabs.indexOf(document.activeElement);
			if (index === -1) { return; }
			var rtl = window.getComputedStyle(shell.tabs).direction === 'rtl';
			var next = null;
			if (e.key === 'ArrowRight') { next = rtl ? index - 1 : index + 1; }
			else if (e.key === 'ArrowLeft') { next = rtl ? index + 1 : index - 1; }
			else if (e.key === 'Home') { next = 0; }
			else if (e.key === 'End') { next = tabs.length - 1; }
			else { return; }
			e.preventDefault();
			next = (next + tabs.length) % tabs.length;
			switchFolder(tabs[next].getAttribute('data-folder'));
			tabs[next].focus();
		});
	}

	function switchFolder(id) {
		if (!id) { return; }
		saveScroll();
		if (state.archived) { state.archived = false; }
		state.folder = FOLDER_IDS.indexOf(id) === -1 ? 'all' : id;
		renderTabs();
		reconcile({ keepScroll: false });
		restoreScroll();
		var active = state.shell ? state.shell.tabs.querySelector('.is-active') : null;
		if (active) { active.focus(); }
	}

	function saveScroll() {
		if (!state.shell) { return; }
		var bucket = state.archived ? 'archived' : state.folder;
		state.scroll[bucket] = state.shell.scroll.scrollTop || 0;
	}

	function restoreScroll() {
		if (!state.shell) { return; }
		var bucket = state.archived ? 'archived' : state.folder;
		state.shell.scroll.scrollTop = state.scroll[bucket] || 0;
	}

	function selectThread(t) {
		state.active = keyOf(t);
		// Opening a chat clears its unread marker immediately; the server has
		// already marked it read by the time the messages land.
		t.unread = 0;
		markActiveRow();
		if (state.open) { state.open(t); }
		scheduleListTouch();
	}

	function markActiveRow() {
		if (!state.shell) { return; }
		var rows = state.shell.scroll.querySelectorAll('.uniom-inbox-thread-btn[data-chat]');
		Array.prototype.forEach.call(rows, function (row) {
			var key = String(row.getAttribute('data-credential') || '0') + '|' + String(row.getAttribute('data-chat') || '');
			var active = key === state.active;
			row.classList.toggle('is-active', active);
			row.setAttribute('aria-pressed', active ? 'true' : 'false');
		});
	}

	function scheduleListTouch() {
		if (state.touchTimer) { return; }
		state.touchTimer = setTimeout(function () {
			state.touchTimer = null;
			reconcile({ keepScroll: true });
		}, 40);
	}

	/* ------------------------------------------------------------------ */
	/* Row rendering (keyed, patched in place)                            */
	/* ------------------------------------------------------------------ */

	function makeRow() {
		var row = el('button', 'uniom-inbox-thread-btn');
		row.type = 'button';
		row.setAttribute('aria-pressed', 'false');

		var avatar = el('span', 'uniom-thread-avatar');
		var avatarImg = el('img', 'uniom-mini-logo');
		avatarImg.setAttribute('alt', '');
		avatarImg.setAttribute('loading', 'lazy');
		var avatarText = el('span', 'uniom-avatar-fallback');
		avatarText.setAttribute('aria-hidden', 'true');
		var typeBadge = el('span', 'uniom-type-badge');
		avatar.appendChild(avatarImg);
		avatar.appendChild(avatarText);
		avatar.appendChild(typeBadge);

		var main = el('span', 'uniom-thread-main');
		var head = el('span', 'uniom-thread-head');
		var title = el('strong', 'uniom-thread-title');
		var platform = el('span', 'uniom-tl-platform');
		var flags = el('span', 'uniom-tl-flags');
		head.appendChild(title);
		head.appendChild(platform);
		head.appendChild(flags);

		var sub = el('span', 'uniom-thread-sub');
		var preview = el('span', 'uniom-inbox-preview');
		main.appendChild(head);
		main.appendChild(sub);
		main.appendChild(preview);

		var side = el('span', 'uniom-thread-side');
		var time = el('span', 'uniom-inbox-time');
		var badge = el('span', 'uniom-badge-unread');
		var topic = el('span', 'uniom-topic-pill');
		side.appendChild(time);
		side.appendChild(badge);
		side.appendChild(topic);

		row.appendChild(avatar);
		row.appendChild(main);
		row.appendChild(side);

		row.__parts = {
			avatar: avatar,
			avatarImg: avatarImg,
			avatarText: avatarText,
			typeBadge: typeBadge,
			title: title,
			platform: platform,
			flags: flags,
			sub: sub,
			preview: preview,
			side: side,
			time: time,
			badge: badge,
			topic: topic
		};
		return row;
	}

	function previewText(t) {
		if (state.prefs && state.prefs.showPreview === false) {
			return T('t5PreviewHidden', 'Preview hidden');
		}
		var draft = draftFor(t);
		if (draft) {
			return T('t5Draft', 'Draft:') + ' ' + draft.slice(0, 100);
		}
		var text = String(t.last_text || '').replace(/\s+/g, ' ').trim();
		var prefix = t.last_dir === 'out' ? (I18N.you || 'You') + ': ' : '';
		// Directional marks / zero-width joiners alone are not a preview.
		var plain = text.replace(/[\u200b-\u200f\u202a-\u202e\u2066-\u2069]/g, '').trim();
		text = plain ? text.slice(0, 120) : '…';
		return prefix + text;
	}

	function updateRow(row, t) {
		var parts = row.__parts;
		var key = keyOf(t);
		var flags = flagsOf(key);
		var group = typeGroup(t);
		var title = titleOf(t);
		var icon = iconFor(t.platform);
		var unread = unreadOf(t);
		var failed = !!state.failed[key];

		row.setAttribute('data-chat', String(t.chat_id || ''));
		row.setAttribute('data-credential', String(parseInt(t.credential_id, 10) || 0));
		row.setAttribute('data-key', key);

		row.classList.toggle('is-active', key === state.active);
		row.classList.toggle('is-pinned', !!flags.pinned);
		row.classList.toggle('is-muted', !!flags.muted);
		row.classList.toggle('has-failed', failed);
		row.classList.toggle('is-archived', !!flags.archived);
		row.classList.toggle('is-offline', !!t.account_missing);
		row.setAttribute('aria-pressed', key === state.active ? 'true' : 'false');

		if (icon) {
			if (parts.avatarImg.getAttribute('src') !== icon) { parts.avatarImg.setAttribute('src', icon); }
			parts.avatarImg.removeAttribute('hidden');
			parts.avatarText.setAttribute('hidden', 'hidden');
			parts.avatar.className = 'uniom-thread-avatar';
		} else {
			parts.avatarImg.setAttribute('hidden', 'hidden');
			parts.avatarText.removeAttribute('hidden');
			parts.avatarText.textContent = initialsOf(title);
			parts.avatar.className = 'uniom-thread-avatar ' + colourClass(title);
		}

		parts.typeBadge.className = 'uniom-type-badge type-' + group;
		parts.typeBadge.setAttribute('title', platformLabel(t) || group);

		if (parts.title.textContent !== title) { parts.title.textContent = title; }

		// The platform badge: the official logo is already the avatar, so the chip
// is only added when the avatar had to fall back to initials.
		var platformText = String(t.platform_label || '');
		parts.platform.textContent = icon ? '' : platformText;
		if (icon || !platformText) { parts.platform.setAttribute('hidden', 'hidden'); }
		else { parts.platform.removeAttribute('hidden'); }

		// Pin / mute glyphs.
		parts.flags.textContent = '';
		if (flags.pinned) {
			var pin = el('span', 'uniom-tl-flag is-pin');
			pin.innerHTML = PIN_SVG;
			pin.setAttribute('title', T('t5Pinned', 'Pinned'));
			pin.setAttribute('aria-label', T('t5Pinned', 'Pinned'));
			parts.flags.appendChild(pin);
		}
		if (flags.muted) {
			var mute = el('span', 'uniom-tl-flag is-mute');
			mute.innerHTML = MUTE_SVG;
			mute.setAttribute('title', T('t5Muted', 'Muted'));
			mute.setAttribute('aria-label', T('t5Muted', 'Muted'));
			parts.flags.appendChild(mute);
		}
		if (failed) {
			var bad = el('span', 'uniom-tl-flag is-failed');
			bad.textContent = '!';
			bad.setAttribute('title', T('t5Failed', 'Not sent'));
			bad.setAttribute('aria-label', T('t5Failed', 'Not sent'));
			parts.flags.appendChild(bad);
		}

		var accountLine = (ADMIN.showAccount === true || ADMIN.showAccount === '1')
			? String(t.account_label || '')
			: '';
		if (accountLine) {
			parts.sub.textContent = accountLine;
			parts.sub.removeAttribute('hidden');
		} else {
			parts.sub.textContent = '';
			parts.sub.setAttribute('hidden', 'hidden');
		}

		var preview = previewText(t);
		if (failed) { preview = T('t5Failed', 'Not sent') + (preview ? ' · ' + preview : ''); }
		// Compare against data-base, not textContent: WordPress swaps emoji for
		// <img class="emoji"> nodes, so textContent legitimately differs.
		if (parts.preview.getAttribute('data-base') !== preview) {
			parts.preview.textContent = preview;
		}
		parts.preview.setAttribute('data-base', preview);
		parts.preview.classList.remove('is-draft');

		parts.time.textContent = CTX.when ? CTX.when(t.last_at) : String(t.last_at || '');

		// The core's setRowBadge removes every .uniom-badge-unread in a row when
		// it patches an open conversation; put our keyed badge back (and drop
		// any copy it appended) instead of losing it for the rest of the poll.
		var sideEl = parts.side;
		if (sideEl) {
			var stray = sideEl.querySelectorAll('.uniom-badge-unread');
			Array.prototype.forEach.call(stray, function (node) {
				if (node !== parts.badge) { node.parentNode.removeChild(node); }
			});
			if (parts.badge.parentNode !== sideEl) {
				sideEl.insertBefore(parts.badge, parts.topic && parts.topic.parentNode === sideEl ? parts.topic : null);
			}
		}

		if (unread > 0) {
			parts.badge.textContent = num(unread);
			parts.badge.removeAttribute('hidden');
		} else {
			parts.badge.textContent = '';
			parts.badge.setAttribute('hidden', 'hidden');
		}

		var topics = parseInt(t.topic_count, 10) || 0;
		if (topics > 0) {
			parts.topic.textContent = String(I18N.topics || '%d topics').replace('%d', num(topics));
			parts.topic.removeAttribute('hidden');
		} else {
			parts.topic.textContent = '';
			parts.topic.setAttribute('hidden', 'hidden');
		}

		var label = title;
		if (unread > 0) { label += ' — ' + num(unread); }
		row.setAttribute('aria-label', label);
		row.title = title;
	}

	function platformLabel(t) {
		return String((t && (t.platform_label || t.platform)) || '');
	}

	/** Reconcile the DOM with the payload: patch, never rebuild. */
	function reconcile(opts) {
		opts = opts || {};
		var shell = buildShell();
		if (!shell) { return; }
		var scroll = shell.scroll;

		renderTabs();

		// Drop the loading placeholders once real data is here.
		var loaders = scroll.querySelectorAll('.uniom-inbox-skeleton, .uniom-loading');
		Array.prototype.forEach.call(loaders, function (node) {
			if (node.parentNode) { node.parentNode.removeChild(node); }
		});

		var desired = visibleThreads();
		var wanted = {};
		$.each(desired, function (i, t) { wanted[keyOf(t)] = t; });

		// The core re-appends its directory-search block after every render
		// and the archived row is re-created below: drop last round's nodes.
		Array.prototype.slice.call(scroll.querySelectorAll('.uniom-tl-archived-row, .uniom-dir-results')).forEach(function (node) {
			if (node.parentNode) { node.parentNode.removeChild(node); }
		});

		// Remove rows that are filtered out (kept in the map for re-use).
		Object.keys(state.rows).forEach(function (key) {
			if (wanted[key]) { return; }
			var node = state.rows[key];
			if (node && node.parentNode) { node.parentNode.removeChild(node); }
		});

		var prevScroll = scroll.scrollTop;
		var frag = document.createDocumentFragment();
		$.each(desired, function (i, t) {
			var key = keyOf(t);
			var row = state.rows[key];
			if (!row) {
				row = makeRow();
				state.rows[key] = row;
			}
			updateRow(row, t);
			frag.appendChild(row); // moves an existing node into place
		});

		// The archived pseudo-folder row sits at the bottom of the list.
		var counts = folderCounts();
		var archRow = el('button', 'uniom-inbox-thread-btn uniom-tl-archived-row');
		archRow.type = 'button';
		archRow.setAttribute('aria-pressed', state.archived ? 'true' : 'false');
		var archIcon = el('span', 'uniom-tl-archive-glyph');
		var archMain = el('span', 'uniom-thread-main');
		archMain.appendChild(el('strong', 'uniom-thread-title')).textContent = state.archived
			? T('t5BackInbox', 'Back to the inbox')
			: T('t5Archived', 'Archived');
		var archSide = el('span', 'uniom-thread-side');
		var archCount = el('span', 'uniom-tl-count');
		archCount.textContent = num(counts.archived || 0);
		archSide.appendChild(archCount);
		archRow.appendChild(archIcon);
		archRow.appendChild(archMain);
		archRow.appendChild(archSide);
		if (state.prefs && !state.prefs.showCounts) { archCount.setAttribute('hidden', 'hidden'); }

		frag.appendChild(archRow);

		// Empty state.
		var empty = scroll.querySelector('.uniom-tl-empty');
		if (!desired.length) {
			if (!empty) {
				empty = el('div', 'uniom-tl-empty');
				scroll.appendChild(empty);
			}
			renderEmpty(empty);
		} else if (empty && empty.parentNode) {
			empty.parentNode.removeChild(empty);
		}

		scroll.appendChild(frag);
		if (opts.keepScroll !== false) { scroll.scrollTop = prevScroll; }

		state.rendered = true;

		// Modules that paint into rows (drafts, presence) get the same event
		// the core fires for its own list.
		CTX.hooks.run('threadsRendered', { list: scroll, threads: state.threads });

		// Privacy: when previews are off, no module may leave draft text there.
		if (state.prefs && state.prefs.showPreview === false) {
			var rows = scroll.querySelectorAll('.uniom-inbox-preview');
			Array.prototype.forEach.call(rows, function (node) {
				node.textContent = T('t5PreviewHidden', 'Preview hidden');
				node.classList.remove('is-draft');
			});
		}

		updateTabBadge(counts);
	}

	function renderEmpty(node) {
		node.textContent = '';
		var search = $.trim(String($('#uniom-inbox-search').val() || ''));
		if (!state.threads.length && !search) {
			node.appendChild(el('strong', 'uniom-tl-empty-title')).textContent = T('t5EmptyTitle', 'Your inbox is empty');
			var body = el('p', 'uniom-tl-empty-body');
			body.textContent = T('t5EmptyBody', 'Customer replies appear here once an account is linked and the inbox is enabled.');
			node.appendChild(body);
			var link = el('a', 'button uniom-tl-empty-link');
			link.href = (ADMIN.ajaxUrl || '').replace('admin-ajax.php', '') + 'admin.php?page=uniom-connect&tab=accounts';
			link.textContent = T('t5OpenAccounts', 'Open Accounts');
			node.appendChild(link);
			return;
		}
		node.appendChild(el('p', 'uniom-tl-empty-body')).textContent = state.archived
			? T('t5ArchivedEmpty', 'No archived conversations.')
			: (search ? (I18N.noChats || 'No chats found') : T('t5FolderEmpty', 'No conversations in this folder.'));
	}

	function updateTabBadge(counts) {
		var total = 0;
		$.each(state.threads, function (i, t) {
			if (isArchived(t) || isMuted(t)) { return; }
			total += unreadOf(t);
		});

		var $tab = $('.uniom-tabs .nav-tab[href*="tab=inbox"]');
		if (!$tab.length) { return; }
		var $badge = $tab.find('.uniom-badge-unread');
		if (total > 0) {
			if (!$badge.length) {
				$badge = $('<span class="uniom-badge-unread">').appendTo($tab);
			}
			$badge.text(num(total));
		} else {
			$badge.remove();
		}
	}

	/** Claimed render hook entry point. */
	function renderThreads(payload) {
		if (!payload || !payload.container) { return undefined; }
		state.open = payload.open || state.open;
		var previous = state.lastSeen;
		state.threads = Array.isArray(payload.threads) ? payload.threads : [];

		buildShell();
		reconcile({ keepScroll: true });

		// A new inbound message in another chat: chime / notify.
		if (state.prefs && state.prefs.sound) {
			$.each(state.threads, function (i, t) {
				var key = keyOf(t);
				var last = String(t.last_at || '');
				if (previous[key] && previous[key] !== last && t.last_dir === 'in') {
					notifyNewMessage(t);
				}
				state.lastSeen[key] = last;
			});
		} else {
			$.each(state.threads, function (i, t) { state.lastSeen[keyOf(t)] = String(t.last_at || ''); });
		}

		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Hidden messages (delete for me)                                    */
	/* ------------------------------------------------------------------ */

	function hiddenSet(key) {
		return state.hidden[key] || {};
	}

	/** Stamp tombstones from the persisted hidden set onto the open thread. */
	function applyHidden(repaint) {
		var thread = CTX.thread();
		if (!thread) { return false; }
		var set = hiddenSet(keyOf(thread));
		if (!set || !Object.keys(set).length) { return false; }
		var states = CTX.states();
		var changed = false;
		$.each(CTX.messages(), function (i, m) {
			var id = Number(m && m.id) || 0;
			if (!id || !set[id]) { return; }
			if (states[String(id)] && states[String(id)].tombstone) { return; }
			CTX.setState(id, { tombstone: true });
			changed = true;
		});
		if (changed && repaint) { CTX.refresh(); }
		return changed;
	}

	function persistHidden(row) {
		var thread = CTX.thread();
		if (!thread || !row) { return; }
		var id = Number(row.id) || 0;
		if (id <= 0) { return; } // An unsent bubble has no row to hide.
		var key = keyOf(thread);
		if (!state.hidden[key]) { state.hidden[key] = {}; }
		state.hidden[key][id] = true;
		CTX.post('unium_inbox_set_chat_state', {
			credential_id: thread.credential_id,
			chat_id: thread.chat_id,
			flag: 'hidden',
			value: 1,
			message_row_id: id
		}).fail(function (message) {
			CTX.toast(String(message || T('t5ActionFailed', 'That change could not be saved.')), 'bad');
		});
	}

	/* ------------------------------------------------------------------ */
	/* Chat state (pin / mute / archive / unread)                         */
	/* ------------------------------------------------------------------ */

	function loadChatState(cb) {
		CTX.post('unium_inbox_chat_state', {}).done(function (d) {
			state.chats = {};
			$.each((d && d.chats) || {}, function (key, flags) {
				state.chats[key] = {
					pinned: !!flags.pinned,
					muted: !!flags.muted,
					archived: !!flags.archived,
					unread: !!flags.unread
				};
			});
			state.hidden = {};
			$.each((d && d.hidden) || {}, function (key, ids) {
				var set = {};
				$.each(ids || [], function (i, id) { set[Number(id)] = true; });
				state.hidden[key] = set;
			});
			if (state.rendered) { reconcile({ keepScroll: true }); }
			applyHidden(true);
			if (typeof cb === 'function') { cb(); }
		}).fail(function () {
			if (typeof cb === 'function') { cb(); }
		});
	}

	function setFlag(thread, flag, value, okMessage) {
		var key = keyOf(thread);
		var before = $.extend({ pinned: false, muted: false, archived: false, unread: false }, state.chats[key] || {});
		state.chats[key] = before;
		state.chats[key][flag] = !!value;
		reconcile({ keepScroll: true });

		CTX.post('unium_inbox_set_chat_state', {
			credential_id: thread.credential_id,
			chat_id: thread.chat_id,
			flag: flag,
			value: value ? 1 : 0
		}).done(function () {
			if (okMessage) { CTX.toast(okMessage, 'ok'); }
			if (flag === 'archived' && value) {
				// The row just left the main folders: keep the list honest.
				reconcile({ keepScroll: true });
			}
		}).fail(function (message) {
			state.chats[key] = before;
			reconcile({ keepScroll: true });
			CTX.toast(String(message || T('t5ActionFailed', 'That change could not be saved.')), 'bad');
		});
	}

	function markUnread(thread) {
		CTX.post('unium_inbox_set_chat_state', {
			credential_id: thread.credential_id,
			chat_id: thread.chat_id,
			flag: 'unread',
			value: 1
		}).done(function () {
			thread.unread = 1;
			// The open thread object and the list row are different objects:
			// keep the row (and its persisted flag) in step right away.
			$.each(state.threads, function (i, t) {
				if (keyOf(t) === keyOf(thread)) { t.unread = 1; }
			});
			var fkey = keyOf(thread);
			if (!state.chats[fkey]) { state.chats[fkey] = { pinned: false, muted: false, archived: false, unread: false }; }
			state.chats[fkey].unread = true;
			reconcile({ keepScroll: true });
			CTX.toast(T('t5UnreadSaved', 'Marked as unread'), 'ok');
		}).fail(function (message) {
			CTX.toast(String(message || T('t5ActionFailed', 'That change could not be saved.')), 'bad');
		});
	}

	/* ------------------------------------------------------------------ */
	/* Conversation menu (kebab in the thread header)                     */
	/* ------------------------------------------------------------------ */

	function closeChatMenu() {
		if (state.menu && state.menu.parentNode) { state.menu.parentNode.removeChild(state.menu); }
		state.menu = null;
		var trigger = document.getElementById('uniom-tl-chat-menu-btn');
		if (trigger) { trigger.setAttribute('aria-expanded', 'false'); }
	}

	function openChatMenu(trigger) {
		closeChatMenu();
		var thread = CTX.thread();
		if (!thread) { return; }
		var key = keyOf(thread);
		var flags = flagsOf(key);

		var menu = el('div', 'uniom-ctx-menu uniom-tl-chat-menu');
		menu.setAttribute('role', 'menu');
		menu.setAttribute('aria-label', T('t5ChatMenu', 'Conversation actions'));

		var addItem = function (label, fn) {
			var item = el('button', '');
			item.type = 'button';
			item.setAttribute('role', 'menuitem');
			item.tabIndex = -1;
			item.textContent = label;
			item.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();
				closeChatMenu();
				fn();
			});
			menu.appendChild(item);
			return item;
		};

		addItem(T('t5MarkUnread', 'Mark as unread'), function () { markUnread(thread); });
		addItem(flags.pinned ? T('t5Unpin', 'Unpin conversation') : T('t5Pin', 'Pin conversation'), function () {
			setFlag(thread, 'pinned', !flags.pinned, flags.pinned ? T('t5UnpinnedSaved', 'Conversation unpinned') : T('t5PinnedSaved', 'Conversation pinned'));
		});
		addItem(flags.muted ? T('t5Unmute', 'Unmute conversation') : T('t5Mute', 'Mute conversation'), function () {
			setFlag(thread, 'muted', !flags.muted, flags.muted ? T('t5UnmutedSaved', 'Conversation unmuted') : T('t5MutedSaved', 'Conversation muted'));
		});
		addItem(flags.archived ? T('t5Unarchive', 'Unarchive conversation') : T('t5Archive', 'Archive conversation'), function () {
			setFlag(thread, 'archived', !flags.archived, flags.archived ? T('t5UnarchivedSaved', 'Conversation unarchived') : T('t5ArchivedSaved', 'Conversation archived'));
		});

		document.body.appendChild(menu);
		var rect = trigger.getBoundingClientRect();
		var width = menu.offsetWidth;
		var height = menu.offsetHeight;
		var left = Math.min(Math.max(8, rect.right - width), window.innerWidth - width - 8);
		var top = Math.min(rect.bottom + 4, window.innerHeight - height - 8);
		menu.style.left = left + 'px';
		menu.style.top = top + 'px';

		state.menu = menu;
		trigger.setAttribute('aria-expanded', 'true');
		var first = menu.querySelector('button');
		if (first) { first.focus(); }

		menu.addEventListener('keydown', function (e) {
			var items = Array.prototype.slice.call(menu.querySelectorAll('button'));
			var index = items.indexOf(document.activeElement);
			if (e.key === 'Escape') {
				e.preventDefault();
				closeChatMenu();
				trigger.focus();
			} else if (e.key === 'ArrowDown') {
				e.preventDefault();
				items[(index + 1) % items.length].focus();
			} else if (e.key === 'ArrowUp') {
				e.preventDefault();
				items[(index - 1 + items.length) % items.length].focus();
			}
		});
	}

	/* ------------------------------------------------------------------ */
	/* Thread hooks: header button, hidden set, unread divider            */
	/* ------------------------------------------------------------------ */

	function installThreadUi(payload) {
		var thread = payload && payload.thread;
		if (!thread) { return; }
		state.active = keyOf(thread);
		markActiveRow();

		// The open chat is read now; keep the row in step until the next poll.
		var key = keyOf(thread);
		$.each(state.threads, function (i, t) {
			if (keyOf(t) === key) { t.unread = 0; }
		});
		if (!state.chats[key]) { state.chats[key] = { pinned: false, muted: false, archived: false, unread: false }; }
		state.chats[key].unread = false; // Opening clears "mark as unread".

		// Persisted "delete for me" rows.
		applyHidden(false);

		var tools = document.querySelector('#uniom-thread-view .uniom-conv-tools');
		if (tools && !document.getElementById('uniom-tl-chat-menu-btn')) {
			var btn = el('button', 'uniom-icon-btn');
			btn.type = 'button';
			btn.id = 'uniom-tl-chat-menu-btn';
			btn.setAttribute('aria-haspopup', 'menu');
			btn.setAttribute('aria-expanded', 'false');
			btn.setAttribute('title', T('t5ChatMenu', 'Conversation actions'));
			btn.setAttribute('aria-label', T('t5ChatMenu', 'Conversation actions'));
			btn.innerHTML = KEBAB_SVG;
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				e.stopPropagation();
				if (state.menu) { closeChatMenu(); return; }
				openChatMenu(btn);
			});
			tools.insertBefore(btn, tools.firstChild);
		}

		scheduleListTouch();
	}

	function decorateUnread() {
		var thread = CTX.thread();
		var box = document.getElementById('uniom-inbox-msgs');
		if (!thread || !box) { return; }

		var old = box.querySelector('.uniom-tl-unread-divider');
		if (old && old.parentNode) { old.parentNode.removeChild(old); }

		var count = 0;
		var first = null;
		var states = CTX.states();
		$.each(CTX.messages(), function (i, m) {
			if (!m || m.direction !== 'in' || Number(m.is_read)) { return; }
			if (m.__tombstone || (states[String(m.id)] && states[String(m.id)].tombstone)) { return; }
			count++;
			if (!first) { first = m; }
		});

		if (first) {
			var rowEl = box.querySelector('.uniom-msg-row[data-key="' + String(CTX.keyOf(first)).replace(/["\\]/g, '') + '"]');
			if (rowEl && rowEl.parentNode === box) {
				var divider = el('div', 'uniom-tl-unread-divider');
				divider.setAttribute('role', 'separator');
				divider.setAttribute('aria-label', T('t5UnreadDivider', 'Unread messages'));
				divider.appendChild(el('span', '')).textContent = T('t5UnreadDivider', 'Unread messages');
				box.insertBefore(divider, rowEl);
			}
		}

		var jump = document.getElementById('uniom-jump-latest');
		if (jump) {
			if (count > 0) {
				jump.setAttribute('data-count', num(count));
				jump.setAttribute('aria-label', F(T('t5JumpUnread', 'Unread: %d'), num(count)));
				jump.classList.add('has-unread');
			} else {
				jump.removeAttribute('data-count');
				jump.classList.remove('has-unread');
			}
		}
	}

	function onRowsPatched() {
		applyHidden(true);
		decorateUnread();
		maybeChime();
	}

	/* ------------------------------------------------------------------ */
	/* Notifications                                                      */
	/* ------------------------------------------------------------------ */

	var audioCtx = null;
	var lastChime = 0;

	/** One chime per poll: the list and the open thread both see the message. */
	function chimeOnce() {
		var now = Date.now();
		if (now - lastChime < 1500) { return; }
		lastChime = now;
		chime();
	}

	function chime() {
		try {
			var Ctor = window.AudioContext || window.webkitAudioContext;
			if (!Ctor) { return; }
			if (!audioCtx) { audioCtx = new Ctor(); }
			if (audioCtx.state === 'suspended' && audioCtx.resume) { audioCtx.resume(); }
			var t = audioCtx.currentTime;
			[880, 1174].forEach(function (freq, i) {
				var osc = audioCtx.createOscillator();
				var gain = audioCtx.createGain();
				osc.type = 'sine';
				osc.frequency.value = freq;
				gain.gain.setValueAtTime(0.0001, t + i * 0.12);
				gain.gain.exponentialRampToValueAtTime(0.18, t + i * 0.12 + 0.02);
				gain.gain.exponentialRampToValueAtTime(0.0001, t + i * 0.12 + 0.22);
				osc.connect(gain);
				gain.connect(audioCtx.destination);
				osc.start(t + i * 0.12);
				osc.stop(t + i * 0.12 + 0.24);
			});
		} catch (e) { /* no audio: stay silent */ }
	}

	function desktopNotify(title, body) {
		if (!state.prefs || !state.prefs.desktopNotify) { return; }
		if (!('Notification' in window) || Notification.permission !== 'granted') { return; }
		if (!document.hidden) { return; }
		try {
			new Notification(String(title || 'Uniom'), { body: String(body || ''), tag: 'uniom-inbox' });
		} catch (e) { /* some browsers only allow service workers */ }
	}

	function notifyNewMessage(t) {
		if (!state.prefs) { return; }
		if (state.prefs.sound) { chimeOnce(); }
		desktopNotify(titleOf(t), String(t.last_text || '').slice(0, 120));
	}

	/** Chime once when a new inbound row lands in the open thread. */
	function maybeChime() {
		if (!state.prefs || !state.prefs.sound) { return; }
		var thread = CTX.thread();
		if (!thread) { return; }
		var sig = threadSig(thread);
		var maxId = 0;
		$.each(CTX.messages(), function (i, m) {
			if (m && m.direction === 'in' && !m.__pending) {
				maxId = Math.max(maxId, Number(m.id) || 0);
			}
		});
		if (!maxId) { return; }
		if (state.inbound[sig] === undefined) {
			state.inbound[sig] = maxId;
			return;
		}
		if (maxId > state.inbound[sig]) {
			state.inbound[sig] = maxId;
			chimeOnce();
			desktopNotify(titleOf(thread), '');
		}
	}

	/* ------------------------------------------------------------------ */
	/* Settings drawer                                                    */
	/* ------------------------------------------------------------------ */

	function applyTheme() {
		if (!state.prefs) { return; }
		var choice = state.prefs.theme || 'light';
		var dark = choice === 'dark';
		if (choice === 'auto') {
			dark = !!(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
		}
		document.documentElement.setAttribute('data-uniom-theme', dark ? 'dark' : 'light');
	}

	function applyDensity() {
		if (!state.prefs) { return; }
		document.documentElement.setAttribute('data-uniom-density', state.prefs.density === 'compact' ? 'compact' : 'comfortable');
	}

	function applyFontSize() {
		if (!state.prefs) { return; }
		document.documentElement.style.setProperty('--uniom-msg-size', (parseInt(state.prefs.fontSize, 10) || 14) + 'px');
	}

	function applySendKey() {
		if (!state.prefs) { return; }
		if (CTX.setSendKey) { CTX.setSendKey(state.prefs.sendKey); }
		if (ADMIN.composer) { ADMIN.composer.sendKey = state.prefs.sendKey; }
	}

	function applyMediaGate() {
		if (!ADMIN.media || !state.prefs) { return; }
		var policy = 'none';
		if (state.mediaAllowed && state.prefs.mediaAutodownload) {
			policy = state.mediaSite === 'all' ? 'all' : 'images';
		}
		ADMIN.media.autodownload = policy;
		ADMIN.media.autodownloadMax = (parseInt(state.prefs.mediaMaxMb, 10) || 5) * 1048576;
	}

	function applyPrefs() {
		applyTheme();
		applyDensity();
		applyFontSize();
		applySendKey();
		applyMediaGate();
		document.documentElement.setAttribute('data-uniom-counts', state.prefs.showCounts ? 'on' : 'off');
		if (state.rendered) { reconcile({ keepScroll: true }); }
	}

	function savePrefs() {
		if (!state.prefs) { return; }
		var status = document.getElementById('uniom-tl-saved');
		if (status) { status.textContent = I18N.saving || 'Saving…'; }
		clearTimeout(state.saveTimer);
		state.saveTimer = setTimeout(function () {
			CTX.post('unium_inbox_save_prefs', { prefs: JSON.stringify(state.prefs) }).done(function () {
				if (status) {
					status.textContent = I18N.saved || 'Saved';
					clearTimeout(state.savedTimer);
					state.savedTimer = setTimeout(function () { status.textContent = ''; }, 1600);
				}
			}).fail(function (message) {
				if (status) { status.textContent = ''; }
				CTX.toast(String(message || T('t5PrefsFailed', 'Preferences could not be saved.')), 'bad');
			});
		}, 400);
	}

	function loadPrefs() {
		CTX.post('unium_inbox_prefs', {}).done(function (d) {
			state.prefs = $.extend({}, (d && d.prefs) || {});
			state.mediaAllowed = !d || d.mediaAllowed !== false;
			state.mediaSite = (d && d.mediaSite) || 'images';
			applyPrefs();
			fillDrawer();
		});
	}

	function switchRow(labelText, input) {
		var label = el('label', 'uniom-tl-switch');
		var span = el('span', 'uniom-tl-switch-label');
		span.textContent = labelText;
		label.appendChild(input);
		var track = el('span', 'uniom-tl-switch-track');
		track.setAttribute('aria-hidden', 'true');
		label.appendChild(track);
		label.appendChild(span);
		return label;
	}

	function checkbox(id) {
		var input = document.createElement('input');
		input.type = 'checkbox';
		input.id = id;
		input.setAttribute('role', 'switch');
		return input;
	}

	function field(labelText, control, id) {
		var wrap = el('div', 'uniom-tl-field');
		var label = el('label', 'uniom-tl-field-label');
		label.setAttribute('for', id || (control.id || ''));
		label.textContent = labelText;
		wrap.appendChild(label);
		wrap.appendChild(control);
		return wrap;
	}

	function select(id, options) {
		var node = document.createElement('select');
		node.id = id;
		node.className = 'uniom-select uniom-tl-select';
		options.forEach(function (opt) {
			var o = document.createElement('option');
			o.value = opt[0];
			o.textContent = opt[1];
			node.appendChild(o);
		});
		return node;
	}

	function buildDrawer() {
		var host = document.querySelector('.uniom-inbox');
		if (!host || document.getElementById('uniom-inbox-settings')) { return; }

		var gear = el('button', 'button uniom-tl-gear uniom-inbox-settings-btn');
		gear.type = 'button';
		gear.id = 'uniom-inbox-settings-btn';
		gear.setAttribute('data-uniom-settings', '1');
		gear.setAttribute('aria-haspopup', 'dialog');
		gear.setAttribute('aria-expanded', 'false');
		gear.setAttribute('aria-controls', 'uniom-inbox-settings');
		gear.setAttribute('aria-label', T('t5Settings', 'Inbox settings'));
		gear.setAttribute('title', T('t5Settings', 'Inbox settings'));
		gear.innerHTML = GEAR_SVG + '<span class="uniom-tl-gear-label">' + T('t5Settings', 'Inbox settings') + '</span>';
		var toolbar = host.querySelector('.uniom-inbox-toolbar-row');
		if (toolbar) { toolbar.appendChild(gear); }

		var scrim = el('div', 'uniom-tl-scrim');
		scrim.setAttribute('hidden', 'hidden');
		host.appendChild(scrim);

		var drawer = el('aside', 'uniom-tl-settings');
		drawer.id = 'uniom-inbox-settings';
		drawer.setAttribute('data-uniom-settings-panel', '1');
		drawer.setAttribute('role', 'dialog');
		drawer.setAttribute('aria-modal', 'true');
		drawer.setAttribute('aria-labelledby', 'uniom-tl-settings-title');
		drawer.setAttribute('hidden', 'hidden');
		drawer.tabIndex = -1;

		var head = el('header', 'uniom-tl-settings-head');
		var title = el('h2', 'uniom-tl-settings-title');
		title.id = 'uniom-tl-settings-title';
		title.textContent = T('t5Settings', 'Inbox settings');
		var saved = el('span', 'uniom-tl-saved');
		saved.id = 'uniom-tl-saved';
		saved.setAttribute('role', 'status');
		saved.setAttribute('aria-live', 'polite');
		var close = el('button', 'uniom-tl-settings-close');
		close.type = 'button';
		close.setAttribute('aria-label', T('t5Close', 'Close settings'));
		close.setAttribute('title', T('t5Close', 'Close settings'));
		close.textContent = 'Ã—';
		head.appendChild(title);
		head.appendChild(saved);
		head.appendChild(close);

		var body = el('div', 'uniom-tl-settings-body');
		body.id = 'uniom-tl-settings-body';

		drawer.appendChild(head);
		drawer.appendChild(body);
		host.appendChild(drawer);

		state.drawer = drawer;
		state.scrim = scrim;

		close.addEventListener('click', function () { closeDrawer(true); });
		scrim.addEventListener('click', function () { closeDrawer(true); });

		// Keep Tab inside the open drawer.
		drawer.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab') { return; }
			var focusable = Array.prototype.slice.call(
				drawer.querySelectorAll('select, input, button, a[href], [tabindex]:not([tabindex="-1"])')
			).filter(function (node) {
				return !node.disabled && node.offsetParent !== null;
			});
			if (!focusable.length) { return; }
			var first = focusable[0];
			var last = focusable[focusable.length - 1];
			if (e.shiftKey && document.activeElement === first) {
				e.preventDefault();
				last.focus();
			} else if (!e.shiftKey && document.activeElement === last) {
				e.preventDefault();
				first.focus();
			}
		});

		document.addEventListener('keydown', function (e) {
			if (e.key !== 'Escape') { return; }
			if (state.menu) { closeChatMenu(); return; }
			if (state.drawer && !state.drawer.hasAttribute('hidden')) {
				e.preventDefault();
				closeDrawer(true);
			}
		});

		document.addEventListener('mousedown', function (e) {
			if (!state.menu) { return; }
			if (state.menu.contains(e.target)) { return; }
			if (e.target && e.target.id === 'uniom-tl-chat-menu-btn') { return; }
			closeChatMenu();
		});

		gear.addEventListener('click', function () {
			if (drawer.hasAttribute('hidden')) { openDrawer(); } else { closeDrawer(true); }
		});
	}

	function openDrawer() {
		if (!state.drawer) { return; }
		fillDrawer();
		state.drawer.removeAttribute('hidden');
		if (state.scrim) { state.scrim.removeAttribute('hidden'); }
		var gear = document.getElementById('uniom-inbox-settings-btn');
		if (gear) { gear.setAttribute('aria-expanded', 'true'); }
		var first = state.drawer.querySelector('select, input, button.uniom-tl-settings-close');
		if (first) { first.focus(); }
	}

	function closeDrawer(refocus) {
		if (!state.drawer) { return; }
		state.drawer.setAttribute('hidden', 'hidden');
		if (state.scrim) { state.scrim.setAttribute('hidden', 'hidden'); }
		var gear = document.getElementById('uniom-inbox-settings-btn');
		if (gear) {
			gear.setAttribute('aria-expanded', 'false');
			if (refocus) { gear.focus(); }
		}
	}

	/** Fill (and re-fill) the drawer controls from state.prefs. */
	function fillDrawer() {
		var body = document.getElementById('uniom-tl-settings-body');
		if (!body || !state.prefs) { return; }
		var p = state.prefs;
		body.textContent = '';

		// Appearance.
		var appearance = el('section', 'uniom-tl-section');
		appearance.appendChild(el('h3', 'uniom-tl-section-title')).textContent = T('t5Theme', 'Theme');
		var theme = select('uniom-tl-theme', [
			['light', T('t5Light', 'Light')],
			['dark', T('t5Dark', 'Dark')],
			['auto', T('t5Auto', 'Auto')]
		]);
		theme.value = p.theme;
		theme.addEventListener('change', function () {
			p.theme = theme.value;
			applyTheme();
			savePrefs();
		});
		appearance.appendChild(field(T('t5Theme', 'Theme'), theme, 'uniom-tl-theme'));

		var density = select('uniom-tl-density', [
			['comfortable', T('t5Comfortable', 'Comfortable')],
			['compact', T('t5Compact', 'Compact')]
		]);
		density.value = p.density;
		density.addEventListener('change', function () {
			p.density = density.value;
			applyDensity();
			savePrefs();
		});
		appearance.appendChild(field(T('t5Density', 'Density'), density, 'uniom-tl-density'));

		var size = document.createElement('input');
		size.type = 'range';
		size.min = '12';
		size.max = '20';
		size.step = '1';
		size.id = 'uniom-tl-font';
		size.className = 'uniom-tl-range';
		size.value = String(p.fontSize);
		var sizeOut = el('output', 'uniom-tl-range-out');
		sizeOut.setAttribute('for', 'uniom-tl-font');
		sizeOut.textContent = F(T('t5Px', '%d px'), p.fontSize);
		size.addEventListener('input', function () {
			p.fontSize = parseInt(size.value, 10) || 14;
			sizeOut.textContent = F(T('t5Px', '%d px'), p.fontSize);
			applyFontSize();
		});
		size.addEventListener('change', savePrefs);
		var sizeField = field(T('t5FontSize', 'Message font size'), size, 'uniom-tl-font');
		sizeField.appendChild(sizeOut);
		appearance.appendChild(sizeField);
		body.appendChild(appearance);

		// Composer.
		var composer = el('section', 'uniom-tl-section');
		composer.appendChild(el('h3', 'uniom-tl-section-title')).textContent = T('t5SendKey', 'Send key');
		var sendKey = select('uniom-tl-sendkey', [
			['enter', T('t5EnterSends', 'Enter sends')],
			['ctrl-enter', T('t5CtrlSends', 'Ctrl+Enter sends')]
		]);
		sendKey.value = p.sendKey;
		sendKey.addEventListener('change', function () {
			p.sendKey = sendKey.value;
			applySendKey();
			savePrefs();
		});
		composer.appendChild(field(T('t5SendKey', 'Send key'), sendKey, 'uniom-tl-sendkey'));

		var preview = checkbox('uniom-tl-preview');
		preview.checked = p.showPreview !== false;
		preview.addEventListener('change', function () {
			p.showPreview = preview.checked;
			savePrefs();
			reconcile({ keepScroll: true });
		});
		composer.appendChild(switchRow(T('t5ShowPreview', 'Show message preview in the list'), preview));

		var counts = checkbox('uniom-tl-counts');
		counts.checked = p.showCounts !== false;
		counts.addEventListener('change', function () {
			p.showCounts = counts.checked;
			document.documentElement.setAttribute('data-uniom-counts', counts.checked ? 'on' : 'off');
			renderTabs();
			savePrefs();
		});
		composer.appendChild(switchRow(T('t5ShowCounts', 'Show folder counts'), counts));
		body.appendChild(composer);

		// Notifications.
		var notify = el('section', 'uniom-tl-section');
		notify.appendChild(el('h3', 'uniom-tl-section-title')).textContent = T('t5Notify', 'Notifications');

		var sound = checkbox('uniom-tl-sound');
		sound.checked = !!p.sound;
		sound.addEventListener('change', function () {
			p.sound = sound.checked;
			savePrefs();
			if (sound.checked) { chime(); }
		});
		notify.appendChild(switchRow(T('t5Sound', 'Play a sound on a new message'), sound));

		var desktop = checkbox('uniom-tl-desktop');
		desktop.checked = !!p.desktopNotify && ('Notification' in window) && Notification.permission === 'granted';
		desktop.addEventListener('change', function () {
			if (!desktop.checked) {
				p.desktopNotify = false;
				savePrefs();
				return;
			}
			requestNotifications(function (granted) {
				p.desktopNotify = granted;
				desktop.checked = granted;
				savePrefs();
			});
		});
		notify.appendChild(switchRow(T('t5Desktop', 'Desktop notifications'), desktop));

		if (!('Notification' in window)) {
			notify.appendChild(el('p', 'uniom-tl-hint')).textContent = T('t5PermissionUnsupported', 'This browser does not support desktop notifications.');
		} else if (Notification.permission === 'default') {
			var allow = el('button', 'button');
			allow.type = 'button';
			allow.textContent = T('t5Permission', 'Allow notifications');
			allow.addEventListener('click', function () {
				requestNotifications(function (granted) {
					p.desktopNotify = granted;
					desktop.checked = granted;
					savePrefs();
					CTX.toast(granted
						? T('t5PermissionGranted', 'Desktop notifications are allowed.')
						: T('t5PermissionDenied', 'The browser blocked notifications for this site.'), granted ? 'ok' : 'bad');
				});
			});
			notify.appendChild(allow);
		}
		body.appendChild(notify);

		// Media.
		var media = el('section', 'uniom-tl-section');
		media.appendChild(el('h3', 'uniom-tl-section-title')).textContent = T('t5Media', 'Media');

		var auto = checkbox('uniom-tl-media-auto');
		auto.checked = !!p.mediaAutodownload;
		auto.disabled = !state.mediaAllowed;
		auto.addEventListener('change', function () {
			p.mediaAutodownload = auto.checked;
			var maxSel = document.getElementById('uniom-tl-media-max');
			if (maxSel) { maxSel.disabled = !state.mediaAllowed || !auto.checked; }
			applyMediaGate();
			savePrefs();
		});
		media.appendChild(switchRow(T('t5MediaAuto', 'Download media automatically'), auto));

		var maxMb = select('uniom-tl-media-max', [
			['1', F(T('t5Mb', '%d MB'), 1)],
			['2', F(T('t5Mb', '%d MB'), 2)],
			['5', F(T('t5Mb', '%d MB'), 5)],
			['10', F(T('t5Mb', '%d MB'), 10)],
			['25', F(T('t5Mb', '%d MB'), 25)],
			['50', F(T('t5Mb', '%d MB'), 50)]
		]);
		maxMb.value = String(p.mediaMaxMb);
		maxMb.disabled = !state.mediaAllowed || !p.mediaAutodownload;
		maxMb.addEventListener('change', function () {
			p.mediaMaxMb = parseInt(maxMb.value, 10) || 5;
			applyMediaGate();
			savePrefs();
		});
		media.appendChild(field(T('t5MediaMax', 'Largest auto-download'), maxMb, 'uniom-tl-media-max'));

		if (!state.mediaAllowed) {
			media.appendChild(el('p', 'uniom-tl-hint')).textContent = T('t5MediaLocked', 'Media downloading is turned off for the whole site.');
		}
		body.appendChild(media);

		// Sync.
		var actions = el('section', 'uniom-tl-section uniom-tl-actions');
		var sync = el('button', 'button button-primary');
		sync.type = 'button';
		sync.id = 'uniom-tl-sync';
		sync.textContent = T('t5Sync', 'Sync now');
		sync.addEventListener('click', function () {
			var refresh = document.getElementById('uniom-inbox-refresh');
			CTX.toast(T('t5SyncStarted', 'Checking every linked account…'), 'info');
			if (refresh) { refresh.click(); }
		});
		actions.appendChild(sync);
		body.appendChild(actions);
	}

	function requestNotifications(cb) {
		if (!('Notification' in window)) {
			if (cb) { cb(false); }
			return;
		}
		if (Notification.permission === 'granted') {
			if (cb) { cb(true); }
			return;
		}
		try {
			Notification.requestPermission().then(function (result) {
				if (cb) { cb(result === 'granted'); }
			}, function () {
				if (cb) { cb(false); }
			});
		} catch (e) {
			try {
				Notification.requestPermission(function (result) {
					if (cb) { cb(result === 'granted'); }
				});
			} catch (e2) {
				if (cb) { cb(false); }
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Boot                                                               */
	/* ------------------------------------------------------------------ */

	function bindGlobal() {
		CTX.hooks.add('renderThreads', renderThreads);
		CTX.hooks.add('threadRendered', installThreadUi);
		CTX.hooks.add('rowsPatched', onRowsPatched);
		CTX.hooks.add('messageHidden', function (payload) {
			if (payload && payload.row) { persistHidden(payload.row); }
		});
		CTX.hooks.add('sendFailed', function (payload) {
			var thread = CTX.thread();
			if (!thread || !payload) { return; }
			state.failed[keyOf(thread)] = true;
			scheduleListTouch();
		});
		CTX.hooks.add('sendOk', function () {
			var thread = CTX.thread();
			if (!thread) { return; }
			delete state.failed[keyOf(thread)];
			scheduleListTouch();
		});
		CTX.hooks.add('sendCleared', function () {
			var thread = CTX.thread();
			if (!thread) { return; }
			delete state.failed[keyOf(thread)];
			scheduleListTouch();
		});

		if (window.matchMedia) {
			var mq = window.matchMedia('(prefers-color-scheme: dark)');
			var onChange = function () {
				if (state.prefs && state.prefs.theme === 'auto') { applyTheme(); }
			};
			if (mq.addEventListener) { mq.addEventListener('change', onChange); }
			else if (mq.addListener) { mq.addListener(onChange); }
		}
	}

	$(function () {
		if (!$('#uniom-threads').length) { return; }

		bindGlobal();
		buildShell();
		buildDrawer();
		// Stable programmatic handle for tests and automation.
		window.UniomInboxSettings = {
			open: function () { openDrawer(); },
			close: function () { closeDrawer(true); },
			toggle: function () {
				if (state.drawer && state.drawer.hasAttribute('hidden')) { openDrawer(); }
				else { closeDrawer(true); }
			}
		};
		loadChatState();
		loadPrefs();

		// Drafts live in localStorage and change while the reader types in the
		// open chat: refresh the list previews when the composer reports in.
		$(document).on('input', '#uniom-inbox-text', function () {
			clearTimeout(state.draftTimer);
			state.draftTimer = setTimeout(function () {
				if (state.rendered) { reconcile({ keepScroll: true }); }
			}, 700);
		});
	});
})(jQuery);
