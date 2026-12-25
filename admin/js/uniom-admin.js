/**
 * Uniom Connect — admin JS.
 *
 * Security rule: every value coming from the Uniom API or the DB is rendered
 * with .text() or escaped — never .html() with remote data.
 */
(function ($) {
        'use strict';

        var Ajax = (window.UniomAdmin || {});
        var i18n = Ajax.i18n || {};

        /* ------------------------------------------------------------------ */
        /* Helpers                                                             */
        /* ------------------------------------------------------------------ */

        function esc(s) {
                return $('<span>').text(s == null ? '' : String(s)).html();
        }

        /** esc() plus quote escaping — required inside attribute values. */
        function escAttr(s) {
                return esc(s).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        function formatNum(n) {
                var v = Number(n);
                if (isNaN(v)) { return '0'; }
                return String(v).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        }

        function post(action, data) {
                var payload = data || {};
                payload.action = action;
                payload.nonce = Ajax.nonce;
                return $.post(Ajax.ajaxUrl, payload).then(function (res) {
                        if (!res || !res.success) {
                                return $.Deferred().reject((res && res.data && res.data.message) || i18n.failed || 'Failed').promise();
                        }
                        return res.data;
                }, function (xhr) {
                        var msg = i18n.failed || 'Failed';
                        if (xhr && xhr.responseJSON) {
                                if (xhr.responseJSON.data && xhr.responseJSON.data.message) {
                                        msg = xhr.responseJSON.data.message;
                                } else if (xhr.responseJSON.message) {
                                        msg = xhr.responseJSON.message;
                                }
                        } else if (xhr && xhr.status) {
                                msg = 'HTTP ' + xhr.status + (xhr.statusText ? ' ' + xhr.statusText : '');
                        }
                        return $.Deferred().reject(msg).promise();
                });
        }

        function inlineResult($el, message, kind) {
                $el.removeClass('is-ok is-bad is-warn').addClass('is-' + (kind || 'ok')).text(message);
        }

        function buttonBusy($btn, busy) {
                if (busy) {
                        $btn.prop('disabled', true).data('label', $btn.text()).css('opacity', .6);
                } else {
                        $btn.prop('disabled', false);
                        if ($btn.data('label')) { $btn.text($btn.data('label')); }
                        $btn.css('opacity', 1);
                }
        }

        /**
         * Official messenger icon for a platform slug (mirrors the PHP
         * resolver: contains-matching on the cleaned name). Returns '' for
         * platforms without an official icon in the bundled set.
         */
        function platformIcon(platform) {
                var icons = Ajax.icons || {};
                var n = String(platform || '').toLowerCase().replace(/[^a-z]/g, '');
                if (!n) { return ''; }
                if (n.indexOf('eitaa') > -1) { return icons.eitaa || ''; }
                if (n.indexOf('soroush') > -1 || n.indexOf('splus') > -1) { return icons.soroushplus || ''; }
                if (n.indexOf('bale') > -1) { return icons.bale || ''; }
                if (n.indexOf('rubika') > -1) { return icons.rubika || ''; }
                if (n.indexOf('telegram') > -1) { return icons.telegram || ''; }
                if (n.indexOf('whatsapp') > -1) { return icons.whatsapp || ''; }
                if (n.indexOf('instagram') > -1) { return icons.instagram || ''; }
                return '';
        }

        /** Inline <img> chip for a platform, or '' when no official icon. */
        function platformIconImg(platform, cls) {
                var src = platformIcon(platform);
                if (!src) { return null; }
                return $('<img>', {
                        src: src,
                        alt: String(platform || ''),
                        class: cls || 'uniom-mini-logo',
                        loading: 'lazy'
                });
        }

        /* ------------------------------------------------------------------ */
        /* Wizard                                                              */
        /* ------------------------------------------------------------------ */

        var Wizard = {

                step: 1,

                go: function (n) {
                        this.step = n;
                        $('.uniom-step').hide();
                        $('.uniom-step[data-step-panel="' + n + '"]').show();
                        $('.uniom-steps li').each(function () {
                                var s = parseInt($(this).data('step'), 10);
                                $(this).toggleClass('is-active', s === n).toggleClass('is-done', s < n);
                        });
                        if (n === 3) { Accounts.load(); }
                        if (n === 4) { Wizard.runKeyStep(); }
                        if (n === 5) { Wizard.loadTargets(); }
                },

                method: 'login',

                init: function () {
                        // Method chooser.
                        $('.uniom-choice').on('click', function () {
                                $('.uniom-choice').removeClass('is-selected');
                                $(this).addClass('is-selected');
                                Wizard.method = $(this).data('method');
                                $('.uniom-method-panel').hide();
                                $('.uniom-method-panel[data-panel="' + Wizard.method + '"]').show();
                        });

                        // Phone → OTP.
                        $('#uniom-send-otp').on('click', function () {
                                var phone = $.trim($('#uniom-login-phone').val());
                                if (!phone) { return; }
                                buttonBusy($(this), true);
                                post('unium_wizard_send_otp', { phone: phone }).done(function (d) {
                                        $('.uniom-otp-row').show();
                                        $('#uniom-otp-code').focus();
                                        inlineResult($('#uniom-step1-result'), d.message, 'ok');
                                }).fail(function (m) {
                                        inlineResult($('#uniom-step1-result'), m, 'bad');
                                }).always(function () { buttonBusy($('#uniom-send-otp'), false); });
                        });

                        $('#uniom-verify-otp').on('click', function () {
                                var otp = $.trim($('#uniom-otp-code').val());
                                buttonBusy($(this), true);
                                post('unium_wizard_verify_otp', { otp: otp }).done(function (d) {
                                        inlineResult($('#uniom-step1-result'), d.message, 'ok');
                                        // Jump to account selection (PAT auto-created server-side).
                                        setTimeout(function () { Wizard.go(3); }, 700);
                                }).fail(function (m) {
                                        inlineResult($('#uniom-step1-result'), m, 'bad');
                                }).always(function () { buttonBusy($('#uniom-verify-otp'), false); });
                        });

                        // Paste PAT.
                        $('#uniom-save-pat').on('click', function () {
                                buttonBusy($(this), true);
                                post('unium_wizard_save_pat', { pat: $('#uniom-pat-input').val() }).done(function (d) {
                                        inlineResult($('#uniom-step1-result'), d.message, 'ok');
                                        setTimeout(function () { Wizard.go(3); }, 700);
                                }).fail(function (m) {
                                        inlineResult($('#uniom-step1-result'), m, 'bad');
                                }).always(function () { buttonBusy($('#uniom-save-pat'), false); });
                        });

                        // Paste API key → straight to targets.
                        $('#uniom-save-key').on('click', function () {
                                buttonBusy($(this), true);
                                post('unium_wizard_save_key', { api_key: $('#uniom-key-input').val() }).done(function (d) {
                                        inlineResult($('#uniom-step1-result'), d.message, 'ok');
                                        setTimeout(function () { window.location.reload(); }, 900);
                                }).fail(function (m) {
                                        inlineResult($('#uniom-step1-result'), m, 'bad');
                                }).always(function () { buttonBusy($('#uniom-save-key'), false); });
                        });
                },

                // Step 4 happens instantly after picking an account; this is a no-op display.
                runKeyStep: function () {
                        $('#uniom-step4-body').html('<p class="uniom-muted">' + esc(i18n.keyReady || 'Key ready — continue to the last step.') + '</p>');
                        setTimeout(function () { Wizard.go(5); }, 500);
                },

                loadTargets: function () {
                        ChatPicker.init();
                        // Default channel dropdown from dialogs.
                        post('unium_dialogs', {}).done(function (d) {
                                var $sel = $('#uniom-default-channel').empty().append($('<option>').val('').text('—'));
                                $.each(d.dialogs, function (i, dg) {
                                        if (dg.type === 'channel' || dg.type === 'group' || dg.type === 'supergroup') {
                                                var label = dg.title || dg.name || ('@' + dg.username);
                                                $sel.append($('<option>').val(dg.id).text(label + ' (' + dg.type + ')'));
                                        }
                                });
                        });
                },

                finish: function () {
                        var $btn = $('#uniom-finish');
                        buttonBusy($btn, true);
                        var chats = [];
                        $('.uniom-chat-picker[data-picker="wizard_admin"] .uniom-chat-chip').each(function () {
                                chats.push($(this).data('chat-id'));
                        });
                        post('unium_wizard_finish', {
                                chats: chats,
                                default_channel: $('#uniom-default-channel').val()
                        }).done(function (d) {
                                inlineResult($('#uniom-step5-result'), d.message + (d.test_ok === false ? ' — ' + i18n.failed : ''), d.test_ok === false ? 'warn' : 'ok');
                                setTimeout(function () { window.location.href = d.redirect; }, 1200);
                        }).fail(function (m) {
                                inlineResult($('#uniom-step5-result'), m, 'bad');
                        }).always(function () { buttonBusy($btn, false); });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Accounts (credentials) — wizard step 3 + accounts tab               */
        /* ------------------------------------------------------------------ */

        var Accounts = {

                load: function () {
                        post('unium_wizard_credentials', {}).done(function (d) {
                                $('#uniom-credentials-list').html(d.html);
                                if (d.warning) {
                                        $('#uniom-accounts-result').html($('<div class="uniom-inline-result is-warn">').text(d.warning));
                                }
                                if (d.can_sync !== false) {
                                        Accounts.loadPlatformOptions();
                                }
                                // Wizard: a single (already-default) account has no "Use this"
                                // button, so offer Continue to advance instead of dead-ending.
                                var $cont = $('#uniom-step3-continue');
                                if ($cont.length) {
                                        if (d.selected_id) {
                                                $cont.prop('hidden', false).prop('disabled', false).data('cred-id', d.selected_id);
                                        } else {
                                                $cont.prop('hidden', true);
                                        }
                                }
                        }).fail(function (m) {
                                $('#uniom-credentials-list').html('<p class="uniom-muted">' + esc(m) + '</p>');
                        });
                },

                loadPlatformOptions: function () {
                        post('unium_wizard_platforms', {}).done(function (d) {
                                var $sel = $('#uniom-link-platform').empty();
                                $.each(d.platforms, function (i, p) {
                                        $sel.append($('<option>').val(p.name).text(p.display_name || p.name));
                                });
                                Accounts.renderLinkForm();
                        });
                        $('#uniom-link-platform').off('change').on('change', function () { Accounts.renderLinkForm(); });
                },

                renderLinkForm: function () {
                        var platform = $('#uniom-link-platform').val() || '';
                        var $form = $('#uniom-link-form').empty();
                        if (!platform) { return; }

                        var isBot = (platform === 'telegram' || platform === 'bale' || platform === 'rubika' || platform === 'soroushplus');

                        // Official logo chip for the chosen messenger.
                        var $logo = platformIconImg(platform, 'uniom-platform-badge is-logo');
                        var $label = $('#uniom-link-platform option:selected').text() || platform;
                        if ($logo) {
                                $form.append(
                                        $('<div class="uniom-link-head">').append(
                                                $logo,
                                                $('<strong>').text($label)
                                        )
                                );
                        }

                        if (isBot) {
                                $form.append(
                                        $('<div class="uniom-field">').append(
                                                $('<span class="uniom-label">').text(i18n.botToken || 'Bot token'),
                                                $('<input type="password" class="uniom-input" id="uniom-bot-token" placeholder="123456:ABC…">')
                                        ),
                                        $('<button type="button" class="button button-primary" id="uniom-link-bot-go">').text(i18n.linkBot || 'Link bot')
                                );
                                $('#uniom-link-bot-go').on('click', Accounts.linkBot);
                                return;
                        }

                        // Phone-based linking (eitaa, whatsapp, …).
                        var $phone = $('<input type="tel" class="uniom-input" id="uniom-link-phone" placeholder="+98 912 345 6789">');
                        var $go = $('<button type="button" class="button button-primary" id="uniom-link-start-go">').text(i18n.sendCode || 'Send code');

                        $form.append(
                                $('<div class="uniom-field">').append(
                                        $('<span class="uniom-label">').text(i18n.acctPhone || 'Account phone number'),
                                        $phone
                                ),
                                $go,
                                $('<div id="uniom-link-next">')
                        );
                        $go.on('click', function () {
                                buttonBusy($go, true);
                                post('unium_wizard_link_start', { platform: platform, phone: $phone.val() }).done(function (d) {
                                        Accounts.renderLinkNext(d.link);
                                }).fail(function (m) {
                                        $('#uniom-link-next').empty().append($('<div class="uniom-inline-result is-bad">').text(m));
                                }).always(function () { buttonBusy($go, false); });
                        });
                },

                renderLinkNext: function (link) {
                        var $next = $('#uniom-link-next').empty();
                        var mode = link.verification_mode || 'otp';

                        if (mode === 'qr' && link.qr_link) {
                                $next.append(
                                        $('<p class="uniom-hint">').text(i18n.scanQr || 'Scan this QR in the messenger app:'),
                                        $('<img class="uniom-qr">').attr('src', link.qr_link).attr('alt', 'QR'),
                                        $('<button type="button" class="button uniom-refresh-cred">').text(i18n.iScanned || 'I scanned it — refresh')
                                );
                                $('.uniom-refresh-cred', $next).on('click', Accounts.load);
                                return;
                        }

                        if (mode === 'pair_code' && link.pair_code) {
                                $next.append(
                                        $('<p class="uniom-hint">').text(i18n.pairHint || 'Enter this pairing code in WhatsApp → Linked devices:'),
                                        $('<div class="uniom-pair-code">').text(link.pair_code),
                                        $('<button type="button" class="button uniom-refresh-cred">').text(i18n.iEntered || 'I entered it — refresh')
                                );
                                $('.uniom-refresh-cred', $next).on('click', Accounts.load);
                                return;
                        }

                        // OTP / password.
                        var $result = $('<div class="uniom-inline-result">');
                        var $input = $('<input type="text" class="uniom-input" id="uniom-link-otp" style="max-width:180px" placeholder="' + (mode === 'password' ? '2FA password' : 'Code') + '">');
                        var $btn = $('<button type="button" class="button button-primary">').text(mode === 'password' ? (i18n.verifyPass || 'Verify password') : (i18n.verifyCode || 'Verify code'));

                        var row = $('<div class="uniom-otp-row">').append(
                                $('<div class="uniom-field">').append(
                                        $('<span class="uniom-label">').text(mode === 'password' ? (i18n.twoFa || 'Two-factor password') : (i18n.verifyCode || 'Verification code')),
                                        $input
                                ),
                                $btn
                        );

                        $next.append(
                                $('<p class="uniom-hint">').text(link.message || ''),
                                row,
                                $result
                        );

                        $btn.on('click', function () {
                                buttonBusy($btn, true);
                                post('unium_wizard_link_verify', {
                                        otp: mode === 'password' ? '' : $input.val(),
                                        password: mode === 'password' ? $input.val() : '',
                                        make_default: $('.uniom-wizard').length ? 1 : 0
                                }).done(function (d) {
                                        if (d.credential_id) {
                                                inlineResult($result, i18n.linkedSel || 'Linked! Selecting it…', 'ok');
                                                Accounts.select(d.credential_id, $result);
                                        } else if (d.verify && d.verify.password_required) {
                                                Accounts.renderLinkNext({ verification_mode: 'password', message: i18n.twoFa || 'Now enter your two-factor password.' });
                                        } else {
                                                inlineResult($result, (d.verify && d.verify.message) || 'Continue…', 'warn');
                                        }
                                }).fail(function (m) {
                                        inlineResult($result, m, 'bad');
                                }).always(function () { buttonBusy($btn, false); });
                        });
                },

                linkBot: function () {
                        var $btn = $('#uniom-link-bot-go');
                        buttonBusy($btn, true);
                        post('unium_wizard_link_bot', {
                                platform: $('#uniom-link-platform').val(),
                                token: $('#uniom-bot-token').val()
                        }).done(function () {
                                Accounts.load();
                        }).fail(function (m) {
                                alert(m);
                        }).always(function () { buttonBusy($btn, false); });
                },

                select: function (credentialId, $result) {
                        post('unium_wizard_select_credential', { credential_id: credentialId }).done(function (d) {
                                if ($result) {
                                        var who = d.identity && d.identity.first_name ? d.identity.first_name : '';
                                        inlineResult($result, d.message + (who ? ' — ' + who : ''), 'ok');
                                }
                                // In the wizard, advance to step 4→5 and unlock "Finish".
                                if ($('.uniom-wizard').length) {
                                        $('#uniom-finish').prop('disabled', false);
                                        setTimeout(function () { Wizard.go(4); }, 800);
                                } else {
                                        Accounts.load();
                                }
                        }).fail(function (m) {
                                if ($result) { inlineResult($result, m, 'bad'); } else { alert(m); }
                        });
                },

                bindCredentialActions: function () {
                        $(document).on('click', '[data-cred-select]', function () {
                                Accounts.select($(this).data('cred-select'), null);
                        });
                        $(document).on('click', '#uniom-step3-continue', function () {
                                var id = $(this).data('cred-id');
                                if (id) { Accounts.select(id, $('#uniom-step3-result')); }
                        });
                        $(document).on('click', '[data-cred-enable]', function () {
                                var $b = $(this);
                                if ($b.prop('disabled')) { return; }
                                buttonBusy($b, true);
                                post('unium_accounts_enable', { credential_id: $b.data('cred-enable') }).done(function (d) {
                                        inlineResult($('#uniom-accounts-result'), d.message, 'ok');
                                        Accounts.load();
                                }).fail(function (m) {
                                        inlineResult($('#uniom-accounts-result'), m, 'bad');
                                        buttonBusy($b, false);
                                });
                        });
                        $(document).on('click', '#uniom-accounts-enable-all', function () {
                                var $b = $(this);
                                if ($b.prop('disabled')) { return; }
                                buttonBusy($b, true);
                                post('unium_accounts_enable_all', {}).done(function (d) {
                                        var warns = d.result && d.result.errors && d.result.errors.length;
                                        inlineResult($('#uniom-accounts-result'), d.message, warns ? 'warn' : 'ok');
                                        Accounts.load();
                                }).fail(function (m) {
                                        inlineResult($('#uniom-accounts-result'), m, 'bad');
                                }).always(function () { buttonBusy($b, false); });
                        });
                        $(document).on('click', '[data-cred-test]', function () {
                                var $b = $(this);
                                if ($b.prop('disabled')) { return; }
                                buttonBusy($b, true);
                                post('unium_accounts_test', { credential_id: $b.data('cred-test') }).done(function () {
                                        $b.text('✓');
                                        setTimeout(function () { buttonBusy($b, false); }, 900);
                                }).fail(function (m) {
                                        alert(m);
                                        buttonBusy($b, false);
                                });
                        });
                        $(document).on('click', '[data-cred-delete]', function () {
                                if (!window.confirm(i18n.confirmDel || 'Sure?')) { return; }
                                var $b = $(this);
                                post('unium_accounts_delete', { credential_id: $b.data('cred-delete') }).done(function () {
                                        Accounts.load();
                                }).fail(function (m) { alert(m); });
                        });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Chat picker (events + wizard)                                       */
        /* ------------------------------------------------------------------ */

        var ChatPicker = {

                memo: {},          // credential id (string) → dialog rows, page-lifetime memo
                pending: {},       // credential id (string) → promise of the first fetch
                openPicker: null,  // DOM node of the picker whose list is open
                active: -1,        // keyboard-highlighted row index
                bound: false,
                prefetched: false, // every enabled account asked for once on first open
                suppressFocus: false,

                init: function () {
                        var $pickers = $('.uniom-chat-picker');
                        if (!$pickers.length) { return; }

                        // Render pre-selected chips.
                        $pickers.each(function () {
                                var selected = $(this).find('[data-selected-chats]').data('selected-chats') || [];
                                ChatPicker.renderChips($(this), selected);
                        });

                        if (ChatPicker.bound) { return; }
                        ChatPicker.bound = true;

                        $(document)
                                // Search works on every focus and every keystroke: the list is local.
                                .off('.uniomChat')
                                .on('focus.uniomChat', '[data-chat-search]', function () {
                                        if (ChatPicker.suppressFocus) { return; }
                                        ChatPicker.show($(this).closest('.uniom-chat-picker'));
                                })
                                .on('input.uniomChat', '[data-chat-search]', function () {
                                        ChatPicker.show($(this).closest('.uniom-chat-picker'));
                                })
                                .on('keydown.uniomChat', '[data-chat-search]', function (e) {
                                        ChatPicker.key($(this).closest('.uniom-chat-picker'), e);
                                })
                                // Clicking outside dismisses the list.
                                .on('mousedown.uniomChat', function (e) {
                                        if (!ChatPicker.openPicker) { return; }
                                        if ($(e.target).closest(ChatPicker.openPicker).length) { return; }
                                        ChatPicker.close();
                                })
                                // Esc anywhere closes and returns focus to the search box.
                                .on('keydown.uniomChat', function (e) {
                                        if ('Escape' === e.key && ChatPicker.openPicker) {
                                                e.preventDefault();
                                                ChatPicker.close(true);
                                        }
                                });
                },

                /** Account that sends for this picker: the event's sender, else the default. */
                credentialFor: function ($picker) {
                        var $ev = $picker.closest('.uniom-event');
                        if ($ev.length) {
                                var chosen = parseInt($ev.find('.uniom-event-sender select').val(), 10) || 0;
                                if (chosen > 0) { return chosen; }
                        }
                        return parseInt(Ajax.defaultCredential, 10) || 0;
                },

                accountMeta: function (cred) {
                        var list = Ajax.chatAccounts || [];
                        var key = String(cred);
                        for (var i = 0; i < list.length; i++) {
                                if (String(list[i].id) === key) { return list[i]; }
                        }
                        return { id: cred, platform: '', label: '', handle: '' };
                },

                /** One fetch per account, memoised for the page lifetime. */
                fetch: function (cred) {
                        var key = String(cred);
                        if (ChatPicker.memo[key]) {
                                return $.Deferred().resolve(ChatPicker.memo[key]).promise();
                        }
                        if (ChatPicker.pending[key]) { return ChatPicker.pending[key]; }
                        var d = $.Deferred();
                        ChatPicker.pending[key] = d.promise();
                        post('unium_dialogs', { credential_id: cred }).done(function (data) {
                                var rows = (data && data.dialogs) || [];
                                ChatPicker.memo[key] = rows;
                                delete ChatPicker.pending[key];
                                d.resolve(rows);
                        }).fail(function (m) {
                                delete ChatPicker.pending[key];
                                d.reject(m);
                        });
                        return d.promise();
                },

                /** First open: warm every enabled account in parallel (one call each). */
                prefetchAll: function () {
                        if (ChatPicker.prefetched) { return; }
                        ChatPicker.prefetched = true;
                        var ids = [];
                        var list = Ajax.chatAccounts || [];
                        for (var i = 0; i < list.length; i++) { ids.push(list[i].id); }
                        var def = parseInt(Ajax.defaultCredential, 10) || 0;
                        if (ids.indexOf(def) === -1) { ids.push(def); }
                        $.each(ids, function (i, id) {
                                var key = String(id);
                                if (!ChatPicker.memo[key] && !ChatPicker.pending[key]) {
                                        ChatPicker.fetch(id).fail(function () { /* the active picker reports its own error */ });
                                }
                        });
                },

                show: function ($picker) {
                        if (!$picker || !$picker.length) { return; }
                        if (ChatPicker.openPicker && ChatPicker.openPicker !== $picker[0]) {
                                ChatPicker.close();
                        }
                        ChatPicker.openPicker = $picker[0];
                        ChatPicker.active = -1;
                        var $results = $picker.find('[data-chat-results]');
                        $results.prop('hidden', false);
                        var cred = String(ChatPicker.credentialFor($picker));

                        // Cached (second open): render at once, no "loading" text.
                        if (ChatPicker.memo[cred]) {
                                ChatPicker.render($picker);
                                return;
                        }

                        if (!$picker.data('loading')) {
                                $picker.data('loading', true);
                                $results.empty().append($('<p class="uniom-hint uniom-chat-picker-note">').text(i18n.loadingChats || 'Loading chats…'));
                        }
                        ChatPicker.prefetchAll();
                        ChatPicker.fetch(cred).done(function () {
                                $picker.removeData('loading');
                                ChatPicker.decorateChips($picker, cred);
                                if (ChatPicker.openPicker === $picker[0]) { ChatPicker.render($picker); }
                        }).fail(function (m) {
                                $picker.removeData('loading');
                                if (ChatPicker.openPicker === $picker[0]) {
                                        $results.empty().append($('<p class="uniom-hint uniom-bad uniom-chat-picker-note">').text(m || i18n.failed || 'Request failed'));
                                }
                        });
                },

                close: function (restoreFocus) {
                        if (!ChatPicker.openPicker) { return; }
                        var $p = $(ChatPicker.openPicker);
                        $p.find('[data-chat-results]').prop('hidden', true).empty();
                        $p.removeData('loading');
                        ChatPicker.openPicker = null;
                        ChatPicker.active = -1;
                        if (restoreFocus) { ChatPicker.focusInput($p); }
                },

                focusInput: function ($picker) {
                        var $inp = $picker.find('[data-chat-search]');
                        if (!$inp.length || document.activeElement === $inp[0]) { return; }
                        ChatPicker.suppressFocus = true;
                        try { $inp.trigger('focus'); } finally {
                                setTimeout(function () { ChatPicker.suppressFocus = false; }, 0);
                        }
                },

                typeLabel: function (type) {
                        switch (String(type || '').toLowerCase()) {
                                case 'private': case 'user': return i18n.chatTypePrivate || 'Private';
                                case 'group': case 'supergroup': return i18n.chatTypeGroup || 'Group';
                                case 'channel': return i18n.chatTypeChannel || 'Channel';
                                default: return type || '';
                        }
                },

                /** Only channels can be closed to the sender; groups/private are always allowed. */
                canSelect: function (dg) {
                        return !('channel' === String(dg.type || '').toLowerCase() && dg.access === false);
                },

                /** Local, case-insensitive filter over the cached rows of this picker's sender. */
                filtered: function ($picker) {
                        var cred = String(ChatPicker.credentialFor($picker));
                        var rows = ChatPicker.memo[cred] || [];
                        var q = $.trim(String($picker.find('[data-chat-search]').val() || '')).toLowerCase();
                        var out = [];
                        $.each(rows, function (i, dg) {
                                if (!ChatPicker.canSelect(dg)) { return; }
                                if (q) {
                                        var hay = [dg.title, dg.name, dg.username, dg.account_name, dg.account_handle, dg.account_label, dg.id].join(' ').toLowerCase();
                                        if (hay.indexOf(q) === -1) { return; }
                                }
                                out.push(dg);
                        });
                        return out;
                },

                render: function ($picker) {
                        var $results = $picker.find('[data-chat-results]').empty();
                        var cred = String(ChatPicker.credentialFor($picker));
                        var meta = ChatPicker.accountMeta(cred);
                        var rows = ChatPicker.filtered($picker);
                        var existing = ChatPicker.selectedIds($picker);
                        $results.prop('hidden', false);

                        $.each(rows.slice(0, 50), function (i, dg) {
                                var label = dg.title || dg.name || (dg.username ? '@' + dg.username : '') || String(dg.id);
                                var platform = dg.platform || meta.platform || '';
                                var $opt = $('<button type="button" class="uniom-chat-option" role="option">')
                                        .attr('data-platform', platform)
                                        .toggleClass('is-in', existing.indexOf(String(dg.id)) !== -1);
                                var $ic = platformIconImg(platform, 'uniom-chat-option-ic');
                                if ($ic) {
                                        $opt.append($ic);
                                } else {
                                        $opt.append($('<span class="uniom-chat-option-ic uniom-chat-option-ic-ph" aria-hidden="true">').text(String(label).charAt(0) || '?'));
                                }
                                $opt.append(
                                        $('<strong>').text(label),
                                        $('<span class="uniom-chat-option-acc">').text(String(dg.account_handle || dg.account_name || meta.handle || '')),
                                        $('<span class="uniom-chat-option-type">').text(ChatPicker.typeLabel(dg.type))
                                );
                                $opt.on('click', function () {
                                        ChatPicker.add($picker, String(dg.id), label, platform);
                                        ChatPicker.close();
                                        var $inp = $picker.find('[data-chat-search]');
                                        $inp.val('');
                                        ChatPicker.focusInput($picker);
                                });
                                $results.append($opt);
                        });
                        if (!rows.length) {
                                $results.append($('<p class="uniom-hint uniom-chat-picker-note">').text(i18n.noChats || 'No chats found'));
                        }
                },

                key: function ($picker, e) {
                        var key = e.key;
                        if ('Escape' === key) { return; } // handled once on the document
                        var $results = $picker.find('[data-chat-results]');
                        var $opts = $results.find('.uniom-chat-option');
                        if ('ArrowDown' === key || 'ArrowUp' === key) {
                                if (ChatPicker.openPicker !== $picker[0]) { ChatPicker.show($picker); return; }
                                if (!$opts.length) { return; }
                                e.preventDefault();
                                var next = 'ArrowDown' === key ? ChatPicker.active + 1 : ChatPicker.active - 1;
                                if (next < 0) { next = $opts.length - 1; }
                                if (next >= $opts.length) { next = 0; }
                                ChatPicker.active = next;
                                $opts.removeClass('is-active').eq(next).addClass('is-active');
                                var el = $opts.get(next);
                                if (el && el.scrollIntoView) { el.scrollIntoView({ block: 'nearest' }); }
                        } else if ('Enter' === key) {
                                if (ChatPicker.openPicker !== $picker[0] || ChatPicker.active < 0) { return; }
                                var $target = $opts.eq(ChatPicker.active);
                                if ($target.length) {
                                        e.preventDefault();
                                        $target.trigger('click');
                                }
                        } else if ('Tab' === key) {
                                ChatPicker.close();
                        }
                },

                /** Sender changed: redraw the chips for the new account and refresh an open list. */
                reset: function ($picker) {
                        var wasOpen = ChatPicker.openPicker === $picker[0];
                        $picker.find('[data-chat-search]').val('');
                        ChatPicker.close();
                        ChatPicker.decorateChips($picker);
                        if (wasOpen) { ChatPicker.show($picker); }
                },

                /** Give chips picked before this page load the icon/colour of their account. */
                decorateChips: function ($picker, cred) {
                        var key = String(undefined === cred ? ChatPicker.credentialFor($picker) : cred);
                        var rows = ChatPicker.memo[key] || [];
                        var byId = {};
                        $.each(rows, function (i, dg) { byId[String(dg.id)] = dg; });
                        $picker.find('.uniom-chat-chip').each(function () {
                                var $chip = $(this);
                                if ($chip.attr('data-platform')) { return; }
                                var row = byId[String($chip.attr('data-chat-id'))];
                                if (!row) { return; }
                                var platform = row.platform || '';
                                if (!platform) { return; }
                                $chip.attr('data-platform', platform);
                                if (!$chip.find('.uniom-chat-chip-ic').length) {
                                        var $ic = platformIconImg(platform, 'uniom-chat-chip-ic');
                                        if ($ic) { $chip.prepend($ic); }
                                }
                        });
                },

                selectedIds: function ($picker) {
                        var ids = [];
                        $picker.find('.uniom-chat-chip').each(function () { ids.push(String($(this).data('chat-id'))); });
                        return ids;
                },

                renderChips: function ($picker, idsAndLabels) {
                        var $sel = $picker.find('[data-selected-chats]').empty();
                        $.each(idsAndLabels || [], function (i, v) {
                                if (v && typeof v === 'object') {
                                        if (v.id !== undefined && v.id !== null && v.id !== '') {
                                                ChatPicker.appendChip($sel, String(v.id), v.label || String(v.id), v.platform || '');
                                        }
                                } else if (v !== undefined && v !== null && v !== '') {
                                        ChatPicker.appendChip($sel, String(v), String(v), '');
                                }
                        });
                },

                add: function ($picker, id, label, platform) {
                        if (ChatPicker.selectedIds($picker).indexOf(id) !== -1) { return; }
                        ChatPicker.appendChip($picker.find('[data-selected-chats]'), id, label, platform || '');
                },

                appendChip: function ($sel, id, label, platform) {
                        var $chip = $('<span class="uniom-chat-chip">').attr('data-chat-id', id);
                        if (platform) { $chip.attr('data-platform', platform); }
                        var $ic = platformIconImg(platform, 'uniom-chat-chip-ic');
                        if ($ic) { $chip.append($ic); }
                        $chip.append(
                                $('<span class="uniom-chat-chip-label">').text(label),
                                $('<button type="button" aria-label="remove">').text('×').on('click', function () { $chip.remove(); })
                        );
                        $sel.append($chip);
                },

                // Collect per-event selected ids into the events form before save.
                collect: function ($form) {
                        $form.find('.uniom-chat-picker').each(function () {
                                var event = $(this).data('picker');
                                var name = 'events[' + event + '][chats][]';
                                $form.find('input[name="' + name + '"]').remove();
                                $.each(ChatPicker.selectedIds($(this)), function (i, id) {
                                        $form.append($('<input type="hidden" name="' + name + '">').val(id));
                                });
                        });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Events editor                                                       */
        /* ------------------------------------------------------------------ */

        var Events = {

                init: function () {
                        // Expand/collapse.
                        $(document).on('click', '.uniom-event-title', function () {
                                var $ev = $(this).closest('.uniom-event');
                                $ev.toggleClass('is-open');
                                $(this).attr('aria-expanded', $ev.hasClass('is-open'));
                        });

                        // Mode chip live update + disable "private" for non-customer events.
                        $(document).on('change', '.uniom-event input[name$="[mode]"]', function () {
                                var $ev = $(this).closest('.uniom-event');
                                var on = $ev.find('input[name$="[enabled]"]').is(':checked'); var labels = $ev.data('mode-labels') || {}; var label = on ? $(this).next('span').text() : (labels.off || 'Off');
                                $ev.find('[data-mode-label]').text(label);
                                var mode = $(this).val();
                                $ev.find('.uniom-event-chats').toggle(mode === 'channel' || mode === 'both');
                        });
                        $(document).on('change', '.uniom-event:not(.uniom-event-dual) input[name$="[enabled]"]', function () { var $ev = $(this).closest('.uniom-event'); var on = $(this).is(':checked'); var $m = $ev.find('input[name$="[mode]"]:checked'); var labels = $ev.data('mode-labels') || {}; $ev.find('[data-mode-label]').text(on ? ($m.next('span').text() || labels.channel || 'Channel') : (labels.off || 'Off')); }); $('.uniom-event input[name$="[mode]"]:checked').trigger('change');

                        // Placeholder chips → insert at cursor (scoped to the owning template panel).
                        $(document).on('click', '.uniom-chips [data-insert]', function () {
                                var token = $(this).data('insert');
                                var $ta = $(this).closest('.uniom-tpl').find('textarea');
                                if (!$ta.length) { $ta = $(this).closest('.uniom-event').find('textarea').first(); }
                                var pos = $ta[0].selectionStart || $ta.val().length;
                                var val = $ta.val();
                                $ta.val(val.slice(0, pos) + token + val.slice(pos)).trigger('change').focus();
                                $ta[0].selectionStart = $ta[0].selectionEnd = pos + token.length;
                        });

                        // Dual-template events (order_status): add/remove the team panel.
                        $(document).on('click', '[data-add-team]', function () {
                                var $ev = $(this).closest('.uniom-event');
                                $ev.find('.uniom-dual-team').prop('hidden', false);
                                $ev.find('input[name$="[team_enabled]"]').prop('checked', true);
                                $(this).prop('hidden', true);
                                Events.syncDualChip($ev);
                        });
                        $(document).on('click', '[data-remove-team]', function () {
                                var $ev = $(this).closest('.uniom-event');
                                $ev.find('.uniom-dual-team').prop('hidden', true);
                                $ev.find('input[name$="[team_enabled]"]').prop('checked', false);
                                $ev.find('[data-add-team]').prop('hidden', false);
                                Events.syncDualChip($ev);
                        });
                        $(document).on('change', '.uniom-event-dual input[name$="[team_enabled]"], .uniom-event-dual input[name$="[customer_enabled]"]', function () {
                                Events.syncDualChip($(this).closest('.uniom-event'));
                        });

                        // Per-event sender: reload this event's chat picker for the chosen account.
                        $(document).on('change', '.uniom-event-sender select', function () {
                                var $ev = $(this).closest('.uniom-event');
                                ChatPicker.reset($ev.find('.uniom-chat-picker'));
                        });

                        // Save.
                        $('#uniom-events-form').on('submit', function (e) {
                                e.preventDefault();
                                var $form = $(this);
                                var $status = $form.find('.uniom-save-status').text(i18n.saving || 'Saving…');
                                ChatPicker.collect($form);

                                // Build the payload object.
                                var payload = { events: {} };
                                $.each($form.serializeArray(), function (i, fld) {
                                        var m = fld.name.match(/^events\[([a-z_]+)\]\[(enabled|mode|template|customer_template|team_enabled|customer_enabled|account)\]$/);
                                        if (m) {
                                                payload.events[m[1]] = payload.events[m[1]] || {};
                                                payload.events[m[1]][m[2]] = fld.value;
                                                return;
                                        }
                                        m = fld.name.match(/^events\[([a-z_]+)\]\[(chats|customer_statuses)\]\[\]$/);
                                        if (m) {
                                                payload.events[m[1]] = payload.events[m[1]] || {};
                                                payload.events[m[1]][m[2]] = payload.events[m[1]][m[2]] || [];
                                                payload.events[m[1]][m[2]].push(fld.value);
                                        }
                                });
                                // Checkboxes need explicit handling (absent when unchecked).
                                $form.find('input[name$="[enabled]"], input[name$="[team_enabled]"], input[name$="[customer_enabled]"]').each(function () {
                                        var m = this.name.match(/^events\[([a-z_]+)\]\[(enabled|team_enabled|customer_enabled)\]$/);
                                        if (m) {
                                                payload.events[m[1]] = payload.events[m[1]] || {};
                                                payload.events[m[1]][m[2]] = $(this).is(':checked') ? 1 : 0;
                                        }
                                });
                                // Dual events always carry a customer_statuses array (even when empty).
                                $form.find('.uniom-event-dual').each(function () {
                                        var key = $(this).data('event');
                                        payload.events[key] = payload.events[key] || {};
                                        payload.events[key].customer_statuses = payload.events[key].customer_statuses || [];
                                });

                                post('unium_save_settings', { settings: JSON.stringify(payload) }).done(function () {
                                        $status.text(i18n.saved || 'Saved');
                                        setTimeout(function () { $status.text(''); }, 2000);
                                }).fail(function (m) { $status.text(m); });
                        });
                },

                // Reflect the derived delivery mode on a dual-template event's chip.
                syncDualChip: function ($ev) {
                        var team = $ev.find('input[name$="[team_enabled]"]').is(':checked');
                        var cust = $ev.find('input[name$="[customer_enabled]"]').is(':checked');
                        var key = team && cust ? 'both' : (team ? 'channel' : (cust ? 'private' : 'off'));
                        var labels = $ev.data('mode-labels') || {};
                        $ev.find('[data-mode-label]').text(labels[key] || key);
                }
        };

        /* ------------------------------------------------------------------ */
        /* Dashboard                                                           */
        /* ------------------------------------------------------------------ */

        var Dashboard = {

                init: function () {
                        if (!$('#uniom-connection-body').length) { return; }

                        Dashboard.loadConnection();
                        Dashboard.loadUsage();
                        Dashboard.loadTestChats();

                        $('#uniom-refresh-connection').on('click', function () {
                                Dashboard.loadConnection(true);
                                Dashboard.loadUsage(true);
                        });

                        $('#uniom-test-send').on('click', function () {
                                var chat = $('#uniom-test-chat').val();
                                var $btn = $(this);
                                buttonBusy($btn, true);
                                post('unium_test_send', { chat_id: chat }).done(function (d) {
                                        inlineResult($('#uniom-test-result'), d.message || i18n.testSent, 'ok');
                                }).fail(function (m) {
                                        inlineResult($('#uniom-test-result'), m, 'bad');
                                }).always(function () { buttonBusy($btn, false); });
                        });
                },

                loadConnection: function (force) {
                        var $body = $('#uniom-connection-body').html('<p class="uniom-loading"><span class="spinner is-active"></span></p>');
                        post('unium_connection', {}).done(function (d) {
                                if (d.ok) {
                                        var who = [d.identity.first_name, d.identity.last_name].filter(Boolean).join(' ') || ('#' + d.identity.id);
                                        var hook = d.webhook && d.webhook.url ? d.webhook.url : null;
                                        $body.html(
                                                '<p><span class="uniom-pill uniom-pill-on">' + esc(i18n.connected || 'connected') + '</span></p>' +
                                                '<p class="uniom-muted" style="margin-top:6px">' + esc(who) + (d.identity.username ? ' · @' + esc(d.identity.username) : '') + '</p>' +
                                                (hook ? '<p class="uniom-hint">' + esc(i18n.viaWebhook || 'Receiving via webhook') + '</p>' : '')
                                        );
                                        $('#uniom-kv-identity').text(who);
                                } else {
                                        $body.html('<p><span class="uniom-pill uniom-pill-off">' + esc(i18n.problem || 'problem') + '</span></p><p class="uniom-hint">' + esc(d.error) + '</p>');
                                }
                        }).fail(function (m) {
                                $body.html('<p class="uniom-hint">' + esc(m) + '</p>');
                        });
                },

                loadUsage: function (force) {
                        var $body = $('#uniom-usage-card .uniom-card-body');
                        if (!Ajax.connected) { return; }
                        post('unium_usage', {}).done(function (d) {
                                var html = '';
                                var plan = d.plan || {};
                                var me = d.me || {};
                                var usage = d.usage || {};
                                var planName = plan.display_name || me.plan_name || '';
                                if (planName) {
                                        html += '<p class="uniom-muted" style="margin:0 0 8px">' + esc(i18n.plan || 'Plan:') + ' <strong>' + esc(planName) + '</strong></p>';
                                }

                                var used = Number(usage.total_operations != null ? usage.total_operations : (me.current_month_usage || 0));
                                var hard = (plan.monthly_message_limit !== null && plan.monthly_message_limit !== undefined && plan.monthly_message_limit !== '') ? Number(plan.monthly_message_limit) : null;
                                var cap = (plan.message_normal_usage_cap !== null && plan.message_normal_usage_cap !== undefined && plan.message_normal_usage_cap !== '') ? Number(plan.message_normal_usage_cap) : null;
                                var limit = hard !== null ? hard : cap;
                                var isSoft = hard === null && cap !== null;

                                var pctRaw = usage.percentage_used;
                                if (pctRaw === null || pctRaw === undefined || isNaN(Number(pctRaw))) {
                                        pctRaw = limit ? (used / limit) * 100 : 0;
                                }
                                var pct = Math.min(100, Math.round(Number(pctRaw) * 10) / 10);
                                var cls = pct > 90 ? ' is-bad' : (pct > 70 ? ' is-warn' : '');

                                if (limit !== null) {
                                        html += '<div class="uniom-usage-bar' + cls + '"><i style="width:' + pct + '%"></i></div>';
                                }
                                var limitLabel = limit !== null
                                        ? formatNum(limit) + (isSoft ? ' (' + (i18n.softCap || 'soft cap') + ')' : '')
                                        : (i18n.noLimit || 'no fixed limit');
                                html += '<div class="uniom-usage-nums"><span>' + esc(formatNum(used)) + ' / ' + esc(limitLabel) + '</span><span>' + (limit !== null ? pct + '%' : '—') + '</span></div>';
                                html += '<p class="uniom-hint">' + esc(i18n.sent || 'Sent') + ' ' + esc(formatNum(usage.messages_sent || 0)) + ' · ' + esc(i18n.received || 'Received') + ' ' + esc(formatNum(usage.messages_received || 0)) + '</p>';

                                if (plan.pricing_model === 'pay_as_you_go' && plan.price_display) {
                                        html += '<p class="uniom-hint">' + esc(plan.price_display) + '</p>';
                                }

                                if (d.wallet && d.wallet.balance_toman !== undefined) {
                                        var currency = d.wallet.currency === 'IRT' ? (i18n.toman || 'Toman') : (d.wallet.currency || '');
                                        html += '<div class="uniom-kv-row"><span>' + esc(i18n.wallet || 'Wallet') + '</span><strong>' + esc(formatNum(d.wallet.balance_toman)) + ' ' + esc(currency) + '</strong></div>';
                                }
                                if (d.accounts && d.accounts.length) {
                                        html += '<div class="uniom-usage-accounts"><table><thead><tr><th>' + esc(i18n.account || 'Account') + '</th><th>' + esc(i18n.apiCalls || 'API calls') + '</th><th>' + esc(i18n.messages || 'Messages') + '</th></tr></thead><tbody>';
                                        $.each(d.accounts, function (i, a) {
                                                var icon = platformIcon(a.platform);
                                                html += '<tr><td>' + (icon ? '<img class="uniom-mini-logo" src="' + esc(icon) + '" alt="" loading="lazy"> ' : '') + esc(a.platform) + ' · ' + esc(a.phone) + '</td><td>' + esc(formatNum(a.api_calls || 0)) + '</td><td>' + esc(formatNum(a.message_ops || 0)) + '</td></tr>';
                                        });
                                        html += '</tbody></table></div>';
                                }
                                $body.html(html || '<p class="uniom-muted">—</p>');
                        }).fail(function (m) {
                                $body.html('<p class="uniom-hint">' + esc(m) + '</p>');
                        });
                },

                loadTestChats: function () {
                        var $sel = $('#uniom-test-chat');
                        var $form = $sel.closest('.uniom-test-form');
                        $sel.prop('disabled', true).html('<option>' + esc(i18n.loadingChats || 'Loading chats…') + '</option>');
                        if (!$form.find('.uniom-test-spinner').length) {
                                $form.prepend('<span class="spinner is-active uniom-test-spinner"></span>');
                        }
                        post('unium_dialogs', { context: 'test' }).done(function (d) {
                                $sel.empty();
                                var count = 0;
                                $.each(d.dialogs || [], function (i, dg) {
                                        var label = dg.title || dg.name || ('@' + dg.username) || dg.id;
                                        $sel.append($('<option>').val(dg.id).text(label + ' (' + dg.type + ')'));
                                        count++;
                                });
                                if (!count) {
                                        $sel.append($('<option>').val('').text(i18n.noSendableChats || 'No chats available to send to.'));
                                } else {
                                        $sel.prop('disabled', false);
                                }
                        }).fail(function (m) {
                                $sel.empty().append($('<option>').val('').text(m));
                        }).always(function () {
                                $form.find('.uniom-test-spinner').remove();
                        });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Reports                                                             */
        /* ------------------------------------------------------------------ */

        var Reports = {

                page: 1,

                args: function () {
                        return {
                                days: parseInt($('.uniom-range.is-active').data('days'), 10) || 0,
                                source: $('#uniom-report-source').val() || '',
                                direction: $('#uniom-report-direction').val() || 'all',
                                status: $('#uniom-report-status').val() || '',
                                event: $('#uniom-report-event').val() || '',
                                credential_id: parseInt($('#uniom-report-account').val(), 10) || 0,
                                search: $.trim($('#uniom-report-search').val() || ''),
                                page: Reports.page
                        };
                },

                init: function () {
                        if (!$('#uniom-reports').length) { return; }

                        $('.uniom-range').on('click', function () {
                                $('.uniom-range').removeClass('is-active').attr('aria-selected', 'false');
                                $(this).addClass('is-active').attr('aria-selected', 'true');
                                Reports.page = 1;
                                Reports.load();
                        });

                        $('#uniom-report-source, #uniom-report-direction, #uniom-report-status, #uniom-report-event, #uniom-report-account')
                                .on('change', function () { Reports.page = 1; Reports.load(); });

                        $('#uniom-report-search').on('input', function () {
                                clearTimeout(Reports.t);
                                Reports.t = setTimeout(function () { Reports.page = 1; Reports.load(); }, 350);
                        });

                        $(document).on('click', '#uniom-reports [data-retry]', function () {
                                var $b = $(this).prop('disabled', true);
                                post('unium_report_retry', { queue_id: $b.data('retry') }).done(function (d) {
                                        Reports.toast(d.message, d.retried ? 'ok' : 'warn');
                                        Reports.load();
                                }).fail(function (m) {
                                        $b.prop('disabled', false);
                                        Reports.toast(m, 'bad');
                                });
                        });

                        $(document).on('click', '#uniom-reports [data-cancel]', function () {
                                if (!window.confirm(i18n.repConfirmCancel || 'Cancel this queued message?')) { return; }
                                var $b = $(this).prop('disabled', true);
                                post('unium_report_cancel', { queue_id: $b.data('cancel') }).done(function (d) {
                                        Reports.toast(d.message, d.canceled ? 'ok' : 'warn');
                                        Reports.load();
                                }).fail(function (m) {
                                        $b.prop('disabled', false);
                                        Reports.toast(m, 'bad');
                                });
                        });

                        $(document).on('click', '#uniom-reports [data-open-inbox]', function () {
                                var $b = $(this);
                                Reports.openInbox($b.data('open-inbox'), String($b.data('chat') || ''));
                        });

                        $(document).on('click', '#uniom-reports [data-toggle]', function () {
                                $(this).toggleClass('is-open');
                        });

                        $(document).on('click', '#uniom-reports [data-pg]', function () {
                                Reports.page += $(this).data('pg') === 'next' ? 1 : -1;
                                Reports.load();
                        });

                        $('#uniom-report-export').on('click', function (e) {
                                e.preventDefault();
                                Reports.exportCsv();
                        });

                        Reports.load();
                },

                /** Small inline toast at the top of the tab. */
                toast: function (msg, type) {
                        if (!msg) { return; }
                        var $holder = $('#uniom-reports .uniom-toasts');
                        if (!$holder.length) {
                                $holder = $('<div class="uniom-toasts" role="status" aria-live="polite">').appendTo('#uniom-reports');
                        }
                        var $t = $('<div class="uniom-toast">').addClass('is-' + (type || 'info')).text(String(msg));
                        $holder.append($t);
                        setTimeout(function () {
                                $t.addClass('is-out');
                                setTimeout(function () { $t.remove(); }, 320);
                        }, 3600);
                },

                /** Hand the current filters to the inbox through sessionStorage. */
                openInbox: function (credentialId, chatId) {
                        if (!chatId) { return; }
                        try {
                                window.sessionStorage.setItem('uniomOpenThread', JSON.stringify({
                                        credential_id: parseInt(credentialId, 10) || 0,
                                        chat_id: String(chatId)
                                }));
                        } catch (e) { /* private mode: plain navigation still works */ }
                        var url = $('#uniom-reports').data('inbox-url');
                        if (url) { window.location.href = url; }
                },

                exportCsv: function () {
                        var base = $('#uniom-reports').data('csv-url');
                        if (!base) { return; }
                        var a = Reports.args();
                        var qs = $.param({
                                days: a.days,
                                source: a.source,
                                direction: a.direction,
                                status: a.status,
                                event: a.event,
                                credential_id: a.credential_id,
                                search: a.search
                        });
                        window.location.href = base + '&' + qs;
                },

                statusLabel: function (status) {
                        var map = {
                                sent: i18n.statusSent || 'Sent',
                                queued: i18n.repQueued || 'Queued',
                                retrying: i18n.btnRetry || 'Retrying',
                                failed: i18n.repFailed || 'Failed',
                                canceled: i18n.repCanceled || 'Canceled',
                                received: i18n.repReceived || 'Received'
                        };
                        return map[status] || status;
                },

                sourceLabel: function (source) {
                        var map = {
                                system: i18n.repSrcSystem || 'System',
                                manual: i18n.repSrcManual || 'Manual',
                                inbound: i18n.repSrcInbound || 'Incoming'
                        };
                        return map[source] || source;
                },

                kindLabel: function (kind) {
                        var map = {
                                text: i18n.repKindText || 'Text',
                                photo: i18n.repKindPhoto || 'Photo',
                                video: i18n.repKindVideo || 'Video',
                                document: i18n.repKindDocument || 'Document',
                                audio: i18n.repKindAudio || 'Audio',
                                voice: i18n.repKindVoice || 'Voice',
                                sticker: i18n.repKindSticker || 'Sticker',
                                location: i18n.repKindLocation || 'Location',
                                contact: i18n.repKindContact || 'Contact'
                        };
                        return map[kind] || i18n.repKindOther || 'Other';
                },

                load: function () {
                        var $table = $('#uniom-reports-table').html('<p class="uniom-loading"><span class="spinner is-active"></span></p>');
                        var $kpis = $('#uniom-report-kpis');

                        post('unium_reports', Reports.args()).done(function (d) {
                                Reports.renderKpis($kpis, d.summary || {});
                                Reports.renderBreakdown('#uniom-report-by-account', (d.summary || {}).by_account, 'account');
                                Reports.renderBreakdown('#uniom-report-by-event', (d.summary || {}).by_event, 'event');
                                Reports.renderTable($table, d.list || { items: [], page: 1, pages: 1, total: 0 });
                        }).fail(function (m) {
                                $table.html('<p class="uniom-hint">' + esc(m) + '</p>');
                        });
                },

                renderKpis: function ($wrap, summary) {
                        var rate = parseInt(summary.success, 10) || 0;
                        var cells = [
                                { v: String(formatNum(summary.sent)), l: i18n.repSent || 'Delivered', c: 'uniom-stat-ok' },
                                { v: String(formatNum(summary.failed)), l: i18n.repFailed || 'Failed', c: summary.failed ? 'uniom-stat-bad' : 'uniom-stat-ok' },
                                { v: String(formatNum(summary.queued)), l: i18n.repQueued || 'In queue', c: summary.queued ? 'uniom-stat-warn' : '' },
                                { v: String(formatNum(summary.canceled)), l: i18n.repCanceled || 'Canceled', c: '' },
                                { v: String(formatNum(summary.received)), l: i18n.repReceived || 'Received', c: '' },
                                { v: rate + '%', l: i18n.repSuccess || 'Success rate', c: rate >= 95 ? 'uniom-stat-ok' : (rate >= 80 ? 'uniom-stat-warn' : 'uniom-stat-bad') }
                        ];
                        var html = '';
                        $.each(cells, function (i, cell) {
                                html += '<div class="uniom-stat"><b class="' + cell.c + '">' + esc(cell.v) + '</b><span>' + esc(cell.l) + '</span></div>';
                        });
                        $wrap.html(html);
                },

                renderBreakdown: function (selector, rows, kind) {
                        var $wrap = $(selector);
                        if (!$wrap.length) { return; }
                        if (!rows || !rows.length) {
                                $wrap.html('<p class="uniom-muted">' + esc(i18n.repNoData || 'No data.') + '</p>');
                                return;
                        }
                        var body = '';
                        $.each(rows, function (i, r) {
                                var label = kind === 'account' ? (r.label || r.platform) : (r.label || r.event);
                                var rate = r.total > 0 ? Math.round((r.sent / r.total) * 100) : 0;
                                body += '<tr>' +
                                        '<td class="uniom-breakdown-label">' + esc(label) + '</td>' +
                                        '<td class="uniom-breakdown-num">' + esc(formatNum(r.total)) + '</td>' +
                                        '<td class="uniom-breakdown-num uniom-stat-ok">' + esc(formatNum(r.sent)) + '</td>' +
                                        '<td class="uniom-breakdown-num' + (r.failed ? ' uniom-stat-bad' : '') + '">' + esc(formatNum(r.failed)) + '</td>' +
                                        '<td class="uniom-breakdown-num">' + esc(rate) + '%</td>' +
                                        '</tr>';
                        });
                        $wrap.html('<table class="uniom-table uniom-breakdown"><thead><tr>' +
                                '<th></th><th>' + esc(i18n.repTotal || 'Total') + '</th><th>' + esc(i18n.repSent || 'Delivered') + '</th><th>' + esc(i18n.repFailed || 'Failed') + '</th><th>' + esc(i18n.repRate || 'Rate') + '</th>' +
                                '</tr></thead><tbody>' + body + '</tbody></table>');
                },

                renderTable: function ($wrap, list) {
                        var rows = '';
                        $.each(list.items || [], function (i, r) {
                                var isIn = r.direction === 'in';
                                var isFailed = r.status === 'failed' || r.status === 'retrying';
                                var rowClass = isIn ? 'is-incoming' : (isFailed ? 'is-failed' : (r.status === 'queued' ? 'is-queued' : ''));

                                var account = r.account_label || r.platform || '';
                                var icon = platformIcon(r.platform);
                                var acctCell = icon
                                        ? '<img class="uniom-mini-logo" loading="lazy" alt="" src="' + esc(icon) + '"> '
                                        : '';
                                acctCell += esc(account || '—');

                                var eventCell = r.event
                                        ? esc(r.event_label)
                                        : '<span class="uniom-muted">' + esc(isIn ? (i18n.repIncomingMsg || 'Incoming') : (i18n.repManualSend || 'Manual')) + '</span>';

                                var errorBit = r.error
                                        ? '<div class="uniom-report-error">' + esc(r.error) + '</div>'
                                        : '';
                                var attemptBit = r.attempts > 1
                                        ? '<div class="uniom-muted">' + esc((i18n.repAttempts || 'Attempts: %d').replace('%d', r.attempts)) + '</div>'
                                        : '';

                                var actions = '';
                                if (isFailed && r.queue_id) {
                                        actions += '<button type="button" class="button button-small" data-retry="' + r.queue_id + '">' + esc(i18n.btnRetry || 'Retry') + '</button> ';
                                }
                                if (r.status === 'queued' && r.queue_id) {
                                        actions += '<button type="button" class="button button-small" data-cancel="' + r.queue_id + '">' + esc(i18n.repCancel || 'Cancel') + '</button> ';
                                }
                                if (r.chat_id) {
                                        actions += '<button type="button" class="button button-small button-link" data-open-inbox="' +
                                                escAttr(r.credential_id) + '" data-chat="' + escAttr(r.chat_id) + '">' + esc(i18n.repOpenInbox || 'Open in Inbox') + '</button>';
                                }

                                rows += '<tr class="uniom-report-row ' + rowClass + '">' +
                                        '<td class="uniom-log-time">' + esc(r.created) + '</td>' +
                                        '<td><span class="uniom-report-source is-' + esc(r.source) + '">' + esc(Reports.sourceLabel(r.source)) + '</span></td>' +
                                        '<td>' + eventCell + '</td>' +
                                        '<td class="uniom-report-account">' + acctCell + '</td>' +
                                        '<td class="uniom-report-to" dir="auto">' + esc(r.recipient) + '</td>' +
                                        '<td>' + esc(Reports.kindLabel(r.kind)) + '</td>' +
                                        '<td><span class="uniom-status uniom-status-' + esc(r.status) + '">' + esc(Reports.statusLabel(r.status)) + '</span>' +
                                                attemptBit + '</td>' +
                                        '<td class="uniom-log-text" data-toggle title="' + escAttr(r.body) + '">' + esc(r.body) + errorBit + '</td>' +
                                        '<td class="uniom-report-actions">' + actions + '</td>' +
                                        '</tr>';
                        });

                        if (!rows) {
                                rows = '<tr><td colspan="9" class="uniom-muted" style="text-align:center;padding:24px">' + esc(i18n.repNoData || 'No messages in this range.') + '</td></tr>';
                        }

                        var page = list.page || 1;
                        var pages = list.pages || 1;
                        var pager = '<div class="uniom-pagination">' +
                                '<button type="button" class="button button-small" data-pg="prev"' + (page <= 1 ? ' disabled' : '') + '>‹</button>' +
                                '<span>' + esc((i18n.repPage || 'Page %1$d of %2$d').replace('%1$d', page).replace('%2$d', pages)) + '</span>' +
                                '<button type="button" class="button button-small" data-pg="next"' + (page >= pages ? ' disabled' : '') + '>›</button>' +
                                '</div>';

                        $wrap.html('<div class="uniom-report-scroll"><table class="uniom-table uniom-report-table"><thead><tr>' +
                                '<th>' + esc(i18n.repColTime || 'Time') + '</th>' +
                                '<th>' + esc(i18n.repColSource || 'Source') + '</th>' +
                                '<th>' + esc(i18n.repColEvent || 'Event') + '</th>' +
                                '<th>' + esc(i18n.repColAccount || 'Account') + '</th>' +
                                '<th>' + esc(i18n.repColTo || 'Recipient') + '</th>' +
                                '<th>' + esc(i18n.repColKind || 'Kind') + '</th>' +
                                '<th>' + esc(i18n.repColStatus || 'Status') + '</th>' +
                                '<th>' + esc(i18n.repColMessage || 'Message') + '</th>' +
                                '<th>' + esc(i18n.repColActions || '') + '</th>' +
                                '</tr></thead><tbody>' + rows + '</tbody></table></div>' + pager);
                }
        };

        /* ------------------------------------------------------------------ */
        /* Inbox                                                               */
        /* ------------------------------------------------------------------ */

        /**
         * window.UniomInboxCtx — the public seam for the inbox.
         *
         * Later inbox modules (media, composer, actions, settings) attach here
         * instead of editing the monolith. Everything is optional: the inbox
         * works unchanged when nothing is registered.
         *
         *   post(action, data)            -> Promise (resolves with data)
         *   i18n                          -> shortcut to UniomAdmin.i18n
         *   state                         -> { thread, credentialId, chatId, rows: Map }
         *   toast(msg, type)              -> non-blocking message, no alert()
         *   hooks.add(name, fn)           -> register a hook
         *   hooks.run(name, payload)      -> call them in order, first non-undefined wins
         *   patchMessages(rows)           -> feed rows through the keyed patcher
         *   registerComposerButton(spec)  -> { id, label, icon, order, onClick }
         *
         * Hooks fired by the core (a module returning anything but undefined
         * takes the call over):
         *
         *   renderMessageMedia { row, el, container }  -> fill the media slot
         *   renderMessageText  { row, text, bubble }   -> render the body instead
         *   decorateRow        { row, el, thread }     -> add per-row UI/attrs
         *   messageActions     { row }                 -> extra menu items
         *   messageMenu        { el, x, y, source }    -> open your own menu
         *   composerSend       { text, thread }        -> { text, format } claims a send
         *   threadRendered     { thread }              -> (re)install thread UI
         *   threadsRendered    { list, threads }       -> decorate the thread list
         *
         * Thread state accessors below exist so a module never has to reach
         * into `Inbox` (or into the DOM) to change a message: mutate through
         * these and call refresh(), and the keyed patcher reconciles exactly
         * the rows that changed.
         */
        var InboxCtx = {
                post: function (action, data) { return post(action, data); },
                i18n: i18n,
                state: {
                        thread: null,
                        credentialId: 0,
                        chatId: '',
                        rows: new Map(),
                        // Read capability from unium_inbox_states: null until the
                        // first answer, then true/false.
                        reactionsSupported: null,
                        // Write capability, latched by the actions module after a
                        // failed reaction. A states poll must never clear this:
                        // only opening another chat does.
                        reactionsWriteFailed: false
                },
                composerButtons: [],

                toast: function (msg, type) {
                        if (!msg) { return; }
                        var $holder = $('.uniom-toasts');
                        if (!$holder.length) {
                                $holder = $('<div class="uniom-toasts" role="status" aria-live="polite">').appendTo('body');
                        }
                        var $toast = $('<div class="uniom-toast">')
                                .addClass('is-' + (type || 'info'))
                                .text(String(msg));
                        $holder.append($toast);
                        setTimeout(function () {
                                $toast.addClass('is-out');
                                setTimeout(function () { $toast.remove(); }, 320);
                        }, 3600);
                },

                hooks: {
                        map: {},

                        add: function (name, fn) {
                                name = String(name || '');
                                if (!name || typeof fn !== 'function') { return; }
                                if (!this.map[name]) { this.map[name] = []; }
                                this.map[name].push(fn);
                        },

                        run: function (name, payload) {
                                var list = this.map[String(name || '')];
                                if (!list || !list.length) { return undefined; }
                                for (var i = 0; i < list.length; i++) {
                                        var out = list[i](payload);
                                        if (out !== undefined) { return out; }
                                }
                                return undefined;
                        }
                },

                /**
                 * Upsert messages into the open thread, then patch.
                 *
                 * This is an upsert by render key, not a window replacement:
                 * `patchMessages([row])` updates that one bubble (or appends it)
                 * and leaves the rest of the conversation alone.
                 */
                patchMessages: function (rows) {
                        return Inbox.setRows(rows);
                },

                /* ---- thread state, for modules that own message behaviour ---- */

                /** The open thread object, or null. */
                thread: function () {
                        return (Inbox.state && Inbox.state.thread) || null;
                },

                /** Live message array of the open thread (read/write by value). */
                messages: function () {
                        return (Inbox.state && Inbox.state.msgs) || [];
                },

                /** One message object by render key, or null. */
                row: function (key) {
                        return Inbox.rowByKey(String(key));
                },

                /** Render key of a message (stored id, else pending id). */
                keyOf: function (row) {
                        return Inbox.keyOf(row);
                },

                /** Per-message state map (reactions, edited flags). */
                states: function () {
                        return (Inbox.state && Inbox.state.states) || {};
                },

                /** Chat info of the open thread (pinned message, members…). */
                chatInfo: function () {
                        return (Inbox.state && Inbox.state.chatInfo) || null;
                },

                /** Merge a patch into the per-message state of one stored row. */
                setState: function (id, patch) {
                        var st = Inbox.state;
                        if (!st || !id) { return; }
                        if (!st.states) { st.states = {}; }
                        var k = String(id);
                        st.states[k] = $.extend({}, st.states[k] || {}, patch || {});
                },

                /** Read (no argument) or set the "older pages exist" flag. */
                hasMore: function (value) {
                        var st = Inbox.state;
                        if (!st) { return false; }
                        if (value !== undefined) { st.hasMore = !!value; }
                        return !!st.hasMore;
                },

                /** Re-run the keyed patcher over the current window. */
                refresh: function (opts) {
                        Inbox.patchMessages(opts || {});
                },

                /** Force one row to be rebuilt from state. */
                rebuild: function (key) {
                        Inbox.rebuildRow(String(key));
                },

                /**
                 * Drop rows from the thread through the patcher's delete path
                 * (`setRows([])` is a no-op — this is the removal seam).
                 */
                removeRows: function (keys) {
                        var st = Inbox.state;
                        if (!st || !keys || !keys.length) { return 0; }
                        var drop = {};
                        for (var i = 0; i < keys.length; i++) { drop[String(keys[i])] = true; }
                        var before = st.msgs.length;
                        st.msgs = $.grep(st.msgs, function (m) { return !drop[Inbox.keyOf(m)]; });
                        var removed = before - st.msgs.length;
                        if (removed > 0) { Inbox.patchMessages(); }
                        return removed;
                },

                /**
                 * Prepend a page of older rows without moving the viewport.
                 *
                 * @return {number} Rows actually added (duplicates skipped).
                 */
                prependRows: function (rows) {
                        var st = Inbox.state;
                        if (!st || !rows || !rows.length) { return 0; }
                        var have = {};
                        $.each(st.msgs, function (i, m) { have[Inbox.keyOf(m)] = true; });
                        var add = [];
                        $.each(rows, function (i, m) {
                                if (m && !have[Inbox.keyOf(m)]) { add.push(m); }
                        });
                        if (!add.length) { return 0; }
                        st.msgs = add.concat(st.msgs);
                        Inbox.patchMessages({ scrollBottom: false });
                        return add.length;
                },

                /** Scroll to a stored row id and flash it for 1.6 s. */
                flash: function (rowId) {
                        Inbox.flashRow(Number(rowId) || 0);
                },

                /** Queue text into the composer without sending it. */
                draft: function (text, focus) {
                        var ta = document.getElementById('uniom-inbox-text');
                        if (!ta) { return false; }
                        ta.value = String(text == null ? '' : text);
                        $(ta).trigger('input');
                        if (focus !== false) { ta.focus(); }
                        return true;
                },

                /** Current reply target ({ mid, label }) or null. */
                replyTarget: function () {
                        return Inbox.replyTo;
                },

                /** Set / clear the reply banner (shared with the send path). */
                setReply: function (reply) {
                        Inbox.replyTo = reply || null;
                        Inbox.showQuoteBar();
                },

                clearReply: function () {
                        Inbox.clearReply();
                },

                /** aria-live feedback for actions. */
                announce: function (message) {
                        Inbox.announce(message);
                },

                /** "HH:MM" / "Yesterday" label for a stored wall-clock value. */
                when: function (raw) {
                        return Inbox.when(raw);
                },

                /** Digits in the site locale (Persian numerals included). */
                number: function (n) {
                        return Inbox.num(n);
                },

                /** Current send-key mode: 'enter' or 'ctrl-enter'. */
                getSendKey: function () {
                        return Inbox.sendKey === 'ctrl-enter' ? 'ctrl-enter' : 'enter';
                },

                /**
                 * Change the send-key mode for this page load. The inbox keydown
                 * handler reads Inbox.sendKey on every key, so no rebinding is
                 * needed; the setting panel persists the choice per user.
                 */
                setSendKey: function (value) {
                        Inbox.sendKey = value === 'ctrl-enter' ? 'ctrl-enter' : 'enter';
                },

                registerComposerButton: function (spec) {
                        // No-op stub: Task 3 fills the composer. Storing the spec
                        // keeps calls harmless when nothing consumes it yet.
                        if (spec && spec.id) { InboxCtx.composerButtons.push(spec); }
                }
        };
        window.UniomInboxCtx = InboxCtx;

        var Inbox = {

                /** Active thread: account chat + optional forum topic. */
                activeThread: null,
                timer: null,
                threadKey: null,
                syncing: false,
                searchTimer: null,
                state: null,
                replyTo: null,
                uiBound: false,
                loadingOlder: false,
                mode: String(Ajax.inboxMode || 'poll'),
                showAccount: Ajax.showAccount === true || Ajax.showAccount === 1 || Ajax.showAccount === '1',
                siteOffset: (Ajax.siteOffset === undefined || Ajax.siteOffset === null) ? null : Number(Ajax.siteOffset),
                locale: String(Ajax.locale || ''),
                quickReplies: Array.isArray(Ajax.quickReplies) ? Ajax.quickReplies : [],
                composer: Ajax.composer || {},
                // Enter sends unless the site says Ctrl/⌘+Enter does (SET-10).
                sendKey: (Ajax.composer && Ajax.composer.sendKey === 'ctrl-enter') ? 'ctrl-enter' : 'enter',
                textLimit: Number(Ajax.composer && Ajax.composer.maxChars) > 0 ? Number(Ajax.composer.maxChars) : 4096,

                /** Keyed renderer state: one element per row key, never rebuilt. */
                rowMap: new Map(),
                failedText: {},
                sending: {},

                /** Display name for a thread; numeric ids only as a last resort. */
                titleOf: function (t) {
                        if (!t) { return ''; }
                        return String(t.chat_title || '') || ((i18n.chatFallback || 'Chat') + ' ' + String(t.chat_id));
                },

                filters: {
                        credential_id: 0,
                        platform: '',
                        type: '',
                        unread: false,
                        search: ''
                },

                init: function () {
                        Inbox.bindReceiving();
                        if (!$('#uniom-threads').length) { return; }

                        Inbox.loadThreads();
                        Inbox.bindUi();
                        Inbox.consumeDeepLink();

                        // WP-Cron waits for site traffic; nudge a poll when the
                        // tab opens so a quiet store still shows new replies.
                        if (Inbox.mode === 'poll') {
                                Inbox.sync();
                        }

                        $('#uniom-inbox-account').on('change', function () {
                                Inbox.filters.credential_id = parseInt($(this).val(), 10) || 0;
                                Inbox.loadThreads();
                        });
                        $('#uniom-inbox-platforms').on('click', '.uniom-chip', function () {
                                var slug = String($(this).data('platform') || '');
                                $('#uniom-inbox-platforms .uniom-chip').removeClass('is-active');
                                $(this).addClass('is-active');
                                Inbox.filters.platform = slug;
                                Inbox.loadThreads();
                        });
                        $('#uniom-inbox-unread').on('change', function () {
                                Inbox.filters.unread = $(this).is(':checked');
                                Inbox.loadThreads();
                        });
                        $('#uniom-inbox-search').on('input', function () {
                                var value = $(this).val();
                                clearTimeout(Inbox.searchTimer);
                                Inbox.searchTimer = setTimeout(function () {
                                        Inbox.filters.search = $.trim(value);
                                        Inbox.loadThreads();
                                }, 350);
                        });
                        $('#uniom-inbox-refresh').on('click', function () {
                                var $b = $(this);
                                buttonBusy($b, true);
                                if (Inbox.mode === 'poll') {
                                        Inbox.sync();
                                } else {
                                        Inbox.refreshOpen();
                                }
                                setTimeout(function () { buttonBusy($b, false); }, 600);
                        });
                        $(document).on('click', '#uniom-inbox-enable-all', function () {
                                var $b = $(this);
                                buttonBusy($b, true);
                                post('unium_accounts_enable_all', {}).done(function (d) {
                                        alert(d.message);
                                        window.location.reload();
                                }).fail(function (m) { alert(m); }).always(function () { buttonBusy($b, false); });
                        });

                        // One delegated pair of bindings survives every re-render.
                        $(document).on('click', '#uniom-inbox-send', Inbox.reply);
                        $(document).on('keydown', '#uniom-inbox-text', function (e) {
                                // An IME composition (Persian, Chinese…) owns Enter:
                                // a mid-composition key must never send. jQuery does
                                // not proxy isComposing, so read the native event
                                // (keyCode 229 is what Chrome reports while composing).
                                var native = e.originalEvent || e;
                                if (native.isComposing || native.keyCode === 229 || e.which === 229) { return; }
                                if (e.key !== 'Enter' || e.shiftKey || e.altKey) { return; }
                                var mod = e.ctrlKey || e.metaKey;
                                if (Inbox.sendKey === 'ctrl-enter' && !mod) { return; }
                                e.preventDefault();
                                Inbox.reply();
                        });
                        $(document).on('input', '#uniom-inbox-text', function () {
                                // Auto-grow to five lines, then scroll instead of
                                // pushing the thread out of the viewport.
                                var cs = window.getComputedStyle(this);
                                var lh = parseFloat(cs.lineHeight) || 20;
                                var pad = (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0);
                                var border = (parseFloat(cs.borderTopWidth) || 0) + (parseFloat(cs.borderBottomWidth) || 0);
                                var max = Math.round(lh * 5 + pad + border);
                                this.style.height = 'auto';
                                this.style.height = Math.min(this.scrollHeight + border, max) + 'px';
                                this.style.overflowY = this.scrollHeight + border > max ? 'auto' : 'hidden';
                        });

                        clearInterval(Inbox.timer);
                        Inbox.timer = setInterval(function () {
                                if (Inbox.mode === 'poll') {
                                        Inbox.sync();
                                } else {
                                        Inbox.refreshOpen();
                                }
                        }, 60000);
                },

                /** Receive-mode controls live on the Advanced tab. */
                bindReceiving: function () {
                        if (!$('#uniom-webhook-row').length) { return; }

                        var $mode = $('input[name="inbox_mode"]');
                        var applyMode = function () {
                                Inbox.mode = $mode.filter(':checked').val() === 'webhook' ? 'webhook' : 'poll';
                                $('#uniom-webhook-row').toggle(Inbox.mode === 'webhook');
                        };
                        applyMode();

                        $mode.on('change', function () {
                                var previous = Inbox.mode;
                                applyMode();
                                if (Inbox.mode === 'poll' && previous === 'webhook') {
                                        post('unium_webhook_set', { remove: 1 }).done(function () {
                                                $('#uniom-webhook-activate').show();
                                                $('#uniom-webhook-remove').hide();
                                        }).fail(function (m) { alert(m); });
                                }
                        });

                        $('#uniom-inbox-self-updates').on('change', function () {
                                var $box = $(this);
                                var $res = $('#uniom-inbox-self-result');
                                post('unium_inbox_self_updates', { enabled: $box.is(':checked') ? 1 : 0 }).done(function (d) {
                                        inlineResult($res, d.message, 'ok');
                                }).fail(function (m) {
                                        $box.prop('checked', !$box.is(':checked'));
                                        inlineResult($res, m, 'bad');
                                });
                        });

                        $('#uniom-webhook-copy').on('click', function () {
                                var $b = $(this);
                                var label = $b.text();
                                if (navigator.clipboard) { navigator.clipboard.writeText($('#uniom-webhook-url').text()); }
                                $b.text(i18n.copied || 'Copied');
                                setTimeout(function () { $b.text(label); }, 1200);
                        });

                        $('#uniom-webhook-activate').on('click', function () {
                                var $b = $(this);
                                buttonBusy($b, true);
                                post('unium_webhook_set', {}).done(function (d) {
                                        alert(d.message);
                                        $('#uniom-webhook-remove').show();
                                        $b.hide();
                                }).fail(function (m) { alert(m); }).always(function () { buttonBusy($b, false); });
                        });

                        $('#uniom-webhook-remove').on('click', function () {
                                var $b = $(this);
                                buttonBusy($b, true);
                                post('unium_webhook_set', { remove: 1 }).done(function (d) {
                                        alert(d.message);
                                        $mode.filter('[value="poll"]').prop('checked', true);
                                        Inbox.mode = 'poll';
                                        $('#uniom-webhook-row').hide();
                                        $('#uniom-webhook-activate').show();
                                        $b.hide();
                                }).fail(function (m) { alert(m); }).always(function () { buttonBusy($b, false); });
                        });
                },

                /** Open a conversation handed over by the Reports tab. */
                consumeDeepLink: function () {
                        var raw = null;
                        try { raw = window.sessionStorage.getItem('uniomOpenThread'); } catch (e) { return; }
                        if (!raw) { return; }
                        try { window.sessionStorage.removeItem('uniomOpenThread'); } catch (e) { /* ignore */ }

                        var want;
                        try { want = JSON.parse(raw); } catch (e) { return; }
                        if (!want || !want.chat_id) { return; }

                        var tries = 0;
                        var timer = setInterval(function () {
                                tries++;
                                if (!document.getElementById('uniom-threads') || tries > 20) {
                                        clearInterval(timer);
                                        return;
                                }
                                var sel = '.uniom-inbox-thread-btn[data-chat="' + String(want.chat_id).replace(/["\\]/g, '') + '"][data-credential="' + (parseInt(want.credential_id, 10) || 0) + '"]';
                                var $btn = $(sel).first();
                                if ($btn.length) {
                                        clearInterval(timer);
                                        $btn.trigger('click');
                                }
                        }, 250);
                },

                refreshOpen: function () {
                        Inbox.loadThreads();
                        if (Inbox.activeThread) { Inbox.openThread(Inbox.activeThread, true); }
                },

                /** Split a stored 'Y-m-d H:i:s' wall-clock value (site timezone). */
                parseWall: function (raw) {
                        var m = String(raw || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
                        if (!m) { return null; }
                        return { key: m[1] + '-' + m[2] + '-' + m[3], y: +m[1], mo: +m[2], d: +m[3], h: m[4], mi: m[5] };
                },

                pad2: function (n) { return (n < 10 ? '0' : '') + n; },

                localToday: function () {
                        var n = new Date();
                        return n.getFullYear() + '-' + Inbox.pad2(n.getMonth() + 1) + '-' + Inbox.pad2(n.getDate());
                },

                /** Site wall clock, recomputed on every call so "today" rolls over at midnight. */
                siteNow: function () {
                        if (Inbox.siteOffset === null) { return null; }
                        return new Date(Date.now() + Inbox.siteOffset * 1000);
                },

                todayKey: function () {
                        var n = Inbox.siteNow();
                        if (!n) { return Inbox.localToday(); }
                        return n.getUTCFullYear() + '-' + Inbox.pad2(n.getUTCMonth() + 1) + '-' + Inbox.pad2(n.getUTCDate());
                },

                /** "Today" / "Yesterday" / date; year only when it is not this year. */
                dayLabel: function (raw) {
                        var p = Inbox.parseWall(raw);
                        if (!p) { return String(raw || ''); }
                        var today = Inbox.todayKey();
                        if (p.key === today) { return i18n.today || 'Today'; }
                        // todayKey is 'Y-m-d' without a clock, so parse it apart.
                        var t = String(today).match(/^(\d{4})-(\d{2})-(\d{2})/);
                        if (t) {
                                var y = new Date(+t[1], +t[2] - 1, +t[3]);
                                y.setDate(y.getDate() - 1);
                                var yk = y.getFullYear() + '-' + Inbox.pad2(y.getMonth() + 1) + '-' + Inbox.pad2(y.getDate());
                                if (p.key === yk) { return i18n.yesterday || 'Yesterday'; }
                        }
                        var siteNow = Inbox.siteNow();
                        var year = siteNow ? siteNow.getUTCFullYear() : new Date().getFullYear();
                        var opts = { day: 'numeric', month: 'long' };
                        if (p.y !== year) { opts.year = 'numeric'; }
                        return new Date(p.y, p.mo - 1, p.d).toLocaleDateString(Inbox.locale || undefined, opts);
                },

                /** HH:MM — messenger style, no seconds. */
                clockTime: function (raw) {
                        var p = Inbox.parseWall(raw);
                        if (!p) { return String(raw || ''); }
                        return new Date(p.y, p.mo - 1, p.d, +p.h, +p.mi)
                                .toLocaleTimeString(Inbox.locale ? [Inbox.locale] : [], { hour: '2-digit', minute: '2-digit', hour12: false });
                },

                when: function (raw) {
                        if (!raw) { return ''; }
                        var p = Inbox.parseWall(raw);
                        if (!p) { return String(raw); }
                        return p.key === Inbox.todayKey() ? Inbox.clockTime(raw) : Inbox.dayLabel(raw);
                },

                typeLabel: function (group) {
                        if (group === 'group') { return i18n.typeGroup || 'Groups'; }
                        if (group === 'channel') { return i18n.typeChannel || 'Channels'; }
                        return i18n.typePrivate || 'Private';
                },

                topicLabel: function (topic) {
                        if (topic && topic.title) { return String(topic.title); }
                        var id = topic ? Number(topic.thread_id) : 0;
                        return id === 0 ? (i18n.topicGeneral || 'General') : (i18n.topicPrefix || 'Topic #') + id;
                },

                topicCountLabel: function (n) {
                        n = Number(n) || 0;
                        if (n === 1) { return i18n.topicOne || '1 topic'; }
                        return String(i18n.topics || '%d topics').replace('%d', n);
                },

                hasRail: function (topics) {
                        var rail = false;
                        $.each(topics || [], function (i, tp) {
                                if (Number(tp.thread_id) > 0) { rail = true; return false; }
                        });
                        return rail;
                },

                filtersPayload: function () {
                        return {
                                credential_id: Inbox.filters.credential_id,
                                platform: Inbox.filters.platform,
                                type: Inbox.filters.type,
                                unread: Inbox.filters.unread ? 1 : 0,
                                search: Inbox.filters.search
                        };
                },

                /** Poll Uniom (all accounts or the selected one) then refresh. */
                sync: function () {
                        if (Inbox.syncing) { return; }
                        Inbox.syncing = true;
                        post('unium_inbox_sync', { credential_id: Inbox.filters.credential_id }).always(function () {
                                Inbox.syncing = false;
                                Inbox.refreshOpen();
                        });
                },

                isActive: function (t) {
                        return !!Inbox.activeThread
                                && parseInt(Inbox.activeThread.credential_id, 10) === parseInt(t.credential_id, 10)
                                && String(Inbox.activeThread.chat_id) === String(t.chat_id);
                },

                setTabBadge: function (unread) {
                        var $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                        if (unread) {
                                if (!$tabBadge.length) {
                                        $('.uniom-tabs .nav-tab[href*="tab=inbox"]').append('<span class="uniom-badge-unread"></span>');
                                        $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                                }
                                $tabBadge.text(Inbox.num(unread));
                        } else {
                                $tabBadge.remove();
                        }
                },

                setRowBadge: function (thread, count) {
                        var $row = $('.uniom-inbox-thread-btn[data-chat="' + String(thread.chat_id).replace(/["\\]/g, '') + '"][data-credential="' + parseInt(thread.credential_id, 10) + '"]');
                        $row.find('.uniom-badge-unread').remove();
                        if (count > 0) {
                                $row.find('.uniom-thread-side').append($('<span class="uniom-badge-unread">').text(Inbox.num(count)));
                        }
                },

                applyFacets: function (facets) {
                        if (!facets) { return; }
                        var perPlatform = facets.chat_platforms || facets.platforms || {};
                        $('#uniom-inbox-platforms [data-count-for]').each(function () {
                                var slug = String($(this).data('count-for'));
                                var n = perPlatform[slug] ? Number(perPlatform[slug]) : 0;
                                $(this).text(n ? n : '');
                        });
                        Inbox.setTabBadge(Number(facets.total_unread || 0));
                },

                /** Open (or re-open) one conversation from the list. */
                selectThread: function (t, $btn) {
                        Inbox.threadKey = null;
                        Inbox.activeThread = {
                                credential_id: parseInt(t.credential_id, 10) || 0,
                                chat_id: String(t.chat_id),
                                chat_title: String(t.chat_title || '') === String(t.chat_id) ? '' : String(t.chat_title || ''),
                                account_label: t.account_label || '',
                                platform: t.platform || '',
                                platform_label: t.platform_label || '',
                                chat_type: t.chat_type || '',
                                type_group: t.type_group || 'private',
                                is_forum: !!parseInt(t.is_forum, 10),
                                topic_count: parseInt(t.topic_count, 10) || 0,
                                account_missing: !!t.account_missing,
                                topic_id: null
                        };
                        if ($btn && $btn.length) {
                                $('#uniom-threads .uniom-inbox-thread-btn').removeClass('is-active').attr('aria-pressed', 'false');
                                $btn.addClass('is-active').attr('aria-pressed', 'true');
                        }
                        Inbox.openThread(Inbox.activeThread);
                },

                loadThreads: function () {
                        post('unium_inbox_threads', Inbox.filtersPayload()).done(function (d) {
                                Inbox.applyFacets(d.facets);
                                Inbox.dirSeq = (Inbox.dirSeq || 0) + 1;

                                // A module may take over the whole list (folders,
                                // keyed rows, per-folder scroll). Returning anything
                                // but undefined claims the render.
                                var claimed = InboxCtx.hooks.run('renderThreads', {
                                        threads: d.threads || [],
                                        facets: d.facets || null,
                                        container: document.getElementById('uniom-threads'),
                                        open: function (t) { Inbox.selectThread(t, null); }
                                });
                                if (claimed !== undefined) {
                                        var $scroll = $('#uniom-threads .uniom-tl-scroll');
                                        Inbox.directoryResults($scroll.length ? $scroll : $('#uniom-threads'));
                                        return;
                                }

                                var $list = $('#uniom-threads').empty();
                                if (!d.threads.length) {
                                        $list.append('<p class="uniom-inbox-nothing">' + esc(i18n.noConv || 'No conversations yet. Customer replies will appear here.') + '</p>');
                                }
                                $.each(d.threads, function (i, t) {
                                        var type = t.type_group || 'private';
                                        var icon = platformIcon(t.platform);

                                        var title = Inbox.titleOf(t);
                                        var $avatar = $('<span class="uniom-thread-avatar">');
                                        if (icon) {
                                                $avatar.append($('<img class="uniom-mini-logo" loading="lazy" alt="">').attr('src', icon));
                                        } else {
                                                $avatar.append($('<span class="uniom-avatar-fallback" aria-hidden="true">').text(title.slice(0, 1)));
                                        }
                                        $avatar.append(
                                                $('<span class="uniom-type-badge">')
                                                        .addClass('type-' + type)
                                                        .attr('title', Inbox.typeLabel(type))
                                                        .attr('aria-label', Inbox.typeLabel(type))
                                        );

                                        var $side = $('<span class="uniom-thread-side">').append(
                                                $('<span class="uniom-inbox-time">').text(Inbox.when(t.last_at))
                                        );
                                        if (parseInt(t.unread, 10) > 0) {
                                                $side.append($('<span class="uniom-badge-unread">').text(Inbox.num(t.unread)));
                                        }
                                        if (parseInt(t.topic_count, 10) > 0) {
                                                $side.append($('<span class="uniom-topic-pill">').text(Inbox.topicCountLabel(t.topic_count)));
                                        }

                                        var $main = $('<span class="uniom-thread-main">').append(
                                                        $('<span class="uniom-thread-head">').append(
                                                                $('<strong class="uniom-thread-title">').text(title)
                                                        )
                                                );
                                        var accountLine = Inbox.showAccount ? (t.account_label || t.platform_label || '') : '';
                                        if (accountLine) {
                                                $main.append($('<span class="uniom-thread-sub">').text(accountLine));
                                        }
                                        $main.append($('<span class="uniom-inbox-preview">').text((t.last_dir === 'out' ? (i18n.you || 'You') + ': ' : '') + (t.last_text || '')));

                                        var $btn = $('<button type="button" class="uniom-inbox-thread-btn">')
                                                .toggleClass('is-active', Inbox.isActive(t))
                                                .attr('aria-pressed', Inbox.isActive(t) ? 'true' : 'false')
                                                .attr('data-chat', t.chat_id)
                                                .attr('data-credential', t.credential_id)
                                                .append($avatar, $main, $side);
                                        if (t.account_missing) {
                                                $btn.addClass('is-offline').attr('title', i18n.acctNoKey || 'This account has no API key — replies are disabled.');
                                        }
                                        $btn.on('click', function () {
                                                Inbox.selectThread(t, $btn);
                                        });
                                        $list.append($btn);
                                });
                                Inbox.directoryResults($list);
                                // The list was rebuilt: modules may decorate rows
                                // (drafts, presence) on `threadsRendered`.
                                InboxCtx.hooks.run('threadsRendered', { list: $list[0], threads: d.threads || [] });
                        }).fail(function (m) {
                                $('#uniom-threads').html('<p class="uniom-hint" style="padding:16px">' + esc(m) + '</p>');
                        });
                },

                directoryResults: function ($list) {
                        var term = $.trim(Inbox.filters.search || '');
                        if (term.length < 2) { return; }
                        var seq = Inbox.dirSeq;
                        var credentialId = parseInt(Inbox.filters.credential_id, 10) || 0;
                        post('unium_directory_search', { search: term, credential_id: credentialId }).done(function (d) {
                                if (seq !== Inbox.dirSeq || !$('#uniom-threads').length) { return; }
                                var results = d.results || [];
                                if (!results.length) { return; }
                                var $wrap = $('<div class="uniom-dir-results">').append(
                                        $('<p class="uniom-dir-head">').text(i18n.directory || 'Contacts and chats')
                                );
                                $.each(results, function (i, r) {
                                        var type = r.type_group || 'private';
                                        var title = Inbox.titleOf(r);
                                        var icon = platformIcon(r.platform);
                                        var $avatar = $('<span class="uniom-thread-avatar">');
                                        if (icon) {
                                                $avatar.append($('<img class="uniom-mini-logo" loading="lazy" alt="">').attr('src', icon));
                                        } else {
                                                $avatar.append($('<span class="uniom-avatar-fallback" aria-hidden="true">').text(title.slice(0, 1)));
                                        }
                                        $avatar.append(
                                                $('<span class="uniom-type-badge">')
                                                        .addClass('type-' + type)
                                                        .attr('title', Inbox.typeLabel(type))
                                                        .attr('aria-label', Inbox.typeLabel(type))
                                        );
                                        var tags = [];
                                        if (Inbox.showAccount && (r.account_label || r.platform_label)) {
                                                tags.push(r.account_label || r.platform_label);
                                        }
                                        if (parseInt(r.is_admin, 10)) {
                                                tags.push(i18n.owned || 'You can post');
                                        }
                                        if (!r.has_thread) {
                                                tags.push(i18n.newConv || 'New conversation');
                                        }
                                        var $main = $('<span class="uniom-thread-main">').append(
                                                $('<span class="uniom-thread-head">').append(
                                                        $('<strong class="uniom-thread-title">').text(title)
                                                ),
                                                $('<span class="uniom-thread-sub">').text(tags.join(' · '))
                                        );
                                        var $btn = $('<button type="button" class="uniom-inbox-thread-btn uniom-dir-result">')
                                                .attr('data-chat', r.chat_id)
                                                .attr('data-credential', r.credential_id)
                                                .append($avatar, $main);
                                        $btn.on('click', function () {
                                                Inbox.threadKey = null;
                                                Inbox.activeThread = {
                                                        credential_id: parseInt(r.credential_id, 10) || 0,
                                                        chat_id: String(r.chat_id),
                                                        chat_title: String(r.chat_title || ''),
                                                        account_label: r.account_label || '',
                                                        platform: r.platform || '',
                                                        platform_label: r.platform_label || '',
                                                        chat_type: r.chat_type || '',
                                                        type_group: type,
                                                        is_forum: false,
                                                        topic_count: 0,
                                                        account_missing: false,
                                                        topic_id: null
                                                };
                                                $('#uniom-threads .uniom-inbox-thread-btn').removeClass('is-active').attr('aria-pressed', 'false');
                                                $btn.addClass('is-active').attr('aria-pressed', 'true');
                                                Inbox.openThread(Inbox.activeThread);
                                        });
                                        $wrap.append($btn);
                                });
                                $list.append($wrap);
                        });
                },

                /** Stable identity for one open conversation. */
                threadSig: function (thread) {
                        return String(thread.credential_id) + '|' + String(thread.chat_id) + '|' +
                                (thread.topic_id === null || thread.topic_id === undefined ? 'all' : String(thread.topic_id));
                },

                parseMedia: function (m) {
                        if (!m || !m.media) { return null; }
                        if (typeof m.media === 'object') { return m.media; }
                        try { return JSON.parse(m.media); } catch (e) { return null; }
                },

                mediaUrl: function () {
                        // The core never builds a media URL: a URL that carries
                        // the admin write nonce would hand anyone who sees it
                        // (history, logs, a pasted link) every admin-ajax write
                        // action. The media module fetches its files through
                        // short-lived read tickets instead; without the module a
                        // bubble renders a labelled card with no link at all.
                        return '';
                },

                fmtSize: function (bytes) {
                        var b = Number(bytes) || 0;
                        if (!b) { return ''; }
                        if (b < 1024) { return b + ' B'; }
                        if (b < 1048576) { return Math.round(b / 1024) + ' KB'; }
                        var mb = String(Math.round(b / 1048576 * 10) / 10);
                        return mb.replace('.', Inbox.locale && Inbox.locale.indexOf('fa') === 0 ? '٫' : '.') + ' MB';
                },

                num: function (n) {
                        var s = String(n);
                        if (Inbox.locale && Inbox.locale.indexOf('fa') === 0) {
                                s = s.replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; });
                        }
                        return s;
                },

                fmtDur: function (s) {
                        s = Math.max(0, Math.round(Number(s) || 0));
                        var m = Math.floor(s / 60);
                        var r = s % 60;
                        return m + ':' + (r < 10 ? '0' : '') + r;
                },

                /** Quoted-text preview for a message that replies to another. */
                replyPreview: function (m) {
                        var st = Inbox.state;
                        var mid = Number(m.reply_mid) || 0;
                        if (!mid) { return ''; }
                        var found = null;
                        if (st) {
                                $.each(st.msgs, function (i, x) {
                                        if (Number(x.message_id) === mid) { found = x; return false; }
                                });
                        }
                        if (!found) { return (i18n.replyToMid || 'Reply to') + ' #' + mid; }
                        var who = found.direction === 'out' ? (i18n.you || 'You') : (found.sender_name || '');
                        var snippet = String(found.text || '').replace(/\s+/g, ' ').slice(0, 90);
                        return (who ? who + ': ' : '') + snippet;
                },

                openThread: function (thread, silent) {
                        if (!thread) { return; }
                        if (silent) {
                                var $draft = $('#uniom-inbox-text');
                                if ($draft.is(':focus') || $.trim($draft.val())) { return; }
                        }

                        var sig = Inbox.threadSig(thread);
                        var fresh = !Inbox.state || Inbox.state.sig !== sig;
                        if (fresh) {
                                Inbox.state = {
                                        sig: sig,
                                        thread: thread,
                                        msgs: [],
                                        hasMore: false,
                                        hasNewer: false,
                                        rail: false,
                                        topics: [],
                                        chatInfo: null,
                                        states: {},
                                        statesDone: false,
                                        supportedStates: true
                                };
                                Inbox.replyTo = null;
                                // The read capability is per account+platform:
                                // forget the previous thread's answer until states
                                // land. The latched *write* failure is cleared by
                                // the actions module on the chat change, never here.
                                InboxCtx.state.reactionsSupported = null;
                                var $view = $('#uniom-thread-view').empty();
                                $view.append(
                                        $('<div class="uniom-conv-head">').append(
                                                $('<div class="uniom-conv-title">').append($('<strong>').text(Inbox.titleOf(thread)))
                                        )
                                );
                                $view.append('<p class="uniom-loading"><span class="spinner is-active"></span></p>');
                                Inbox.loadChatInfo(thread);
                        }

                        var st = Inbox.state;
                        thread = st.thread;
                        var payload = { credential_id: thread.credential_id, chat_id: thread.chat_id };
                        if (thread.topic_id !== null && thread.topic_id !== undefined) {
                                payload.thread_id = thread.topic_id;
                        }

                        var $old = $('#uniom-inbox-msgs');
                        var atBottom = !$old.length || ($old.scrollTop() + $old.outerHeight() >= $old[0].scrollHeight - 40);

                        post('unium_inbox_messages', payload).done(function (d) {
                                if (!Inbox.state || Inbox.state.sig !== sig) { return; }
                                Inbox.applyFetch(d, fresh ? 'fresh' : (silent ? 'merge' : 'latest'), atBottom);
                        }).fail(function (m) {
                                if (!silent) {
                                        $('#uniom-thread-view').html('<p class="uniom-hint">' + esc(m) + '</p>');
                                }
                        });
                },

                applyFetch: function (d, mode, atBottom) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var thread = st.thread;
                        var meta = d.chat || {};
                        thread.chat_type = meta.chat_type || thread.chat_type || '';
                        thread.type_group = meta.type_group || thread.type_group || 'private';
                        thread.is_forum = !!Number(meta.is_forum);
                        if (meta.chat_title && (!thread.chat_title || /^\d+$/.test(String(thread.chat_title)))) {
                                thread.chat_title = meta.chat_title;
                        }
                        st.topics = d.topics || [];
                        st.rail = Inbox.hasRail(st.topics);
                        st.hasMore = !!d.has_more;
                        st.hasNewer = !!d.has_newer;

                        var incoming = d.messages || [];
                        // A poll can land while a send is in flight: when the
                        // server already stored that row, the optimistic copy is
                        // the same message and must not survive as a second bubble.
                        var storedCmid = {};
                        $.each(incoming, function (i, m) {
                                if (m && m.client_msg_id) { storedCmid[String(m.client_msg_id)] = true; }
                        });
                        var keepPending = function (m) {
                                if (!m.__pending) { return true; }
                                return !(m.client_msg_id && storedCmid[String(m.client_msg_id)]);
                        };

                        if (mode === 'merge') {
                                var kept = [];
                                $.each(st.msgs, function (i, m) {
                                        if (keepPending(m)) {
                                                kept.push(m);
                                        } else {
                                                delete Inbox.failedText[Inbox.keyOf(m)];
                                        }
                                });
                                st.msgs = kept;
                                var byId = {};
                                $.each(st.msgs, function (i, m) { byId[String(m.id)] = i; });
                                $.each(incoming, function (i, m) {
                                        if (byId[String(m.id)] !== undefined) {
                                                st.msgs[byId[String(m.id)]] = m;
                                        } else {
                                                st.msgs.push(m);
                                        }
                                });
                                Inbox.sortRows(st.msgs);
                                // Patch in place: unchanged rows keep their
                                // elements, so an open editor and the caret live on.
                                Inbox.patchMessages({ scrollBottom: atBottom === true ? true : undefined });
                                Inbox.afterFetch(d, thread);
                                Inbox.applyNewer();
                                return;
                        }

                        // Fresh / latest window: keep local optimistic rows so a
                        // send in flight is not swallowed by the refresh.
                        var pending = $.grep(st.msgs || [], function (m) {
                                return !!m.__pending && keepPending(m);
                        });
                        st.msgs = incoming.slice().concat(pending);
                        Inbox.sortRows(st.msgs);
                        if (mode === 'fresh') {
                                Inbox.renderThread(thread, { clearDraft: true });
                        } else {
                                Inbox.renderThread(thread, {});
                        }
                        Inbox.patchMessages({ scrollBottom: true });
                        Inbox.afterFetch(d, thread);
                        Inbox.fetchStates();
                        Inbox.applyNewer();
                },

                /** Newest last, optimistic rows pinned to the end until stored. */
                sortRows: function (rows) {
                        rows.sort(function (a, b) {
                                var pa = a.__pending ? 1 : 0;
                                var pb = b.__pending ? 1 : 0;
                                if (pa !== pb) { return pa - pb; }
                                return (Number(a.id) || 0) - (Number(b.id) || 0);
                        });
                        return rows;
                },

                /** Show that newer messages exist below the loaded window. */
                applyNewer: function () {
                        var st = Inbox.state;
                        var $btn = $('#uniom-jump-latest');
                        if (!st || !$btn.length) { return; }
                        $btn.toggleClass('is-newer', !!st.hasNewer);
                        if (st.hasNewer) {
                                $btn.addClass('is-visible')
                                        .attr('title', i18n.newerBelow || 'Newer messages are available')
                                        .attr('aria-label', i18n.newerBelow || 'Newer messages are available');
                        } else {
                                $btn.attr('title', i18n.jumpLatest || 'Jump to latest')
                                        .attr('aria-label', i18n.jumpLatest || 'Jump to latest');
                        }
                },

                afterFetch: function (d, thread) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        Inbox.setTabBadge(Number(d.unread || 0));
                        var remaining = 0;
                        if (st.rail) {
                                $.each(st.topics, function (i, tp) { remaining += Number(tp.unread || 0); });
                        }
                        Inbox.setRowBadge(thread, remaining);
                },

                renderThread: function (thread, opts) {
                        opts = opts || {};
                        var st = Inbox.state;
                        if (!st) { return; }

                        var draft = '';
                        var hadFocus = false;
                        if (!opts.clearDraft) {
                                var $oldTa = $('#uniom-inbox-text');
                                if ($oldTa.length) {
                                        draft = $oldTa.val();
                                        hadFocus = $oldTa.is(':focus');
                                }
                        }

                        var $view = $('#uniom-thread-view').empty();
                        // The message container is recreated here: rebind the
                        // renderer to the new nodes instead of pointing at dead ones.
                        Inbox.rowMap.clear();
                        $view.append($('<div class="uniom-sr-live" id="uniom-inbox-live" role="status" aria-live="polite">'));

                        var convSub = Inbox.showAccount ? (thread.account_label || thread.platform_label || '') : '';
                        var $titleWrap = $('<div class="uniom-conv-title" role="button" tabindex="0">').append(
                                $('<strong>').text(Inbox.titleOf(thread))
                        );
                        if (convSub) {
                                $titleWrap.append($('<span class="uniom-conv-sub">').text(convSub));
                        }
                        $titleWrap.on('click', function () { Inbox.toggleProfile(); });
                        $titleWrap.on('keydown', function (e) {
                                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); Inbox.toggleProfile(); }
                        });

                        var $searchBtn = $('<button type="button" class="uniom-icon-btn" id="uniom-thread-search-toggle">')
                                .attr('title', i18n.searchInChat || 'Search in chat')
                                .attr('aria-label', i18n.searchInChat || 'Search in chat')
                                .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15.5 14h-.8l-.3-.3a6.5 6.5 0 1 0-.7.7l.3.3v.8l5 5 1.5-1.5-5-5zm-6 0a4.5 4.5 0 1 1 0-9 4.5 4.5 0 0 1 0 9z"/></svg>');

                        $view.append(
                                $('<div class="uniom-conv-head">').append(
                                        $titleWrap,
                                        $('<span class="uniom-conv-tools">').append(
                                                $searchBtn,
                                                $('<span class="uniom-conv-type">').addClass('type-' + thread.type_group).attr('title', Inbox.typeLabel(thread.type_group)).attr('aria-label', Inbox.typeLabel(thread.type_group))
                                        )
                                )
                        );

                        $view.append($('<div class="uniom-pinned-bar" id="uniom-pinned-bar">').hide());
                        $view.append(
                                $('<div class="uniom-thread-search" id="uniom-thread-search">').hide().append(
                                        $('<input type="search" class="uniom-input" id="uniom-thread-search-input">').attr('placeholder', i18n.searchPh || 'Search in this chat…'),
                                        $('<div class="uniom-thread-search-results" id="uniom-thread-search-results">')
                                )
                        );

                        if (st.rail) {
                                var $rail = $('<div class="uniom-topic-rail" role="tablist">');
                                var makeChip = function (topicId, label, unread) {
                                        var $chip = $('<button type="button" class="uniom-topic-chip" role="tab">')
                                                .append($('<span class="uniom-topic-name">').text(label));
                                        if (unread > 0) {
                                                $chip.append($('<span class="uniom-badge-unread">').text(Inbox.num(unread)));
                                        }
                                        $chip.on('click', function () {
                                                thread.topic_id = topicId;
                                                Inbox.openThread(thread);
                                        });
                                        return $chip;
                                };

                                var $all = makeChip(null, i18n.topicAll || 'All messages', 0);
                                if (thread.topic_id === null) { $all.addClass('is-active').attr('aria-selected', 'true'); }
                                $rail.append($all);

                                $.each(st.topics, function (i, tp) {
                                        var id = Number(tp.thread_id);
                                        var $chip = makeChip(id, Inbox.topicLabel(tp), Number(tp.unread || 0));
                                        if (thread.topic_id !== null && Number(thread.topic_id) === id) {
                                                $chip.addClass('is-active').attr('aria-selected', 'true');
                                        }
                                        $rail.append($chip);
                                });
                                $view.append($rail);
                        }

                        $view.append(
                                $('<div class="uniom-thread-body">').append(
                                        $('<div class="uniom-inbox-thread-messages" id="uniom-inbox-msgs">'),
                                        $('<button type="button" class="uniom-jump-latest" id="uniom-jump-latest">')
                                                .attr('title', i18n.jumpLatest || 'Jump to latest')
                                                .attr('aria-label', i18n.jumpLatest || 'Jump to latest')
                                                .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16l-6-6h12z"/></svg>')
                                )
                        );

                        $('#uniom-inbox-msgs', $view).on('scroll', function () {
                                var el = this;
                                if (el.scrollTop < 48) { Inbox.loadOlder(); }
                                var atB = el.scrollTop + el.clientHeight >= el.scrollHeight - 60;
                                $('#uniom-jump-latest').toggleClass('is-visible', !atB && Inbox.state && Inbox.state.msgs.length > 0);
                        });

                        if (thread.account_missing) {
                                $view.append($('<div class="uniom-inbox-notice">').text(i18n.acctNoKey || 'This account has no API key — replies are disabled.'));
                        } else if (st.rail && thread.topic_id === null) {
                                $view.append($('<div class="uniom-inbox-notice">').text(i18n.pickTopic || 'Pick a topic to reply.'));
                        } else {
                                if (Inbox.quickReplies.length) {
                                        var $quickRow = $('<div class="uniom-quick-row">');
                                        $.each(Inbox.quickReplies, function (i, q) {
                                                var replyText = String(q);
                                                $('<button type="button" class="uniom-quick-chip">')
                                                        .text(replyText)
                                                        .attr('title', replyText)
                                                        .on('click', function () {
                                                                var ta = document.getElementById('uniom-inbox-text');
                                                                if (!ta) { return; }
                                                                var start = typeof ta.selectionStart === 'number' ? ta.selectionStart : ta.value.length;
                                                                var end = typeof ta.selectionEnd === 'number' ? ta.selectionEnd : ta.value.length;
                                                                ta.value = ta.value.slice(0, start) + replyText + ta.value.slice(end);
                                                                ta.focus();
                                                                var pos = start + replyText.length;
                                                                try { ta.setSelectionRange(pos, pos); } catch (e) {}
                                                                $(ta).trigger('input');
                                                        })
                                                        .appendTo($quickRow);
                                        });
                                        $view.append($quickRow);
                                }
                                $view.append(
                                        $('<div class="uniom-reply-quote" id="uniom-reply-quote">').hide().append(
                                                $('<span class="uniom-reply-quote-text" id="uniom-reply-quote-text">'),
                                                $('<button type="button" class="uniom-reply-quote-x" id="uniom-reply-quote-x">')
                                                        .attr('title', i18n.cancel || 'Cancel')
                                                        .attr('aria-label', i18n.cancel || 'Cancel')
                                                        .text('×')
                                        )
                                );
                                $view.append(
                                        $('<div class="uniom-inbox-reply-row">').append(
                                                $('<button type="button" class="uniom-attach-btn" id="uniom-inbox-attach">')
                                                        .attr('title', i18n.attach || 'Attach file')
                                                        .attr('aria-label', i18n.attach || 'Attach file')
                                                        .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16.5 6.5l-7.6 7.6a2.5 2.5 0 0 0 3.5 3.5l8.4-8.4a4.5 4.5 0 0 0-6.4-6.4L5.9 11.3a6.5 6.5 0 0 0 9.2 9.2l6.1-6.1-1.4-1.4-6.1 6.1a4.5 4.5 0 0 1-6.4-6.4l8.5-8.5a2.5 2.5 0 0 1 3.6 3.6l-8.5 8.5a.5.5 0 0 1-.7-.7l7.6-7.6-1.3-1.5z"/></svg>'),
                                                $('<input type="file" id="uniom-inbox-file" class="uniom-file-input">')
                                                        .attr('accept', '.jpg,.jpeg,.png,.webp,.gif,.mp4,.mov,.m4v,.webm,.ogg,.opus,.mp3,.m4a,.aac,.wav,.flac,.pdf,.zip,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt'),
                                                $('<textarea rows="1" class="uniom-input uniom-reply-input" id="uniom-inbox-text">').attr('placeholder', i18n.replyPh || 'Write a reply…'),
                                                $('<button type="button" class="uniom-send-btn" id="uniom-inbox-send">')
                                                        .attr('title', i18n.btnSend || 'Send')
                                                        .attr('aria-label', i18n.btnSend || 'Send')
                                                        .append(
                                                                $('<span class="uniom-send-icon" aria-hidden="true">')
                                                                        .html('<svg viewBox="0 0 24 24"><path d="M3 20l18-8L3 4v6l12 2-12 2v6z"/></svg>')
                                                        )
                                        )
                                );
                        }

                        var ta = document.getElementById('uniom-inbox-text');
                        if (ta && draft) {
                                ta.value = draft;
                                $(ta).trigger('input');
                                if (hadFocus) { ta.focus(); }
                        }
                        Inbox.showQuoteBar();
                        Inbox.renderPinnedBar();
                        // The thread view was rebuilt: a module may re-install
                        // its own banners/bars now (idempotent by contract).
                        InboxCtx.hooks.run('threadRendered', { thread: thread });
                },

                /**
                 * Upsert rows into the open thread by render key and patch.
                 *
                 * @param {Array} rows Rows to add or update (keyed by id or
                 *                     pending-<client_msg_id>).
                 */
                setRows: function (rows) {
                        var st = Inbox.state;
                        if (!st || !Array.isArray(rows) || !rows.length) { return; }
                        if (!st.msgs) { st.msgs = []; }

                        var index = {};
                        $.each(st.msgs, function (i, m) { index[Inbox.keyOf(m)] = i; });
                        $.each(rows, function (i, m) {
                                if (!m) { return; }
                                var key = Inbox.keyOf(m);
                                if (index[key] !== undefined) {
                                        st.msgs[index[key]] = m;
                                } else {
                                        st.msgs.push(m);
                                        index[key] = st.msgs.length - 1;
                                }
                        });
                        Inbox.sortRows(st.msgs);
                        Inbox.patchMessages();
                },

                /** Stable render key: the stored row id, or the pending key. */
                keyOf: function (m) {
                        if (!m) { return ''; }
                        var id = Number(m.id);
                        if (id > 0) { return String(id); }
                        return 'pending-' + String(m.client_msg_id || m.__cmid || '');
                },

                /** Site wall clock 'Y-m-d H:i:s', matching current_time('mysql'). */
                wallNow: function () {
                        var site = Inbox.siteNow();
                        var d = site || new Date();
                        var f = function (n) { return (n < 10 ? '0' : '') + n; };
                        return String(site ? d.getUTCFullYear() : d.getFullYear()) + '-' +
                                f((site ? d.getUTCMonth() : d.getMonth()) + 1) + '-' +
                                f(site ? d.getUTCDate() : d.getDate()) + ' ' +
                                f(site ? d.getUTCHours() : d.getHours()) + ':' +
                                f(site ? d.getUTCMinutes() : d.getMinutes()) + ':' +
                                f(site ? d.getUTCSeconds() : d.getSeconds());
                },

                /** Minutes since the epoch for a stored wall-clock value. */
                minuteOf: function (raw) {
                        var p = Inbox.parseWall(raw);
                        if (!p) { return null; }
                        return Date.UTC(p.y, p.mo - 1, p.d, +p.h, +p.mi) / 60000;
                },

                /** Who a message belongs to, for grouping. */
                senderKey: function (m) {
                        if (m.direction === 'out') { return '__self'; }
                        return String(m.sender_id || m.sender_name || m.sender_username || 'unknown');
                },

                senderName: function (m) {
                        if (m.direction === 'out') { return i18n.you || 'You'; }
                        return String(m.sender_name || m.sender_username || m.sender_id || '');
                },

                isGroupChat: function (thread) {
                        var t = String((thread && (thread.chat_type || thread.type_group)) || '').toLowerCase();
                        return t === 'group' || t === 'supergroup' || t === 'channel';
                },

                /** Day key + 10-minute sender grouping for a window of rows. */
                groupInfo: function (msgs) {
                        var info = [];
                        var i;
                        for (i = 0; i < msgs.length; i++) {
                                var m = msgs[i] || {};
                                var p = Inbox.parseWall(m.created);
                                info.push({
                                        dayKey: p ? p.key : '',
                                        mins: Inbox.minuteOf(m.created),
                                        sender: Inbox.senderKey(m),
                                        dir: String(m.direction || 'in'),
                                        start: true,
                                        end: true
                                });
                        }
                        for (i = 0; i < info.length; i++) {
                                var cur = info[i];
                                var prev = i > 0 ? info[i - 1] : null;
                                var next = i + 1 < info.length ? info[i + 1] : null;
                                cur.start = !(prev && prev.dayKey === cur.dayKey && prev.dir === cur.dir &&
                                        prev.sender === cur.sender && cur.mins !== null && prev.mins !== null &&
                                        (cur.mins - prev.mins) <= 10);
                                if (next && next.dayKey === cur.dayKey && next.dir === cur.dir &&
                                        next.sender === cur.sender && next.mins !== null && cur.mins !== null &&
                                        (next.mins - cur.mins) <= 10) {
                                        cur.end = false;
                                }
                        }
                        return info;
                },

                /** Everything that forces a bubble rebuild (states excluded). */
                sigOf: function (m, g) {
                        var media = m.media;
                        if (media && typeof media !== 'string') { media = JSON.stringify(media); }
                        return [
                                m.direction || 'in',
                                m.text || '',
                                String(m.state || 'sent'),
                                m.error_text || '',
                                media || '',
                                Number(m.reply_mid) || 0,
                                Number(m.update_id) || 0,
                                m.sender_name || '',
                                m.sender_username || '',
                                m.sender_id || '',
                                m.chat_type || '',
                                Number(m.thread_id) || 0,
                                m.topic_title || '',
                                g ? (g.start ? 'S' : '-') + (g.end ? 'E' : '-') : '--',
                                Inbox.clockTime(m.created)
                        ].join('\u0001');
                },

                /** States that can be patched in place (edited marker, reactions). */
                stateSigOf: function (m) {
                        var st = Inbox.state;
                        var s = st && st.states ? st.states[String(m.id)] : null;
                        return [
                                Number(m.edit_count) || 0,
                                s && s.edited ? 'E' : '',
                                JSON.stringify((s && s.reactions) || Inbox.parseReactions(m.reactions))
                        ].join('\u0001');
                },

                /**
                 * Keyed patcher: update only the nodes whose signature changed,
                 * insert new rows in place, drop rows that vanished. Rows stay the
                 * same DOM elements, so an open inline editor, a text selection and
                 * the scroll anchor all survive a poll.
                 *
                 * @param {Object} opts { scrollBottom: bool }
                 */
                patchMessages: function (opts) {
                        opts = opts || {};
                        var st = Inbox.state;
                        var box = document.getElementById('uniom-inbox-msgs');
                        if (!st || !box) { return; }

                        var msgs = st.msgs || [];
                        var groups = Inbox.groupInfo(msgs);
                        var stick = opts.scrollBottom === true ||
                                (opts.scrollBottom !== false && box.scrollTop + box.clientHeight >= box.scrollHeight - 48);
                        var bottomOffset = box.scrollHeight - box.scrollTop;

                        // Plan: day dividers are keyed pseudo items, so they patch
                        // exactly like rows.
                        var plan = [];
                        var lastDay = null;
                        var i;
                        for (i = 0; i < msgs.length; i++) {
                                var g = groups[i];
                                if (g.dayKey !== lastDay) {
                                        plan.push({ key: 'day:' + g.dayKey, day: true, label: Inbox.dayLabel(msgs[i].created) });
                                        lastDay = g.dayKey;
                                }
                                plan.push({ key: Inbox.keyOf(msgs[i]), row: msgs[i], g: g });
                        }

                        // Empty state placeholder.
                        var emptyEl = box.querySelector('.uniom-inbox-nothing');
                        if (!msgs.length) {
                                if (!emptyEl) {
                                        emptyEl = document.createElement('p');
                                        emptyEl.className = 'uniom-inbox-nothing';
                                        emptyEl.textContent = i18n.noMessages || 'No messages yet.';
                                        box.insertBefore(emptyEl, box.firstChild);
                                }
                        } else if (emptyEl) {
                                box.removeChild(emptyEl);
                        }

                        var wanted = {};
                        for (i = 0; i < plan.length; i++) { wanted[plan[i].key] = true; }
                        Inbox.rowMap.forEach(function (el, key) {
                                if (!wanted[key]) {
                                        if (el.parentNode === box) { box.removeChild(el); }
                                        Inbox.rowMap.delete(key);
                                }
                        });

                        var cursor = box.firstElementChild;
                        if (emptyEl && cursor === emptyEl) { cursor = cursor.nextElementSibling; }

                        for (i = 0; i < plan.length; i++) {
                                var item = plan[i];
                                item.rail = !!st.rail;
                                item.thread = st.thread;
                                var el = Inbox.rowMap.get(item.key);
                                if (!el) {
                                        el = item.day ? Inbox.createDayNode(item.key, item.label) : Inbox.buildRow(st.thread, item.row, st.rail, item.g)[0];
                                        if (item.day && el.getAttribute) { el.setAttribute('data-key', item.key); }
                                        Inbox.rowMap.set(item.key, el);
                                } else {
                                        Inbox.updateNode(el, item);
                                }

                                if (cursor === el) {
                                        cursor = cursor.nextElementSibling;
                                        if (emptyEl && cursor === emptyEl) { cursor = cursor.nextElementSibling; }
                                } else {
                                        box.insertBefore(el, cursor || null);
                                }
                        }

                        // Defensive: nothing may survive in the list that the map
                        // no longer owns (a re-keyed or duplicate node would
                        // otherwise linger until a full thread reload).
                        Inbox.sweepOrphans(box);

                        // Keep the viewport where the reader left it.
                        Inbox.patchScroll(box, stick, bottomOffset);

                        var atB = box.scrollTop + box.clientHeight >= box.scrollHeight - 60;
                        $('#uniom-jump-latest').toggleClass('is-visible', !atB && msgs.length > 0);
                        InboxCtx.state.thread = st.thread;
                        InboxCtx.state.credentialId = st.thread ? st.thread.credential_id : 0;
                        InboxCtx.state.chatId = st.thread ? String(st.thread.chat_id) : '';
                        InboxCtx.state.rows = Inbox.rowMap;
                        // Every patch is a chance for a module to add view-only
                        // chrome (unread divider, jump count) without touching
                        // the row builder.
                        InboxCtx.hooks.run('rowsPatched', { msgs: msgs, thread: st.thread });
                },

                /** Re-apply the scroll anchor now and before the next paint. */
                patchScroll: function (box, stick, bottomOffset) {
                        var apply = function () {
                                if (!document.body.contains(box)) { return; }
                                if (stick) {
                                        box.scrollTop = box.scrollHeight;
                                } else {
                                        box.scrollTop = Math.max(0, box.scrollHeight - bottomOffset);
                                }
                        };
                        apply();
                        if (window.requestAnimationFrame) { window.requestAnimationFrame(apply); }

                        $(box).find('img').each(function () {
                                if (this.complete || this.__uniomLoadBound) { return; }
                                this.__uniomLoadBound = true;
                                $(this).on('load', apply);
                        });
                },

                createDayNode: function (key, label) {
                        var el = document.createElement('div');
                        el.className = 'uniom-day-sep';
                        if (key) { el.setAttribute('data-key', String(key)); }
                        var inner = document.createElement('span');
                        inner.textContent = String(label || '');
                        el.appendChild(inner);
                        el.__uniomLabel = String(label || '');
                        return el;
                },

                /** Drop list children the keyed map no longer owns. */
                sweepOrphans: function (box) {
                        var children = Array.prototype.slice.call(box.children || []);
                        for (var i = 0; i < children.length; i++) {
                                var el = children[i];
                                var key = el.getAttribute ? el.getAttribute('data-key') : null;
                                if (!key) { continue; }
                                if (Inbox.rowMap.get(key) !== el && el.parentNode === box) {
                                        box.removeChild(el);
                                }
                        }
                },

                updateNode: function (el, item) {
                        if (item.day) {
                                if (el.__uniomLabel !== item.label) {
                                        el.__uniomLabel = item.label;
                                        $('span', el).first().text(item.label);
                                }
                                return;
                        }

                        Inbox.rowAttrs($(el), item.row);
                        // An open inline editor owns its bubble: never rebuild it.
                        if (el.__uniomEditing) { return; }

                        var core = Inbox.sigOf(item.row, item.g);
                        var ssig = Inbox.stateSigOf(item.row);
                        if (el.__uniomSig === core && el.__uniomStateSig === ssig) { return; }
                        if (el.__uniomSig === core) {
                                Inbox.applyStateBits(el, item.row);
                                el.__uniomStateSig = ssig;
                                return;
                        }

                        var fresh = Inbox.buildRow(item.thread, item.row, item.rail, item.g)[0];
                        el.className = fresh.className;
                        while (el.firstChild) { el.removeChild(el.firstChild); }
                        while (fresh.firstChild) { el.appendChild(fresh.firstChild); }
                        el.__uniomEditing = false;
                        el.__uniomSig = core;
                        el.__uniomStateSig = ssig;
                        // Fresh children, live node: re-apply row-level attributes
                        // (tabindex, labels, selection) the rebuild just dropped.
                        InboxCtx.hooks.run('decorateRow', { row: item.row, el: el, thread: item.thread });
                },

                /** Force one row to be rebuilt from state (used after cancel). */
                rebuildRow: function (key) {
                        var el = Inbox.rowMap.get(String(key));
                        if (el) {
                                Inbox.rowMap.delete(String(key));
                                if (el.parentNode) { el.parentNode.removeChild(el); }
                        }
                        Inbox.patchMessages();
                },

                rowAttrs: function ($row, m) {
                        $row.attr('data-key', Inbox.keyOf(m))
                                .attr('data-row', Number(m.id) || 0)
                                .attr('data-mid', Number(m.message_id) || 0)
                                .attr('data-dir', m.direction === 'out' ? 'out' : 'in')
                                .attr('data-update', Number(m.update_id) || 0)
                                .attr('data-state', String(m.state || 'sent'))
                                .attr('data-text', m.text || '');
                        if (m.__pending) {
                                $row.attr('data-pending', '1');
                        } else {
                                $row.removeAttr('data-pending');
                        }
                        return $row;
                },

                /** Re-render only the editable pieces of a row in place. */
                applyStateBits: function (el, m) {
                        var $row = $(el);
                        $row.find('.uniom-msg-edited').remove();
                        Inbox.appendStateBits($row.find('.uniom-msg-meta'), m);
                        // Chips were just rebuilt: let a module re-decorate them.
                        InboxCtx.hooks.run('decorateRow', { row: m, el: el, thread: Inbox.state ? Inbox.state.thread : null });
                },

                appendStateBits: function ($meta, m) {
                        if (!$meta.length) { return; }
                        var st = Inbox.state;
                        var s = st && st.states ? st.states[String(m.id)] : null;
                        if ((s && s.edited) || Number(m.edit_count) > 0) {
                                $meta.append($('<span class="uniom-msg-edited">').text(i18n.edited || 'edited'));
                        }
                        var $chips = $meta.closest('.uniom-msg-row').find('.uniom-msg-reactions');
                        $chips.empty();
                        var list = (s && s.reactions) || Inbox.parseReactions(m.reactions);
                        if (!list || !list.length) { return; }
                        $.each(list, function (i, r) {
                                var emoji = r.emoji || r.reaction || r.type || '';
                                var count = Number(r.count || r.total_count || 0);
                                if (!emoji) { return; }
                                $chips.append($('<span class="uniom-react-chip">').text(count ? emoji + ' ' + count : emoji));
                        });
                },

                parseReactions: function (raw) {
                        if (!raw) { return []; }
                        if (typeof raw === 'object') { return Array.isArray(raw) ? raw : []; }
                        try {
                                var parsed = JSON.parse(raw);
                                return Array.isArray(parsed) ? parsed : [];
                        } catch (e) {
                                return [];
                        }
                },

                /**
                 * Backwards-compatible entry point: all existing call sites ask
                 * for "render the current window", which is now a patch.
                 */
                renderMessages: function (thread, opts) {
                        opts = opts || {};
                        Inbox.patchMessages({ scrollBottom: opts.scrollBottom === true ? true : undefined });
                },

                buildRow: function (thread, m, rail, g) {
                        g = g || { start: true, end: true };
                        var isOut = m.direction === 'out';
                        var state = String(m.state || 'sent');

                        var $row = $('<div>').addClass('uniom-msg-row uniom-msg-row-' + (isOut ? 'out' : 'in'));
                        Inbox.rowAttrs($row, m);
                        if (!g.start) { $row.addClass('is-group-continued'); }
                        if (g.end) { $row.addClass('is-group-end'); }
                        if (state === 'queued') { $row.addClass('is-queued'); }
                        if (state === 'failed') { $row.addClass('is-failed'); }

                        var groupLike = Inbox.isGroupChat(thread);
                        if (!isOut && groupLike && g.start) {
                                $row.append(Inbox.senderHeader(m));
                        }

                        var $bubble = $('<div>').addClass('uniom-msg uniom-msg-' + (isOut ? 'out' : 'in'));
                        if (g.start) { $bubble.addClass('is-g-start'); }
                        if (g.end) { $bubble.addClass('is-g-end'); }
                        Inbox.fillBubble($bubble, thread, m);
                        $row.append($bubble);

                        if (state === 'failed') {
                                $row.append(Inbox.failedActions(m));
                        }

                        var $meta = $('<span class="uniom-msg-meta">');
                        Inbox.fillMeta($meta, thread, m, g);
                        $row.append($meta);

                        // Cache the signature so the first patch is a no-op.
                        $row[0].__uniomSig = Inbox.sigOf(m, g);
                        $row[0].__uniomStateSig = Inbox.stateSigOf(m);

                        // A module may hang its own affordances off the row
                        // (kebab, quote link, selection box). It must be
                        // idempotent: a patched row calls it again.
                        InboxCtx.hooks.run('decorateRow', { row: m, el: $row[0], thread: thread });
                        return $row;
                },

                /** Initials avatar + display name at the start of an incoming group. */
                senderHeader: function (m) {
                        var name = Inbox.senderName(m) || '';
                        var initials = $.trim(name).slice(0, 1).toUpperCase();
                        return $('<span class="uniom-msg-sender">').append(
                                $('<span class="uniom-msg-avatar" aria-hidden="true">').text(initials),
                                $('<span class="uniom-msg-sender-name">').text(name)
                        );
                },

                fillBubble: function ($bubble, thread, m) {
                        var $media = null;

                        if (Number(m.reply_mid) > 0) {
                                var quote = Inbox.replyPreview(m);
                                if (quote) {
                                        $bubble.append($('<span class="uniom-msg-quote">').text(quote));
                                }
                        }

                        // The core inserts an empty media slot and lets the media
                        // module fill it; with nothing registered the legacy
                        // renderer keeps handling stored media.
                        var slot = document.createElement('span');
                        slot.className = 'uniom-msg-media-slot';
                        var handled = InboxCtx.hooks.run('renderMessageMedia', {
                                row: m,
                                el: slot,
                                container: $bubble[0]
                        });
                        if (handled !== undefined || slot.childNodes.length) {
                                if (slot.childNodes.length) { $media = $(slot); }
                        } else {
                                $media = Inbox.mediaBubble(m);
                        }
                        if ($media) { $bubble.append($media); }

                        var text = String(m.text || '');
                        var isMarker = /^\[.{2,40}\]$/.test($.trim(text));
                        if (text && !(isMarker && $media)) {
                                // A module may render the body itself (links,
                                // markdown, spoilers…). Absent one, plain text.
                                var tookText = InboxCtx.hooks.run('renderMessageText', {
                                        row: m,
                                        text: text,
                                        bubble: $bubble[0]
                                });
                                if (tookText === undefined) {
                                        $bubble.append(Inbox.textBdi(text));
                                }
                        }
                        $bubble.append('<span class="uniom-msg-reactions"></span>');
                        return $bubble;
                },

                /** Text with dir="auto", URL/phone/id runs isolated in <bdi>. */
                textBdi: function (text) {
                        var $wrap = $('<span class="uniom-msg-text">').attr('dir', 'auto');
                        var src = String(text || '');
                        var re = /((?:https?:\/\/|www\.)[^\s<>"']+|[\w.+-]+@[\w-]+\.[A-Za-z]{2,}|\+?\d[\d\s\-()]{6,}\d|@[A-Za-z0-9_]{3,})/g;
                        var last = 0;
                        var hit;
                        while ((hit = re.exec(src)) !== null) {
                                if (!hit[1]) { re.lastIndex++; continue; }
                                if (hit.index > last) {
                                        $wrap[0].appendChild(document.createTextNode(src.slice(last, hit.index)));
                                }
                                $wrap.append($('<bdi>').text(hit[1]));
                                last = hit.index + hit[1].length;
                        }
                        if (last < src.length) {
                                $wrap[0].appendChild(document.createTextNode(src.slice(last)));
                        }
                        return $wrap;
                },

                fillMeta: function ($meta, thread, m, g) {
                        var isOut = m.direction === 'out';
                        var st = Inbox.state;
                        if (st && st.rail && thread.topic_id === null && Number(m.thread_id) > 0) {
                                $meta.append($('<span class="uniom-msg-topic">').text(Inbox.topicLabel({ thread_id: m.thread_id, title: m.topic_title })));
                        }
                        if (isOut) { $meta.append(Inbox.tickEl(m)); }

                        var time = Inbox.clockTime(m.created);
                        var who = !isOut && g.start && !Inbox.isGroupChat(thread) ? Inbox.senderName(m) : '';
                        $meta.append($('<span class="uniom-msg-time">').text(who ? who + ' · ' + time : time));

                        if (isOut && Number(m.update_id) === 0) {
                                $meta.append(
                                        $('<span class="uniom-msg-via">')
                                                .attr('title', i18n.viaPlugin || 'Sent via Uniom Connect')
                                                .attr('aria-label', i18n.viaPlugin || 'Sent via Uniom Connect')
                                );
                        }
                        Inbox.appendStateBits($meta, m);
                        return $meta;
                },

                /** Outgoing send state: spinner / single tick / warning. */
                tickEl: function (m) {
                        var state = String(m.state || 'sent');
                        var $tick = $('<span class="uniom-msg-tick">').attr('role', 'img');

                        if (state === 'queued') {
                                return $tick.addClass('is-queued')
                                        .attr('title', i18n.tickQueued || 'Sending…')
                                        .attr('aria-label', i18n.tickQueued || 'Sending…');
                        }
                        if (state === 'failed') {
                                var detail = String(m.error_text || '');
                                return $tick.addClass('is-failed')
                                        .attr('title', detail || i18n.sendFailedHint || '')
                                        .attr('aria-label', (i18n.tickFailed || 'Failed') + (detail ? ': ' + detail : ''))
                                        .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2 1 21h22L12 2zm1 14h-2v2h2v-2zm0-7h-2v5h2V9z"/></svg>');
                        }
                        // Delivery/read info only exists when the stored row has
                        // it; otherwise one tick is the single source of truth.
                        var seen = String(m.seen_state || m.delivery_state || '');
                        if (seen === 'delivered') {
                                return $tick.addClass('is-read')
                                        .attr('title', i18n.tickDelivered || 'Delivered')
                                        .attr('aria-label', i18n.tickDelivered || 'Delivered')
                                        .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1.7 12.7 3.1 11.3 7 15.2 5.6 16.6zm5 0 1.4-1.4 3.9 3.9-1.4 1.4zm6.9-6.4 1.4 1.4-8.3 8.3-1.4-1.4zm3.3 3.3 1.4 1.4-5 5-1.4-1.4z"/></svg>');
                        }
                        if (seen === 'read' || seen === 'seen') {
                                return $tick.addClass('is-read')
                                        .attr('title', i18n.tickRead || 'Read')
                                        .attr('aria-label', i18n.tickRead || 'Read')
                                        .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M1.7 12.7 3.1 11.3 7 15.2 5.6 16.6zm5 0 1.4-1.4 3.9 3.9-1.4 1.4zm6.9-6.4 1.4 1.4-8.3 8.3-1.4-1.4zm3.3 3.3 1.4 1.4-5 5-1.4-1.4z"/></svg>');
                        }
                        return $tick.addClass('is-sent')
                                .attr('title', i18n.tickSent || 'Sent')
                                .attr('aria-label', i18n.tickSent || 'Sent')
                                .html('<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z"/></svg>');
                },

                /** Retry / Cancel under a failed bubble. */
                failedActions: function (m) {
                        var key = Inbox.keyOf(m);
                        var label = String(m.error_text || i18n.sendFailed || 'Not sent');
                        return $('<span class="uniom-msg-failed">').append(
                                $('<span class="uniom-msg-error">').text(label)
                                        .attr('title', label)
                                        .attr('aria-label', label),
                                $('<button type="button" class="button button-small" data-act="retry">')
                                        .attr('data-key', key)
                                        .text(i18n.btnRetry || 'Retry'),
                                $('<button type="button" class="button button-small" data-act="cancel">')
                                        .attr('data-key', key)
                                        .text(i18n.cancel || 'Cancel')
                        );
                },

mediaBubble: function (m) {
                        var media = Inbox.parseMedia(m);
                        if (!media) { return null; }
                        var kind = String(media.kind || 'document');
                        var $wrap = $('<span class="uniom-msg-media">');

                        if (kind === 'location') {
                                $wrap.addClass('is-text').append(
                                        $('<span class="uniom-media-loc">').text((i18n.location || 'Location') + ': ' + (media.latitude || 0) + ', ' + (media.longitude || 0))
                                );
                                return $wrap;
                        }
                        if (kind === 'contact') {
                                var cname = $.trim(String(media.first_name || '') + ' ' + String(media.last_name || ''));
                                $wrap.addClass('is-text').append(
                                        $('<span class="uniom-media-contact">').text((i18n.contact || 'Contact') + ': ' + cname + ' - ' + (media.phone_number || ''))
                                );
                                return $wrap;
                        }

                        // Every media kind is rendered by the media module through
                        // the renderMessageMedia hook. This branch is the fallback
                        // for a site that removed the module: a labelled card with
                        // no href and no src, so nothing points at the cache and no
                        // URL ever carries a nonce.
                        $wrap.addClass('is-text').append(
                                $('<span class="uniom-media-doc">').append(
                                        $('<span class="uniom-doc-ico" aria-hidden="true">')
                                                .html('<svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8zm-1 7V3.5L18.5 9z"/></svg>'),
                                        $('<span class="uniom-doc-mid">').append(
                                                $('<span class="uniom-doc-name">').text(media.file_name || (i18n.fileLabel || 'File')),
                                                $('<span class="uniom-doc-size">').text(Inbox.fmtSize(media.file_size))
                                        )
                                )
                        );
                        return $wrap;
                },

                loadOlder: function () {
                        var st = Inbox.state;
                        if (!st || !st.msgs.length || Inbox.loadingOlder) { return; }
                        var first = st.msgs[0];
                        Inbox.loadingOlder = true;
                        var $box = $('#uniom-inbox-msgs');
                        var oldH = $box.length ? $box[0].scrollHeight : 0;
                        var payload = {
                                credential_id: st.thread.credential_id,
                                chat_id: st.thread.chat_id,
                                before_id: Number(first.id) || 0
                        };
                        if (st.thread.topic_id !== null && st.thread.topic_id !== undefined) {
                                payload.thread_id = st.thread.topic_id;
                        }
                        post('unium_inbox_messages', payload).done(function (d) {
                                if (!Inbox.state || Inbox.state.sig !== st.sig) { return; }
                                var cur = Inbox.state;
                                cur.hasMore = !!d.has_more;
                                var older = d.messages || [];
                                if (!older.length) { return; }
                                var have = {};
                                $.each(cur.msgs, function (i, m) { have[String(m.id)] = true; });
                                var add = [];
                                $.each(older, function (i, m) { if (!have[String(m.id)]) { add.push(m); } });
                                if (!add.length) { return; }
                                cur.msgs = add.concat(cur.msgs);
                                Inbox.renderMessages(cur.thread, {});
                                var box = document.getElementById('uniom-inbox-msgs');
                                if (box) { box.scrollTop = box.scrollHeight - oldH; }
                        }).always(function () { Inbox.loadingOlder = false; });
                },

                loadChatInfo: function (thread) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var sig = st.sig;
                        post('unium_inbox_chat_info', { credential_id: thread.credential_id, chat_id: thread.chat_id }).done(function (d) {
                                if (!Inbox.state || Inbox.state.sig !== sig) { return; }
                                Inbox.state.chatInfo = d;
                                Inbox.renderPinnedBar();
                                Inbox.fillProfile();
                        });
                },

                renderPinnedBar: function () {
                        var st = Inbox.state;
                        var $bar = $('#uniom-pinned-bar');
                        if (!st || !$bar.length) { return; }
                        var pin = st.chatInfo && st.chatInfo.pinned;
                        if (!pin || !pin.text) {
                                $bar.hide().empty();
                                return;
                        }
                        $bar.empty().append(
                                $('<span class="uniom-pinned-text">').text(pin.text),
                                $('<button type="button" class="uniom-pinned-x">')
                                        .attr('title', i18n.unpin || 'Unpin')
                                        .attr('aria-label', i18n.unpin || 'Unpin')
                                        .text('×')
                                        .on('click', function () {
                                                Inbox.pinMessage({ message_id: pin.message_id, unpin: 1 });
                                        })
                        ).show();
                },

                reply: function () {
                        var $input = $('#uniom-inbox-text');
                        var $btn = $('#uniom-inbox-send');
                        if (!$btn.length || $btn.prop('disabled')) { return; }
                        var raw = String($input.val() == null ? '' : $input.val());
                        var text = $.trim(raw);
                        var thread = Inbox.activeThread;
                        if (!text || !thread) { return; }

                        // A module may claim the send to add formatting: it gets
                        // the raw box (offsets point into it) and may hand back
                        // the text to send plus a validated format span list.
                        var claimed = InboxCtx.hooks.run('composerSend', { text: raw, thread: thread });
                        if (claimed && typeof claimed.text === 'string') {
                                text = $.trim(claimed.text);
                                if (!text) { return; }
                        }

                        if (Inbox.textLimit && text.length > Inbox.textLimit) {
                                var over = String(i18n.cmpTooLong || 'This message is longer than %d characters — shorten it before sending.').replace('%d', Inbox.textLimit);
                                InboxCtx.toast(over, 'bad');
                                Inbox.announce(over);
                                return;
                        }

                        if (thread.account_missing) {
                                alert(i18n.acctNoKey || 'This account has no API key — replies are disabled.');
                                return;
                        }
                        if (thread.topic_id === null && $('#uniom-thread-view .uniom-topic-rail').length) {
                                alert(i18n.pickTopic || 'Pick a topic to reply.');
                                return;
                        }

                        // Insert the bubble first, then clear the composer. A second
                        // Enter now finds an empty composer, so no duplicate bubble.
                        var cmid = Inbox.newClientMsgId();
                        var replyMid = Inbox.replyTo && Inbox.replyTo.mid ? Number(Inbox.replyTo.mid) : 0;
                        var row = {
                                id: 0,
                                message_id: 0,
                                direction: 'out',
                                text: text,
                                created: Inbox.wallNow(),
                                sender_id: '',
                                sender_name: '',
                                sender_username: '',
                                chat_type: thread.chat_type || '',
                                update_id: 0,
                                thread_id: thread.topic_id === null || thread.topic_id === undefined ? 0 : Number(thread.topic_id),
                                topic_title: '',
                                reply_mid: replyMid,
                                media: null,
                                reactions: null,
                                state: 'queued',
                                client_msg_id: cmid,
                                __pending: true,
                                __cmid: cmid
                        };
                        if (claimed && Array.isArray(claimed.format) && claimed.format.length) {
                                row.format = claimed.format;
                        }
                        Inbox.replyTo = null;
                        Inbox.showQuoteBar();
                        $input.val('').trigger('input');
                        Inbox.addPendingRow(row);
                        Inbox.announce(i18n.tickQueued || 'Sending…');
                        Inbox.postRow(row, $btn);
                },

                /** 'queued' bubble goes straight into the thread. */
                addPendingRow: function (row) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        st.msgs.push(row);
                        Inbox.sortRows(st.msgs);
                        Inbox.patchMessages({ scrollBottom: true });
                },

                newClientMsgId: function () {
                        try {
                                if (window.crypto && typeof window.crypto.randomUUID === 'function') {
                                        return window.crypto.randomUUID();
                                }
                        } catch (e) {}
                        var salt = '';
                        for (var i = 0; i < 3; i++) {
                                salt += Math.random().toString(36).slice(2, 8);
                        }
                        return 'c' + Date.now().toString(36) + salt;
                },

                /** Find a row object in the current window by render key. */
                rowByKey: function (key) {
                        var st = Inbox.state;
                        var found = null;
                        if (!st) { return null; }
                        key = String(key);
                        $.each(st.msgs, function (i, m) {
                                if (Inbox.keyOf(m) === key) { found = m; return false; }
                        });
                        return found;
                },

                /** POST one optimistic row; used by send and by Retry. */
                postRow: function (row, $btn) {
                        var thread = (Inbox.state && Inbox.state.thread) || Inbox.activeThread;
                        if (!thread) { return; }
                        // One request per idempotency key: a double-clicked Retry
                        // (or a send that is still resolving) must not post twice.
                        var cmid = String(row.client_msg_id || '');
                        if (cmid && Inbox.sending[cmid]) { return; }
                        if (cmid) { Inbox.sending[cmid] = true; }

                        var payload = {
                                credential_id: thread.credential_id,
                                chat_id: thread.chat_id,
                                text: row.text,
                                client_msg_id: row.client_msg_id
                        };
                        if (thread.topic_id !== null && thread.topic_id !== undefined) {
                                payload.thread_id = thread.topic_id;
                        }
                        if (Number(row.reply_mid) > 0) {
                                payload.reply_to = Number(row.reply_mid);
                        }
                        // Formatting travels as offsets over the plain text; the
                        // server validates them and builds the messenger markup
                        // (it never accepts HTML from the browser).
                        if (Array.isArray(row.format) && row.format.length) {
                                payload.format = JSON.stringify(row.format);
                        }

                        if ($btn && $btn.length) { buttonBusy($btn, true); }
                        var key = Inbox.keyOf(row);
                        post('unium_inbox_reply', payload).done(function (d) {
                                if (cmid) { delete Inbox.sending[cmid]; }
                                var stored = d && d.row && Number(d.row.id) > 0 ? d.row : null;
                                if (stored) {
                                        Inbox.reconcile(key, stored);
                                        InboxCtx.hooks.run('sendOk', { row: stored });
                                        Inbox.announce(i18n.msgSent || 'Message sent');
                                } else {
                                        // No row back (older server): refresh quietly.
                                        delete Inbox.failedText[key];
                                        Inbox.openThread(thread, true);
                                }
                        }).fail(function (m) {
                                if (cmid) { delete Inbox.sending[cmid]; }
                                Inbox.markFailed(key, m);
                        }).always(function () {
                                if ($btn && $btn.length) { buttonBusy($btn, false); }
                                var ta = document.getElementById('uniom-inbox-text');
                                if (ta) { ta.focus(); }
                        });
                },

                /** Swap the pending element for the stored row, in place. */
                reconcile: function (pendingKey, stored) {
                        var st = Inbox.state;
                        if (!st || !st.thread) { return; }
                        pendingKey = String(pendingKey);

                        // A slow send can land after the reader switched threads:
                        // never splice it into another conversation's list. The
                        // bubble is still on screen here, so say so instead of
                        // leaving it "queued" forever.
                        if (String(stored.chat_id || '') !== String(st.thread.chat_id) ||
                                (Number(stored.credential_id) && Number(stored.credential_id) !== Number(st.thread.credential_id))) {
                                var why = i18n.reconcileMismatch || 'This message could not be matched to this conversation.';
                                Inbox.markFailed(pendingKey, why);
                                InboxCtx.toast(why, 'bad');
                                return;
                        }

                        var row = $.extend({}, stored);
                        row.state = stored.state || 'sent';
                        var targetKey = Inbox.keyOf(row);

                        // A poll that landed while the send was in flight may have
                        // rendered this row already. Keep exactly one element: the
                        // pending bubble wins when both exist, the polled copy drops.
                        var pendingEl = Inbox.rowMap.get(pendingKey);
                        var staleEl = Inbox.rowMap.get(targetKey);
                        if (staleEl && pendingEl && staleEl !== pendingEl) {
                                if (staleEl.parentNode) { staleEl.parentNode.removeChild(staleEl); }
                                Inbox.rowMap.delete(targetKey);
                        }

                        // ...and one st.msgs entry: the pending row keeps its slot,
                        // any duplicate of the stored id is dropped.
                        var idx = -1;
                        var dups = [];
                        $.each(st.msgs, function (i, m) {
                                if (Inbox.keyOf(m) === pendingKey) { idx = i; return; }
                                if (String(m.id) === String(row.id)) { dups.push(i); }
                        });
                        for (var d = dups.length - 1; d >= 0; d--) {
                                st.msgs.splice(dups[d], 1);
                                if (idx > dups[d]) { idx--; }
                        }
                        if (idx > -1) {
                                st.msgs[idx] = row;
                        } else {
                                st.msgs.push(row);
                        }
                        delete Inbox.failedText[pendingKey];

                        // Keep the same DOM element: only its key and content change.
                        if (pendingEl) {
                                Inbox.rowMap.delete(pendingKey);
                                Inbox.rowMap.set(targetKey, pendingEl);
                        }
                        Inbox.sortRows(st.msgs);
                        Inbox.patchMessages({ scrollBottom: true });
                },

                markFailed: function (key, message) {
                        var row = Inbox.rowByKey(key);
                        if (!row) { return; }
                        row.state = 'failed';
                        row.error_text = String(message || i18n.failed || 'Failed');
                        Inbox.failedText[key] = row.text;
                        Inbox.patchMessages({ scrollBottom: true });
                        InboxCtx.hooks.run('sendFailed', { row: row });
                        Inbox.announce((i18n.sendFailed || 'Not sent') + ': ' + row.error_text);
                },

                /** Retry re-posts the same client_msg_id, so it cannot double-send. */
                retry: function ($row) {
                        var key = String($row.attr('data-key') || '');
                        var row = Inbox.rowByKey(key);
                        if (!row) { return; }
                        row.state = 'queued';
                        row.error_text = '';
                        Inbox.patchMessages({ scrollBottom: true });
                        Inbox.announce(i18n.tickQueued || 'Sending…');
                        Inbox.postRow(row, $('#uniom-inbox-send'));
                },

                /** Cancel drops the bubble and puts the text back in the composer. */
                cancelSend: function ($row) {
                        var st = Inbox.state;
                        var key = String($row.attr('data-key') || '');
                        var row = Inbox.rowByKey(key);
                        if (!st || !row) { return; }
                        var text = String(Inbox.failedText[key] || row.text || '');
                        st.msgs = $.grep(st.msgs, function (m) { return Inbox.keyOf(m) !== key; });
                        delete Inbox.failedText[key];
                        if (row.client_msg_id) { delete Inbox.sending[row.client_msg_id]; }
                        Inbox.patchMessages();
                        InboxCtx.hooks.run('sendCleared', { row: row });
                        var ta = document.getElementById('uniom-inbox-text');
                        if (ta && text) {
                                ta.value = ta.value ? ta.value + '\n' + text : text;
                                $(ta).trigger('input').trigger('focus');
                        }
                        InboxCtx.toast(i18n.textRestored || 'Text restored to the composer.', 'info');
                },

                /** aria-live feedback for send state and new messages. */
                announce: function (message) {
                        var el = document.getElementById('uniom-inbox-live');
                        if (!el || !message) { return; }
                        el.textContent = '';
                        setTimeout(function () { el.textContent = String(message); }, 30);
                },

                sendMedia: function (e) {
                        var input = e.target;
                        if (!input.files || !input.files.length) { return; }
                        var st = Inbox.state;
                        if (!st) { return; }
                        var thread = st.thread;
                        var $attach = $('#uniom-inbox-attach');
                        buttonBusy($attach, true);

                        var fd = new FormData();
                        fd.append('action', 'unium_inbox_send_media');
                        fd.append('nonce', Ajax.nonce);
                        fd.append('credential_id', thread.credential_id);
                        fd.append('chat_id', thread.chat_id);
                        fd.append('caption', $.trim($('#uniom-inbox-text').val() || ''));
                        if (Inbox.replyTo && Inbox.replyTo.mid) { fd.append('reply_to', Inbox.replyTo.mid); }
                        if (thread.topic_id !== null && thread.topic_id !== undefined) { fd.append('thread_id', thread.topic_id); }
                        fd.append('file', input.files[0]);

                        $.ajax({
                                url: Ajax.ajaxUrl,
                                type: 'POST',
                                data: fd,
                                processData: false,
                                contentType: false
                        }).done(function (res) {
                                if (!res || !res.success) {
                                        alert((res && res.data && res.data.message) || i18n.failed || 'Failed');
                                        return;
                                }
                                $('#uniom-inbox-text').val('').trigger('input');
                                Inbox.replyTo = null;
                                Inbox.showQuoteBar();
                                Inbox.openThread(thread);
                        }).fail(function (xhr) {
                                var msg = i18n.failed || 'Failed';
                                if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                                        msg = xhr.responseJSON.data.message;
                                }
                                alert(msg);
                        }).always(function () {
                                buttonBusy($attach, false);
                                input.value = '';
                        });
                },

                showQuoteBar: function () {
                        var $bar = $('#uniom-reply-quote');
                        if (!$bar.length) { return; }
                        if (!Inbox.replyTo) { $bar.hide(); return; }
                        $('#uniom-reply-quote-text').text(Inbox.replyTo.label || '');
                        $bar.show();
                },

                setReplyTo: function ($row) {
                        var text = String($row.attr('data-text') || '').replace(/\s+/g, ' ');
                        var who = $row.attr('data-dir') === 'out' ? (i18n.you || 'You') : '';
                        Inbox.replyTo = {
                                mid: Number($row.attr('data-mid')) || 0,
                                label: (who ? who + ': ' : '') + text.slice(0, 100)
                        };
                        Inbox.showQuoteBar();
                        var ta = document.getElementById('uniom-inbox-text');
                        if (ta) { ta.focus(); }
                },

                clearReply: function () {
                        Inbox.replyTo = null;
                        Inbox.showQuoteBar();
                },

                fetchStates: function () {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var sig = st.sig;
                        if (!st.supportedStates) { return; }
                        var payload = { credential_id: st.thread.credential_id, chat_id: st.thread.chat_id };
                        if (st.thread.topic_id !== null && st.thread.topic_id !== undefined) {
                                payload.thread_id = st.thread.topic_id;
                        }
                        post('unium_inbox_states', payload).done(function (d) {
                                if (!Inbox.state || Inbox.state.sig !== sig) { return; }
                                Inbox.state.supportedStates = d.supported !== false;
                                Inbox.state.statesDone = true;
                                // Merge per message id, not per map: the server
                                // answers a sparse {reactions, edited, deleted}
                                // per message, and the very same object also
                                // carries module-owned view flags (a "deleted
                                // for me" tombstone). Replacing the object — or
                                // the whole map — would drop them and resurrect
                                // the row. Server fields stay authoritative.
                                var previous = Inbox.state.states || {};
                                var merged = {};
                                $.each(d.states || {}, function (key, value) {
                                        merged[key] = $.extend({}, previous[key] || {}, value || {});
                                });
                                $.each(previous, function (key, value) {
                                        // Ids the server did not answer keep their
                                        // local entry (tombstones, optimistic edits).
                                        if (!merged[key]) { merged[key] = value; }
                                });
                                Inbox.state.states = merged;
                                // Read capability per account/platform. It gates the
                                // quick-reaction strip for modules; the latched
                                // write failure lives in reactionsWriteFailed and
                                // is deliberately not touched here.
                                InboxCtx.state.reactionsSupported = d.supported === null || d.supported === undefined
                                        ? null
                                        : d.supported !== false;
                                // Patch, don't rebuild: only the edited marker and
                                // reactions of the affected rows change.
                                Inbox.patchMessages();
                        }).fail(function () {
                                if (Inbox.state && Inbox.state.sig === sig) { Inbox.state.statesDone = true; }
                        });
                },

                toggleSearch: function () {
                        var $panel = $('#uniom-thread-search');
                        if (!$panel.length) { return; }
                        var open = !$panel.is(':visible');
                        $panel.toggle(open);
                        if (open) {
                                $('#uniom-thread-search-input').trigger('focus');
                        } else {
                                Inbox.clearSearchResults();
                        }
                },

                clearSearchResults: function () {
                        $('#uniom-thread-search-results').empty();
                },

                closeSearch: function () {
                        $('#uniom-thread-search').hide();
                },

                runSearch: function () {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var q = $.trim($('#uniom-thread-search-input').val() || '');
                        var $res = $('#uniom-thread-search-results');
                        if (q.length < 2) { $res.empty(); return; }
                        var payload = { credential_id: st.thread.credential_id, chat_id: st.thread.chat_id, q: q };
                        if (st.thread.topic_id !== null && st.thread.topic_id !== undefined) {
                                payload.thread_id = st.thread.topic_id;
                        }
                        post('unium_inbox_search', payload).done(function (d) {
                                $res.empty();
                                var items = d.results || [];
                                if (!items.length) {
                                        $res.append($('<p class="uniom-hint">').text(i18n.noResults || 'No matches.'));
                                        return;
                                }
                                $.each(items, function (i, r) {
                                        $res.append(
                                                $('<button type="button" class="uniom-search-hit">')
                                                        .attr('data-row', r.id)
                                                        .append(
                                                                $('<span class="uniom-search-hit-time">').text(Inbox.when(r.created)),
                                                                $('<span class="uniom-search-hit-text">').text(String(r.text || '').replace(/\s+/g, ' ').slice(0, 120))
                                                        )
                                        );
                                });
                        }).fail(function (m) {
                                $res.empty().append($('<p class="uniom-hint">').text(m));
                        });
                },

                jumpTo: function (rowId) {
                        var st = Inbox.state;
                        rowId = Number(rowId) || 0;
                        if (!st || !rowId) { return; }
                        var payload = { credential_id: st.thread.credential_id, chat_id: st.thread.chat_id, around_id: rowId };
                        if (st.thread.topic_id !== null && st.thread.topic_id !== undefined) {
                                payload.thread_id = st.thread.topic_id;
                        }
                        Inbox.closeSearch();
                        post('unium_inbox_messages', payload).done(function (d) {
                                if (!Inbox.state || Inbox.state.sig !== st.sig) { return; }
                                var cur = Inbox.state;
                                cur.msgs = d.messages || [];
                                cur.hasMore = !!d.has_more;
                                cur.hasNewer = !!d.has_newer;
                                Inbox.renderMessages(cur.thread, {});
                                Inbox.applyNewer();
                                Inbox.flashRow(Number(d.focus || rowId));
                        }).fail(function (m) { alert(m); });
                },

                flashRow: function (rowId) {
                        var $row = $('#uniom-inbox-msgs .uniom-msg-row[data-row="' + Number(rowId) + '"]');
                        if (!$row.length) { return; }
                        var el = $row[0];
                        if (el.scrollIntoView) {
                                try { el.scrollIntoView({ block: 'center' }); } catch (e) { el.scrollIntoView(); }
                        }
                        $row.addClass('is-flash');
                        setTimeout(function () { $row.removeClass('is-flash'); }, 1600);
                        $('#uniom-jump-latest').addClass('is-visible');
                },

                openMenu: function ($row, x, y) {
                        var st = Inbox.state;
                        if (!st || !$row.length) { return; }
                        $('.uniom-ctx-menu').remove();

                        var isOut = $row.attr('data-dir') === 'out';
                        var mid = Number($row.attr('data-mid')) || 0;
                        var type = String(st.thread.chat_type || '').toLowerCase();
                        var pf = String(st.thread.platform || '').toLowerCase();
                        // Bale answers every pin with PermissionDenied.
                        var canPin = (type === 'group' || type === 'supergroup' || type === 'channel') && pf.indexOf('bale') === -1;
                        var pin = st.chatInfo && st.chatInfo.pinned;
                        var isPinned = !!(pin && Number(pin.message_id) === mid);

                        var $menu = $('<div class="uniom-ctx-menu" role="menu">');
                        var addItem = function (label, fn, cls) {
                                $('<button type="button" role="menuitem">').addClass(cls || '').text(label).on('click', function () {
                                        $menu.remove();
                                        fn();
                                }).appendTo($menu);
                        };

                        addItem(i18n.ctxReply || 'Reply', function () { Inbox.setReplyTo($row); });
                        addItem(i18n.ctxCopy || 'Copy text', function () { Inbox.copyText($row.attr('data-text') || ''); });
                        if (isOut && mid > 0) {
                                addItem(i18n.ctxEdit || 'Edit', function () { Inbox.editMessage($row); });
                                addItem(i18n.ctxDelete || 'Delete', function () { Inbox.deleteMessage($row); }, 'is-danger');
                        }
                        if (mid > 0) {
                                addItem(i18n.ctxForward || 'Forward', function () { Inbox.forwardMessage($row); });
                        }
                        if (canPin && mid > 0) {
                                addItem(isPinned ? (i18n.ctxUnpin || 'Unpin') : (i18n.ctxPin || 'Pin'), function () {
                                        Inbox.pinMessage({ message_id: mid, unpin: isPinned ? 1 : 0 });
                                });
                        }

                        // Later modules may contribute items for this row.
                        var extra = InboxCtx.hooks.run('messageActions', { row: Inbox.rowByKey(String($row.attr('data-key') || '')) });
                        if (Array.isArray(extra)) {
                                $.each(extra, function (i, item) {
                                        if (!item || !item.label) { return; }
                                        addItem(item.label, function () {
                                                if (typeof item.onClick === 'function') { item.onClick(); }
                                        }, item.className || '');
                                });
                        }

                        $('body').append($menu);
                        var w = $menu.outerWidth();
                        var h = $menu.outerHeight();
                        var left = Math.min(x, window.innerWidth - w - 8);
                        var top = Math.min(y, window.innerHeight - h - 8);
                        $menu.css({ left: Math.max(8, left), top: Math.max(8, top) });
                },

                copyText: function (text) {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                                navigator.clipboard.writeText(text).catch(function () {});
                                return;
                        }
                        var ta = document.createElement('textarea');
                        ta.value = text;
                        ta.setAttribute('readonly', 'readonly');
                        ta.style.position = 'fixed';
                        ta.style.opacity = '0';
                        document.body.appendChild(ta);
                        ta.select();
                        try { document.execCommand('copy'); } catch (e) {}
                        document.body.removeChild(ta);
                },

                editMessage: function ($row) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var $bubble = $row.find('.uniom-msg').first();
                        if ($bubble.find('.uniom-inline-edit').length) { return; }
                        var original = String($row.attr('data-text') || '');
                        if (!original) {
                                alert(i18n.editTextOnly || 'Only text messages can be edited here.');
                                return;
                        }
                        var $ta = $('<textarea class="uniom-inline-edit">').val(original);
                        var $actions = $('<div class="uniom-inline-actions">').append(
                                $('<button type="button" class="button button-primary button-small">').text(i18n.save || 'Save'),
                                $('<button type="button" class="button button-small">').text(i18n.cancel || 'Cancel')
                        );
                        $bubble.empty().append($ta, $actions);
                        $ta.trigger('focus');
                        // Polls patch around this row: the editor owns its bubble
                        // until it closes, so typing and the caret survive a tick.
                        $row[0].__uniomEditing = true;
                        var key = String($row.attr('data-key') || '');

                        $actions.find('button').eq(1).on('click', function () {
                                $row[0].__uniomEditing = false;
                                Inbox.rebuildRow(key);
                        });
                        $actions.find('button').eq(0).on('click', function () {
                                var text = $.trim($ta.val());
                                if (!text) { return; }
                                var $b = $(this);
                                buttonBusy($b, true);
                                post('unium_inbox_edit', {
                                        credential_id: st.thread.credential_id,
                                        chat_id: st.thread.chat_id,
                                        message_id: Number($row.attr('data-mid')) || 0,
                                        text: text
                                }).done(function () {
                                        $.each(st.msgs, function (i, x) {
                                                if (String(x.id) === String($row.attr('data-row'))) {
                                                        x.text = text;
                                                        x.edit_count = (Number(x.edit_count) || 0) + 1;
                                                        return false;
                                                }
                                        });
                                        var rowId = String($row.attr('data-row'));
                                        st.states[rowId] = $.extend({}, st.states[rowId], { edited: true });
                                        $row[0].__uniomEditing = false;
                                        Inbox.patchMessages();
                                }).fail(function (m) {
                                        alert(m);
                                        buttonBusy($b, false);
                                });
                        });
                },

                deleteMessage: function ($row) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        if (!window.confirm(i18n.confirmDeleteMsg || 'Delete this message for everyone?')) { return; }
                        post('unium_inbox_delete', {
                                credential_id: st.thread.credential_id,
                                chat_id: st.thread.chat_id,
                                message_id: Number($row.attr('data-mid')) || 0
                        }).done(function () {
                                var rowId = String($row.attr('data-row'));
                                st.msgs = $.grep(st.msgs, function (x) { return String(x.id) !== rowId; });
                                Inbox.renderMessages(st.thread, {});
                        }).fail(function (m) { alert(m); });
                },

                forwardMessage: function ($row) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var mid = Number($row.attr('data-mid')) || 0;
                        if (!mid) { return; }
                        $('.uniom-forward-modal').remove();

                        var targets = [];
                        $('#uniom-threads .uniom-inbox-thread-btn[data-credential="' + parseInt(st.thread.credential_id, 10) + '"]').each(function () {
                                var $b = $(this);
                                var chat = String($b.attr('data-chat'));
                                if (chat === String(st.thread.chat_id)) { return; }
                                targets.push({ chat: chat, title: $b.find('.uniom-thread-title').text() || chat });
                        });

                        var $list = $('<div class="uniom-forward-list">');
                        if (!targets.length) {
                                $list.append($('<p class="uniom-hint">').text(i18n.noOtherChats || 'Open another chat of this account first, then try again.'));
                        }
                        $.each(targets.slice(0, 60), function (i, t) {
                                $('<button type="button" class="uniom-forward-target">').text(t.title).on('click', function () {
                                        var $b = $(this);
                                        buttonBusy($b, true);
                                        post('unium_inbox_forward', {
                                                credential_id: st.thread.credential_id,
                                                chat_id: st.thread.chat_id,
                                                to_chat_id: t.chat,
                                                message_id: mid
                                        }).done(function () {
                                                $modal.find('.uniom-forward-status').text(i18n.forwarded || 'Forwarded.');
                                                setTimeout(function () { $modal.remove(); }, 900);
                                        }).fail(function (m) {
                                                alert(m);
                                                buttonBusy($b, false);
                                        });
                                }).appendTo($list);
                        });

                        var $modal = $('<div class="uniom-forward-modal">').append(
                                $('<div class="uniom-forward-box">').append(
                                        $('<strong>').text(i18n.forwardTo || 'Forward to…'),
                                        $list,
                                        $('<span class="uniom-forward-status">'),
                                        $('<button type="button" class="button uniom-forward-cancel">').text(i18n.cancel || 'Cancel').on('click', function () {
                                                $modal.remove();
                                        })
                                )
                        );
                        $('body').append($modal);
                },

                pinMessage: function (opts) {
                        var st = Inbox.state;
                        if (!st) { return; }
                        var payload = {
                                credential_id: st.thread.credential_id,
                                chat_id: st.thread.chat_id,
                                message_id: Number(opts.message_id) || 0
                        };
                        if (opts.unpin) { payload.unpin = 1; }
                        post('unium_inbox_pin', payload).done(function () {
                                if (!Inbox.state || Inbox.state.sig !== st.sig) { return; }
                                Inbox.state.chatInfo = null;
                                Inbox.loadChatInfo(st.thread);
                        }).fail(function (m) { alert(m); });
                },

                toggleProfile: function () {
                        if ($('#uniom-profile-panel').length) {
                                $('#uniom-profile-panel, #uniom-profile-overlay').remove();
                                return;
                        }
                        var st = Inbox.state;
                        if (!st) { return; }
                        $('body').append(
                                $('<div class="uniom-profile-overlay" id="uniom-profile-overlay">'),
                                $('<aside class="uniom-profile-panel" id="uniom-profile-panel" role="dialog">').append(
                                        $('<button type="button" class="uniom-profile-close" id="uniom-profile-close">')
                                                .attr('aria-label', i18n.close || 'Close')
                                                .text('×'),
                                        $('<div class="uniom-profile-body" id="uniom-profile-body">')
                                )
                        );
                        $('#uniom-profile-overlay').on('click', function () {
                                $('#uniom-profile-panel, #uniom-profile-overlay').remove();
                        });
                        $('#uniom-profile-close').on('click', function () {
                                $('#uniom-profile-panel, #uniom-profile-overlay').remove();
                        });
                        Inbox.fillProfile();
                        if (!st.chatInfo) { Inbox.loadChatInfo(st.thread); }
                },

                fillProfile: function () {
                        var st = Inbox.state;
                        var $body = $('#uniom-profile-body');
                        if (!st || !$body.length) { return; }
                        var info = st.chatInfo;
                        var thread = st.thread;
                        $body.empty();

                        var title = Inbox.titleOf(thread);
                        if (info) {
                                title = info.title || $.trim(String(info.first_name || '') + ' ' + String(info.last_name || '')) || title;
                        }
                        $body.append($('<h3 class="uniom-profile-title">').text(title));

                        if (!info) {
                                $body.append($('<p class="uniom-loading">').append('<span class="spinner is-active"></span>'));
                                return;
                        }

                        var t = String(info.type || '').toLowerCase();
                        var typeText = (t === 'group' || t === 'supergroup')
                                ? Inbox.typeLabel('group')
                                : (t === 'channel' ? Inbox.typeLabel('channel') : Inbox.typeLabel('private'));
                        var rows = [];
                        rows.push([i18n.type || 'Type', typeText]);
                        if (info.username) { rows.push(['@', '@' + info.username]); }
                        rows.push([i18n.chatId || 'Chat id', String(info.id || thread.chat_id)]);
                        if (info.members) { rows.push([i18n.members || 'Members', formatNum(info.members)]); }
                        if (info.bio) { rows.push([i18n.bio || 'Bio', info.bio]); }
                        if (info.description) { rows.push([i18n.description || 'Description', info.description]); }
                        if (info.pinned && info.pinned.text) { rows.push([i18n.pinnedMsg || 'Pinned message', info.pinned.text]); }

                        var $rows = $('<div class="uniom-profile-rows">');
                        $.each(rows, function (i, r) {
                                $rows.append(
                                        $('<div class="uniom-profile-row">').append(
                                                $('<span class="uniom-profile-k">').text(r[0]),
                                                $('<span class="uniom-profile-v">').text(r[1])
                                        )
                                );
                        });
                        $body.append($rows);
                },
                bindUi: function () {
                        if (Inbox.uiBound) { return; }
                        Inbox.uiBound = true;

                        $(document).on('contextmenu', '#uniom-inbox-msgs .uniom-msg-row', function (e) {
                                e.preventDefault();
                                // A module that owns the message menu claims this;
                                // with nothing registered the legacy menu opens.
                                var claimed = InboxCtx.hooks.run('messageMenu', {
                                        el: this,
                                        x: e.clientX,
                                        y: e.clientY,
                                        source: 'contextmenu'
                                });
                                if (claimed !== undefined) { return; }
                                Inbox.openMenu($(this), e.clientX, e.clientY);
                        });
                        $(document).on('click', function (e) {
                                if (!$(e.target).closest('.uniom-ctx-menu').length) {
                                        $('.uniom-ctx-menu').remove();
                                }
                        });
                        $(document).on('keydown', function (e) {
                                if (e.key === 'Escape') {
                                        $('.uniom-ctx-menu').remove();
                                        Inbox.closeSearch();
                                        $('#uniom-profile-panel, #uniom-profile-overlay').remove();
                                }
                        });
                        $(document).on('click', '#uniom-jump-latest', function () {
                                // Reloads the newest page, which also clears a
                                // detached window opened from search.
                                if (Inbox.state) {
                                        Inbox.state.hasNewer = false;
                                        Inbox.openThread(Inbox.state.thread);
                                }
                        });
                        $(document).on('click', '#uniom-inbox-msgs [data-act="retry"]', function (e) {
                                e.preventDefault();
                                Inbox.retry($(this).closest('.uniom-msg-row'));
                        });
                        $(document).on('click', '#uniom-inbox-msgs [data-act="cancel"]', function (e) {
                                e.preventDefault();
                                Inbox.cancelSend($(this).closest('.uniom-msg-row'));
                        });
                        $(document).on('click', '#uniom-thread-search-toggle', function (e) {
                                e.stopPropagation();
                                Inbox.toggleSearch();
                        });
                        $(document).on('input', '#uniom-thread-search-input', function () {
                                clearTimeout(Inbox.searchTimer2);
                                var input = this;
                                Inbox.searchTimer2 = setTimeout(function () {
                                        if (document.body.contains(input)) { Inbox.runSearch(); }
                                }, 350);
                        });
                        $(document).on('click', '.uniom-search-hit', function () {
                                Inbox.jumpTo($(this).attr('data-row'));
                        });
                        $(document).on('click', '#uniom-inbox-attach', function () {
                                $('#uniom-inbox-file').trigger('click');
                        });
                        $(document).on('change', '#uniom-inbox-file', Inbox.sendMedia);
                        $(document).on('click', '#uniom-reply-quote-x', Inbox.clearReply);
                }
        };

        /* ------------------------------------------------------------------ */
        /* Advanced tab                                                        */
        /* ------------------------------------------------------------------ */

        var Advanced = {

                init: function () {
                        var $save = $('#uniom-save-advanced');
                        if (!$save.length) { return; }

                        $save.on('click', function () {
                                var $status = $('.uniom-actions .uniom-save-status').text(i18n.saving || 'Saving…');
                                var payload = {
                                        customer_mode: $('input[name="customer_mode"]:checked').val(),
                                        checkout_field: $('input[name="checkout_field"]').is(':checked') ? 1 : 0,
                                        parse_mode: $('[name="parse_mode"]').val(),
                                        disable_preview: $('input[name="disable_preview"]').is(':checked') ? 1 : 0,
                                        queue_enabled: $('input[name="queue_enabled"]').is(':checked') ? 1 : 0,
                                        inbox_show_account: $('input[name="inbox_show_account"]').is(':checked') ? 1 : 0,
                                        inbox_show_admin_chats: $('input[name="inbox_show_admin_chats"]').is(':checked') ? 1 : 0,
                                        composer_send_key: $('[name="composer_send_key"]').val(),
                                        quick_replies: $('[name="quick_replies"]').val(),
                                        delete_data_on_uninstall: $('input[name="delete_data_on_uninstall"]').is(':checked') ? 1 : 0,
                                        api_base: $('[name="api_base"]').val()
                                };
                                post('unium_save_settings', { settings: JSON.stringify(payload) }).done(function () {
                                        $status.text(i18n.saved || 'Saved');
                                        setTimeout(function () { $status.text(''); }, 2000);
                                }).fail(function (m) { $status.text(m); });
                        });

                        $('#uniom-disconnect').on('click', function () {
                                if (!window.confirm(i18n.confirmDel || 'Sure?')) { return; }
                                post('unium_disconnect', {}).done(function (d) {
                                        window.location.href = d.redirect;
                                }).fail(function (m) { alert(m); });
                        });

                        $('.uniom-dir-sync').on('click', function () {
                                Advanced.syncDirectory($(this), null);
                        });

                        $('#uniom-directory-sync-all').on('click', function () {
                                var $all = $(this);
                                var $btns = $('.uniom-dir-sync').filter(function () { return !$(this).prop('disabled'); });
                                if (!$btns.length) { return; }
                                var $result = $('#uniom-directory-result').text(i18n.syncingAll || 'Syncing every account — this can take a minute…');
                                $all.prop('disabled', true);
                                var i = 0;
                                var next = function () {
                                        if (i >= $btns.length) {
                                                $all.prop('disabled', false);
                                                $result.text(i18n.syncedAll || 'All accounts synced.');
                                                return;
                                        }
                                        Advanced.syncDirectory($btns.eq(i++), next);
                                };
                                next();
                        });
                },

                syncDirectory: function ($btn, done) {
                        var id = parseInt($btn.data('credential'), 10) || 0;
                        var $state = $('#uniom-dir-accounts li[data-credential="' + id + '"] [data-dir-state]');
                        var rounds = 0;
                        $btn.prop('disabled', true);
                        $state.text(i18n.syncing || 'Syncing…');
                        var step = function () {
                                post('unium_directory_sync', { credential_id: id }).done(function (d) {
                                        if (d.pending && rounds++ < 10) {
                                                $state.text(i18n.syncingMore || 'Syncing more…');
                                                step();
                                                return;
                                        }
                                        $state.text(d.message || i18n.saved || 'Synced');
                                        $btn.prop('disabled', false);
                                        if (done) { done(); }
                                }).fail(function (m) {
                                        $state.text(m);
                                        $btn.prop('disabled', false);
                                        if (done) { done(); }
                                });
                        };
                        step();
                }
        };

        /* ------------------------------------------------------------------ */
        /* Shell: sender chip, settings anchors                                */
        /* ------------------------------------------------------------------ */

        var Shell = {

                init: function () {
                        Shell.bindSender();
                        Shell.bindAnchors();
                        Shell.bindDanger();
                        // In-page links (section nav, the popover's "Add account")
                        // change only the fragment, so the ready-time pass above
                        // never sees them.
                        $(window).on('hashchange', Shell.bindAnchors);
                },

                /**
                 * Header sender chip: open/close the account popover, promote
                 * an account to default with the same AJAX action the accounts
                 * manager uses for "Use this".
                 */
                bindSender: function () {
                        var $chip = $('#uniom-sender');
                        var $pop = $('#uniom-sender-pop');
                        if (!$chip.length || !$pop.length) { return; }

                        var isOpen = function () { return $chip.attr('aria-expanded') === 'true'; };
                        var close = function () {
                                $pop.prop('hidden', true);
                                $chip.attr('aria-expanded', 'false');
                        };
                        var open = function () {
                                $pop.prop('hidden', false);
                                $chip.attr('aria-expanded', 'true');
                        };

                        $chip.on('click', function (e) {
                                e.preventDefault();
                                if (isOpen()) { close(); } else { open(); }
                        });

                        // Outside click and Esc both close; focus returns to the chip.
                        $(document).on('click', function (e) {
                                if (!isOpen()) { return; }
                                if (!$(e.target).closest('#uniom-sender, #uniom-sender-pop').length) { close(); }
                        });
                        $(document).on('keydown', function (e) {
                                if (e.key !== 'Escape' || !isOpen()) { return; }
                                close();
                                $chip.trigger('focus');
                        });

                        $pop.on('click', '[data-uniom-default]', function () {
                                var $btn = $(this);
                                var id = parseInt($btn.attr('data-uniom-default'), 10) || 0;
                                if (!id) { return; }
                                buttonBusy($btn, true);
                                post('unium_wizard_select_credential', { credential_id: id }).done(function () {
                                        // Chip and account rows are rendered server-side,
                                        // so a reload is the honest way to refresh them.
                                        window.location.reload();
                                }).fail(function (m) {
                                        buttonBusy($btn, false);
                                        window.alert(m);
                                });
                        });
                },

                /**
                 * Deep links like tab=settings#uniom-accounts land on the card
                 * they name and open it when it is a collapsed <details>.
                 */
                bindAnchors: function () {
                        if (!window.location.hash || window.location.hash.length < 2) { return; }
                        var id = window.location.hash.replace('#', '');
                        var node = document.getElementById(id);
                        if (!node) { return; }
                        if (node.tagName === 'DETAILS') { node.open = true; }
                        var top = node.getBoundingClientRect().top + (window.pageYOffset || 0) - 40;
                        window.scrollTo(0, Math.max(0, top));
                        node.setAttribute('tabindex', '-1');
                        try { node.focus({ preventScroll: true }); } catch (e) { /* older browsers */ }
                },

                /**
                 * Two-step disconnect. The first click only opens a dialog that
                 * asks for the confirmation word; the destructive button then
                 * forwards the click to the existing handler, which keeps its
                 * nonce, its action and its redirect.
                 */
                bindDanger: function () {
                        var $btn = $('#uniom-disconnect');
                        var $dialog = $('#uniom-disconnect-dialog');
                        var $scrim = $('#uniom-disconnect-scrim');
                        var $word = $('#uniom-disconnect-word');
                        var $go = $('#uniom-disconnect-go');
                        if (!$btn.length || !$dialog.length) { return; }

                        var want = String($btn.attr('data-confirm-word') || 'disconnect').trim().toLowerCase();

                        var open = function () {
                                $dialog.prop('hidden', false);
                                $scrim.prop('hidden', false);
                                $word.val('');
                                $go.prop('disabled', true);
                                setTimeout(function () { $word.trigger('focus'); }, 30);
                        };
                        var close = function () {
                                $dialog.prop('hidden', true);
                                $scrim.prop('hidden', true);
                        };

                        // Capture phase: this listener runs before the handler
                        // Advanced.init binds on the button, so the click cannot
                        // reach it until the word has been typed.
                        document.addEventListener('click', function (e) {
                                if (!e.target || !e.target.closest) { return; }
                                var btn = e.target.closest('#uniom-disconnect');
                                if (!btn || btn.getAttribute('data-uniom-gate') === 'pass') { return; }
                                e.preventDefault();
                                e.stopPropagation();
                                open();
                        }, true);

                        $word.on('input keyup', function () {
                                $go.prop('disabled', String($word.val() || '').trim().toLowerCase() !== want);
                        });

                        $go.on('click', function () {
                                if ($go.prop('disabled')) { return; }
                                close();
                                $btn.attr('data-uniom-gate', 'pass');
                                // The typed word is the confirmation: the handler's
                                // own window.confirm would ask the same question twice.
                                var nativeConfirm = window.confirm;
                                window.confirm = function () { return true; };
                                try { $btn[0].click(); } finally {
                                        window.confirm = nativeConfirm;
                                        $btn.removeAttr('data-uniom-gate');
                                }
                        });

                        $('#uniom-disconnect-cancel').on('click', close);
                        $scrim.on('click', close);
                        $(document).on('keydown', function (e) {
                                if (e.key === 'Escape' && !$dialog.prop('hidden')) { close(); }
                        });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Boot                                                                */
        /* ------------------------------------------------------------------ */

        $(function () {
                Wizard.init();
                Accounts.bindCredentialActions();
                Events.init();
                Dashboard.init();
                Reports.init();
                Inbox.init();
                Advanced.init();
                ChatPicker.init();
                Shell.init();

                if ($('#uniom-finish').length) {
                        $('#uniom-finish').on('click', Wizard.finish);
                }

                // Accounts tab: load credentials + platforms on demand.
                if ($('.uniom-content .uniom-credentials').length && !$('.uniom-wizard').length) {
                        Accounts.load();
                }
        });

})(jQuery);
