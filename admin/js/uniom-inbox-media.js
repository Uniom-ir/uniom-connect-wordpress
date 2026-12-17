/**
 * Uniom Connect — inbox media module.
 *
 * Task 3 of the inbox parity program: attach, record, upload, and play media
 * without touching the core renderer. Everything attaches to
 * `window.UniomInboxCtx`:
 *
 *   - the composer gets its own button, tray and mic (rendered by this file
 *     on `threadRendered`; `registerComposerButton` is declared for other
 *     modules to read, per the Context contract);
 *   - bubbles are filled through the `renderMessageMedia` hook, so the core's
 *     legacy renderer stays in place as the fallback;
 *   - optimistic rows go through `patchMessages` / `removeRows`.
 *
 * Security contract:
 *   - user data is only ever set as text or attribute values, never as HTML;
 *   - every media URL carries a short-lived read ticket bound to the exact
 *     (account, file) pair, so a URL cannot be re-pointed at another file;
 *   - nothing is uploaded before the client checks type and size.
 *
 * Removing this file (and its stylesheet) leaves the inbox with the legacy
 * single-file picker and the plain media bubbles.
 */
(function ($) {
        'use strict';

        var CTX = window.UniomInboxCtx;
        if (!CTX || !CTX.hooks) { return; }

        var A = window.UniomAdmin || {};
        var CFG = A.media;
        if (!CFG || CFG === false || CFG.enabled === false) { return; }

        var i18n = CTX.i18n || {};
        var SVG_NS = 'http://www.w3.org/2000/svg';

        /** Translated string, English source as the fallback. */
        function T(key, fallback) {
                var v = i18n[key];
                return (v === undefined || v === null || v === '') ? fallback : String(v);
        }

        /** sprintf-lite for the "%d" / "%s" placeholders used in i18n. */
        function F(template, value) {
                // Also honours "%%": the upload label carries a percent sign.
                var out = String(template).replace(/%%/g, '\u0000');
                out = out.replace(/%[ds]/, String(value));
                return out.replace(/\u0000/g, '%');
        }

        /* ------------------------------------------------------------------ */
        /* DOM helpers (text only, never .innerHTML with remote data)          */
        /* ------------------------------------------------------------------ */

        function el(tag, cls) {
                var node = document.createElement(tag);
                if (cls) { node.className = cls; }
                return node;
        }

        function span(cls, text) {
                var node = el('span', cls);
                if (text !== undefined && text !== null) { node.textContent = String(text); }
                return node;
        }

        function btn(cls, label, title) {
                var node = el('button', cls);
                node.type = 'button';
                if (label) { node.textContent = label; }
                if (title) { node.setAttribute('title', title); }
                return node;
        }

        var ICONS = {
                play: 'M8 5v14l11-7z',
                pause: 'M6 5h4v14H6zM14 5h4v14h-4z',
                download: 'M12 3v10l4-4 1.4 1.4L12 16 6.6 10.4 8 9l4 4V3zM4 19h16v2H4z',
                close: 'M18.3 5.7 12 12l6.3 6.3-1.4 1.4L10.6 13.4 4.3 19.7 2.9 18.3 9.2 12 2.9 5.7l1.4-1.4L10.6 10.6 16.9 4.3z',
                prev: 'M15.4 4.6 8 12l7.4 7.4 1.4-1.4L10.8 12l6-6z',
                next: 'M8.6 4.6 7.2 6l6 6-6 6 1.4 1.4L16 12z',
                zoom: 'M15.5 14h-.8l-.3-.3a6.5 6.5 0 1 0-.7.7l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0A4.5 4.5 0 1 1 14 9.5 4.5 4.5 0 0 1 9.5 14z',
                mic: 'M12 15a3 3 0 0 0 3-3V6a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.9V22h2v-3.1A7 7 0 0 0 19 12z',
                clip: 'M16.5 6.5l-7.6 7.6a2.5 2.5 0 0 0 3.5 3.5l8.4-8.4a4.5 4.5 0 0 0-6.4-6.4L5.9 11.3a6.5 6.5 0 0 0 9.2 9.2l6.1-6.1-1.4-1.4-6.1 6.1a4.5 4.5 0 0 1-6.4-6.4l8.5-8.5a2.5 2.5 0 0 1 3.6 3.6l-8.5 8.5a.5.5 0 0 1-.7-.7l7.6-7.6-1.3-1.5z',
                camera: 'M9 3 7.2 5H4a2 2 0 0 0-2 2v11a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-3.2L15 3zm3 5.5A4.5 4.5 0 1 1 7.5 13 4.5 4.5 0 0 1 12 8.5z',
                back10: 'M12 5V2L7 6l5 4V7a6 6 0 1 1-6 6H4a8 8 0 1 0 8-8z',
                fwd10: 'M12 5V2l5 4-5 4V7a6 6 0 1 0 6 6h2a8 8 0 1 1-8-8z',
                full: 'M4 4h6v2H6v4H4zm10 0h6v6h-2V6h-4zM4 14h2v4h4v2H4zm12 4h4v-4h2v6h-6z',
                pip: 'M3 5h18v14H3zm2 2v10h14V7zm7 5h6v4h-6z',
                speed: 'M12 4a8 8 0 0 0-8 8h2a6 6 0 1 1 12 0h2a8 8 0 0 0-8-8zm1 3h-2v5.2l3.6 2.1 1-1.7-2.6-1.5z',
                doc: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm-1 7V3.5L18.5 9z',
                open: 'M14 3h7v7h-2V6.4l-8.3 8.3-1.4-1.4L17.6 5H14zM5 5h5v2H7v10h10v-3h2v5H5z',
                retry: 'M12 5V2L8 6l4 4V7a5 5 0 1 1-5 5H5a7 7 0 1 0 7-7z'
        };

        /** Inline SVG icon (constant path data only). */
        function icon(name) {
                var svg = document.createElementNS(SVG_NS, 'svg');
                svg.setAttribute('viewBox', '0 0 24 24');
                svg.setAttribute('aria-hidden', 'true');
                svg.setAttribute('focusable', 'false');
                var path = document.createElementNS(SVG_NS, 'path');
                path.setAttribute('d', ICONS[name] || ICONS.doc);
                svg.appendChild(path);
                return svg;
        }

        function iconBtn(cls, name, label, title) {
                var node = btn(cls, '', title || label);
                node.setAttribute('aria-label', label);
                node.appendChild(icon(name));
                return node;
        }

        /* ------------------------------------------------------------------ */
        /* Small value helpers                                                 */
        /* ------------------------------------------------------------------ */

        function fmtBytes(bytes) {
                var b = Number(bytes) || 0;
                if (!b) { return ''; }
                if (b < 1024) { return b + ' B'; }
                if (b < 1048576) { return Math.round(b / 1024) + ' KB'; }
                var mb = Math.round(b / 1048576 * 10) / 10;
                return String(mb).replace('.', isFa() ? '\u066b' : '.') + ' MB';
        }

        function isFa() {
                return String(A.locale || '').indexOf('fa') === 0;
        }

        function fmtDur(seconds) {
                var n = Number(seconds);
                if (!isFinite(n) || n < 0) { n = 0; }
                var s = Math.round(n);
                var m = Math.floor(s / 60);
                var r = s % 60;
                return m + ':' + (r < 10 ? '0' : '') + r;
        }

        function extOf(name) {
                var m = /\.([a-z0-9]{1,8})$/i.exec(String(name || ''));
                return m ? m[1].toLowerCase() : '';
        }

        function mimeOf(media) {
                return String((media && media.mime_type) || '').toLowerCase();
        }

        function isImageMime(mime) { return /^image\//.test(mime); }
        function isVideoMime(mime) { return /^video\//.test(mime); }
        function isAudioMime(mime) { return /^audio\//.test(mime); }

        /** Site wall clock 'Y-m-d H:i:s', matching current_time('mysql'). */
        function wallNow() {
                var off = (A.siteOffset === undefined || A.siteOffset === null) ? null : Number(A.siteOffset);
                var d = new Date();
                var f = function (n) { return (n < 10 ? '0' : '') + n; };
                if (off === null) {
                        return d.getFullYear() + '-' + f(d.getMonth() + 1) + '-' + f(d.getDate()) + ' ' +
                                f(d.getHours()) + ':' + f(d.getMinutes()) + ':' + f(d.getSeconds());
                }
                d = new Date(d.getTime() + off * 1000);
                return d.getUTCFullYear() + '-' + f(d.getUTCMonth() + 1) + '-' + f(d.getUTCDate()) + ' ' +
                        f(d.getUTCHours()) + ':' + f(d.getUTCMinutes()) + ':' + f(d.getUTCSeconds());
        }

        function newId() {
                try {
                        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                                return window.crypto.randomUUID();
                        }
                } catch (e) {}
                return 'm' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
        }

        function thread() {
                return CTX.thread ? CTX.thread() : null;
        }

        function credential() {
                var th = thread();
                if (th && th.credential_id) { return Number(th.credential_id); }
                return Number(CTX.state && CTX.state.credentialId) || 0;
        }

        function parseMedia(row) {
                if (!row || !row.media) { return null; }
                if (typeof row.media === 'object') { return row.media; }
                try { return JSON.parse(row.media); } catch (e) { return null; }
        }

        /* ------------------------------------------------------------------ */
        /* Read tickets                                                        */
        /* ------------------------------------------------------------------ */

        var ticketCache = {};
        var ticketWait = {};
        var ticketQueue = [];
        var ticketTimer = null;

        function ticketKey(entry) {
                return entry.c + '|' + (entry.f || '') + '|' + (entry.l || '') + '|' + (entry.k || '');
        }

        function settle(key, ticket) {
                var list = ticketWait[key] || [];
                delete ticketWait[key];
                for (var i = 0; i < list.length; i++) {
                        if (ticket) { list[i].resolve(ticket); } else { list[i].reject(new Error('ticket')); }
                }
        }

        function flushTickets() {
                var batch = ticketQueue;
                ticketQueue = [];
                ticketTimer = null;
                if (!batch.length) { return; }

                var payload = [];
                for (var i = 0; i < batch.length; i++) {
                        payload.push({ c: batch[i].c, f: batch[i].f || '', l: batch[i].l || '', k: batch[i].k || '' });
                }
                CTX.post('unium_inbox_media_ticket', { items: JSON.stringify(payload) }).done(function (d) {
                        var got = (d && d.tickets) || {};
                        for (var j = 0; j < batch.length; j++) {
                                var key = ticketKey(batch[j]);
                                var ticket = got[key];
                                if (ticket && ticket.t) {
                                        ticketCache[key] = ticket;
                                        settle(key, ticket);
                                } else {
                                        settle(key, null);
                                }
                        }
                }).fail(function () {
                        for (var j = 0; j < batch.length; j++) { settle(ticketKey(batch[j]), null); }
                });
        }

        /** Resolve one entry to {t, x}, batching every request made this tick. */
        function ticketFor(entry) {
                var key = ticketKey(entry);
                var hit = ticketCache[key];
                if (hit && Number(hit.x) * 1000 > Date.now() + 60000) {
                        return Promise.resolve(hit);
                }
                entry.key = key;
                return new Promise(function (resolve, reject) {
                        ticketWait[key] = ticketWait[key] || [];
                        ticketWait[key].push({ resolve: resolve, reject: reject });
                        var queued = false;
                        for (var i = 0; i < ticketQueue.length; i++) {
                                if (ticketKey(ticketQueue[i]) === key) { queued = true; break; }
                        }
                        if (!queued) { ticketQueue.push(entry); }
                        if (!ticketTimer) { ticketTimer = setTimeout(flushTickets, 16); }
                });
        }

        /**
         * Final media URL (with its read ticket) for one variant.
         *
         * @param {Object} entry {c, f, l, k}
         * @param {Object} opts  {dl:bool}
         * @return {Promise<string>}
         */
        function mediaSrc(entry, opts) {
                opts = opts || {};
                // The URL must repeat exactly the identity the ticket was signed
                // for: the server signs (c, f, l, k) and re-derives the same
                // quadruple from the query string.
                var query = ['action=unium_inbox_media', 'c=' + encodeURIComponent(entry.c)];
                if (entry.l) { query.push('l=' + encodeURIComponent(entry.l)); }
                if (entry.f) { query.push('f=' + encodeURIComponent(entry.f)); }
                if (!entry.l && !entry.f) { return Promise.reject(new Error('no-file')); }
                if (entry.n) { query.push('n=' + encodeURIComponent(entry.n)); }
                if (entry.m) { query.push('m=' + encodeURIComponent(entry.m)); }
                if (entry.k) { query.push('k=' + encodeURIComponent(entry.k)); }
                if (opts.dl) { query.push('dl=1'); }

                return ticketFor(entry).then(function (ticket) {
                        query.push('t=' + encodeURIComponent(ticket.t));
                        query.push('x=' + encodeURIComponent(ticket.x));
                        return String(A.ajaxUrl || CFG.endpoint) + '?' + query.join('&');
                });
        }

        /** Entry for one stored media object (full file or a variant). */
        function entryOf(media, variant) {
                return {
                        c: credential(),
                        f: String(media.file_id || ''),
                        l: String(media.local || ''),
                        n: String(media.file_name || ''),
                        m: String(media.mime_type || ''),
                        k: variant || ''
                };
        }

        /* ------------------------------------------------------------------ */
        /* Kind classification                                                 */
        /* ------------------------------------------------------------------ */

        // Mirrors the server table: only what the messenger plays inline counts
        // as video/photo here, so the tray and the optimistic bubble match the
        // bubble the message will actually become.
        var IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'];
        var VIDEO_EXT = ['mp4', 'mov', 'm4v', 'webm'];
        var AUDIO_EXT = ['mp3', 'ogg', 'opus', 'wav', 'm4a', 'aac', 'flac'];

        function kindOf(file) {
                var mime = String(file.type || '').toLowerCase();
                var ext = extOf(file.name);
                if (isImageMime(mime) || IMAGE_EXT.indexOf(ext) >= 0) { return 'photo'; }
                // Matroska is a container the messenger only takes as a document.
                if (mime === 'video/x-matroska') { return 'document'; }
                if (isVideoMime(mime) || VIDEO_EXT.indexOf(ext) >= 0) { return 'video'; }
                if (isAudioMime(mime) || AUDIO_EXT.indexOf(ext) >= 0) { return 'audio'; }
                return 'document';
        }

        /* ------------------------------------------------------------------ */
        /* Staging tray                                                        */
        /* ------------------------------------------------------------------ */

        var tray = {
                items: [],
                caption: '',
                asFile: false,
                sig: '',
                node: null
        };

        function trayMax() { return Number(CFG.maxBatch) || 10; }

        function maxBytes(kind) {
                var photo = Number(CFG.maxPhoto) || 10485760;
                var file = Number(CFG.maxFile) || 52428800;
                return kind === 'photo' ? photo : file;
        }

        /** Client-side validation: the upload never starts for a rejected file. */
        function validate(file) {
                var kind = kindOf(file);
                if (!file.size) {
                        return { ok: false, message: T('medEmptyFile', 'This file is empty.') };
                }
                var cap = maxBytes(kind);
                if (file.size > cap) {
                        return {
                                ok: false,
                                message: F(T('medTooLarge', 'This file is larger than %s.'), fmtBytes(cap))
                        };
                }
                if (Number(CFG.serverCap) > 0 && file.size > Number(CFG.serverCap)) {
                        return {
                                ok: false,
                                message: F(T('medServerCap', 'The server cannot receive files larger than %s.'), fmtBytes(CFG.serverCap))
                        };
                }
                return { ok: true, kind: kind };
        }

        function addFiles(list, opts) {
                opts = opts || {};
                var files = [];
                for (var i = 0; i < list.length; i++) { files.push(list[i]); }
                if (!files.length) { return; }

                var accepted = 0;
                for (var j = 0; j < files.length; j++) {
                        if (tray.items.length >= trayMax()) {
                                CTX.toast(F(T('medBatchFull', 'You can send up to %d files at once.'), trayMax()), 'warn');
                                break;
                        }
                        var check = validate(files[j]);
                        if (!check.ok) {
                                CTX.toast(files[j].name ? files[j].name + ': ' + check.message : check.message, 'bad');
                                continue;
                        }
                        var item = {
                                id: newId(),
                                file: files[j],
                                name: files[j].name || ('file.' + (extOf(files[j].name) || 'bin')),
                                size: files[j].size,
                                type: files[j].type || '',
                                kind: opts.kind || check.kind,
                                asFile: !!opts.asFile,
                                objectUrl: '',
                                progress: 0,
                                state: 'staged',
                                xhr: null,
                                duration: 0,
                                poster: null
                        };
                        if (item.kind === 'photo' || item.kind === 'video') {
                                item.objectUrl = URL.createObjectURL(item.file);
                        }
                        tray.items.push(item);
                        accepted++;
                }
                if (accepted) {
                        renderTray();
                        var first = tray.node && tray.node.querySelector('.uniom-mt-caption');
                        if (first && !first.value && !$.trim($('#uniom-inbox-text').val() || '')) { first.focus(); }
                }
        }

        function revokeItem(item) {
                if (item && item.objectUrl) {
                        try { URL.revokeObjectURL(item.objectUrl); } catch (e) {}
                        item.objectUrl = '';
                }
        }

        function removeItem(id) {
                for (var i = 0; i < tray.items.length; i++) {
                        if (tray.items[i].id === id) {
                                revokeItem(tray.items[i]);
                                tray.items.splice(i, 1);
                                break;
                        }
                }
                renderTray();
        }

        function composerRow() {
                return document.querySelector('.uniom-inbox-reply-row');
        }

        /** Build (or rebuild) the tray DOM above the composer row. */
        function renderTray() {
                var row = composerRow();
                if (!row) { return; }
                var host = row.parentNode;

                if (!tray.node) {
                        tray.node = el('div', 'uniom-media-tray');
                        tray.node.setAttribute('role', 'group');
                        tray.node.setAttribute('aria-label', T('medTray', 'Files to send'));
                }
                if (tray.node.parentNode !== host) {
                        host.insertBefore(tray.node, row);
                }

                while (tray.node.firstChild) { tray.node.removeChild(tray.node.firstChild); }
                tray.node.hidden = tray.items.length === 0;
                if (!tray.items.length) { return; }

                var head = el('div', 'uniom-mt-head');
                head.appendChild(span('uniom-mt-count', F(T('medTrayCount', '%d file(s) ready'), tray.items.length)));
                var total = 0;
                for (var t = 0; t < tray.items.length; t++) { total += tray.items[t].size; }
                head.appendChild(span('uniom-mt-sub', fmtBytes(total)));
                tray.node.appendChild(head);

                var list = el('ul', 'uniom-mt-items');
                $.each(tray.items, function (i, item) {
                        var li = el('li', 'uniom-mt-item');
                        li.setAttribute('data-item', item.id);

                        var thumb = el('span', 'uniom-mt-thumb');
                        if (item.kind === 'photo' && item.objectUrl) {
                                var img = el('img');
                                img.alt = '';
                                img.src = item.objectUrl;
                                thumb.appendChild(img);
                        } else if (item.kind === 'video' && item.objectUrl) {
                                var vid = el('video');
                                vid.muted = true;
                                vid.preload = 'metadata';
                                vid.src = item.objectUrl;
                                thumb.appendChild(vid);
                        } else {
                                thumb.appendChild(icon(item.kind === 'audio' ? 'speed' : 'doc'));
                        }
                        li.appendChild(thumb);

                        var meta = el('span', 'uniom-mt-meta');
                        meta.appendChild(span('uniom-mt-name', item.name));
                        meta.appendChild(span('uniom-mt-sub', fmtBytes(item.size) + (item.kind ? ' · ' + kindLabel(item.kind) : '')));
                        li.appendChild(meta);

                        var x = btn('uniom-mt-x', '\u00d7', T('medRemove', 'Remove'));
                        x.setAttribute('aria-label', T('medRemove', 'Remove') + ': ' + item.name);
                        x.addEventListener('click', function () { removeItem(item.id); });
                        li.appendChild(x);

                        list.appendChild(li);
                });
                tray.node.appendChild(list);

                var foot = el('div', 'uniom-mt-foot');
                var caption = el('textarea', 'uniom-mt-caption');
                caption.rows = 1;
                caption.placeholder = T('medCaption', 'Add a caption…');
                caption.setAttribute('aria-label', T('medCaption', 'Add a caption…'));
                caption.value = tray.caption;
                caption.addEventListener('input', function () { tray.caption = this.value; });
                caption.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter' && !e.shiftKey) {
                                e.preventDefault();
                                flushTray();
                        }
                });
                foot.appendChild(caption);

                var toggleWrap = el('label', 'uniom-mt-toggle');
                var toggle = el('input');
                toggle.type = 'checkbox';
                toggle.checked = tray.asFile;
                toggle.addEventListener('change', function () {
                        tray.asFile = !!this.checked;
                        $.each(tray.items, function (i, item) { item.asFile = tray.asFile; });
                });
                toggleWrap.appendChild(toggle);
                toggleWrap.appendChild(span('', T('medSendAsFile', 'Send as file')));
                foot.appendChild(toggleWrap);

                var cancel = btn('uniom-mt-cancel', T('cancel', 'Cancel'));
                cancel.addEventListener('click', clearTray);
                foot.appendChild(cancel);

                var send = btn('uniom-mt-send', T('medSendFiles', 'Send'));
                send.addEventListener('click', flushTray);
                foot.appendChild(send);

                tray.node.appendChild(foot);
        }

        function kindLabel(kind) {
                switch (kind) {
                        case 'photo': return T('medPhoto', 'Photo');
                        case 'video': return T('medVideo', 'Video');
                        case 'audio': return T('medAudio', 'Audio');
                        case 'voice': return T('medVoice', 'Voice');
                        case 'sticker': return T('medSticker', 'Sticker');
                        default: return T('fileLabel', 'File');
                }
        }

        function clearTray() {
                $.each(tray.items, function (i, item) { revokeItem(item); });
                tray.items = [];
                tray.caption = '';
                tray.asFile = false;
                renderTray();
        }

        /* ------------------------------------------------------------------ */
        /* Upload                                                              */
        /* ------------------------------------------------------------------ */

        /** Live state of an in-flight upload, keyed by client message id. */
        var pending = {};

        function threadPayload() {
                var th = thread();
                if (!th) { return null; }
                var payload = {
                        credential_id: th.credential_id,
                        chat_id: th.chat_id
                };
                if (th.topic_id !== null && th.topic_id !== undefined) {
                        payload.thread_id = th.topic_id;
                }
                var reply = CTX.replyTarget();
                if (reply && reply.mid) { payload.reply_to = Number(reply.mid); }
                return payload;
        }

        function pendingRowFor(item, caption) {
                var th = thread();
                var cmid = newId();
                var media = {
                        kind: item.kind === 'audio' ? 'audio' : item.kind,
                        mime_type: item.type,
                        file_size: item.size,
                        file_name: item.name
                };
                if (item.kind === 'voice' && item.duration) { media.duration = item.duration; }
                if (item.objectUrl) { media.__preview = item.objectUrl; }

                return {
                        id: 0,
                        message_id: 0,
                        direction: 'out',
                        text: caption,
                        created: wallNow(),
                        sender_id: '',
                        sender_name: '',
                        sender_username: '',
                        chat_type: (th && th.chat_type) || '',
                        update_id: 0,
                        thread_id: (th && th.topic_id) ? Number(th.topic_id) : 0,
                        topic_title: '',
                        reply_mid: 0,
                        media: media,
                        reactions: null,
                        state: 'queued',
                        client_msg_id: cmid,
                        __pending: true,
                        __cmid: cmid
                };
        }

        function flushTray() {
                var th = thread();
                if (!th || !tray.items.length) { return; }
                if (th.account_missing) {
                        CTX.toast(T('acctNoKey', 'This account has no API key — replies are disabled.'), 'bad');
                        return;
                }

                var items = tray.items.slice(0);
                var caption = $.trim(tray.caption || '') || $.trim($('#uniom-inbox-text').val() || '');
                tray.items = [];
                tray.caption = '';
                renderTray();

                var textarea = document.getElementById('uniom-inbox-text');
                if (textarea) { textarea.value = ''; $(textarea).trigger('input'); }

                $.each(items, function (i, item) {
                        // Only the first message of a batch carries the caption.
                        startUpload(item, i === 0 ? caption : '');
                });
        }

        function startUpload(item, caption) {
                var payload = threadPayload();
                if (!payload) { return; }
                item.caption = caption;

                var row = pendingRowFor(item, caption);
                var cmid = row.client_msg_id;
                pending[cmid] = item;
                item.state = 'uploading';
                item.progress = 0;
                CTX.patchMessages([row]);
                CTX.announce(F(T('medUploading', 'Uploading %s…'), item.name));

                var fd = new FormData();
                fd.append('action', 'unium_inbox_send_media');
                fd.append('nonce', String(A.nonce || ''));
                fd.append('credential_id', payload.credential_id);
                fd.append('chat_id', payload.chat_id);
                fd.append('caption', caption || '');
                if (payload.thread_id !== undefined) { fd.append('thread_id', payload.thread_id); }
                if (payload.reply_to) { fd.append('reply_to', payload.reply_to); }
                if (item.kind === 'voice') {
                        fd.append('kind', 'voice');
                        if (item.duration) { fd.append('duration', Math.round(item.duration)); }
                } else if (item.kind === 'audio') {
                        fd.append('kind', 'audio');
                }
                if (item.asFile) { fd.append('as_file', '1'); }
                fd.append('file', item.file, item.name);
                if (item.poster) { fd.append('poster', item.poster, 'poster.jpg'); }

                var xhr = new XMLHttpRequest();
                item.xhr = xhr;
                // The action rides in the URL as well: when PHP drops an
                // oversized body it drops the form field too, and then the
                // handler can still answer with the real upload limit instead
                // of WordPress' bare "no action" reply.
                xhr.open('POST', String(A.ajaxUrl || CFG.endpoint) + '?action=unium_inbox_send_media', true);
                xhr.timeout = 180000;

                xhr.upload.onprogress = function (e) {
                        if (!e.lengthComputable) { return; }
                        var pct = Math.min(99, Math.round(e.loaded / e.total * 100));
                        if (pct === item.progress) { return; }
                        item.progress = pct;
                        paintProgress(cmid, pct);
                };
                xhr.onload = function () {
                        item.xhr = null;
                        var body = null;
                        try { body = JSON.parse(xhr.responseText || 'null'); } catch (e) { body = null; }
                        if (xhr.status >= 200 && xhr.status < 300 && body && body.success) {
                                item.progress = 100;
                                paintProgress(cmid, 100);
                                finishUpload(cmid, item, body.data || {});
                                return;
                        }
                        var msg = (body && body.data && body.data.message) || T('failed', 'Request failed');
                        failUpload(cmid, item, msg);
                };
                xhr.onerror = function () {
                        item.xhr = null;
                        failUpload(cmid, item, T('failed', 'Request failed'));
                };
                xhr.ontimeout = function () {
                        item.xhr = null;
                        failUpload(cmid, item, T('medTimeout', 'The upload timed out.'));
                };
                xhr.onabort = function () {
                        item.xhr = null;
                };
                xhr.send(fd);
        }

        function finishUpload(cmid, item, data) {
                delete pending[cmid];
                item.state = 'sent';
                var stored = data && data.row ? data.row : null;
                if (stored && Number(stored.id) > 0) {
                        CTX.patchMessages([stored]);
                        CTX.removeRows(['pending-' + cmid]);
                } else {
                        // No row back: fall back to a quiet refresh, keeping the
                        // local preview alive until the list has it.
                        CTX.refresh({ scrollBottom: true });
                }
                // Follow the conversation: the new bubble is the newest row.
                if (stored) { CTX.refresh({ scrollBottom: true }); }
                // Keep the blob URL for a moment so the swap does not flicker.
                setTimeout(function () { revokeItem(item); }, 3000);
                if (CTX.clearReply) { CTX.clearReply(); }
                CTX.announce(T('msgSent', 'Message sent'));
        }

        function failUpload(cmid, item, message) {
                delete pending[cmid];
                item.state = 'failed';
                item.error = message;
                var row = CTX.row && CTX.row('pending-' + cmid);
                if (!row) { return; }
                row.state = 'failed';
                row.error_text = message;
                CTX.patchMessages([row]);
                CTX.toast(item.name + ': ' + message, 'bad');
        }

        /** Paint the upload ring on one optimistic bubble (no re-render). */
        function paintProgress(cmid, pct) {
                var rowEl = document.querySelector('.uniom-msg-row[data-key="pending-' + cmid + '"]');
                if (!rowEl) { return; }
                var ring = rowEl.querySelector('.uniom-med-ring-prog');
                if (ring) {
                        var r = 24;
                        var circumference = 2 * Math.PI * r;
                        ring.setAttribute('stroke-dasharray', String(circumference));
                        ring.setAttribute('stroke-dashoffset', String(circumference * (1 - pct / 100)));
                }
                var label = rowEl.querySelector('.uniom-med-ring-pct');
                if (label) { label.textContent = pct + '%'; }
                var holder = rowEl.querySelector('.uniom-med-ring');
                if (holder) { holder.setAttribute('aria-label', F(T('medUploadingPct', 'Uploading %d%%'), pct)); }
        }

        function abortUpload(cmid) {
                var item = pending[cmid];
                var key = 'pending-' + cmid;
                if (item && item.xhr) {
                        try { item.xhr.abort(); } catch (e) {}
                        item.xhr = null;
                }
                delete pending[cmid];
                if (item) { revokeItem(item); }
                CTX.removeRows([key]);
                CTX.toast(T('medCancelled', 'Upload cancelled'), 'info');
        }

        /* ------------------------------------------------------------------ */
        /* Voice recording                                                     */
        /* ------------------------------------------------------------------ */

        var rec = {
                stream: null,
                mr: null,
                chunks: [],
                startedAt: 0,
                timer: null,
                cap: null,
                raf: null,
                ctx: null,
                analyser: null,
                data: null,
                bars: [],
                duration: 0
        };

        function recordingSupported() {
                return !!(window.MediaRecorder && navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
        }

        function pickVoiceMime() {
                // Resolution order for the platform: WebM/Opus first, then
                // Ogg/Opus, then whatever the browser will record.
                var list = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/webm', 'audio/ogg', 'audio/mp4'];
                if (!window.MediaRecorder || typeof MediaRecorder.isTypeSupported !== 'function') { return ''; }
                for (var i = 0; i < list.length; i++) {
                        if (MediaRecorder.isTypeSupported(list[i])) { return list[i]; }
                }
                return '';
        }

        function voiceName(mime) {
                if (/ogg/.test(mime)) { return 'voice.ogg'; }
                if (/mp4/.test(mime)) { return 'voice.m4a'; }
                return 'voice.webm';
        }

        function recBar() {
                var row = composerRow();
                return row ? row.querySelector('.uniom-rec') : null;
        }

        function startRecording() {
                if (!recordingSupported()) {
                        CTX.toast(T('medNoMic', 'Microphone access is not available in this browser.'), 'warn');
                        return;
                }
                if (rec.stream) { return; }

                navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
                        var mime = pickVoiceMime();
                        var options = mime ? { mimeType: mime } : {};
                        var mr;
                        try {
                                mr = new MediaRecorder(stream, options);
                        } catch (e) {
                                try { mr = new MediaRecorder(stream); } catch (err) {
                                        stream.getTracks().forEach(function (t) { t.stop(); });
                                        CTX.toast(T('medNoMic', 'Microphone access is not available in this browser.'), 'warn');
                                        return;
                                }
                        }

                        rec.stream = stream;
                        rec.mr = mr;
                        rec.chunks = [];
                        rec.startedAt = Date.now();
                        rec.duration = 0;

                        mr.ondataavailable = function (e) {
                                if (e.data && e.data.size) { rec.chunks.push(e.data); }
                        };
                        mr.onstop = function (blob) { onRecordingStopped(blob); };
                        mr.start(200);

                        startMeter(stream);
                        paintRecording(true);

                        rec.timer = setInterval(function () {
                                rec.duration = (Date.now() - rec.startedAt) / 1000;
                                var timeEl = recBar() ? recBar().querySelector('.uniom-rec-time') : null;
                                if (timeEl) {
                                        var s = Math.floor(rec.duration);
                                        timeEl.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
                                }
                        }, 200);

                        // Hard cap: stop and send at 5 minutes.
                        var cap = (Number(CFG.maxVoice) || 300) * 1000;
                        rec.cap = setTimeout(function () { stopRecording(true); }, cap);
                }, function () {
                        CTX.toast(T('medMicDenied', 'Microphone access was refused.'), 'bad');
                });
        }

        function startMeter(stream) {
                var Ctor = window.AudioContext || window.webkitAudioContext;
                if (!Ctor) { return; }
                try {
                        rec.ctx = new Ctor();
                        rec.analyser = rec.ctx.createAnalyser();
                        rec.analyser.fftSize = 64;
                        rec.data = new Uint8Array(rec.analyser.fftSize);
                        rec.ctx.createMediaStreamSource(stream).connect(rec.analyser);
                } catch (e) {
                        rec.ctx = null;
                        return;
                }

                var tick = function () {
                        if (!rec.analyser) { return; }
                        rec.analyser.getByteTimeDomainData(rec.data);
                        var sum = 0;
                        for (var i = 0; i < rec.data.length; i++) {
                                var v = (rec.data[i] - 128) / 128;
                                sum += v * v;
                        }
                        var rms = Math.sqrt(sum / rec.data.length);
                        var bar = recBar();
                        if (bar) {
                                var bars = bar.querySelectorAll('.uniom-rec-bars i');
                                for (var j = 0; j < bars.length; j++) {
                                        var wobble = 0.55 + 0.45 * Math.sin((Date.now() / 120) + j);
                                        var h = 4 + Math.min(18, Math.round(rms * 42 * wobble));
                                        bars[j].style.height = h + 'px';
                                }
                        }
                        rec.raf = window.requestAnimationFrame(tick);
                };
                rec.raf = window.requestAnimationFrame(tick);
        }

        function paintRecording(on) {
                var bar = recBar();
                var mic = document.querySelector('.uniom-med-mic');
                if (bar) { bar.classList.toggle('is-on', !!on); }
                if (mic) {
                        mic.classList.toggle('is-recording', !!on);
                        mic.setAttribute('aria-pressed', on ? 'true' : 'false');
                }
                var row = composerRow();
                if (row) { row.classList.toggle('is-recording', !!on); }
        }

        function stopRecording(send) {
                if (!rec.mr) { return; }
                rec.sendAfterStop = !!send;
                try { rec.mr.stop(); } catch (e) {}
        }

        function onRecordingStopped() {
                var mime = (rec.mr && rec.mr.mimeType) || pickVoiceMime() || 'audio/webm';
                var blob = new Blob(rec.chunks || [], { type: mime.split(';')[0] });
                var duration = rec.duration || (Date.now() - rec.startedAt) / 1000;
                var shouldSend = !!rec.sendAfterStop;

                cleanupRecording();

                if (!shouldSend || !blob.size) { return; }

                var file;
                try {
                        file = new File([blob], voiceName(mime), { type: mime });
                } catch (e) {
                        file = blob;
                        file.name = voiceName(mime);
                }
                var item = {
                        id: newId(),
                        file: file,
                        name: file.name,
                        size: blob.size,
                        type: mime,
                        kind: 'voice',
                        asFile: false,
                        objectUrl: '',
                        progress: 0,
                        state: 'staged',
                        xhr: null,
                        duration: Math.round(duration),
                        poster: null
                };
                startUpload(item, '');
        }

        function cleanupRecording() {
                if (rec.timer) { clearInterval(rec.timer); rec.timer = null; }
                if (rec.cap) { clearTimeout(rec.cap); rec.cap = null; }
                if (rec.raf) { window.cancelAnimationFrame(rec.raf); rec.raf = null; }
                if (rec.ctx) {
                        try { rec.ctx.close(); } catch (e) {}
                        rec.ctx = null;
                }
                if (rec.stream) {
                        rec.stream.getTracks().forEach(function (t) { t.stop(); });
                        rec.stream = null;
                }
                rec.mr = null;
                rec.analyser = null;
                rec.data = null;
                rec.chunks = [];
                paintRecording(false);
                var bar = recBar();
                if (bar) {
                        var timeEl = bar.querySelector('.uniom-rec-time');
                        if (timeEl) { timeEl.textContent = '0:00'; }
                }
        }

        /* ------------------------------------------------------------------ */
        /* Composer installation                                               */
        /* ------------------------------------------------------------------ */

        function installComposer() {
                var row = composerRow();
                if (!row) { return; }
                row.classList.add('uniom-media-composer');

                if (!row.querySelector('#uniom-media-input')) {
                        var input = el('input');
                        input.type = 'file';
                        input.id = 'uniom-media-input';
                        input.className = 'uniom-file-input';
                        input.multiple = true;
                        input.accept = String(CFG.accept || '');
                        input.addEventListener('change', function () {
                                if (this.files && this.files.length) { addFiles(this.files); }
                                this.value = '';
                        });
                        row.appendChild(input);
                }

                if (!row.querySelector('#uniom-media-camera')) {
                        var cam = el('input');
                        cam.type = 'file';
                        cam.id = 'uniom-media-camera';
                        cam.className = 'uniom-file-input';
                        cam.accept = 'image/*,video/*';
                        cam.setAttribute('capture', 'environment');
                        cam.addEventListener('change', function () {
                                if (this.files && this.files.length) { addFiles(this.files); }
                                this.value = '';
                        });
                        row.appendChild(cam);
                }

                if (!row.querySelector('.uniom-med-btn')) {
                        var attach = iconBtn('uniom-med-btn', 'clip', T('attach', 'Attach file'), T('attach', 'Attach file'));
                        attach.addEventListener('click', function () {
                                var picker = document.getElementById('uniom-media-input');
                                if (picker) { picker.click(); }
                        });
                        row.insertBefore(attach, row.firstChild);
                }

                var touches = ('ontouchstart' in window) || (navigator.maxTouchPoints > 0);
                if (touches && !row.querySelector('.uniom-med-cam')) {
                        var camBtn = iconBtn('uniom-med-btn uniom-med-cam', 'camera', T('medCamera', 'Take a photo'), T('medCamera', 'Take a photo'));
                        camBtn.addEventListener('click', function () {
                                var picker = document.getElementById('uniom-media-camera');
                                if (picker) { picker.click(); }
                        });
                        row.insertBefore(camBtn, row.querySelector('.uniom-med-btn').nextSibling);
                }

                if (recordingSupported() && !row.querySelector('.uniom-med-mic')) {
                        var mic = iconBtn('uniom-med-mic', 'mic', T('medRecord', 'Record a voice message'), T('medRecord', 'Record a voice message'));
                        mic.setAttribute('aria-pressed', 'false');
                        mic.addEventListener('click', function () {
                                if (rec.stream) { stopRecording(true); } else { startRecording(); }
                        });
                        row.insertBefore(mic, row.querySelector('.uniom-send-btn'));
                }

                if (!row.querySelector('.uniom-rec')) {
                        var bar = el('div', 'uniom-rec');
                        bar.setAttribute('role', 'group');
                        bar.setAttribute('aria-label', T('medRecording', 'Recording'));
                        bar.appendChild(span('uniom-rec-dot'));
                        var bars = el('span', 'uniom-rec-bars');
                        for (var i = 0; i < 18; i++) { bars.appendChild(el('i')); }
                        bar.appendChild(bars);
                        bar.appendChild(span('uniom-rec-time', '0:00'));
                        bar.appendChild(span('uniom-rec-cap', T('medRecHint', 'Tap the mic to send, or cancel')));
                        var cancel = btn('uniom-rec-btn', T('cancel', 'Cancel'));
                        cancel.addEventListener('click', function () { stopRecording(false); });
                        var send = btn('uniom-rec-btn is-send', T('btnSend', 'Send'));
                        send.addEventListener('click', function () { stopRecording(true); });
                        bar.appendChild(cancel);
                        bar.appendChild(send);
                        row.insertBefore(bar, row.querySelector('#uniom-inbox-text'));
                }

                renderTray();
                ensureDropMask();
        }

        /* ------------------------------------------------------------------ */
        /* Drag & drop + paste                                                 */
        /* ------------------------------------------------------------------ */

        function dropHost() {
                return document.querySelector('.uniom-thread-body');
        }

        function ensureDropMask() {
                var host = dropHost();
                if (!host) { return; }
                // The mask is absolutely positioned, so its containing block has
                // to be the thread body and not whichever ancestor happens to be
                // positioned. Make that explicit instead of assuming it.
                if (window.getComputedStyle(host).position === 'static') {
                        host.style.position = 'relative';
                }
                if (host.querySelector('.uniom-drop-mask')) { return; }
                var mask = el('div', 'uniom-drop-mask');
                var inner = el('div', 'uniom-drop-inner');
                inner.appendChild(icon('clip'));
                inner.appendChild(span('', T('medDropHere', 'Drop files to attach')));
                inner.appendChild(el('small')).textContent = T('medDropHint', 'Photos, videos, documents — up to %d').replace('%d', trayMax());
                mask.appendChild(inner);
                host.appendChild(mask);
        }

        var dragDepth = 0;

        function hasFiles(e) {
                var dt = e.originalEvent && e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer : e.dataTransfer;
                if (!dt) { return false; }
                if (dt.types) {
                        for (var i = 0; i < dt.types.length; i++) {
                                if (dt.types[i] === 'Files') { return true; }
                        }
                }
                return false;
        }

        function droppedFiles(e) {
                var dt = e.originalEvent && e.originalEvent.dataTransfer ? e.originalEvent.dataTransfer : e.dataTransfer;
                if (!dt) { return []; }
                var out = [];
                if (dt.files && dt.files.length) {
                        for (var i = 0; i < dt.files.length; i++) { out.push(dt.files[i]); }
                }
                return out;
        }

        function bindDrop() {
                $(document).on('dragenter dragover', '.uniom-thread-view, .uniom-thread-body', function (e) {
                        if (!hasFiles(e)) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        if (e.type === 'dragenter') { dragDepth++; }
                        if (e.originalEvent) { e.originalEvent.dataTransfer.dropEffect = 'copy'; }
                        var mask = dropHost() ? dropHost().querySelector('.uniom-drop-mask') : null;
                        if (mask) { mask.classList.add('is-on'); }
                });

                $(document).on('dragleave', '.uniom-thread-view, .uniom-thread-body', function (e) {
                        if (!hasFiles(e)) { return; }
                        dragDepth = Math.max(0, dragDepth - 1);
                        if (dragDepth > 0) { return; }
                        var mask = dropHost() ? dropHost().querySelector('.uniom-drop-mask') : null;
                        if (mask) { mask.classList.remove('is-on'); }
                });

                $(document).on('drop', '.uniom-thread-view, .uniom-thread-body', function (e) {
                        var files = droppedFiles(e);
                        dragDepth = 0;
                        var mask = dropHost() ? dropHost().querySelector('.uniom-drop-mask') : null;
                        if (mask) { mask.classList.remove('is-on'); }
                        if (!files.length) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        addFiles(files);
                });
        }

        function bindPaste() {
                $(document).on('paste', '#uniom-inbox-text, .uniom-thread-view', function (e) {
                        var ev = e.originalEvent || e;
                        var cd = ev.clipboardData || window.clipboardData;
                        if (!cd || !cd.files || !cd.files.length) { return; }
                        var files = [];
                        for (var i = 0; i < cd.files.length; i++) { files.push(cd.files[i]); }
                        e.preventDefault();
                        addFiles(files);
                });
        }

        /* ------------------------------------------------------------------ */
        /* Bubble rendering                                                    */
        /* ------------------------------------------------------------------ */

        function arOf(media, fallback) {
                var w = Number(media.width) || 0;
                var h = Number(media.height) || 0;
                if (!w || !h) { return fallback; }
                var ar = w / h;
                return Math.min(1.85, Math.max(0.58, ar));
        }

        function ticketEntry(media, variant) {
                return entryOf(media, variant);
        }

        /** Image that loads its thumbnail first, then the full file on demand. */
        function photoNode(media, row) {
                var wrap = span('uniom-med is-photo');
                var target = el('button', 'uniom-med-photo');
                target.type = 'button';
                target.style.setProperty('--uniom-med-ar', String(arOf(media, 1.3333)));
                target.setAttribute('aria-label', T('medOpenImage', 'Open image'));

                var skeleton = span('uniom-med-skeleton');
                target.appendChild(skeleton);
                var img = el('img');
                img.alt = '';
                img.decoding = 'async';
                img.loading = 'lazy';
                target.appendChild(img);

                var zoom = span('uniom-med-zoom');
                zoom.appendChild(icon('zoom'));
                target.appendChild(zoom);

                wrap.appendChild(target);

                // Thumbnail first: 360 px from the server instead of a 3 MB original. Types
// the server cannot thumbnail (animated GIF, BMP) are fetched as they are.
                var mime = mimeOf(media);
                var thumbable = !(mime === 'image/gif' || mime === 'image/bmp' || mime === 'image/svg+xml');
                var ready = thumbable
                        ? mediaSrc(entryOf(media, 't')).then(function (url) {
                                img.src = url;
                        }, function () {
                                // No thumbnail (or no ticket): fall back to the file.
                                return mediaSrc(entryOf(media, '')).then(function (url) { img.src = url; });
                        })
                        : mediaSrc(entryOf(media, '')).then(function (url) { img.src = url; });

                ready.then(function () {
                        if (img.complete && img.naturalWidth) { removeNode(skeleton); }
                        img.addEventListener('load', function () { removeNode(skeleton); });
                }).catch(function () {
                        markUnavailable(target, skeleton);
                });

                img.addEventListener('error', function () {
                        if (img.getAttribute('data-fallback') === '1') {
                                markUnavailable(target, skeleton);
                                return;
                        }
                        img.setAttribute('data-fallback', '1');
                        mediaSrc(entryOf(media, '')).then(function (url) { img.src = url; }, function () {
                                markUnavailable(target, skeleton);
                        });
                });

                target.addEventListener('click', function () {
                        openLightbox(row, media);
                });
                return wrap;
        }

        function removeNode(node) {
                if (node && node.parentNode) { node.parentNode.removeChild(node); }
        }

        function markUnavailable(target, skeleton) {
                removeNode(skeleton);
                var host = target ? target.parentNode : null;
                removeNode(target);
                if (!host || host.querySelector('.uniom-med-unavailable')) { return; }
                host.appendChild(span('uniom-med-unavailable', T('medUnavailable', 'Attachment unavailable')));
        }

        /**
         * Video: a poster (or a plain dark card) plus a play glyph. Nothing is
         * downloaded here — the click opens the player, which streams the file
         * with Range requests. There is no ffmpeg on this platform, so a poster
         * only exists for videos this site sent.
         */
        function videoNode(media, row) {
                var wrap = span('uniom-med is-video');
                var target = el('button', 'uniom-med-video');
                target.type = 'button';
                target.style.setProperty('--uniom-med-ar', String(arOf(media, 1.7778)));
                target.setAttribute('aria-label', T('medPlayVideo', 'Play video'));

                var skeleton = span('uniom-med-skeleton');
                target.appendChild(skeleton);

                if (Number(media.duration) > 0) {
                        target.appendChild(span('uniom-med-dur', fmtDur(media.duration)));
                }
                var play = span('uniom-med-play');
                play.appendChild(icon('play'));
                target.appendChild(play);
                wrap.appendChild(target);

                if (media.poster) {
                        var poster = el('img');
                        poster.alt = '';
                        poster.className = 'uniom-med-poster';
                        mediaSrc(entryOf(media, 'p')).then(function (url) {
                                poster.src = url;
                                removeNode(skeleton);
                        }, function () {
                                removeNode(skeleton);
                        });
                        target.insertBefore(poster, target.firstChild);
                } else {
                        removeNode(skeleton);
                        target.classList.add('is-noposter');
                }

                target.addEventListener('click', function () {
                        openLightbox(row, media);
                });
                return wrap;
        }

        /** Voice / audio bubble: one player, seekable, speed 1/1.5/2. */
        function audioNode(media, isVoice) {
                var wrap = span('uniom-med is-audio' + (isVoice ? ' is-voice' : ''));
                var player = span('uniom-aud');
                var playBtn = iconBtn('uniom-aud-btn', 'play', T('play', 'Play'));
                var mid = span('uniom-aud-mid');
                var bar = span('uniom-aud-bar');
                bar.setAttribute('role', 'slider');
                bar.setAttribute('tabindex', '0');
                bar.setAttribute('aria-label', T('medSeek', 'Seek'));
                bar.setAttribute('aria-valuemin', '0');
                bar.setAttribute('aria-valuemax', '100');
                bar.setAttribute('aria-valuenow', '0');
                var track = span('uniom-aud-track');
                var fill = span('uniom-aud-fill');
                track.appendChild(fill);
                bar.appendChild(track);
                var meta = span('uniom-aud-meta');
                meta.appendChild(span('uniom-aud-time', fmtDur(media.duration)));
                if (!isVoice && media.file_name) {
                        meta.appendChild(span('uniom-aud-name', media.file_name));
                }
                mid.appendChild(bar);
                mid.appendChild(meta);
                var rate = btn('uniom-aud-rate', '1\u00d7', T('medSpeed', 'Playback speed'));
                rate.setAttribute('aria-label', T('medSpeed', 'Playback speed'));
                player.appendChild(playBtn);
                player.appendChild(mid);
                player.appendChild(rate);
                wrap.appendChild(player);

                var state = { media: media, node: player, fill: fill, bar: bar, time: meta.querySelector('.uniom-aud-time'), rateBtn: rate };

                playBtn.addEventListener('click', function () { toggleAudio(state); });
                rate.addEventListener('click', function (e) {
                        e.stopPropagation();
                        cycleRate(state);
                });

                var seek = function (e) {
                        var rect = bar.getBoundingClientRect();
                        var x = (e.clientX === undefined ? 0 : e.clientX) - rect.left;
                        var rtl = window.getComputedStyle(bar).direction === 'rtl';
                        var ratio = rect.width ? (rtl ? 1 - x / rect.width : x / rect.width) : 0;
                        ratio = Math.min(1, Math.max(0, ratio));
                        seekAudio(state, ratio);
                };
                bar.addEventListener('click', seek);
                bar.addEventListener('keydown', function (e) {
                        if (e.key === 'ArrowRight') {
                                e.preventDefault();
                                seekAudio(state, Math.min(1, currentRatio() + 0.05));
                        } else if (e.key === 'ArrowLeft') {
                                e.preventDefault();
                                seekAudio(state, Math.max(0, currentRatio() - 0.05));
                        } else if (e.key === ' ' || e.key === 'Enter') {
                                e.preventDefault();
                                toggleAudio(state);
                        }
                });

                function currentRatio() {
                        return audioState && audioState.state === state && audio.duration
                                ? audio.currentTime / audio.duration
                                : 0;
                }

                state.refresh = function () {
                        if (!audioState || audioState.state !== state) { return; }
                        // Streamed Ogg/WebM often reports Infinity until the whole
                        // file has arrived: fall back to the duration the message
                        // carries so the bar still moves.
                        var total = (isFinite(audio.duration) && audio.duration > 0)
                                ? audio.duration
                                : (Number(media.duration) || 0);
                        var r = total ? Math.min(1, audio.currentTime / total) : 0;
                        fill.style.width = (r * 100) + '%';
                        bar.setAttribute('aria-valuenow', String(Math.round(r * 100)));
                        state.time.textContent = fmtDur(audio.currentTime) + ' / ' + fmtDur(total);
                };
                state.reset = function () {
                        fill.style.width = '0%';
                        state.time.textContent = fmtDur(media.duration);
                        bar.setAttribute('aria-valuenow', '0');
                        setPlayingIcon(playBtn, false);
                        player.removeAttribute('data-state');
                };
                return wrap;
        }

        /** One shared <audio> so only one track ever plays. */
        var audio = document.createElement('audio');
        audio.preload = 'none';
        var audioState = null;
        var audioRate = 1;

        audio.addEventListener('timeupdate', function () {
                if (audioState && audioState.state.refresh) { audioState.state.refresh(); }
        });
        audio.addEventListener('loadedmetadata', function () {
                if (audioState && audioState.state.refresh) { audioState.state.refresh(); }
        });
        audio.addEventListener('durationchange', function () {
                if (audioState && audioState.state.refresh) { audioState.state.refresh(); }
        });
        audio.addEventListener('play', function () {
                if (audioState && !audio.paused) {
                        setPlayingIcon(audioState.state.node.querySelector('.uniom-aud-btn'), true);
                        audioState.state.node.setAttribute('data-state', 'playing');
                }
        });
        audio.addEventListener('pause', function () {
                // A pause fired by the track we just left arrives after the next
                // one started: only mirror it when playback really stopped.
                if (audioState && audio.paused) {
                        setPlayingIcon(audioState.state.node.querySelector('.uniom-aud-btn'), false);
                        audioState.state.node.removeAttribute('data-state');
                }
        });
        audio.addEventListener('ended', function () {
                if (audioState) {
                        audioState.state.reset();
                        audioState = null;
                }
        });
        audio.addEventListener('error', function () {
                CTX.toast(T('medAudioFail', 'This audio could not be played.'), 'bad');
        });

        function setPlayingIcon(node, playing) {
                if (!node) { return; }
                while (node.firstChild) { node.removeChild(node.firstChild); }
                node.appendChild(icon(playing ? 'pause' : 'play'));
                node.setAttribute('aria-label', playing ? T('medPause', 'Pause') : T('play', 'Play'));
        }

        function toggleAudio(state) {
                if (audioState && audioState.state === state) {
                        if (audio.paused) { audio.play(); } else { audio.pause(); }
                        return;
                }
                if (audioState && audioState.state !== state) {
                        var previous = audioState.state;
                        // Drop the old binding first: the pause and timeupdate
                        // events it fires arrive after this tick and must not
                        // repaint the track we just left.
                        audioState = null;
                        audio.pause();
                        audio.removeAttribute('src');
                        previous.reset();
                }
                mediaSrc(entryOf(state.media, '')).then(function (url) {
                        audioState = { state: state, url: url };
                        audio.src = url;
                        audio.playbackRate = audioRate;
                        audio.play().catch(function () {
                                CTX.toast(T('medAudioFail', 'This audio could not be played.'), 'bad');
                        });
                }, function () {
                        CTX.toast(T('medUnavailable', 'Attachment unavailable'), 'bad');
                });
        }

        function seekAudio(state, ratio) {
                if (!audioState || audioState.state !== state) {
                        // Not loaded yet: start it, then seek once metadata is in.
                        // Leaving another track first mirrors toggleAudio: its
                        // bubble must not keep the pause icon.
                        if (audioState) {
                                var previous = audioState.state;
                                audioState = null;
                                audio.pause();
                                audio.removeAttribute('src');
                                previous.reset();
                        }
                        mediaSrc(entryOf(state.media, '')).then(function (url) {
                                audioState = { state: state, url: url };
                                audio.src = url;
                                audio.playbackRate = audioRate;
                                audio.addEventListener('loadedmetadata', function once() {
                                        audio.removeEventListener('loadedmetadata', once);
                                        if (audio.duration) { audio.currentTime = audio.duration * ratio; }
                                });
                                audio.play().catch(function () {});
                        });
                        return;
                }
                if (audio.duration) { audio.currentTime = audio.duration * ratio; }
        }

        function cycleRate(state) {
                var rates = [1, 1.5, 2];
                var next = rates[(rates.indexOf(audioRate) + 1) % rates.length];
                audioRate = next;
                state.rateBtn.textContent = String(next).replace('.', isFa() ? '\u066b' : '.') + '\u00d7';
                if (audioState && audioState.state === state) { audio.playbackRate = next; }
        }

        /** Document card with a MIME badge, name, size and a download link. */
        function documentNode(media, row) {
                var wrap = span('uniom-med is-doc');
                var card = el('span', 'uniom-doc');
                card.setAttribute('role', 'button');
                card.tabIndex = 0;
                card.setAttribute('aria-label', T('medOpenFile', 'Open file') + ': ' + (media.file_name || T('fileLabel', 'File')));

                var ext = extOf(media.file_name) || 'bin';
                var tone = 'is-doc';
                if (ext === 'pdf') { tone = 'is-pdf'; } else if (['xls', 'xlsx', 'csv'].indexOf(ext) >= 0) { tone = 'is-xls'; }
                else if (['zip', 'rar', '7z', 'gz'].indexOf(ext) >= 0) { tone = 'is-zip'; }
                else if (IMAGE_EXT.indexOf(ext) >= 0) { tone = 'is-img'; }
                else if (AUDIO_EXT.indexOf(ext) >= 0) { tone = 'is-aud'; }

                card.appendChild(span('uniom-doc-badge ' + tone, ext.slice(0, 4)));

                var meta = span('uniom-doc-meta');
                meta.appendChild(span('uniom-doc-name', media.file_name || T('fileLabel', 'File')));
                meta.appendChild(span('uniom-doc-sub', fmtBytes(media.file_size)));
                card.appendChild(meta);

                var dl = el('a', 'uniom-doc-act');
                dl.setAttribute('aria-label', T('medDownload', 'Download'));
                dl.setAttribute('title', T('medDownload', 'Download'));
                dl.setAttribute('href', '#');
                dl.appendChild(icon('download'));
                dl.addEventListener('click', function (e) {
                        e.preventDefault();
                        e.stopPropagation();
                        mediaSrc(entryOf(media, ''), { dl: true }).then(function (url) {
                                window.open(url, '_blank', 'noopener');
                        });
                });
                card.appendChild(dl);

                var open = function () { openPreview(media); };
                card.addEventListener('click', open);
                card.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter' || e.key === ' ') {
                                e.preventDefault();
                                open();
                        }
                });
                wrap.appendChild(card);
                return wrap;
        }

        /** Sticker: video stickers play, animated .tgs degrade to a still. */
        function stickerNode(media) {
                var wrap = span('uniom-med is-sticker');
                var mime = mimeOf(media);

                if (Number(media.is_video) || isVideoMime(mime)) {
                        var holder = el('video');
                        holder.muted = true;
                        holder.loop = true;
                        holder.autoplay = true;
                        holder.playsInline = true;
                        holder.preload = 'metadata';
                        holder.setAttribute('aria-label', T('medSticker', 'Sticker'));
                        mediaSrc(entryOf(media, '')).then(function (url) { holder.src = url; }, function () {});
                        wrap.appendChild(holder);
                        return wrap;
                }

                if (media.thumb) {
                        var still = el('span', 'uniom-med-sticker-btn');
                        var img = el('img');
                        img.alt = T('medSticker', 'Sticker');
                        img.loading = 'lazy';
                        still.appendChild(img);
                        wrap.appendChild(still);
                        // A thumb that resolves but does not decode (deleted file
                        // behind a valid ticket) must not leave a broken image.
                        img.addEventListener('error', function () {
                                removeNode(still);
                                if (!wrap.querySelector('.uniom-med-tgs')) { wrap.appendChild(tgsNote(media)); }
                        });
                        mediaSrc({ c: credential(), f: String(media.thumb), l: '', n: '', m: 'image/jpeg', k: '' })
                                .then(function (url) { img.src = url; }, function () {
                                        removeNode(still);
                                        wrap.appendChild(tgsNote(media));
                                });
                        return wrap;
                }

                wrap.appendChild(tgsNote(media));
                return wrap;
        }

        function tgsNote(media) {
                var note = span('uniom-med-tgs');
                note.appendChild(icon('doc'));
                note.appendChild(span('', T('medAnimatedSticker', 'Animated sticker')));
                var link = el('a', '');
                link.href = '#';
                link.textContent = T('medDownload', 'Download');
                link.addEventListener('click', function (e) {
                        e.preventDefault();
                        mediaSrc(entryOf(media, ''), { dl: true }).then(function (url) {
                                window.open(url, '_blank', 'noopener');
                        });
                });
                note.appendChild(link);
                return note;
        }

        /** Optimistic bubble: local preview + progress ring + abort. */
        function pendingNode(row, media, item) {
                var frame = span('uniom-med' + (item.kind === 'photo' ? ' is-photo' : ' is-doc'));
                var localPreview = item.objectUrl || (media && media.__preview) || '';

                if (item.kind === 'photo' && localPreview) {
                        var box = el('button', 'uniom-med-photo');
                        box.type = 'button';
                        box.disabled = true;
                        box.style.setProperty('--uniom-med-ar', '1.3333');
                        var img = el('img');
                        img.alt = '';
                        img.src = localPreview;
                        box.appendChild(img);
                        frame.appendChild(box);
                } else if (item.kind === 'video' && localPreview) {
                        var vbox = el('button', 'uniom-med-video');
                        vbox.type = 'button';
                        vbox.disabled = true;
                        var vid = el('video');
                        vid.muted = true;
                        vid.preload = 'metadata';
                        vid.src = localPreview;
                        vbox.appendChild(vid);
                        frame.appendChild(vbox);
                } else {
                        var card = span('uniom-doc');
                        var ext = extOf(item.name) || 'bin';
                        card.appendChild(span('uniom-doc-badge is-doc', ext.slice(0, 4)));
                        var meta = span('uniom-doc-meta');
                        meta.appendChild(span('uniom-doc-name', item.name));
                        meta.appendChild(span('uniom-doc-sub', fmtBytes(item.size)));
                        card.appendChild(meta);
                        frame.appendChild(card);
                }

                var pct = Math.max(0, Math.min(100, Number(item.progress) || 0));
                var r = 24;
                var circumference = 2 * Math.PI * r;
                var ring = span('uniom-med-ring');
                ring.setAttribute('aria-label', F(T('medUploadingPct', 'Uploading %d%%'), pct));
                var svg = document.createElementNS(SVG_NS, 'svg');
                svg.setAttribute('viewBox', '0 0 54 54');
                svg.setAttribute('aria-hidden', 'true');
                var bgCircle = document.createElementNS(SVG_NS, 'circle');
                bgCircle.setAttribute('class', 'uniom-med-ring-bg');
                bgCircle.setAttribute('cx', '27');
                bgCircle.setAttribute('cy', '27');
                bgCircle.setAttribute('r', String(r));
                var progCircle = document.createElementNS(SVG_NS, 'circle');
                progCircle.setAttribute('class', 'uniom-med-ring-prog');
                progCircle.setAttribute('cx', '27');
                progCircle.setAttribute('cy', '27');
                progCircle.setAttribute('r', String(r));
                progCircle.setAttribute('stroke-dasharray', String(circumference));
                progCircle.setAttribute('stroke-dashoffset', String(circumference * (1 - pct / 100)));
                svg.appendChild(bgCircle);
                svg.appendChild(progCircle);
                ring.appendChild(svg);
                ring.appendChild(span('uniom-med-ring-pct', pct + '%'));
                var abort = btn('uniom-med-abort', '', T('medCancelUpload', 'Cancel upload'));
                abort.setAttribute('aria-label', T('medCancelUpload', 'Cancel upload'));
                abort.addEventListener('click', function (e) {
                        e.preventDefault();
                        e.stopPropagation();
                        abortUpload(row.client_msg_id);
                });
                ring.appendChild(abort);
                frame.appendChild(ring);

                return frame;
        }

        /** Row that still has to be fetched (auto-download gate). */
        function deferredNode(media, row, reason) {
                var wrap = span('uniom-med is-deferred');
                var card = el('span', 'uniom-doc');
                card.setAttribute('role', 'button');
                card.tabIndex = 0;
                card.setAttribute('aria-label', T('medLoad', 'Load this file'));
                card.appendChild(span('uniom-doc-badge is-doc', (extOf(media.file_name) || 'file').slice(0, 4)));
                var meta = span('uniom-doc-meta');
                meta.appendChild(span('uniom-doc-name', media.file_name || kindLabel(media.kind || 'document')));
                meta.appendChild(span('uniom-doc-sub', fmtBytes(media.file_size) + ' · ' + reason));
                card.appendChild(meta);
                var act = span('uniom-doc-act');
                act.appendChild(icon('download'));
                card.appendChild(act);
                var load = function () {
                        state.autoLoad[CTX.keyOf(row)] = true;
                        CTX.rebuild(CTX.keyOf(row));
                };
                card.addEventListener('click', load);
                card.addEventListener('keydown', function (e) {
                        if (e.key === 'Enter' || e.key === ' ') {
                                e.preventDefault();
                                load();
                        }
                });
                wrap.appendChild(card);
                return wrap;
        }

        var state = { autoLoad: {} };

        /** Auto-download gate: thumbnails for images, everything else on demand. */
        function shouldAutoLoad(kind, media) {
                var policy = String(CFG.autodownload || 'images');
                if (policy === 'none') { return false; }
                // Byte ceiling from the in-inbox settings panel (0 = no cap).
                var cap = Number(CFG.autodownloadMax) || 0;
                var size = Number(media && media.file_size) || 0;
                if (cap > 0 && size > cap) { return false; }
                if (policy === 'all') { return true; }
                return kind === 'photo' || kind === 'sticker' || kind === 'animation';
        }

        function renderMedia(payload) {
                var row = payload.row || {};
                var media = parseMedia(row);
                if (!media) { return undefined; }
                var kind = String(media.kind || 'document');

                // Location and contact stay with the core renderer.
                if (kind === 'location' || kind === 'contact') { return undefined; }

                var cmid = String(row.client_msg_id || row.__cmid || '');
                var item = cmid ? pending[cmid] : null;
                var node;

                if (row.__pending || item) {
                        node = pendingNode(row, media, item || {
                                kind: kind,
                                name: media.file_name || kindLabel(kind),
                                size: media.file_size,
                                objectUrl: media.__preview || '',
                                progress: 0
                        });
                        payload.el.appendChild(node);
                        return true;
                }

                var key = CTX.keyOf ? CTX.keyOf(row) : '';
                // Only kinds that fetch bytes on render are gated. A video or a
                // document bubble loads nothing until the reader asks for it.
                var gated = kind === 'photo' || kind === 'sticker' || kind === 'animation';
                if (gated && !state.autoLoad[key] && !shouldAutoLoad(kind, media)) {
                        payload.el.appendChild(deferredNode(media, row, T('medTapToLoad', 'Tap to load')));
                        return true;
                }

                if (kind === 'photo') {
                        node = photoNode(media, row);
                } else if (kind === 'video' || kind === 'video_note' || kind === 'animation') {
                        var mime = mimeOf(media);
                        if (kind === 'animation' && /gif/.test(mime) && !isVideoMime(mime)) {
                                node = photoNode(media, row);
                        } else {
                                node = videoNode(media, row);
                        }
                } else if (kind === 'voice' || kind === 'audio') {
                        node = audioNode(media, kind === 'voice');
                } else if (kind === 'sticker') {
                        node = stickerNode(media);
                } else {
                        node = documentNode(media, row);
                }

                if (!node) { return undefined; }
                payload.el.appendChild(node);
                return true;
        }

        /* ------------------------------------------------------------------ */
        /* Lightbox (gallery + video player)                                   */
        /* ------------------------------------------------------------------ */

        var lb = { node: null, items: [], index: 0, zoom: 1, returnFocus: null };

        function visualItems() {
                var out = [];
                var msgs = CTX.messages ? CTX.messages() : [];
                for (var i = 0; i < msgs.length; i++) {
                        var media = parseMedia(msgs[i]);
                        if (!media) { continue; }
                        var kind = String(media.kind || '');
                        if (kind === 'photo') {
                                out.push({ row: msgs[i], media: media, kind: 'photo' });
                        } else if (kind === 'video' || kind === 'animation' || kind === 'video_note') {
                                if (kind === 'animation' && /gif/.test(mimeOf(media))) { continue; }
                                out.push({ row: msgs[i], media: media, kind: 'video' });
                        }
                }
                return out;
        }

        function openLightbox(row, media) {
                var items = visualItems();
                var index = 0;
                var key = CTX.keyOf ? CTX.keyOf(row) : '';
                for (var i = 0; i < items.length; i++) {
                        if (CTX.keyOf(items[i].row) === key) { index = i; break; }
                }
                if (!items.length) {
                        items = [{ row: row, media: media, kind: String(media.kind || 'photo') === 'photo' ? 'photo' : 'video' }];
                        index = 0;
                }
                lb.items = items;
                lb.index = index;
                lb.zoom = 1;
                lb.returnFocus = document.activeElement;
                renderLightbox();
        }

        function closeLightbox() {
                teardownLightbox();
                if (lb.returnFocus && lb.returnFocus.focus) {
                        try { lb.returnFocus.focus(); } catch (e) {}
                }
                lb.returnFocus = null;
        }

        /** Remove the overlay without touching the focus that opened it. */
        function teardownLightbox() {
                document.removeEventListener('keydown', onLightboxKey, true);
                if (lb.node && lb.node.parentNode) {
                        var video = lb.node.querySelector('video');
                        if (video) { try { video.pause(); } catch (e) {} }
                        lb.node.parentNode.removeChild(lb.node);
                }
                lb.node = null;
        }

        function renderLightbox() {
                teardownLightbox();
                var current = lb.items[lb.index];
                if (!current) { return; }

                var overlay = el('div', 'uniom-lb');
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.setAttribute('aria-label', current.kind === 'video'
                        ? T('medVideo', 'Video')
                        : T('medPhoto', 'Photo'));

                var shell = el('div', 'uniom-lb-shell');

                var head = el('div', 'uniom-lb-head');
                var title = el('div', 'uniom-lb-title');
                title.appendChild(el('strong')).textContent = senderLabel(current.row);
                title.appendChild(el('span')).textContent = String(current.row.created || '');
                head.appendChild(title);
                head.appendChild(span('uniom-lb-count', (lb.index + 1) + ' / ' + lb.items.length));

                var dlBtn = el('a', 'uniom-lb-btn');
                dlBtn.setAttribute('aria-label', T('medDownload', 'Download'));
                dlBtn.setAttribute('title', T('medDownload', 'Download'));
                dlBtn.href = '#';
                dlBtn.appendChild(icon('download'));
                dlBtn.addEventListener('click', function (e) {
                        e.preventDefault();
                        mediaSrc(entryOf(current.media, ''), { dl: true }).then(function (url) {
                                window.open(url, '_blank', 'noopener');
                        });
                });
                head.appendChild(dlBtn);

                var closeBtn = iconBtn('uniom-lb-btn', 'close', T('close', 'Close'));
                closeBtn.addEventListener('click', closeLightbox);
                head.appendChild(closeBtn);
                shell.appendChild(head);

                var stage = el('div', 'uniom-lb-stage');
                if (current.kind === 'photo') {
                        stage.appendChild(buildLightboxImage(current));
                        stage.appendChild(navButton('prev'));
                        stage.appendChild(navButton('next'));
                } else {
                        stage.appendChild(buildVideoPlayer(current));
                }
                shell.appendChild(stage);

                var foot = el('div', 'uniom-lb-foot');
                foot.appendChild(span('uniom-lb-cap', String(current.row.text || '').replace(/^\[.*\]$/, '')));
                shell.appendChild(foot);

                overlay.appendChild(shell);
                overlay.addEventListener('click', function (e) {
                        if (e.target === overlay || e.target === shell || e.target === stage) { closeLightbox(); }
                });
                document.body.appendChild(overlay);
                lb.node = overlay;
                closeBtn.focus();

                // The document listens while a lightbox is open, so the keyboard
                // works even when the focused node is the video surface.
                document.addEventListener('keydown', onLightboxKey, true);
        }

        function senderLabel(row) {
                if (row.direction === 'out') { return T('you', 'You'); }
                var th = CTX.thread();
                return String(row.sender_name || (th && th.chat_title) || '');
        }

        function navButton(dir) {
                var node = iconBtn('uniom-lb-nav uniom-lb-' + dir, dir, dir === 'prev' ? T('medPrev', 'Previous') : T('medNext', 'Next'));
                node.addEventListener('click', function (e) {
                        e.stopPropagation();
                        stepGallery(dir === 'prev' ? -1 : 1);
                });
                return node;
        }

        function stepGallery(delta) {
                if (!lb.items.length) { return; }
                var next = lb.index + delta;
                if (next < 0) { next = lb.items.length - 1; }
                if (next >= lb.items.length) { next = 0; }
                lb.index = next;
                lb.zoom = 1;
                renderLightbox();
        }

        function buildLightboxImage(current) {
                var img = el('img', 'uniom-lb-img');
                img.alt = '';
                img.draggable = false;
                mediaSrc(entryOf(current.media, '')).then(function (url) { img.src = url; }, function () {
                        img.alt = T('medUnavailable', 'Attachment unavailable');
                });

                img.addEventListener('click', function () {
                        lb.zoom = lb.zoom === 1 ? 2 : 1;
                        img.classList.toggle('is-zoomed', lb.zoom > 1);
                        img.style.transform = 'scale(' + lb.zoom + ')';
                });
                img.addEventListener('wheel', function (e) {
                        e.preventDefault();
                        var delta = e.deltaY < 0 ? 0.25 : -0.25;
                        lb.zoom = Math.min(3, Math.max(0.5, lb.zoom + delta));
                        img.style.transform = 'scale(' + lb.zoom + ')';
                }, { passive: false });
                return img;
        }

        function buildVideoPlayer(current) {
                var shell = el('div', 'uniom-vp');
                var video = el('video');
                video.playsInline = true;
                video.preload = 'metadata';
                video.setAttribute('aria-label', T('medVideo', 'Video'));
                shell.appendChild(video);

                var ctl = el('div', 'uniom-vp-ctl');
                var playBtn = iconBtn('uniom-vp-btn', 'play', T('play', 'Play'));
                var back = iconBtn('uniom-vp-btn', 'back10', T('medBack10', 'Back 10 seconds'));
                var fwd = iconBtn('uniom-vp-btn', 'fwd10', T('medFwd10', 'Forward 10 seconds'));
                var seek = el('div', 'uniom-vp-seek');
                seek.setAttribute('role', 'slider');
                seek.tabIndex = 0;
                seek.setAttribute('aria-label', T('medSeek', 'Seek'));
                seek.setAttribute('aria-valuemin', '0');
                seek.setAttribute('aria-valuemax', '100');
                seek.setAttribute('aria-valuenow', '0');
                var track = el('div', 'uniom-vp-track');
                var buf = span('uniom-vp-buf');
                track.appendChild(buf);
                seek.appendChild(track);
                var fill = span('uniom-vp-fill');
                seek.appendChild(fill);
                var time = span('uniom-vp-time', '0:00 / 0:00');
                var rate = btn('uniom-vp-rate', '1\u00d7', T('medSpeed', 'Playback speed'));
                var pip = iconBtn('uniom-vp-btn', 'pip', T('medPip', 'Picture in picture'));
                var full = iconBtn('uniom-vp-btn', 'full', T('medFullscreen', 'Fullscreen'));

                ctl.appendChild(playBtn);
                ctl.appendChild(back);
                ctl.appendChild(fwd);
                ctl.appendChild(seek);
                ctl.appendChild(time);
                ctl.appendChild(rate);
                ctl.appendChild(pip);
                ctl.appendChild(full);
                shell.appendChild(ctl);

                mediaSrc(entryOf(current.media, '')).then(function (url) {
                        video.src = url;
                        video.play().catch(function () {});
                }, function () {
                        CTX.toast(T('medUnavailable', 'Attachment unavailable'), 'bad');
                });

                var rates = [0.5, 1, 1.25, 1.5, 2];
                var rateIndex = 1;

                var sync = function () {
                        // A streamed file reports Infinity until it is fully
                        // buffered: show elapsed time and an empty bar instead
                        // of dividing by infinity.
                        var d = isFinite(video.duration) ? video.duration : 0;
                        var r = d ? video.currentTime / d : 0;
                        fill.style.width = (r * 100) + '%';
                        seek.setAttribute('aria-valuenow', String(Math.round(r * 100)));
                        time.textContent = fmtDur(video.currentTime) + ' / ' + (d ? fmtDur(d) : '--:--');
                        if (video.buffered && video.buffered.length) {
                                var end = video.buffered.end(video.buffered.length - 1);
                                buf.style.width = (d ? (end / d * 100) : 0) + '%';
                        }
                };
                video.addEventListener('timeupdate', sync);
                video.addEventListener('loadedmetadata', sync);
                video.addEventListener('progress', sync);
                video.addEventListener('play', function () { setPlayingIcon(playBtn, true); });
                video.addEventListener('pause', function () { setPlayingIcon(playBtn, false); });

                playBtn.addEventListener('click', function () {
                        if (video.paused) { video.play(); } else { video.pause(); }
                });
                back.addEventListener('click', function () { video.currentTime = Math.max(0, video.currentTime - 10); });
                fwd.addEventListener('click', function () {
                        var end = isFinite(video.duration) ? video.duration : (video.seekable.length ? video.seekable.end(0) : 0);
                        video.currentTime = end ? Math.min(end, video.currentTime + 10) : video.currentTime + 10;
                });
                rate.addEventListener('click', function () {
                        rateIndex = (rateIndex + 1) % rates.length;
                        video.playbackRate = rates[rateIndex];
                        rate.textContent = String(rates[rateIndex]).replace('.', isFa() ? '\u066b' : '.') + '\u00d7';
                });
                full.addEventListener('click', function () {
                        if (video.requestFullscreen) { video.requestFullscreen(); }
                        else if (video.webkitEnterFullscreen) { video.webkitEnterFullscreen(); }
                });
                if (document.pictureInPictureEnabled && video.requestPictureInPicture) {
                        pip.addEventListener('click', function () {
                                if (document.pictureInPictureElement) { document.exitPictureInPicture(); }
                                else { video.requestPictureInPicture(); }
                        });
                } else {
                        pip.disabled = true;
                        pip.setAttribute('title', T('medPipUnavailable', 'Picture in picture is not available'));
                }

                var seekTo = function (e) {
                        var rect = seek.getBoundingClientRect();
                        var x = (e.clientX === undefined ? 0 : e.clientX) - rect.left;
                        var rtl = window.getComputedStyle(seek).direction === 'rtl';
                        var ratio = rect.width ? (rtl ? 1 - x / rect.width : x / rect.width) : 0;
                        if (video.duration) { video.currentTime = video.duration * Math.min(1, Math.max(0, ratio)); }
                };
                var dragging = false;
                seek.addEventListener('pointerdown', function (e) {
                        dragging = true;
                        seekTo(e);
                        seek.setPointerCapture && seek.setPointerCapture(e.pointerId);
                });
                seek.addEventListener('pointermove', function (e) { if (dragging) { seekTo(e); } });
                seek.addEventListener('pointerup', function () { dragging = false; });
                seek.addEventListener('keydown', function (e) {
                        if (e.key === 'ArrowRight') { e.preventDefault(); video.currentTime += 5; }
                        if (e.key === 'ArrowLeft') { e.preventDefault(); video.currentTime -= 5; }
                        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); playBtn.click(); }
                });

                // Controls fade while playing, and always come back on hover.
                var idle = null;
                var wake = function () {
                        ctl.setAttribute('data-idle', '0');
                        clearTimeout(idle);
                        idle = setTimeout(function () {
                                if (!video.paused) { ctl.setAttribute('data-idle', '1'); }
                        }, 2600);
                };
                shell.addEventListener('mousemove', wake);
                shell.addEventListener('pointerdown', wake);
                wake();

                return shell;
        }

        function onLightboxKey(e) {
                var video = lb.node ? lb.node.querySelector('video') : null;
                var k = e.key;

                if (k === 'Escape') {
                        e.preventDefault();
                        closeLightbox();
                        return;
                }
                if (k === 'Tab' && lb.node) {
                        var focusables = lb.node.querySelectorAll('button, a[href], [tabindex="0"]');
                        if (!focusables.length) { return; }
                        var first = focusables[0];
                        var last = focusables[focusables.length - 1];
                        if (e.shiftKey && document.activeElement === first) {
                                e.preventDefault();
                                last.focus();
                        } else if (!e.shiftKey && document.activeElement === last) {
                                e.preventDefault();
                                first.focus();
                        }
                        return;
                }

                var rtl = document.documentElement.getAttribute('dir') === 'rtl';
                if (k === 'ArrowRight' || k === 'ArrowLeft') {
                        if (video) {
                                e.preventDefault();
                                video.currentTime += (k === 'ArrowRight' ? 10 : -10);
                                return;
                        }
                        if (lb.items.length < 2) { return; }
                        e.preventDefault();
                        var forward = k === 'ArrowRight';
                        if (rtl) { forward = !forward; }
                        stepGallery(forward ? 1 : -1);
                        return;
                }
                if (k === ' ' && video) {
                        e.preventDefault();
                        if (video.paused) { video.play(); } else { video.pause(); }
                }
        }

        /* ------------------------------------------------------------------ */
        /* Document preview                                                    */
        /* ------------------------------------------------------------------ */

        var preview = { node: null, returnFocus: null };

        function openPreview(media) {
                closePreview();
                preview.returnFocus = document.activeElement;

                var overlay = el('div', 'uniom-pv');
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.setAttribute('aria-label', media.file_name || T('fileLabel', 'File'));

                var card = el('div', 'uniom-pv-card');
                var head = el('div', 'uniom-pv-head');
                head.appendChild(span('uniom-pv-name', media.file_name || T('fileLabel', 'File')));

                var openBtn = el('a', 'uniom-lb-btn');
                openBtn.href = '#';
                openBtn.setAttribute('aria-label', T('medOpenNewTab', 'Open in a new tab'));
                openBtn.setAttribute('title', T('medOpenNewTab', 'Open in a new tab'));
                openBtn.appendChild(icon('open'));
                openBtn.addEventListener('click', function (e) {
                        e.preventDefault();
                        mediaSrc(entryOf(media, '')).then(function (url) { window.open(url, '_blank', 'noopener'); });
                });
                head.appendChild(openBtn);

                var dl = el('a', 'uniom-lb-btn');
                dl.href = '#';
                dl.setAttribute('aria-label', T('medDownload', 'Download'));
                dl.setAttribute('title', T('medDownload', 'Download'));
                dl.appendChild(icon('download'));
                dl.addEventListener('click', function (e) {
                        e.preventDefault();
                        mediaSrc(entryOf(media, ''), { dl: true }).then(function (url) { window.open(url, '_blank', 'noopener'); });
                });
                head.appendChild(dl);

                var close = iconBtn('uniom-lb-btn', 'close', T('close', 'Close'));
                close.addEventListener('click', closePreview);
                head.appendChild(close);
                card.appendChild(head);

                var body = el('div', 'uniom-pv-body');
                card.appendChild(body);
                overlay.appendChild(card);

                overlay.addEventListener('click', function (e) {
                        if (e.target === overlay) { closePreview(); }
                });

                document.body.appendChild(overlay);
                preview.node = overlay;
                close.focus();
                // Esc and the focus trap live on the document while the modal is
                // open: focus can sit on the frame or the preview body, where the
                // overlay node would never hear the key.
                document.addEventListener('keydown', onPreviewKey, true);

                var mime = mimeOf(media);
                var ext = extOf(media.file_name);
                var kind = 'download';

                if (isImageMime(mime) || IMAGE_EXT.indexOf(ext) >= 0) { kind = 'image'; }
                else if (mime === 'application/pdf' || ext === 'pdf') { kind = 'pdf'; }
                else if (/^text\//.test(mime) || ['txt', 'csv', 'json', 'md', 'log', 'xml', 'yml', 'yaml', 'ini'].indexOf(ext) >= 0) { kind = 'text'; }

                if (kind === 'image') {
                        var img = el('img');
                        img.alt = media.file_name || '';
                        mediaSrc(entryOf(media, '')).then(function (url) { img.src = url; });
                        body.appendChild(img);
                } else if (kind === 'pdf') {
                        var frame = el('iframe');
                        frame.setAttribute('title', media.file_name || 'PDF');
                        mediaSrc(entryOf(media, '')).then(function (url) { frame.src = url; });
                        body.appendChild(frame);
                } else if (kind === 'text') {
                        var pre = el('pre');
                        pre.textContent = T('medLoading', 'Loading…');
                        body.appendChild(pre);
                        mediaSrc(entryOf(media, '')).then(function (url) {
                                return fetch(url, { credentials: 'same-origin' });
                        }).then(function (res) {
                                return res.text();
                        }).then(function (text) {
                                pre.textContent = String(text || '').slice(0, 120000);
                        }).catch(function () {
                                pre.textContent = T('medPreviewUnavailable', 'Preview is not available for this file type. Download it to view.');
                        });
                } else {
                        body.appendChild(span('uniom-pv-empty', T('medPreviewUnavailable', 'Preview is not available for this file type. Download it to view.')));
                }
        }

        function closePreview() {
                document.removeEventListener('keydown', onPreviewKey, true);
                if (preview.node && preview.node.parentNode) { preview.node.parentNode.removeChild(preview.node); }
                preview.node = null;
                if (preview.returnFocus && preview.returnFocus.focus) {
                        try { preview.returnFocus.focus(); } catch (e) {}
                }
                preview.returnFocus = null;
        }

        /** Esc closes, Tab cycles inside the preview card. */
        function onPreviewKey(e) {
                if (!preview.node) { return; }
                if (e.key === 'Escape') {
                        e.preventDefault();
                        closePreview();
                        return;
                }
                if (e.key !== 'Tab') { return; }
                var focusables = preview.node.querySelectorAll('button, a[href], iframe, [tabindex="0"]');
                if (!focusables.length) { return; }
                var first = focusables[0];
                var last = focusables[focusables.length - 1];
                if (e.shiftKey && document.activeElement === first) {
                        e.preventDefault();
                        last.focus();
                } else if (!e.shiftKey && document.activeElement === last) {
                        e.preventDefault();
                        first.focus();
                }
        }

        /* ------------------------------------------------------------------ */
        /* Composer-button registration + events                               */
        /* ------------------------------------------------------------------ */

        if (typeof CTX.registerComposerButton === 'function') {
                CTX.registerComposerButton({
                        id: 'media',
                        label: T('attach', 'Attach file'),
                        icon: 'clip',
                        order: 20,
                        onClick: function () {
                                var picker = document.getElementById('uniom-media-input');
                                if (picker) { picker.click(); }
                        }
                });
                CTX.registerComposerButton({
                        id: 'voice',
                        label: T('medRecord', 'Record a voice message'),
                        icon: 'mic',
                        order: 21,
                        onClick: function () {
                                if (rec.stream) { stopRecording(true); } else { startRecording(); }
                        }
                });
        }

        CTX.hooks.add('renderMessageMedia', renderMedia);

        CTX.hooks.add('threadRendered', function () {
                var th = thread();
                var sig = th ? String(th.credential_id) + '|' + String(th.chat_id) : '';
                if (sig !== tray.sig) {
                        // Staged files belong to the conversation they were picked in.
                        if (tray.items.length) { clearTray(); }
                        tray.sig = sig;
                        tray.node = null;
                }
                installComposer();
        });

        $(function () {
                if (!$('#uniom-inbox-msgs, #uniom-threads').length) { return; }

                // The send button sends staged files when the composer is empty.
                document.addEventListener('click', function (e) {
                        var target = e.target && e.target.closest ? e.target.closest('#uniom-inbox-send') : null;
                        if (!target || !tray.items.length) { return; }
                        e.preventDefault();
                        e.stopPropagation();
                        flushTray();
                }, true);

                // Media rows carry their own retry/cancel: never let the text
                // path handle them.
                document.addEventListener('click', function (e) {
                        var hit = e.target && e.target.closest ? e.target.closest('#uniom-inbox-msgs [data-act]') : null;
                        if (!hit) { return; }
                        var rowEl = hit.closest('.uniom-msg-row');
                        if (!rowEl) { return; }
                        var key = String(rowEl.getAttribute('data-key') || '');
                        if (key.indexOf('pending-') !== 0) { return; }
                        var cmid = key.slice('pending-'.length);
                        var item = pending[cmid];
                        e.preventDefault();
                        e.stopPropagation();
                        if (hit.getAttribute('data-act') === 'cancel') {
                                abortUpload(cmid);
                                return;
                        }
                        if (item) {
                                // Retry: drop the failed bubble and upload again.
                                CTX.removeRows([key]);
                                delete pending[cmid];
                                startUpload(item, item.caption || '');
                        }
                }, true);

                bindDrop();
                bindPaste();
                installComposer();

                // Re-install when the thread view is replaced by another tab.
                var observer = new MutationObserver(function () {
                        if (!composerRow()) { return; }
                        if (!composerRow().querySelector('.uniom-med-btn')) { installComposer(); }
                });
                var host = document.querySelector('#uniom-thread-view');
                if (host) { observer.observe(host, { childList: true, subtree: true }); }
        });
})(jQuery);
