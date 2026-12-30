/**
 * Uniom Connect — v3.0.0 WordPress Admin Chat Panel / Inbox.
 * Pure vanilla JS (no jQuery, no external CDNs, native custom dialogs only).
 * Strictly XSS-safe DOM rendering with localized Jalali dates & Persian digits.
 */
(function () {
	'use strict';

	var root = document.getElementById('uniom-chat-app');
	if (!root) {
		return;
	}

	/* ---------------------------------------------------------------------
	 * Configuration & i18n helper
	 * ------------------------------------------------------------------- */
	var cfg = window.UniomChat || {};
	var I18N = cfg.i18n || {};
	var AJAX_URL = cfg.ajaxUrl || window.ajaxurl || '/wp-admin/admin-ajax.php';
	var NONCE = cfg.nonce || '';
	var IS_FA = !!cfg.isFa;
	var IS_RTL = !!cfg.isRtl || document.dir === 'rtl' || document.documentElement.dir === 'rtl' || document.body.classList.contains('rtl');
	var PATTERN_URL = cfg.patternUrl || '';
	var ICONS = cfg.icons || {};
	var REST_NONCE = cfg.restNonce || '';

	function t(key, fallback) {
		if (Object.prototype.hasOwnProperty.call(I18N, key) && I18N[key]) {
			return String(I18N[key]);
		}
		return fallback;
	}

	/* ---------------------------------------------------------------------
	 * Constants: Wallpapers, Emojis, Quick Reactions
	 * ------------------------------------------------------------------- */
	var WALLPAPERS_LIGHT = [
		{ id: 'sky-mist', label: 'Sky Mist', bg: 'linear-gradient(135deg, #d3dce3 0%, #e4ebf1 100%)' },
		{ id: 'ice-blue', label: 'Ice Blue', bg: 'linear-gradient(135deg, #c6dcef 0%, #e6f0fa 100%)' },
		{ id: 'sage-garden', label: 'Sage Garden', bg: 'linear-gradient(135deg, #c6e2c9 0%, #e3f1dc 100%)' },
		{ id: 'warm-sand', label: 'Warm Sand', bg: 'linear-gradient(135deg, #ebe0c8 0%, #f5efe0 100%)' },
		{ id: 'peach-glow', label: 'Peach Glow', bg: 'linear-gradient(135deg, #f3d7c6 0%, #faeae0 100%)' },
		{ id: 'slate-clean', label: 'Slate Clean', bg: 'linear-gradient(135deg, #e4e8ed 0%, #f3f5f8 100%)' }
	];
	var WALLPAPERS_DARK = [
		{ id: 'obsidian', label: 'Obsidian', bg: 'linear-gradient(135deg, #0e0f11 0%, #17191d 100%)' },
		{ id: 'midnight-blue', label: 'Midnight Blue', bg: 'linear-gradient(135deg, #0c1426 0%, #162642 100%)' },
		{ id: 'deep-forest', label: 'Deep Forest', bg: 'linear-gradient(135deg, #0e1e18 0%, #172f25 100%)' },
		{ id: 'royal-plum', label: 'Royal Plum', bg: 'linear-gradient(135deg, #191326 0%, #261d38 100%)' },
		{ id: 'charcoal-slate', label: 'Charcoal Slate', bg: 'linear-gradient(135deg, #181c22 0%, #232932 100%)' },
		{ id: 'espresso', label: 'Espresso', bg: 'linear-gradient(135deg, #1c1614 0%, #2a211d 100%)' }
	];
	var QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏', '🔥', '👏'];
	var AVATAR_COLORS = ['#297afc', '#0ea5e9', '#10b981', '#8b5cf6', '#f59e0b', '#ef4444', '#ec4899', '#14b8a6', '#6366f1', '#d97706'];

	var EMOJI_CATS = [
		{
			id: 'smileys', icon: '😊',
			items: [
				['😀', 'grin smile happy لبخند خنده شاد'], ['😁', 'beam smile خوشحال خنده'], ['😂', 'joy laugh tears خنده اشک'],
				['🤣', 'rofl laugh قهقهه خنده'], ['😊', 'blush smile لبخند مهربان'], ['😇', 'angel halo فرشته'],
				['😉', 'wink چشمک'], ['😍', 'love heart eyes عاشق قلب'], ['😘', 'kiss بوسه'],
				['😋', 'yum tasty خوشمزه'], ['😎', 'cool sunglasses عینک باحال'], ['🤔', 'think فکر سوال'],
				['🤗', 'hug بغل آغوش'], ['🙂', 'slight smile لبخند'], ['😐', 'neutral meh خنثی بیحس'],
				['😔', 'sad pensive ناراحت غمگین'], ['😢', 'cry sad گریه اشک ناراحت'], ['😭', 'sob cry گریه'],
				['😮', 'wow surprised تعجب'], ['😅', 'sweat smile خنده عرق'], ['🙏', 'pray thanks please تشکر ممنون لطفا'],
				['😴', 'sleep خواب'], ['🤝', 'handshake deal توافق همکاری'], ['🫡', 'salute احترام سلام']
			]
		},
		{
			id: 'gestures', icon: '👍',
			items: [
				['👍', 'thumbs up ok like good لایک خوب تایید عالی'], ['👎', 'thumbs down bad دیسلایک بد'],
				['👏', 'clap applause تشویق آفرین'], ['🙌', 'hooray hands هورا تبریک'],
				['👌', 'ok perfect عالی اوکی'], ['✌️', 'peace victory پیروزی صلح'],
				['🤞', 'fingers crossed آرزو شانس'], ['💪', 'strong power قدرت قوی'],
				['👋', 'wave hello bye سلام خداحافظ'], ['☝️', 'point up نکته'],
				['👉', 'point right اشاره'], ['👈', 'point left اشاره'],
				['✍️', 'write یادداشت نوشتن'], ['🫶', 'heart hands قلب دست'],
				['🙋', 'raise hand سوال من'], ['🤦', 'facepalm ای بابا']
			]
		},
		{
			id: 'hearts', icon: '❤️',
			items: [
				['❤️', 'heart love red قلب عشق قرمز'], ['🧡', 'orange heart قلب نارنجی'], ['💛', 'yellow heart قلب زرد'],
				['💚', 'green heart قلب سبز'], ['💙', 'blue heart قلب آبی'], ['💜', 'purple heart قلب بنفش'],
				['🤍', 'white heart قلب سفید'], ['🖤', 'black heart قلب سیاه'], ['💖', 'sparkle heart قلب'],
				['💯', 'hundred perfect صد عالی'], ['✨', 'sparkles star درخشش ستاره'], ['🌟', 'star ستاره'],
				['🔥', 'fire hot داغ آتش عالی'], ['🎉', 'party celebrate جشن تبریک'], ['🎊', 'confetti جشن'],
				['💐', 'flowers bouquet گل هدیه'], ['🌹', 'rose flower گل رز'], ['☕', 'coffee tea قهوه چای']
			]
		},
		{
			id: 'commerce', icon: '📦',
			items: [
				['📦', 'package box order parcel بسته سفارش مرسوله'], ['🛒', 'cart shop buy سبد خرید فروشگاه'],
				['🛍️', 'shopping bag خرید کیف'], ['🚚', 'truck shipping delivery ارسال پیک پست تحویل'],
				['✈️', 'plane air mail پرواز ارسال'], ['📍', 'pin location map آدرس موقعیت نقشه'],
				['💳', 'card payment pay کارت پرداخت'], ['💰', 'money price تومان پول قیمت'],
				['🧾', 'receipt invoice فاکتور رسید'], ['🏷️', 'tag discount sale تخفیف برچسب'],
				['🎁', 'gift present هدیه کادو'], ['🏪', 'store shop مغازه فروشگاه'],
				['📞', 'phone call تلفن تماس'], ['✉️', 'email mail ایمیل نامه'],
				['📱', 'mobile phone گوشی موبایل'], ['💻', 'laptop computer کامپیوتر']
			]
		},
		{
			id: 'symbols', icon: '✅',
			items: [
				['✅', 'check done verified تایید انجام شد تیک'], ['❌', 'cross cancel no لغو خطا رد'],
				['⚠️', 'warning alert هشدار توجه'], ['ℹ️', 'info اطلاعات راهنما'],
				['❗', 'exclamation important مهم'], ['❓', 'question help سوال'],
				['⏳', 'hourglass waiting pending انتظار درحال'], ['⏰', 'alarm clock time ساعت زمان'],
				['📅', 'calendar date تاریخ تقویم'], ['🔒', 'lock secure قفل امن'],
				['🔓', 'unlock باز'], ['🔗', 'link url لینک پیوند'],
				['📌', 'pin مهم پین'], ['🔔', 'bell notify اعلان زنگ'],
				['🔕', 'mute silent بیصدا'], ['⭐', 'star favorite ستاره امتیاز']
			]
		}
	];

	/* ---------------------------------------------------------------------
	 * Persistence (Preferences & Drafts)
	 * ------------------------------------------------------------------- */
	var PREFS_KEY = 'uniom_chat_prefs_v1';
	var DRAFTS_KEY = 'uniom_chat_drafts_v1';

	function loadJson(key, fallback) {
		try {
			var raw = window.localStorage.getItem(key);
			return raw ? JSON.parse(raw) : fallback;
		} catch (e) {
			return fallback;
		}
	}

	function saveJson(key, val) {
		try {
			window.localStorage.setItem(key, JSON.stringify(val));
		} catch (e) {
			// Ignore quota/private mode errors.
		}
	}

	var defaultPrefs = {
		theme: 'auto',
		wallpaperLight: 'sky-mist',
		wallpaperDark: 'obsidian',
		pattern: true,
		fontSize: 14.5,
		density: 'comfortable',
		sendKey: 'enter',
		sound: true
	};
	var prefs = Object.assign({}, defaultPrefs, loadJson(PREFS_KEY, {}));
	var drafts = loadJson(DRAFTS_KEY, {});
	if (!drafts || typeof drafts !== 'object') {
		drafts = {};
	}

	/* ---------------------------------------------------------------------
	 * Jalali Calendar & Digit Formatting
	 * ------------------------------------------------------------------- */
	var JALALI_MONTHS = [
		'', 'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
		'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'
	];

	function toFaDigits(input) {
		var map = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
		return String(input).replace(/\d/g, function (d) { return map[Number(d)]; });
	}

	function fmtNum(input) {
		return IS_FA ? toFaDigits(input) : String(input);
	}

	function toJalali(gy, gm, gd) {
		var gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
		var gy2 = gm > 2 ? gy + 1 : gy;
		var days = 355666 + 365 * gy + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100) + Math.floor((gy2 + 399) / 400) + gd + gdm[gm - 1];
		var jy = -1595 + 33 * Math.floor(days / 12053);
		days %= 12053;
		jy += 4 * Math.floor(days / 1461);
		days %= 1461;
		if (days > 365) {
			jy += Math.floor((days - 1) / 365);
			days = (days - 1) % 365;
		}
		var jm, jd;
		if (days < 186) {
			jm = 1 + Math.floor(days / 31);
			jd = 1 + (days % 31);
		} else {
			jm = 7 + Math.floor((days - 186) / 30);
			jd = 1 + ((days - 186) % 30);
		}
		return [jy, jm, jd];
	}

	function parseUtcDate(str) {
		if (!str) { return null; }
		var s = String(str).trim();
		if (/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(s)) {
			s = s.replace(' ', 'T') + 'Z';
		} else if (/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/.test(s)) {
			s = s + 'Z';
		}
		var d = new Date(s);
		return isNaN(d.getTime()) ? null : d;
	}

	function pad2(n) {
		return n < 10 ? '0' + n : String(n);
	}

	function fmtTime(date) {
		if (!date) { return ''; }
		return fmtNum(pad2(date.getHours()) + ':' + pad2(date.getMinutes()));
	}

	function dayKey(date) {
		if (!date) { return ''; }
		return date.getFullYear() + '-' + pad2(date.getMonth() + 1) + '-' + pad2(date.getDate());
	}

	function isSameDay(a, b) {
		return a && b && dayKey(a) === dayKey(b);
	}

	function fmtDayLabel(date) {
		if (!date) { return ''; }
		var now = new Date();
		var yest = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
		if (isSameDay(date, now)) { return t('today', 'Today'); }
		if (isSameDay(date, yest)) { return t('yesterday', 'Yesterday'); }
		if (IS_FA) {
			var j = toJalali(date.getFullYear(), date.getMonth() + 1, date.getDate());
			return toFaDigits(j[2] + ' ' + JALALI_MONTHS[j[1]] + (j[0] !== toJalali(now.getFullYear(), now.getMonth() + 1, now.getDate())[0] ? ' ' + j[0] : ''));
		}
		try {
			return new Intl.DateTimeFormat(cfg.locale || 'en-US', {
				day: 'numeric',
				month: 'short',
				year: date.getFullYear() === now.getFullYear() ? undefined : 'numeric'
			}).format(date);
		} catch (e) {
			return date.toDateString();
		}
	}

	function fmtChatListTime(raw) {
		var d = parseUtcDate(raw);
		if (!d) { return ''; }
		var now = new Date();
		if (isSameDay(d, now)) { return fmtTime(d); }
		var yest = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1);
		if (isSameDay(d, yest)) { return t('yesterday', 'Yesterday'); }
		if (IS_FA) {
			var j = toJalali(d.getFullYear(), d.getMonth() + 1, d.getDate());
			var jNow = toJalali(now.getFullYear(), now.getMonth() + 1, now.getDate());
			return toFaDigits(j[2] + ' ' + JALALI_MONTHS[j[1]] + (j[0] !== jNow[0] ? ' ' + j[0] : ''));
		}
		return fmtDayLabel(d);
	}

	function fmtBytes(bytes) {
		var n = Number(bytes) || 0;
		if (n <= 0) { return ''; }
		var units = ['B', 'KB', 'MB', 'GB'];
		var idx = 0;
		while (n >= 1024 && idx < units.length - 1) {
			n /= 1024;
			idx++;
		}
		return fmtNum((idx === 0 ? Math.round(n) : n.toFixed(1)) + ' ' + units[idx]);
	}

	function fmtDuration(sec) {
		var s = Math.max(0, Math.floor(Number(sec) || 0));
		var m = Math.floor(s / 60);
		var r = s % 60;
		return fmtNum(m + ':' + pad2(r));
	}

	/* ---------------------------------------------------------------------
	 * Security Helpers (URL validation & Safe DOM construction)
	 * ------------------------------------------------------------------- */
	function sanitizeUrl(url) {
		if (!url) { return ''; }
		var s = String(url).trim();
		if (!s) { return ''; }
		if (s.charAt(0) === '/' && s.charAt(1) !== '/') {
			return s;
		}
		try {
			var parsed = new URL(s, window.location.origin);
			var p = parsed.protocol.toLowerCase();
			if (p === 'http:' || p === 'https:' || p === 'blob:') {
				return parsed.href;
			}
		} catch (e) {
			return '';
		}
		return '';
	}

	function restUrl(url) {
		var clean = sanitizeUrl(url);
		if (!clean) { return ''; }
		if (REST_NONCE && (clean.indexOf('/wp-json/') !== -1 || clean.indexOf('rest_route=') !== -1) && clean.indexOf('_wpnonce=') === -1) {
			return clean + (clean.indexOf('?') === -1 ? '?' : '&') + '_wpnonce=' + encodeURIComponent(REST_NONCE);
		}
		return clean;
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				var v = attrs[k];
				if (v === null || v === undefined || v === false) { return; }
				if (k === 'className') {
					node.className = v;
				} else if (k === 'text') {
					node.textContent = String(v);
				} else if (k === 'style' && typeof v === 'object') {
					Object.keys(v).forEach(function (sk) {
						node.style[sk] = v[sk];
					});
				} else if (k.indexOf('on') === 0 && typeof v === 'function') {
					node.addEventListener(k.slice(2).toLowerCase(), v);
				} else if (v === true) {
					node.setAttribute(k, '');
				} else {
					node.setAttribute(k, String(v));
				}
			});
		}
		if (children !== undefined && children !== null) {
			(Array.isArray(children) ? children : [children]).forEach(function (c) {
				if (c === null || c === undefined || c === false) { return; }
				if (typeof c === 'string' || typeof c === 'number') {
					node.appendChild(document.createTextNode(String(c)));
				} else {
					node.appendChild(c);
				}
			});
		}
		return node;
	}

	var SVG_PATHS = {
		search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
		x: '<path d="M18 6 6 18M6 6l12 12"/>',
		refresh: '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
		plus: '<path d="M12 5v14M5 12h14"/>',
		settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09a1.65 1.65 0 0 0 1.51-1 1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c0 .66.26 1.3.73 1.77.46.46 1.1.73 1.77.73H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
		back: '<path d="m15 18-6-6 6-6"/>',
		info: '<circle cx="12" cy="12" r="9"/><path d="M12 16v-4M12 8h.01"/>',
		send: '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
		paperclip: '<path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
		smile: '<circle cx="12" cy="12" r="9"/><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01"/>',
		zap: '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
		bell: '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
		bellOff: '<path d="M8.7 3A6 6 0 0 1 18 8a21.3 21.3 0 0 0 .6 5M17 17H3s3-2 3-9a4.67 4.67 0 0 1 .3-1.7M10.3 21a1.94 1.94 0 0 0 3.4 0M2 2l20 20"/>',
		pin: '<path d="m12 17 0 5M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V7a1 1 0 0 1 1-1 2 2 0 0 0 0-4H8a2 2 0 0 0 0 4 1 1 0 0 1 1 1Z"/>',
		archive: '<rect x="3" y="4" width="18" height="4" rx="1"/><path d="M5 8v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8M10 12h4"/>',
		reply: '<polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
		forward: '<polyline points="15 17 20 12 15 7"/><path d="M4 18v-2a4 4 0 0 1 4-4h12"/>',
		edit: '<path d="M12 20h9M16.5 3.5a2.12 2.12 0 1 1 3 3L7 19l-4 1 1-4Z"/>',
		copy: '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
		trash: '<path d="M3 6h18M8 6V4a1 1 0 0 1 1-1h6a1 1 0 0 1 1 1v2m3 0v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/>',
		more: '<circle cx="12" cy="5" r="1.4"/><circle cx="12" cy="12" r="1.4"/><circle cx="12" cy="19" r="1.4"/>',
		check: '<path d="m5 12 5 5L20 7"/>',
		checks: '<path d="m2 12 5 5L17 7M12 17l5-5m5-5-5 5"/>',
		alert: '<circle cx="12" cy="12" r="9"/><path d="M12 8v4M12 16h.01"/>',
		clock: '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
		play: '<polygon points="6 4 20 12 6 20 6 4" fill="currentColor" stroke="none"/>',
		pause: '<rect x="6" y="4" width="4" height="16" rx="1" fill="currentColor" stroke="none"/><rect x="14" y="4" width="4" height="16" rx="1" fill="currentColor" stroke="none"/>',
		download: '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
		eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
		mapPin: '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0Z"/><circle cx="12" cy="10" r="3"/>',
		user: '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
		chevronDown: '<path d="m6 9 6 6 6-6"/>',
		chevronUp: '<path d="m18 15-6-6-6 6"/>',
		chevronLeft: '<path d="m15 18-6-6 6-6"/>',
		chevronRight: '<path d="m9 18 6-6-6-6"/>',
		zoomIn: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M11 8v6M8 11h6"/>',
		zoomOut: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5M8 11h6"/>',
		msg: '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2Z"/>',
		file: '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/>',
		link: '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
		shoppingBag: '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18M16 10a4 4 0 0 1-8 0"/>'
	};

	function svgIcon(name, size) {
		var s = size || 18;
		var wrap = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		wrap.setAttribute('viewBox', '0 0 24 24');
		wrap.setAttribute('width', String(s));
		wrap.setAttribute('height', String(s));
		wrap.setAttribute('fill', 'none');
		wrap.setAttribute('stroke', 'currentColor');
		wrap.setAttribute('stroke-width', '1.9');
		wrap.setAttribute('stroke-linecap', 'round');
		wrap.setAttribute('stroke-linejoin', 'round');
		wrap.setAttribute('aria-hidden', 'true');
		// Static developer-owned SVG path literals only.
		wrap.innerHTML = SVG_PATHS[name] || '';
		return wrap;
	}

	function bubbleTailSvg() {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', '0 0 10 14');
		svg.setAttribute('width', '10');
		svg.setAttribute('height', '14');
		svg.setAttribute('class', 'uc-msg-tail');
		svg.setAttribute('aria-hidden', 'true');
		var p = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		p.setAttribute('d', 'M10 0v14H0c5 0 9-4 10-14z');
		p.setAttribute('fill', 'currentColor');
		svg.appendChild(p);
		return svg;
	}

	/* Safe HTML subset + URL linkifier (zero innerHTML on user text!) */
	function appendLinkified(parent, text) {
		var urlRe = /(https?:\/\/[^\s<>"')]+)/gi;
		var last = 0;
		var m;
		while ((m = urlRe.exec(text)) !== null) {
			if (m.index > last) {
				appendWithBreaks(parent, text.slice(last, m.index));
			}
			var rawUrl = m[1];
			var safe = sanitizeUrl(rawUrl);
			if (safe) {
				parent.appendChild(el('a', {
					href: safe,
					target: '_blank',
					rel: 'noopener noreferrer',
					text: rawUrl
				}));
			} else {
				parent.appendChild(document.createTextNode(rawUrl));
			}
			last = m.index + rawUrl.length;
		}
		if (last < text.length) {
			appendWithBreaks(parent, text.slice(last));
		}
	}

	function appendWithBreaks(parent, text) {
		var parts = text.split('\n');
		parts.forEach(function (part, idx) {
			if (idx > 0) {
				parent.appendChild(document.createElement('br'));
			}
			if (part) {
				parent.appendChild(document.createTextNode(part));
			}
		});
	}

	function renderRichText(text) {
		var frag = document.createDocumentFragment();
		var str = String(text || '');
		if (!str) { return frag; }
		var tagRe = /<\/?(b|strong|i|em|u|s|code|pre|a)(?:\s+href\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?\s*>/gi;
		var stack = [frag];
		var last = 0;
		var m;
		var tagMap = { b: 'strong', strong: 'strong', i: 'em', em: 'em', u: 'u', s: 's', code: 'code', pre: 'pre', a: 'a' };

		while ((m = tagRe.exec(str)) !== null) {
			if (m.index > last) {
				var chunk = str.slice(last, m.index);
				var top = stack[stack.length - 1];
				if (top.tagName === 'A' || top.tagName === 'CODE' || top.tagName === 'PRE') {
					appendWithBreaks(top, chunk);
				} else {
					appendLinkified(top, chunk);
				}
			}
			var full = m[0];
			var name = m[1].toLowerCase();
			var isClose = full.charAt(1) === '/';
			if (isClose) {
				if (stack.length > 1) {
					var expected = tagMap[name].toUpperCase();
					for (var i = stack.length - 1; i >= 1; i--) {
						if (stack[i].tagName === expected) {
							stack.length = i;
							break;
						}
					}
				}
			} else {
				var targetTag = tagMap[name];
				var node;
				if (targetTag === 'a') {
					var href = sanitizeUrl(m[2] || m[3] || m[4] || '');
					if (href) {
						node = el('a', { href: href, target: '_blank', rel: 'noopener noreferrer' });
					} else {
						node = el('span');
					}
				} else {
					node = document.createElement(targetTag);
				}
				stack[stack.length - 1].appendChild(node);
				stack.push(node);
			}
			last = m.index + full.length;
		}
		if (last < str.length) {
			var tail = str.slice(last);
			var cur = stack[stack.length - 1];
			if (cur.tagName === 'A' || cur.tagName === 'CODE' || cur.tagName === 'PRE') {
				appendWithBreaks(cur, tail);
			} else {
				appendLinkified(cur, tail);
			}
		}
		return frag;
	}

	function stripTagsForPreview(text) {
		return String(text || '').replace(/<\/?(?:b|strong|i|em|u|s|code|pre|a)(?:\s[^>]*)?>/gi, '').replace(/\s+/g, ' ').trim();
	}

	function avatarColor(seed) {
		var s = String(seed || '');
		var h = 0;
		for (var i = 0; i < s.length; i++) {
			h = ((h << 5) - h) + s.charCodeAt(i);
			h |= 0;
		}
		return AVATAR_COLORS[Math.abs(h) % AVATAR_COLORS.length];
	}

	function initialsFor(title) {
		var clean = String(title || '').replace(/^@/, '').trim();
		if (!clean) { return '?'; }
		var parts = clean.split(/\s+/).filter(Boolean);
		if (parts.length >= 2) {
			return (parts[0].charAt(0) + parts[1].charAt(0)).toUpperCase();
		}
		return clean.slice(0, 2).toUpperCase();
	}

	/* ---------------------------------------------------------------------
	 * AJAX Helper
	 * ------------------------------------------------------------------- */
	function ajaxPost(action, data) {
		var fd = (data instanceof FormData) ? data : new FormData();
		fd.append('action', action);
		fd.append('nonce', NONCE);
		if (!(data instanceof FormData) && data && typeof data === 'object') {
			Object.keys(data).forEach(function (k) {
				var v = data[k];
				if (v === undefined || v === null) { return; }
				if (Array.isArray(v)) {
					v.forEach(function (item) { fd.append(k + '[]', String(item)); });
				} else {
					fd.append(k, String(v));
				}
			});
		}
		return window.fetch(AJAX_URL, {
			method: 'POST',
			credentials: 'same-origin',
			body: fd
		}).then(function (res) {
			return res.json().catch(function () {
				throw new Error(t('error_network', 'Invalid server response.'));
			}).then(function (json) {
				if (!json || !json.success) {
					var msg = (json && json.data && json.data.message) ? json.data.message : t('error_generic', 'Request failed.');
					throw new Error(msg);
				}
				return json.data || {};
			});
		});
	}

	/* ---------------------------------------------------------------------
	 * Notification Sound (Web Audio API, unlocked on user gesture)
	 * ------------------------------------------------------------------- */
	var audioCtx = null;
	function unlockAudio() {
		try {
			var AC = window.AudioContext || window.webkitAudioContext;
			if (!AC) { return; }
			if (!audioCtx) {
				audioCtx = new AC();
			}
			if (audioCtx.state === 'suspended') {
				audioCtx.resume().catch(function () {});
			}
		} catch (e) {}
	}
	document.addEventListener('pointerdown', unlockAudio, { once: true, passive: true });
	document.addEventListener('keydown', unlockAudio, { once: true, passive: true });

	function playChime() {
		if (!prefs.sound || !audioCtx || audioCtx.state !== 'running') { return; }
		try {
			var now = audioCtx.currentTime;
			var osc = audioCtx.createOscillator();
			var gain = audioCtx.createGain();
			osc.type = 'sine';
			osc.frequency.setValueAtTime(660, now);
			osc.frequency.setValueAtTime(880, now + 0.08);
			gain.gain.setValueAtTime(0.0001, now);
			gain.gain.exponentialRampToValueAtTime(0.07, now + 0.02);
			gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.28);
			osc.connect(gain);
			gain.connect(audioCtx.destination);
			osc.start(now);
			osc.stop(now + 0.3);
		} catch (e) {}
	}

	/* ---------------------------------------------------------------------
	 * Application State
	 * ------------------------------------------------------------------- */
	var normalizeMode = function (m) {
		return m === 'webhook' ? 'webhook' : 'poll';
	};

	var state = {
		chats: [],
		archived: [],
		counts: { all: 0, private: 0, group: 0, channel: 0, unread: 0, archived: 0 },
		unreadTotal: null,
		accounts: [],
		quickReplies: [],
		inboxMode: normalizeMode(cfg.inboxMode),
		webhookUrl: cfg.webhookUrl || '',

		accountFilter: 0, // 0 = all accounts
		folder: 'all', // all | unread | private | group | channel | bot | archived
		showArchived: false,

		searchQuery: '',
		searchTab: 'chats', // chats | messages | media | files | links
		searchResults: [],
		searchLoading: false,

		activeChat: null, // chat object
		messages: [],
		pinnedMessages: [],
		hasMore: false,
		loadingMessages: false,
		loadingHistory: false,
		lastMessagesSig: '',
		msgMapByGatewayId: {},

		inChatSearchOpen: false,
		inChatSearchQuery: '',
		inChatMatches: [],
		inChatMatchIdx: -1,

		replyTo: null,
		editingMsg: null,
		pendingFile: null,
		pendingFileUrl: '',
		sendAsDocument: false,
		silentSend: false,
		sending: false,
		syncingDialogs: false,
		syncingStates: false,

		popover: null, // null | 'emoji' | 'quick'
		emojiCat: 'smileys',
		emojiQuery: '',

		drawer: null, // null | 'profile' | 'settings'
		profileTab: 'media',
		profileData: null,
		profileLoading: false,
		profileWooKey: '',
		wooCustomer: null,

		modal: null, // null | { type, ... }
		lightbox: null, // null | { items, index, zoom }
		ctxMenu: null,
		reactBar: null,

		mobileView: 'list' // list | thread
	};

	var failedAvatars = new Set();
	var activeAudio = null;
	var activeAudioMsgId = null;
	var activeAudioBtn = null;
	var audioSpeed = 1;
	var pollTimer = null;
	var pollBackoff = 8000;
	var destroyed = false;
	var searchDebounce = null;
	var draftDebounce = null;
	var dragDepth = 0;

	function draftKey(chat) {
		return chat ? (chat.credential_id + ':' + chat.chat_id) : '';
	}

	function allChats() {
		return state.chats.concat(state.archived);
	}

	function findChat(credId, chatId) {
		var list = allChats();
		for (var i = 0; i < list.length; i++) {
			if (Number(list[i].credential_id) === Number(credId) && String(list[i].chat_id) === String(chatId)) {
				return list[i];
			}
		}
		return null;
	}

	function isDarkActive() {
		if (prefs.theme === 'dark') { return true; }
		if (prefs.theme === 'light') { return false; }
		return !!(window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
	}

	function applyThemeAndPrefs() {
		var dark = isDarkActive();
		root.classList.toggle('is-dark', dark);
		root.classList.toggle('is-rtl', IS_RTL);
		root.classList.toggle('is-fa', IS_FA);
		root.classList.toggle('is-compact', prefs.density === 'compact');
		root.classList.toggle('no-pattern', !prefs.pattern);
		root.setAttribute('data-wallpaper', dark ? prefs.wallpaperDark : prefs.wallpaperLight);
		root.setAttribute('data-mobile-view', state.mobileView);
		var fs = Math.max(13, Math.min(18, Number(prefs.fontSize) || 14.5));
		root.style.setProperty('--uc-msg-font-size', fs + 'px');
		if (patternEl && PATTERN_URL) {
			patternEl.style.backgroundImage = 'url("' + PATTERN_URL.replace(/"/g, '') + '")';
		}
	}

	if (window.matchMedia) {
		var mq = window.matchMedia('(prefers-color-scheme: dark)');
		if (mq.addEventListener) {
			mq.addEventListener('change', function () {
				if (prefs.theme === 'auto') { applyThemeAndPrefs(); }
			});
		}
	}

	/* ---------------------------------------------------------------------
	 * Persistent Shell DOM Nodes
	 * ------------------------------------------------------------------- */
	root.textContent = '';

	var patternEl = el('div', { className: 'uc-wallpaper-pattern', 'aria-hidden': 'true' });
	var sidebarEl = el('aside', { className: 'uc-sidebar', 'aria-label': t('chats', 'Chats') });
	var threadEl = el('main', { className: 'uc-thread' });
	var drawerScrimEl = el('div', {
		className: 'uc-drawer-scrim',
		hidden: true,
		onClick: function () { closeDrawer(); }
	});
	var drawerEl = el('aside', { className: 'uc-drawer', hidden: true });
	var layerRootEl = el('div', { className: 'uc-layer-root' });
	var toastRootEl = el('div', { className: 'uc-toasts', 'aria-live': 'polite' });

	root.appendChild(patternEl);
	root.appendChild(sidebarEl);
	root.appendChild(threadEl);
	root.appendChild(drawerScrimEl);
	root.appendChild(drawerEl);
	root.appendChild(layerRootEl);
	root.appendChild(toastRootEl);

	/* Thread persistent sub-containers so typing & media never get blown away */
	var dropOverlayEl = el('div', { className: 'uc-drop-overlay', hidden: true }, [
		svgIcon('paperclip', 34),
		el('span', { text: t('drop_file_here', 'Drop file to send') })
	]);
	var fileInputEl = el('input', {
		type: 'file',
		hidden: true,
		onChange: function () {
			if (fileInputEl.files && fileInputEl.files[0]) {
				setPendingFile(fileInputEl.files[0]);
			}
			fileInputEl.value = '';
		}
	});
	var threadEmptyEl = el('div', { className: 'uc-thread-empty' }, [
		el('div', { className: 'uc-empty-card uc-empty-state' }, [
			svgIcon('msg', 40),
			el('strong', { text: t('select_chat_title', 'Select a conversation') }),
			el('span', { text: t('select_chat_desc', 'Choose a chat from the sidebar or start a new conversation.') })
		])
	]);
	var threadHeadEl = el('div', { className: 'uc-thread-head', hidden: true });
	var inChatSearchEl = el('div', { className: 'uc-inchat-search', hidden: true });
	var pinnedBarEl = el('div', { className: 'uc-pinned-bar', hidden: true });
	var messagesScrollEl = el('div', { className: 'uc-messages uc-scroll', hidden: true });
	var messagesInnerEl = el('div', { className: 'uc-messages-inner' });
	messagesScrollEl.appendChild(messagesInnerEl);
	var scrollBottomBtn = el('button', {
		type: 'button',
		className: 'uc-scroll-bottom-btn',
		hidden: true,
		'aria-label': t('scroll_bottom', 'Scroll to bottom'),
		onClick: function () { scrollToBottom(true); }
	}, [svgIcon('chevronDown', 20)]);
	var composerShellEl = el('div', { className: 'uc-composer-shell', hidden: true });

	threadEl.appendChild(threadEmptyEl);
	threadEl.appendChild(threadHeadEl);
	threadEl.appendChild(inChatSearchEl);
	threadEl.appendChild(pinnedBarEl);
	threadEl.appendChild(messagesScrollEl);
	threadEl.appendChild(scrollBottomBtn);
	threadEl.appendChild(composerShellEl);
	threadEl.appendChild(dropOverlayEl);
	threadEl.appendChild(fileInputEl);

	/* Scroll handler for bottom FAB & auto-load older history */
	messagesScrollEl.addEventListener('scroll', function () {
		var dist = messagesScrollEl.scrollHeight - messagesScrollEl.scrollTop - messagesScrollEl.clientHeight;
		scrollBottomBtn.hidden = dist < 180;
		if (messagesScrollEl.scrollTop < 48 && state.hasMore && !state.loadingHistory && !state.loadingMessages && state.activeChat) {
			loadOlderMessages();
		}
	});

	/* Drag & drop upload on thread pane */
	threadEl.addEventListener('dragenter', function (e) {
		if (!state.activeChat || !e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') === -1) { return; }
		e.preventDefault();
		dragDepth++;
		dropOverlayEl.hidden = false;
	});
	threadEl.addEventListener('dragover', function (e) {
		if (!state.activeChat) { return; }
		e.preventDefault();
	});
	threadEl.addEventListener('dragleave', function () {
		dragDepth = Math.max(0, dragDepth - 1);
		if (dragDepth === 0) { dropOverlayEl.hidden = true; }
	});
	threadEl.addEventListener('drop', function (e) {
		if (!state.activeChat) { return; }
		e.preventDefault();
		dragDepth = 0;
		dropOverlayEl.hidden = true;
		if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files[0]) {
			setPendingFile(e.dataTransfer.files[0]);
		}
	});

	/* ---------------------------------------------------------------------
	 * Toast notifications
	 * ------------------------------------------------------------------- */
	function toast(message, kind) {
		var node = el('div', {
			className: 'uc-toast' + (kind === 'error' ? ' is-error' : kind === 'success' ? ' is-success' : ''),
			role: kind === 'error' ? 'alert' : 'status',
			text: message
		});
		toastRootEl.appendChild(node);
		window.setTimeout(function () {
			if (node.parentNode) { node.parentNode.removeChild(node); }
		}, 3400);
	}

	/* ---------------------------------------------------------------------
	 * Reusable Components
	 * ------------------------------------------------------------------- */
	function renderAvatar(chat, sizeClass) {
		var title = chat ? (chat.title || chat.chat_id || '?') : '?';
		var cid = chat ? chat.id : 0;
		var wrap = el('div', {
			className: 'uc-avatar' + (sizeClass ? ' ' + sizeClass : ''),
			style: { background: avatarColor(chat ? (chat.chat_id || title) : '?') }
		});
		var inner = el('div', { className: 'uc-avatar-inner' });
		var initNode = el('span', { text: initialsFor(title) });
		inner.appendChild(initNode);

		var avUrl = (chat && chat.avatar_url && cid && !failedAvatars.has(cid)) ? restUrl(chat.avatar_url) : '';
		if (avUrl) {
			initNode.style.display = 'none';
			var img = el('img', {
				src: avUrl,
				alt: '',
				loading: 'lazy',
				onError: function () {
					failedAvatars.add(cid);
					img.remove();
					initNode.style.display = '';
				}
			});
			inner.appendChild(img);
		}
		wrap.appendChild(inner);

		var pIcon = (chat && (chat.platform_icon || ICONS[chat.platform])) ? sanitizeUrl(chat.platform_icon || ICONS[chat.platform]) : '';
		if (pIcon) {
			wrap.appendChild(el('img', {
				className: 'uc-avatar-badge',
				src: pIcon,
				alt: chat.platform_name || chat.platform || '',
				loading: 'lazy',
				onError: function (e) { e.target.remove(); }
			}));
		}
		return wrap;
	}

	function renderTick(deliveryState) {
		var st = String(deliveryState || '');
		if (!st) { return null; }
		if (st === 'failed') {
			return el('span', { className: 'uc-tick is-failed', title: t('state_failed', 'Failed to send') }, [svgIcon('alert', 14)]);
		}
		if (st === 'uncertain') {
			return el('span', { className: 'uc-tick is-uncertain', title: t('state_uncertain', 'Delivery unconfirmed') }, [svgIcon('clock', 13)]);
		}
		if (st === 'read') {
			return el('span', { className: 'uc-tick', title: t('state_read', 'Read'), style: { color: 'var(--uc-primary)' } }, [svgIcon('checks', 15)]);
		}
		if (st === 'delivered') {
			return el('span', { className: 'uc-tick', title: t('state_delivered', 'Delivered') }, [svgIcon('checks', 15)]);
		}
		return el('span', { className: 'uc-tick', title: t('state_sent', 'Sent') }, [svgIcon('check', 14)]);
	}

	/* ---------------------------------------------------------------------
	 * Left Sidebar Rendering
	 * ------------------------------------------------------------------- */
	var sidebarListEl = null;
	var sidebarSearchInput = null;
	var sidebarTabsContainer = null;
	var sidebarAccountsEl = null;
	var sidebarHeaderEl = null;

	function buildSidebarChrome() {
		sidebarEl.textContent = '';

		sidebarHeaderEl = el('div', { className: 'uc-sidebar-head' });
		renderSidebarHeader();

		var controls = el('div', { className: 'uc-sidebar-controls' });

		var searchClearBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn uc-search-clear',
			hidden: !state.searchQuery,
			'aria-label': t('clear_search', 'Clear search'),
			onClick: function () {
				state.searchQuery = '';
				state.searchResults = [];
				if (sidebarSearchInput) { sidebarSearchInput.value = ''; }
				searchClearBtn.hidden = true;
				renderSidebarTabs();
				renderSidebarList();
			}
		}, [svgIcon('x', 15)]);

		sidebarSearchInput = el('input', {
			type: 'search',
			className: 'uc-search-input',
			value: state.searchQuery,
			dir: 'auto',
			placeholder: t('search_placeholder', 'Search chats, messages, files...'),
			'aria-label': t('search_placeholder', 'Search chats, messages, files...'),
			onInput: function () {
				state.searchQuery = sidebarSearchInput.value;
				searchClearBtn.hidden = !state.searchQuery;
				renderSidebarTabs();
				if (state.searchTab === 'chats' || !state.searchQuery.trim()) {
					renderSidebarList();
				}
				window.clearTimeout(searchDebounce);
				if (state.searchQuery.trim().length > 0 && state.searchTab !== 'chats') {
					searchDebounce = window.setTimeout(runGlobalSearch, 280);
				} else if (state.searchQuery.trim().length >= 2 && state.searchTab === 'chats') {
					searchDebounce = window.setTimeout(runGlobalSearch, 360);
				}
			}
		});

		var searchBox = el('div', { className: 'uc-search-box' }, [
			el('span', { className: 'uc-search-icon' }, [svgIcon('search', 16)]),
			sidebarSearchInput,
			searchClearBtn
		]);

		sidebarAccountsEl = el('div', { className: 'uc-accounts-bar', hidden: state.accounts.length <= 1 });
		sidebarTabsContainer = el('div', { className: 'uc-tabs-strip', role: 'tablist' });
		sidebarListEl = el('div', { className: 'uc-chat-list uc-scroll', role: 'list' });

		controls.appendChild(searchBox);
		controls.appendChild(sidebarAccountsEl);
		controls.appendChild(sidebarTabsContainer);

		sidebarEl.appendChild(sidebarHeaderEl);
		sidebarEl.appendChild(controls);
		sidebarEl.appendChild(sidebarListEl);

		renderSidebarAccounts();
		renderSidebarTabs();
		renderSidebarList();
	}

	function renderSidebarHeader() {
		if (!sidebarHeaderEl) { return; }
		sidebarHeaderEl.textContent = '';

		var isWebhook = state.inboxMode === 'webhook';
		var modeBtn = el('button', {
			type: 'button',
			className: 'uc-mode-pill' + (isWebhook ? ' is-webhook' : ''),
			title: t('webhook_status_title', 'Webhook / Polling status'),
			onClick: function () { openWebhookModal(); }
		}, [
			el('span', { className: 'uc-mode-dot' }),
			el('span', { text: isWebhook ? t('mode_webhook', 'Webhook') : t('mode_polling', 'Polling') })
		]);

		var syncBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.syncingDialogs ? ' uc-spinning' : ''),
			disabled: state.syncingDialogs,
			title: t('sync_dialogs', 'Sync dialogs'),
			'aria-label': t('sync_dialogs', 'Sync dialogs'),
			onClick: function () { syncDialogs(); }
		}, [svgIcon('refresh', 17)]);

		var newChatBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			title: t('new_chat', 'New chat'),
			'aria-label': t('new_chat', 'New chat'),
			onClick: function () { openNewChatModal(); }
		}, [svgIcon('plus', 19)]);

		var settingsBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.drawer === 'settings' ? ' is-active' : ''),
			title: t('settings', 'Settings'),
			'aria-label': t('settings', 'Settings'),
			'aria-pressed': state.drawer === 'settings' ? 'true' : 'false',
			onClick: function () { toggleDrawer('settings'); }
		}, [svgIcon('settings', 18)]);

		var topRow = el('div', { className: 'uc-sidebar-head-row' }, [
			el('span', { className: 'uc-brand-title', text: t('inbox_title', 'Uniom Inbox') }),
			el('div', { className: 'uc-head-actions' }, [syncBtn, newChatBtn, settingsBtn])
		]);

		sidebarHeaderEl.appendChild(topRow);
		sidebarHeaderEl.appendChild(el('div', { className: 'uc-sidebar-mode-row' }, [modeBtn]));
	}

	function renderSidebarAccounts() {
		if (!sidebarAccountsEl) { return; }
		sidebarAccountsEl.hidden = state.accounts.length <= 1;
		sidebarAccountsEl.textContent = '';
		if (state.accounts.length <= 1) { return; }

		sidebarAccountsEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-acct-pill' + (state.accountFilter === 0 ? ' is-active' : ''),
			onClick: function () {
				state.accountFilter = 0;
				renderSidebarAccounts();
				renderSidebarTabs();
				renderSidebarList();
			},
			text: t('all_accounts', 'All accounts')
		}));

		state.accounts.forEach(function (a) {
			var iconUrl = sanitizeUrl(a.icon_url || ICONS[a.platform] || '');
			var active = Number(state.accountFilter) === Number(a.credential_id);
			sidebarAccountsEl.appendChild(el('button', {
				type: 'button',
				className: 'uc-acct-pill' + (active ? ' is-active' : ''),
				onClick: function () {
					state.accountFilter = Number(a.credential_id);
					renderSidebarAccounts();
					renderSidebarTabs();
					renderSidebarList();
				}
			}, [
				iconUrl ? el('img', { src: iconUrl, alt: '', onError: function (e) { e.target.remove(); } }) : null,
				el('span', { text: a.display_name || a.platform_name || a.platform || ('#' + a.credential_id) })
			]));
		});
	}

	function filteredBaseChats(source) {
		if (!state.accountFilter) { return source; }
		return source.filter(function (c) {
			return Number(c.credential_id) === Number(state.accountFilter);
		});
	}

	function computeFolderCounts() {
		var act = filteredBaseChats(state.chats);
		var arc = filteredBaseChats(state.archived);
		var counts = { all: act.length, unread: 0, private: 0, group: 0, channel: 0, bot: 0, archived: arc.length };
		act.forEach(function (c) {
			if (c.unread_count > 0) { counts.unread++; }
			if (c.chat_type === 'private') { counts.private++; }
			else if (c.chat_type === 'group' || c.chat_type === 'supergroup') { counts.group++; }
			else if (c.chat_type === 'channel') { counts.channel++; }
			else if (c.chat_type === 'bot') { counts.bot++; }
		});
		return counts;
	}

	function renderSidebarTabs() {
		if (!sidebarTabsContainer) { return; }
		sidebarTabsContainer.textContent = '';

		if (state.searchQuery.trim()) {
			var sTabs = [
				['chats', t('tab_chats', 'Chats')],
				['messages', t('tab_messages', 'Messages')],
				['media', t('tab_media', 'Media')],
				['files', t('tab_files', 'Files')],
				['links', t('tab_links', 'Links')]
			];
			sTabs.forEach(function (pair) {
				var active = state.searchTab === pair[0];
				sidebarTabsContainer.appendChild(el('button', {
					type: 'button',
					role: 'tab',
					className: 'uc-tab-btn' + (active ? ' is-active' : ''),
					'aria-selected': active ? 'true' : 'false',
					text: pair[1],
					onClick: function () {
						state.searchTab = pair[0];
						renderSidebarTabs();
						if (pair[0] === 'chats') {
							renderSidebarList();
						} else {
							runGlobalSearch();
						}
					}
				}));
			});
			return;
		}

		var counts = computeFolderCounts();
		var fTabs = [
			['all', t('folder_all', 'All'), counts.all],
			['unread', t('folder_unread', 'Unread'), counts.unread],
			['private', t('folder_direct', 'Direct'), counts.private],
			['group', t('folder_groups', 'Groups'), counts.group],
			['channel', t('folder_channels', 'Channels'), counts.channel],
			['bot', t('folder_bots', 'Bots'), counts.bot],
			['archived', t('folder_archived', 'Archived'), counts.archived]
		];
		fTabs.forEach(function (item) {
			var id = item[0], label = item[1], cnt = item[2];
			if (id === 'bot' && cnt === 0 && state.folder !== 'bot') { return; }
			var active = state.folder === id;
			sidebarTabsContainer.appendChild(el('button', {
				type: 'button',
				role: 'tab',
				className: 'uc-tab-btn' + (active ? ' is-active' : ''),
				'aria-selected': active ? 'true' : 'false',
				onClick: function () {
					state.folder = id;
					renderSidebarTabs();
					renderSidebarList();
				}
			}, [
				el('span', { text: label }),
				cnt > 0 ? el('span', { className: 'uc-tab-count', text: fmtNum(cnt) }) : null
			]));
		});
	}

	function renderChatRow(chat) {
		var isActive = state.activeChat &&
			Number(state.activeChat.credential_id) === Number(chat.credential_id) &&
			String(state.activeChat.chat_id) === String(chat.chat_id);
		var dText = (!isActive && drafts[draftKey(chat)]) ? String(drafts[draftKey(chat)]).trim() : '';

		var previewNode;
		if (dText) {
			previewNode = el('div', { className: 'uc-chat-preview', dir: 'auto' }, [
				el('span', { className: 'uc-chat-draft-tag', text: t('draft_prefix', 'Draft: ') }),
				document.createTextNode(dText)
			]);
		} else {
			previewNode = el('div', {
				className: 'uc-chat-preview',
				dir: 'auto',
				text: stripTagsForPreview(chat.last_message_text) || (chat.username ? '@' + chat.username : '')
			});
		}

		var timeWrap = el('span', { className: 'uc-chat-time-wrap' }, [
			chat.last_message_dir === 'out' ? renderTick(chat.last_message_state) : null,
			el('span', { text: fmtChatListTime(chat.last_message_at) })
		]);

		var badges = el('span', { className: 'uc-chat-badges' }, [
			chat.is_muted ? el('span', { title: t('muted', 'Muted'), style: { color: 'var(--uc-text-subtle)' } }, [svgIcon('bellOff', 13)]) : null,
			chat.is_pinned ? el('span', { title: t('pinned', 'Pinned'), style: { color: 'var(--uc-text-subtle)' } }, [svgIcon('pin', 13)]) : null,
			chat.unread_count > 0 ? el('span', {
				className: 'uc-unread-badge' + (chat.is_muted ? ' is-muted' : ''),
				text: fmtNum(chat.unread_count)
			}) : null
		]);

		var menuBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn uc-row-menu-btn',
			'aria-label': t('chat_actions', 'Chat actions'),
			onClick: function (e) {
				e.stopPropagation();
				var rect = menuBtn.getBoundingClientRect();
				openChatContextMenu(chat, rect.left, rect.bottom + 4);
			}
		}, [svgIcon('more', 14)]);

		var row = el('div', {
			role: 'listitem',
			tabIndex: 0,
			className: 'uc-chat-row' + (isActive ? ' is-active' : '') + (chat.unread_count > 0 ? ' is-unread' : ''),
			onClick: function () { openChat(chat); },
			onKeydown: function (e) {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					openChat(chat);
				}
			},
			onContextmenu: function (e) {
				e.preventDefault();
				openChatContextMenu(chat, e.clientX, e.clientY);
			}
		}, [
			renderAvatar(chat),
			el('div', { className: 'uc-chat-row-body' }, [
				el('div', { className: 'uc-chat-row-top' }, [
					el('span', { className: 'uc-chat-title', dir: 'auto', text: chat.title || chat.chat_id }),
					timeWrap
				]),
				el('div', { className: 'uc-chat-row-bottom' }, [previewNode, badges])
			]),
			menuBtn
		]);
		return row;
	}

	function renderSidebarList() {
		if (!sidebarListEl) { return; }
		sidebarListEl.textContent = '';
		var q = state.searchQuery.trim().toLowerCase();

		// Global search results (Messages / Media / Files / Links)
		if (q && state.searchTab !== 'chats') {
			if (state.searchLoading) {
				sidebarListEl.appendChild(el('div', { className: 'uc-empty-state', text: t('searching', 'Searching...') }));
				return;
			}
			if (!state.searchResults.length) {
				sidebarListEl.appendChild(el('div', { className: 'uc-empty-state', text: t('no_results', 'No results found.') }));
				return;
			}
			state.searchResults.forEach(function (item) {
				var mUrl = restUrl(item.media_url || '');
				var thumb = (state.searchTab === 'media' && mUrl && item.media_type === 'photo')
					? el('img', { className: 'uc-search-thumb', src: mUrl, alt: '', loading: 'lazy' })
					: el('div', { className: 'uc-info-card-icon' }, [svgIcon(state.searchTab === 'files' ? 'file' : state.searchTab === 'links' ? 'link' : 'msg', 18)]);

				sidebarListEl.appendChild(el('button', {
					type: 'button',
					className: 'uc-search-item',
					onClick: function () {
						var target = findChat(item.credential_id, item.chat_id) || {
							credential_id: item.credential_id,
							chat_id: item.chat_id,
							title: item.chat_title || item.chat_id
						};
						openChat(target, item.message_id || 0);
					}
				}, [
					thumb,
					el('div', { className: 'uc-search-item-body' }, [
						el('div', { className: 'uc-search-item-title' }, [
							el('span', { dir: 'auto', text: item.chat_title || item.chat_id }),
							el('span', { style: { fontSize: '10.5px', color: 'var(--uc-text-subtle)', fontWeight: '400' }, text: fmtChatListTime(item.created) })
						]),
						el('div', { className: 'uc-search-item-snippet', dir: 'auto', text: stripTagsForPreview(item.text) || item.media_name || item.media_type || '' })
					])
				]));
			});
			return;
		}

		// Local instant chat filter (plus archived toggle when viewing All)
		var list;
		if (q) {
			list = filteredBaseChats(allChats()).filter(function (c) {
				var hay = [c.title, c.username, c.phone, c.chat_id, c.last_message_text].join(' ').toLowerCase();
				return hay.indexOf(q) !== -1;
			});
		} else if (state.folder === 'archived') {
			list = filteredBaseChats(state.archived);
		} else {
			list = filteredBaseChats(state.chats).filter(function (c) {
				if (state.folder === 'unread') { return c.unread_count > 0; }
				if (state.folder === 'private') { return c.chat_type === 'private'; }
				if (state.folder === 'group') { return c.chat_type === 'group' || c.chat_type === 'supergroup'; }
				if (state.folder === 'channel') { return c.chat_type === 'channel'; }
				if (state.folder === 'bot') { return c.chat_type === 'bot'; }
				return true;
			});
		}

		// Collapsed archived section inside All tab
		var archivedList = filteredBaseChats(state.archived);
		if (!q && state.folder === 'all' && archivedList.length > 0) {
			sidebarListEl.appendChild(el('button', {
				type: 'button',
				className: 'uc-archived-toggle',
				'aria-expanded': state.showArchived ? 'true' : 'false',
				onClick: function () {
					state.showArchived = !state.showArchived;
					renderSidebarList();
				}
			}, [
				el('span', { className: 'uc-archived-toggle-left' }, [
					svgIcon('archive', 15),
					el('span', { text: t('folder_archived', 'Archived') })
				]),
				el('span', { className: 'uc-tab-count', text: fmtNum(archivedList.length) })
			]));
			if (state.showArchived) {
				archivedList.forEach(function (c) {
					sidebarListEl.appendChild(renderChatRow(c));
				});
			}
		}

		if (!list.length) {
			sidebarListEl.appendChild(el('div', {
				className: 'uc-empty-state',
				text: q ? t('no_results', 'No results found.') : t('no_chats', 'No conversations yet. Sync dialogs or start a new chat.')
			}));
			return;
		}
		list.forEach(function (c) {
			sidebarListEl.appendChild(renderChatRow(c));
		});
	}

	function runGlobalSearch() {
		var q = state.searchQuery.trim();
		if (!q) {
			state.searchResults = [];
			renderSidebarList();
			return;
		}
		state.searchLoading = true;
		if (state.searchTab !== 'chats') {
			renderSidebarList();
		}
		ajaxPost('uniom_chat_search', { q: q, tab: state.searchTab }).then(function (data) {
			if (state.searchQuery.trim() !== q) { return; }
			state.searchLoading = false;
			if (state.searchTab === 'chats') {
				// Merge server hits with local list if any weren't already loaded
				var changed = false;
				(data.results || []).forEach(function (r) {
					if (!findChat(r.credential_id, r.chat_id)) {
						state.chats.push(Object.assign({ unread_count: 0, last_message_text: '' }, r));
						changed = true;
					}
				});
				if (changed) { renderSidebarList(); }
			} else {
				state.searchResults = Array.isArray(data.results) ? data.results : [];
				renderSidebarList();
			}
		}).catch(function () {
			state.searchLoading = false;
			if (state.searchTab !== 'chats') { renderSidebarList(); }
		});
	}

	/* ---------------------------------------------------------------------
	 * Thread Header, Pinned Bar & In-Chat Search
	 * ------------------------------------------------------------------- */
	function renderThreadHeader() {
		var chat = state.activeChat;
		if (!chat) {
			threadEmptyEl.hidden = false;
			threadHeadEl.hidden = true;
			inChatSearchEl.hidden = true;
			pinnedBarEl.hidden = true;
			messagesScrollEl.hidden = true;
			composerShellEl.hidden = true;
			scrollBottomBtn.hidden = true;
			return;
		}
		threadEmptyEl.hidden = true;
		threadHeadEl.hidden = false;
		messagesScrollEl.hidden = false;
		composerShellEl.hidden = false;

		threadHeadEl.textContent = '';

		var backBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn uc-back-btn',
			'aria-label': t('back', 'Back'),
			onClick: function () {
				state.mobileView = 'list';
				root.setAttribute('data-mobile-view', 'list');
			}
		}, [svgIcon(IS_RTL ? 'chevronRight' : 'chevronLeft', 20)]);

		var acct = state.accounts.find(function (a) { return Number(a.credential_id) === Number(chat.credential_id); });
		var subParts = [];
		if (chat.platform_name || chat.platform) { subParts.push(chat.platform_name || chat.platform); }
		if (acct && acct.display_name && state.accounts.length > 1) { subParts.push(acct.display_name); }
		if (chat.username) { subParts.push('@' + chat.username); }
		else if (chat.phone) { subParts.push(chat.phone); }
		else if (chat.chat_type === 'channel') { subParts.push(t('folder_channels', 'Channels')); }
		else if (chat.chat_type === 'group' || chat.chat_type === 'supergroup') { subParts.push(t('folder_groups', 'Groups')); }

		var peerBtn = el('button', {
			type: 'button',
			className: 'uc-thread-peer',
			onClick: function () { toggleDrawer('profile'); }
		}, [
			renderAvatar(chat, 'uc-avatar-sm'),
			el('div', { className: 'uc-thread-peer-meta' }, [
				el('span', { className: 'uc-thread-title', dir: 'auto', text: chat.title || chat.chat_id }),
				el('span', { className: 'uc-thread-sub', dir: 'auto', text: subParts.join(' · ') })
			])
		]);

		var searchBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.inChatSearchOpen ? ' is-active' : ''),
			title: t('search_in_chat', 'Search in chat'),
			'aria-label': t('search_in_chat', 'Search in chat'),
			'aria-pressed': state.inChatSearchOpen ? 'true' : 'false',
			onClick: function () {
				state.inChatSearchOpen = !state.inChatSearchOpen;
				renderInChatSearch();
				renderThreadHeader();
				if (state.inChatSearchOpen) {
					var inp = inChatSearchEl.querySelector('input');
					if (inp) { inp.focus(); }
				}
			}
		}, [svgIcon('search', 18)]);

		var statesBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.syncingStates ? ' uc-spinning' : ''),
			disabled: state.syncingStates,
			title: t('sync_states', 'Refresh read receipts'),
			'aria-label': t('sync_states', 'Refresh read receipts'),
			onClick: function () { syncStates(); }
		}, [svgIcon('checks', 18)]);

		var infoBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.drawer === 'profile' ? ' is-active' : ''),
			title: t('chat_info', 'Chat info & orders'),
			'aria-label': t('chat_info', 'Chat info & orders'),
			'aria-pressed': state.drawer === 'profile' ? 'true' : 'false',
			onClick: function () { toggleDrawer('profile'); }
		}, [svgIcon('info', 18)]);

		threadHeadEl.appendChild(backBtn);
		threadHeadEl.appendChild(peerBtn);
		threadHeadEl.appendChild(el('div', { className: 'uc-head-actions' }, [searchBtn, statesBtn, infoBtn]));
	}

	function renderInChatSearch() {
		inChatSearchEl.hidden = !state.inChatSearchOpen || !state.activeChat;
		if (inChatSearchEl.hidden) { return; }
		inChatSearchEl.textContent = '';

		var inp = el('input', {
			type: 'search',
			dir: 'auto',
			value: state.inChatSearchQuery,
			placeholder: t('search_in_chat_ph', 'Search in this conversation...'),
			'aria-label': t('search_in_chat_ph', 'Search in this conversation...'),
			onInput: function () {
				state.inChatSearchQuery = inp.value;
				computeInChatMatches();
			},
			onKeydown: function (e) {
				if (e.key === 'Enter') {
					e.preventDefault();
					stepInChatMatch(e.shiftKey ? -1 : 1);
				}
			}
		});

		var countLbl = el('span', {
			className: 'uc-inchat-count',
			text: state.inChatMatches.length ? fmtNum((state.inChatMatchIdx + 1) + '/' + state.inChatMatches.length) : (state.inChatSearchQuery ? fmtNum('0') : '')
		});

		inChatSearchEl.appendChild(svgIcon('search', 16));
		inChatSearchEl.appendChild(inp);
		inChatSearchEl.appendChild(countLbl);
		inChatSearchEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			'aria-label': t('prev_match', 'Previous match'),
			onClick: function () { stepInChatMatch(-1); }
		}, [svgIcon('chevronUp', 16)]));
		inChatSearchEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			'aria-label': t('next_match', 'Next match'),
			onClick: function () { stepInChatMatch(1); }
		}, [svgIcon('chevronDown', 16)]));
		inChatSearchEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			'aria-label': t('close', 'Close'),
			onClick: function () {
				state.inChatSearchOpen = false;
				state.inChatSearchQuery = '';
				state.inChatMatches = [];
				state.inChatMatchIdx = -1;
				renderInChatSearch();
				renderThreadHeader();
			}
		}, [svgIcon('x', 16)]));
	}

	function computeInChatMatches() {
		var q = state.inChatSearchQuery.trim().toLowerCase();
		state.inChatMatches = [];
		state.inChatMatchIdx = -1;
		if (q) {
			state.messages.forEach(function (m) {
				if ((m.text || '').toLowerCase().indexOf(q) !== -1 || (m.media_name || '').toLowerCase().indexOf(q) !== -1) {
					state.inChatMatches.push(m.message_id || ('r' + m.id));
				}
			});
			if (state.inChatMatches.length) {
				state.inChatMatchIdx = state.inChatMatches.length - 1;
				jumpToMessage(state.inChatMatches[state.inChatMatchIdx]);
			}
		}
		var lbl = inChatSearchEl.querySelector('.uc-inchat-count');
		if (lbl) {
			lbl.textContent = state.inChatMatches.length ? fmtNum((state.inChatMatchIdx + 1) + '/' + state.inChatMatches.length) : (q ? fmtNum('0') : '');
		}
	}

	function stepInChatMatch(delta) {
		if (!state.inChatMatches.length) { return; }
		state.inChatMatchIdx = (state.inChatMatchIdx + delta + state.inChatMatches.length) % state.inChatMatches.length;
		jumpToMessage(state.inChatMatches[state.inChatMatchIdx]);
		var lbl = inChatSearchEl.querySelector('.uc-inchat-count');
		if (lbl) {
			lbl.textContent = fmtNum((state.inChatMatchIdx + 1) + '/' + state.inChatMatches.length);
		}
	}

	function renderPinnedBar() {
		if (!state.activeChat || !state.pinnedMessages.length) {
			pinnedBarEl.hidden = true;
			return;
		}
		var pin = state.pinnedMessages[0];
		pinnedBarEl.hidden = false;
		pinnedBarEl.textContent = '';
		pinnedBarEl.onclick = function () {
			jumpToMessage(pin.message_id || ('r' + pin.id));
		};
		pinnedBarEl.appendChild(el('span', { className: 'uc-pinned-accent' }));
		pinnedBarEl.appendChild(el('div', { className: 'uc-pinned-body' }, [
			el('div', { className: 'uc-pinned-label', text: t('pinned_message', 'Pinned message') }),
			el('div', { className: 'uc-pinned-text', dir: 'auto', text: stripTagsForPreview(pin.text) || ('[' + (pin.media_type || 'message') + ']') })
		]));
		pinnedBarEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			title: t('unpin', 'Unpin'),
			'aria-label': t('unpin', 'Unpin'),
			onClick: function (e) {
				e.stopPropagation();
				togglePinMessage({ id: pin.id, message_id: pin.message_id, is_pinned: true });
			}
		}, [svgIcon('x', 16)]));
	}

	function jumpToMessage(key) {
		var node = messagesInnerEl.querySelector('[data-msg-key="' + CSS.escape(String(key)) + '"]')
			|| messagesInnerEl.querySelector('[data-row-id="' + CSS.escape(String(key).replace(/^r/, '')) + '"]');
		if (!node) {
			toast(t('msg_not_loaded', 'Message is not in the currently loaded page.'), 'info');
			return;
		}
		node.scrollIntoView({ behavior: 'smooth', block: 'center' });
		var bubble = node.querySelector('.uc-bubble');
		if (bubble) {
			bubble.classList.remove('uc-msg-flash');
			void bubble.offsetWidth;
			bubble.classList.add('uc-msg-flash');
		}
	}

	/* ---------------------------------------------------------------------
	 * Messages Rendering (Waveform, File Cards, Polls, Location, Contact)
	 * ------------------------------------------------------------------- */
	function waveformBarsFor(seed) {
		var bars = [];
		var x = Number(seed) || 1;
		for (var i = 0; i < 30; i++) {
			x = (x * 1103515245 + 12345) & 0x7fffffff;
			var h = 22 + (x % 78);
			bars.push(h);
		}
		return bars;
	}

	function stopActiveAudio() {
		if (activeAudio) {
			activeAudio.pause();
			activeAudio = null;
		}
		if (activeAudioBtn) {
			activeAudioBtn.textContent = '';
			activeAudioBtn.appendChild(svgIcon('play', 16));
			activeAudioBtn.setAttribute('aria-label', t('play', 'Play'));
		}
		activeAudioMsgId = null;
		activeAudioBtn = null;
	}

	function renderVoicePlayer(msg) {
		var src = restUrl(msg.media_url);
		var heights = waveformBarsFor(msg.id || msg.message_id || 7);
		var barEls = [];
		var timeEl = el('span', { text: fmtDuration(msg.media_duration || 0) });
		var playBtn = el('button', {
			type: 'button',
			className: 'uc-voice-play',
			'aria-label': t('play', 'Play')
		}, [svgIcon('play', 16)]);

		var speedBtn = el('button', {
			type: 'button',
			className: 'uc-voice-speed',
			text: fmtNum(audioSpeed + 'x'),
			title: t('playback_speed', 'Playback speed'),
			onClick: function (e) {
				e.stopPropagation();
				audioSpeed = audioSpeed === 1 ? 1.5 : audioSpeed === 1.5 ? 2 : 1;
				speedBtn.textContent = fmtNum(audioSpeed + 'x');
				if (activeAudio && activeAudioMsgId === msg.id) {
					activeAudio.playbackRate = audioSpeed;
				}
			}
		});

		function updateBars(ratio) {
			var idx = Math.floor(Math.max(0, Math.min(1, ratio)) * barEls.length);
			barEls.forEach(function (b, i) {
				b.classList.toggle('is-played', i < idx);
			});
		}

		function startOrToggle(seekRatio) {
			if (!src) { return; }
			if (activeAudio && activeAudioMsgId === msg.id) {
				if (typeof seekRatio === 'number' && activeAudio.duration) {
					activeAudio.currentTime = seekRatio * activeAudio.duration;
					updateBars(seekRatio);
					return;
				}
				if (activeAudio.paused) {
					activeAudio.play().catch(function () {});
					playBtn.textContent = '';
					playBtn.appendChild(svgIcon('pause', 16));
					playBtn.setAttribute('aria-label', t('pause', 'Pause'));
				} else {
					activeAudio.pause();
					playBtn.textContent = '';
					playBtn.appendChild(svgIcon('play', 16));
					playBtn.setAttribute('aria-label', t('play', 'Play'));
				}
				return;
			}
			stopActiveAudio();
			var audio = new Audio(src);
			audio.playbackRate = audioSpeed;
			activeAudio = audio;
			activeAudioMsgId = msg.id;
			activeAudioBtn = playBtn;

			audio.addEventListener('timeupdate', function () {
				var dur = audio.duration || msg.media_duration || 1;
				updateBars(audio.currentTime / dur);
				timeEl.textContent = fmtDuration(audio.currentTime) + ' / ' + fmtDuration(dur);
			});
			audio.addEventListener('ended', function () {
				updateBars(0);
				timeEl.textContent = fmtDuration(msg.media_duration || audio.duration || 0);
				stopActiveAudio();
			});
			audio.addEventListener('loadedmetadata', function () {
				if (typeof seekRatio === 'number' && audio.duration) {
					audio.currentTime = seekRatio * audio.duration;
					updateBars(seekRatio);
				}
			});
			playBtn.textContent = '';
			playBtn.appendChild(svgIcon('pause', 16));
			playBtn.setAttribute('aria-label', t('pause', 'Pause'));
			audio.play().catch(function () {
				toast(t('audio_error', 'Could not play audio file.'), 'error');
				stopActiveAudio();
			});
		}

		playBtn.addEventListener('click', function () { startOrToggle(); });

		var waveEl = el('div', {
			className: 'uc-waveform',
			role: 'slider',
			tabIndex: 0,
			'aria-label': t('seek_audio', 'Seek audio'),
			'aria-valuemin': '0',
			'aria-valuemax': '100',
			onClick: function (e) {
				var rect = waveEl.getBoundingClientRect();
				var frac = (e.clientX - rect.left) / rect.width;
				if (IS_RTL) { frac = 1 - frac; }
				frac = Math.max(0, Math.min(1, frac));
				startOrToggle(frac);
			},
			onKeydown: function (e) {
				if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') { return; }
				e.preventDefault();
				var delta = (e.key === 'ArrowRight' ? 5 : -5) * (IS_RTL ? -1 : 1);
				if (activeAudio && activeAudioMsgId === msg.id && activeAudio.duration) {
					var next = Math.max(0, Math.min(activeAudio.duration, activeAudio.currentTime + delta));
					activeAudio.currentTime = next;
					updateBars(next / activeAudio.duration);
				}
			}
		});
		heights.forEach(function (h) {
			var b = el('span', { className: 'uc-wave-bar', style: { blockSize: h + '%' } });
			barEls.push(b);
			waveEl.appendChild(b);
		});

		return el('div', { className: 'uc-voice-player' }, [
			playBtn,
			el('div', { className: 'uc-voice-main' }, [
				waveEl,
				el('div', { className: 'uc-voice-footer' }, [timeEl, speedBtn])
			])
		]);
	}

	function fileExtOf(name) {
		var s = String(name || '');
		var dot = s.lastIndexOf('.');
		if (dot === -1 || dot === s.length - 1) { return 'file'; }
		return s.slice(dot + 1).toLowerCase().replace(/[^a-z0-9]/g, '').slice(0, 5) || 'file';
	}

	function renderFileCard(msg) {
		var fname = msg.media_name || 'file';
		var ext = fileExtOf(fname);
		var url = restUrl(msg.media_url);
		var dlUrl = url ? (url + (url.indexOf('?') === -1 ? '?' : '&') + 'download=1') : '';
		var canPreview = ['pdf', 'txt', 'csv', 'json', 'log', 'png', 'jpg', 'jpeg', 'webp', 'gif'].indexOf(ext) !== -1;

		var btns = el('div', { className: 'uc-file-btns' });
		if (canPreview && url) {
			btns.appendChild(el('button', {
				type: 'button',
				className: 'uc-icon-btn',
				title: t('preview', 'Preview'),
				'aria-label': t('preview', 'Preview'),
				onClick: function () { openFilePreviewModal(fname, ext, url, dlUrl); }
			}, [svgIcon('eye', 16)]));
		}
		if (dlUrl) {
			btns.appendChild(el('a', {
				className: 'uc-icon-btn',
				href: dlUrl,
				download: fname,
				title: t('download', 'Download'),
				'aria-label': t('download', 'Download')
			}, [svgIcon('download', 16)]));
		}

		return el('div', { className: 'uc-file-card' }, [
			el('span', { className: 'uc-file-badge', 'data-ext': ext, text: ext.slice(0, 4) }),
			el('div', { className: 'uc-file-info' }, [
				el('div', { className: 'uc-file-name', dir: 'auto', text: fname }),
				el('div', { className: 'uc-file-size', text: fmtBytes(msg.media_size) || ext.toUpperCase() })
			]),
			btns
		]);
	}

	function renderPoll(msg) {
		var poll = msg.poll;
		if (!poll || typeof poll !== 'object') { return null; }
		var opts = Array.isArray(poll.options) ? poll.options : [];
		var total = Number(poll.total_voter_count) || 0;
		var isClosed = !!poll.is_closed;

		var card = el('div', { className: 'uc-poll' }, [
			el('div', { className: 'uc-poll-q', dir: 'auto', text: poll.question || msg.media_name || t('poll', 'Poll') })
		]);

		opts.forEach(function (opt, idx) {
			var votes = Number(opt.voter_count) || 0;
			var pct = total > 0 ? Math.round((votes / total) * 100) : 0;
			card.appendChild(el('button', {
				type: 'button',
				className: 'uc-poll-opt',
				disabled: isClosed,
				onClick: function () {
					ajaxPost('uniom_chat_poll_action', {
						row_id: msg.id,
						op: 'vote',
						options: [idx]
					}).then(function (data) {
						if (data.poll && typeof data.poll === 'object' && data.poll.options) {
							msg.poll = data.poll;
						}
						renderMessages(true);
						toast(t('vote_recorded', 'Vote submitted.'), 'success');
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			}, [
				el('span', { className: 'uc-poll-bar', style: { inlineSize: pct + '%' } }),
				el('span', { className: 'uc-poll-opt-text', dir: 'auto', text: opt.text || '' }),
				el('span', { className: 'uc-poll-opt-pct', text: fmtNum(pct + '%') })
			]));
		});

		var foot = el('div', { className: 'uc-poll-foot' }, [
			el('span', { text: fmtNum(total) + ' ' + t('votes', 'votes') + (isClosed ? ' · ' + t('poll_closed', 'Closed') : '') })
		]);
		if (!isClosed && msg.direction === 'out') {
			foot.appendChild(el('button', {
				type: 'button',
				className: 'uc-btn uc-btn-sm',
				text: t('close_poll', 'Close poll'),
				onClick: function () {
					ajaxPost('uniom_chat_poll_action', { row_id: msg.id, op: 'stop' }).then(function (data) {
						msg.poll = (data.poll && data.poll.options) ? data.poll : Object.assign({}, msg.poll, { is_closed: true });
						renderMessages(true);
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			}));
		}
		card.appendChild(foot);
		return card;
	}

	function renderLocationCard(msg) {
		var parts = String(msg.media_name || '').split(',');
		var lat = parseFloat(parts[0]);
		var lon = parseFloat(parts[1]);
		var valid = !isNaN(lat) && !isNaN(lon);
		var mapUrl = valid ? ('https://www.openstreetmap.org/?mlat=' + encodeURIComponent(lat) + '&mlon=' + encodeURIComponent(lon) + '#map=15/' + encodeURIComponent(lat) + '/' + encodeURIComponent(lon)) : '';
		return el('div', { className: 'uc-info-card' }, [
			el('span', { className: 'uc-info-card-icon' }, [svgIcon('mapPin', 19)]),
			el('div', { className: 'uc-info-card-body' }, [
				el('span', { className: 'uc-info-card-title', text: t('location', 'Location') }),
				el('span', { className: 'uc-info-card-sub', text: valid ? fmtNum(lat.toFixed(5) + ', ' + lon.toFixed(5)) : (msg.media_name || '') }),
				mapUrl ? el('a', {
					className: 'uc-info-card-link',
					href: mapUrl,
					target: '_blank',
					rel: 'noopener noreferrer',
					text: t('open_map', 'Open on map')
				}) : null
			])
		]);
	}

	function renderContactCard(msg) {
		var raw = String(msg.media_name || '').trim();
		var phoneMatch = raw.match(/(\+?\d[\d\s\-]{5,}\d)/);
		var phone = phoneMatch ? phoneMatch[1].replace(/[\s\-]/g, '') : '';
		var name = phoneMatch ? raw.replace(phoneMatch[1], '').trim() : raw;
		return el('div', { className: 'uc-info-card' }, [
			el('span', { className: 'uc-info-card-icon' }, [svgIcon('user', 19)]),
			el('div', { className: 'uc-info-card-body' }, [
				el('span', { className: 'uc-info-card-title', dir: 'auto', text: name || t('contact', 'Contact') }),
				phone ? el('span', { className: 'uc-info-card-sub', dir: 'ltr', text: phone }) : null,
				phone ? el('button', {
					type: 'button',
					className: 'uc-info-card-link',
					style: { textAlign: 'start' },
					text: t('start_chat', 'Start chat'),
					onClick: function () {
						var credId = state.activeChat ? state.activeChat.credential_id : 0;
						resolveAndOpen(credId, phone);
					}
				}) : null
			])
		]);
	}

	function renderMessageRow(msg, isGroupStart, isGroupEnd, photoItems) {
		var isOut = msg.direction === 'out';
		var mKey = msg.message_id || ('r' + msg.id);
		var rowCls = 'uc-msg-row ' + (isOut ? 'is-out' : 'is-in') + (isGroupStart ? '' : ' is-grouped') + (isGroupEnd ? ' is-group-end' : '');
		var bubble = el('div', { className: 'uc-bubble' });

		if (isGroupEnd) {
			bubble.appendChild(bubbleTailSvg());
		}

		// Group chat incoming sender name
		var isGroupChat = state.activeChat && (state.activeChat.chat_type === 'group' || state.activeChat.chat_type === 'supergroup');
		if (!isOut && isGroupChat && isGroupStart && msg.sender_name) {
			bubble.appendChild(el('div', { className: 'uc-msg-sender', dir: 'auto', text: msg.sender_name }));
		}

		// Forwarded from
		if (msg.forwarded_from) {
			bubble.appendChild(el('div', { className: 'uc-fwd-header' }, [
				svgIcon('forward', 12),
				el('span', { dir: 'auto', text: t('forwarded_from', 'Forwarded from ') + msg.forwarded_from })
			]));
		}

		// Reply quote block
		if (msg.reply_to_message_id > 0) {
			var target = state.msgMapByGatewayId[msg.reply_to_message_id];
			var qAuthor = target ? (target.direction === 'out' ? t('you', 'You') : (target.sender_name || (state.activeChat ? state.activeChat.title : ''))) : t('reply', 'Reply');
			var qText = target ? (stripTagsForPreview(target.text) || ('[' + (target.media_type || 'message') + ']')) : ('#' + fmtNum(msg.reply_to_message_id));
			bubble.appendChild(el('button', {
				type: 'button',
				className: 'uc-reply-quote',
				onClick: function () { jumpToMessage(msg.reply_to_message_id); }
			}, [
				el('span', { className: 'uc-reply-quote-author', dir: 'auto', text: qAuthor }),
				el('span', { className: 'uc-reply-quote-text', dir: 'auto', text: qText })
			]));
		}

		// Media payload
		var mType = msg.media_type || '';
		var mUrl = restUrl(msg.media_url);
		if (mType === 'photo' && mUrl) {
			var pIdx = photoItems.findIndex(function (p) { return p.id === msg.id; });
			bubble.appendChild(el('button', {
				type: 'button',
				className: 'uc-media-photo-btn',
				'aria-label': t('open_image', 'Open image'),
				onClick: function () { openLightbox(photoItems, Math.max(0, pIdx)); }
			}, [
				el('img', { className: 'uc-media-photo', src: mUrl, alt: msg.media_name || '', loading: 'lazy' })
			]));
		} else if ((mType === 'video' || mType === 'animation' || mType === 'video_note') && mUrl) {
			bubble.appendChild(el('video', {
				className: 'uc-media-video',
				src: mUrl,
				controls: true,
				preload: 'metadata'
			}));
		} else if (mType === 'sticker' && mUrl) {
			bubble.appendChild(el('img', { className: 'uc-media-sticker', src: mUrl, alt: 'Sticker', loading: 'lazy' }));
		} else if (mType === 'voice' || mType === 'audio') {
			bubble.appendChild(renderVoicePlayer(msg));
		} else if (mType === 'document') {
			bubble.appendChild(renderFileCard(msg));
		} else if (mType === 'poll' || (msg.poll && typeof msg.poll === 'object')) {
			var pollNode = renderPoll(msg);
			if (pollNode) { bubble.appendChild(pollNode); }
		} else if (mType === 'location') {
			bubble.appendChild(renderLocationCard(msg));
		} else if (mType === 'contact') {
			bubble.appendChild(renderContactCard(msg));
		}

		// Text content (XSS-safe DOM parser)
		if (msg.text) {
			var textDiv = el('div', { className: 'uc-msg-text', dir: 'auto' });
			textDiv.appendChild(renderRichText(msg.text));
			bubble.appendChild(textDiv);
		}

		// Meta (edited + pinned + time + delivery state)
		var d = parseUtcDate(msg.created_iso || msg.created);
		var meta = el('span', { className: 'uc-msg-meta' }, [
			msg.is_pinned ? svgIcon('pin', 11) : null,
			msg.is_edited ? el('span', { text: t('edited', 'edited') }) : null,
			el('span', { text: fmtTime(d) }),
			isOut ? renderTick(msg.delivery_state) : null
		]);
		bubble.appendChild(meta);

		// Reactions chips
		if (msg.reactions && typeof msg.reactions === 'object' && !Array.isArray(msg.reactions)) {
			var rKeys = Object.keys(msg.reactions).filter(function (k) { return Number(msg.reactions[k]) > 0; });
			if (rKeys.length) {
				var rWrap = el('div', { className: 'uc-reactions' });
				rKeys.forEach(function (emoji) {
					rWrap.appendChild(el('button', {
						type: 'button',
						className: 'uc-reaction-chip',
						onClick: function () { sendReaction(msg, emoji); }
					}, [
						el('span', { text: emoji }),
						el('span', { text: fmtNum(msg.reactions[emoji]) })
					]));
				});
				bubble.appendChild(rWrap);
			}
		}

		// Hover action bar
		var reactBtn = el('button', {
			type: 'button',
			className: 'uc-msg-action-btn',
			title: t('react', 'React'),
			'aria-label': t('react', 'React'),
			onClick: function (e) {
				e.stopPropagation();
				var rect = reactBtn.getBoundingClientRect();
				openReactionBar(msg, rect.left, rect.top - 46);
			}
		}, [svgIcon('smile', 15)]);

		var actionsBar = el('div', { className: 'uc-msg-actions' }, [
			el('button', {
				type: 'button',
				className: 'uc-msg-action-btn',
				title: t('reply', 'Reply'),
				'aria-label': t('reply', 'Reply'),
				onClick: function () { startReply(msg); }
			}, [svgIcon('reply', 15)]),
			reactBtn,
			isOut ? el('button', {
				type: 'button',
				className: 'uc-msg-action-btn',
				title: t('edit', 'Edit'),
				'aria-label': t('edit', 'Edit'),
				onClick: function () { startEdit(msg); }
			}, [svgIcon('edit', 14)]) : null,
			el('button', {
				type: 'button',
				className: 'uc-msg-action-btn',
				title: t('copy', 'Copy'),
				'aria-label': t('copy', 'Copy'),
				onClick: function () { copyText(stripTagsForPreview(msg.text) || msg.media_name || ''); }
			}, [svgIcon('copy', 14)]),
			el('button', {
				type: 'button',
				className: 'uc-msg-action-btn',
				title: t('forward', 'Forward'),
				'aria-label': t('forward', 'Forward'),
				onClick: function () { openForwardModal(msg); }
			}, [svgIcon('forward', 15)]),
			el('button', {
				type: 'button',
				className: 'uc-msg-action-btn',
				title: msg.is_pinned ? t('unpin', 'Unpin') : t('pin', 'Pin'),
				'aria-label': msg.is_pinned ? t('unpin', 'Unpin') : t('pin', 'Pin'),
				onClick: function () { togglePinMessage(msg); }
			}, [svgIcon('pin', 14)]),
			el('button', {
				type: 'button',
				className: 'uc-msg-action-btn is-danger',
				title: t('delete', 'Delete'),
				'aria-label': t('delete', 'Delete'),
				onClick: function () { openDeleteModal(msg); }
			}, [svgIcon('trash', 14)])
		]);

		var row = el('div', {
			className: rowCls,
			'data-msg-key': String(mKey),
			'data-row-id': String(msg.id),
			onDblclick: function () { startReply(msg); }
		}, isOut ? [actionsBar, bubble] : [bubble, actionsBar]);

		return row;
	}

	function computeMessagesSig(msgs) {
		return msgs.map(function (m) {
			return [
				m.id, m.message_id, m.is_edited ? 1 : 0, m.is_pinned ? 1 : 0,
				m.delivery_state || '', (m.text || '').length,
				JSON.stringify(m.reactions || {}),
				m.poll ? (m.poll.total_voter_count + ':' + (m.poll.is_closed ? 1 : 0)) : ''
			].join('.');
		}).join('|') + '#' + (state.hasMore ? 1 : 0);
	}

	function renderMessages(force) {
		if (!state.activeChat) { return; }
		var sig = computeMessagesSig(state.messages);
		if (!force && sig === state.lastMessagesSig) {
			return; // Avoid interrupting playing <video>/<audio> or selection during 8s polls.
		}
		var wasNearBottom = (messagesScrollEl.scrollHeight - messagesScrollEl.scrollTop - messagesScrollEl.clientHeight) < 120;
		var prevHeight = messagesScrollEl.scrollHeight;
		state.lastMessagesSig = sig;

		state.msgMapByGatewayId = {};
		var photoItems = [];
		state.messages.forEach(function (m) {
			if (m.message_id > 0) { state.msgMapByGatewayId[m.message_id] = m; }
			if (m.media_type === 'photo' && m.media_url) {
				photoItems.push({ id: m.id, url: restUrl(m.media_url), name: m.media_name || 'photo.jpg', caption: stripTagsForPreview(m.text) });
			}
		});

		messagesInnerEl.textContent = '';

		if (state.loadingMessages && !state.messages.length) {
			messagesInnerEl.appendChild(el('div', { className: 'uc-empty-state', text: t('loading', 'Loading...') }));
			return;
		}

		if (state.hasMore || state.messages.length > 0) {
			messagesInnerEl.appendChild(el('div', { className: 'uc-load-more-wrap' }, [
				el('button', {
					type: 'button',
					className: 'uc-load-more-btn',
					disabled: state.loadingHistory,
					text: state.loadingHistory ? t('loading', 'Loading...') : t('load_older', 'Load older messages'),
					onClick: function () { loadOlderMessages(); }
				})
			]));
		}

		if (!state.messages.length) {
			messagesInnerEl.appendChild(el('div', { className: 'uc-empty-state' }, [
				el('span', { className: 'uc-day-pill', text: t('no_messages', 'No messages yet.') })
			]));
			return;
		}

		var prevDay = '';
		state.messages.forEach(function (msg, i) {
			var curDate = parseUtcDate(msg.created_iso || msg.created);
			var curDay = dayKey(curDate);
			if (curDay && curDay !== prevDay) {
				messagesInnerEl.appendChild(el('div', { className: 'uc-day-divider' }, [
					el('span', { className: 'uc-day-pill', text: fmtDayLabel(curDate) })
				]));
				prevDay = curDay;
			}
			var prev = i > 0 ? state.messages[i - 1] : null;
			var next = i < state.messages.length - 1 ? state.messages[i + 1] : null;
			var samePrev = prev && dayKey(parseUtcDate(prev.created_iso || prev.created)) === curDay &&
				prev.direction === msg.direction && (prev.sender_id || prev.sender_name) === (msg.sender_id || msg.sender_name);
			var sameNext = next && dayKey(parseUtcDate(next.created_iso || next.created)) === curDay &&
				next.direction === msg.direction && (next.sender_id || next.sender_name) === (msg.sender_id || msg.sender_name);

			messagesInnerEl.appendChild(renderMessageRow(msg, !samePrev, !sameNext, photoItems));
		});

		if (wasNearBottom) {
			scrollToBottom(false);
		} else if (state.loadingHistory) {
			messagesScrollEl.scrollTop = messagesScrollEl.scrollHeight - prevHeight;
		}
	}

	function scrollToBottom(smooth) {
		try {
			messagesScrollEl.scrollTo({
				top: messagesScrollEl.scrollHeight,
				behavior: smooth ? 'smooth' : 'auto'
			});
		} catch (e) {
			messagesScrollEl.scrollTop = messagesScrollEl.scrollHeight;
		}
		scrollBottomBtn.hidden = true;
	}

	/* ---------------------------------------------------------------------
	 * Composer (Drafts, Reply/Edit, Formatting, Attach, Quick Replies, Emoji)
	 * ------------------------------------------------------------------- */
	var composerTextarea = null;
	var composerSendBtn = null;
	var composerBannerEl = null;
	var composerAttachEl = null;
	var composerPopoverEl = null;
	var composerSilentBtn = null;

	function buildComposer() {
		composerShellEl.textContent = '';

		composerBannerEl = el('div', { className: 'uc-composer-banner', hidden: true });
		composerAttachEl = el('div', { className: 'uc-attach-preview', hidden: true });
		composerPopoverEl = el('div', { hidden: true });

		var toolbar = el('div', { className: 'uc-composer-toolbar' }, [
			el('button', { type: 'button', className: 'uc-fmt-btn', title: t('fmt_bold', 'Bold'), 'aria-label': t('fmt_bold', 'Bold'), text: 'B', onClick: function () { wrapSelection('<b>', '</b>'); } }),
			el('button', { type: 'button', className: 'uc-fmt-btn', title: t('fmt_italic', 'Italic'), 'aria-label': t('fmt_italic', 'Italic'), style: { fontStyle: 'italic' }, text: 'I', onClick: function () { wrapSelection('<i>', '</i>'); } }),
			el('button', { type: 'button', className: 'uc-fmt-btn', title: t('fmt_code', 'Code'), 'aria-label': t('fmt_code', 'Code'), style: { fontFamily: 'monospace' }, text: '</>', onClick: function () { wrapSelection('<code>', '</code>'); } }),
			el('button', { type: 'button', className: 'uc-fmt-btn', title: t('fmt_link', 'Insert link'), 'aria-label': t('fmt_link', 'Insert link'), onClick: function () { openLinkInsertModal(); } }, [svgIcon('link', 14)])
		]);

		composerTextarea = el('textarea', {
			className: 'uc-composer-input',
			rows: 1,
			dir: 'auto',
			placeholder: t('composer_placeholder', 'Write a message...'),
			'aria-label': t('composer_placeholder', 'Write a message...'),
			onInput: function () {
				autoGrowComposer();
				updateSendReady();
				if (!state.editingMsg && state.activeChat) {
					var k = draftKey(state.activeChat);
					var val = composerTextarea.value;
					if (val) { drafts[k] = val; } else { delete drafts[k]; }
					window.clearTimeout(draftDebounce);
					draftDebounce = window.setTimeout(function () {
						saveJson(DRAFTS_KEY, drafts);
						renderSidebarList();
					}, 200);
				}
			},
			onKeydown: function (e) {
				var wantsSend = prefs.sendKey === 'ctrl_enter'
					? (e.key === 'Enter' && (e.ctrlKey || e.metaKey))
					: (e.key === 'Enter' && !e.shiftKey && !e.isComposing);
				if (wantsSend) {
					e.preventDefault();
					handleSend();
				}
			},
			onPaste: function (e) {
				if (e.clipboardData && e.clipboardData.items) {
					for (var i = 0; i < e.clipboardData.items.length; i++) {
						var it = e.clipboardData.items[i];
						if (it.kind === 'file' && it.type.indexOf('image/') === 0) {
							var file = it.getAsFile();
							if (file) {
								e.preventDefault();
								setPendingFile(file);
								break;
							}
						}
					}
				}
			}
		});

		var emojiBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			title: t('emoji', 'Emoji'),
			'aria-label': t('emoji', 'Emoji'),
			onClick: function () {
				state.popover = state.popover === 'emoji' ? null : 'emoji';
				renderComposerPopover();
			}
		}, [svgIcon('smile', 20)]);

		var attachBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			title: t('attach_file', 'Attach file'),
			'aria-label': t('attach_file', 'Attach file'),
			onClick: function () { fileInputEl.click(); }
		}, [svgIcon('paperclip', 19)]);

		var quickBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			title: t('quick_replies', 'Quick replies & orders'),
			'aria-label': t('quick_replies', 'Quick replies & orders'),
			onClick: function () {
				state.popover = state.popover === 'quick' ? null : 'quick';
				renderComposerPopover();
			}
		}, [svgIcon('zap', 19)]);

		composerSilentBtn = el('button', {
			type: 'button',
			className: 'uc-icon-btn' + (state.silentSend ? ' is-active' : ''),
			hidden: !state.activeChat || (state.activeChat.chat_type !== 'channel' && state.activeChat.chat_type !== 'group' && state.activeChat.chat_type !== 'supergroup'),
			title: t('silent_send', 'Send silently (no notification)'),
			'aria-label': t('silent_send', 'Send silently (no notification)'),
			'aria-pressed': state.silentSend ? 'true' : 'false',
			onClick: function () {
				state.silentSend = !state.silentSend;
				composerSilentBtn.classList.toggle('is-active', state.silentSend);
				composerSilentBtn.setAttribute('aria-pressed', state.silentSend ? 'true' : 'false');
				composerSilentBtn.textContent = '';
				composerSilentBtn.appendChild(svgIcon(state.silentSend ? 'bellOff' : 'bell', 18));
			}
		}, [svgIcon(state.silentSend ? 'bellOff' : 'bell', 18)]);

		composerSendBtn = el('button', {
			type: 'button',
			className: 'uc-send-btn',
			title: t('send', 'Send'),
			'aria-label': t('send', 'Send'),
			onClick: function () { handleSend(); }
		}, [svgIcon('send', 18)]);

		var row = el('div', { className: 'uc-composer' }, [
			emojiBtn,
			attachBtn,
			quickBtn,
			composerTextarea,
			composerSilentBtn,
			composerSendBtn
		]);

		composerShellEl.appendChild(composerPopoverEl);
		composerShellEl.appendChild(composerBannerEl);
		composerShellEl.appendChild(composerAttachEl);
		composerShellEl.appendChild(toolbar);
		composerShellEl.appendChild(row);

		if (state.activeChat && !state.editingMsg) {
			composerTextarea.value = drafts[draftKey(state.activeChat)] || '';
		}
		autoGrowComposer();
		renderComposerBanner();
		renderAttachPreview();
		renderComposerPopover();
		updateSendReady();
	}

	function autoGrowComposer() {
		if (!composerTextarea) { return; }
		composerTextarea.style.height = 'auto';
		composerTextarea.style.height = Math.min(132, composerTextarea.scrollHeight) + 'px';
	}

	function updateSendReady() {
		if (!composerSendBtn || !composerTextarea) { return; }
		var hasContent = composerTextarea.value.trim().length > 0 || !!state.pendingFile;
		composerSendBtn.disabled = state.sending || !hasContent;
	}

	function wrapSelection(openTag, closeTag) {
		if (!composerTextarea) { return; }
		var start = composerTextarea.selectionStart;
		var end = composerTextarea.selectionEnd;
		var val = composerTextarea.value;
		var sel = val.slice(start, end);
		composerTextarea.value = val.slice(0, start) + openTag + sel + closeTag + val.slice(end);
		composerTextarea.focus();
		composerTextarea.selectionStart = start + openTag.length;
		composerTextarea.selectionEnd = start + openTag.length + sel.length;
		composerTextarea.dispatchEvent(new Event('input'));
	}

	function insertIntoComposer(text) {
		if (!composerTextarea) { return; }
		var cur = composerTextarea.value;
		composerTextarea.value = cur ? (cur + '\n' + text) : text;
		composerTextarea.focus();
		composerTextarea.dispatchEvent(new Event('input'));
		state.popover = null;
		renderComposerPopover();
		if (window.innerWidth <= 782 && state.activeChat) {
			closeDrawer();
			state.mobileView = 'thread';
			root.setAttribute('data-mobile-view', 'thread');
		}
	}

	function renderComposerBanner() {
		if (!composerBannerEl) { return; }
		if (!state.replyTo && !state.editingMsg) {
			composerBannerEl.hidden = true;
			return;
		}
		composerBannerEl.hidden = false;
		composerBannerEl.textContent = '';
		var isEdit = !!state.editingMsg;
		var msg = isEdit ? state.editingMsg : state.replyTo;
		composerBannerEl.appendChild(el('span', { className: 'uc-composer-banner-accent' }));
		composerBannerEl.appendChild(el('div', { className: 'uc-composer-banner-body' }, [
			el('div', { className: 'uc-composer-banner-label', text: isEdit ? t('editing_message', 'Editing message') : t('replying_to', 'Replying to') }),
			el('div', { className: 'uc-composer-banner-text', dir: 'auto', text: stripTagsForPreview(msg.text) || ('[' + (msg.media_type || 'message') + ']') })
		]));
		composerBannerEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			'aria-label': t('cancel', 'Cancel'),
			onClick: function () { cancelReplyOrEdit(); }
		}, [svgIcon('x', 16)]));
	}

	function setPendingFile(file) {
		clearPendingFile();
		state.pendingFile = file;
		if (file && file.type && file.type.indexOf('image/') === 0) {
			state.pendingFileUrl = URL.createObjectURL(file);
		}
		renderAttachPreview();
		updateSendReady();
	}

	function clearPendingFile() {
		if (state.pendingFileUrl) {
			URL.revokeObjectURL(state.pendingFileUrl);
		}
		state.pendingFile = null;
		state.pendingFileUrl = '';
		state.sendAsDocument = false;
	}

	function renderAttachPreview() {
		if (!composerAttachEl) { return; }
		if (!state.pendingFile) {
			composerAttachEl.hidden = true;
			return;
		}
		composerAttachEl.hidden = false;
		composerAttachEl.textContent = '';
		var file = state.pendingFile;
		var thumb = state.pendingFileUrl
			? el('img', { className: 'uc-attach-thumb', src: state.pendingFileUrl, alt: '' })
			: el('div', { className: 'uc-attach-thumb', style: { display: 'flex', alignItems: 'center', justifyContent: 'center' } }, [svgIcon('file', 22)]);

		var docChk = el('input', {
			type: 'checkbox',
			checked: state.sendAsDocument,
			onChange: function () { state.sendAsDocument = docChk.checked; }
		});

		composerAttachEl.appendChild(thumb);
		composerAttachEl.appendChild(el('div', { className: 'uc-attach-meta' }, [
			el('span', { className: 'uc-attach-name', dir: 'auto', text: file.name + ' (' + fmtBytes(file.size) + ')' }),
			el('label', { className: 'uc-attach-opt' }, [
				docChk,
				el('span', { text: t('send_as_file', 'Send as file (uncompressed)') })
			])
		]));
		composerAttachEl.appendChild(el('button', {
			type: 'button',
			className: 'uc-icon-btn',
			'aria-label': t('remove_file', 'Remove file'),
			onClick: function () {
				clearPendingFile();
				renderAttachPreview();
				updateSendReady();
			}
		}, [svgIcon('x', 16)]));
	}

	function renderComposerPopover() {
		if (!composerPopoverEl) { return; }
		if (!state.popover) {
			composerPopoverEl.hidden = true;
			composerPopoverEl.textContent = '';
			return;
		}
		composerPopoverEl.hidden = false;
		composerPopoverEl.textContent = '';

		if (state.popover === 'emoji') {
			var grid = el('div', { className: 'uc-emoji-grid uc-scroll' });
			var fillGrid = function () {
				grid.textContent = '';
				var q = state.emojiQuery.trim().toLowerCase();
				var pool = [];
				if (q) {
					EMOJI_CATS.forEach(function (cat) {
						cat.items.forEach(function (pair) {
							if (pair[1].toLowerCase().indexOf(q) !== -1 || pair[0] === q) { pool.push(pair[0]); }
						});
					});
				} else {
					var cat = EMOJI_CATS.find(function (c) { return c.id === state.emojiCat; }) || EMOJI_CATS[0];
					pool = cat.items.map(function (p) { return p[0]; });
				}
				pool.forEach(function (em) {
					grid.appendChild(el('button', {
						type: 'button',
						className: 'uc-emoji-btn',
						text: em,
						onClick: function () {
							if (!composerTextarea) { return; }
							var s = composerTextarea.selectionStart;
							var e = composerTextarea.selectionEnd;
							var v = composerTextarea.value;
							composerTextarea.value = v.slice(0, s) + em + v.slice(e);
							composerTextarea.selectionStart = composerTextarea.selectionEnd = s + em.length;
							composerTextarea.focus();
							composerTextarea.dispatchEvent(new Event('input'));
						}
					}));
				});
				if (!pool.length) {
					grid.appendChild(el('div', { style: { gridColumn: '1 / -1', textAlign: 'center', padding: '14px', color: 'var(--uc-text-muted)' }, text: t('no_results', 'No results found.') }));
				}
			};

			var eSearch = el('input', {
				type: 'search',
				className: 'uc-input',
				value: state.emojiQuery,
				placeholder: t('search_emoji', 'Search emoji (EN / فارسی)...'),
				'aria-label': t('search_emoji', 'Search emoji (EN / فارسی)...'),
				onInput: function () {
					state.emojiQuery = eSearch.value;
					fillGrid();
				}
			});

			var cats = el('div', { className: 'uc-emoji-cats' });
			EMOJI_CATS.forEach(function (c) {
				cats.appendChild(el('button', {
					type: 'button',
					className: 'uc-emoji-cat-btn' + (state.emojiCat === c.id ? ' is-active' : ''),
					text: c.icon,
					'aria-label': c.id,
					onClick: function () {
						state.emojiCat = c.id;
						state.emojiQuery = '';
						eSearch.value = '';
						Array.prototype.forEach.call(cats.children, function (btn, idx) {
							btn.classList.toggle('is-active', EMOJI_CATS[idx].id === c.id);
						});
						fillGrid();
					}
				}));
			});

			fillGrid();
			composerPopoverEl.appendChild(el('div', { className: 'uc-popover uc-emoji-popover' }, [eSearch, cats, grid]));
			return;
		}

		if (state.popover === 'quick') {
			var box = el('div', { className: 'uc-popover uc-quick-popover' });
			box.appendChild(el('div', { className: 'uc-popover-head', text: t('quick_replies', 'Quick replies & orders') }));
			var scroll = el('div', { className: 'uc-scroll' });

			if (state.wooCustomer && Array.isArray(state.wooCustomer.orders) && state.wooCustomer.orders.length) {
				state.wooCustomer.orders.forEach(function (o) {
					var snippet = formatOrderSnippet(o);
					scroll.appendChild(el('button', {
						type: 'button',
						className: 'uc-quick-item',
						onClick: function () { insertIntoComposer(snippet); }
					}, [
						el('span', { className: 'uc-quick-title', text: t('order_label', 'Order') + ' #' + fmtNum(o.number) + ' — ' + o.status }),
						el('span', { className: 'uc-quick-text', text: snippet })
					]));
				});
			}

			state.quickReplies.forEach(function (qr) {
				scroll.appendChild(el('button', {
					type: 'button',
					className: 'uc-quick-item',
					onClick: function () { insertIntoComposer(qr.text); }
				}, [
					el('span', { className: 'uc-quick-title', dir: 'auto', text: qr.title }),
					el('span', { className: 'uc-quick-text', dir: 'auto', text: qr.text })
				]));
			});

			if (!scroll.children.length) {
				scroll.appendChild(el('div', { className: 'uc-empty-state', text: t('no_quick_replies', 'No quick replies saved yet.') }));
			}
			box.appendChild(scroll);
			composerPopoverEl.appendChild(box);
		}
	}

	function formatOrderSnippet(o) {
		var lines = [t('order_label', 'Order') + ' #' + fmtNum(o.number) + ' (' + o.status + ') — ' + o.total];
		if (o.tracking_code) {
			lines.push(t('tracking_code', 'Tracking code') + ': ' + o.tracking_code);
		}
		return lines.join('\n');
	}

	function startReply(msg) {
		state.editingMsg = null;
		state.replyTo = msg;
		renderComposerBanner();
		if (composerTextarea) { composerTextarea.focus(); }
	}

	function startEdit(msg) {
		state.replyTo = null;
		state.editingMsg = msg;
		if (composerTextarea) {
			composerTextarea.value = msg.text || '';
			autoGrowComposer();
			updateSendReady();
			composerTextarea.focus();
		}
		renderComposerBanner();
	}

	function cancelReplyOrEdit() {
		var wasEdit = !!state.editingMsg;
		state.replyTo = null;
		state.editingMsg = null;
		if (wasEdit && composerTextarea && state.activeChat) {
			composerTextarea.value = drafts[draftKey(state.activeChat)] || '';
			autoGrowComposer();
			updateSendReady();
		}
		renderComposerBanner();
	}

	/* ---------------------------------------------------------------------
	 * Right Drawer: Profile & WooCommerce Orders / Settings
	 * ------------------------------------------------------------------- */
	function toggleDrawer(which) {
		if (state.drawer === which) {
			closeDrawer();
			return;
		}
		state.drawer = which;
		drawerEl.hidden = false;
		drawerScrimEl.hidden = false;
		renderSidebarHeader();
		renderThreadHeader();
		if (which === 'profile') {
			loadProfile(state.profileTab || 'media');
		} else {
			renderSettingsDrawer();
		}
	}

	function closeDrawer() {
		state.drawer = null;
		state.profileWooKey = '';
		drawerEl.hidden = true;
		drawerScrimEl.hidden = true;
		renderSidebarHeader();
		renderThreadHeader();
	}

	function loadProfile(tab) {
		if (!state.activeChat) { return; }
		var chatKey = String(state.activeChat.credential_id) + ':' + String(state.activeChat.chat_id);
		var includeWoo = state.profileWooKey !== chatKey;
		state.profileTab = tab;
		state.profileLoading = true;
		renderProfileDrawer();
		ajaxPost('uniom_chat_profile', {
			chat_id: state.activeChat.chat_id,
			credential_id: state.activeChat.credential_id,
			tab: tab,
			include_woo: includeWoo ? 1 : 0
		}).then(function (data) {
			if (!state.activeChat || (String(state.activeChat.credential_id) + ':' + String(state.activeChat.chat_id)) !== chatKey) {
				return;
			}
			state.profileLoading = false;
			state.profileData = data;
			if (includeWoo) {
				state.wooCustomer = data.woo_customer || null;
				state.profileWooKey = chatKey;
			}
			if (state.drawer === 'profile') { renderProfileDrawer(); }
			if (state.popover === 'quick') { renderComposerPopover(); }
		}).catch(function () {
			state.profileLoading = false;
			if (state.drawer === 'profile') { renderProfileDrawer(); }
		});
	}

	function renderProfileDrawer() {
		drawerEl.textContent = '';
		var chat = state.activeChat;
		if (!chat) { closeDrawer(); return; }
		var info = (state.profileData && state.profileData.chat) ? state.profileData.chat : chat;
		var isGroupLike = ['group', 'supergroup', 'channel'].indexOf(info.chat_type || chat.chat_type) !== -1;

		drawerEl.appendChild(el('div', { className: 'uc-drawer-head' }, [
			el('span', { className: 'uc-drawer-title', text: t('chat_info', 'Chat info & orders') }),
			el('button', {
				type: 'button',
				className: 'uc-icon-btn',
				'aria-label': t('close', 'Close'),
				onClick: closeDrawer
			}, [svgIcon('x', 18)])
		]));

		var body = el('div', { className: 'uc-drawer-body uc-scroll' });
		var pIcon = sanitizeUrl(chat.platform_icon || ICONS[chat.platform] || '');
		body.appendChild(el('div', { className: 'uc-profile-hero' }, [
			renderAvatar(chat, 'uc-avatar-lg'),
			el('div', { className: 'uc-profile-name', dir: 'auto', text: info.title || chat.title || chat.chat_id }),
			el('span', { className: 'uc-platform-chip' }, [
				pIcon ? el('img', { src: pIcon, alt: '' }) : null,
				el('span', { text: chat.platform_name || chat.platform || '' })
			])
		]));

		var metaRows = [];
		if (info.username) { metaRows.push([t('username', 'Username'), '@' + info.username]); }
		if (info.phone) { metaRows.push([t('phone', 'Phone'), info.phone]); }
		metaRows.push([t('chat_id_label', 'Chat ID'), info.chat_id || chat.chat_id]);
		if (info.bio) { metaRows.push([t('bio', 'Bio'), info.bio]); }
		var metaBox = el('div', { className: 'uc-profile-meta' });
		metaRows.forEach(function (kv) {
			metaBox.appendChild(el('div', { className: 'uc-profile-kv' }, [
				el('span', { className: 'uc-profile-k', text: kv[0] }),
				el('span', { className: 'uc-profile-v', dir: 'auto', text: kv[1] })
			]));
		});
		body.appendChild(metaBox);

		// WooCommerce Customer Card
		if (state.wooCustomer) {
			var wc = state.wooCustomer;
			var wooBox = el('div', { className: 'uc-woo-card' }, [
				el('div', { style: { display: 'flex', alignItems: 'center', gap: '6px', fontWeight: '700', fontSize: '13px' } }, [
					svgIcon('shoppingBag', 16),
					el('span', { text: t('woo_customer', 'WooCommerce Customer') })
				]),
				el('div', { className: 'uc-woo-stats' }, [
					el('div', { className: 'uc-woo-stat' }, [
						el('div', { className: 'uc-woo-stat-val', text: fmtNum(wc.order_count || 0) }),
						el('div', { className: 'uc-woo-stat-lbl', text: t('orders_count', 'Orders') })
					]),
					el('div', { className: 'uc-woo-stat' }, [
						el('div', { className: 'uc-woo-stat-val', text: wc.total_spent || '—' }),
						el('div', { className: 'uc-woo-stat-lbl', text: t('total_spent', 'Total spent') })
					])
				])
			]);
			(wc.orders || []).forEach(function (o) {
				var editHref = sanitizeUrl(o.edit_url || '');
				wooBox.appendChild(el('div', { className: 'uc-order-row' }, [
					el('div', { className: 'uc-order-top' }, [
						el('span', { text: '#' + fmtNum(o.number) }),
						el('span', { className: 'uc-order-status', text: o.status })
					]),
					el('div', { style: { display: 'flex', justifyContent: 'space-between', color: 'var(--uc-text-muted)', fontSize: '11.5px' } }, [
						el('span', { text: o.date || '' }),
						el('strong', { style: { color: 'var(--uc-text)' }, text: o.total || '' })
					]),
					o.tracking_code ? el('div', { style: { fontSize: '11.5px' }, text: t('tracking_code', 'Tracking code') + ': ' + o.tracking_code }) : null,
					el('div', { className: 'uc-order-actions' }, [
						el('button', {
							type: 'button',
							className: 'uc-btn uc-btn-primary uc-btn-sm',
							text: t('insert_order', 'Insert Order / Tracking'),
							onClick: function () { insertIntoComposer(formatOrderSnippet(o)); }
						}),
						editHref ? el('a', {
							className: 'uc-btn uc-btn-sm',
							href: editHref,
							target: '_blank',
							rel: 'noopener noreferrer',
							style: { textDecoration: 'none' },
							text: t('edit_order', 'View order')
						}) : null
					])
				]));
			});
			body.appendChild(wooBox);
		}

		// Shared media tabs
		var tabs = [
			['media', t('tab_media', 'Media')],
			['files', t('tab_files', 'Files')],
			['links', t('tab_links', 'Links')],
			['voice', t('tab_voice', 'Voice')]
		];
		if (isGroupLike) { tabs.push(['members', t('tab_members', 'Members')]); }
		var tabBar = el('div', { className: 'uc-tabs-strip', role: 'tablist' });
		tabs.forEach(function (pair) {
			tabBar.appendChild(el('button', {
				type: 'button',
				role: 'tab',
				className: 'uc-tab-btn' + (state.profileTab === pair[0] ? ' is-active' : ''),
				'aria-selected': state.profileTab === pair[0] ? 'true' : 'false',
				text: pair[1],
				onClick: function () { loadProfile(pair[0]); }
			}));
		});
		body.appendChild(tabBar);

		var items = (state.profileData && Array.isArray(state.profileData.items)) ? state.profileData.items : [];
		if (state.profileLoading) {
			body.appendChild(el('div', { className: 'uc-empty-state', text: t('loading', 'Loading...') }));
		} else if (!items.length) {
			body.appendChild(el('div', { className: 'uc-empty-state', text: t('no_items', 'Nothing here yet.') }));
		} else if (state.profileTab === 'media') {
			var grid = el('div', { className: 'uc-media-grid' });
			var lbItems = items.filter(function (it) { return it.media_type === 'photo' && it.media_url; }).map(function (it) {
				return { id: it.id, url: restUrl(it.media_url), name: it.media_name || 'photo.jpg', caption: stripTagsForPreview(it.text) };
			});
			items.forEach(function (it) {
				var u = restUrl(it.media_url);
				if (!u) { return; }
				var tile = el('button', {
					type: 'button',
					className: 'uc-media-tile',
					onClick: function () {
						if (it.media_type === 'photo') {
							var idx = lbItems.findIndex(function (x) { return x.id === it.id; });
							openLightbox(lbItems, Math.max(0, idx));
						} else {
							jumpToMessage(it.message_id || ('r' + it.id));
						}
					}
				}, [
					it.media_type === 'photo'
						? el('img', { src: u, alt: '', loading: 'lazy' })
						: el('video', { src: u, preload: 'metadata' })
				]);
				grid.appendChild(tile);
			});
			body.appendChild(grid);
		} else if (state.profileTab === 'members') {
			items.forEach(function (m) {
				var mName = m.name || [m.first_name, m.last_name].filter(Boolean).join(' ') || (m.username ? '@' + m.username : String(m.id || m.user_id || 'Member'));
				body.appendChild(el('div', { className: 'uc-shared-row' }, [
					svgIcon('user', 16),
					el('div', { style: { flex: '1', minInlineSize: '0' } }, [
						el('div', { dir: 'auto', style: { fontWeight: '600' }, text: mName }),
						m.role || m.status ? el('div', { style: { fontSize: '11px', color: 'var(--uc-text-muted)' }, text: m.role || m.status }) : null
					])
				]));
			});
		} else {
			items.forEach(function (it) {
				var u = restUrl(it.media_url);
				body.appendChild(el('button', {
					type: 'button',
					className: 'uc-shared-row',
					style: { inlineSize: '100%', textAlign: 'start' },
					onClick: function () {
						if (state.profileTab === 'files' && u) {
							openFilePreviewModal(it.media_name || 'file', fileExtOf(it.media_name), u, u + (u.indexOf('?') === -1 ? '?' : '&') + 'download=1');
						} else {
							jumpToMessage(it.message_id || ('r' + it.id));
						}
					}
				}, [
					svgIcon(state.profileTab === 'links' ? 'link' : state.profileTab === 'voice' ? 'play' : 'file', 16),
					el('div', { style: { flex: '1', minInlineSize: '0' } }, [
						el('div', { dir: 'auto', style: { whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis', fontWeight: '500' }, text: stripTagsForPreview(it.text) || it.media_name || '' }),
						el('div', { style: { fontSize: '11px', color: 'var(--uc-text-muted)' }, text: [it.created_fmt || fmtChatListTime(it.created), it.media_size ? fmtBytes(it.media_size) : ''].filter(Boolean).join(' · ') })
					])
				]));
			});
		}

		drawerEl.appendChild(body);
	}

	function renderSettingsDrawer() {
		drawerEl.textContent = '';
		drawerEl.appendChild(el('div', { className: 'uc-drawer-head' }, [
			el('span', { className: 'uc-drawer-title', text: t('settings', 'Settings') }),
			el('button', { type: 'button', className: 'uc-icon-btn', 'aria-label': t('close', 'Close'), onClick: closeDrawer }, [svgIcon('x', 18)])
		]));

		var body = el('div', { className: 'uc-drawer-body uc-scroll' });

		// Theme
		var themeSeg = el('div', { className: 'uc-seg-group' });
		[['light', t('theme_light', 'Light')], ['dark', t('theme_dark', 'Dark')], ['auto', t('theme_auto', 'Auto')]].forEach(function (p) {
			themeSeg.appendChild(el('button', {
				type: 'button',
				className: 'uc-seg-btn' + (prefs.theme === p[0] ? ' is-active' : ''),
				text: p[1],
				onClick: function () {
					prefs.theme = p[0];
					saveJson(PREFS_KEY, prefs);
					applyThemeAndPrefs();
					renderSettingsDrawer();
				}
			}));
		});
		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('span', { className: 'uc-setting-label', text: t('theme', 'Theme') }),
			themeSeg
		]));

		// 12 Wallpapers (6 light + 6 dark)
		var dark = isDarkActive();
		var makeSwatches = function (list, key) {
			var g = el('div', { className: 'uc-wp-grid' });
			list.forEach(function (wp) {
				var active = prefs[key] === wp.id;
				g.appendChild(el('button', {
					type: 'button',
					className: 'uc-wp-swatch' + (active ? ' is-active' : ''),
					style: { background: wp.bg },
					title: wp.label,
					'aria-label': wp.label,
					'aria-pressed': active ? 'true' : 'false',
					onClick: function () {
						prefs[key] = wp.id;
						if (key === 'wallpaperDark' && !dark) { prefs.theme = 'dark'; }
						if (key === 'wallpaperLight' && dark) { prefs.theme = 'light'; }
						saveJson(PREFS_KEY, prefs);
						applyThemeAndPrefs();
						renderSettingsDrawer();
					}
				}));
			});
			return g;
		};
		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('span', { className: 'uc-setting-label', text: t('wallpapers_light', 'Light wallpapers') }),
			makeSwatches(WALLPAPERS_LIGHT, 'wallpaperLight'),
			el('span', { className: 'uc-setting-label', style: { marginBlockStart: '4px' }, text: t('wallpapers_dark', 'Dark wallpapers') }),
			makeSwatches(WALLPAPERS_DARK, 'wallpaperDark')
		]));

		// Pattern overlay toggle
		var patChk = el('input', {
			type: 'checkbox',
			checked: !!prefs.pattern,
			onChange: function () {
				prefs.pattern = patChk.checked;
				saveJson(PREFS_KEY, prefs);
				applyThemeAndPrefs();
			}
		});
		body.appendChild(el('label', { className: 'uc-toggle-row' }, [
			el('span', { text: t('wallpaper_pattern', 'Pattern overlay') }),
			patChk
		]));

		// Font size slider (13-18px)
		var fsVal = el('span', { text: fmtNum(prefs.fontSize + 'px') });
		var fsRange = el('input', {
			type: 'range',
			className: 'uc-range',
			min: '13',
			max: '18',
			step: '0.5',
			value: String(prefs.fontSize),
			'aria-label': t('font_size', 'Message font size'),
			onInput: function () {
				prefs.fontSize = Number(fsRange.value);
				fsVal.textContent = fmtNum(prefs.fontSize + 'px');
				saveJson(PREFS_KEY, prefs);
				applyThemeAndPrefs();
			}
		});
		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('div', { style: { display: 'flex', justifyContent: 'space-between' } }, [
				el('span', { className: 'uc-setting-label', text: t('font_size', 'Message font size') }),
				fsVal
			]),
			fsRange
		]));

		// Density toggle
		var denSeg = el('div', { className: 'uc-seg-group' });
		[['comfortable', t('density_comfortable', 'Comfortable')], ['compact', t('density_compact', 'Compact')]].forEach(function (p) {
			denSeg.appendChild(el('button', {
				type: 'button',
				className: 'uc-seg-btn' + (prefs.density === p[0] ? ' is-active' : ''),
				text: p[1],
				onClick: function () {
					prefs.density = p[0];
					saveJson(PREFS_KEY, prefs);
					applyThemeAndPrefs();
					renderSettingsDrawer();
				}
			}));
		});
		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('span', { className: 'uc-setting-label', text: t('density', 'Density') }),
			denSeg
		]));

		// Send hotkey toggle
		var keySeg = el('div', { className: 'uc-seg-group' });
		[['enter', 'Enter'], ['ctrl_enter', 'Ctrl/Cmd + Enter']].forEach(function (p) {
			keySeg.appendChild(el('button', {
				type: 'button',
				className: 'uc-seg-btn' + (prefs.sendKey === p[0] ? ' is-active' : ''),
				text: p[1],
				onClick: function () {
					prefs.sendKey = p[0];
					saveJson(PREFS_KEY, prefs);
					renderSettingsDrawer();
				}
			}));
		});
		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('span', { className: 'uc-setting-label', text: t('send_hotkey', 'Send hotkey') }),
			keySeg
		]));

		// Notification sound toggle
		var sndChk = el('input', {
			type: 'checkbox',
			checked: !!prefs.sound,
			onChange: function () {
				prefs.sound = sndChk.checked;
				saveJson(PREFS_KEY, prefs);
				if (prefs.sound) { unlockAudio(); playChime(); }
			}
		});
		body.appendChild(el('label', { className: 'uc-toggle-row' }, [
			el('span', { text: t('notification_sound', 'Notification sound') }),
			sndChk
		]));

		// Quick Replies Editor (calls uniom_chat_quick_replies op=save)
		var draftQr = state.quickReplies.map(function (q) { return { title: q.title || '', text: q.text || '' }; });
		var qrList = el('div', { className: 'uc-setting-group' });
		var drawQr = function () {
			qrList.textContent = '';
			draftQr.forEach(function (item, idx) {
				var tIn = el('input', {
					type: 'text',
					className: 'uc-input',
					dir: 'auto',
					value: item.title,
					placeholder: t('qr_title_ph', 'Shortcut title'),
					onInput: function () { item.title = tIn.value; }
				});
				var bIn = el('textarea', {
					className: 'uc-textarea',
					rows: 2,
					dir: 'auto',
					value: item.text,
					placeholder: t('qr_text_ph', 'Reply message text...'),
					onInput: function () { item.text = bIn.value; }
				});
				qrList.appendChild(el('div', { className: 'uc-qr-card' }, [
					el('div', { style: { display: 'flex', gap: '6px', alignItems: 'center' } }, [
						tIn,
						el('button', {
							type: 'button',
							className: 'uc-icon-btn',
							'aria-label': t('delete', 'Delete'),
							onClick: function () { draftQr.splice(idx, 1); drawQr(); }
						}, [svgIcon('trash', 15)])
					]),
					bIn
				]));
			});
		};
		drawQr();

		body.appendChild(el('div', { className: 'uc-setting-group' }, [
			el('div', { style: { display: 'flex', justifyContent: 'space-between', alignItems: 'center' } }, [
				el('span', { className: 'uc-setting-label', text: t('quick_replies_editor', 'Quick replies') }),
				el('button', {
					type: 'button',
					className: 'uc-btn uc-btn-sm',
					text: '+ ' + t('add', 'Add'),
					onClick: function () { draftQr.push({ title: '', text: '' }); drawQr(); }
				})
			]),
			qrList,
			el('button', {
				type: 'button',
				className: 'uc-btn uc-btn-primary uc-btn-sm',
				text: t('save_quick_replies', 'Save quick replies'),
				onClick: function () {
					var clean = draftQr.filter(function (x) { return x.title.trim() && x.text.trim(); });
					ajaxPost('uniom_chat_quick_replies', {
						op: 'save',
						items: JSON.stringify(clean)
					}).then(function (data) {
						state.quickReplies = data.items || clean;
						toast(t('saved', 'Saved.'), 'success');
						if (state.popover === 'quick') { renderComposerPopover(); }
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			})
		]));

		drawerEl.appendChild(body);
	}

	/* ---------------------------------------------------------------------
	 * Floating Overlays: Context Menus, Reaction Bar, Modals, Lightbox
	 * ------------------------------------------------------------------- */
	function renderLayers() {
		layerRootEl.textContent = '';

		if (state.ctxMenu) {
			var m = state.ctxMenu;
			var menu = el('div', {
				className: 'uc-ctx-menu',
				role: 'menu',
				style: {
					left: Math.min(window.innerWidth - 200, Math.max(8, m.x)) + 'px',
					top: Math.min(window.innerHeight - 210, Math.max(8, m.y)) + 'px'
				}
			});
			m.items.forEach(function (it) {
				menu.appendChild(el('button', {
					type: 'button',
					role: 'menuitem',
					className: 'uc-ctx-item' + (it.danger ? ' is-danger' : ''),
					onClick: function () {
						state.ctxMenu = null;
						renderLayers();
						it.action();
					}
				}, [
					svgIcon(it.icon, 15),
					el('span', { text: it.label })
				]));
			});
			layerRootEl.appendChild(menu);
		}

		if (state.reactBar) {
			var rb = state.reactBar;
			var bar = el('div', {
				className: 'uc-react-bar',
				style: {
					left: Math.min(window.innerWidth - 290, Math.max(8, rb.x)) + 'px',
					top: Math.min(window.innerHeight - 54, Math.max(8, rb.y)) + 'px'
				}
			});
			QUICK_REACTIONS.forEach(function (emoji) {
				bar.appendChild(el('button', {
					type: 'button',
					className: 'uc-react-opt',
					text: emoji,
					onClick: function () {
						var targetMsg = rb.msg;
						state.reactBar = null;
						renderLayers();
						sendReaction(targetMsg, emoji);
					}
				}));
			});
			layerRootEl.appendChild(bar);
		}

		if (state.modal) {
			layerRootEl.appendChild(buildModal(state.modal));
		}

		if (state.lightbox) {
			layerRootEl.appendChild(buildLightbox(state.lightbox));
		}
	}

	function openChatContextMenu(chat, x, y) {
		state.reactBar = null;
		state.ctxMenu = {
			x: x, y: y,
			items: [
				{
					icon: 'pin',
					label: chat.is_pinned ? t('unpin', 'Unpin') : t('pin', 'Pin'),
					action: function () { chatMetaAction(chat, chat.is_pinned ? 'unpin' : 'pin'); }
				},
				{
					icon: chat.is_muted ? 'bell' : 'bellOff',
					label: chat.is_muted ? t('unmute', 'Unmute') : t('mute', 'Mute'),
					action: function () { chatMetaAction(chat, chat.is_muted ? 'unmute' : 'mute'); }
				},
				{
					icon: 'archive',
					label: chat.is_archived ? t('unarchive', 'Unarchive') : t('archive', 'Archive'),
					action: function () { chatMetaAction(chat, chat.is_archived ? 'unarchive' : 'archive'); }
				},
				{
					icon: chat.unread_count > 0 ? 'checks' : 'msg',
					label: chat.unread_count > 0 ? t('mark_read', 'Mark as read') : t('mark_unread', 'Mark as unread'),
					action: function () { chatMetaAction(chat, chat.unread_count > 0 ? 'read' : 'unread'); }
				}
			]
		};
		renderLayers();
	}

	function openReactionBar(msg, x, y) {
		state.ctxMenu = null;
		state.reactBar = { msg: msg, x: x, y: y };
		renderLayers();
	}

	function closeModal() {
		state.modal = null;
		renderLayers();
	}

	function buildModal(modal) {
		var backdrop = el('div', {
			className: 'uc-modal-backdrop',
			role: 'dialog',
			'aria-modal': 'true',
			onClick: function (e) { if (e.target === backdrop) { closeModal(); } }
		});
		var dialog = el('div', { className: 'uc-modal' + (modal.wide ? ' uc-modal-wide' : '') });
		var head = el('div', { className: 'uc-modal-head' }, [
			el('span', { className: 'uc-modal-title', text: modal.title }),
			el('button', { type: 'button', className: 'uc-icon-btn', 'aria-label': t('close', 'Close'), onClick: closeModal }, [svgIcon('x', 18)])
		]);
		var body = el('div', { className: 'uc-modal-body' });
		var foot = el('div', { className: 'uc-modal-foot' });

		if (modal.type === 'delete') {
			var isOut = modal.msg.direction === 'out';
			body.appendChild(el('p', {
				style: { margin: '0' },
				text: isOut
					? t('delete_confirm_out', 'Delete this outgoing message for everyone (where supported by the messenger) and remove it from WordPress?')
					: t('delete_confirm_in', 'Remove this incoming message from your local inbox?')
			}));
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('cancel', 'Cancel'), onClick: closeModal }));
			foot.appendChild(el('button', {
				type: 'button',
				className: 'uc-btn uc-btn-danger',
				text: t('delete', 'Delete'),
				onClick: function () {
					var msgId = modal.msg.id;
					closeModal();
					ajaxPost('uniom_chat_delete', { row_id: msgId }).then(function () {
						state.messages = state.messages.filter(function (m) { return m.id !== msgId; });
						state.pinnedMessages = state.pinnedMessages.filter(function (p) { return Number(p.id) !== Number(msgId); });
						renderPinnedBar();
						renderMessages(true);
						toast(t('deleted', 'Message deleted.'), 'success');
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			}));
		} else if (modal.type === 'forward') {
			var selectedChatId = '';
			var hideChk = el('input', { type: 'checkbox' });
			var filterIn = el('input', { type: 'search', className: 'uc-input', dir: 'auto', placeholder: t('search_chats', 'Filter chats or enter ID / @username...') });
			var list = el('div', { className: 'uc-pick-list uc-scroll' });
			var drawList = function () {
				list.textContent = '';
				var q = filterIn.value.trim().toLowerCase();
				var sameCred = Number(modal.msg.credential_id || 0);
				allChats().filter(function (c) {
					if (sameCred && Number(c.credential_id) !== sameCred) { return false; }
					return !q || (c.title + ' ' + c.username + ' ' + c.chat_id).toLowerCase().indexOf(q) !== -1;
				}).forEach(function (c) {
					list.appendChild(el('button', {
						type: 'button',
						className: 'uc-pick-row' + (selectedChatId === String(c.chat_id) ? ' is-selected' : ''),
						onClick: function () { selectedChatId = String(c.chat_id); drawList(); }
					}, [
						renderAvatar(c, 'uc-avatar-sm'),
						el('div', { style: { minInlineSize: '0' } }, [
							el('div', { dir: 'auto', style: { fontWeight: '600', fontSize: '13px' }, text: c.title || c.chat_id }),
							el('div', { style: { fontSize: '11.5px', color: 'var(--uc-text-muted)' }, text: c.username ? '@' + c.username : c.chat_id })
						])
					]));
				});
			};
			filterIn.addEventListener('input', drawList);
			drawList();
			body.appendChild(filterIn);
			body.appendChild(list);
			body.appendChild(el('label', { className: 'uc-toggle-row' }, [
				el('span', { text: t('hide_sender_copy', 'Hide sender name (copy message)') }),
				hideChk
			]));
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('cancel', 'Cancel'), onClick: closeModal }));
			foot.appendChild(el('button', {
				type: 'button',
				className: 'uc-btn uc-btn-primary',
				text: t('forward', 'Forward'),
				onClick: function () {
					var target = selectedChatId || filterIn.value.trim();
					if (!target) { toast(t('select_target_chat', 'Choose a destination chat.'), 'error'); return; }
					ajaxPost('uniom_chat_forward', {
						row_id: modal.msg.id,
						target_chat_id: target,
						hide_sender: hideChk.checked ? 1 : 0
					}).then(function () {
						closeModal();
						toast(t('forwarded', 'Message forwarded.'), 'success');
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			}));
		} else if (modal.type === 'new_chat') {
			var credId = state.accountFilter || (state.accounts[0] ? state.accounts[0].credential_id : 0);
			var acctSel = null;
			if (state.accounts.length > 1) {
				acctSel = el('select', {
					className: 'uc-select',
					onChange: function () {
						credId = Number(acctSel.value);
						loadContactsInto(credId, contactsBox);
					}
				});
				state.accounts.forEach(function (a) {
					var opt = el('option', { value: String(a.credential_id), text: (a.display_name || a.platform_name || a.platform) });
					if (Number(a.credential_id) === Number(credId)) { opt.selected = true; }
					acctSel.appendChild(opt);
				});
				body.appendChild(el('div', { className: 'uc-field' }, [
					el('label', { className: 'uc-setting-label', text: t('account', 'Account') }),
					acctSel
				]));
			}
			var targetIn = el('input', {
				type: 'text',
				className: 'uc-input',
				dir: 'ltr',
				placeholder: t('resolve_placeholder', '@username or +98912...'),
				'aria-label': t('resolve_placeholder', '@username or +98912...')
			});
			body.appendChild(el('div', { className: 'uc-field' }, [
				el('label', { className: 'uc-setting-label', text: t('new_chat_target', 'Start chat with @username, +phone, or ID') }),
				el('div', { style: { display: 'flex', gap: '8px' } }, [
					targetIn,
					el('button', {
						type: 'button',
						className: 'uc-btn uc-btn-primary',
						text: t('start', 'Start'),
						onClick: function () {
							var val = targetIn.value.trim();
							if (!val) { return; }
							resolveAndOpen(credId, val);
						}
					})
				])
			]));
			var contactsBox = el('div', { className: 'uc-pick-list uc-scroll' });
			body.appendChild(el('span', { className: 'uc-setting-label', text: t('contacts', 'Contacts') }));
			body.appendChild(contactsBox);
			loadContactsInto(credId, contactsBox);
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('close', 'Close'), onClick: closeModal }));
		} else if (modal.type === 'webhook') {
			var isWh = state.inboxMode === 'webhook';
			body.appendChild(el('div', { className: 'uc-profile-kv' }, [
				el('span', { className: 'uc-profile-k', text: t('current_mode', 'Current mode') }),
				el('span', { className: 'uc-mode-pill' + (isWh ? ' is-webhook' : ''), text: isWh ? t('mode_webhook', 'Webhook') : t('mode_polling', 'Polling') })
			]));
			if (state.webhookUrl) {
				body.appendChild(el('div', { className: 'uc-field' }, [
					el('span', { className: 'uc-setting-label', text: t('webhook_url', 'Webhook URL') }),
					el('div', { className: 'uc-code-box', dir: 'ltr', text: state.webhookUrl }),
					el('button', {
						type: 'button',
						className: 'uc-btn uc-btn-sm',
						style: { alignSelf: 'flex-start' },
						text: t('copy_url', 'Copy URL'),
						onClick: function () { copyText(state.webhookUrl); }
					})
				]));
			}
			body.appendChild(el('p', {
				style: { margin: '0', fontSize: '12.5px', color: 'var(--uc-text-muted)' },
				text: t('webhook_hint', 'Webhook delivers replies instantaneously over HTTPS. If your site is local or behind a firewall, keep Polling mode active.')
			}));
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('close', 'Close'), onClick: closeModal }));
			foot.appendChild(el('button', {
				type: 'button',
				className: 'uc-btn ' + (isWh ? 'uc-btn-danger' : 'uc-btn-primary'),
				text: isWh ? t('disable_webhook', 'Switch to Polling') : t('enable_webhook', 'Enable Webhook'),
				onClick: function () {
					ajaxPost('uniom_webhook_set', { enable: isWh ? 0 : 1 }).then(function (data) {
						state.inboxMode = normalizeMode(data.mode);
						if (data.url) { state.webhookUrl = data.url; }
						renderSidebarHeader();
						toast(data.message || t('saved', 'Saved.'), 'success');
						closeModal();
					}).catch(function (err) { toast(err.message, 'error'); });
				}
			}));
		} else if (modal.type === 'link_insert') {
			var urlIn = el('input', { type: 'url', className: 'uc-input', dir: 'ltr', placeholder: 'https://example.com' });
			var lblIn = el('input', { type: 'text', className: 'uc-input', dir: 'auto', placeholder: t('link_text_ph', 'Link label (optional)') });
			body.appendChild(el('div', { className: 'uc-field' }, [el('label', { className: 'uc-setting-label', text: t('url', 'URL') }), urlIn]));
			body.appendChild(el('div', { className: 'uc-field' }, [el('label', { className: 'uc-setting-label', text: t('link_text', 'Label') }), lblIn]));
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('cancel', 'Cancel'), onClick: closeModal }));
			foot.appendChild(el('button', {
				type: 'button',
				className: 'uc-btn uc-btn-primary',
				text: t('insert', 'Insert'),
				onClick: function () {
					var safe = sanitizeUrl(urlIn.value);
					if (!safe) { toast(t('invalid_url', 'Enter a valid http(s) URL.'), 'error'); return; }
					var lbl = lblIn.value.trim() || safe;
					if (composerTextarea) {
						var s = composerTextarea.selectionStart;
						var e = composerTextarea.selectionEnd;
						var snippet = '<a href="' + safe.replace(/"/g, '&quot;') + '">' + lbl + '</a>';
						var v = composerTextarea.value;
						composerTextarea.value = v.slice(0, s) + snippet + v.slice(e);
						composerTextarea.focus();
						composerTextarea.dispatchEvent(new Event('input'));
					}
					closeModal();
				}
			}));
		} else if (modal.type === 'preview') {
			if (['png', 'jpg', 'jpeg', 'webp', 'gif'].indexOf(modal.ext) !== -1) {
				body.appendChild(el('img', { src: modal.url, alt: modal.name, style: { maxInlineSize: '100%', maxBlockSize: '62vh', objectFit: 'contain', margin: '0 auto', borderRadius: '8px' } }));
			} else if (modal.ext === 'pdf') {
				body.appendChild(el('iframe', { className: 'uc-preview-frame', src: modal.url, title: modal.name, sandbox: 'allow-same-origin' }));
			} else {
				var pre = el('pre', { className: 'uc-preview-text', text: t('loading', 'Loading...') });
				body.appendChild(pre);
				window.fetch(modal.url, { credentials: 'same-origin' }).then(function (r) { return r.text(); }).then(function (txt) {
					pre.textContent = txt.slice(0, 60000);
				}).catch(function () {
					pre.textContent = t('preview_error', 'Could not preview file.');
				});
			}
			foot.appendChild(el('a', { className: 'uc-btn uc-btn-primary', href: modal.dlUrl, download: modal.name, style: { textDecoration: 'none' }, text: t('download', 'Download') }));
			foot.appendChild(el('button', { type: 'button', className: 'uc-btn', text: t('close', 'Close'), onClick: closeModal }));
		}

		dialog.appendChild(head);
		dialog.appendChild(body);
		dialog.appendChild(foot);
		backdrop.appendChild(dialog);
		return backdrop;
	}

	function loadContactsInto(credId, box) {
		box.textContent = '';
		box.appendChild(el('div', { className: 'uc-empty-state', text: t('loading', 'Loading...') }));
		ajaxPost('uniom_chat_contacts', { credential_id: credId }).then(function (data) {
			box.textContent = '';
			var list = Array.isArray(data.contacts) ? data.contacts : [];
			if (!list.length) {
				box.appendChild(el('div', { className: 'uc-empty-state', text: t('no_contacts', 'No contacts returned by gateway.') }));
				return;
			}
			list.forEach(function (c) {
				var name = c.name || [c.first_name, c.last_name].filter(Boolean).join(' ') || c.username || c.phone || c.id;
				var phone = c.phone || c.phone_number || '';
				box.appendChild(el('button', {
					type: 'button',
					className: 'uc-pick-row',
					onClick: function () {
						var target = c.id || phone || (c.username ? '@' + c.username : '');
						if (target) { resolveAndOpen(credId, String(target)); }
					}
				}, [
					el('div', { className: 'uc-avatar uc-avatar-sm', style: { background: avatarColor(name) } }, [
						el('div', { className: 'uc-avatar-inner', text: initialsFor(name) })
					]),
					el('div', { style: { minInlineSize: '0' } }, [
						el('div', { dir: 'auto', style: { fontWeight: '600', fontSize: '13px' }, text: name }),
						el('div', { style: { fontSize: '11.5px', color: 'var(--uc-text-muted)' }, dir: 'ltr', text: phone || (c.username ? '@' + c.username : '') })
					])
				]));
			});
		}).catch(function () {
			box.textContent = '';
			box.appendChild(el('div', { className: 'uc-empty-state', text: t('no_contacts', 'No contacts returned by gateway.') }));
		});
	}

	function buildLightbox(lb) {
		var cur = lb.items[lb.index];
		var dlUrl = cur.url + (cur.url.indexOf('?') === -1 ? '?' : '&') + 'download=1';
		var stageImg = el('img', { src: cur.url, alt: cur.name || '', style: { transform: 'scale(' + lb.zoom + ')' } });

		var wrap = el('div', { className: 'uc-lightbox', role: 'dialog', 'aria-modal': 'true' }, [
			el('div', { className: 'uc-lightbox-top' }, [
				el('span', { dir: 'auto', style: { fontSize: '13px', fontWeight: '600' }, text: cur.caption || cur.name || fmtNum((lb.index + 1) + '/' + lb.items.length) }),
				el('div', { style: { display: 'flex', gap: '8px', alignItems: 'center' } }, [
					el('button', { type: 'button', className: 'uc-lightbox-btn', 'aria-label': t('zoom_out', 'Zoom out'), onClick: function () { lb.zoom = Math.max(0.6, lb.zoom - 0.25); stageImg.style.transform = 'scale(' + lb.zoom + ')'; } }, [svgIcon('zoomOut', 16)]),
					el('button', { type: 'button', className: 'uc-lightbox-btn', 'aria-label': t('zoom_in', 'Zoom in'), onClick: function () { lb.zoom = Math.min(3, lb.zoom + 0.25); stageImg.style.transform = 'scale(' + lb.zoom + ')'; } }, [svgIcon('zoomIn', 16)]),
					el('a', { className: 'uc-lightbox-btn', href: dlUrl, download: cur.name || 'image.jpg' }, [svgIcon('download', 16), el('span', { text: t('download', 'Download') })]),
					el('button', { type: 'button', className: 'uc-lightbox-btn', 'aria-label': t('close', 'Close'), onClick: function () { state.lightbox = null; renderLayers(); } }, [svgIcon('x', 18)])
				])
			]),
			el('div', {
				className: 'uc-lightbox-stage',
				onClick: function (e) { if (e.target.classList.contains('uc-lightbox-stage')) { state.lightbox = null; renderLayers(); } }
			}, [
				lb.items.length > 1 ? el('button', {
					type: 'button',
					className: 'uc-lightbox-nav uc-lightbox-prev',
					'aria-label': t('prev', 'Previous'),
					onClick: function () { lb.index = (lb.index - 1 + lb.items.length) % lb.items.length; lb.zoom = 1; renderLayers(); }
				}, [svgIcon(IS_RTL ? 'chevronRight' : 'chevronLeft', 22)]) : null,
				stageImg,
				lb.items.length > 1 ? el('button', {
					type: 'button',
					className: 'uc-lightbox-nav uc-lightbox-next',
					'aria-label': t('next', 'Next'),
					onClick: function () { lb.index = (lb.index + 1) % lb.items.length; lb.zoom = 1; renderLayers(); }
				}, [svgIcon(IS_RTL ? 'chevronLeft' : 'chevronRight', 22)]) : null
			])
		]);
		return wrap;
	}

	function openForwardModal(msg) { state.modal = { type: 'forward', title: t('forward_message', 'Forward message'), msg: msg }; renderLayers(); }
	function openDeleteModal(msg) { state.modal = { type: 'delete', title: t('delete_message', 'Delete message'), msg: msg }; renderLayers(); }
	function openNewChatModal() { state.modal = { type: 'new_chat', title: t('new_chat', 'New chat') }; renderLayers(); }
	function openWebhookModal() { state.modal = { type: 'webhook', title: t('webhook_status_title', 'Webhook / Polling status') }; renderLayers(); }
	function openLinkInsertModal() { state.modal = { type: 'link_insert', title: t('fmt_link', 'Insert link') }; renderLayers(); }
	function openFilePreviewModal(name, ext, url, dlUrl) {
		state.modal = { type: 'preview', title: name, name: name, ext: ext, url: url, dlUrl: dlUrl, wide: true };
		renderLayers();
	}
	function openLightbox(items, index) {
		if (!items || !items.length) { return; }
		state.lightbox = { items: items, index: index, zoom: 1 };
		renderLayers();
	}

	/* ---------------------------------------------------------------------
	 * Actions & API Flows
	 * ------------------------------------------------------------------- */
	function copyText(text) {
		if (!text) { return; }
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(function () {
				toast(t('copied', 'Copied to clipboard.'), 'success');
			}).catch(function () {});
		} else {
			var ta = el('textarea', { value: text, style: { position: 'fixed', opacity: '0' } });
			document.body.appendChild(ta);
			ta.select();
			try { document.execCommand('copy'); toast(t('copied', 'Copied to clipboard.'), 'success'); } catch (e) {}
			document.body.removeChild(ta);
		}
	}

	function loadSnapshot(silent) {
		var params = {};
		return ajaxPost('uniom_chat_snapshot', params).then(function (data) {
			var prevUnread = state.unreadTotal;
			state.chats = Array.isArray(data.chats) ? data.chats : [];
			state.archived = Array.isArray(data.archived) ? data.archived : [];
			state.counts = data.counts || state.counts;
			state.unreadTotal = typeof data.unread_total === 'number' ? data.unread_total : 0;
			state.accounts = Array.isArray(data.accounts) ? data.accounts : [];
			if (Array.isArray(data.quick_replies)) { state.quickReplies = data.quick_replies; }
			if (data.inbox_mode) { state.inboxMode = normalizeMode(data.inbox_mode); }
			if (data.webhook_url) { state.webhookUrl = data.webhook_url; }

			if (state.activeChat) {
				var refreshed = findChat(state.activeChat.credential_id, state.activeChat.chat_id);
				if (refreshed) { state.activeChat = refreshed; }
			}

			if (silent && prevUnread !== null && state.unreadTotal > prevUnread) {
				playChime();
			}

			renderSidebarHeader();
			renderSidebarAccounts();
			renderSidebarTabs();
			renderSidebarList();
			if (state.activeChat) { renderThreadHeader(); }
			pollBackoff = 8000;
		}).catch(function (err) {
			if (!silent) { toast(err.message, 'error'); }
			pollBackoff = Math.min(60000, pollBackoff * 2);
		});
	}

	function syncDialogs() {
		state.syncingDialogs = true;
		renderSidebarHeader();
		ajaxPost('uniom_chat_sync_dialogs', {}).then(function (data) {
			state.syncingDialogs = false;
			toast(t('synced_dialogs', 'Dialogs synced') + ': ' + fmtNum(data.synced || 0), 'success');
			return loadSnapshot(false);
		}).catch(function (err) {
			state.syncingDialogs = false;
			renderSidebarHeader();
			toast(err.message, 'error');
		});
	}

	function openChat(chat, jumpMsgId) {
		var switching = !state.activeChat ||
			Number(state.activeChat.credential_id) !== Number(chat.credential_id) ||
			String(state.activeChat.chat_id) !== String(chat.chat_id);

		if (switching) {
			stopActiveAudio();
			state.replyTo = null;
			state.editingMsg = null;
			clearPendingFile();
			state.silentSend = false;
			state.popover = null;
			state.inChatSearchOpen = false;
			state.inChatSearchQuery = '';
			state.wooCustomer = null;
			state.profileWooKey = '';
			state.profileData = null;
			state.messages = [];
			state.pinnedMessages = [];
			state.lastMessagesSig = '';
		}

		state.activeChat = chat;
		state.mobileView = 'thread';
		root.setAttribute('data-mobile-view', 'thread');
		if (chat.unread_count > 0) {
			chat.unread_count = 0;
			renderSidebarTabs();
		}
		renderSidebarList();
		renderThreadHeader();
		renderInChatSearch();
		renderPinnedBar();
		buildComposer();

		if (state.drawer === 'profile') {
			loadProfile(state.profileTab || 'media');
		}
		fetchMessages(0, false, jumpMsgId || 0);
	}

	function fetchMessages(beforeId, silent, jumpMsgId) {
		if (!state.activeChat) { return Promise.resolve(); }
		var credId = state.activeChat.credential_id;
		var chatId = state.activeChat.chat_id;
		if (!silent) {
			state.loadingMessages = true;
			renderMessages(true);
		}
		return ajaxPost('uniom_chat_messages', {
			credential_id: credId,
			chat_id: chatId,
			before_id: beforeId || 0,
			limit: 50
		}).then(function (data) {
			if (!state.activeChat || Number(state.activeChat.credential_id) !== Number(credId) || String(state.activeChat.chat_id) !== String(chatId)) {
				return;
			}
			state.loadingMessages = false;
			var incoming = Array.isArray(data.messages) ? data.messages : [];
			if (beforeId > 0) {
				var seen = {};
				state.messages.forEach(function (m) { seen[m.id] = true; });
				var older = incoming.filter(function (m) { return !seen[m.id]; });
				state.messages = older.concat(state.messages);
			} else if (silent && state.messages.length > incoming.length) {
				// Merge latest page into already-backfilled history
				var byId = {};
				state.messages.forEach(function (m) { byId[m.id] = m; });
				incoming.forEach(function (m) { byId[m.id] = m; });
				state.messages = Object.keys(byId).map(function (k) { return byId[k]; }).sort(function (a, b) {
					return (a.created || '').localeCompare(b.created || '') || (a.id - b.id);
				});
			} else {
				state.messages = incoming;
			}
			state.pinnedMessages = Array.isArray(data.pinned) ? data.pinned : [];
			state.hasMore = !!data.has_more;
			if (typeof data.unread_total === 'number') { state.unreadTotal = data.unread_total; }
			renderPinnedBar();
			renderMessages(false);
			if (!beforeId && !silent && !jumpMsgId) {
				scrollToBottom(false);
			}
			if (jumpMsgId) {
				window.setTimeout(function () { jumpToMessage(jumpMsgId); }, 100);
			}
		}).catch(function (err) {
			state.loadingMessages = false;
			if (!silent) { toast(err.message, 'error'); }
		});
	}

	function loadOlderMessages() {
		if (!state.activeChat || state.loadingHistory || !state.messages.length) { return; }
		state.loadingHistory = true;
		var first = state.messages[0];
		var prevScrollH = messagesScrollEl.scrollHeight;
		renderMessages(true);
		fetchMessages(first.id, true, 0).then(function () {
			if (!state.hasMore && first.message_id > 0) {
				return ajaxPost('uniom_chat_load_history', {
					credential_id: state.activeChat.credential_id,
					chat_id: state.activeChat.chat_id,
					offset_id: first.message_id
				}).then(function (data) {
					if (data.added > 0) {
						// Backfilled rows have higher DB auto-increment IDs; fetch latest page (limit 100) and merge by id/created.
						return ajaxPost('uniom_chat_messages', {
							credential_id: state.activeChat.credential_id,
							chat_id: state.activeChat.chat_id,
							before_id: 0,
							limit: 100
						}).then(function (res) {
							var byId = {};
							state.messages.forEach(function (m) { byId[m.id] = m; });
							(res.messages || []).forEach(function (m) { byId[m.id] = m; });
							state.messages = Object.keys(byId).map(function (k) { return byId[k]; }).sort(function (a, b) {
								return (a.created || '').localeCompare(b.created || '') || (a.id - b.id);
							});
						});
					}
				}).catch(function () {});
			}
		}).finally(function () {
			state.loadingHistory = false;
			renderMessages(true);
			messagesScrollEl.scrollTop = Math.max(0, messagesScrollEl.scrollHeight - prevScrollH);
		});
	}

	function handleSend() {
		if (!state.activeChat || state.sending || !composerTextarea) { return; }
		var text = composerTextarea.value;

		if (state.editingMsg) {
			if (!text.trim()) { return; }
			state.sending = true;
			updateSendReady();
			var target = state.editingMsg;
			ajaxPost('uniom_chat_edit', { row_id: target.id, text: text.trim() }).then(function (data) {
				state.sending = false;
				target.text = data.text || text.trim();
				target.is_edited = true;
				cancelReplyOrEdit();
				renderMessages(true);
				toast(t('message_edited', 'Message updated.'), 'success');
			}).catch(function (err) {
				state.sending = false;
				updateSendReady();
				toast(err.message, 'error');
			});
			return;
		}

		if (!text.trim() && !state.pendingFile) { return; }
		state.sending = true;
		updateSendReady();

		var fd = new FormData();
		fd.append('credential_id', String(state.activeChat.credential_id));
		fd.append('chat_id', String(state.activeChat.chat_id));
		fd.append('text', text);
		if (state.replyTo && state.replyTo.message_id) {
			fd.append('reply_to_message_id', String(state.replyTo.message_id));
		}
		if (state.silentSend) { fd.append('silent', '1'); }
		if (state.pendingFile) {
			fd.append('file', state.pendingFile, state.pendingFile.name);
			if (state.sendAsDocument) { fd.append('as_document', '1'); }
		}

		var sentChatKey = draftKey(state.activeChat);
		ajaxPost('uniom_chat_send', fd).then(function (data) {
			state.sending = false;
			composerTextarea.value = '';
			delete drafts[sentChatKey];
			saveJson(DRAFTS_KEY, drafts);
			state.replyTo = null;
			clearPendingFile();
			autoGrowComposer();
			renderComposerBanner();
			renderAttachPreview();
			updateSendReady();
			if (data.message) {
				state.messages.push(data.message);
				renderMessages(true);
				scrollToBottom(true);
				if (state.activeChat) {
					state.activeChat.last_message_text = text || ('[' + (data.message.media_type || 'file') + ']');
					state.activeChat.last_message_dir = 'out';
					state.activeChat.last_message_state = 'sent';
					state.activeChat.last_message_at = data.message.created_iso || data.message.created;
					renderSidebarList();
				}
			}
		}).catch(function (err) {
			state.sending = false;
			updateSendReady();
			toast(err.message, 'error');
		});
	}

	function sendReaction(msg, emoji) {
		ajaxPost('uniom_chat_react', { row_id: msg.id, emoji: emoji }).then(function (data) {
			msg.reactions = data.reactions || {};
			renderMessages(true);
		}).catch(function (err) { toast(err.message, 'error'); });
	}

	function togglePinMessage(msg) {
		var pin = !msg.is_pinned;
		ajaxPost('uniom_chat_pin', { row_id: msg.id, pin: pin ? 1 : 0 }).then(function () {
			msg.is_pinned = pin;
			state.messages.forEach(function (m) {
				if (m.id === msg.id) { m.is_pinned = pin; }
			});
			if (pin) {
				state.pinnedMessages.unshift({ id: msg.id, message_id: msg.message_id, text: msg.text, media_type: msg.media_type });
			} else {
				state.pinnedMessages = state.pinnedMessages.filter(function (p) { return Number(p.id) !== Number(msg.id); });
			}
			renderPinnedBar();
			renderMessages(true);
		}).catch(function (err) { toast(err.message, 'error'); });
	}

	function chatMetaAction(chat, op) {
		ajaxPost('uniom_chat_meta_action', {
			credential_id: chat.credential_id,
			chat_id: chat.chat_id,
			op: op
		}).then(function () {
			return loadSnapshot(false);
		}).catch(function (err) { toast(err.message, 'error'); });
	}

	function resolveAndOpen(credId, target) {
		ajaxPost('uniom_chat_resolve', { credential_id: credId, target: target }).then(function (data) {
			closeModal();
			loadSnapshot(false).then(function () {
				var chat = findChat(credId, data.chat_id) || {
					credential_id: credId,
					chat_id: data.chat_id,
					title: data.title || data.chat_id,
					chat_type: 'private'
				};
				openChat(chat);
			});
		}).catch(function (err) { toast(err.message, 'error'); });
	}

	function syncStates() {
		if (!state.activeChat) { return; }
		state.syncingStates = true;
		renderThreadHeader();
		ajaxPost('uniom_chat_sync_states', {
			credential_id: state.activeChat.credential_id,
			chat_id: state.activeChat.chat_id
		}).then(function (data) {
			state.syncingStates = false;
			var states = data.states || {};
			state.messages.forEach(function (m) {
				if (states[m.id]) { m.delivery_state = states[m.id]; }
			});
			renderThreadHeader();
			renderMessages(true);
			toast(t('states_updated', 'Delivery states updated.'), 'success');
		}).catch(function (err) {
			state.syncingStates = false;
			renderThreadHeader();
			toast(err.message, 'error');
		});
	}

	/* ---------------------------------------------------------------------
	 * Smart 8s Visibility-Aware Polling
	 * ------------------------------------------------------------------- */
	function schedulePoll() {
		if (destroyed) { return; }
		window.clearTimeout(pollTimer);
		pollTimer = window.setTimeout(function () {
			if (destroyed) { return; }
			if (document.hidden) {
				schedulePoll();
				return;
			}
			var tasks = [loadSnapshot(true)];
			if (state.activeChat) {
				tasks.push(fetchMessages(0, true, 0));
			}
			Promise.all(tasks).finally(schedulePoll);
		}, pollBackoff);
	}

	document.addEventListener('visibilitychange', function () {
		if (!document.hidden && !destroyed) {
			pollBackoff = 8000;
			loadSnapshot(true);
			if (state.activeChat) { fetchMessages(0, true, 0); }
		}
	});

	window.addEventListener('pagehide', function () {
		destroyed = true;
		window.clearTimeout(pollTimer);
		stopActiveAudio();
	});

	/* ---------------------------------------------------------------------
	 * Global Click-Outside & Keyboard Handling
	 * ------------------------------------------------------------------- */
	document.addEventListener('click', function (e) {
		if (state.ctxMenu && !e.target.closest('.uc-ctx-menu')) {
			state.ctxMenu = null;
			renderLayers();
		}
		if (state.reactBar && !e.target.closest('.uc-react-bar')) {
			state.reactBar = null;
			renderLayers();
		}
		if (state.popover && !e.target.closest('.uc-popover') && !e.target.closest('.uc-composer')) {
			state.popover = null;
			renderComposerPopover();
		}
	});

	document.addEventListener('keydown', function (e) {
		if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'f' && state.activeChat && root.contains(document.activeElement)) {
			e.preventDefault();
			state.inChatSearchOpen = true;
			renderInChatSearch();
			renderThreadHeader();
			var inp = inChatSearchEl.querySelector('input');
			if (inp) { inp.focus(); }
			return;
		}
		if (state.lightbox) {
			if (e.key === 'ArrowLeft') {
				state.lightbox.index = (state.lightbox.index + (IS_RTL ? 1 : -1) + state.lightbox.items.length) % state.lightbox.items.length;
				state.lightbox.zoom = 1;
				renderLayers();
				return;
			}
			if (e.key === 'ArrowRight') {
				state.lightbox.index = (state.lightbox.index + (IS_RTL ? -1 : 1) + state.lightbox.items.length) % state.lightbox.items.length;
				state.lightbox.zoom = 1;
				renderLayers();
				return;
			}
		}
		if (e.key === 'Escape') {
			if (state.lightbox) { state.lightbox = null; renderLayers(); }
			else if (state.modal) { closeModal(); }
			else if (state.ctxMenu || state.reactBar) { state.ctxMenu = null; state.reactBar = null; renderLayers(); }
			else if (state.popover) { state.popover = null; renderComposerPopover(); }
			else if (state.replyTo || state.editingMsg) { cancelReplyOrEdit(); }
			else if (state.inChatSearchOpen) { state.inChatSearchOpen = false; renderInChatSearch(); renderThreadHeader(); }
			else if (state.drawer) { closeDrawer(); }
		}
	});

	/* ---------------------------------------------------------------------
	 * Boot
	 * ------------------------------------------------------------------- */
	applyThemeAndPrefs();
	buildSidebarChrome();
	renderThreadHeader();
	loadSnapshot(false).finally(schedulePoll);
})();
