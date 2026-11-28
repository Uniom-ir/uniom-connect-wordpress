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

                debounceTimer: null,

                init: function () {
                        var $pickers = $('.uniom-chat-picker');
                        if (!$pickers.length) { return; }

                        // Render pre-selected chips.
                        $pickers.each(function () {
                                var selected = $(this).find('[data-selected-chats]').data('selected-chats') || [];
                                ChatPicker.renderChips($(this), selected);
                        });

                        // Search.
                        $(document).off('input', '[data-chat-search]').on('input', '[data-chat-search]', function () {
                                var $input = $(this);
                                clearTimeout(ChatPicker.debounceTimer);
                                ChatPicker.debounceTimer = setTimeout(function () {
                                        ChatPicker.search($input);
                                }, 350);
                        });
                },

                search: function ($input) {
                        var $picker = $input.closest('.uniom-chat-picker');
                        var $results = $picker.find('[data-chat-results]');
                        var q = $.trim($input.val());

                        if (q.length < 1) { $results.hide().empty(); return; }

                        post('unium_dialogs', { query: q }).done(function (d) {
                                $results.empty().show();
                                var existing = ChatPicker.selectedIds($picker);
                                $.each(d.dialogs.slice(0, 12), function (i, dg) {
                                        var label = dg.title || dg.name || ('@' + dg.username) || dg.id;
                                        var $opt = $('<button type="button" class="uniom-chat-option">')
                                                .toggleClass('is-in', existing.indexOf(String(dg.id)) !== -1)
                                                .append(
                                                        $('<strong>').text(label),
                                                        $('<span class="uniom-chat-option-type">').text(dg.type)
                                                );
                                        $opt.on('click', function () {
                                                ChatPicker.add($picker, String(dg.id), label);
                                                $results.hide();
                                                $input.val('');
                                        });
                                        $results.append($opt);
                                });
                                if (!d.dialogs.length) {
                                        $results.append($('<p class="uniom-hint" style="padding:10px 12px">').text(i18n.noChats || 'No chats found'));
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
                                                ChatPicker.appendChip($sel, String(v.id), v.label || String(v.id));
                                        }
                                } else if (v !== undefined && v !== null && v !== '') {
                                        ChatPicker.appendChip($sel, String(v), String(v));
                                }
                        });
                },

                add: function ($picker, id, label) {
                        if (ChatPicker.selectedIds($picker).indexOf(id) !== -1) { return; }
                        ChatPicker.appendChip($picker.find('[data-selected-chats]'), id, label);
                },

                appendChip: function ($sel, id, label) {
                        var $chip = $('<span class="uniom-chat-chip">').attr('data-chat-id', id).append(
                                $('<span>').text(label),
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
                                var label = $(this).next('span').text();
                                $ev.find('[data-mode-label]').text(label);
                                var mode = $(this).val();
                                $ev.find('.uniom-event-chats').toggle(mode === 'channel' || mode === 'both');
                        });
                        $('.uniom-event input[name$="[mode]"]:checked').trigger('change');

                        // Placeholder chips → insert at cursor.
                        $(document).on('click', '.uniom-chips [data-insert]', function () {
                                var token = $(this).data('insert');
                                var $ta = $(this).closest('.uniom-event').find('textarea');
                                var pos = $ta[0].selectionStart || $ta.val().length;
                                var val = $ta.val();
                                $ta.val(val.slice(0, pos) + token + val.slice(pos)).trigger('change').focus();
                                $ta[0].selectionStart = $ta[0].selectionEnd = pos + token.length;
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
                                        var m = fld.name.match(/^events\[([a-z_]+)\]\[(enabled|mode|template)\]$/);
                                        if (m) {
                                                payload.events[m[1]] = payload.events[m[1]] || {};
                                                payload.events[m[1]][m[2]] = fld.value;
                                                return;
                                        }
                                        m = fld.name.match(/^events\[([a-z_]+)\]\[chats\]\[\]$/);
                                        if (m) {
                                                payload.events[m[1]] = payload.events[m[1]] || {};
                                                payload.events[m[1]].chats = payload.events[m[1]].chats || [];
                                                payload.events[m[1]].chats.push(fld.value);
                                        }
                                });
                                // Checkboxes need explicit handling (absent when unchecked).
                                $form.find('input[name$="[enabled]"]').each(function () {
                                        var m = this.name.match(/^events\[([a-z_]+)\]\[enabled\]$/);
                                        if (m) { payload.events[m[1]].enabled = $(this).is(':checked') ? 1 : 0; }
                                });

                                post('unium_save_settings', { settings: JSON.stringify(payload) }).done(function () {
                                        $status.text(i18n.saved || 'Saved');
                                        setTimeout(function () { $status.text(''); }, 2000);
                                }).fail(function (m) { $status.text(m); });
                        });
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
        /* Logs                                                                */
        /* ------------------------------------------------------------------ */

        var Logs = {

                page: 1,

                init: function () {
                        if (!$('#uniom-logs-table').length) { return; }

                        $('#uniom-log-status, #uniom-log-event').on('change', function () { Logs.page = 1; Logs.load(); });
                        $('#uniom-log-search').on('input', function () {
                                clearTimeout(Logs.t);
                                Logs.t = setTimeout(function () { Logs.page = 1; Logs.load(); }, 350);
                        });

                        Logs.load();
                },

                load: function () {
                        var $wrap = $('#uniom-logs-table').html('<p class="uniom-loading"><span class="spinner is-active"></span></p>');
                        post('unium_logs', {
                                status: $('#uniom-log-status').val(),
                                event: $('#uniom-log-event').val(),
                                search: $('#uniom-log-search').val(),
                                page: Logs.page
                        }).done(function (d) {
                                var rows = '';
                                $.each(d.items, function (i, r) {
                                        var retry = (r.status === 'failed' || r.status === 'retrying') && r.queue_id
                                                ? ' <button type="button" class="button button-small" data-retry="' + r.queue_id + '">' + esc(i18n.btnRetry || 'Retry') + '</button>'
                                                : '';
                                        var statusLabel = r.status === 'sent' ? (i18n.statusSent || 'sent') : r.status;
                                        rows +=
                                                '<tr>' +
                                                '<td class="uniom-log-time">' + esc(r.created) + '</td>' +
                                                '<td>' + esc(r.event) + '</td>' +
                                                '<td style="direction:ltr">' + esc(r.chat_label || r.chat_id) + '</td>' +
                                                '<td><span class="uniom-status uniom-status-' + esc(r.status) + '">' + esc(statusLabel) + '</span></td>' +
                                                '<td class="uniom-log-text" data-toggle>' + esc(r.text) + '</td>' +
                                                '<td>' + retry + '</td>' +
                                                '</tr>';
                                });
                                if (!rows) { rows = '<tr><td colspan="6" class="uniom-muted" style="text-align:center;padding:24px">' + esc(i18n.noMessages || 'No messages yet.') + '</td></tr>'; }

                                var totalPages = Math.max(1, Math.ceil(d.total / 20));
                                var pager = '<div class="uniom-pagination">' +
                                        '<button type="button" class="button button-small" data-pg="prev"' + (Logs.page <= 1 ? ' disabled' : '') + '>‹</button>' +
                                        '<span>' + Logs.page + ' / ' + totalPages + '</span>' +
                                        '<button type="button" class="button button-small" data-pg="next"' + (Logs.page >= totalPages ? ' disabled' : '') + '>›</button>' +
                                        '</div>';

                                $wrap.html('<table class="uniom-table"><thead><tr>' +
                                        '<th>' + esc(i18n.colTime || 'Time') + '</th><th>' + esc(i18n.colEvent || 'Event') + '</th><th>' + esc(i18n.colTo || 'To') + '</th><th>' + esc(i18n.colStatus || 'Status') + '</th><th>' + esc(i18n.colMessage || 'Message') + '</th><th></th>' +
                                        '</tr></thead><tbody>' + rows + '</tbody></table>' + pager);

                                // Interactions.
                                $wrap.find('[data-toggle]').on('click', function () { $(this).toggleClass('is-open'); });
                                $wrap.find('[data-retry]').on('click', function () {
                                        var $b = $(this).prop('disabled', true);
                                        post('unium_log_retry', { queue_id: $b.data('retry') }).done(function () { Logs.load(); }).fail(function (m) { alert(m); });
                                });
                                $wrap.find('[data-pg]').on('click', function () {
                                        Logs.page += $(this).data('pg') === 'next' ? 1 : -1;
                                        Logs.load();
                                });
                        }).fail(function (m) {
                                $wrap.html('<p class="uniom-hint">' + esc(m) + '</p>');
                        });
                }
        };

        /* ------------------------------------------------------------------ */
        /* Inbox                                                               */
        /* ------------------------------------------------------------------ */

        var Inbox = {

                /** Active thread: { credential_id, chat_id } — one per account. */
                activeThread: null,
                timer: null,
                threadKey: null,
                syncing: false,
                searchTimer: null,

                filters: {
                        credential_id: 0,
                        platform: '',
                        unread: false,
                        channels: true,
                        search: ''
                },

                init: function () {
                        if (!$('#uniom-threads').length) { return; }

                        Inbox.loadThreads();

                        // WP-Cron waits for site traffic; nudge a poll when the
                        // tab opens so a quiet store still shows new replies.
                        if ($('input[name="inbox_mode"]:checked').val() === 'poll') {
                                Inbox.sync();
                        }

                        $('input[name="inbox_mode"]').on('change', function () {
                                var webhook = $('input[name="inbox_mode"]:checked').val() === 'webhook';
                                $('#uniom-webhook-row').toggle(webhook);
                                if (!webhook) {
                                        // Polling and a registered webhook are mutually
                                        // exclusive; deleting is idempotent.
                                        post('unium_webhook_set', { remove: 1 }).done(function () {
                                                $('#uniom-webhook-activate').show();
                                                $('#uniom-webhook-remove').hide();
                                        }).fail(function (m) { alert(m); });
                                }
                        });
                        $('#uniom-webhook-row').toggle($('input[name="inbox_mode"]:checked').val() === 'webhook');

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
                                var url = $('#uniom-webhook-url').text();
                                if (navigator.clipboard) { navigator.clipboard.writeText(url); }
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
                                        $('#uniom-webhook-activate').show();
                                        $b.hide();
                                        $('input[name="inbox_mode"][value="poll"]').prop('checked', true).trigger('change');
                                }).fail(function (m) { alert(m); }).always(function () { buttonBusy($b, false); });
                        });

                        // Account / platform / unread / channel / search filters.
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
                        $('#uniom-inbox-channels').on('change', function () {
                                Inbox.filters.channels = $(this).is(':checked');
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
                                if ($('input[name="inbox_mode"]:checked').val() === 'poll') {
                                        Inbox.sync();
                                } else {
                                        Inbox.loadThreads();
                                        if (Inbox.activeThread) { Inbox.openThread(Inbox.activeThread, true); }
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

                        // Reply box.
                        $('#uniom-inbox-send').on('click', Inbox.reply);
                        $('#uniom-inbox-text').on('keydown', function (e) {
                                if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); Inbox.reply(); }
                        });

                        // While the tab is open, pull from Uniom and refresh the
                        // list + open thread once a minute (Polling mode only).
                        clearInterval(Inbox.timer);
                        Inbox.timer = setInterval(function () {
                                if ($('input[name="inbox_mode"]:checked').val() === 'poll') {
                                        Inbox.sync();
                                } else {
                                        Inbox.loadThreads();
                                        if (Inbox.activeThread) { Inbox.openThread(Inbox.activeThread, true); }
                                }
                        }, 60000);
                },

                filtersPayload: function () {
                        return {
                                credential_id: Inbox.filters.credential_id,
                                platform: Inbox.filters.platform,
                                unread: Inbox.filters.unread ? 1 : 0,
                                channels: Inbox.filters.channels ? 1 : 0,
                                search: Inbox.filters.search
                        };
                },

                /** Poll Uniom (all accounts or the selected one) then refresh. */
                sync: function () {
                        if (Inbox.syncing) { return; }
                        Inbox.syncing = true;
                        post('unium_inbox_sync', { credential_id: Inbox.filters.credential_id }).always(function () {
                                Inbox.syncing = false;
                                Inbox.loadThreads();
                                if (Inbox.activeThread) { Inbox.openThread(Inbox.activeThread, true); }
                        });
                },

                isActive: function (t) {
                        return !!Inbox.activeThread
                                && parseInt(Inbox.activeThread.credential_id, 10) === parseInt(t.credential_id, 10)
                                && String(Inbox.activeThread.chat_id) === String(t.chat_id);
                },

                applyFacets: function (facets) {
                        if (!facets) { return; }
                        $('#uniom-inbox-platforms [data-count-for]').each(function () {
                                var slug = String($(this).data('count-for'));
                                var n = facets.platforms && facets.platforms[slug] ? Number(facets.platforms[slug]) : 0;
                                $(this).text(n ? n : '');
                        });
                        var total = Number(facets.total_unread || 0);
                        var $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                        if (total) {
                                if (!$tabBadge.length) {
                                        $('.uniom-tabs .nav-tab[href*="tab=inbox"]').append('<span class="uniom-badge-unread"></span>');
                                        $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                                }
                                $tabBadge.text(total);
                        } else {
                                $tabBadge.remove();
                        }
                },

                loadThreads: function () {
                        post('unium_inbox_threads', Inbox.filtersPayload()).done(function (d) {
                                Inbox.applyFacets(d.facets);

                                var $list = $('#uniom-threads').empty();
                                if (!d.threads.length) {
                                        $list.append('<p class="uniom-muted" style="padding:16px">' + esc(i18n.noConv || 'No conversations yet. Customer replies will appear here.') + '</p>');
                                        return;
                                }
                                $.each(d.threads, function (i, t) {
                                        var $title = $('<strong>').text(t.chat_title || t.chat_id);
                                        var icon = platformIcon(t.platform);
                                        if (icon) {
                                                $title.prepend($('<img class="uniom-mini-logo" loading="lazy" alt="">').attr('src', icon));
                                        }
                                        var $btn = $('<button type="button" class="uniom-inbox-thread-btn">')
                                                .toggleClass('is-active', Inbox.isActive(t))
                                                .attr('data-chat', t.chat_id)
                                                .attr('data-credential', t.credential_id)
                                                .append(
                                                        $title,
                                                        $('<span class="uniom-inbox-account">').text(t.account_label || t.platform_label || ''),
                                                        $('<span class="uniom-inbox-preview">').text((t.last_dir === 'out' ? '↩ ' : '') + (t.last_text || '')),
                                                        $('<span class="uniom-inbox-time">').text(t.last_at)
                                                );
                                        if (t.account_missing) {
                                                $btn.addClass('is-offline').attr('title', i18n.acctNoKey || 'This account has no API key — replies are disabled.');
                                        }
                                        if (parseInt(t.unread, 10) > 0) {
                                                $btn.append($('<span class="uniom-badge-unread">').text(t.unread));
                                        }
                                        $btn.on('click', function () {
                                                Inbox.activeThread = {
                                                        credential_id: parseInt(t.credential_id, 10) || 0,
                                                        chat_id: String(t.chat_id),
                                                        account_label: t.account_label || t.platform_label || '',
                                                        account_missing: !!t.account_missing
                                                };
                                                $list.find('.is-active').removeClass('is-active');
                                                $btn.addClass('is-active');
                                                Inbox.openThread(Inbox.activeThread);
                                        });
                                        $list.append($btn);
                                });
                        }).fail(function (m) {
                                $('#uniom-threads').html('<p class="uniom-hint" style="padding:16px">' + esc(m) + '</p>');
                        });
                },

                openThread: function (thread, silent) {
                        if (!thread) { return; }
                        if (silent) {
                                var $draft = $('#uniom-inbox-text');
                                if ($draft.is(':focus') || $.trim($draft.val())) { return; }
                        }
                        var $old = $('#uniom-thread-view .uniom-inbox-thread-messages');
                        var atBottom = !$old.length || ($old.scrollTop() + $old.outerHeight() >= $old[0].scrollHeight - 30);

                        post('unium_inbox_messages', {
                                credential_id: thread.credential_id,
                                chat_id: thread.chat_id
                        }).done(function (d) {
                                var msgs = d.messages || [];
                                var key = msgs.length ? (String(msgs[msgs.length - 1].id) + ':' + msgs.length) : '0';
                                if (silent && key === Inbox.threadKey) { return; }
                                Inbox.threadKey = key;

                                var $view = $('#uniom-thread-view').html('<div class="uniom-inbox-thread-messages"></div><div class="uniom-inbox-reply-row">' +
                                        '<input type="text" class="uniom-input" id="uniom-inbox-text" placeholder="' + esc(i18n.replyPh || 'Write a reply…') + '">' +
                                        '<button type="button" class="button button-primary" id="uniom-inbox-send">' + esc(i18n.btnSend || 'Send') + '</button></div>');

                                var $msgs = $view.find('.uniom-inbox-thread-messages');
                                var lastSender = null;
                                $.each(msgs, function (i, m) {
                                        var isOut = m.direction === 'out';
                                        var metaText = m.created;
                                        if (!isOut) {
                                                var who = m.sender_name || m.sender_username || m.sender_id || '';
                                                if (m.chat_type === 'private') {
                                                        who = ''; // Obvious in a one-to-one thread.
                                                }
                                                if (who && who !== lastSender) {
                                                        metaText = who + ' · ' + m.created;
                                                }
                                                lastSender = who;
                                        } else {
                                                lastSender = null; // A reply breaks the run.
                                        }
                                        var $meta = $('<span class="uniom-msg-meta">').text(metaText);
                                        if (isOut && Number(m.update_id) === 0) {
                                                $meta.append(
                                                        $('<span class="uniom-msg-via">')
                                                                .attr('title', i18n.viaPlugin || 'Sent via Uniom Connect')
                                                                .attr('aria-label', i18n.viaPlugin || 'Sent via Uniom Connect')
                                                );
                                        }
                                        $msgs.append(
                                                $('<div class="uniom-msg uniom-msg-' + (isOut ? 'out' : 'in') + '">').append(
                                                        $('<span>').text(m.text),
                                                        $meta
                                                )
                                        );
                                });
                                if (!silent || atBottom) { $msgs.scrollTop($msgs[0].scrollHeight); }

                                $view.find('#uniom-inbox-send').on('click', Inbox.reply);
                                $view.find('#uniom-inbox-text').on('keydown', function (e) {
                                        if (e.key === 'Enter') { e.preventDefault(); Inbox.reply(); }
                                });
                                if (thread.account_missing) {
                                        $view.find('#uniom-inbox-text, #uniom-inbox-send').prop('disabled', true);
                                        $view.find('#uniom-inbox-text').attr('placeholder', i18n.acctNoKey || 'This account has no API key — replies are disabled.');
                                }

                                // Keep the site-wide badge correct and clear the
                                // opened thread's badge.
                                var unread = d.unread || 0;
                                var $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                                if (unread) {
                                        if (!$tabBadge.length) {
                                                $('.uniom-tabs .nav-tab[href*="tab=inbox"]').append('<span class="uniom-badge-unread"></span>');
                                                $tabBadge = $('.uniom-tabs .nav-tab .uniom-badge-unread');
                                        }
                                        $tabBadge.text(unread);
                                } else {
                                        $tabBadge.remove();
                                }
                                $('.uniom-inbox-thread-btn[data-chat="' + String(thread.chat_id).replace(/["\\]/g, '') + '"][data-credential="' + parseInt(thread.credential_id, 10) + '"] .uniom-badge-unread').remove();
                        });
                },

                reply: function () {
                        var $input = $('#uniom-inbox-text');
                        var $btn = $('#uniom-inbox-send');
                        if ($btn.prop('disabled')) { return; }
                        var text = $.trim($input.val());
                        if (!text || !Inbox.activeThread) { return; }
                        if (Inbox.activeThread.account_missing) {
                                alert(i18n.acctNoKey || 'This account has no API key — replies are disabled.');
                                return;
                        }
                        buttonBusy($btn, true);
                        post('unium_inbox_reply', {
                                credential_id: Inbox.activeThread.credential_id,
                                chat_id: Inbox.activeThread.chat_id,
                                text: text
                        }).done(function () {
                                $input.val('');
                                Inbox.openThread(Inbox.activeThread);
                        }).fail(function (m) { alert(m); }).always(function () { buttonBusy($btn, false); });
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
                Logs.init();
                Inbox.init();
                Advanced.init();
                ChatPicker.init();

                if ($('#uniom-finish').length) {
                        $('#uniom-finish').on('click', Wizard.finish);
                }

                // Accounts tab: load credentials + platforms on demand.
                if ($('.uniom-content .uniom-credentials').length && !$('.uniom-wizard').length) {
                        Accounts.load();
                }
        });

})(jQuery);
