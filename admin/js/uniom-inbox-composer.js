/**
 * Uniom Connect — inbox composer module.
 *
 * Task 4 of the inbox parity program. Everything attaches to
 * `window.UniomInboxCtx`; when this file is absent the inbox keeps its plain
 * textarea and the legacy send path.
 *
 * This module owns:
 *   - formatting (offset spans over the plain text; the server builds markup);
 *   - the emoji picker (inline data, Persian and English keywords);
 *   - drafts per account+chat(+topic), persisted in localStorage;
 *   - slash commands (insertion only);
 *   - character limits, the soft warning and the hard stop;
 *   - the thread list's "Draft:" preview.
 *
 * Security contract:
 *   - the composer never sends HTML: plain text plus validated offset spans;
 *   - bubbles render spans through Task 2's whitelist renderer;
 *   - every string comes from UniomAdmin.i18n; the DOM is built from nodes.
 */
(function ($) {
        'use strict';

        var CTX   = window.UniomInboxCtx;
        var ADMIN = window.UniomAdmin || {};
        var CFG   = ADMIN.composer || {};
        if (!CTX || !CTX.hooks) { return; }

        var i18n   = CTX.i18n || {};
        var LOCALE = String(ADMIN.locale || '');

        var LIMIT       = Number(CFG.maxChars) > 0 ? Number(CFG.maxChars) : 4096;
        var WARN        = Number(CFG.warnChars) > 0 ? Number(CFG.warnChars) : Math.max(1, LIMIT - 400);
        var DRAFTS_MAX  = Number(CFG.draftLimit) > 0 ? Number(CFG.draftLimit) : 40;
        var DRAFT_CAP   = 20000;
        var RECENT_MAX  = 24;
        var FORMAT_ON   = CFG.formatEnabled !== false;
        var FORMAT_PLATFORMS = (Array.isArray(CFG.formatPlatforms) ? CFG.formatPlatforms : []).map(function (p) {
                return String(p).toLowerCase();
        });

        var DRAFT_PREFIX = 'uniomcmp:draft:';
        var DRAFT_INDEX  = 'uniomcmp:drafts';
        var RECENT_KEY   = 'uniomcmp:emoji';

        /* ------------------------------------------------------------------ */
        /* Helpers                                                             */
        /* ------------------------------------------------------------------ */

        function T(key, fallback) {
                var v = i18n[key];
                return (v === undefined || v === null || v === '') ? fallback : String(v);
        }

        /** sprintf-lite for %d / %s / %1$d / %2$d. */
        function F(template, a, b) {
                var out = String(template);
                if (b !== undefined) {
                        out = out.replace('%1$d', a).replace('%2$d', b);
                }
                return out.replace('%d', a).replace('%s', a);
        }

        function num(value) {
                var s = String(value);
                if (LOCALE.indexOf('fa') === 0) {
                        s = s.replace(/\d/g, function (d) { return '\u06F0\u06F1\u06F2\u06F3\u06F4\u06F5\u06F6\u06F7\u06F8\u06F9'[d]; });
                }
                return s;
        }

        function el(tag, cls) {
                var node = document.createElement(tag);
                if (cls) { node.className = cls; }
                return node;
        }

        function btn(cls, label, title) {
                var node = el('button', cls);
                node.type = 'button';
                if (label) { node.textContent = label; }
                if (title) { node.setAttribute('title', title); }
                return node;
        }

        function iconSvg(path) {
                return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="' + path + '"/></svg>';
        }

        function closest(node, selector) {
                return (node && node.closest) ? node.closest(selector) : null;
        }

        function composer() {
                return document.getElementById('uniom-inbox-text');
        }

        function threadSig(thread) {
                if (!thread) { return ''; }
                var topic = (thread.topic_id === null || thread.topic_id === undefined) ? 0 : Number(thread.topic_id);
                return String(Number(thread.credential_id) || 0) + '|' + String(thread.chat_id || '') + '|' + topic;
        }

        /** Task 2 shows a banner while a message is being edited. */
        function isEditing() {
                var banner = document.getElementById('uniom-act-edit');
                return !!(banner && !banner.hidden);
        }

        function formatAllowed(thread) {
                if (!FORMAT_ON) { return false; }
                var platform = String((thread && thread.platform) || '').toLowerCase();
                if (!platform) { return true; } // Legacy bare-key install.
                if (!FORMAT_PLATFORMS.length) { return false; }
                return FORMAT_PLATFORMS.indexOf(platform) > -1;
        }

        var state = {
                sig: '',
                text: '',
                spans: [],
                armed: {},
                allowed: true,
                linkRange: null,
                lastWarn: 0,
                saveTimer: null,
                slashOpen: false,
                slashItems: [],
                slashIndex: 0,
                emojiOpen: false,
                emojiTab: 'recent',
                emojiNode: null
        };

        /* ------------------------------------------------------------------ */
        /* Formatting primitives                                               */
        /* ------------------------------------------------------------------ */

        function mergeSpans(list) {
                var out = [];
                list.slice().sort(function (a, b) {
                        return a.s - b.s || a.e - b.e;
                }).forEach(function (sp) {
                        var last = out[out.length - 1];
                        if (last && last.t === sp.t && last.e >= sp.s && String(last.u || '') === String(sp.u || '')) {
                                last.e = Math.max(last.e, sp.e);
                        } else {
                                out.push({ t: sp.t, s: sp.s, e: sp.e, u: sp.u });
                        }
                });
                return out;
        }

        /** http(s)/mailto/tel, or a bare domain completed with https://. */
        function safeUrl(raw) {
                var value = String(raw == null ? '' : raw).trim();
                if (!value || value.length > 2048) { return ''; }
                if (/^(?:https?|mailto|tel):/i.test(value)) { return value; }
                if (/^[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}(?:[/?#].*)?$/.test(value)) {
                        return 'https://' + value;
                }
                return '';
        }

        function normalizeSpanList(text, spans) {
                var len = String(text || '').length;
                var out = [];
                if (!Array.isArray(spans)) { return out; }
                for (var i = 0; i < spans.length && out.length < 64; i++) {
                        var sp = spans[i];
                        if (!sp || !sp.t) { continue; }
                        var start = Math.max(0, Math.floor(Number(sp.s)));
                        var end = Math.min(len, Math.floor(Number(sp.e)));
                        if (!isFinite(start) || !isFinite(end) || end <= start) { continue; }
                        var item = { t: String(sp.t), s: start, e: end };
                        if (item.t === 'a') {
                                var href = safeUrl(sp.u);
                                if (!href) { continue; }
                                item.u = href;
                        }
                        out.push(item);
                }
                return mergeSpans(out);
        }

        function addSpan(type, start, end, href) {
                var s = Math.max(0, Math.floor(start));
                var e = Math.floor(end);
                if (e <= s) { return; }
                state.spans = state.spans.filter(function (sp) {
                        if (sp.t !== type) { return true; }
                        // Re-linking the same text replaces the old target.
                        if (type === 'a' && String(sp.u) === String(href || '')) { return true; }
                        return sp.e <= s || sp.s >= e;
                });
                var item = { t: type, s: s, e: e };
                if (type === 'a') { item.u = href; }
                state.spans.push(item);
                state.spans = mergeSpans(state.spans);
        }

        function removeSpanRange(type, start, end) {
                var s = Math.floor(start);
                var e = Math.floor(end);
                var next = [];
                state.spans.forEach(function (sp) {
                        if (sp.t !== type) { next.push(sp); return; }
                        if (e <= s) {
                                if (sp.s <= s && sp.e > s) { return; }
                                next.push(sp);
                                return;
                        }
                        if (sp.e <= s || sp.s >= e) { next.push(sp); return; }
                        if (sp.s < s) { next.push({ t: sp.t, s: sp.s, e: s, u: sp.u }); }
                        if (sp.e > e) { next.push({ t: sp.t, s: e, e: sp.e, u: sp.u }); }
                });
                state.spans = mergeSpans(next.filter(function (sp) { return sp.e > sp.s; }));
        }

        function clearSpans(start, end) {
                var s = Math.floor(start);
                var e = Math.floor(end);
                if (e <= s) {
                        state.spans = [];
                        return;
                }
                var next = [];
                state.spans.forEach(function (sp) {
                        if (sp.e <= s || sp.s >= e) { next.push(sp); return; }
                        if (sp.s < s) { next.push({ t: sp.t, s: sp.s, e: s, u: sp.u }); }
                        if (sp.e > e) { next.push({ t: sp.t, s: e, e: sp.e, u: sp.u }); }
                });
                state.spans = next.filter(function (sp) { return sp.e > sp.s; });
        }

        function typesAt(start, end) {
                var out = {};
                state.spans.forEach(function (sp) {
                        if (end > start) {
                                if (sp.s <= start && sp.e >= end) { out[sp.t] = true; }
                        } else if (sp.s <= start && sp.e > start) {
                                out[sp.t] = true;
                        }
                });
                return out;
        }

        function commonPrefix(a, b) {
                var i = 0;
                var n = Math.min(a.length, b.length);
                while (i < n && a.charAt(i) === b.charAt(i)) { i++; }
                return i;
        }

        function commonSuffix(a, b, limit) {
                var i = 0;
                var na = a.length;
                var nb = b.length;
                while (i < na - limit && i < nb - limit && a.charAt(na - 1 - i) === b.charAt(nb - 1 - i)) { i++; }
                return i;
        }

        /** Move spans across one edit; overlapping spans shrink or drop. */
        function shiftSpans(spans, start, endPrev, delta) {
                var out = [];
                spans.forEach(function (sp) {
                        if (sp.e <= start) { out.push(sp); return; }
                        if (sp.s >= endPrev) {
                                out.push({ t: sp.t, s: sp.s + delta, e: sp.e + delta, u: sp.u });
                                return;
                        }
                        if (sp.s <= start && sp.e >= endPrev) {
                                var grown = Math.max(sp.s + 1, sp.e + delta);
                                out.push({ t: sp.t, s: sp.s, e: grown, u: sp.u });
                                return;
                        }
                        if (sp.s < start) { out.push({ t: sp.t, s: sp.s, e: start, u: sp.u }); }
                        else if (sp.e > endPrev) { out.push({ t: sp.t, s: endPrev + delta, e: sp.e + delta, u: sp.u }); }
                });
                return out.filter(function (sp) { return sp.e > sp.s; });
        }

        function selectionOf() {
                var ta = composer();
                if (!ta) { return { s: 0, e: 0 }; }
                var s = ta.selectionStart;
                var e = ta.selectionEnd;
                if (typeof s !== 'number' || typeof e !== 'number') {
                        s = e = String(ta.value || '').length;
                }
                return { s: s, e: e };
        }

        function selectRange(start, end) {
                var ta = composer();
                if (!ta) { return; }
                ta.focus();
                try { ta.setSelectionRange(start, end); } catch (err) { /* detached */ }
        }

        /* ------------------------------------------------------------------ */
        /* Toolbar                                                             */
        /* ------------------------------------------------------------------ */

        var ICONS = {
                link: 'M10.6 13.4a3 3 0 0 0 4.2 0l3.5-3.5a3 3 0 0 0-4.2-4.2l-1.4 1.4 1.4 1.4 1.4-1.4a1 1 0 0 1 1.4 1.4l-3.5 3.5a1 1 0 0 1-1.4 0zM13.4 10.6a3 3 0 0 0-4.2 0l-3.5 3.5a3 3 0 0 0 4.2 4.2l1.4-1.4-1.4-1.4-1.4 1.4a1 1 0 0 1-1.4-1.4l3.5-3.5a1 1 0 0 1 1.4 0z',
                eye: 'M12 6c-4.4 0-8 3.6-8 6s3.6 6 8 6 8-3.6 8-6-3.6-6-8-6zm0 10a4 4 0 1 1 0-8 4 4 0 0 1 0 8zm0-2a2 2 0 1 0 0-4 2 2 0 0 0 0 4zM3.7 3.7 2.3 5.1l18.6 18.6 1.4-1.4z',
                smile: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16zm-4.5-6a4.5 4.5 0 0 0 9 0h-2a2.5 2.5 0 0 1-5 0zM8.5 9.5a1.5 1.5 0 1 0 0 .01zm7 0a1.5 1.5 0 1 0 0 .01z'
        };

        var TOOLS = [
                { type: 'b', key: 'cmpBold', fallback: 'Bold', glyph: 'B' },
                { type: 'i', key: 'cmpItalic', fallback: 'Italic', glyph: 'I' },
                { type: 'u', key: 'cmpUnderline', fallback: 'Underline', glyph: 'U' },
                { type: 's', key: 'cmpStrike', fallback: 'Strikethrough', glyph: 'S' },
                { type: 'code', key: 'cmpMono', fallback: 'Monospace', glyph: '</>' },
                { type: 'spoiler', key: 'cmpSpoiler', fallback: 'Spoiler', icon: ICONS.eye },
                { type: 'a', key: 'cmpLink', fallback: 'Link', icon: ICONS.link },
                { type: 'clear', key: 'cmpClear', fallback: 'Clear formatting', glyph: '\u00d7' }
        ];

        function toolbarNode() {
                var bar = document.getElementById('uniom-cmp-bar');
                return (bar && document.body.contains(bar)) ? bar : null;
        }

        function buildToolbar(row) {
                if (toolbarNode()) { return toolbarNode(); }

                var bar = el('div', 'uniom-cmp-bar');
                bar.id = 'uniom-cmp-bar';
                bar.setAttribute('role', 'toolbar');
                bar.setAttribute('aria-label', T('cmpFormat', 'Formatting'));

                var tools = el('div', 'uniom-cmp-tools');
                TOOLS.forEach(function (spec) {
                        var label = T(spec.key, spec.fallback);
                        var b = btn('uniom-cmp-tool is-' + spec.type, spec.glyph, label);
                        b.setAttribute('aria-label', label);
                        b.setAttribute('data-type', spec.type);
                        b.setAttribute('aria-pressed', 'false');
                        if (spec.icon) { b.innerHTML = iconSvg(spec.icon); }
                        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
                        b.addEventListener('click', function (e) {
                                e.preventDefault();
                                applyTool(spec.type);
                        });
                        tools.appendChild(b);
                });
                bar.appendChild(tools);

                var count = el('span', 'uniom-cmp-count');
                count.id = 'uniom-cmp-count';
                count.setAttribute('aria-live', 'polite');
                bar.appendChild(count);

                // Link editor lives in the composer stack (not a floating
                // popover), so RTL and narrow screens follow for free.
                var linkBar = el('div', 'uniom-cmp-linkbar');
                linkBar.id = 'uniom-cmp-linkbar';
                linkBar.hidden = true;
                var linkInput = el('input', 'uniom-input uniom-cmp-linkinput');
                linkInput.type = 'url';
                linkInput.id = 'uniom-cmp-linkinput';
                linkInput.setAttribute('inputmode', 'url');
                linkInput.setAttribute('dir', 'ltr');
                linkInput.setAttribute('placeholder', T('cmpLinkTitle', 'Link address'));
                linkInput.setAttribute('aria-label', T('cmpLinkTitle', 'Link address'));
                var apply = btn('button button-primary uniom-cmp-linkapply', T('cmpLinkApply', 'Apply link'));
                var cancel = btn('button uniom-cmp-linkcancel', T('cancel', 'Cancel'));
                linkBar.appendChild(linkInput);
                linkBar.appendChild(apply);
                linkBar.appendChild(cancel);

                apply.addEventListener('click', function (e) { e.preventDefault(); applyLink(); });
                cancel.addEventListener('click', function (e) {
                        e.preventDefault();
                        closeLinkBar(true);
                });
                linkInput.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter') { e.preventDefault(); applyLink(); }
                        else if (e.key === 'Escape') { e.preventDefault(); closeLinkBar(true); }
                });

                row.parentNode.insertBefore(linkBar, row);
                row.parentNode.insertBefore(bar, row);
                return bar;
        }

        function applyTool(type) {
                var ta = composer();
                if (!ta) { return; }
                ta.focus();
                var sel = selectionOf();

                if (type === 'clear') {
                        if (sel.e > sel.s) {
                                clearSpans(sel.s, sel.e);
                        } else {
                                // A collapsed caret clears only the runs that
                                // cover it — never the whole message.
                                state.spans = mergeSpans(state.spans.filter(function (sp) {
                                        return !(sp.s <= sel.s && sp.e > sel.s);
                                }));
                        }
                        state.armed = {};
                        afterFormatChange(sel);
                        return;
                }
                if (!state.allowed) {
                        CTX.toast(T('cmpFormatOff', 'Formatting is not available for this account — the message is sent as plain text.'), 'info');
                        return;
                }
                if (type === 'a') { openLinkBar(); return; }

                if (sel.e <= sel.s) {
                        // No selection: arm the format for the next typed run.
                        if (state.armed[type]) { delete state.armed[type]; }
                        else { state.armed[type] = true; }
                        updateToolbarState();
                        return;
                }

                if (typesAt(sel.s, sel.e)[type]) { removeSpanRange(type, sel.s, sel.e); }
                else { addSpan(type, sel.s, sel.e); }
                afterFormatChange(sel);
        }

        function afterFormatChange(sel) {
                updateToolbarState();
                selectRange(sel.s, sel.e);
                scheduleSave();
        }

        function openLinkBar() {
                var sel = selectionOf();
                if (sel.e <= sel.s) {
                        CTX.toast(T('cmpLinkSelect', 'Select the text to turn into a link.'), 'info');
                        return;
                }
                var linkBar = document.getElementById('uniom-cmp-linkbar');
                var input = document.getElementById('uniom-cmp-linkinput');
                if (!linkBar || !input) { return; }
                state.linkRange = { s: sel.s, e: sel.e };
                var selected = String(composer().value || '').slice(sel.s, sel.e);
                input.value = safeUrl(selected) ? selected : '';
                linkBar.hidden = false;
                input.focus();
                try { input.setSelectionRange(0, input.value.length); } catch (e) { /* ignore */ }
        }

        function closeLinkBar(refocus) {
                var linkBar = document.getElementById('uniom-cmp-linkbar');
                if (linkBar) { linkBar.hidden = true; }
                var input = document.getElementById('uniom-cmp-linkinput');
                if (input) { input.value = ''; }
                var range = state.linkRange;
                state.linkRange = null;
                if (refocus && range) { selectRange(range.s, range.e); }
        }

        function applyLink() {
                var input = document.getElementById('uniom-cmp-linkinput');
                var range = state.linkRange;
                if (!input || !range) { return; }
                var href = safeUrl(input.value);
                if (!href) {
                        CTX.toast(T('cmpLinkInvalid', 'Enter a valid http(s), mailto or tel address.'), 'bad');
                        input.focus();
                        return;
                }
                addSpan('a', range.s, range.e, href);
                closeLinkBar(false);
                afterFormatChange(range);
        }

        function updateToolbarState() {
                var bar = toolbarNode();
                if (!bar) { return; }
                var sel = selectionOf();
                var active = typesAt(sel.s, sel.e);
                Object.keys(state.armed).forEach(function (type) {
                        if (state.armed[type]) { active[type] = true; }
                });
                Array.prototype.forEach.call(bar.querySelectorAll('.uniom-cmp-tool'), function (b) {
                        var type = b.getAttribute('data-type');
                        var on = !!active[type];
                        b.setAttribute('aria-pressed', on ? 'true' : 'false');
                        b.classList.toggle('is-on', on);
                });
        }

        function updateToolbarEnabled() {
                var bar = toolbarNode();
                if (!bar) { return; }
                var note = T('cmpFormatOff', 'Formatting is not available for this account — the message is sent as plain text.');
                Array.prototype.forEach.call(bar.querySelectorAll('.uniom-cmp-tool'), function (b) {
                        var type = b.getAttribute('data-type');
                        if (type === 'clear') { b.disabled = false; return; }
                        b.disabled = !state.allowed;
                        if (!state.allowed) {
                                b.setAttribute('title', note);
                                b.setAttribute('aria-label', note);
                        }
                });
        }

        /* ------------------------------------------------------------------ */
        /* Limits                                                              */
        /* ------------------------------------------------------------------ */

        function updateCounter() {
                var count = document.getElementById('uniom-cmp-count');
                if (!count) { return; }
                var ta = composer();
                var len = ta ? String(ta.value || '').length : 0;
                count.textContent = num(len) + ' / ' + num(LIMIT);
                count.setAttribute('aria-label', F(T('cmpChars', '%1$d of %2$d characters'), num(len), num(LIMIT)));
                count.classList.toggle('is-warn', len >= WARN && len <= LIMIT);
                count.classList.toggle('is-over', len > LIMIT);
        }

        function overLimit() {
                var ta = composer();
                return !!ta && String(ta.value || '').length > LIMIT;
        }

        function warnIfNeeded() {
                var ta = composer();
                var len = ta ? String(ta.value || '').length : 0;
                if (len > LIMIT) {
                        if (state.lastWarn !== 'over') {
                                state.lastWarn = 'over';
                                var over = F(T('cmpTooLong', 'This message is longer than %d characters — shorten it before sending.'), LIMIT);
                                CTX.toast(over, 'bad');
                                CTX.announce(over);
                        }
                        return;
                }
                if (len >= WARN && len <= LIMIT && state.lastWarn !== WARN) {
                        state.lastWarn = WARN;
                        var msg = F(T('cmpNearLimit', 'You are close to the %d character limit.'), LIMIT);
                        CTX.toast(msg, 'info');
                        CTX.announce(msg);
                } else if (len < WARN) {
                        state.lastWarn = 0;
                }
        }

        function blockOverLimit() {
                if (!overLimit()) { return false; }
                var msg = F(T('cmpTooLong', 'This message is longer than %d characters — shorten it before sending.'), LIMIT);
                CTX.toast(msg, 'bad');
                CTX.announce(msg);
                return true;
        }

        /* ------------------------------------------------------------------ */
        /* Drafts                                                             */
        /* ------------------------------------------------------------------ */

        function store() {
                try { return window.localStorage || null; } catch (e) { return null; }
        }

        function readJson(key) {
                var ls = store();
                if (!ls) { return null; }
                try {
                        var raw = ls.getItem(key);
                        return raw ? JSON.parse(raw) : null;
                } catch (e) {
                        return null;
                }
        }

        function writeJson(key, value) {
                var ls = store();
                if (!ls) { return; }
                try { ls.setItem(key, JSON.stringify(value)); } catch (e) { /* quota */ }
        }

        function removeKey(key) {
                var ls = store();
                if (!ls) { return; }
                try { ls.removeItem(key); } catch (e) { /* ignore */ }
        }

        function draftIndex() {
                var list = readJson(DRAFT_INDEX);
                return Array.isArray(list) ? list : [];
        }

        function rememberDraftKey(key) {
                var list = draftIndex().filter(function (entry) { return entry && entry.k !== key; });
                list.unshift({ k: key, at: Date.now() });
                while (list.length > DRAFTS_MAX) {
                        var dropped = list.pop();
                        if (dropped && dropped.k) { removeKey(dropped.k); }
                }
                writeJson(DRAFT_INDEX, list);
        }

        function forgetDraftKey(key) {
                writeJson(DRAFT_INDEX, draftIndex().filter(function (entry) { return entry && entry.k !== key; }));
                removeKey(key);
        }

        function saveDraft() {
                clearTimeout(state.saveTimer);
                state.saveTimer = null;
                if (!state.sig || isEditing()) { return; }
                var ta = composer();
                if (!ta) { return; }
                var text = String(ta.value || '');
                var key = DRAFT_PREFIX + state.sig;
                if (!text) {
                        forgetDraftKey(key);
                        refreshChatPreview(state.sig);
                        return;
                }
                if (text.length > DRAFT_CAP) {
                        // Do not leave an older draft behind for the next load.
                        forgetDraftKey(key);
                        refreshChatPreview(state.sig);
                        return;
                }
                writeJson(key, { t: text, f: state.spans, at: Date.now() });
                rememberDraftKey(key);
                refreshChatPreview(state.sig);
        }

        function scheduleSave() {
                clearTimeout(state.saveTimer);
                state.saveTimer = setTimeout(saveDraft, 500);
        }

        function flushDraft() {
                if (state.saveTimer) { saveDraft(); }
        }

        function loadDraft(sig) {
                if (!sig) { return null; }
                var rec = readJson(DRAFT_PREFIX + sig);
                if (!rec || typeof rec.t !== 'string') { return null; }
                return rec;
        }

        /** Newest draft for one chat (any topic), for the list preview. */
        function newestDraftForChat(credentialId, chatId) {
                var prefix = DRAFT_PREFIX + String(Number(credentialId) || 0) + '|' + String(chatId) + '|';
                var best = null;
                var bestAt = -1;
                draftIndex().forEach(function (entry) {
                        if (!entry || typeof entry.k !== 'string' || entry.k.indexOf(prefix) !== 0) { return; }
                        if (Number(entry.at) >= bestAt) {
                                bestAt = Number(entry.at);
                                best = entry.k;
                        }
                });
                if (!best) { return null; }
                var rec = readJson(best);
                return (rec && typeof rec.t === 'string' && rec.t) ? rec : null;
        }

        /* ------------------------------------------------------------------ */
        /* Thread list preview                                                 */
        /* ------------------------------------------------------------------ */

        function selectorEscape(value) {
                return String(value == null ? '' : value).replace(/["\\]/g, '');
        }

        function previewNodes(credentialId, chatId) {
                return document.querySelectorAll(
                        '.uniom-inbox-thread-btn[data-credential="' + selectorEscape(credentialId) + '"]' +
                        '[data-chat="' + selectorEscape(chatId) + '"] .uniom-inbox-preview'
                );
        }

        function paintPreview(node, credentialId, chatId) {
                if (!node) { return; }
                if (node.getAttribute('data-base') === null) {
                        node.setAttribute('data-base', node.textContent || '');
                }
                var rec = newestDraftForChat(credentialId, chatId);
                if (rec) {
                        var line = String(rec.t).replace(/\s+/g, ' ').slice(0, 80);
                        node.textContent = T('cmpDraft', 'Draft:') + ' ' + line;
                        node.classList.add('is-draft');
                } else {
                        node.textContent = node.getAttribute('data-base') || '';
                        node.classList.remove('is-draft');
                }
        }

        function refreshChatPreview(sig) {
                var parts = String(sig || '').split('|');
                if (parts.length < 3) { return; }
                Array.prototype.forEach.call(previewNodes(parts[0], parts[1]), function (node) {
                        paintPreview(node, parts[0], parts[1]);
                });
        }

        /* ------------------------------------------------------------------ */
        /* Emoji data (inline — no network, no build step)                     */
        /* ------------------------------------------------------------------ */

        var EMOJI_SETS = [
                { id: 'smile', label: 'cmpCatSmile', fallback: 'Smileys', items:
                        '😀|grin smile خنده لبخند شاد|😃|smile happy لبخند خوشحال|😄|smile happy لبخند شاد|' +
                        '😁|grin لبخند دندان|😆|laugh قهقهه|😅|sweat smile عرق خجالت|😂|joy laugh گریه از خنده|' +
                        '🤣|rofl قهقهه|😊|blush لبخند خوشحال|😇|innocent halo معصوم|🙂|smile لبخند|' +
                        '🙃|upside down عجیب|😉|wink چشمک|😌|relieved آرام|😍|heart eyes love عشق دوستت دارم|' +
                        '🥰|love عشق قلب|😘|kiss بوسه|😋|yum خوشمزه|😛|tongue زبان|😜|wink tongue شیطون|' +
                        '🤪|crazy دیوانه|🙄|eye roll بیتفاوت|😎|cool باحال عینک|🥳|party جشن تبریک|' +
                        '😏|smirk پوزخند|😒|unamused ناراضی|😔|sad متاسف|😕|confused گیج|🙁|frown ناراحت|' +
                        '😢|cry گریه ناراحت|😭|sob گریه شدید|😠|angry عصبانی|😡|rage خشم|🤬|cursing دشنام|' +
                        '🤯|explode منفجر|😱|scream جیغ ترس|😨|fear ترس|😰|anxious مضطرب|🤗|hug بغل آغوش|' +
                        '🤔|think فکر تردید|🤭|oops خجالت|🤫|quiet سکوت|😐|neutral خنثی|😴|sleep خواب خسته|' +
                        '🤒|sick بیمار|😷|mask ماسک بیمار|🤑|money پول' },
                { id: 'people', label: 'cmpCatPeople', fallback: 'People', items:
                        '👋|wave hello سلام خداحافظ|✋|hand دست|🖖|spock دست باز|👌|ok تایید خوب|' +
                        '✌️|victory پیروزی|🤞|luck شانس|👍|like تایید پسند آفرین|👎|dislike نپسندیدن|' +
                        '✊|fist مشت|👊|punch مشت زدن|👏|clap تشویق دست زدن|🙌|praise تشویق دست بالا|' +
                        '🙏|pray thanks لطفا تشکر دعا|💪|strong قدرت قوی|🧠|brain مغز هوش|👀|eyes چشم نگاه|' +
                        '🤝|handshake توافق دست دادن|🧑‍💻|developer توسعه‌دهنده کامپیوتر|💁|info راهنما اطلاعات|' +
                        '🙋|raise hand دست بلند کردن سوال|🤷|shrug نمی‌دانم|🙅|no نه مخالفت|💆|relax آرامش|' +
                        '🧑‍🔧|worker تعمیرکار|👮|police پلیس|🧑‍🍳|chef آشپز|👨‍⚕️|doctor پزشک|' +
                        '👶|baby نوزاد کودک|🧒|child کودک|👩|woman زن|👨|man مرد' },
                { id: 'nature', label: 'cmpCatNature', fallback: 'Animals and nature', items:
                        '🐶|dog سگ|🐱|cat گربه|🐭|mouse موش|🐰|rabbit خرگوش|🦊|fox روباه|🐻|bear خرس|' +
                        '🐼|panda پاندا|🐯|tiger ببر|🦁|lion شیر|🐮|cow گاو|🐷|pig خوک|🐸|frog قورباغه|' +
                        '🐵|monkey میمون|🐔|chicken مرغ|🐧|penguin پنگوئن|🐦|bird پرنده|🦅|eagle عقاب|' +
                        '🐴|horse اسب|🐝|bee زنبور|🦋|butterfly پروانه|🐢|turtle لاک‌پشت|🐍|snake مار|' +
                        '🐙|octopus اختاپوس|🌵|cactus کاکتوس|🌴|palm نخل|🌲|tree درخت|🌸|flower گل شکوفه|' +
                        '🌹|rose گل رز|🌻|sunflower آفتابگردان|🌈|rainbow رنگین‌کمان|☀️|sun خورشید|' +
                        '🌙|moon ماه|⭐|star ستاره|❄️|snow برف سرد|🔥|fire آتش داغ' },
                { id: 'food', label: 'cmpCatFood', fallback: 'Food and drink', items:
                        '🍏|apple سیب|🍎|apple سیب سرخ|🍐|pear گلابی|🍊|orange پرتقال|🍋|lemon لیمو|' +
                        '🍌|banana موز|🍉|watermelon هندوانه|🍇|grapes انگور|🍓|strawberry توت‌فرنگی|' +
                        '🍒|cherry گیلاس|🍑|peach هلو|🍍|pineapple آناناس|🍅|tomato گوجه|🥒|cucumber خیار|' +
                        '🥕|carrot هویج|🌽|corn ذرت|🍞|bread نان|🧀|cheese پنیر|🍗|chicken مرغ|' +
                        '🍕|pizza پیتزا|🍔|burger برگر|🍟|fries سیب‌زمینی|🍜|noodles نودل|🍚|rice برنج|' +
                        '🍰|cake کیک|🍫|chocolate شکلات|🍬|candy آبنبات|☕|coffee قهوه|🍵|tea چای|' +
                        '🥤|drink نوشیدنی|💧|water آب|🍯|honey عسل' },
                { id: 'activity', label: 'cmpCatActivity', fallback: 'Activity', items:
                        '⚽|football فوتبال|🏀|basketball بسکتبال|🎾|tennis تنیس|🎯|target هدف|' +
                        '🎮|game بازی|🎲|dice تاس|🎸|guitar گیتار|🎹|piano پیانو|🎤|microphone میکروفن|' +
                        '🎧|headphones هدفون|🎬|movie فیلم|📸|photo عکس|🏆|trophy جام جایزه|' +
                        '🥇|gold مدال طلا|🥈|silver مدال نقره|🥉|bronze مدال برنز|🎉|party جشن تبریک|' +
                        '🎊|confetti جشن|🎁|gift هدیه|🎨|art هنر نقاشی' },
                { id: 'travel', label: 'cmpCatTravel', fallback: 'Travel and places', items:
                        '🚗|car ماشین|🚕|taxi تاکسی|🚌|bus اتوبوس|🚚|truck ارسال تحویل|🚑|ambulance آمبولانس|' +
                        '🚓|police پلیس|🚲|bicycle دوچرخه|🛵|scooter موتور|✈️|airplane هواپیما|' +
                        '🚀|rocket موشک پرتاب|🚢|ship کشتی|🚂|train قطار|🗺️|map نقشه|📍|pin مکان آدرس|' +
                        '🏠|home خانه|🏢|office ساختمان اداره|🏥|hospital بیمارستان|🏦|bank بانک|' +
                        '🛒|cart خرید سبد|⛽|fuel بنزین|🏨|hotel هتل|🏖️|beach ساحل' },
                { id: 'objects', label: 'cmpCatObjects', fallback: 'Objects', items:
                        '📱|phone موبایل تلفن|💻|laptop لپ‌تاپ|🖥️|desktop کامپیوتر|⌨️|keyboard کیبورد|' +
                        '🖱️|mouse ماوس|📞|call تماس|📧|email ایمیل|✉️|letter نامه|📦|package بسته|' +
                        '📄|document سند|📝|note یادداشت نوشتن|📌|pin سنجاق|📎|attachment پیوست|' +
                        '🔗|link لینک|🔒|lock قفل امن|🔑|key کلید|💡|idea ایده لامپ|🔔|bell اعلان زنگ|' +
                        '💰|money پول پرداخت|💳|card کارت|🧾|receipt فاکتور رسید|📊|chart نمودار|' +
                        '📈|growth رشد|📉|decline کاهش|🛠️|tools ابزار|⚙️|settings تنظیمات|🕯️|candle شمع' },
                { id: 'symbols', label: 'cmpCatSymbols', fallback: 'Symbols', items:
                        '✅|check yes تیک تایید درست|❌|cross no ضربدر نه اشتباه|⚠️|warning هشدار|' +
                        '❗|exclamation تعجب|❓|question سوال|💬|message پیام|💭|thought فکر|' +
                        '❤️|heart love قلب عشق|🧡|heart قلب نارنجی|💙|heart قلب آبی|💚|heart قلب سبز|' +
                        '💜|heart قلب بنفش|🖤|heart قلب سیاه|💔|broken heart قلب شکسته|✨|sparkles درخشش جدید|' +
                        '⚡|bolt برق سریع|💯|hundred صد عالی|🔴|red قرمز|🟢|green سبز|🟡|yellow زرد|' +
                        '🔵|blue آبی|⏰|alarm زمان ساعت|📅|calendar تاریخ|🔍|search جستجو|' +
                        '🔄|refresh به‌روزرسانی|⬆️|up بالا|⬇️|down پایین|➡️|right راست|⬅️|left چپ|' +
                        '✔️|check تیک|🚫|forbidden ممنوع|♻️|recycle بازیافت|🔔|bell اعلان' }
        ];

        var EMOJI = [];
        (function buildEmoji() {
                var seen = {};
                EMOJI_SETS.forEach(function (set) {
                        // Pairs: "<emoji>|<keywords>", alternating, no spaces
                        // around the separators (keeps the data compact).
                        var parts = String(set.items).split('|');
                        for (var i = 0; i + 1 < parts.length; i += 2) {
                                var char = parts[i].trim();
                                if (!char || seen[char]) { continue; }
                                seen[char] = true;
                                EMOJI.push({
                                        e: char,
                                        k: normalizeQuery(parts[i + 1]),
                                        c: set.id
                                });
                        }
                });
        })();

        function normalizeQuery(value) {
                return String(value == null ? '' : value).toLowerCase()
                        .replace(/\u200c/g, '')
                        .replace(/\s+/g, ' ')
                        .trim();
        }

        function recents() {
                var list = readJson(RECENT_KEY);
                return Array.isArray(list) ? list.filter(function (x) { return typeof x === 'string'; }).slice(0, RECENT_MAX) : [];
        }

        function pushRecent(char) {
                var list = recents().filter(function (x) { return x !== char; });
                list.unshift(char);
                writeJson(RECENT_KEY, list.slice(0, RECENT_MAX));
        }

        function emojiPanel() {
                if (state.emojiNode && document.body.contains(state.emojiNode)) {
                        return state.emojiNode;
                }
                var panel = el('div', 'uniom-cmp-emoji');
                panel.id = 'uniom-cmp-emoji';
                panel.setAttribute('role', 'dialog');
                panel.setAttribute('aria-label', T('cmpEmoji', 'Emoji'));

                var top = el('div', 'uniom-cmp-emoji-top');
                var search = el('input', 'uniom-input uniom-cmp-emoji-q');
                search.type = 'search';
                search.id = 'uniom-cmp-emoji-q';
                search.setAttribute('placeholder', T('cmpEmojiSearch', 'Search emoji…'));
                search.setAttribute('aria-label', T('cmpEmojiSearch', 'Search emoji…'));
                search.addEventListener('input', function () { renderEmojiGrid(); });
                search.addEventListener('keydown', function (e) {
                        if (e.key === 'Escape') { e.preventDefault(); closeEmoji(true); return; }
                        if (e.key === 'ArrowDown' || e.key === 'Enter') {
                                e.preventDefault();
                                var first = panel.querySelector('.uniom-cmp-emoji-grid button');
                                if (first) { first.focus(); }
                        }
                });
                top.appendChild(search);
                panel.appendChild(top);

                var tabs = el('div', 'uniom-cmp-emoji-tabs');
                tabs.setAttribute('role', 'tablist');
                var catList = [{ id: 'recent', label: T('cmpEmojiRecent', 'Recent') }].concat(EMOJI_SETS.map(function (set) {
                        return { id: set.id, label: T(set.label, set.fallback) };
                }));
                catList.forEach(function (cat) {
                        var tab = btn('uniom-cmp-emoji-tab', cat.label, cat.label);
                        tab.setAttribute('role', 'tab');
                        tab.setAttribute('data-cat', cat.id);
                        tab.setAttribute('aria-selected', state.emojiTab === cat.id ? 'true' : 'false');
                        tab.addEventListener('click', function (e) {
                                e.preventDefault();
                                state.emojiTab = cat.id;
                                renderEmojiGrid();
                                if (search) { search.focus(); }
                        });
                        tabs.appendChild(tab);
                });
                panel.appendChild(tabs);

                var grid = el('div', 'uniom-cmp-emoji-grid');
                grid.id = 'uniom-cmp-emoji-grid';
                grid.setAttribute('role', 'group');
                grid.addEventListener('keydown', onEmojiGridKey);
                panel.appendChild(grid);

                var empty = el('p', 'uniom-cmp-emoji-empty');
                empty.id = 'uniom-cmp-emoji-empty';
                empty.textContent = T('cmpEmojiEmpty', 'No emoji found');
                empty.hidden = true;
                panel.appendChild(empty);

                document.body.appendChild(panel);
                state.emojiNode = panel;
                return panel;
        }

        function renderEmojiGrid() {
                var panel = state.emojiNode;
                if (!panel) { return; }
                var grid = panel.querySelector('.uniom-cmp-emoji-grid');
                var empty = panel.querySelector('.uniom-cmp-emoji-empty');
                var search = panel.querySelector('.uniom-cmp-emoji-q');
                if (!grid) { return; }
                grid.textContent = '';

                var query = normalizeQuery(search ? search.value : '');
                var list;
                if (query) {
                        list = EMOJI.filter(function (item) {
                                return item.k.indexOf(query) > -1 || item.e === query;
                        });
                } else if (state.emojiTab === 'recent') {
                        list = recents().map(function (char) { return { e: char, k: '', c: 'recent' }; });
                } else {
                        list = EMOJI.filter(function (item) { return item.c === state.emojiTab; });
                }

                if (empty) { empty.hidden = list.length > 0; }

                list.forEach(function (item) {
                        var b = btn('uniom-cmp-emoji-item', item.e, item.e);
                        b.setAttribute('aria-label', item.k ? item.e + ' ' + item.k.split(' ')[0] : item.e);
                        b.setAttribute('data-emoji', item.e);
                        b.addEventListener('mousedown', function (e) { e.preventDefault(); });
                        b.addEventListener('click', function (e) {
                                e.preventDefault();
                                insertEmoji(item.e);
                        });
                        grid.appendChild(b);
                });

                Array.prototype.forEach.call(panel.querySelectorAll('.uniom-cmp-emoji-tab'), function (tab) {
                        tab.setAttribute('aria-selected', tab.getAttribute('data-cat') === state.emojiTab ? 'true' : 'false');
                });
        }

        function onEmojiGridKey(e) {
                var panel = state.emojiNode;
                if (!panel) { return; }
                var items = Array.prototype.slice.call(panel.querySelectorAll('.uniom-cmp-emoji-grid button'));
                if (!items.length) { return; }
                var idx = items.indexOf(document.activeElement);
                var cols = 8;
                var next = -1;
                if (e.key === 'ArrowRight') { next = idx + 1; }
                else if (e.key === 'ArrowLeft') { next = idx - 1; }
                else if (e.key === 'ArrowDown') { next = idx + cols; }
                else if (e.key === 'ArrowUp') { next = idx - cols; }
                else if (e.key === 'Home') { next = 0; }
                else if (e.key === 'End') { next = items.length - 1; }
                else if (e.key === 'Escape') { e.preventDefault(); closeEmoji(true); return; }
                else { return; }
                if (next < 0) { next = 0; }
                if (next >= items.length) { next = items.length - 1; }
                e.preventDefault();
                items[next].focus();
        }

        function insertEmoji(char) {
                insertAtCaret(char);
                pushRecent(char);
                if (state.emojiNode) { renderEmojiGrid(); }
        }

        function positionEmojiPanel() {
                var panel = state.emojiNode;
                var anchor = document.getElementById('uniom-cmp-emoji-btn');
                if (!panel || !anchor) { return; }
                var rect = anchor.getBoundingClientRect();
                // Open above the whole composer (toolbar included), so the
                // formatting row stays visible and clickable.
                var bar = toolbarNode();
                var top = bar ? bar.getBoundingClientRect().top : rect.top;
                var width = panel.offsetWidth || 320;
                var rtl = (document.documentElement.getAttribute('dir') === 'rtl') ||
                        (window.getComputedStyle(document.body).direction === 'rtl');
                var start = rtl ? (window.innerWidth - rect.right) : rect.left;
                start = Math.max(8, Math.min(start, window.innerWidth - width - 8));
                panel.style[rtl ? 'right' : 'left'] = start + 'px';
                panel.style[rtl ? 'left' : 'right'] = 'auto';
                var bottom = Math.max(8, window.innerHeight - top + 8);
                panel.style.bottom = bottom + 'px';
                panel.style.top = 'auto';
                panel.style.maxBlockSize = Math.max(160, window.innerHeight - bottom - 8) + 'px';
        }

        function openEmoji() {
                var panel = emojiPanel();
                state.emojiTab = recents().length ? 'recent' : 'smile';
                panel.hidden = false;
                state.emojiOpen = true;
                renderEmojiGrid();
                positionEmojiPanel();
                var search = panel.querySelector('.uniom-cmp-emoji-q');
                if (search) {
                        search.value = '';
                        search.focus();
                }
                var anchor = document.getElementById('uniom-cmp-emoji-btn');
                if (anchor) { anchor.setAttribute('aria-expanded', 'true'); }
        }

        function closeEmoji(refocus) {
                if (state.emojiNode) { state.emojiNode.hidden = true; }
                state.emojiOpen = false;
                var anchor = document.getElementById('uniom-cmp-emoji-btn');
                if (anchor) { anchor.setAttribute('aria-expanded', 'false'); }
                if (refocus) {
                        var ta = composer();
                        if (ta) { ta.focus(); }
                }
        }

        function buildEmojiButton(row, ta) {
                if (document.getElementById('uniom-cmp-emoji-btn')) { return; }
                var b = btn('uniom-cmp-emoji-btn', null, T('cmpEmoji', 'Emoji'));
                b.id = 'uniom-cmp-emoji-btn';
                b.setAttribute('aria-label', T('cmpEmoji', 'Emoji'));
                b.setAttribute('aria-haspopup', 'dialog');
                b.setAttribute('aria-expanded', 'false');
                b.innerHTML = iconSvg(ICONS.smile);
                b.addEventListener('mousedown', function (e) { e.preventDefault(); });
                b.addEventListener('click', function (e) {
                        e.preventDefault();
                        if (state.emojiOpen) { closeEmoji(true); }
                        else { openEmoji(); }
                });
                row.insertBefore(b, ta);
        }

        /* ------------------------------------------------------------------ */
        /* Insertion + slash commands                                          */
        /* ------------------------------------------------------------------ */

        function insertAtCaret(text) {
                var ta = composer();
                if (!ta) { return; }
                var value = String(ta.value || '');
                var sel = selectionOf();
                ta.value = value.slice(0, sel.s) + text + value.slice(sel.e);
                var pos = sel.s + text.length;
                ta.focus();
                try { ta.setSelectionRange(pos, pos); } catch (e) { /* detached */ }
                $(ta).trigger('input');
        }

        var SLASH_COMMANDS = [
                { cmd: 'hi', label: 'cmpCmdHiLabel', labelFallback: 'Greeting', text: 'cmpCmdHi', textFallback: 'Hello! How can I help you?' },
                { cmd: 'thanks', label: 'cmpCmdThanksLabel', labelFallback: 'Thanks', text: 'cmpCmdThanks', textFallback: 'Thank you!' },
                { cmd: 'bye', label: 'cmpCmdByeLabel', labelFallback: 'Farewell', text: 'cmpCmdBye', textFallback: 'Goodbye — talk to you soon!' },
                { cmd: 'address', label: 'cmpCmdAddrLabel', labelFallback: 'Ask for the address', text: 'cmpCmdAddr', textFallback: 'Please send us your full address.' }
        ];

        function slashMenu() {
                var menu = document.getElementById('uniom-cmp-slash');
                if (!menu) {
                        menu = el('div', 'uniom-cmp-slash');
                        menu.id = 'uniom-cmp-slash';
                        menu.setAttribute('role', 'listbox');
                        menu.setAttribute('aria-label', T('cmpSlashTitle', 'Commands'));
                        menu.hidden = true;
                        document.body.appendChild(menu);
                }
                return menu;
        }

        function currentSlashQuery() {
                var ta = composer();
                if (!ta) { return null; }
                var caret = ta.selectionStart;
                if (typeof caret !== 'number') { return null; }
                var before = String(ta.value || '').slice(0, caret);
                var hit = /^\/([^\s\n]{0,32})$/.exec(before);
                return hit ? hit[1] : null;
        }

        function updateSlash() {
                var query = currentSlashQuery();
                if (query === null) { hideSlash(); return; }
                var q = normalizeQuery(query);
                var items = SLASH_COMMANDS.filter(function (item) {
                        return !q || item.cmd.indexOf(q) === 0 ||
                                normalizeQuery(T(item.label, item.labelFallback)).indexOf(q) > -1;
                });
                if (!items.length) { hideSlash(); return; }
                state.slashOpen = true;
                state.slashItems = items;
                if (state.slashIndex >= items.length) { state.slashIndex = 0; }
                renderSlash();
        }

        function renderSlash() {
                var menu = slashMenu();
                if (!state.slashOpen) { menu.hidden = true; return; }
                menu.textContent = '';
                var head = el('div', 'uniom-cmp-slash-head');
                head.textContent = T('cmpSlashTitle', 'Commands');
                menu.appendChild(head);
                state.slashItems.forEach(function (item, i) {
                        var row = btn('uniom-cmp-slash-item' + (i === state.slashIndex ? ' is-active' : ''), null, null);
                        row.setAttribute('role', 'option');
                        row.setAttribute('aria-selected', i === state.slashIndex ? 'true' : 'false');
                        var name = el('span', 'uniom-cmp-slash-cmd');
                        name.textContent = '/' + item.cmd;
                        name.dir = 'ltr';
                        var label = el('span', 'uniom-cmp-slash-label');
                        label.textContent = T(item.label, item.labelFallback);
                        row.appendChild(name);
                        row.appendChild(label);
                        row.addEventListener('mousedown', function (e) { e.preventDefault(); });
                        row.addEventListener('click', function (e) {
                                e.preventDefault();
                                state.slashIndex = i;
                                insertSlash();
                        });
                        menu.appendChild(row);
                });
                var hint = el('div', 'uniom-cmp-slash-hint');
                hint.textContent = T('cmpSlashHint', 'Up/down to choose, Enter to insert, Esc to close');
                menu.appendChild(hint);
                menu.hidden = false;
                positionSlash();
        }

        function positionSlash() {
                var menu = document.getElementById('uniom-cmp-slash');
                var ta = composer();
                if (!menu || !ta || menu.hidden) { return; }
                var rect = ta.getBoundingClientRect();
                var rtl = (document.documentElement.getAttribute('dir') === 'rtl') ||
                        (window.getComputedStyle(document.body).direction === 'rtl');
                var width = menu.offsetWidth || 280;
                var start = rtl ? (window.innerWidth - rect.right) : (rect.left + 12);
                start = Math.max(8, Math.min(start, window.innerWidth - width - 8));
                menu.style[rtl ? 'right' : 'left'] = start + 'px';
                menu.style[rtl ? 'left' : 'right'] = 'auto';
                menu.style.bottom = Math.max(8, window.innerHeight - rect.top + 6) + 'px';
                menu.style.top = 'auto';
        }

        function hideSlash() {
                state.slashOpen = false;
                state.slashItems = [];
                state.slashIndex = 0;
                var menu = document.getElementById('uniom-cmp-slash');
                if (menu) { menu.hidden = true; }
        }

        function insertSlash() {
                var item = state.slashItems[state.slashIndex];
                var ta = composer();
                if (!item || !ta) { hideSlash(); return; }
                var text = T(item.text, item.textFallback);
                var value = String(ta.value || '');
                var caret = typeof ta.selectionStart === 'number' ? ta.selectionStart : value.length;
                var hit = /^\/([^\s\n]{0,32})$/.exec(value.slice(0, caret));
                var to = 0;
                if (hit) {
                        // Replace the whole "/token", not only the part left of
                        // the caret, then leave the rest of the draft alone.
                        var rest = value.slice(caret);
                        var stop = rest.search(/[\s\n]/);
                        to = stop === -1 ? value.length : caret + stop;
                }
                ta.value = text + value.slice(to);
                ta.focus();
                try { ta.setSelectionRange(text.length, text.length); } catch (e) { /* detached */ }
                hideSlash();
                $(ta).trigger('input');
        }

        /* ------------------------------------------------------------------ */
        /* Input handling                                                      */
        /* ------------------------------------------------------------------ */

        function onInput(e) {
                var ta = e.target;
                if (!ta || ta.id !== 'uniom-inbox-text') { return; }
                var prev = state.text || '';
                var next = String(ta.value || '');

                if (next !== prev) {
                        var start = commonPrefix(prev, next);
                        var suffix = commonSuffix(prev, next, start);
                        var endPrev = prev.length - suffix;
                        var delta = next.length - prev.length;
                        state.spans = shiftSpans(state.spans, start, endPrev, delta);

                        if (delta > 0) {
                                Object.keys(state.armed).forEach(function (type) {
                                        if (state.armed[type]) { addSpan(type, start, start + delta); }
                                });
                        }
                        state.text = next;
                        if (!next) { state.armed = {}; }
                }

                updateCounter();
                updateToolbarState();
                updateSlash();
                warnIfNeeded();
                if (next) { scheduleSave(); } else { saveDraft(); }
        }

        function onKeyCapture(e) {
                var ta = composer();
                if (!ta || e.target !== ta) { return; }
                if (e.isComposing) { return; }

                if (state.emojiOpen && e.key === 'Escape') {
                        e.preventDefault();
                        e.stopPropagation();
                        closeEmoji(true);
                        return;
                }

                // Task 2's message editor owns the keyboard while it is active.
                if (isEditing()) { return; }

                if (state.slashOpen) {
                        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                                e.preventDefault();
                                e.stopPropagation();
                                var n = state.slashItems.length;
                                if (n) {
                                        state.slashIndex = (state.slashIndex + (e.key === 'ArrowDown' ? 1 : n - 1)) % n;
                                        renderSlash();
                                }
                                return;
                        }
                        if ((e.key === 'Tab' || e.key === 'Enter') && !e.shiftKey) {
                                e.preventDefault();
                                e.stopPropagation();
                                insertSlash();
                                return;
                        }
                        if (e.key === 'Escape') {
                                e.preventDefault();
                                e.stopPropagation();
                                hideSlash();
                                return;
                        }
                }

                // Formatting shortcuts: ⌘/Ctrl+B I U K, +Shift+X M P.
                var mod = e.ctrlKey || e.metaKey;
                if (!mod || e.altKey) { return; }
                var key = String(e.key || '').toLowerCase();
                var type = '';
                if (!e.shiftKey) {
                        if (key === 'b') { type = 'b'; }
                        else if (key === 'i') { type = 'i'; }
                        else if (key === 'u') { type = 'u'; }
                        else if (key === 'k') { type = 'a'; }
                } else if (key === 'x') { type = 's'; }
                else if (key === 'm') { type = 'code'; }
                else if (key === 'p') { type = 'spoiler'; }
                if (type) {
                        e.preventDefault();
                        e.stopPropagation();
                        applyTool(type);
                }
        }

        function onPageMouseDown(e) {
                if (state.emojiOpen) {
                        var panel = state.emojiNode;
                        var anchor = document.getElementById('uniom-cmp-emoji-btn');
                        if (panel && !panel.contains(e.target) && (!anchor || !anchor.contains(e.target))) {
                                closeEmoji(false);
                        }
                }
                if (state.slashOpen) {
                        var menu = document.getElementById('uniom-cmp-slash');
                        if (menu && !menu.contains(e.target)) { hideSlash(); }
                }
        }

        function onPageClick(e) {
                // Flush the draft before the thread (or topic) changes.
                if (closest(e.target, '.uniom-inbox-thread-btn, .uniom-topic-chip')) {
                        flushDraft();
                }
                var send = closest(e.target, '#uniom-inbox-send');
                if (send && !isEditing() && blockOverLimit()) {
                        e.preventDefault();
                        e.stopPropagation();
                }
        }

        /* ------------------------------------------------------------------ */
        /* Install + hooks                                                     */
        /* ------------------------------------------------------------------ */

        function install() {
                var thread = CTX.thread();
                var sig = threadSig(thread);
                var ta = composer();
                var row = document.querySelector('.uniom-inbox-reply-row');
                if (!ta || !row) {
                        closeEmoji(false);
                        hideSlash();
                        return;
                }

                if (state.sig !== sig) {
                        state.sig = sig;
                        state.text = '';
                        state.spans = [];
                        state.armed = {};
                        state.lastWarn = 0;
                        closeLinkBar(false);
                        closeEmoji(false);
                        hideSlash();
                }
                state.allowed = formatAllowed(thread);

                buildToolbar(row);
                buildEmojiButton(row, ta);
                updateToolbarEnabled();

                if (!isEditing() && !String(ta.value || '').length) {
                        var rec = loadDraft(sig);
                        if (rec && rec.t) {
                                ta.value = rec.t;
                                state.text = rec.t;
                                state.spans = normalizeSpanList(rec.t, rec.f);
                        } else {
                                state.text = '';
                                state.spans = [];
                        }
                } else {
                        state.text = String(ta.value || '');
                        state.spans = normalizeSpanList(state.text, state.spans);
                }
                state.spans = normalizeSpanList(state.text, state.spans);

                updateCounter();
                updateToolbarState();

                // Re-run the core auto-grow for a restored/kept draft without
                // changing its content (the diff sees no edit).
                if (state.text) {
                        try { ta.dispatchEvent(new Event('input', { bubbles: true })); } catch (err) { /* old browser */ }
                }
        }

        CTX.hooks.add('composerSend', function (payload) {
                if (!payload || !state.spans.length) { return undefined; }
                var raw = String(payload.text == null ? '' : payload.text);
                if (!raw) { return undefined; }
                if (!formatAllowed(payload.thread)) { return undefined; }
                var lead = raw.length - raw.replace(/^\s+/, '').length;
                var text = raw.replace(/^\s+/, '').replace(/\s+$/, '');
                if (!text) { return undefined; }
                var spans = [];
                state.spans.forEach(function (sp) {
                        var s = sp.s - lead;
                        var e = Math.min(text.length, sp.e - lead);
                        if (e <= s || s >= text.length) { return; }
                        var item = { t: sp.t, s: Math.max(0, s), e: e };
                        if (item.t === 'a') { item.u = sp.u; }
                        spans.push(item);
                });
                if (!spans.length) { return undefined; }
                return { text: text, format: spans };
        });

        CTX.hooks.add('threadRendered', install);

        CTX.hooks.add('threadsRendered', function (payload) {
                var list = payload && payload.list;
                if (!list) { return; }
                Array.prototype.forEach.call(list.querySelectorAll('.uniom-inbox-thread-btn[data-chat]'), function (row) {
                        var nodes = row.querySelectorAll('.uniom-inbox-preview');
                        Array.prototype.forEach.call(nodes, function (node) {
                                paintPreview(node, row.getAttribute('data-credential'), row.getAttribute('data-chat'));
                        });
                });
        });

        $(function () {
                if (!$('#uniom-inbox-msgs, #uniom-threads').length) { return; }

                // Delegated through jQuery so `.trigger('input')` from the core
                // (quick replies, draft(), media captions) is seen too.
                $(document).on('input', '#uniom-inbox-text', onInput);
                document.addEventListener('keydown', onKeyCapture, true);
                document.addEventListener('mousedown', onPageMouseDown, true);
                document.addEventListener('click', onPageClick, true);

                // Selection/caret changes refresh the toolbar. Document-level so a
                // re-rendered textarea keeps working.
                ['keyup', 'mouseup', 'focusin', 'selectionchange'].forEach(function (evt) {
                        document.addEventListener(evt, updateToolbarState, true);
                });

                window.addEventListener('beforeunload', flushDraft);
                window.addEventListener('pagehide', flushDraft);
                window.addEventListener('resize', function () {
                        if (state.emojiOpen) { positionEmojiPanel(); }
                        if (state.slashOpen) { positionSlash(); }
                });
                window.addEventListener('scroll', function () {
                        if (state.slashOpen) { positionSlash(); }
                }, true);
        });
})(jQuery);