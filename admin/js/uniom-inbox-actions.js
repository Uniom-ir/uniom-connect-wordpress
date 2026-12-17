/**
 * Uniom Connect — inbox message actions, links and rich text.
 *
 * Task 2 of the inbox parity program. Everything here attaches to
 * `window.UniomInboxCtx` (see uniom-admin.js): rows are decorated through the
 * `decorateRow` hook, bodies through `renderMessageText`, and the menu claims
 * `contextmenu` through `messageMenu`. State changes go through the patcher
 * accessors, so a poll tick never fights this file.
 *
 * Security contract:
 *   - message bodies are text; this file builds DOM nodes, never HTML strings;
 *   - only http, https, mailto and tel become links;
 *   - every string comes from UniomAdmin.i18n.
 *
 * If this file is missing the inbox keeps working: every hook simply stays
 * empty and the core renders plain text and its legacy menu.
 */
(function ($) {
        'use strict';

        var CTX = window.UniomInboxCtx;
        if (!CTX || !CTX.hooks) { return; }

        var i18n = CTX.i18n || {};

        /** Translated string or the English source. */
        function T(key, fallback) {
                var v = i18n[key];
                return (v === undefined || v === null || v === '') ? fallback : String(v);
        }

        /** sprintf-lite for the "%d" / "%s" placeholders used in i18n. */
        function fmt(template, value) {
                return String(template).replace(/%[ds]/, String(value));
        }

        /* ------------------------------------------------------------------ */
        /* Small DOM helpers (text only — never .html() with remote data)       */
        /* ------------------------------------------------------------------ */

        function el(tag, cls) {
                var node = document.createElement(tag);
                if (cls) { node.className = cls; }
                return node;
        }

        function txt(value) {
                return document.createTextNode(value == null ? '' : String(value));
        }

        function btn(cls, label) {
                var node = el('button', cls);
                node.type = 'button';
                if (label) { node.textContent = label; }
                return node;
        }

        function isPending(row) {
                return !!(row && (row.__pending || !Number(row.id)));
        }

        function midOf(row) {
                return Number(row && row.message_id) || 0;
        }

        function reactionsOf(row) {
                if (!row) { return []; }
                var bag = CTX.states();
                var state = bag[String(row.id)];
                var list = state && state.reactions ? state.reactions : row.reactions;
                if (!list) { return []; }
                if (typeof list === 'string') {
                        try { list = JSON.parse(list); } catch (e) { return []; }
                }
                return Array.isArray(list) ? list : [];
        }

        /** Normalize one reaction entry from the API/database. */
        function reactionEmoji(entry) {
                if (!entry) { return ''; }
                if (typeof entry === 'string') { return entry; }
                return String(entry.emoji || entry.reaction || entry.type || '');
        }

        function reactionCount(entry) {
                if (!entry || typeof entry === 'string') { return 1; }
                var n = Number(entry.count || entry.total_count || entry.total || 0);
                return n > 0 ? n : 1;
        }

        /** Clipboard with a textarea fallback; resolves to true on success. */
        function copyText(text) {
                text = String(text == null ? '' : text);
                if (!text) { return Promise.resolve(false); }
                if (navigator.clipboard && navigator.clipboard.writeText) {
                        return navigator.clipboard.writeText(text).then(function () {
                                return true;
                        }, function () {
                                return legacyCopy(text);
                        });
                }
                return Promise.resolve(legacyCopy(text));
        }

        function legacyCopy(text) {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', 'readonly');
                ta.style.position = 'fixed';
                ta.style.insetBlockStart = '-1000px';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                var ok = false;
                try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
                document.body.removeChild(ta);
                return ok;
        }

        /* ------------------------------------------------------------------ */
        /* Rich text: tokenizer                                                */
        /* ------------------------------------------------------------------ */

        // Only these schemes may become anchors (LINK-02).
        var SAFE_SCHEME = /^(?:https?|mailto|tel):/i;

        // A link target is acceptable when it is scheme-less (we add https://)
        // or carries an allowlisted scheme.
        function safeHref(raw, kind) {
                var value = String(raw || '').trim();
                if (!value) { return ''; }
                var lower = value.toLowerCase();
                if (/^[a-z][a-z0-9+.-]*:/.test(lower)) {
                        if (!SAFE_SCHEME.test(lower)) { return ''; }
                        return value;
                }
                if (kind === 'email') { return 'mailto:' + value.replace(/^mailto:/i, ''); }
                if (kind === 'tel') { return 'tel:' + value.replace(/[^\d+]/g, ''); }
                return 'https://' + value.replace(/^\/+/, '');
        }

        // One pass over plain text. Alternatives are ordered: a scheme URL wins
        // over the bare-domain form, an e-mail over a bare domain.
        var LINK_RE = new RegExp([
                '(https?:\\/\\/[^\\s<>"\']+)',
                '(www\\.[^\\s<>"\']+)',
                '(mailto:[^\\s<>"\']+)',
                '([A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\\.[A-Za-z0-9-]+)*\\.[A-Za-z]{2,})',
                '((?:[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?\\.)+(?:ir|com|org|net|io|ai|me|co|app|dev|info|biz|tv|ly)(?:\\/[^\\s<>"\']*)?)',
                '(\\+\\d[\\d\\s()\\-]{6,}\\d)',
                '(@[A-Za-z0-9_\\u0600-\\u06FF\\u200c]{3,})',
                '(#[A-Za-z0-9_\\u0600-\\u06FF\\u200c]{1,})',
                '(\\/[A-Za-z][A-Za-z0-9_]{0,31})'
        ].join('|'), 'g');

        // Punctuation that ends a sentence, not a link (also Persian marks).
        var TRAILING = /[.,;:!?)\]}'"\u00bb\u061b\u060c\u061f]+$/;

        var WORD = /[A-Za-z0-9_\u0600-\u06FF]/;

        function appendLink(parent, label, href) {
                if (!href) {
                        parent.appendChild(txt(label));
                        return;
                }
                var a = el('a', 'uniom-tk-link');
                a.href = href;
                a.target = '_blank';
                a.rel = 'noopener noreferrer';
                var bdi = el('bdi');
                bdi.textContent = label;
                a.appendChild(bdi);
                parent.appendChild(a);
        }

        function appendMention(parent, handle) {
                var b = btn('uniom-tk-mention', '@' + handle);
                b.dir = 'ltr';
                b.setAttribute('aria-label', fmt(T('actMentionSearch', 'Search for @%s'), handle));
                b.setAttribute('data-handle', handle);
                parent.appendChild(b);
        }

        function appendHashtag(parent, tag) {
                var b = btn('uniom-tk-hashtag', '#' + tag);
                b.setAttribute('aria-label', fmt(T('actHashtagSearch', 'Search for #%s'), tag));
                b.setAttribute('data-tag', tag);
                parent.appendChild(b);
        }

        function appendCommand(parent, command) {
                var b = btn('uniom-tk-command', '/' + command);
                b.dir = 'ltr';
                b.setAttribute('aria-label', fmt(T('actCommandInsert', 'Insert /%s'), command));
                b.setAttribute('data-command', command);
                parent.appendChild(b);
        }

        function appendInlineCode(parent, code) {
                var node = el('code', 'uniom-tk-code');
                node.dir = 'ltr';
                node.tabIndex = 0;
                node.setAttribute('role', 'button');
                node.setAttribute('data-code', code);
                node.setAttribute('aria-label', T('actCopyCode', 'Copy code'));
                node.textContent = code;
                parent.appendChild(node);
        }

        function appendSpoiler(parent, inner, markdown) {
                var node = el('span', 'uniom-tk-spoiler');
                node.setAttribute('role', 'button');
                node.tabIndex = 0;
                node.setAttribute('aria-pressed', 'false');
                node.setAttribute('aria-label', T('actSpoilerHint', 'Hidden spoiler, click to reveal'));
                if (markdown) {
                        inlineInto(node, inner, markdown);
                } else {
                        node.textContent = inner;
                }
                parent.appendChild(node);
        }

        /**
         * Plain text run: Latin segments, ids and phone numbers are wrapped in
         * <bdi> so they stay LTR and their punctuation lands on the correct
         * side inside an RTL paragraph (and vice versa).
         */
        function appendPlainRun(parent, src) {
                if (!src) { return; }
                // A maximal ASCII run (spaces included) stays one LTR unit;
                // digit clusters with separators cover codes and phone numbers.
                var re = /(\+?[A-Za-z0-9][A-Za-z0-9 .,_:/+\-()#@]*[A-Za-z0-9]|[A-Za-z0-9]|\d[\d\s()\-]{3,}\d)/g;
                var last = 0;
                var hit;
                while ((hit = re.exec(src)) !== null) {
                        if (hit.index > last) { parent.appendChild(txt(src.slice(last, hit.index))); }
                        var bdi = el('bdi');
                        bdi.textContent = hit[1];
                        parent.appendChild(bdi);
                        last = hit.index + hit[1].length;
                }
                if (last < src.length) { parent.appendChild(txt(src.slice(last))); }
        }

        /**
         * Autolink one run of plain text into `parent`.
         *
         * @param {Node}   parent Destination.
         * @param {string} src    Text run.
         */
        function appendAutolinked(parent, src) {
                if (!src) { return; }
                var last = 0;
                var hit;
                LINK_RE.lastIndex = 0;
                while ((hit = LINK_RE.exec(src)) !== null) {
                        var raw = hit[0];
                        if (!raw) { LINK_RE.lastIndex++; continue; }
                        var start = hit.index;
                        var kind = '';
                        if (hit[1]) { kind = 'url'; } else if (hit[2]) { kind = 'www'; } else if (hit[3]) { kind = 'mailto'; } else if (hit[4]) { kind = 'email'; } else if (hit[5]) { kind = 'domain'; } else if (hit[6]) { kind = 'tel'; } else if (hit[7]) { kind = 'mention'; } else if (hit[8]) { kind = 'hashtag'; } else if (hit[9]) { kind = 'command'; }

                        // A "@" / "#" / "/" glued to a word is not a token.
                        if ((kind === 'mention' || kind === 'hashtag' || kind === 'command') && start > 0 && WORD.test(src.charAt(start - 1))) {
                                continue;
                        }

                        var label = raw;
                        if (kind === 'url' || kind === 'www' || kind === 'mailto' || kind === 'email' || kind === 'domain' || kind === 'tel') {
                                label = raw.replace(TRAILING, '');
                                if (!label) { continue; }
                        }

                        if (start > last) { appendPlainRun(parent, src.slice(last, start)); }

                        if (kind === 'mention') {
                                appendMention(parent, label.slice(1).replace(/\.$/, ''));
                        } else if (kind === 'hashtag') {
                                appendHashtag(parent, label.slice(1));
                        } else if (kind === 'command') {
                                appendCommand(parent, label.slice(1));
                        } else if (kind === 'tel') {
                                appendLink(parent, label, safeHref(label, 'tel'));
                        } else if (kind === 'email') {
                                appendLink(parent, label, safeHref(label, 'email'));
                        } else if (kind === 'mailto') {
                                appendLink(parent, label, safeHref(label, 'email'));
                        } else {
                                // Unsafe schemes (javascript:, data:, file:) never
                                // reach here: the regex does not match them, and
                                // safeHref refuses anything without an allowlisted
                                // scheme, so the text stays text.
                                appendLink(parent, label, safeHref(label, 'url'));
                        }
                        last = start + label.length;
                        LINK_RE.lastIndex = last;
                }
                if (last < src.length) { appendPlainRun(parent, src.slice(last)); }
        }

        /** Closing index of a delimiter pair, or -1. */
        function closeOf(src, from, delim, needSpaceAfter) {
                var i = src.indexOf(delim, from);
                while (i > -1) {
                        var inner = src.slice(from, i);
                        if (!inner) { return -1; }
                        if (needSpaceAfter && /\s$/.test(inner)) { i = src.indexOf(delim, i + delim.length); continue; }
                        return i;
                }
                return -1;
        }

        /**
         * Inline parser: escapes, code, spoiler, bold, italic, strike and the
         * autolink pass. `markdown` false keeps the literal characters (a sent
         * message must look exactly like what was typed).
         */
        function inlineInto(parent, src, markdown) {
                var i = 0;
                var n = src.length;
                var buffer = '';

                function flush() {
                        if (!buffer) { return; }
                        appendAutolinked(parent, buffer);
                        buffer = '';
                }

                while (i < n) {
                        var c = src.charAt(i);

                        if (markdown && c === '\\' && i + 1 < n && '*_~`|[]()>'.indexOf(src.charAt(i + 1)) > -1) {
                                buffer += src.charAt(i + 1);
                                i += 2;
                                continue;
                        }

                        if (markdown && c === '`') {
                                var endCode = src.indexOf('`', i + 1);
                                if (endCode > i + 1 && src.slice(i + 1, endCode).indexOf('\n') === -1) {
                                        flush();
                                        appendInlineCode(parent, src.slice(i + 1, endCode));
                                        i = endCode + 1;
                                        continue;
                                }
                        }

                        if (markdown && c === '|' && src.charAt(i + 1) === '|') {
                                var endSp = closeOf(src, i + 2, '||', true);
                                if (endSp > -1) {
                                        flush();
                                        appendSpoiler(parent, src.slice(i + 2, endSp), false);
                                        i = endSp + 2;
                                        continue;
                                }
                        }

                        if (markdown && c === '*' && src.charAt(i + 1) === '*') {
                                var endBold = closeOf(src, i + 2, '**', true);
                                if (endBold > -1 && !/\s/.test(src.charAt(i + 2))) {
                                        flush();
                                        var strong = el('strong');
                                        inlineInto(strong, src.slice(i + 2, endBold), markdown);
                                        parent.appendChild(strong);
                                        i = endBold + 2;
                                        continue;
                                }
                        }

                        if (markdown && c === '*') {
                                // Guard the arithmetic form: 2*3*4 must stay text.
                                var prevOk = i === 0 || !WORD.test(src.charAt(i - 1));
                                var nextChar = src.charAt(i + 1);
                                if (prevOk && nextChar && !/\s/.test(nextChar)) {
                                        var endStar = -1;
                                        var probe = i + 2;
                                        while (probe < n) {
                                                var idx = src.indexOf('*', probe);
                                                if (idx === -1) { break; }
                                                var after = src.charAt(idx + 1);
                                                if (!after || !WORD.test(after)) { endStar = idx; break; }
                                                probe = idx + 1;
                                        }
                                        if (endStar > i + 1 && !/\s$/.test(src.slice(i + 1, endStar))) {
                                                flush();
                                                var bold = el('strong');
                                                inlineInto(bold, src.slice(i + 1, endStar), markdown);
                                                parent.appendChild(bold);
                                                i = endStar + 1;
                                                continue;
                                        }
                                }
                        }

                        if (markdown && c === '_') {
                                var prevU = i === 0 || !WORD.test(src.charAt(i - 1));
                                if (prevU && src.charAt(i + 1) && !/\s/.test(src.charAt(i + 1)) && src.charAt(i + 1) !== '_') {
                                        var endU = -1;
                                        var probeU = i + 2;
                                        while (probeU < n) {
                                                var idxU = src.indexOf('_', probeU);
                                                if (idxU === -1) { break; }
                                                var afterU = src.charAt(idxU + 1);
                                                if (!afterU || !WORD.test(afterU)) { endU = idxU; break; }
                                                probeU = idxU + 1;
                                        }
                                        if (endU > i + 1 && !/\s$/.test(src.slice(i + 1, endU))) {
                                                flush();
                                                var em = el('em');
                                                inlineInto(em, src.slice(i + 1, endU), markdown);
                                                parent.appendChild(em);
                                                i = endU + 1;
                                                continue;
                                        }
                                }
                        }

                        if (markdown && c === '~' && src.charAt(i + 1) === '~') {
                                var endT = closeOf(src, i + 2, '~~', true);
                                if (endT > -1 && !/\s/.test(src.charAt(i + 2))) {
                                        flush();
                                        var strike = el('s');
                                        inlineInto(strike, src.slice(i + 2, endT), markdown);
                                        parent.appendChild(strike);
                                        i = endT + 2;
                                        continue;
                                }
                        }

                        buffer += c;
                        i++;
                }
                flush();
        }

        /** One `> quoted` block (nested levels stay inside the same block). */
        function appendQuote(parent, lines) {
                var quote = el('span', 'uniom-tk-quote');
                quote.setAttribute('dir', 'auto');
                var depth = 0;
                var text = [];
                for (var i = 0; i < lines.length; i++) {
                        var line = lines[i];
                        var level = 0;
                        while (line.charAt(level) === '>') { level++; }
                        depth = Math.max(depth, level);
                        text.push(line.slice(level).replace(/^\s/, ''));
                }
                if (depth > 1) { quote.className += ' is-nested'; }
                inlineInto(quote, text.join('\n'), true);
                parent.appendChild(quote);
        }

        /** Fenced code block: header with language + copy button, LTR body. */
        function appendFence(parent, language, code) {
                var wrap = el('span', 'uniom-tk-fence');
                wrap.dir = 'ltr';
                var head = el('span', 'uniom-tk-fence-head');
                var name = el('span', 'uniom-tk-fence-lang');
                name.textContent = language || T('actCodeBlock', 'code');
                var copy = btn('uniom-tk-fence-copy', T('actCopyCode', 'Copy code'));
                copy.setAttribute('data-code', code);
                head.appendChild(name);
                head.appendChild(copy);
                var body = el('code', 'uniom-tk-fence-body');
                body.textContent = code;
                wrap.appendChild(head);
                wrap.appendChild(body);
                parent.appendChild(wrap);
        }

        /* ------------------------------------------------------------------ */
        /* Composer formatting: offset spans -> DOM                            */
        /* ------------------------------------------------------------------ */

        // Only these survive a stored/optimistic `format` list. Unknown types
        // are dropped, so a hostile value can never become an element.
        var SPAN_TYPES = {
                b: 'b', strong: 'b', bold: 'b',
                i: 'i', em: 'i', italic: 'i',
                u: 'u', underline: 'u',
                s: 's', strike: 's', del: 's',
                code: 'code', mono: 'code',
                spoiler: 'spoiler',
                a: 'a', link: 'a'
        };

        /**
         * Validate a stored/optimistic format list.
         *
         * @param {*} raw JSON string or array of { t, s, e, u? }.
         * @return {Array} Whitelisted spans clamped to nothing (offsets stay
         *                 unchecked here because the text length is known by
         *                 the caller).
         */
        function parseSpans(raw) {
                if (!raw) { return []; }
                if (typeof raw === 'string') {
                        try { raw = JSON.parse(raw); } catch (e) { return []; }
                }
                if (!Array.isArray(raw)) { return []; }
                var out = [];
                for (var i = 0; i < raw.length && out.length < 64; i++) {
                        var sp = raw[i];
                        if (!sp || typeof sp !== 'object') { continue; }
                        var key = String(sp.t || '').toLowerCase();
                        var type = SPAN_TYPES[key];
                        var start = Number(sp.s);
                        var end = Number(sp.e);
                        if (!type || !isFinite(start) || !isFinite(end)) { continue; }
                        start = Math.max(0, Math.floor(start));
                        end = Math.floor(end);
                        if (end <= start) { continue; }
                        var item = { t: type, s: start, e: end };
                        if (type === 'a') {
                                var href = safeHref(sp.u, 'url');
                                if (!href) { continue; }
                                item.u = href;
                        }
                        out.push(item);
                }
                return out;
        }

        /** Keep a boundary from splitting a surrogate pair. */
        function alignBoundary(src, at, start) {
                if (at <= 0 || at >= src.length) { return Math.max(0, Math.min(at, src.length)); }
                var code = src.charCodeAt(start ? at : at - 1);
                if (start) {
                        return (code >= 0xDC00 && code <= 0xDFFF) ? at - 1 : at;
                }
                return (code >= 0xD800 && code <= 0xDBFF) ? at + 1 : at;
        }

        function wrapSpan(tag, cls, inner) {
                var node = el(tag, cls);
                if (inner) { node.appendChild(inner); }
                return node;
        }

        /**
         * Render plain text + validated spans. Every run goes through the
         * same autolinker the text renderer uses, and only the tags below are
         * ever created — no HTML string is parsed.
         */
        function renderSpans(parent, src, spans) {
                var len = src.length;
                if (!len) { return; }
                var list = [];
                var bounds = [0, len];
                for (var i = 0; i < spans.length; i++) {
                        var start = alignBoundary(src, spans[i].s, true);
                        var end = alignBoundary(src, spans[i].e, false);
                        if (end <= start || start >= len) { continue; }
                        end = Math.min(end, len);
                        list.push({ t: spans[i].t, s: start, e: end, u: spans[i].u });
                        bounds.push(start, end);
                }
                if (!list.length) {
                        appendAutolinked(parent, src);
                        return;
                }
                bounds.sort(function (a, b) { return a - b; });

                for (var b = 0; b + 1 < bounds.length; b++) {
                        var from = bounds[b];
                        var to = bounds[b + 1];
                        if (to <= from) { continue; }
                        var types = {};
                        var href = '';
                        for (var j = 0; j < list.length; j++) {
                                if (list[j].s <= from && list[j].e >= to) {
                                        types[list[j].t] = true;
                                        if (list[j].t === 'a') { href = list[j].u; }
                                }
                        }

                        var chunk = src.slice(from, to);
                        var node;
                        if (types.code) {
                                node = el('code', 'uniom-tk-code');
                                node.dir = 'ltr';
                                node.tabIndex = 0;
                                node.setAttribute('role', 'button');
                                node.setAttribute('data-code', chunk);
                                node.setAttribute('aria-label', T('actCopyCode', 'Copy code'));
                                node.textContent = chunk;
                        } else {
                                node = document.createDocumentFragment();
                                appendAutolinked(node, chunk);
                        }

                        if (types.spoiler) {
                                var spoiler = wrapSpan('span', 'uniom-tk-spoiler', node);
                                spoiler.setAttribute('role', 'button');
                                spoiler.tabIndex = 0;
                                spoiler.setAttribute('aria-pressed', 'false');
                                spoiler.setAttribute('aria-label', T('actSpoilerHint', 'Hidden spoiler, click to reveal'));
                                node = spoiler;
                        }
                        if (types.s) { node = wrapSpan('s', '', node); }
                        if (types.u) { node = wrapSpan('u', '', node); }
                        if (types.i) { node = wrapSpan('em', '', node); }
                        if (types.b) { node = wrapSpan('strong', '', node); }
                        if (href) {
                                var a = el('a', 'uniom-tk-link');
                                a.href = href;
                                a.target = '_blank';
                                a.rel = 'noopener noreferrer';
                                a.appendChild(node);
                                node = a;
                        }
                        parent.appendChild(node);
                }
        }

        /**
         * Render a message body into `parent`.
         *
         * @param {Node}    parent   Bubble.
         * @param {string}  body     Raw text from the database.
         * @param {boolean} markdown Parse markdown-lite (incoming messages).
         * @param {Array}   spans    Composer formatting offsets, if any.
         */
        function renderBody(parent, body, markdown, spans) {
                var wrap = el('span', 'uniom-msg-text uniom-rich');
                wrap.setAttribute('dir', 'auto');
                if (spans && spans.length) {
                        renderSpans(wrap, String(body || ''), spans);
                        parent.appendChild(wrap);
                        return;
                }
                var src = String(body || '').replace(/\r\n?/g, '\n');
                var lines = src.split('\n');
                var run = [];
                var i = 0;

                function flushRun() {
                        if (!run.length) { return; }
                        inlineInto(wrap, run.join('\n'), markdown);
                        run = [];
                }

                while (i < lines.length) {
                        var line = lines[i];
                        var fence = markdown ? line.match(/^\s*```([A-Za-z0-9_+#.-]{0,20})\s*$/) : null;
                        if (fence) {
                                flushRun();
                                trimTrailingNewline(wrap);
                                var code = [];
                                i++;
                                while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) {
                                        code.push(lines[i]);
                                        i++;
                                }
                                if (i < lines.length) { i++; }
                                appendFence(wrap, fence[1], code.join('\n'));
                                continue;
                        }
                        if (markdown && /^\s*>/.test(line)) {
                                flushRun();
                                trimTrailingNewline(wrap);
                                var quoted = [];
                                while (i < lines.length && /^\s*>/.test(lines[i])) {
                                        quoted.push(lines[i].replace(/^\s+/, ''));
                                        i++;
                                }
                                appendQuote(wrap, quoted);
                                continue;
                        }
                        run.push(line);
                        i++;
                }
                flushRun();
                parent.appendChild(wrap);
        }

        function trimTrailingNewline(wrap) {
                var last = wrap.lastChild;
                if (last && last.nodeType === 3 && /\n$/.test(last.nodeValue)) {
                        last.nodeValue = last.nodeValue.replace(/\n$/, '');
                        if (!last.nodeValue) { wrap.removeChild(last); }
                }
        }

        /* ------------------------------------------------------------------ */
        /* Dialog (replaces confirm/alert for this module)                     */
        /* ------------------------------------------------------------------ */

        var dialogSeq = 0;

        /**
         * Modal confirm.
         *
         * @param {Object} opts { title, body, okLabel, cancelLabel, danger, extra }
         * @return {Promise<string|null>} Resolves with the chosen action id
         *         ('ok', 'extra' or null when cancelled).
         */
        function confirmDialog(opts) {
                opts = opts || {};
                var id = 'uniom-act-dialog-' + (++dialogSeq);
                var overlay = el('div', 'uniom-act-overlay');
                var box = el('div', 'uniom-act-dialog');
                box.setAttribute('role', 'dialog');
                box.setAttribute('aria-modal', 'true');
                box.id = id;

                var title = el('h3', 'uniom-act-dialog-title');
                title.textContent = opts.title || T('actConfirm', 'Are you sure?');

                var body = el('p', 'uniom-act-dialog-body');
                body.textContent = opts.body || '';

                var actions = el('div', 'uniom-act-dialog-actions');
                var cancel = btn('button uniom-act-dialog-cancel', opts.cancelLabel || T('cancel', 'Cancel'));
                var extra = null;
                if (opts.extra) {
                        extra = btn('button uniom-act-dialog-extra', opts.extra);
                }
                var ok = btn('button button-primary uniom-act-dialog-ok', opts.okLabel || T('actConfirmOk', 'Confirm'));
                if (opts.danger) { ok.className += ' is-danger'; }

                if (extra) { actions.appendChild(extra); }
                actions.appendChild(cancel);
                actions.appendChild(ok);
                box.appendChild(title);
                if (opts.body) { box.appendChild(body); }
                actions.setAttribute('data-actions', '1');
                box.appendChild(actions);
                overlay.appendChild(box);
                document.body.appendChild(overlay);

                var previous = document.activeElement;
                // Enter must never fire a destructive default: a danger dialog
                // opens on Cancel, a plain one on its primary action. The
                // secondary ("Delete for me") is never the initial focus.
                var initial = opts.danger ? cancel : ok;
                initial.focus();

                return new Promise(function (resolve) {
                        function done(value) {
                                document.removeEventListener('keydown', onKey, true);
                                overlay.remove();
                                if (previous && previous.focus) { previous.focus(); }
                                resolve(value);
                        }
                        function onKey(e) {
                                if (e.key === 'Escape') {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        done(null);
                                } else if (e.key === 'Tab') {
                                        // Keep focus inside the dialog.
                                        var focusables = [cancel, ok];
                                        if (extra) { focusables.unshift(extra); }
                                        var idx = focusables.indexOf(document.activeElement);
                                        if (e.shiftKey) {
                                                idx = idx <= 0 ? focusables.length - 1 : idx - 1;
                                        } else {
                                                idx = idx === focusables.length - 1 ? 0 : idx + 1;
                                        }
                                        e.preventDefault();
                                        focusables[idx].focus();
                                }
                        }
                        cancel.addEventListener('click', function () { done(null); });
                        ok.addEventListener('click', function () { done('ok'); });
                        if (extra) { extra.addEventListener('click', function () { done('extra'); }); }
                        overlay.addEventListener('mousedown', function (e) {
                                if (e.target === overlay) { done(null); }
                        });
                        document.addEventListener('keydown', onKey, true);
                });
        }

        /* ------------------------------------------------------------------ */
        /* Menu                                                                */
        /* ------------------------------------------------------------------ */

        var menu = {
                node: null,
                trigger: null,
                rowEl: null,
                items: [],
                openedAt: 0
        };

        var QUICK_REACTIONS = ['\uD83D\uDC4D', '\u2764\uFE0F', '\uD83D\uDD25', '\uD83D\uDE02', '\uD83D\uDC4F', '\uD83D\uDE22', '\uD83D\uDE4F'];

        function closeMenu(refocus) {
                if (!menu.node) { return false; }
                if (menu.node.parentNode) { menu.node.parentNode.removeChild(menu.node); }
                var trigger = menu.trigger;
                menu.node = null;
                menu.trigger = null;
                menu.rowEl = null;
                menu.items = [];
                if (refocus && trigger && document.body.contains(trigger)) {
                        try { trigger.focus(); } catch (e) {}
                }
                return true;
        }

        /**
         * Reactions are hidden entirely when the platform says no (ACT-15).
         *
         * Two independent gates: the read capability from `unium_inbox_states`
         * (refreshed on every poll) and a write failure latched for the
         * conversation, which a states poll must never clear.
         */
        function reactionsSupported() {
                if (CTX.state && CTX.state.reactionsWriteFailed) { return false; }
                return CTX.state ? CTX.state.reactionsSupported !== false : true;
        }

        /**
         * A "deleted for me" row. The flag lives in the states map because the
         * poll merge swaps the message object back to the server copy; the
         * row's own text is left untouched so the deletion stays local.
         */
        function isTombstone(row) {
                if (!row) { return false; }
                if (row.__tombstone) { return true; }
                var state = CTX.states()[String(row.id)];
                return !!(state && state.tombstone);
        }

        /** Item availability, computed per row and never cached across rows. */
        function availability(row) {
                var thread = CTX.thread() || {};
                var own = row && row.direction === 'out';
                var state = String((row && row.state) || 'sent');
                var mid = midOf(row);
                var pending = isPending(row);
                var text = String((row && row.text) || '');
                var type = String(thread.chat_type || '').toLowerCase();
                var platform = String(thread.platform || '').toLowerCase();
                var group = type === 'group' || type === 'supergroup' || type === 'channel';
                var info = CTX.chatInfo();
                var pin = info && info.pinned ? info.pinned : null;
                var pinned = !!(pin && Number(pin.message_id) === mid);
                var gone = isTombstone(row);

                return {
                        row: row,
                        mid: mid,
                        own: own,
                        pending: pending,
                        pinned: pinned,
                        deleted: gone,
                        // Bale answers every pin with PermissionDenied.
                        canPin: group && platform.indexOf('bale') === -1 && mid > 0 && !pending && !gone,
                        // A row hidden for this reader must not resurrect its
                        // body through the reply banner.
                        canReply: mid > 0 && !pending && !gone,
                        canEdit: own && state === 'sent' && mid > 0 && !pending && !!text && !gone,
                        canCopy: !!text && !gone,
                        canCopyLink: mid > 0 && !gone,
                        canForward: mid > 0 && !pending && !gone,
                        canSelect: !pending && !gone,
                        canDelete: mid > 0 && !pending && !gone
                };
        }

        function menuItem(topts, onPick) {
                var button = btn('uniom-msg-menu-item', '');
                button.setAttribute('role', 'menuitem');
                if (topts.act) { button.setAttribute('data-act', String(topts.act)); }
                button.tabIndex = -1;
                var label = el('span', 'uniom-msg-menu-label');
                label.textContent = topts.label;
                button.appendChild(label);
                if (topts.disabled) {
                        button.classList.add('is-disabled');
                        button.setAttribute('aria-disabled', 'true');
                        button.title = topts.why || '';
                        if (topts.why) {
                                button.setAttribute('aria-label', topts.label + ' — ' + topts.why);
                        }
                } else if (topts.danger) {
                        button.classList.add('is-danger');
                }
                button.addEventListener('click', function (e) {
                        e.preventDefault();
                        e.stopPropagation();
                        // A long-press that just opened the menu must not also
                        // activate the item under the finger.
                        if (menu.guarded && Date.now() - menu.openedAt < 500) { return; }
                        if (topts.disabled) {
                                if (topts.why) { CTX.toast(topts.why, 'info'); }
                                return;
                        }
                        closeMenu(true);
                        if (typeof onPick === 'function') { onPick(); }
                });
                return button;
        }

        /**
         * Open the message menu.
         *
         * @param {Element} rowEl  Row element.
         * @param {number}  x      Viewport x (pointer or trigger).
         * @param {number}  y      Viewport y.
         * @param {Object}  opts   { anchor: Element }
         */
        function openMenu(rowEl, x, y, opts) {
                opts = opts || {};
                var row = CTX.row(String(rowEl.getAttribute('data-key') || ''));
                if (!row) { return; }
                // A message deleted for this reader has nothing to act on: no
                // menu at all, so right-click and Shift+F10 cannot resurrect
                // the hidden body through Reply or Forward.
                if (isTombstone(row)) { return; }

                closeMenu(false);

                var caps = availability(row);
                var node = el('div', 'uniom-msg-menu');
                node.setAttribute('role', 'menu');
                node.setAttribute('aria-label', T('actMenu', 'Message actions'));
                var items = [];

                // Quick-reaction strip (hidden when the platform says no).
                if (reactionsSupported() && caps.mid > 0 && !caps.deleted && !caps.pending) {
                        var strip = el('div', 'uniom-msg-menu-react');
                        strip.setAttribute('role', 'group');
                        strip.setAttribute('aria-label', T('actReactStrip', 'React'));
                        $.each(QUICK_REACTIONS, function (i, emoji) {
                                var chip = btn('uniom-msg-react-btn', emoji);
                                chip.setAttribute('data-emoji', emoji);
                                chip.setAttribute('aria-label', fmt(T('actReactWith', 'React with %s'), emoji));
                                chip.addEventListener('click', function (e) {
                                        e.preventDefault();
                                        e.stopPropagation();
                                        if (menu.guarded && Date.now() - menu.openedAt < 500) { return; }
                                        closeMenu(true);
                                        toggleReaction(row, emoji);
                                });
                                strip.appendChild(chip);
                        });
                        node.appendChild(strip);
                        node.appendChild(el('div', 'uniom-msg-menu-sep'));
                }

                items.push(menuItem({
                        act: 'reply',
                        label: T('ctxReply', 'Reply'),
                        disabled: !caps.canReply,
                        why: caps.deleted ? T('actDeleted', 'This message was deleted') : T('actPending', 'Available once the message is sent')
                }, function () { startReply(row); }));

                items.push(menuItem({
                        act: 'edit',
                        label: T('ctxEdit', 'Edit'),
                        disabled: !caps.canEdit,
                        why: T('actEditUnavailable', 'Only your own sent text messages can be edited')
                }, function () { startEdit(row); }));

                items.push(menuItem({
                        act: 'copy',
                        label: T('ctxCopy', 'Copy text'),
                        disabled: !caps.canCopy,
                        why: T('actCopyUnavailable', 'There is no text to copy')
                }, function () { copyMessageText(row); }));

                items.push(menuItem({
                        act: 'link',
                        label: T('actCopyLink', 'Copy message link'),
                        disabled: !caps.canCopyLink,
                        why: T('actPending', 'Available once the message is sent')
                }, function () { copyMessageLink(row); }));

                items.push(menuItem({
                        act: 'pin',
                        label: caps.pinned ? T('ctxUnpin', 'Unpin') : T('ctxPin', 'Pin'),
                        disabled: !caps.canPin,
                        why: T('actPinUnavailable', 'Pinning works in groups and channels only')
                }, function () { togglePin(row, caps.pinned); }));

                items.push(menuItem({
                        act: 'forward',
                        label: T('ctxForward', 'Forward'),
                        disabled: !caps.canForward,
                        why: T('actPending', 'Available once the message is sent')
                }, function () { openForward([row]); }));

                items.push(menuItem({
                        act: 'select',
                        label: T('actSelect', 'Select'),
                        disabled: !caps.canSelect,
                        why: T('actPending', 'Available once the message is sent')
                }, function () { enterSelection(CTX.keyOf(row)); }));

                node.appendChild(items[0]);
                node.appendChild(items[1]);
                node.appendChild(items[2]);
                node.appendChild(items[3]);
                node.appendChild(items[4]);
                node.appendChild(items[5]);
                node.appendChild(items[6]);

                // Modules may contribute their own items after the built-ins.
                var extra = CTX.hooks.run('messageActions', { row: row });
                if (Array.isArray(extra) && extra.length) {
                        node.appendChild(el('div', 'uniom-msg-menu-sep'));
                        $.each(extra, function (i, spec) {
                                if (!spec || !spec.label) { return; }
                                var item = menuItem({ label: spec.label, danger: !!spec.danger, disabled: !!spec.disabled }, function () {
                                        if (typeof spec.onClick === 'function') { spec.onClick(); }
                                });
                                if (spec.className) { item.className += ' ' + spec.className; }
                                node.appendChild(item);
                                items.push(item);
                        });
                }

                node.appendChild(el('div', 'uniom-msg-menu-sep'));
                var del = menuItem({
                        act: 'delete',
                        label: T('ctxDelete', 'Delete'),
                        danger: true,
                        disabled: !caps.canDelete,
                        why: T('actDeleteUnavailable', 'This message cannot be deleted')
                }, function () { askDelete(row); });
                node.appendChild(del);
                items.push(del);

                document.body.appendChild(node);

                // Position: fixed, clamped, flipped above the anchor when the
                // menu would overflow the bottom of the viewport.
                var rect = node.getBoundingClientRect();
                var width = rect.width || 200;
                var height = rect.height || 200;
                var left = Number(x) || 0;
                var top = Number(y) || 0;
                var anchor = opts.anchor && document.body.contains(opts.anchor) ? opts.anchor.getBoundingClientRect() : null;
                if (anchor && (left === 0 && top === 0)) {
                        left = anchor.left;
                        top = anchor.top;
                }
                if (left + width > window.innerWidth - 8) {
                        left = Math.max(8, window.innerWidth - width - 8);
                }
                if (top + height > window.innerHeight - 8) {
                        top = Math.max(8, top - height);
                }
                node.style.left = Math.max(8, left) + 'px';
                node.style.top = Math.max(8, top) + 'px';

                menu.node = node;
                menu.trigger = opts.anchor || rowEl;
                menu.rowEl = rowEl;
                menu.items = items.filter(function (item) { return !item.classList.contains('is-disabled'); });
                menu.openedAt = Date.now();
                // A long-press is followed by a click at the same point: swallow
                // it so the item under the finger does not fire on release.
                menu.guarded = !!opts.tapGuard;

                var first = menu.items[0] || items[0];
                if (first) {
                        first.tabIndex = 0;
                        try { first.focus(); } catch (e) {}
                }
        }

        function menuKeydown(e) {
                if (!menu.node) { return; }
                // Roving focus skips disabled entries: they are visible (with a
                // reason) but not part of the keyboard ring.
                var items = menu.items;
                if (!items.length) { return; }
                var idx = items.indexOf(document.activeElement);
                if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === 'Home' || e.key === 'End') {
                        e.preventDefault();
                        e.stopPropagation();
                        var next;
                        if (e.key === 'Home') { next = 0; } else if (e.key === 'End') { next = items.length - 1; } else if (e.key === 'ArrowDown') { next = idx < 0 ? 0 : (idx + 1) % items.length; } else { next = idx <= 0 ? items.length - 1 : idx - 1; }
                        for (var i = 0; i < items.length; i++) { items[i].tabIndex = -1; }
                        items[next].tabIndex = 0;
                        items[next].focus();
                        return;
                }
                if (e.key === 'Tab') {
                        e.preventDefault();
                        closeMenu(true);
                }
        }

        /* ------------------------------------------------------------------ */
        /* Reply                                                               */
        /* ------------------------------------------------------------------ */

        function senderLabel(row) {
                if (!row) { return ''; }
                if (row.direction === 'out') { return T('you', 'You'); }
                return String(row.sender_name || row.sender_username || '');
        }

        function startReply(row) {
                if (!row) { return; }
                // A row hidden here must not leak its body through the banner.
                if (isTombstone(row)) {
                        CTX.toast(T('actDeleted', 'This message was deleted'), 'info');
                        return;
                }
                // Edit and reply are mutually exclusive.
                if (edit.on) { cancelEdit(); }
                var label = senderLabel(row);
                var snippet = String(row.text || '').replace(/\s+/g, ' ').slice(0, 110);
                CTX.setReply({
                        mid: midOf(row),
                        label: (label ? label + ': ' : '') + snippet
                });
                var ta = document.getElementById('uniom-inbox-text');
                if (ta) { ta.focus(); }
                CTX.announce(fmt(T('actReplying', 'Replying to %s'), label || ''));
        }

        function copyMessageText(row) {
                copyText(String((row && row.text) || '')).then(function (ok) {
                        CTX.toast(ok ? T('copied', 'Copied') : T('actCopyFailed', 'Could not copy to the clipboard'), ok ? 'ok' : 'bad');
                });
        }

        /**
         * There is no admin deep link in WordPress, so the stable identifier
         * pair is copied instead of inventing a URL scheme.
         */
        function copyMessageLink(row) {
                var thread = CTX.thread() || {};
                var line = '#' + midOf(row) + ' · ' + String(thread.chat_id || '');
                copyText(line).then(function (ok) {
                        CTX.toast(ok ? T('actLinkCopied', 'Message link copied to the clipboard') : T('actCopyFailed', 'Could not copy to the clipboard'), ok ? 'ok' : 'bad');
                });
        }

        function togglePin(row, pinned) {
                var thread = CTX.thread();
                if (!thread) { return; }
                CTX.post('unium_inbox_pin', {
                        credential_id: thread.credential_id,
                        chat_id: thread.chat_id,
                        message_id: midOf(row),
                        unpin: pinned ? 1 : 0
                }).done(function () {
                        CTX.toast(pinned ? T('actUnpinned', 'Unpinned') : T('actPinned', 'Pinned'), 'ok');
                }).fail(function (message) {
                        CTX.toast(String(message || T('failed', 'Request failed')), 'bad');
                });
        }

        var reveal = {
                running: false
        };

        /** Jump to a quoted message, loading older pages until it appears. */
        function revealMid(mid) {
                if (!mid) { return; }
                var found = null;
                var list = CTX.messages();
                for (var i = 0; i < list.length; i++) {
                        if (Number(list[i].message_id) === Number(mid)) { found = list[i]; break; }
                }
                if (found) {
                        CTX.flash(Number(found.id));
                        return;
                }
                if (reveal.running) { return; }
                var thread = CTX.thread();
                if (!thread || !CTX.hasMore()) {
                        CTX.toast(T('actQuoteMissing', 'The quoted message is not in this conversation'), 'bad');
                        return;
                }
                reveal.running = true;
                CTX.announce(T('actQuoteLoading', 'Loading the quoted message…'));

                var pages = 0;
                var step = function () {
                        if (CTX.thread() !== thread) { reveal.running = false; return; }
                        var rows = CTX.messages();
                        var first = rows[0];
                        if (!first || pages >= 20) {
                                reveal.running = false;
                                CTX.toast(T('actQuoteMissing', 'The quoted message is not in this conversation'), 'bad');
                                return;
                        }
                        var payload = {
                                credential_id: thread.credential_id,
                                chat_id: thread.chat_id,
                                before_id: Number(first.id) || 0
                        };
                        if (thread.topic_id !== null && thread.topic_id !== undefined) {
                                payload.thread_id = thread.topic_id;
                        }
                        CTX.post('unium_inbox_messages', payload).done(function (d) {
                                if (CTX.thread() !== thread) { reveal.running = false; return; }
                                CTX.hasMore(!!d.has_more);
                                pages++;
                                var added = CTX.prependRows(d.messages || []);
                                if (!added) {
                                        reveal.running = false;
                                        CTX.toast(T('actQuoteMissing', 'The quoted message is not in this conversation'), 'bad');
                                        return;
                                }
                                var hit = null;
                                var now = CTX.messages();
                                for (var j = 0; j < now.length; j++) {
                                        if (Number(now[j].message_id) === Number(mid)) { hit = now[j]; break; }
                                }
                                if (hit) {
                                        reveal.running = false;
                                        CTX.flash(Number(hit.id));
                                        return;
                                }
                                step();
                        }).fail(function (message) {
                                reveal.running = false;
                                CTX.toast(String(message || T('failed', 'Request failed')), 'bad');
                        });
                };
                step();
        }

        /* ------------------------------------------------------------------ */
        /* Edit                                                                */
        /* ------------------------------------------------------------------ */

        var edit = {
                on: false,
                key: '',
                mid: 0,
                original: '',
                draft: ''
        };

        function composer() {
                return document.getElementById('uniom-inbox-text');
        }

        function sendButton() {
                return document.getElementById('uniom-inbox-send');
        }

        function startEdit(row) {
                var caps = availability(row);
                if (!caps.canEdit) {
                        CTX.toast(T('actEditUnavailable', 'Only your own sent text messages can be edited'), 'bad');
                        return;
                }
                var ta = composer();
                if (!ta) { return; }
                if (edit.on) { cancelEdit(); }
                // Reply and edit are mutually exclusive.
                if (CTX.replyTarget()) { CTX.clearReply(); }

                edit.on = true;
                edit.key = CTX.keyOf(row);
                edit.mid = midOf(row);
                edit.original = String(row.text || '');
                edit.draft = String(ta.value || '');

                ta.value = edit.original;
                $(ta).trigger('input');
                ta.focus();
                try {
                        var end = ta.value.length;
                        ta.setSelectionRange(end, end);
                } catch (e) {}

                var send = sendButton();
                if (send) { send.classList.add('is-check'); }

                ensureBanner();
                renderEditBanner();
                CTX.announce(T('actEditing', 'Editing message'));
        }

        function cancelEdit() {
                if (!edit.on) { return; }
                var ta = composer();
                if (ta) {
                        ta.value = edit.draft;
                        $(ta).trigger('input');
                }
                edit.on = false;
                edit.key = '';
                edit.mid = 0;
                edit.original = '';
                edit.draft = '';
                var send = sendButton();
                if (send) { send.classList.remove('is-check'); }
                renderEditBanner();
        }

        function saveEdit() {
                if (!edit.on) { return; }
                var ta = composer();
                if (!ta) { return; }
                var value = String(ta.value || '');
                // Unchanged text cancels silently.
                if ($.trim(value) === $.trim(edit.original) || !$.trim(value)) {
                        cancelEdit();
                        return;
                }
                var thread = CTX.thread();
                if (!thread) { return; }
                var send = sendButton();
                if (send) { send.disabled = true; }
                var key = edit.key;
                var mid = edit.mid;
                var text = $.trim(value);

                CTX.post('unium_inbox_edit', {
                        credential_id: thread.credential_id,
                        chat_id: thread.chat_id,
                        message_id: mid,
                        text: text
                }).done(function () {
                        var row = CTX.row(key);
                        if (row) {
                                row.text = text;
                                // The editor is plain text: offsets from the
                                // composer no longer describe this body.
                                row.format = null;
                                row.edit_count = (Number(row.edit_count) || 0) + 1;
                                CTX.setState(Number(row.id), { edited: true });
                                CTX.refresh();
                        }
                        var draft = edit.draft;
                        edit.on = false;
                        edit.key = '';
                        edit.mid = 0;
                        edit.original = '';
                        edit.draft = '';
                        var box = sendButton();
                        if (box) { box.classList.remove('is-check'); }
                        // Hand the composer back in the state the reader left it.
                        var area = composer();
                        if (area) {
                                area.value = draft || '';
                                $(area).trigger('input');
                        }
                        renderEditBanner();
                        CTX.toast(T('actEditSaved', 'Message updated'), 'ok');
                        CTX.announce(T('actEditSaved', 'Message updated'));
                }).fail(function (message) {
                        CTX.toast(String(message || T('failed', 'Request failed')), 'bad');
                }).always(function () {
                        var box = sendButton();
                        if (box) { box.disabled = false; }
                });
        }

        /* ------------------------------------------------------------------ */
        /* Delete                                                              */
        /* ------------------------------------------------------------------ */

        function askDelete(row) {
                var caps = availability(row);
                if (!caps.canDelete) { return; }
                var own = row.direction === 'out';

                if (!own) {
                        return confirmDialog({
                                title: T('actDeleteTitle', 'Delete message'),
                                body: T('actDeleteIncoming', 'Remove this message from the conversation? It stays on the messenger for everyone else.'),
                                okLabel: T('actRemoveHere', 'Remove from this conversation'),
                                danger: true
                        }).then(function (choice) {
                                if (choice === 'ok') { tombstone(row); }
                        });
                }

                return confirmDialog({
                        title: T('actDeleteTitle', 'Delete message'),
                        body: T('confirmDeleteMsg', 'Delete this message for everyone?'),
                        okLabel: T('actDeleteEveryone', 'Delete for everyone'),
                        extra: T('actDeleteMe', 'Delete for me'),
                        danger: true
                }).then(function (choice) {
                        if (choice === 'ok') { deleteForEveryone(row); }
                        if (choice === 'extra') { tombstone(row); }
                });
        }

        function deleteForEveryone(row) {
                var thread = CTX.thread();
                if (!thread) { return; }
                var mid = midOf(row);
                if (!mid) { return; }
                CTX.post('unium_inbox_delete', {
                        credential_id: thread.credential_id,
                        chat_id: thread.chat_id,
                        message_id: mid
                }).done(function () {
                        CTX.removeRows([CTX.keyOf(row)]);
                        CTX.toast(T('actDeletedForAll', 'Message deleted for everyone'), 'ok');
                        CTX.announce(T('actDeletedForAll', 'Message deleted for everyone'));
                }).fail(function (message) {
                        CTX.toast(String(message || T('actDeleteFail', 'Could not delete the message')), 'bad');
                });
        }

        /**
         * Local-only removal: a tombstone stays in the thread.
         *
         * The flag lives in the states map, not on the row object: the poll
         * merge replaces `st.msgs[i]` with the server copy, and a local field
         * would vanish with it (the message would come back on the next tick).
         * Only the flag is written — reactions, the edit marker and the body
         * stay as they were, so the deletion remains a view concern that can be
         * undone, and the server keeps owning its own fields.
         */
        function tombstone(row) {
                if (!row) { return; }
                row.__tombstone = true;
                CTX.setState(Number(row.id), { tombstone: true });
                // Force the row through buildRow so decorateRow repaints it.
                CTX.rebuild(CTX.keyOf(row));
                // Let a module persist the choice (the list module stores it as
                // a per-user hidden row, so it survives a reload).
                CTX.hooks.run('messageHidden', { row: row });
                CTX.announce(T('actDeleted', 'This message was deleted'));
        }

        /* ------------------------------------------------------------------ */
        /* Selection mode                                                      */
        /* ------------------------------------------------------------------ */

        var sel = {
                on: false,
                keys: {}
        };

        function selectedKeys() {
                return Object.keys(sel.keys);
        }

        function selectedCount() {
                return selectedKeys().length;
        }

        function enterSelection(key) {
                sel.on = true;
                sel.keys = {};
                if (key) { sel.keys[String(key)] = true; }
                syncSelectionUi();
        }

        function exitSelection() {
                if (!sel.on) { return; }
                sel.on = false;
                sel.keys = {};
                syncSelectionUi();
        }

        function toggleSelection(key, rowEl) {
                key = String(key || '');
                if (!key) { return; }
                if (sel.keys[key]) {
                        delete sel.keys[key];
                } else {
                        sel.keys[key] = true;
                }
                if (!selectedCount()) {
                        exitSelection();
                        return;
                }
                applySelectionToRow(rowEl);
                renderSelectBar();
                CTX.announce(fmt(T('actSelected', '%d selected'), selectedCount()));
        }

        function applySelectionToRow(rowEl) {
                if (!rowEl) { return; }
                var key = String(rowEl.getAttribute('data-key') || '');
                var picked = !!sel.keys[key];
                rowEl.classList.toggle('is-selected', picked);
                if (sel.on) {
                        rowEl.setAttribute('role', 'checkbox');
                        rowEl.setAttribute('aria-checked', picked ? 'true' : 'false');
                } else {
                        rowEl.setAttribute('role', 'group');
                        rowEl.removeAttribute('aria-checked');
                }
                var box = rowEl.querySelector('.uniom-row-check');
                if (box) { box.setAttribute('aria-hidden', 'true'); }
        }

        function syncSelectionUi() {
                var view = document.getElementById('uniom-thread-view');
                if (view) { view.classList.toggle('is-selecting', sel.on); }
                var rows = document.querySelectorAll('#uniom-inbox-msgs .uniom-msg-row');
                for (var i = 0; i < rows.length; i++) { applySelectionToRow(rows[i]); }
                if (sel.on) {
                        renderSelectBar();
                } else {
                        removeSelectBar();
                }
        }

        /* ------------------------------------------------------------------ */
        /* Forward                                                             */
        /* ------------------------------------------------------------------ */

        /** Targets known to the inbox: the thread list of the same account. */
        function forwardTargets() {
                var thread = CTX.thread() || {};
                var seen = {};
                var out = [];
                $('#uniom-threads [data-chat]').each(function () {
                        var $b = $(this);
                        var chat = String($b.attr('data-chat') || '');
                        var credential = parseInt($b.attr('data-credential'), 10) || 0;
                        if (!chat || chat === String(thread.chat_id)) { return; }
                        if (credential !== (parseInt(thread.credential_id, 10) || 0)) { return; }
                        if (seen[chat]) { return; }
                        seen[chat] = true;
                        out.push({
                                chat: chat,
                                title: String($b.find('.uniom-thread-title').text() || chat)
                        });
                });
                return out;
        }

        function openForward(rows) {
                var list = $.grep(rows || [], function (row) { return midOf(row) > 0 && !row.__pending; });
                if (!list.length) {
                        CTX.toast(T('actForwardNone', 'Pick at least one chat'), 'bad');
                        return;
                }
                var thread = CTX.thread();
                if (!thread) { return; }

                var targets = forwardTargets();
                var picked = [];
                var overlay = el('div', 'uniom-act-overlay');
                var box = el('div', 'uniom-act-forward');
                box.setAttribute('role', 'dialog');
                box.setAttribute('aria-modal', 'true');
                box.setAttribute('aria-label', T('forwardTo', 'Forward to…'));

                var head = el('h3', 'uniom-act-dialog-title');
                head.textContent = T('forwardTo', 'Forward to…');

                var search = el('input', 'uniom-input uniom-act-forward-search');
                search.type = 'search';
                search.setAttribute('placeholder', T('searchChats', 'Search chats…'));

                var chips = el('div', 'uniom-act-chips');
                chips.setAttribute('aria-live', 'polite');

                var listBox = el('div', 'uniom-act-forward-list');
                listBox.setAttribute('role', 'listbox');
                listBox.setAttribute('aria-multiselectable', 'true');

                var comment = el('textarea', 'uniom-input uniom-act-forward-comment');
                comment.rows = 2;
                comment.setAttribute('placeholder', T('actForwardComment', 'Add a comment (sent as a separate message)'));

                var hint = el('p', 'uniom-act-forward-hint');
                hint.textContent = T('actForwardCommentHint', 'The messenger cannot caption a forward, so the comment follows as its own message.');

                var status = el('p', 'uniom-act-forward-status');
                status.setAttribute('role', 'status');

                var actions = el('div', 'uniom-act-dialog-actions');
                var cancel = btn('button uniom-act-dialog-cancel', T('cancel', 'Cancel'));
                var go = btn('button button-primary uniom-act-forward-go', T('actForwardGo', 'Forward'));
                actions.appendChild(cancel);
                actions.appendChild(go);

                box.appendChild(head);
                box.appendChild(search);
                box.appendChild(chips);
                box.appendChild(listBox);
                box.appendChild(comment);
                box.appendChild(hint);
                box.appendChild(status);
                box.appendChild(actions);
                overlay.appendChild(box);
                document.body.appendChild(overlay);
                var previous = document.activeElement;
                search.focus();

                function renderChips() {
                        chips.textContent = '';
                        $.each(picked, function (i, target) {
                                var chip = el('span', 'uniom-act-chip');
                                var label = el('span', 'uniom-act-chip-label');
                                label.textContent = target.title;
                                var x = btn('uniom-act-chip-x', '\u00d7');
                                x.setAttribute('aria-label', T('actRemoveTarget', 'Remove') + ' ' + target.title);
                                x.addEventListener('click', function (e) {
                                        e.preventDefault();
                                        picked = $.grep(picked, function (t) { return t.chat !== target.chat; });
                                        renderChips();
                                        renderList();
                                });
                                chip.appendChild(label);
                                chip.appendChild(x);
                                chips.appendChild(chip);
                        });
                }

                function renderList() {
                        var term = $.trim(String(search.value || '')).toLowerCase();
                        listBox.textContent = '';
                        var shown = 0;
                        $.each(targets, function (i, target) {
                                if (term) {
                                        var hay = (target.title + ' ' + target.chat).toLowerCase();
                                        if (hay.indexOf(term) === -1) { return; }
                                }
                                shown++;
                                var active = !!$.grep(picked, function (t) { return t.chat === target.chat; }).length;
                                var option = btn('uniom-act-forward-target', '');
                                option.setAttribute('role', 'option');
                                option.setAttribute('aria-selected', active ? 'true' : 'false');
                                option.classList.toggle('is-picked', active);
                                var name = el('span', 'uniom-act-forward-name');
                                name.textContent = target.title;
                                var id = el('span', 'uniom-act-forward-id');
                                id.textContent = target.chat;
                                option.appendChild(name);
                                option.appendChild(id);
                                option.addEventListener('click', function (e) {
                                        e.preventDefault();
                                        if (active) {
                                                picked = $.grep(picked, function (t) { return t.chat !== target.chat; });
                                        } else {
                                                picked.push(target);
                                        }
                                        renderChips();
                                        renderList();
                                });
                                listBox.appendChild(option);
                        });
                        if (!shown) {
                                var empty = el('p', 'uniom-hint');
                                empty.textContent = targets.length ? T('noResults', 'No matches.') : T('noOtherChats', 'Open another chat of this account first, then try again.');
                                listBox.appendChild(empty);
                        }
                }

                search.addEventListener('input', renderList);
                renderChips();
                renderList();

                function close() {
                        overlay.remove();
                        document.removeEventListener('keydown', onKey, true);
                        if (previous && previous.focus) { previous.focus(); }
                }

                function onKey(e) {
                        if (e.key === 'Escape') {
                                e.preventDefault();
                                e.stopPropagation();
                                close();
                        }
                }
                document.addEventListener('keydown', onKey, true);
                cancel.addEventListener('click', close);
                overlay.addEventListener('mousedown', function (e) {
                        if (e.target === overlay) { close(); }
                });

                go.addEventListener('click', function () {
                        if (!picked.length) {
                                status.textContent = T('actForwardPick', 'Pick at least one chat');
                                status.className = 'uniom-act-forward-status is-bad';
                                return;
                        }
                        go.disabled = true;
                        cancel.disabled = true;
                        var note = $.trim(String(comment.value || ''));
                        var jobs = [];
                        $.each(list, function (i, row) {
                                $.each(picked, function (j, target) {
                                        jobs.push({ row: row, target: target });
                                });
                        });
                        var failed = [];
                        var succeeded = [];
                        var done = 0;
                        status.className = 'uniom-act-forward-status';
                        status.textContent = fmt(fmt(T('actForwardProgress', 'Forwarding %d/%d…'), 1), jobs.length);

                        var step = function (index) {
                                if (index >= jobs.length) {
                                        finish();
                                        return;
                                }
                                var job = jobs[index];
                                status.textContent = fmt(fmt(T('actForwardProgress', 'Forwarding %d/%d…'), index + 1), jobs.length);
                                CTX.post('unium_inbox_forward', {
                                        credential_id: thread.credential_id,
                                        chat_id: thread.chat_id,
                                        to_chat_id: job.target.chat,
                                        message_id: midOf(job.row)
                                }).done(function () {
                                        done++;
                                        succeeded.push(job.target);
                                        step(index + 1);
                                }).fail(function (message) {
                                        failed.push({ target: job.target, message: String(message || '') });
                                        step(index + 1);
                                });
                        };

                        var finish = function () {
                                go.disabled = false;
                                cancel.disabled = false;
                                // The comment belongs to the last chat that actually
                                // received the forward, never to a failed target.
                                var last = succeeded.length ? succeeded[succeeded.length - 1] : null;

                                var report = function (commentError) {
                                        var parts = [];
                                        if (done > 0) {
                                                parts.push(fmt(T('actForwardDone', 'Forwarded to %d chat(s)'), done));
                                        }
                                        if (failed.length) {
                                                var names = $.map(failed, function (f) { return f.target.title; }).join('، ');
                                                parts.push(fmt(T('actForwardFailed', 'Could not forward to %s'), names));
                                        }
                                        if (commentError) {
                                                parts.push(T('actForwardCommentFail', 'The comment was not sent') + ': ' + commentError);
                                        }
                                        var message = parts.join(' — ');
                                        if (!failed.length && !commentError) {
                                                CTX.toast(message, 'ok');
                                                CTX.announce(message);
                                                close();
                                                return;
                                        }
                                        status.className = 'uniom-act-forward-status is-bad';
                                        status.textContent = message;
                                        CTX.toast(message, 'bad');
                                };

                                if (!note) {
                                        report('');
                                        return;
                                }
                                if (!last) {
                                        // Nothing arrived, so the comment has no home.
                                        report(T('actForwardCommentNoTarget', 'no chat accepted the forward'));
                                        return;
                                }
                                CTX.post('unium_inbox_reply', {
                                        credential_id: thread.credential_id,
                                        chat_id: last.chat,
                                        text: note
                                }).done(function () {
                                        report('');
                                }).fail(function (message) {
                                        report(String(message || T('failed', 'Request failed')));
                                });
                        };

                        step(0);
                });
        }

        /* ------------------------------------------------------------------ */
        /* Reactions                                                           */
        /* ------------------------------------------------------------------ */

        /** Signature of one conversation, for "am I still looking at it?" checks. */
        function threadSig(thread) {
                if (!thread) { return ''; }
                return String(thread.credential_id) + '|' + String(thread.chat_id);
        }

        /** Toggle one emoji on a message, optimistically, with rollback. */
        function toggleReaction(row, emoji) {
                var thread = CTX.thread();
                if (!thread || !row) { return; }
                var mid = midOf(row);
                if (!mid) { return; }
                if (!reactionsSupported()) {
                        CTX.toast(T('actReactUnsupported', 'This platform does not support reactions'), 'info');
                        return;
                }
                // A slow answer may land after the reader moved on: remember which
                // conversation this click belonged to.
                var sig = threadSig(thread);

                var before = reactionsOf(row).map(function (entry) { return entry; });
                var has = false;
                var next = [];
                $.each(before, function (i, entry) {
                        var value = reactionEmoji(entry);
                        if (value === emoji) {
                                has = true;
                                var count = reactionCount(entry) - 1;
                                if (count > 0) {
                                        next.push({ emoji: emoji, count: count, me: false });
                                }
                                return;
                        }
                        next.push(entry);
                });
                if (!has) {
                        next.push({ emoji: emoji, count: 1, me: true });
                }

                // Optimistic: the patcher repaints the pills of this row only.
                CTX.setState(Number(row.id), { reactions: next });
                CTX.refresh();

                CTX.post('unium_inbox_react', {
                        credential_id: thread.credential_id,
                        chat_id: thread.chat_id,
                        message_id: mid,
                        emoji: has ? '' : emoji
                }).done(function (d) {
                        if (threadSig(CTX.thread()) !== sig) { return; }
                        var list = d && d.reactions;
                        if (Array.isArray(list)) {
                                CTX.setState(Number(row.id), { reactions: list });
                                if (d.row) {
                                        row.reactions = d.row.reactions;
                                }
                                CTX.refresh();
                        }
                        if (CTX.state && CTX.state.reactionsSupported === null) {
                                CTX.state.reactionsSupported = true;
                        }
                }).fail(function (message) {
                        // Roll back only in the conversation the click came from;
                        // after a switch the row id means a different message.
                        if (threadSig(CTX.thread()) !== sig) { return; }
                        CTX.setState(Number(row.id), { reactions: before });
                        CTX.refresh();
                        var text = String(message || T('actReactFail', 'The reaction did not go through'));
                        // The gateway advertises read support but not the write:
                        // stop offering the strip instead of failing every click.
                        if (/http 404|not implemented|unsupported/i.test(text)) {
                                markReactionsUnsupported();
                        }
                        CTX.toast(text, 'bad');
                });
        }

        /**
         * Latch a write-capability failure for this conversation.
         *
         * `state.reactionsSupported` is the *read* capability and is recomputed
         * on every states poll, so it cannot hold this. `reactionsWriteFailed`
         * is only cleared when the reader opens another chat.
         */
        function markReactionsUnsupported() {
                if (CTX.state) { CTX.state.reactionsWriteFailed = true; }
                var chips = document.querySelectorAll('#uniom-inbox-msgs .uniom-react-chip');
                for (var i = 0; i < chips.length; i++) {
                        chips[i].removeAttribute('role');
                        chips[i].removeAttribute('tabindex');
                        chips[i].removeAttribute('aria-label');
                }
        }

        /* ------------------------------------------------------------------ */
        /* Banners and bars (re-installed after every thread render)           */
        /* ------------------------------------------------------------------ */

        function viewRoot() {
                return document.getElementById('uniom-thread-view');
        }

        function composerRow() {
                var view = viewRoot();
                if (!view) { return null; }
                return view.querySelector('.uniom-inbox-reply-row');
        }

        function ensureBanner() {
                var view = viewRoot();
                if (!view) { return null; }
                var row = composerRow();
                if (!row) { return null; }
                var banner = document.getElementById('uniom-act-edit');
                if (banner && view.contains(banner)) { return banner; }
                banner = el('div', 'uniom-act-edit');
                banner.id = 'uniom-act-edit';
                banner.setAttribute('role', 'status');
                banner.hidden = true;
                row.parentNode.insertBefore(banner, row);
                return banner;
        }

        function renderEditBanner() {
                var banner = ensureBanner();
                if (!banner) { return; }
                banner.textContent = '';
                if (!edit.on) {
                        banner.hidden = true;
                        return;
                }
                banner.hidden = false;
                var key = el('span', 'uniom-act-edit-k');
                key.textContent = T('actEditing', 'Editing message');
                var preview = el('span', 'uniom-act-edit-v');
                preview.textContent = String(edit.original || '').replace(/\s+/g, ' ').slice(0, 140);
                var hint = el('span', 'uniom-act-edit-hint');
                hint.textContent = T('actEditingHint', 'Enter saves, Esc cancels');
                var x = btn('uniom-act-banner-x', '\u00d7');
                x.setAttribute('aria-label', T('cancel', 'Cancel'));
                x.addEventListener('click', function (e) {
                        e.preventDefault();
                        cancelEdit();
                        var ta = composer();
                        if (ta) { ta.focus(); }
                });
                banner.appendChild(key);
                banner.appendChild(preview);
                banner.appendChild(hint);
                banner.appendChild(x);
        }

        function removeSelectBar() {
                var bar = document.getElementById('uniom-act-selectbar');
                if (bar && bar.parentNode) { bar.parentNode.removeChild(bar); }
                var view = viewRoot();
                if (view) { view.classList.remove('is-selecting'); }
        }

        function renderSelectBar() {
                var view = viewRoot();
                var row = composerRow();
                if (!view || !row || !sel.on) { return; }
                var bar = document.getElementById('uniom-act-selectbar');
                if (!bar || !view.contains(bar)) {
                        bar = el('div', 'uniom-act-selectbar');
                        bar.id = 'uniom-act-selectbar';
                        bar.setAttribute('role', 'toolbar');
                        bar.setAttribute('aria-label', T('actSelectBar', 'Selected messages'));
                        row.parentNode.insertBefore(bar, row);
                }
                bar.textContent = '';
                var count = el('span', 'uniom-act-count');
                var n = selectedCount();
                count.textContent = n === 1
                        ? T('actSelectedOne', '1 selected')
                        : fmt(T('actSelected', '%d selected'), n);
                var forward = btn('button uniom-act-bar-btn', T('ctxForward', 'Forward'));
                forward.addEventListener('click', function (e) {
                        e.preventDefault();
                        var rows = [];
                        $.each(selectedKeys(), function (i, key) {
                                var row2 = CTX.row(key);
                                if (row2) { rows.push(row2); }
                        });
                        openForward(rows);
                });
                var del = btn('button uniom-act-bar-btn is-danger', T('ctxDelete', 'Delete'));
                del.addEventListener('click', function (e) {
                        e.preventDefault();
                        bulkDelete();
                });
                var x = btn('uniom-act-banner-x', '\u00d7');
                x.setAttribute('aria-label', T('actExitSelect', 'Exit selection'));
                x.addEventListener('click', function (e) {
                        e.preventDefault();
                        exitSelection();
                });
                bar.appendChild(count);
                bar.appendChild(forward);
                bar.appendChild(del);
                bar.appendChild(x);
                view.classList.add('is-selecting');
        }

        function bulkDelete() {
                var rows = [];
                $.each(selectedKeys(), function (i, key) {
                        var row = CTX.row(key);
                        if (row) { rows.push(row); }
                });
                if (!rows.length) {
                        CTX.toast(T('actSelectEmpty', 'Select at least one message'), 'bad');
                        return;
                }

                var own = $.grep(rows, function (row) { return row.direction === 'out' && midOf(row) > 0; }).length;
                // Same two modes as the single-message dialog: "for everyone"
                // only reaches the messenger for the reader's own messages, so
                // say that instead of deleting silently.
                var modes = own ? {
                        okLabel: T('actDeleteEveryone', 'Delete for everyone'),
                        extra: T('actDeleteMe', 'Delete for me')
                } : {
                        okLabel: T('actRemoveHere', 'Remove from this conversation')
                };

                var ones = rows.length === 1;
                confirmDialog({
                        title: T('ctxDelete', 'Delete'),
                        body: own
                                ? (ones
                                        ? T('actBulkConfirmOne', 'Delete this message? Your own messages are removed for everyone on the messenger; messages you received are only removed here.')
                                        : fmt(T('actBulkConfirm', 'Delete %d messages? Your own messages are removed for everyone on the messenger; messages you received are only removed here.'), rows.length))
                                : (ones
                                        ? T('actBulkConfirmLocalOne', 'Remove this message from this conversation? It stays on the messenger for everyone else.')
                                        : fmt(T('actBulkConfirmLocal', 'Remove %d messages from this conversation? They stay on the messenger for everyone else.'), rows.length)),
                        okLabel: modes.okLabel,
                        extra: modes.extra,
                        danger: true
                }).then(function (choice) {
                        if (choice !== 'ok' && choice !== 'extra') { return; }
                        // "For me" (extra) tombstones everything; "for everyone"
                        // (ok) still tombstones the incoming rows, which have no
                        // remote delete on this API.
                        var localOnly = choice === 'extra';
                        var thread = CTX.thread();
                        if (!thread) { return; }
                        var failed = 0;
                        var done = 0;
                        var index = 0;
                        var step = function () {
                                if (index >= rows.length) {
                                        exitSelection();
                                        var message;
                                        if (failed) {
                                                message = fmt(fmt(T('actBulkPartial', '%d of %d messages deleted'), done), rows.length);
                                        } else if (done === 1) {
                                                message = T('actBulkDoneOne', '1 message deleted');
                                        } else {
                                                message = fmt(T('actBulkDone', '%d messages deleted'), done);
                                        }
                                        CTX.toast(message, failed ? 'bad' : 'ok');
                                        CTX.announce(message);
                                        return;
                                }
                                var row = rows[index++];
                                if (localOnly || midOf(row) <= 0 || row.direction !== 'out') {
                                        tombstone(row);
                                        done++;
                                        step();
                                        return;
                                }
                                CTX.post('unium_inbox_delete', {
                                        credential_id: thread.credential_id,
                                        chat_id: thread.chat_id,
                                        message_id: midOf(row)
                                }).done(function () {
                                        CTX.removeRows([CTX.keyOf(row)]);
                                        done++;
                                        step();
                                }).fail(function () {
                                        failed++;
                                        step();
                                });
                        };
                        step();
                });
        }

        /* ------------------------------------------------------------------ */
        /* Per-row decoration (kebab, quote, pills, selection box, tombstone)  */
        /* ------------------------------------------------------------------ */

        function rowLabel(row) {
                var who = senderLabel(row) || T('actSomeone', 'Message');
                if (isTombstone(row)) { return who + ': ' + T('actDeleted', 'This message was deleted'); }
                var snippet = String((row && row.text) || '').replace(/\s+/g, ' ').slice(0, 60);
                return snippet ? who + ': ' + snippet : who;
        }

        function decorateRow(payload) {
                var row = payload && payload.row;
                var rowEl = payload && payload.el;
                if (!row || !rowEl || rowEl.nodeType !== 1) { return; }

                // A conversation switch clears the latched reaction-write failure;
                // decorateRow is the one place every rendered row goes through.
                resetWriteLatchOnThreadChange();

                var gone = isTombstone(row);

                rowEl.setAttribute('tabindex', '0');
                rowEl.setAttribute('aria-label', rowLabel(row));
                rowEl.classList.toggle('is-tombstone', gone);
                if (sel.on && !gone) {
                        rowEl.setAttribute('role', 'checkbox');
                        rowEl.setAttribute('aria-checked', sel.keys[CTX.keyOf(row)] ? 'true' : 'false');
                } else {
                        rowEl.setAttribute('role', 'group');
                        rowEl.removeAttribute('aria-checked');
                }
                rowEl.classList.toggle('is-selected', !!sel.keys[CTX.keyOf(row)] && sel.on);

                var bubble = rowEl.querySelector('.uniom-msg');

                // Deleted-for-me tombstone replaces the body (the row keeps its
                // text; CSS hides the body while the flag is set). The span is
                // removed again if the row stops being gone, so a stale marker
                // can never sit next to a full body.
                var stoneEl = bubble ? bubble.querySelector('.uniom-msg-tombstone') : null;
                if (gone) {
                        if (bubble && !stoneEl) {
                                stoneEl = el('span', 'uniom-msg-tombstone');
                                stoneEl.textContent = T('actDeleted', 'This message was deleted');
                                bubble.insertBefore(stoneEl, bubble.firstChild);
                        }
                        var oldQuote = bubble ? bubble.querySelector('.uniom-msg-quote') : null;
                        if (oldQuote) { oldQuote.remove(); }
                        var kebabEl = rowEl.querySelector('.uniom-msg-kebab');
                        if (kebabEl) { kebabEl.remove(); }
                } else if (stoneEl) {
                        stoneEl.remove();
                }

                // Quoted block: clickable, keyboard reachable.
                var quote = bubble ? bubble.querySelector('.uniom-msg-quote') : null;
                if (quote && !quote.hasAttribute('data-mid') && Number(row.reply_mid) > 0) {
                        quote.setAttribute('data-mid', String(Number(row.reply_mid)));
                        quote.setAttribute('role', 'button');
                        quote.tabIndex = 0;
                        quote.title = T('actQuoteJump', 'Go to the quoted message');
                }

                // Reaction pills become toggles when the platform allows it.
                var chips = rowEl.querySelectorAll('.uniom-msg-reactions .uniom-react-chip');
                for (var i = 0; i < chips.length; i++) {
                        var chip = chips[i];
                        if (chip.getAttribute('data-decorated') === '1') { continue; }
                        chip.setAttribute('data-decorated', '1');
                        var pillEmoji = String(chip.textContent || '').trim().split(/\s+/)[0];
                        chip.setAttribute('data-emoji', pillEmoji);
                        if (reactionsSupported()) {
                                chip.setAttribute('role', 'button');
                                chip.tabIndex = 0;
                                chip.setAttribute('aria-label', fmt(T('actReactToggle', 'Toggle the %s reaction'), pillEmoji));
                        }
                }

                // Kebab + selection box, once.
                if (bubble && !rowEl.querySelector('.uniom-msg-kebab') && !gone) {
                        var kebab = btn('uniom-msg-kebab');
                        kebab.setAttribute('aria-haspopup', 'menu');
                        kebab.setAttribute('aria-label', T('actMenu', 'Message actions'));
                        kebab.tabIndex = -1;
                        var glyph = el('span', 'uniom-msg-kebab-dots');
                        glyph.setAttribute('aria-hidden', 'true');
                        kebab.appendChild(glyph);
                        bubble.appendChild(kebab);
                }
                if (!rowEl.querySelector('.uniom-row-check') && !gone) {
                        var check = el('span', 'uniom-row-check');
                        check.setAttribute('aria-hidden', 'true');
                        rowEl.appendChild(check);
                }
        }

        /**
         * The write-capability failure is latched per conversation: a states
         * poll may recompute the read capability, but it must not bring the
         * strip back on the same chat. Any rendered row is a cheap place to
         * notice that the reader moved.
         */
        var latchThread = null;

        function resetWriteLatchOnThreadChange() {
                var sig = threadSig(CTX.thread());
                if (sig === latchThread) { return; }
                latchThread = sig;
                if (CTX.state) { CTX.state.reactionsWriteFailed = false; }
        }

        /* ------------------------------------------------------------------ */
        /* In-chat search helpers                                              */
        /* ------------------------------------------------------------------ */

        function searchInChat(term) {
                var toggle = document.getElementById('uniom-thread-search-toggle');
                var panel = document.getElementById('uniom-thread-search');
                if (!panel) { return; }
                if (panel.hidden || panel.style.display === 'none') {
                        if (toggle) { toggle.click(); }
                }
                var input = document.getElementById('uniom-thread-search-input');
                if (!input) { return; }
                input.value = term;
                input.focus();
                $(input).trigger('input');
        }

        /* ------------------------------------------------------------------ */
        /* Delegated events                                                    */
        /* ------------------------------------------------------------------ */

        var press = {
                timer: null,
                x: 0,
                y: 0,
                rowEl: null
        };

        function selectionWithin(node) {
                var s = window.getSelection ? window.getSelection() : null;
                if (!s || s.isCollapsed || !String(s)) { return false; }
                var anchor = s.anchorNode;
                if (!node || !anchor) { return false; }
                return node.contains(anchor.nodeType === 1 ? anchor : anchor.parentNode);
        }

        function cancelPress() {
                if (press.timer) { clearTimeout(press.timer); press.timer = null; }
                press.rowEl = null;
        }

        /** Long-press (~450 ms) opens the menu; a move or a scroll cancels it. */
        function onTouchStart(e) {
                var rowEl = e.target && e.target.closest ? e.target.closest('.uniom-msg-row') : null;
                if (!rowEl || !document.getElementById('uniom-inbox-msgs') ||
                        !document.getElementById('uniom-inbox-msgs').contains(rowEl)) {
                        return;
                }
                if (e.target.closest('a, button, input, textarea, .uniom-msg-kebab, .uniom-tk-code, .uniom-tk-spoiler')) {
                        return;
                }
                var touch = e.touches && e.touches[0];
                if (!touch) { return; }
                if (sel.on) { return; }
                if (selectionWithin(rowEl)) { return; }
                cancelPress();
                press.x = touch.clientX;
                press.y = touch.clientY;
                press.rowEl = rowEl;
                press.timer = setTimeout(function () {
                        press.timer = null;
                        var node = press.rowEl;
                        press.rowEl = null;
                        if (!node || !document.body.contains(node)) { return; }
                        if (selectionWithin(node)) { return; }
                        openMenu(node, press.x, press.y, { anchor: node, tapGuard: true });
                }, 450);
        }

        function onTouchMove(e) {
                if (!press.timer && !press.rowEl) { return; }
                var touch = e.touches && e.touches[0];
                if (!touch) { cancelPress(); return; }
                if (Math.abs(touch.clientX - press.x) > 10 || Math.abs(touch.clientY - press.y) > 10) {
                        cancelPress();
                }
        }

        function bindEvents() {
                var doc = document;

                // Pointer opening.
                doc.addEventListener('click', function (e) {
                        var target = e.target;
                        if (!target || !target.closest) { return; }
                        var kebab = target.closest('.uniom-msg-kebab');
                        if (kebab) {
                                e.preventDefault();
                                e.stopPropagation();
                                var rowEl = kebab.closest('.uniom-msg-row');
                                if (rowEl) { openMenu(rowEl, 0, 0, { anchor: kebab }); }
                                return;
                        }
                }, true);

                // Row click: selection toggle in selection mode only.
                doc.addEventListener('click', function (e) {
                        if (!sel.on) { return; }
                        var rowEl = e.target && e.target.closest ? e.target.closest('.uniom-msg-row') : null;
                        if (!rowEl) { return; }
                        if (e.target.closest('a, button, input, textarea')) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        toggleSelection(rowEl.getAttribute('data-key'), rowEl);
                }, true);

                // Quote → jump and flash.
                doc.addEventListener('click', function (e) {
                        if (sel.on) { return; }
                        var quote = e.target && e.target.closest ? e.target.closest('.uniom-msg-quote') : null;
                        if (!quote) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        revealMid(Number(quote.getAttribute('data-mid')) || 0);
                }, true);

                // Reaction pills.
                doc.addEventListener('click', function (e) {
                        if (sel.on) { return; }
                        var chip = e.target && e.target.closest ? e.target.closest('.uniom-react-chip') : null;
                        if (!chip) { return; }
                        if (!reactionsSupported()) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        var rowEl = chip.closest('.uniom-msg-row');
                        var row = rowEl ? CTX.row(String(rowEl.getAttribute('data-key') || '')) : null;
                        if (row) { toggleReaction(row, String(chip.getAttribute('data-emoji') || '')); }
                }, true);

                // Spoiler reveal.
                doc.addEventListener('click', function (e) {
                        if (sel.on) { return; }
                        var spoiler = e.target && e.target.closest ? e.target.closest('.uniom-tk-spoiler') : null;
                        if (!spoiler) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        var open = spoiler.getAttribute('aria-pressed') === 'true';
                        spoiler.setAttribute('aria-pressed', open ? 'false' : 'true');
                }, true);

                // Inline code copy.
                doc.addEventListener('click', function (e) {
                        if (sel.on) { return; }
                        var code = e.target && e.target.closest ? e.target.closest('.uniom-tk-code, .uniom-tk-fence-copy') : null;
                        if (!code) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        copyText(String(code.getAttribute('data-code') || code.textContent || '')).then(function (ok) {
                                CTX.toast(ok ? T('actCodeCopied', 'Code copied') : T('actCopyFailed', 'Could not copy to the clipboard'), ok ? 'ok' : 'bad');
                        });
                }, true);

                // Mentions / hashtags / commands.
                doc.addEventListener('click', function (e) {
                        var target = e.target;
                        if (!target || !target.closest) { return; }
                        if (sel.on) { return; }
                        var mention = target.closest('.uniom-tk-mention');
                        if (mention) {
                                e.preventDefault();
                                e.stopPropagation();
                                searchInChat(String(mention.getAttribute('data-handle') || ''));
                                return;
                        }
                        var tag = target.closest('.uniom-tk-hashtag');
                        if (tag) {
                                e.preventDefault();
                                e.stopPropagation();
                                searchInChat('#' + String(tag.getAttribute('data-tag') || ''));
                                return;
                        }
                        var command = target.closest('.uniom-tk-command');
                        if (command) {
                                e.preventDefault();
                                e.stopPropagation();
                                CTX.draft('/' + String(command.getAttribute('data-command') || '') + ' ');
                        }
                }, true);

                // Keyboard: row menu, quote/spoiler/keyboard activations.
                doc.addEventListener('keydown', function (e) {
                        var target = e.target;
                        if (!target || !target.closest) { return; }
                        var rowEl = target.closest('.uniom-msg-row');
                        if (rowEl && (e.key === 'ContextMenu' || (e.shiftKey && e.key === 'F10'))) {
                                e.preventDefault();
                                e.stopPropagation();
                                openMenu(rowEl, 0, 0, { anchor: rowEl });
                                return;
                        }
                        if ((e.key === 'Enter' || e.key === ' ') && target.classList) {
                                if (target.classList.contains('uniom-msg-quote')) {
                                        e.preventDefault();
                                        revealMid(Number(target.getAttribute('data-mid')) || 0);
                                } else if (target.classList.contains('uniom-tk-spoiler')) {
                                        e.preventDefault();
                                        target.click();
                                } else if (target.classList.contains('uniom-tk-code')) {
                                        e.preventDefault();
                                        target.click();
                                }
                        }
                }, true);

                doc.addEventListener('keydown', menuKeydown, true);

                // Long press.
                doc.addEventListener('touchstart', onTouchStart, { passive: true });
                doc.addEventListener('touchmove', onTouchMove, { passive: true });
                doc.addEventListener('touchend', cancelPress, { passive: true });
                doc.addEventListener('touchcancel', cancelPress, { passive: true });
                doc.addEventListener('scroll', cancelPress, true);

                // Outside click closes the menu.
                doc.addEventListener('mousedown', function (e) {
                        if (!menu.node) { return; }
                        if (menu.node.contains(e.target)) { return; }
                        if (Date.now() - menu.openedAt < 250) { return; }
                        closeMenu(false);
                }, true);

                doc.addEventListener('contextmenu', function (e) {
                        if (menu.node && !menu.node.contains(e.target)) { closeMenu(false); }
                }, true);
        }

        /**
         * Escape / Enter routing. Capture phase so the composer's own handlers
         * never see a key this module already consumed.
         *
         * Precedence, topmost layer first: an open dialog/overlay (it installs
         * its own Escape handler and must win), then the message menu, then the
         * edit mode (only while the thread or its banner has focus and no other
         * panel is open), then selection, then the reply banner.
         */
        function onKeyCapture(e) {
                // A modal owns the keyboard while it is up: never cancel an edit
                // (or a selection) behind a Delete/Forward dialog.
                if (overlayOpen()) { return; }

                if (menu.node) {
                        if (e.key === 'Escape') {
                                e.preventDefault();
                                e.stopPropagation();
                                closeMenu(true);
                                return;
                        }
                }

                var inComposer = e.target && e.target.id === 'uniom-inbox-text';
                var inView = e.target && e.target.closest ? !!e.target.closest('#uniom-thread-view') : false;
                var inBanner = e.target && e.target.closest ? !!e.target.closest('#uniom-act-edit') : false;
                var elsewhere = !inComposer && !inView && !inBanner;

                if (edit.on && inComposer && e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
                        e.preventDefault();
                        e.stopPropagation();
                        saveEdit();
                        return;
                }
                if (edit.on && e.key === 'Escape') {
                        // The in-chat search panel and the admin chrome keep their
                        // own Escape; only the thread's own UI cancels the edit.
                        if (searchPanelOpen() || elsewhere) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        cancelEdit();
                        return;
                }
                if (e.key !== 'Escape') { return; }
                if (sel.on && inView) {
                        e.preventDefault();
                        e.stopPropagation();
                        exitSelection();
                        return;
                }
                if (CTX.replyTarget() && !searchPanelOpen() && (inComposer || inView)) {
                        e.preventDefault();
                        e.stopPropagation();
                        CTX.clearReply();
                }
        }

        /** One of this module's modals (confirm or forward) is on screen. */
        function overlayOpen() {
                return !!document.querySelector('.uniom-act-overlay');
        }

        /** The in-chat search panel owns Escape while it is open. */
        function searchPanelOpen() {
                var panel = document.getElementById('uniom-thread-search');
                if (!panel) { return false; }
                return !panel.hidden && panel.style.display !== 'none';
        }

        /** The send button saves instead of sending while editing. */
        function onSendCapture(e) {
                if (!edit.on) { return; }
                var btnEl = e.target && e.target.closest ? e.target.closest('#uniom-inbox-send') : null;
                if (!btnEl) { return; }
                e.preventDefault();
                e.stopPropagation();
                saveEdit();
        }

        /* ------------------------------------------------------------------ */
        /* Hook registration + boot                                            */
        /* ------------------------------------------------------------------ */

        CTX.hooks.add('renderMessageText', function (payload) {
                if (!payload || !payload.bubble) { return undefined; }
                var row = payload.row || {};
                var spans = parseSpans(row.format);
                // Formatted bodies are stored tag-free in `text` (safe for
                // previews); the exact source the offsets index lives apart.
                var source = (spans.length && typeof row.format_text === 'string' && row.format_text !== '')
                        ? row.format_text
                        : payload.text;
                renderBody(payload.bubble, source, row.direction !== 'out', spans);
                return true;
        });

        CTX.hooks.add('decorateRow', decorateRow);

        CTX.hooks.add('messageMenu', function (payload) {
                if (!payload || !payload.el) { return undefined; }
                var rowEl = payload.el;
                // A long-press already opened this menu a moment ago.
                if (menu.node && menu.rowEl === rowEl && Date.now() - menu.openedAt < 600) { return true; }
                openMenu(rowEl, payload.x, payload.y, { anchor: rowEl });
                return true;
        });

        CTX.hooks.add('threadRendered', function () {
                // The view was rebuilt: selection does not survive it, but an
                // open edit must (its text comes back with the draft).
                if (sel.on) {
                        sel.on = false;
                        sel.keys = {};
                }
                removeSelectBar();
                if (!composerRow()) { return; }
                ensureBanner();
                renderEditBanner();
                if (edit.on) {
                        var send = sendButton();
                        if (send) { send.classList.add('is-check'); }
                        var ta = composer();
                        if (ta) { ta.focus(); }
                        CTX.announce(T('actEditing', 'Editing message'));
                }
        });

        $(function () {
                if (!$('#uniom-inbox-msgs, #uniom-threads').length) { return; }
                bindEvents();
                document.addEventListener('keydown', onKeyCapture, true);
                document.addEventListener('click', onSendCapture, true);
        });
})(jQuery);