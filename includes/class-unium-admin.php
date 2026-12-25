<?php
/**
 * Admin UI: menu, dashboard, events editor, logs, advanced settings + the
 * shared AJAX endpoints. The setup wizard and account management live in
 * Uniom_Connect_Wizard; the inbox in Uniom_Connect_Inbox_UI.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Admin {

        /**
         * Capability guarding the whole UI.
         */
        const CAPABILITY = 'manage_options';

        /**
         * Wire menu + assets + AJAX.
         */
        public static function init() {
                add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
                add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
                add_action( 'admin_notices', array( __CLASS__, 'notices' ) );

                // AJAX (admin).
                add_action( 'wp_ajax_unium_save_settings', array( __CLASS__, 'ajax_save_settings' ) );
                add_action( 'wp_ajax_unium_test_send', array( __CLASS__, 'ajax_test_send' ) );
                add_action( 'wp_ajax_unium_dialogs', array( __CLASS__, 'ajax_dialogs' ) );
                add_action( 'wp_ajax_unium_reports', array( __CLASS__, 'ajax_reports' ) );
                add_action( 'wp_ajax_unium_report_retry', array( __CLASS__, 'ajax_report_retry' ) );
                add_action( 'wp_ajax_unium_report_cancel', array( __CLASS__, 'ajax_report_cancel' ) );
                add_action( 'admin_post_unium_reports_csv', array( __CLASS__, 'export_reports_csv' ) );
                add_action( 'wp_ajax_unium_usage', array( __CLASS__, 'ajax_usage' ) );
                add_action( 'wp_ajax_unium_connection', array( __CLASS__, 'ajax_connection' ) );
                add_action( 'wp_ajax_unium_queue_process', array( __CLASS__, 'ajax_queue_process' ) );
        }

        /* ---------------------------------------------------------------------
         * Menu & assets.
         * ------------------------------------------------------------------- */

        /**
         * Admin menu (top-level with icon).
         */
        public static function menu() {
                add_menu_page(
                        __( 'Uniom Connect', 'uniom-connect' ),
                        __( 'Uniom Connect', 'uniom-connect' ),
                        self::CAPABILITY,
                        'uniom-connect',
                        array( __CLASS__, 'render_page' ),
                        self::icon_svg(),
                        56
                );
        }

        /**
         * Brand logo URL (official Uniom mark, served from the plugin).
         *
         * @return string
         */
        public static function brand_logo_url() {
                return UNIOM_CONNECT_URL . 'assets/uniom-logo.svg';
        }

        /**
         * Official messenger icon map (bundled from the Uniom dashboard asset set).
         *
         * @return array slug => file URL.
         */
        public static function platform_icons() {
                static $icons = null;
                if ( null === $icons ) {
                        $base = UNIOM_CONNECT_URL . 'assets/icons/';
                        $icons = array(
                                'eitaa'       => $base . 'eitaa.svg',
                                'bale'        => $base . 'bale.png',
                                'soroushplus' => $base . 'soroushplus.svg',
                                'telegram'    => $base . 'telegram.svg',
                                'rubika'      => $base . 'rubika.png',
                                'whatsapp'    => $base . 'whatsapp.svg',
                                'instagram'   => $base . 'instagram.svg',
                        );
                }
                return $icons;
        }

        /**
         * Resolve the official icon URL for a platform name using the same
         * contains-matching as the Uniom dashboard (e.g. "soroush_plus",
         * "SoroushPlus", "splus" all resolve to the SoroushPlus icon).
         *
         * @param string $platform Raw platform name/slug.
         * @return string Icon URL or '' when no official icon exists.
         */
        public static function platform_icon_url( $platform ) {
                $n = strtolower( preg_replace( '/[^a-z]/i', '', (string) $platform ) );
                if ( '' === $n ) {
                        return '';
                }
                $icons = self::platform_icons();
                if ( false !== strpos( $n, 'eitaa' ) ) {
                        return $icons['eitaa'];
                }
                if ( false !== strpos( $n, 'soroush' ) || false !== strpos( $n, 'splus' ) ) {
                        return $icons['soroushplus'];
                }
                if ( false !== strpos( $n, 'bale' ) ) {
                        return $icons['bale'];
                }
                if ( false !== strpos( $n, 'rubika' ) ) {
                        return $icons['rubika'];
                }
                if ( false !== strpos( $n, 'telegram' ) ) {
                        return $icons['telegram'];
                }
                if ( false !== strpos( $n, 'whatsapp' ) ) {
                        return $icons['whatsapp'];
                }
                if ( false !== strpos( $n, 'instagram' ) ) {
                        return $icons['instagram'];
                }
                return '';
        }

        /**
         * Admin menu icon: the official Uniom mark (blue tile + white U),
         * identical to the favicon served on the Uniom dashboard.
         *
         * @return string Data URI.
         */
        public static function icon_svg() {
                static $uri = null;
                if ( null === $uri ) {
                        $file = UNIOM_CONNECT_DIR . 'assets/uniom-logo.svg';
                        $svg  = file_exists( $file ) ? (string) file_get_contents( $file ) : '';
                        if ( '' === $svg ) {
                                return '';
                        }
                        // Keep WordPress markup happy: drop the XML prolog/DOCTYPE if present.
                        $svg = trim( $svg );
                        $uri = 'data:image/svg+xml;base64,' . base64_encode( $svg );
                }
                return $uri;
        }

        /**
         * Enqueue admin assets on our screen only.
         *
         * @param string $hook Current screen hook.
         */
        public static function assets( $hook ) {
                if ( false === strpos( (string) $hook, 'uniom-connect' ) ) {
                        return;
                }

                // Version each asset by its mtime: a bumped plugin version is
                // not enough to evict a stale cached stylesheet from browsers.
                $css_file = UNIOM_CONNECT_DIR . 'admin/css/uniom-admin.css';
                $js_file  = UNIOM_CONNECT_DIR . 'admin/js/uniom-admin.js';
                $css_ver  = file_exists( $css_file ) ? (string) filemtime( $css_file ) : UNIOM_CONNECT_VERSION;
                $js_ver   = file_exists( $js_file ) ? (string) filemtime( $js_file ) : UNIOM_CONNECT_VERSION;

                wp_enqueue_style(
                        'uniom-connect-admin',
                        UNIOM_CONNECT_URL . 'admin/css/uniom-admin.css',
                        array(),
                        $css_ver
                );

                // The verified-UI layer: overrides only, scoped to .uniom-wrap.
                // Loaded last so it can win against the base sheet without
                // !important.
                $ui_file = UNIOM_CONNECT_DIR . 'admin/css/uniom-ui.css';
                if ( file_exists( $ui_file ) ) {
                        wp_enqueue_style(
                                'uniom-connect-ui',
                                UNIOM_CONNECT_URL . 'admin/css/uniom-ui.css',
                                array( 'uniom-connect-admin' ),
                                (string) filemtime( $ui_file )
                        );
                }
                wp_enqueue_script(
                        'uniom-connect-admin',
                        UNIOM_CONNECT_URL . 'admin/js/uniom-admin.js',
                        array(),
                        $js_ver,
                        true
                );

                // Inbox message actions, links and rich text. Optional: the
                // inbox falls back to plain text and the legacy menu when the
                // files are missing.
                $act_css = UNIOM_CONNECT_DIR . 'admin/css/uniom-inbox-actions.css';
                $act_js  = UNIOM_CONNECT_DIR . 'admin/js/uniom-inbox-actions.js';
                if ( file_exists( $act_css ) ) {
                        wp_enqueue_style(
                                'uniom-connect-inbox-actions',
                                UNIOM_CONNECT_URL . 'admin/css/uniom-inbox-actions.css',
                                array( 'uniom-connect-admin' ),
                                (string) filemtime( $act_css )
                        );
                }
                if ( file_exists( $act_js ) ) {
                        wp_enqueue_script(
                                'uniom-connect-inbox-actions',
                                UNIOM_CONNECT_URL . 'admin/js/uniom-inbox-actions.js',
                                array( 'uniom-connect-admin' ),
                                (string) filemtime( $act_js ),
                                true
                        );
                }

                // Inbox media module (Task 3): attachments, voice, players. Off
                // when the setting or the filter says so — no files, no UI, no
                // errors; the core keeps its legacy single-file picker.
                $med_css = UNIOM_CONNECT_DIR . 'admin/css/uniom-inbox-media.css';
                $med_js  = UNIOM_CONNECT_DIR . 'admin/js/uniom-inbox-media.js';
                $media_on = class_exists( 'Uniom_Connect_Media' )
                        ? Uniom_Connect_Media::enabled()
                        : (bool) apply_filters( 'uniom_connect_inbox_media_enabled', (bool) Uniom_Connect_Settings::get( 'inbox_media_enabled', true ) );
                $media_on = $media_on && file_exists( $med_js );
                if ( $media_on && file_exists( $med_css ) ) {
                        wp_enqueue_style(
                                'uniom-connect-inbox-media',
                                UNIOM_CONNECT_URL . 'admin/css/uniom-inbox-media.css',
                                array( 'uniom-connect-admin' ),
                                (string) filemtime( $med_css )
                        );
                }
                if ( $media_on ) {
                        wp_enqueue_script(
                                'uniom-connect-inbox-media',
                                UNIOM_CONNECT_URL . 'admin/js/uniom-inbox-media.js',
                                array( 'uniom-connect-admin', 'uniom-connect-inbox-actions' ),
                                (string) filemtime( $med_js ),
                                true
                        );
                }

                // Composer module (Task 4): formatting, emoji, drafts, slash
                // commands, limits. Optional: without it the composer stays a
                // plain text box and the core send path is unchanged.
                $cmp_css = UNIOM_CONNECT_DIR . 'admin/css/uniom-inbox-composer.css';
                $cmp_js  = UNIOM_CONNECT_DIR . 'admin/js/uniom-inbox-composer.js';
                if ( file_exists( $cmp_css ) ) {
                        wp_enqueue_style(
                                'uniom-connect-inbox-composer',
                                UNIOM_CONNECT_URL . 'admin/css/uniom-inbox-composer.css',
                                array( 'uniom-connect-admin', 'uniom-connect-inbox-actions' ),
                                (string) filemtime( $cmp_css )
                        );
                }
                if ( file_exists( $cmp_js ) ) {
                        wp_enqueue_script(
                                'uniom-connect-inbox-composer',
                                UNIOM_CONNECT_URL . 'admin/js/uniom-inbox-composer.js',
                                array( 'uniom-connect-admin', 'uniom-connect-inbox-actions' ),
                                (string) filemtime( $cmp_js ),
                                true
                        );
                }

                wp_localize_script(
                        'uniom-connect-admin',
                        'UniomAdmin',
                        array(
                                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                                'nonce'   => wp_create_nonce( 'uniom_admin' ),
                                'connected' => Uniom_Connect_Settings::is_connected(),
                                'inboxMode' => Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ),
                                'showAccount' => (bool) Uniom_Connect_Settings::get( 'inbox_show_account', true ),
                                'siteOffset' => (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS,
                                'locale'    => str_replace( '_', '-', get_user_locale() ),
                                'quickReplies' => array_values( Uniom_Connect_Settings::quick_replies() ),
                                'logoUrl'   => self::brand_logo_url(),
                                'icons'     => self::platform_icons(),
                                // Chat picker: default sender + the accounts it can list.
                                'defaultCredential' => (int) Uniom_Connect_Settings::get_default_credential_id(),
                                'chatAccounts'      => self::chat_accounts(),
                                // Media module limits + policy (absent when the
                                // module is off: the script is not enqueued).
                                'media'     => $media_on && class_exists( 'Uniom_Connect_Media' )
                                        ? Uniom_Connect_Media::config()
                                        : array( 'enabled' => false ),
                                // Composer contract (Task 4). The limits and the
                                // parse-mode capability are decided server-side;
                                // the client only mirrors them for its UI.
                                'composer'  => array(
                                        'sendKey'         => in_array( Uniom_Connect_Settings::get( 'composer_send_key', 'enter' ), array( 'enter', 'ctrl-enter' ), true )
                                                ? (string) Uniom_Connect_Settings::get( 'composer_send_key', 'enter' )
                                                : 'enter',
                                        'maxChars'        => class_exists( 'Uniom_Connect_Inbox' ) ? Uniom_Connect_Inbox::text_limit() : 4096,
                                        'warnChars'       => class_exists( 'Uniom_Connect_Inbox' ) ? max( 1, Uniom_Connect_Inbox::text_limit() - 400 ) : 3600,
                                        'formatEnabled'   => 'HTML' === (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ),
                                        'formatPlatforms' => class_exists( 'Uniom_Connect_Inbox' ) ? Uniom_Connect_Inbox::format_platforms() : array(),
                                        'draftLimit'      => 40,
                                ),
                                'i18n'    => array(
                                        'sending'     => __( 'Sending…', 'uniom-connect' ),
                                        'saved'       => __( 'Saved', 'uniom-connect' ),
                                        'saving'      => __( 'Saving…', 'uniom-connect' ),
                                        'copied'      => __( 'Copied', 'uniom-connect' ),
                                        'failed'      => __( 'Request failed', 'uniom-connect' ),
                                        'confirmDel'  => __( 'Remove this item? This cannot be undone.', 'uniom-connect' ),
                                        'sentOk'      => __( 'Message delivered', 'uniom-connect' ),
                                        'searchChats' => __( 'Search chats…', 'uniom-connect' ),
                                        'noChats'     => __( 'No chats found', 'uniom-connect' ),
                                        'noAccess'    => __( 'No send access', 'uniom-connect' ),
                                        'chatTypePrivate' => __( 'Private', 'uniom-connect' ),
                                        'chatTypeGroup'   => __( 'Group', 'uniom-connect' ),
                                        'chatTypeChannel' => __( 'Channel', 'uniom-connect' ),
                                        'testSent'    => __( 'Test message sent — check your messenger', 'uniom-connect' ),
                                        'connected'   => __( 'connected', 'uniom-connect' ),
                                        'problem'     => __( 'problem', 'uniom-connect' ),
                                        'viaWebhook'  => __( 'Receiving via webhook', 'uniom-connect' ),
                                        'plan'        => __( 'Plan:', 'uniom-connect' ),
                                        'wallet'      => __( 'Wallet', 'uniom-connect' ),
                                        'account'     => __( 'Account', 'uniom-connect' ),
                                        'apiCalls'    => __( 'API calls', 'uniom-connect' ),
                                        'messages'    => __( 'Messages', 'uniom-connect' ),
                                        'sent'        => __( 'Sent', 'uniom-connect' ),
                                        'received'    => __( 'Received', 'uniom-connect' ),
                                        'softCap'     => __( 'soft cap', 'uniom-connect' ),
                                        'noLimit'     => __( 'no fixed limit', 'uniom-connect' ),
                                        'toman'       => __( 'Toman', 'uniom-connect' ),
                                        'loadingChats' => __( 'Loading chats…', 'uniom-connect' ),
                                        'noSendableChats' => __( 'No chats available to send to.', 'uniom-connect' ),
                                        'viaPlugin'   => __( 'Sent via Uniom Connect', 'uniom-connect' ),
                                        'statusSent'  => __( 'sent', 'uniom-connect' ),
                                        'noMessages'  => __( 'No messages yet.', 'uniom-connect' ),
                                        'btnRetry'    => __( 'Retry', 'uniom-connect' ),

                                        // Reports tab.
                                        'repTitle'       => __( 'Reports', 'uniom-connect' ),
                                        'repSent'        => __( 'Delivered', 'uniom-connect' ),
                                        'repFailed'      => __( 'Failed', 'uniom-connect' ),
                                        'repQueued'      => __( 'In queue', 'uniom-connect' ),
                                        'repCanceled'    => __( 'Canceled', 'uniom-connect' ),
                                        'repReceived'    => __( 'Received', 'uniom-connect' ),
                                        'repSuccess'     => __( 'Success rate', 'uniom-connect' ),
                                        'repTotal'       => __( 'Total', 'uniom-connect' ),
                                        'repRate'        => __( 'Rate', 'uniom-connect' ),
                                        'repNoData'      => __( 'No messages in this range.', 'uniom-connect' ),
                                        'repSrcSystem'   => __( 'System', 'uniom-connect' ),
                                        'repSrcManual'   => __( 'Manual', 'uniom-connect' ),
                                        'repSrcInbound'  => __( 'Incoming', 'uniom-connect' ),
                                        'repIncomingMsg' => __( 'Incoming message', 'uniom-connect' ),
                                        'repManualSend'  => __( 'Manual send', 'uniom-connect' ),
                                        'repOutgoing'    => __( 'outgoing', 'uniom-connect' ),
                                        'repIncoming'    => __( 'incoming', 'uniom-connect' ),
                                        'repColTime'     => __( 'Time', 'uniom-connect' ),
                                        'repColSource'   => __( 'Source', 'uniom-connect' ),
                                        'repColEvent'    => __( 'Event', 'uniom-connect' ),
                                        'repColAccount'  => __( 'Account', 'uniom-connect' ),
                                        'repColTo'       => __( 'Recipient', 'uniom-connect' ),
                                        'repColKind'     => __( 'Kind', 'uniom-connect' ),
                                        'repColStatus'   => __( 'Status', 'uniom-connect' ),
                                        'repColMessage'  => __( 'Message', 'uniom-connect' ),
                                        'repColActions'  => __( 'Actions', 'uniom-connect' ),
                                        'repAttempts'    => __( 'Attempts: %d', 'uniom-connect' ),
                                        'repCancel'      => __( 'Cancel', 'uniom-connect' ),
                                        'repOpenInbox'   => __( 'Open in Inbox', 'uniom-connect' ),
                                        'repConfirmCancel' => __( 'Cancel this queued message? It will not be sent.', 'uniom-connect' ),
                                        'repCanceledOk'  => __( 'Removed from the queue.', 'uniom-connect' ),
                                        'repRetriedOk'   => __( 'Queued for retry.', 'uniom-connect' ),
                                        'repRetryFail'   => __( 'This item cannot be retried.', 'uniom-connect' ),
                                        'repCancelFail'  => __( 'This item can no longer be canceled.', 'uniom-connect' ),
                                        'repKindText'    => __( 'Text', 'uniom-connect' ),
                                        'repKindPhoto'   => __( 'Photo', 'uniom-connect' ),
                                        'repKindVideo'   => __( 'Video', 'uniom-connect' ),
                                        'repKindDocument'=> __( 'Document', 'uniom-connect' ),
                                        'repKindAudio'   => __( 'Audio', 'uniom-connect' ),
                                        'repKindVoice'   => __( 'Voice', 'uniom-connect' ),
                                        'repKindSticker' => __( 'Sticker', 'uniom-connect' ),
                                        'repKindLocation'=> __( 'Location', 'uniom-connect' ),
                                        'repKindContact' => __( 'Contact', 'uniom-connect' ),
                                        'repKindOther'   => __( 'Other', 'uniom-connect' ),
                                        'repPrev'        => __( 'Previous', 'uniom-connect' ),
                                        'repNext'        => __( 'Next', 'uniom-connect' ),
                                        'repPage'        => __( 'Page %1$d of %2$d', 'uniom-connect' ),
                                        'replyPh'     => __( 'Write a reply…', 'uniom-connect' ),
                                        'btnSend'     => __( 'Send', 'uniom-connect' ),
                                        'conversations' => __( 'Conversations', 'uniom-connect' ),
                                        'noConv'        => __( 'No conversations yet. Customer replies will appear here.', 'uniom-connect' ),
                                        'noConvTitle'   => __( 'Select a conversation to read it and reply.', 'uniom-connect' ),
                                        'botToken'      => __( 'Bot token', 'uniom-connect' ),
                                        'linkBot'       => __( 'Link bot', 'uniom-connect' ),
                                        'sendCode'      => __( 'Send code', 'uniom-connect' ),
                                        'acctPhone'     => __( 'Account phone number', 'uniom-connect' ),
                                        'scanQr'        => __( 'Scan this QR in the messenger app:', 'uniom-connect' ),
                                        'iScanned'      => __( 'I scanned it — refresh', 'uniom-connect' ),
                                        'pairHint'      => __( 'Enter this pairing code in WhatsApp → Linked devices:', 'uniom-connect' ),
                                        'iEntered'      => __( 'I entered it — refresh', 'uniom-connect' ),
                                        'twoFa'         => __( 'Two-factor password', 'uniom-connect' ),
                                        'verifyPass'    => __( 'Verify password', 'uniom-connect' ),
                                        'verifyCode'    => __( 'Verify code', 'uniom-connect' ),
                                        'linkedSel'     => __( 'Linked! Selecting it…', 'uniom-connect' ),
                                        'keyReady'      => __( 'Key ready — continue to the last step.', 'uniom-connect' ),
                                        'acctNoKey'     => __( 'This account has no API key — replies are disabled.', 'uniom-connect' ),
                                        'typePrivate'   => __( 'Private', 'uniom-connect' ),
                                        'typeGroup'     => __( 'Groups', 'uniom-connect' ),
                                        'typeChannel'   => __( 'Channels', 'uniom-connect' ),
                                        'topicAll'      => __( 'All messages', 'uniom-connect' ),
                                        'topicGeneral'  => __( 'General', 'uniom-connect' ),
                                        'topicPrefix'   => __( 'Topic #', 'uniom-connect' ),
                                        'topicOne'      => __( '1 topic', 'uniom-connect' ),
                                        'topics'        => __( '%d topics', 'uniom-connect' ),
                                        'pickTopic'     => __( 'Pick a topic to reply.', 'uniom-connect' ),
                                        'directory'     => __( 'Contacts and chats', 'uniom-connect' ),
                                        'chatFallback'  => __( 'Chat', 'uniom-connect' ),
                                        'owned'         => __( 'You can post', 'uniom-connect' ),
                                        'newConv'       => __( 'New conversation', 'uniom-connect' ),
                                        'syncing'       => __( 'Syncing…', 'uniom-connect' ),
                                        'syncingMore'   => __( 'Syncing more…', 'uniom-connect' ),
                                        'syncingAll'    => __( 'Syncing every account — this can take a minute…', 'uniom-connect' ),
                                        'syncedAll'     => __( 'All accounts synced.', 'uniom-connect' ),
                                        'you'           => __( 'You', 'uniom-connect' ),
                                        'today'         => __( 'Today', 'uniom-connect' ),
                                        'yesterday'     => __( 'Yesterday', 'uniom-connect' ),
                                        'searchInChat'  => __( 'Search in chat', 'uniom-connect' ),
                                        'searchPh'      => __( 'Search in this chat…', 'uniom-connect' ),
                                        'noResults'     => __( 'No matches.', 'uniom-connect' ),
                                        'jumpLatest'    => __( 'Jump to latest', 'uniom-connect' ),
                                        'attach'        => __( 'Attach file', 'uniom-connect' ),
                                        'fileLabel'     => __( 'File', 'uniom-connect' ),
                                        'location'      => __( 'Location', 'uniom-connect' ),
                                        'contact'       => __( 'Contact', 'uniom-connect' ),
                                        'play'          => __( 'Play', 'uniom-connect' ),
                                        'replyToMid'    => __( 'Reply to', 'uniom-connect' ),
                                        'ctxReply'      => __( 'Reply', 'uniom-connect' ),
                                        'ctxCopy'       => __( 'Copy text', 'uniom-connect' ),
                                        'ctxEdit'       => __( 'Edit', 'uniom-connect' ),
                                        'ctxDelete'     => __( 'Delete', 'uniom-connect' ),
                                        'ctxForward'    => __( 'Forward', 'uniom-connect' ),
                                        'ctxPin'        => __( 'Pin', 'uniom-connect' ),
                                        'ctxUnpin'      => __( 'Unpin', 'uniom-connect' ),
                                        'unpin'         => __( 'Unpin', 'uniom-connect' ),
                                        'confirmDeleteMsg' => __( 'Delete this message for everyone?', 'uniom-connect' ),
                                        'forwardTo'     => __( 'Forward to…', 'uniom-connect' ),
                                        'forwarded'     => __( 'Forwarded.', 'uniom-connect' ),
                                        'noOtherChats'  => __( 'Open another chat of this account first, then try again.', 'uniom-connect' ),
                                        'save'          => __( 'Save', 'uniom-connect' ),
                                        'cancel'        => __( 'Cancel', 'uniom-connect' ),
                                        'edited'        => __( 'edited', 'uniom-connect' ),
                                        'close'         => __( 'Close', 'uniom-connect' ),
                                        'type'          => __( 'Type', 'uniom-connect' ),
                                        'chatId'        => __( 'Chat id', 'uniom-connect' ),
                                        'members'       => __( 'Members', 'uniom-connect' ),
                                        'bio'           => __( 'Bio', 'uniom-connect' ),
                                        'description'   => __( 'Description', 'uniom-connect' ),
                                        'pinnedMsg'     => __( 'Pinned message', 'uniom-connect' ),
                                        'editTextOnly'  => __( 'Only text messages can be edited here.', 'uniom-connect' ),
                                        'tickQueued'    => __( 'Sending…', 'uniom-connect' ),
                                        'tickSent'      => __( 'Sent', 'uniom-connect' ),
                                        'tickDelivered' => __( 'Delivered', 'uniom-connect' ),
                                        'tickRead'      => __( 'Read', 'uniom-connect' ),
                                        'tickFailed'    => __( 'Failed', 'uniom-connect' ),
                                        'sendFailed'    => __( 'Not sent', 'uniom-connect' ),
                                        'sendFailedHint' => __( 'This message could not be sent.', 'uniom-connect' ),
                                        'newerBelow'    => __( 'Newer messages are available', 'uniom-connect' ),
                                        'msgSent'       => __( 'Message sent', 'uniom-connect' ),
                                        'reconcileMismatch' => __( 'This message could not be matched to this conversation.', 'uniom-connect' ),
                                        'textRestored'  => __( 'Text restored to the composer.', 'uniom-connect' ),
                                        'actMenu'       => __( 'Message actions', 'uniom-connect' ),
                                        'actSomeone'    => __( 'Message', 'uniom-connect' ),
                                        'actSelect'     => __( 'Select', 'uniom-connect' ),
                                        'actSelectBar'  => __( 'Selected messages', 'uniom-connect' ),
                                        'actSelectedOne' => __( '1 selected', 'uniom-connect' ),
                                        'actSelected'   => __( '%d selected', 'uniom-connect' ),
                                        'actSelectEmpty' => __( 'Select at least one message', 'uniom-connect' ),
                                        'actExitSelect' => __( 'Exit selection', 'uniom-connect' ),
                                        'actCopyLink'   => __( 'Copy message link', 'uniom-connect' ),
                                        'actLinkCopied' => __( 'Message link copied to the clipboard', 'uniom-connect' ),
                                        'actCopyFailed' => __( 'Could not copy to the clipboard', 'uniom-connect' ),
                                        'actCopyUnavailable' => __( 'There is no text to copy', 'uniom-connect' ),
                                        'actEditUnavailable' => __( 'Only your own sent text messages can be edited', 'uniom-connect' ),
                                        'actPinUnavailable' => __( 'Pinning works in groups and channels only', 'uniom-connect' ),
                                        'actDeleteUnavailable' => __( 'This message cannot be deleted', 'uniom-connect' ),
                                        'actPending'    => __( 'Available once the message is sent', 'uniom-connect' ),
                                        'actEditing'    => __( 'Editing message', 'uniom-connect' ),
                                        'actEditingHint' => __( 'Enter saves, Esc cancels', 'uniom-connect' ),
                                        'actEditSaved'  => __( 'Message updated', 'uniom-connect' ),
                                        'actDeleteTitle' => __( 'Delete message', 'uniom-connect' ),
                                        'actDeleteEveryone' => __( 'Delete for everyone', 'uniom-connect' ),
                                        'actDeleteMe'   => __( 'Delete for me', 'uniom-connect' ),
                                        'actDeleteIncoming' => __( 'Remove this message from the conversation? It stays on the messenger for everyone else.', 'uniom-connect' ),
                                        'actRemoveHere' => __( 'Remove from this conversation', 'uniom-connect' ),
                                        'actDeleted'    => __( 'This message was deleted', 'uniom-connect' ),
                                        'actDeletedForAll' => __( 'Message deleted for everyone', 'uniom-connect' ),
                                        'actDeleteFail' => __( 'Could not delete the message', 'uniom-connect' ),
                                        'actBulkConfirm' => __( 'Delete %d messages? Your own messages are removed for everyone on the messenger; messages you received are only removed here.', 'uniom-connect' ),
                                        'actBulkConfirmOne' => __( 'Delete this message? Your own messages are removed for everyone on the messenger; messages you received are only removed here.', 'uniom-connect' ),
                                        'actBulkConfirmLocal' => __( 'Remove %d messages from this conversation? They stay on the messenger for everyone else.', 'uniom-connect' ),
                                        'actBulkConfirmLocalOne' => __( 'Remove this message from this conversation? It stays on the messenger for everyone else.', 'uniom-connect' ),
                                        'actBulkDone'   => __( '%d messages deleted', 'uniom-connect' ),
                                        'actBulkDoneOne' => __( '1 message deleted', 'uniom-connect' ),
                                        'actBulkPartial' => __( '%d of %d messages deleted', 'uniom-connect' ),
                                        'actConfirm'    => __( 'Are you sure?', 'uniom-connect' ),
                                        'actConfirmOk'  => __( 'Confirm', 'uniom-connect' ),
                                        'actReplying'   => __( 'Replying to %s', 'uniom-connect' ),
                                        'actQuoteJump'  => __( 'Go to the quoted message', 'uniom-connect' ),
                                        'actQuoteLoading' => __( 'Loading the quoted message…', 'uniom-connect' ),
                                        'actQuoteMissing' => __( 'The quoted message is not in this conversation', 'uniom-connect' ),
                                        'actPinned'     => __( 'Pinned', 'uniom-connect' ),
                                        'actUnpinned'   => __( 'Unpinned', 'uniom-connect' ),
                                        'actReactStrip' => __( 'React', 'uniom-connect' ),
                                        'actReactWith'  => __( 'React with %s', 'uniom-connect' ),
                                        'actReactToggle' => __( 'Toggle the %s reaction', 'uniom-connect' ),
                                        'actReactFail'  => __( 'The reaction did not go through', 'uniom-connect' ),
                                        'actReactUnsupported' => __( 'This platform does not support reactions', 'uniom-connect' ),
                                        'actForwardGo'  => __( 'Forward', 'uniom-connect' ),
                                        'actForwardPick' => __( 'Pick at least one chat', 'uniom-connect' ),
                                        'actForwardNone' => __( 'Pick at least one chat', 'uniom-connect' ),
                                        'actForwardComment' => __( 'Add a comment (sent as a separate message)', 'uniom-connect' ),
                                        'actForwardCommentHint' => __( 'The messenger cannot caption a forward, so the comment follows as its own message.', 'uniom-connect' ),
                                        'actForwardProgress' => __( 'Forwarding %d/%d…', 'uniom-connect' ),
                                        'actForwardDone' => __( 'Forwarded to %d chat(s)', 'uniom-connect' ),
                                        'actForwardFailed' => __( 'Could not forward to %s', 'uniom-connect' ),
                                        'actForwardCommentFail' => __( 'The comment was not sent', 'uniom-connect' ),
                                        'actForwardCommentNoTarget' => __( 'no chat accepted the forward', 'uniom-connect' ),
                                        'actRemoveTarget' => __( 'Remove', 'uniom-connect' ),
                                        'actMentionSearch' => __( 'Search for @%s', 'uniom-connect' ),
                                        'actHashtagSearch' => __( 'Search for #%s', 'uniom-connect' ),
                                        'actCommandInsert' => __( 'Insert /%s', 'uniom-connect' ),
                                        'actSpoilerHint' => __( 'Hidden spoiler, click to reveal', 'uniom-connect' ),
                                        'actCopyCode'   => __( 'Copy code', 'uniom-connect' ),
                                        'actCodeCopied' => __( 'Code copied', 'uniom-connect' ),
                                        'actCodeBlock'  => __( 'code', 'uniom-connect' ),

                                        // Inbox media module.
                                        'medTray'         => __( 'Files to send', 'uniom-connect' ),
                                        /* translators: %d: number of staged files */
                                        'medTrayCount'    => __( '%d file(s) ready', 'uniom-connect' ),
                                        'medRemove'       => __( 'Remove', 'uniom-connect' ),
                                        'medCaption'      => __( 'Add a caption…', 'uniom-connect' ),
                                        'medSendAsFile'   => __( 'Send as file', 'uniom-connect' ),
                                        'medSendFiles'    => __( 'Send', 'uniom-connect' ),
                                        'medPhoto'        => __( 'Photo', 'uniom-connect' ),
                                        'medVideo'        => __( 'Video', 'uniom-connect' ),
                                        'medAudio'        => __( 'Audio', 'uniom-connect' ),
                                        'medVoice'        => __( 'Voice', 'uniom-connect' ),
                                        'medSticker'      => __( 'Sticker', 'uniom-connect' ),
                                        'medEmptyFile'    => __( 'This file is empty.', 'uniom-connect' ),
                                        /* translators: %s: size limit */
                                        'medTooLarge'     => __( 'This file is larger than %s.', 'uniom-connect' ),
                                        /* translators: %s: server limit */
                                        'medServerCap'    => __( 'The server cannot receive files larger than %s.', 'uniom-connect' ),
                                        /* translators: %d: file count */
                                        'medBatchFull'    => __( 'You can send up to %d files at once.', 'uniom-connect' ),
                                        /* translators: %s: file name */
                                        'medUploading'    => __( 'Uploading %s…', 'uniom-connect' ),
                                        /* translators: %d: percent */
                                        'medUploadingPct' => __( 'Uploading %d%%', 'uniom-connect' ),
                                        'medCancelUpload' => __( 'Cancel upload', 'uniom-connect' ),
                                        'medCancelled'    => __( 'Upload cancelled', 'uniom-connect' ),
                                        'medTimeout'      => __( 'The upload timed out.', 'uniom-connect' ),
                                        'medNoMic'        => __( 'Microphone access is not available in this browser.', 'uniom-connect' ),
                                        'medMicDenied'    => __( 'Microphone access was refused.', 'uniom-connect' ),
                                        'medRecord'       => __( 'Record a voice message', 'uniom-connect' ),
                                        'medRecording'    => __( 'Recording', 'uniom-connect' ),
                                        'medRecHint'      => __( 'Tap the mic to send, or cancel', 'uniom-connect' ),
                                        'medCamera'       => __( 'Take a photo', 'uniom-connect' ),
                                        'medDropHere'     => __( 'Drop files to attach', 'uniom-connect' ),
                                        /* translators: %d: batch limit */
                                        'medDropHint'     => __( 'Photos, videos and documents — up to %d', 'uniom-connect' ),
                                        'medOpenImage'    => __( 'Open image', 'uniom-connect' ),
                                        'medPlayVideo'    => __( 'Play video', 'uniom-connect' ),
                                        'medUnavailable'  => __( 'Attachment unavailable', 'uniom-connect' ),
                                        'medSeek'         => __( 'Seek', 'uniom-connect' ),
                                        'medSpeed'        => __( 'Playback speed', 'uniom-connect' ),
                                        'medPause'        => __( 'Pause', 'uniom-connect' ),
                                        'medAudioFail'    => __( 'This audio could not be played.', 'uniom-connect' ),
                                        'medOpenFile'     => __( 'Open file', 'uniom-connect' ),
                                        'medDownload'     => __( 'Download', 'uniom-connect' ),
                                        'medAnimatedSticker' => __( 'Animated sticker', 'uniom-connect' ),
                                        'medTapToLoad'    => __( 'Tap to load', 'uniom-connect' ),
                                        'medLoad'         => __( 'Load this file', 'uniom-connect' ),
                                        'medBack10'       => __( 'Back 10 seconds', 'uniom-connect' ),
                                        'medFwd10'        => __( 'Forward 10 seconds', 'uniom-connect' ),
                                        'medPip'          => __( 'Picture in picture', 'uniom-connect' ),
                                        'medPipUnavailable' => __( 'Picture in picture is not available', 'uniom-connect' ),
                                        'medFullscreen'   => __( 'Fullscreen', 'uniom-connect' ),
                                        'medOpenNewTab'   => __( 'Open in a new tab', 'uniom-connect' ),
                                        'medPreviewUnavailable' => __( 'Preview is not available for this file type. Download it to view.', 'uniom-connect' ),
                                        'medPrev'         => __( 'Previous', 'uniom-connect' ),
                                        'medNext'         => __( 'Next', 'uniom-connect' ),
                                        'medLoading'      => __( 'Loading…', 'uniom-connect' ),

                                        // Inbox composer module (Task 4).
                                        'cmpFormat'       => __( 'Formatting', 'uniom-connect' ),
                                        'cmpBold'         => __( 'Bold', 'uniom-connect' ),
                                        'cmpItalic'       => __( 'Italic', 'uniom-connect' ),
                                        'cmpUnderline'    => __( 'Underline', 'uniom-connect' ),
                                        'cmpStrike'       => __( 'Strikethrough', 'uniom-connect' ),
                                        'cmpMono'         => __( 'Monospace', 'uniom-connect' ),
                                        'cmpSpoiler'      => __( 'Spoiler', 'uniom-connect' ),
                                        'cmpLink'         => __( 'Link', 'uniom-connect' ),
                                        'cmpClear'        => __( 'Clear formatting', 'uniom-connect' ),
                                        'cmpLinkTitle'    => __( 'Link address', 'uniom-connect' ),
                                        'cmpLinkApply'    => __( 'Apply link', 'uniom-connect' ),
                                        'cmpLinkInvalid'  => __( 'Enter a valid http(s), mailto or tel address.', 'uniom-connect' ),
                                        'cmpLinkSelect'   => __( 'Select the text to turn into a link.', 'uniom-connect' ),
                                        'cmpEmoji'        => __( 'Emoji', 'uniom-connect' ),
                                        'cmpEmojiSearch'  => __( 'Search emoji…', 'uniom-connect' ),
                                        'cmpEmojiEmpty'   => __( 'No emoji found', 'uniom-connect' ),
                                        'cmpEmojiRecent'  => __( 'Recent', 'uniom-connect' ),
                                        'cmpCatSmile'     => __( 'Smileys', 'uniom-connect' ),
                                        'cmpCatPeople'    => __( 'People', 'uniom-connect' ),
                                        'cmpCatNature'    => __( 'Animals and nature', 'uniom-connect' ),
                                        'cmpCatFood'      => __( 'Food and drink', 'uniom-connect' ),
                                        'cmpCatActivity'  => __( 'Activity', 'uniom-connect' ),
                                        'cmpCatTravel'    => __( 'Travel and places', 'uniom-connect' ),
                                        'cmpCatObjects'   => __( 'Objects', 'uniom-connect' ),
                                        'cmpCatSymbols'   => __( 'Symbols', 'uniom-connect' ),
                                        /* translators: %d: character limit */
                                        'cmpTooLong'      => __( 'This message is longer than %d characters — shorten it before sending.', 'uniom-connect' ),
                                        /* translators: %d: character limit */
                                        'cmpNearLimit'    => __( 'You are close to the %d character limit.', 'uniom-connect' ),
                                        'cmpFormatOff'    => __( 'Formatting is not available for this account — the message is sent as plain text.', 'uniom-connect' ),
                                        'cmpDraft'        => __( 'Draft:', 'uniom-connect' ),
                                        'cmpChars'        => __( '%1$d of %2$d characters', 'uniom-connect' ),
                                        'cmpSlashTitle'   => __( 'Commands', 'uniom-connect' ),
                                        'cmpSlashHint'    => __( 'Up/down to choose, Enter to insert, Esc to close', 'uniom-connect' ),
                                        'cmpCmdHi'        => __( 'Hello! How can I help you?', 'uniom-connect' ),
                                        'cmpCmdHiLabel'   => __( 'Greeting', 'uniom-connect' ),
                                        'cmpCmdThanks'    => __( 'Thank you!', 'uniom-connect' ),
                                        'cmpCmdThanksLabel' => __( 'Thanks', 'uniom-connect' ),
                                        'cmpCmdBye'       => __( 'Goodbye — talk to you soon!', 'uniom-connect' ),
                                        'cmpCmdByeLabel'  => __( 'Farewell', 'uniom-connect' ),
                                        'cmpCmdAddr'      => __( 'Please send us your full address.', 'uniom-connect' ),
                                        'cmpCmdAddrLabel' => __( 'Ask for the address', 'uniom-connect' ),
                                ),
                        )
                );
        }

        /**
         * Activation pointer / health notices.
         */
        public static function notices() {
                if ( ! current_user_can( self::CAPABILITY ) ) {
                        return;
                }

                if ( get_transient( 'unium_connect_just_activated' ) && ! Uniom_Connect_Settings::is_connected() ) {
                        echo '<div class="notice notice-success is-dismissible"><p>'
                                . '<strong>' . esc_html__( 'Uniom Connect is almost ready.', 'uniom-connect' ) . '</strong> '
                                . '<a href="' . esc_url( admin_url( 'admin.php?page=uniom-connect' ) ) . '">'
                                . esc_html__( 'Run the setup wizard', 'uniom-connect' ) . '</a>'
                                . '</p></div>';
                }

                $health = get_transient( 'unium_connect_health_notice' );
                if ( $health ) {
                        echo '<div class="notice notice-warning"><p>' . esc_html( $health ) . ' '
                                . '<a href="' . esc_url( admin_url( 'admin.php?page=uniom-connect&tab=reports' ) ) . '">'
                                . esc_html__( 'View reports', 'uniom-connect' ) . '</a></p></div>';
                }

                if ( Uniom_Connect_Settings::is_connected() && ! Uniom_Connect_Settings::has_account_access() ) {
                        echo '<div class="notice notice-info"><p>'
                                . esc_html__( 'Uniom Connect runs in limited mode (API key only). Connect with phone login to unlock account management, usage and billing widgets.', 'uniom-connect' )
                                . ' <a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=uniom-connect&tab=settings#uniom-accounts' ) ) . '">'
                                . esc_html__( 'Connect account', 'uniom-connect' ) . '</a></p></div>';
                }
        }

        /* ---------------------------------------------------------------------
         * Page router.
         * ------------------------------------------------------------------- */

        /**
         * Legacy tab keys mapped onto the five-tab IA.
         *
         * `accounts` became a section of Settings, `advanced` became Settings
         * itself, `logs` was already an alias of Reports and `dashboard` is
         * now called Overview.
         *
         * @return array<string,string>
         */
        public static function tab_aliases() {
                return array(
                        'dashboard' => 'overview',
                        'accounts'  => 'settings',
                        'advanced'  => 'settings',
                        'logs'      => 'reports',
                );
        }

        /**
         * Main page: wizard when not connected, tabs when connected.
         */
        public static function render_page() {
                if ( ! current_user_can( self::CAPABILITY ) ) {
                        wp_die( esc_html__( 'You do not have permission to access this page.', 'uniom-connect' ) );
                }

                $connected = Uniom_Connect_Settings::is_connected();
                $requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

                if ( ! $connected ) {
                        Uniom_Connect_Wizard::render_wizard();
                        return;
                }

                $aliases = self::tab_aliases();
                $tab     = isset( $aliases[ $requested ] ) ? $aliases[ $requested ] : $requested;

                $tabs = array(
                        'overview' => array( __( 'Dashboard', 'uniom-connect' ), 'dashboard' ),
                        'events'   => array( __( 'Notifications', 'uniom-connect' ), 'bell' ),
                        'inbox'    => array( __( 'Inbox', 'uniom-connect' ), 'inbox' ),
                        'reports'  => array( __( 'Reports', 'uniom-connect' ), 'chart' ),
                        'settings' => array( __( 'Settings', 'uniom-connect' ), 'settings' ),
                );
                $tabs = apply_filters( 'uniom_connect_admin_tabs', $tabs );

                // A filtered-out or unknown tab falls back to the first one
                // instead of rendering an empty content area.
                if ( ! isset( $tabs[ $tab ] ) ) {
                        $tab = 'overview';
                }

                /*
                 * Old links rewrite themselves to the canonical URL. A PHP
                 * redirect is impossible here: wp-admin has already printed
                 * its header by the time a menu callback runs, so headers are
                 * sent. location.replace() is safe from loops — the target URL
                 * uses a canonical tab key that no alias maps again.
                 */
                $canonical = '';
                if ( $requested !== $tab ) {
                        $canonical = admin_url( 'admin.php?page=uniom-connect&tab=' . $tab );
                        if ( 'accounts' === $requested ) {
                                $canonical .= '#uniom-accounts';
                        }
                }

                $unread = Uniom_Connect_Inbox::unread_count();
                ?>
                <?php if ( $canonical ) : ?>
                        <script>window.location.replace(<?php echo wp_json_encode( $canonical ); ?>);</script>
                <?php endif; ?>
                <div class="wrap uniom-wrap" dir="auto">
                        <header class="uniom-header">
                                <div class="uniom-brand">
                                        <img class="uniom-logo" src="<?php echo esc_url( self::brand_logo_url() ); ?>" alt="Uniom" width="46" height="46" />
                                        <div>
                                                <h1><?php esc_html_e( 'Uniom Connect', 'uniom-connect' ); ?></h1>
                                                <p class="uniom-tagline">
                                                        <span class="uniom-i18n-fa">یونیوم کانکت — پل اتصال وردپرس به پیام‌رسان‌ها</span>
                                                        <span class="uniom-i18n-en">Uniom Connect — WordPress ↔ your messengers</span>
                                                </p>
                                        </div>
                                </div>
                                <div class="uniom-header-actions">
                                        <?php self::render_sender_chip(); ?>
                                        <button type="button" class="button" id="uniom-refresh-connection" data-nonce="<?php echo esc_attr( wp_create_nonce( 'uniom_admin' ) ); ?>">
                                                <span class="dashicons dashicons-update" aria-hidden="true"></span> <?php esc_html_e( 'Refresh status', 'uniom-connect' ); ?>
                                        </button>
                                </div>
                        </header>

                        <nav class="nav-tab-wrapper uniom-tabs" role="tablist">
                                <?php foreach ( $tabs as $key => $tab_info ) : ?>
                                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=uniom-connect&tab=' . $key ) ); ?>"
                                                class="nav-tab <?php echo $tab === $key ? 'nav-tab-active' : ''; ?>" role="tab">
                                                <?php echo esc_html( $tab_info[0] ); ?>
                                                <?php if ( 'inbox' === $key && $unread ) : ?>
                                                        <span class="uniom-badge-unread"><?php echo esc_html( number_format_i18n( $unread ) ); ?></span>
                                                <?php endif; ?>
                                        </a>
                                <?php endforeach; ?>
                        </nav>

                        <div class="uniom-content">
                                <?php
                                switch ( $tab ) {
                                        case 'overview':
                                                self::render_dashboard();
                                                break;
                                        case 'events':
                                                self::render_events();
                                                break;
                                        case 'inbox':
                                                self::render_inbox();
                                                break;
                                        case 'reports':
                                                self::render_reports();
                                                break;
                                        case 'settings':
                                                self::render_settings();
                                                break;
                                        default:
                                                // Third-party tabs registered through the filter.
                                                self::render_dashboard();
                                }
                                ?>
                        </div>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Health, sender chip, small shared numbers.
         * ------------------------------------------------------------------- */

        /**
         * One health verdict for the whole plugin.
         *
         * Every surface that speaks about health (sender chip, overview
         * banner) calls this — there is no second opinion. Rule: the answer is
         * never "ok" while a send failed in the last 24 hours or an account
         * cannot deliver.
         *
         * @return array{0:string,1:string,2:string} [key (ok|issue|idle|off), label, detail]
         */
        public static function health_summary() {
                $views = Uniom_Connect_Accounts::views();
                $logs  = Uniom_Connect_Logger::stats_24h();

                if ( ! $views ) {
                        return array(
                                'off',
                                __( 'No account connected', 'uniom-connect' ),
                                __( 'Add a messenger account in Settings to start sending.', 'uniom-connect' ),
                        );
                }

                if ( $logs['failed'] > 0 ) {
                        return array(
                                'issue',
                                sprintf(
                                        /* translators: %d: number of failed sends */
                                        _n( '%d send failed in the last 24 hours', '%d sends failed in the last 24 hours', $logs['failed'], 'uniom-connect' ),
                                        $logs['failed']
                                ),
                                __( 'Reports lists the cause of each failure and lets you retry it.', 'uniom-connect' ),
                        );
                }

                $broken = self::broken_accounts();
                if ( $broken ) {
                        return array(
                                'issue',
                                sprintf(
                                        /* translators: %s: account name */
                                        __( '%s needs attention', 'uniom-connect' ),
                                        $broken[0]
                                ),
                                __( 'Messages from that account are not delivered until it reconnects.', 'uniom-connect' ),
                        );
                }

                if ( 0 === self::total_sent() ) {
                        return array(
                                'idle',
                                __( 'Ready to start', 'uniom-connect' ),
                                __( 'Nothing has been sent yet — turn on one notification.', 'uniom-connect' ),
                        );
                }

                return array(
                        'ok',
                        __( 'Everything is working', 'uniom-connect' ),
                        $logs['sent'] > 0
                                ? sprintf(
                                        /* translators: %d: number of delivered sends */
                                        _n( 'All %d send of the last 24 hours was delivered.', 'All %d sends of the last 24 hours were delivered.', $logs['sent'], 'uniom-connect' ),
                                        $logs['sent']
                                )
                                : __( 'No failures in the last 24 hours.', 'uniom-connect' ),
                );
        }

        /**
         * Labels of accounts that cannot deliver right now.
         *
         * @return string[]
         */
        private static function broken_accounts() {
                $broken = array();
                foreach ( Uniom_Connect_Accounts::views() as $view ) {
                        if ( empty( $view['is_active'] ) || ! empty( $view['needs_reauth'] ) || empty( $view['is_on'] ) ) {
                                $broken[] = $view['identity_name'] ? $view['identity_name'] : $view['platform_label'];
                        }
                }
                return $broken;
        }

        /**
         * Sends that ever reached a messenger (drives "has it ever worked?").
         *
         * @return int
         */
        private static function total_sent() {
                static $total = null;
                if ( null === $total ) {
                        global $wpdb;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $total = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Uniom_Connect_Logger::table() . " WHERE status = 'sent'" );
                }
                return $total;
        }

        /**
         * Event keys that are switched on.
         *
         * @return array<string,array> key => merged config.
         */
        private static function enabled_events() {
                $on = array();
                foreach ( Uniom_Connect_Settings::event_schema() as $key => $schema ) {
                        $config = Uniom_Connect_Settings::get_event( $key );
                        if ( ! empty( $config['enabled'] ) && ! empty( $config['mode'] ) && 'off' !== $config['mode'] ) {
                                $on[ $key ] = $config;
                        }
                }
                return $on;
        }

        /**
         * Status + time of the newest log row per event.
         *
         * @return array<string,array{status:string,created:string}>
         */
        private static function last_event_results() {
                static $map = null;
                if ( null !== $map ) {
                        return $map;
                }
                global $wpdb;
                $table = Uniom_Connect_Logger::table();
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results(
                        "SELECT l.event, l.status, l.created
                         FROM {$table} l
                         INNER JOIN ( SELECT event, MAX(id) AS mid FROM {$table} WHERE event <> '' GROUP BY event ) m
                                 ON m.mid = l.id",
                        ARRAY_A
                );
                $map = array();
                foreach ( (array) $rows as $row ) {
                        $map[ (string) $row['event'] ] = array(
                                'status'  => (string) $row['status'],
                                'created' => (string) $row['created'],
                        );
                }
                return $map;
        }

        /**
         * Delivered count per day for the last seven days (oldest first).
         *
         * One grouped query on the log's `created` index. Days without a row
         * are real zeros, never invented numbers.
         *
         * @return array{days:array<int,array{label:string,count:int}>,total:int}
         */
        private static function week_sent() {
                global $wpdb;
                $table = Uniom_Connect_Logger::table();
                $since = wp_date( 'Y-m-d 00:00:00', time() - 6 * DAY_IN_SECONDS );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results(
                        $wpdb->prepare(
                                "SELECT DATE(created) AS day, COUNT(*) AS sent FROM {$table} WHERE status = 'sent' AND created >= %s GROUP BY DATE(created)",
                                $since
                        ),
                        ARRAY_A
                );
                $by_day = array();
                foreach ( (array) $rows as $row ) {
                        $by_day[ (string) $row['day'] ] = (int) $row['sent'];
                }

                $days  = array();
                $total = 0;
                for ( $i = 6; $i >= 0; $i-- ) {
                        $ts    = time() - $i * DAY_IN_SECONDS;
                        $key   = wp_date( 'Y-m-d', $ts );
                        $count = isset( $by_day[ $key ] ) ? $by_day[ $key ] : 0;
                        $total += $count;
                        $days[] = array(
                                'label' => wp_date( 'D', $ts ),
                                'count' => $count,
                        );
                }
                return array(
                        'days'  => $days,
                        'total' => $total,
                );
        }

        /**
         * Default sending account view (falls back to the first account).
         *
         * @param array[]|null $views Optional pre-fetched views.
         * @return array|null
         */
        private static function default_account( $views = null ) {
                $views = null === $views ? Uniom_Connect_Accounts::views() : $views;
                if ( ! $views ) {
                        return null;
                }
                $default_id = (int) Uniom_Connect_Settings::get_default_credential_id();
                foreach ( $views as $view ) {
                        if ( (int) $view['id'] === $default_id ) {
                                return $view;
                        }
                }
                $first = reset( $views );
                return $first ? $first : null;
        }

        /**
         * Human label + handle for one account view.
         *
         * @param array $view Account view.
         * @return array{0:string,1:string} [name, handle]
         */
        private static function account_labels( $view ) {
                $name = ! empty( $view['identity_name'] ) ? $view['identity_name'] : $view['platform_label'];
                $handle = ! empty( $view['phone_masked'] ) ? $view['phone_masked'] : $view['platform_label'];
                return array( $name, $handle );
        }

        /**
         * "ایتا — DM" label of the default sending account, or '' when none.
         *
         * @return string
         */
        private static function default_sender_label() {
                $default = self::default_account();
                return $default ? Uniom_Connect_Accounts::sender_label( $default ) : '';
        }

        /**
         * Accounts the chat picker can list, for the admin JS.
         *
         * @return array[]
         */
        private static function chat_accounts() {
                $out = array();
                foreach ( Uniom_Connect_Accounts::senders() as $view ) {
                        $out[] = array(
                                'id'        => (int) $view['id'],
                                'platform'  => (string) $view['platform'],
                                'label'     => Uniom_Connect_Accounts::sender_label( $view ),
                                'handle'    => Uniom_Connect_Accounts::sender_handle( $view ),
                                'name'      => (string) $view['identity_name'],
                                'isDefault' => ! empty( $view['is_default'] ),
                        );
                }
                return $out;
        }

        /**
         * Status pill data for one account.
         *
         * @param array $view Account view.
         * @return array{0:string,1:string} [health key, label]
         */
        private static function account_health( $view ) {
                if ( ! empty( $view['needs_reauth'] ) ) {
                        return array( 'issue', __( 'Needs re-login', 'uniom-connect' ) );
                }
                if ( empty( $view['is_active'] ) || empty( $view['is_on'] ) ) {
                        return array( 'issue', __( 'Offline', 'uniom-connect' ) );
                }
                if ( empty( $view['has_key'] ) ) {
                        return array( 'idle', __( 'No inbox key', 'uniom-connect' ) );
                }
                return array( 'ok', __( 'Healthy', 'uniom-connect' ) );
        }

        /**
         * Sender chip + account popover in the page header.
         */
        private static function render_sender_chip() {
                $views   = Uniom_Connect_Accounts::views();
                $default = self::default_account( $views );
                $health  = self::health_summary();
                $settings_url = admin_url( 'admin.php?page=uniom-connect&tab=settings' );

                if ( $default ) {
                        list( $name, $handle ) = self::account_labels( $default );
                } else {
                        $name   = __( 'No account connected', 'uniom-connect' );
                        $handle = __( 'Settings → Accounts', 'uniom-connect' );
                }

                $broken = count( self::broken_accounts() );
                ?>
                <div class="uniom-sender-wrap">
                        <button type="button" class="uniom-sender" id="uniom-sender"
                                aria-haspopup="dialog" aria-expanded="false" aria-controls="uniom-sender-pop">
                                <span class="uniom-sender-main">
                                        <span class="uniom-sender-name"><?php echo esc_html( $name ); ?></span>
                                        <span class="uniom-sender-handle uniom-mono"><?php echo esc_html( $handle ); ?></span>
                                </span>
                                <span class="uniom-sender-state" data-health="<?php echo esc_attr( $health[0] ); ?>"><?php echo esc_html( $health[1] ); ?></span>
                        </button>

                        <div class="uniom-popover" id="uniom-sender-pop" role="dialog" aria-label="<?php esc_attr_e( 'Sending accounts', 'uniom-connect' ); ?>" hidden>
                                <div class="uniom-pop-head">
                                        <span>
                                                <?php
                                                echo esc_html(
                                                        sprintf(
                                                                /* translators: %d: number of linked accounts */
                                                                _n( '%d connected account', '%d connected accounts', count( $views ), 'uniom-connect' ),
                                                                count( $views )
                                                        )
                                                );
                                                ?>
                                        </span>
                                        <?php if ( $broken ) : ?>
                                                <span class="uniom-pop-warn">
                                                        <?php
                                                        echo esc_html(
                                                                sprintf(
                                                                        /* translators: %d: number of accounts needing attention */
                                                                        _n( '%d needs a check', '%d need a check', $broken, 'uniom-connect' ),
                                                                        $broken
                                                                )
                                                        );
                                                        ?>
                                                </span>
                                        <?php endif; ?>
                                </div>
                                <ul class="uniom-pop-list">
                                        <?php if ( ! $views ) : ?>
                                                <li class="uniom-pop-row"><?php esc_html_e( 'No account connected yet.', 'uniom-connect' ); ?></li>
                                        <?php endif; ?>
                                        <?php foreach ( $views as $view ) : ?>
                                                <?php
                                                list( $acc_name, $acc_handle ) = self::account_labels( $view );
                                                list( $acc_health, $acc_label ) = self::account_health( $view );
                                                ?>
                                                <li class="uniom-pop-row">
                                                        <span class="uniom-pop-acc">
                                                                <b><?php echo esc_html( $acc_name ); ?></b>
                                                                <span class="uniom-mono"><?php echo esc_html( $acc_handle ); ?></span>
                                                        </span>
                                                        <span class="uniom-pop-state" data-health="<?php echo esc_attr( $acc_health ); ?>"><?php echo esc_html( $acc_label ); ?></span>
                                                        <?php if ( ! empty( $view['is_default'] ) ) : ?>
                                                                <span class="uniom-tag"><?php esc_html_e( 'Default', 'uniom-connect' ); ?></span>
                                                        <?php else : ?>
                                                                <button type="button" class="button button-small" data-uniom-default="<?php echo esc_attr( (string) $view['id'] ); ?>">
                                                                        <?php esc_html_e( 'Make default', 'uniom-connect' ); ?>
                                                                </button>
                                                        <?php endif; ?>
                                                </li>
                                        <?php endforeach; ?>
                                </ul>
                                <div class="uniom-pop-foot">
                                        <a class="button button-small" href="<?php echo esc_url( $settings_url . '#uniom-accounts' ); ?>"><?php esc_html_e( 'Manage accounts', 'uniom-connect' ); ?></a>
                                        <a class="button button-small" href="<?php echo esc_url( $settings_url . '#uniom-add-account' ); ?>"><?php esc_html_e( 'Add account', 'uniom-connect' ); ?></a>
                                </div>
                        </div>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Overview (formerly "Dashboard").
         * ------------------------------------------------------------------- */

        /**
         * Overview tab.
         *
         * Layout follows the verified design: one banner carrying health and
         * the single next action, the first-run checklist, four KPIs, then the
         * two columns (today's numbers + the notifications that are on). The
         * connection, usage and test cards of the old dashboard live on below
         * them, unchanged.
         */
        private static function render_overview() {
                $stats = self::overview_stats();
                $queue = Uniom_Connect_Queue::counts();
                $views = Uniom_Connect_Accounts::views();
                ?>
                <div class="uniom-ui-page">
                        <div class="uniom-ui-pagehead">
                                <h2 class="uniom-ui-pagehead-title"><?php esc_html_e( 'Overview', 'uniom-connect' ); ?></h2>
                                <p class="uniom-ui-pagehead-sub"><?php esc_html_e( 'Delivery health, the next step and today’s numbers.', 'uniom-connect' ); ?></p>
                        </div>

                        <?php self::overview_banner(); ?>
                        <?php self::overview_checklist( $views ); ?>
                        <?php self::overview_kpis( $stats, $queue, $views ); ?>

                        <div class="uniom-ui-cols">
                                <?php self::overview_today( $stats ); ?>
                                <?php self::overview_active_events(); ?>
                        </div>

                        <?php self::overview_test(); ?>
                        <?php self::overview_connection(); ?>
                </div>
                <?php
        }

        /**
         * The numbers behind the KPI strip and the "today" column.
         *
         * They come from the Reports query (the same union the Reports tab
         * counts) so the two screens can never disagree; when the Reports
         * class is absent the log counters are used instead.
         *
         * @return array{sent:int,failed:int,queued:int,received:int,by_event:array,source:string}
         */
        private static function overview_stats() {
                $stats = array(
                        'sent'     => 0,
                        'failed'   => 0,
                        'queued'   => 0,
                        'received' => 0,
                        'by_event' => array(),
                        'source'   => 'log',
                );

                if ( class_exists( 'Uniom_Connect_Reports' ) ) {
                        $summary = Uniom_Connect_Reports::summary( Uniom_Connect_Reports::normalize( array( 'days' => 1 ) ) );
                        $stats['sent']     = (int) $summary['sent'];
                        $stats['failed']   = (int) $summary['failed'];
                        $stats['queued']   = (int) $summary['queued'];
                        $stats['received'] = (int) $summary['received'];
                        $stats['by_event'] = (array) $summary['by_event'];
                        $stats['source']   = 'reports';
                        return $stats;
                }

                $logs            = Uniom_Connect_Logger::stats_24h();
                $queue           = Uniom_Connect_Queue::counts();
                $stats['sent']   = (int) $logs['sent'];
                $stats['failed'] = (int) $logs['failed'];
                $stats['queued'] = (int) $queue['pending'];
                return $stats;
        }

        /**
         * Dashboard tab (the pre-five-tab dashboard, restored verbatim).
         *
         * The redesigned overview composition stays in render_overview() and
         * its overview_* helpers above; the tab itself shows the old cards.
         */
        private static function render_dashboard() {
                $queue    = Uniom_Connect_Queue::counts();
                $logs     = Uniom_Connect_Logger::stats_24h();
                $me       = Uniom_Connect_Settings::get( 'bot_identity' );
                $platform = Uniom_Connect_Settings::get( 'credential_platform' );
                $sender_line = self::default_sender_label();
                ?>
                <div class="uniom-grid">
                        <section class="uniom-card uniom-card-connection">
                                <h2><?php esc_html_e( 'Connection', 'uniom-connect' ); ?></h2>
                                <div id="uniom-connection-body" class="uniom-card-body">
                                        <p class="uniom-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Checking…', 'uniom-connect' ); ?></p>
                                </div>
                                <div class="uniom-kv">
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Messenger account', 'uniom-connect' ); ?></span>
                                                <strong id="uniom-kv-platform"><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $platform ) ); ?></strong>
                                        </div>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Identity', 'uniom-connect' ); ?></span>
                                                <strong id="uniom-kv-identity"><?php echo esc_html( $me ? $me : '—' ); ?></strong>
                                        </div>
                                        <?php if ( Uniom_Connect_Settings::get( 'account_phone' ) ) : ?>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Uniom account', 'uniom-connect' ); ?></span>
                                                <strong><?php echo esc_html( Uniom_Connect_Api::short_phone( (string) Uniom_Connect_Settings::get( 'account_phone' ) ) ); ?></strong>
                                        </div>
                                        <?php endif; ?>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Connected since', 'uniom-connect' ); ?></span>
                                                <strong><?php echo esc_html( Uniom_Connect_Settings::get( 'connected_at' ) ?: '—' ); ?></strong>
                                        </div>
                                </div>
                        </section>

                        <section class="uniom-card uniom-card-usage" id="uniom-usage-card">
                                <h2><?php esc_html_e( 'Usage & billing', 'uniom-connect' ); ?></h2>
                                <?php if ( $sender_line ) : ?>
                                        <p class="uniom-muted uniom-sender-line" data-usage-sender>
                                                <?php
                                                echo esc_html(
                                                        sprintf(
                                                                /* translators: %s: label of the default sending account (messenger — account) */
                                                                __( 'Sending from %s', 'uniom-connect' ),
                                                                $sender_line
                                                        )
                                                );
                                                ?>
                                        </p>
                                <?php endif; ?>
                                <div class="uniom-card-body">
                                        <?php if ( Uniom_Connect_Settings::has_account_access() ) : ?>
                                                <p class="uniom-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Loading from Uniom…', 'uniom-connect' ); ?></p>
                                        <?php else : ?>
                                                <p class="uniom-muted">
                                                        <?php esc_html_e( 'Connect your Uniom account with phone login to see plan limits, monthly usage and wallet balance here.', 'uniom-connect' ); ?>
                                                </p>
                                        <?php endif; ?>
                                </div>
                        </section>

                        <section class="uniom-card">
                                <h2><?php esc_html_e( 'Today', 'uniom-connect' ); ?></h2>
                                <div class="uniom-stats">
                                        <div class="uniom-stat">
                                                <b class="uniom-stat-ok"><?php echo esc_html( number_format_i18n( $queue['done_today'] ) ); ?></b>
                                                <span><?php esc_html_e( 'Delivered', 'uniom-connect' ); ?></span>
                                        </div>
                                        <div class="uniom-stat">
                                                <b><?php echo esc_html( number_format_i18n( $queue['pending'] ) ); ?></b>
                                                <span><?php esc_html_e( 'In queue', 'uniom-connect' ); ?></span>
                                        </div>
                                        <div class="uniom-stat">
                                                <b class="<?php echo $queue['failed'] ? 'uniom-stat-bad' : 'uniom-stat-ok'; ?>"><?php echo esc_html( number_format_i18n( $queue['failed'] ) ); ?></b>
                                                <span><?php esc_html_e( 'Failed', 'uniom-connect' ); ?></span>
                                        </div>
                                        <div class="uniom-stat">
                                                <b class="<?php echo $logs['failed'] ? 'uniom-stat-warn' : 'uniom-stat-ok'; ?>"><?php echo esc_html( number_format_i18n( $logs['failed'] ) ); ?></b>
                                                <span><?php esc_html_e( '24h errors', 'uniom-connect' ); ?></span>
                                        </div>
                                </div>
                        </section>

                        <section class="uniom-card uniom-card-test">
                                <h2><?php esc_html_e( 'Send a test message', 'uniom-connect' ); ?></h2>
                                <?php if ( $sender_line ) : ?>
                                        <p class="uniom-muted uniom-sender-line" data-test-sender>
                                                <?php
                                                echo esc_html(
                                                        sprintf(
                                                                /* translators: %s: label of the default sending account (messenger — account) */
                                                                __( 'This message is sent from the default account: %s', 'uniom-connect' ),
                                                                $sender_line
                                                        )
                                                );
                                                ?>
                                        </p>
                                <?php endif; ?>
                                <p class="uniom-muted"><?php esc_html_e( 'Verify the pipeline end-to-end: your message goes through the queue exactly like an order notification.', 'uniom-connect' ); ?></p>
                                <div class="uniom-test-form">
                                        <select id="uniom-test-chat" class="uniom-select" disabled>
                                                <option><?php esc_html_e( 'Loading chats…', 'uniom-connect' ); ?></option>
                                        </select>
                                        <button type="button" class="button button-primary" id="uniom-test-send"><?php esc_html_e( 'Send test', 'uniom-connect' ); ?></button>
                                </div>
                                <div class="uniom-inline-result" id="uniom-test-result" aria-live="polite"></div>
                        </section>
                </div>
                <?php
        }

        /**
         * Banner: health + the one next action, priority failure → account →
         * no notification on → never sent → nothing to do.
         */
        private static function overview_banner() {
                $health = self::health_summary();
                $next   = self::next_action();

                $icons = array(
                        'ok'    => '✓',
                        'issue' => '!',
                        'idle'  => '→',
                        'off'   => '·',
                );
                $icon  = isset( $icons[ $health[0] ] ) ? $icons[ $health[0] ] : '·';
                ?>
                <section class="uniom-ui-banner" data-h="<?php echo esc_attr( $health[0] ); ?>" role="status">
                        <span class="uniom-ui-banner-ic" aria-hidden="true"><?php echo esc_html( $icon ); ?></span>
                        <div class="uniom-ui-banner-copy">
                                <p class="uniom-ui-banner-title"><?php echo esc_html( $health[1] ); ?></p>
                                <p class="uniom-ui-banner-text"><?php echo esc_html( $health[2] ); ?></p>
                        </div>
                        <?php if ( $next ) : ?>
                                <div class="uniom-ui-banner-act">
                                        <a class="button button-primary" href="<?php echo esc_url( $next['url'] ); ?>"><?php echo esc_html( $next['label'] ); ?></a>
                                </div>
                        <?php endif; ?>
                </section>
                <?php
        }

        /**
         * The single next action, resolved server-side.
         *
         * @return array{label:string,url:string}|null
         */
        private static function next_action() {
                $settings_url = admin_url( 'admin.php?page=uniom-connect&tab=settings' );

                if ( Uniom_Connect_Logger::stats_24h()['failed'] > 0 ) {
                        return array(
                                'label' => __( 'See the failures', 'uniom-connect' ),
                                'url'   => admin_url( 'admin.php?page=uniom-connect&tab=reports' ),
                        );
                }

                if ( ! Uniom_Connect_Accounts::views() || self::broken_accounts() ) {
                        return array(
                                'label' => __( 'Manage accounts', 'uniom-connect' ),
                                'url'   => $settings_url . '#uniom-accounts',
                        );
                }

                if ( ! self::enabled_events() ) {
                        return array(
                                'label' => __( 'Turn on a notification', 'uniom-connect' ),
                                'url'   => admin_url( 'admin.php?page=uniom-connect&tab=events' ),
                        );
                }

                if ( 0 === self::total_sent() ) {
                        return array(
                                'label' => __( 'Send a test message', 'uniom-connect' ),
                                'url'   => '#uniom-test',
                        );
                }

                return null;
        }

        /**
         * First-run checklist. Only while nothing was ever delivered.
         *
         * @param array   $logs  Logger stats.
         * @param array[] $views Account views.
         */
        private static function overview_checklist( $views ) {
                if ( self::total_sent() > 0 ) {
                        return;
                }

                $has_destination = ! empty( Uniom_Connect_Settings::get( 'admin_chats', array() ) )
                        || '' !== (string) Uniom_Connect_Settings::get( 'default_channel', '' );
                $has_event       = (bool) self::enabled_events();

                $items = array(
                        array( (bool) $views, __( 'A messenger account is connected', 'uniom-connect' ), admin_url( 'admin.php?page=uniom-connect&tab=settings#uniom-accounts' ) ),
                        array( $has_destination, __( 'A destination chat is chosen', 'uniom-connect' ), admin_url( 'admin.php?page=uniom-connect&tab=settings#uniom-messages' ) ),
                        array( $has_event, __( 'At least one notification is on', 'uniom-connect' ), admin_url( 'admin.php?page=uniom-connect&tab=events' ) ),
                        array( false, __( 'Send a test message', 'uniom-connect' ), '#uniom-test' ),
                );

                $done = 0;
                foreach ( $items as $item ) {
                        if ( $item[0] ) {
                                $done++;
                        }
                }
                ?>
                <section class="uniom-ui-card">
                        <div class="uniom-ui-card-head">
                                <h3><?php esc_html_e( 'Getting started', 'uniom-connect' ); ?></h3>
                                <span class="uniom-ui-hint">
                                        <?php
                                        echo esc_html(
                                                sprintf(
                                                        /* translators: 1: completed steps, 2: total steps */
                                                        __( '%1$d of %2$d done', 'uniom-connect' ),
                                                        number_format_i18n( $done ),
                                                        number_format_i18n( count( $items ) )
                                                )
                                        );
                                        ?>
                                </span>
                        </div>
                        <ul class="uniom-ui-chk">
                                <?php foreach ( $items as $item ) : ?>
                                        <li class="<?php echo $item[0] ? 'is-done' : ''; ?>">
                                                <span class="uniom-ui-chk-box" aria-hidden="true"><?php echo $item[0] ? '✓' : ''; ?></span>
                                                <a href="<?php echo esc_url( $item[2] ); ?>"><?php echo esc_html( $item[1] ); ?></a>
                                        </li>
                                <?php endforeach; ?>
                        </ul>
                </section>
                <?php
        }

        /**
         * Four KPIs: today's delivered, failed, queued and the account count.
         *
         * @param array   $stats Delivered/failed/queued for the last 24 hours.
         * @param array   $queue Queue counts.
         * @param array[] $views Account views.
         */
        private static function overview_kpis( $stats, $queue, $views ) {
                $accounts = count( $views );
                $default  = self::default_account( $views );
                $sender   = $default ? Uniom_Connect_Accounts::sender_label( $default ) : '—';
                ?>
                <div class="uniom-ui-kpis">
                        <div class="uniom-ui-kpi">
                                <div class="uniom-ui-kpi-label"><?php esc_html_e( 'Delivered (24h)', 'uniom-connect' ); ?></div>
                                <div class="uniom-ui-kpi-value"><?php echo esc_html( number_format_i18n( $stats['sent'] ) ); ?></div>
                                <div class="uniom-ui-kpi-foot"><?php esc_html_e( 'Delivered to a messenger', 'uniom-connect' ); ?></div>
                        </div>
                        <div class="uniom-ui-kpi" data-tone="<?php echo $stats['failed'] ? 'bad' : 'ok'; ?>">
                                <div class="uniom-ui-kpi-label"><?php esc_html_e( 'Failed (24h)', 'uniom-connect' ); ?></div>
                                <div class="uniom-ui-kpi-value"><?php echo esc_html( number_format_i18n( $stats['failed'] ) ); ?></div>
                                <div class="uniom-ui-kpi-foot"><?php echo $stats['failed'] ? esc_html__( 'See the cause in Reports', 'uniom-connect' ) : esc_html__( 'No errors', 'uniom-connect' ); ?></div>
                        </div>
                        <div class="uniom-ui-kpi" data-tone="<?php echo $queue['pending'] ? 'warn' : ''; ?>">
                                <div class="uniom-ui-kpi-label"><?php esc_html_e( 'In queue', 'uniom-connect' ); ?></div>
                                <div class="uniom-ui-kpi-value"><?php echo esc_html( number_format_i18n( $queue['pending'] ) ); ?></div>
                                <div class="uniom-ui-kpi-foot"><?php echo $queue['pending'] ? esc_html__( 'Waiting to be sent', 'uniom-connect' ) : esc_html__( 'Nothing waiting', 'uniom-connect' ); ?></div>
                        </div>
                        <div class="uniom-ui-kpi">
                                <div class="uniom-ui-kpi-label"><?php esc_html_e( 'Accounts', 'uniom-connect' ); ?></div>
                                <div class="uniom-ui-kpi-value"><?php echo esc_html( number_format_i18n( $accounts ) ); ?></div>
                                <div class="uniom-ui-kpi-foot">
                                        <?php
                                        echo esc_html(
                                                sprintf(
                                                        /* translators: %s: label of the default sending account */
                                                        __( 'Sending from %s', 'uniom-connect' ),
                                                        $sender
                                                )
                                        );
                                        ?>
                                </div>
                        </div>
                </div>
                <?php
        }

        /**
         * Left column: today's per-event numbers (reused from Reports) and the
         * seven-day delivered strip.
         *
         * @param array $stats Numbers already computed for the KPI strip.
         */
        private static function overview_today( $stats ) {
                $by_event = isset( $stats['by_event'] ) ? (array) $stats['by_event'] : array();
                $week    = self::week_sent();
                $max     = 0;
                foreach ( $week['days'] as $day ) {
                        $max = max( $max, $day['count'] );
                }
                $max = max( 1, $max );
                ?>
                <section class="uniom-ui-card">
                        <div class="uniom-ui-card-head">
                                <h3><?php esc_html_e( 'Today', 'uniom-connect' ); ?></h3>
                                <span class="uniom-ui-hint"><?php esc_html_e( 'Last 24 hours', 'uniom-connect' ); ?></span>
                        </div>
                        <?php if ( empty( $by_event ) ) : ?>
                                <p class="uniom-ui-empty"><?php esc_html_e( 'No notification was sent in the last 24 hours.', 'uniom-connect' ); ?></p>
                        <?php else : ?>
                                <table class="uniom-ui-table">
                                        <thead>
                                                <tr>
                                                        <th scope="col"><?php esc_html_e( 'Notification', 'uniom-connect' ); ?></th>
                                                        <th scope="col" class="uniom-ui-num"><?php esc_html_e( 'Delivered', 'uniom-connect' ); ?></th>
                                                        <th scope="col" class="uniom-ui-num"><?php esc_html_e( 'Failed', 'uniom-connect' ); ?></th>
                                                </tr>
                                        </thead>
                                        <tbody>
                                                <?php foreach ( array_slice( $by_event, 0, 5 ) as $row ) : ?>
                                                        <tr>
                                                                <td class="uniom-ui-row-title"><?php echo esc_html( $row['label'] ); ?></td>
                                                                <td class="uniom-ui-num"><?php echo esc_html( number_format_i18n( $row['sent'] ) ); ?></td>
                                                                <td class="uniom-ui-num <?php echo $row['failed'] ? 'is-bad' : ''; ?>"><?php echo esc_html( number_format_i18n( $row['failed'] ) ); ?></td>
                                                        </tr>
                                                <?php endforeach; ?>
                                        </tbody>
                                </table>
                        <?php endif; ?>

                        <div class="uniom-ui-week">
                                <div class="uniom-ui-week-head">
                                        <span><?php esc_html_e( 'Last 7 days', 'uniom-connect' ); ?></span>
                                        <span class="uniom-ui-hint">
                                                <?php
                                                echo esc_html(
                                                        sprintf(
                                                                /* translators: %s: number of delivered messages */
                                                                __( '%s delivered', 'uniom-connect' ),
                                                                number_format_i18n( $week['total'] )
                                                        )
                                                );
                                                ?>
                                        </span>
                                </div>
                                <div class="uniom-ui-bars" role="img" aria-label="<?php esc_attr_e( 'Delivered messages per day, last seven days', 'uniom-connect' ); ?>">
                                        <?php if ( $week['total'] > 0 ) : ?>
                                                <?php foreach ( $week['days'] as $day ) : ?>
                                                        <?php $pct = (int) round( ( $day['count'] / $max ) * 100 ); ?>
                                                        <span class="uniom-ui-bar<?php echo $day['count'] === $max && $day['count'] > 0 ? ' is-peak' : ''; ?>" style="--h:<?php echo esc_attr( (string) max( 3, $pct ) ); ?>%">
                                                                <i aria-hidden="true"></i>
                                                                <?php if ( $day['count'] > 0 ) : ?>
                                                                        <em><?php echo esc_html( number_format_i18n( $day['count'] ) ); ?></em>
                                                                <?php endif; ?>
                                                                <small><?php echo esc_html( $day['label'] ); ?></small>
                                                        </span>
                                                <?php endforeach; ?>
                                        <?php else : ?>
                                                <p class="uniom-ui-week-empty"><?php esc_html_e( 'Nothing has been delivered in the last seven days yet.', 'uniom-connect' ); ?></p>
                                        <?php endif; ?>
                                </div>
                        </div>
                </section>
                <?php
        }

        /**
         * Right column: the notifications that are on, with their destination
         * and the newest result for each one.
         */
        private static function overview_active_events() {
                $schema  = Uniom_Connect_Settings::event_schema();
                $on      = self::enabled_events();
                $last    = self::last_event_results();
                $modes   = array(
                        'channel' => __( 'Team chats', 'uniom-connect' ),
                        'private' => __( 'Customer chat', 'uniom-connect' ),
                        'both'    => __( 'Team + customer', 'uniom-connect' ),
                );
                $status_labels = array(
                        'sent'     => __( 'Delivered', 'uniom-connect' ),
                        'failed'   => __( 'Failed', 'uniom-connect' ),
                        'retrying' => __( 'Retrying', 'uniom-connect' ),
                        'queued'   => __( 'In queue', 'uniom-connect' ),
                        'canceled' => __( 'Canceled', 'uniom-connect' ),
                );
                ?>
                <section class="uniom-ui-card">
                        <div class="uniom-ui-card-head">
                                <h3><?php esc_html_e( 'Notifications that are on', 'uniom-connect' ); ?></h3>
                                <span class="uniom-ui-hint">
                                        <?php
                                        echo esc_html(
                                                sprintf(
                                                        /* translators: 1: enabled notifications, 2: all notifications */
                                                        __( '%1$s of %2$s', 'uniom-connect' ),
                                                        number_format_i18n( count( $on ) ),
                                                        number_format_i18n( count( $schema ) )
                                                )
                                        );
                                        ?>
                                </span>
                                <a class="uniom-ui-link" href="<?php echo esc_url( admin_url( 'admin.php?page=uniom-connect&tab=events' ) ); ?>"><?php esc_html_e( 'All', 'uniom-connect' ); ?></a>
                        </div>

                        <?php if ( ! $on ) : ?>
                                <div class="uniom-ui-empty">
                                        <b><?php esc_html_e( 'Nothing is on yet', 'uniom-connect' ); ?></b>
                                        <p><?php esc_html_e( 'Turn on an event and its message goes out automatically.', 'uniom-connect' ); ?></p>
                                        <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=uniom-connect&tab=events' ) ); ?>"><?php esc_html_e( 'Open notifications', 'uniom-connect' ); ?></a>
                                </div>
                        <?php else : ?>
                                <table class="uniom-ui-table uniom-ui-table-rows">
                                        <thead>
                                                <tr>
                                                        <th scope="col"><?php esc_html_e( 'Event', 'uniom-connect' ); ?></th>
                                                        <th scope="col"><?php esc_html_e( 'Destination', 'uniom-connect' ); ?></th>
                                                        <th scope="col"><?php esc_html_e( 'Last result', 'uniom-connect' ); ?></th>
                                                </tr>
                                        </thead>
                                        <tbody>
                                                <?php foreach ( array_slice( $on, 0, 5, true ) as $key => $config ) : ?>
                                                        <?php
                                                        $label    = isset( $schema[ $key ]['label'] ) ? $schema[ $key ]['label'] : $key;
                                                        $mode     = isset( $modes[ $config['mode'] ] ) ? $modes[ $config['mode'] ] : $config['mode'];
                                                        $targets  = isset( $config['chats'] ) ? (array) $config['chats'] : array();
                                                        $dest     = $targets
                                                                ? sprintf(
                                                                        /* translators: 1: delivery mode, 2: number of destinations */
                                                                        _n( '%1$s · %2$d chat', '%1$s · %2$d chats', count( $targets ), 'uniom-connect' ),
                                                                        $mode,
                                                                        count( $targets )
                                                                )
                                                                : sprintf(
                                                                        /* translators: %s: delivery mode */
                                                                        __( '%s · default chats', 'uniom-connect' ),
                                                                        $mode
                                                                );
                                                        $result   = isset( $last[ $key ] ) ? $last[ $key ] : null;
                                                        ?>
                                                        <tr>
                                                                <td class="uniom-ui-row-title"><?php echo esc_html( $label ); ?></td>
                                                                <td class="uniom-ui-muted"><?php echo esc_html( $dest ); ?></td>
                                                                <td>
                                                                        <?php if ( ! $result ) : ?>
                                                                                <span class="uniom-ui-st" data-tone="off"><?php esc_html_e( 'Not sent yet', 'uniom-connect' ); ?></span>
                                                                        <?php else : ?>
                                                                                <?php
                                                                                $state = (string) $result['status'];
                                                                                $tone  = 'ok';
                                                                                if ( in_array( $state, array( 'failed', 'retrying' ), true ) ) {
                                                                                        $tone = 'bad';
                                                                                } elseif ( in_array( $state, array( 'queued', 'canceled' ), true ) ) {
                                                                                        $tone = 'off';
                                                                                }
                                                                                ?>
                                                                                <span class="uniom-ui-st" data-tone="<?php echo esc_attr( $tone ); ?>">
                                                                                        <?php echo esc_html( isset( $status_labels[ $state ] ) ? $status_labels[ $state ] : $state ); ?>
                                                                                </span>
                                                                                <span class="uniom-ui-muted uniom-ui-when">
                                                                                        <?php
                                                                                        echo esc_html(
                                                                                                sprintf(
                                                                                                        /* translators: %s: human time difference, e.g. "2 hours" */
                                                                                                        __( '%s ago', 'uniom-connect' ),
                                                                                                        human_time_diff( strtotime( $result['created'] ) )
                                                                                                )
                                                                                        );
                                                                                        ?>
                                                                                </span>
                                                                        <?php endif; ?>
                                                                </td>
                                                        </tr>
                                                <?php endforeach; ?>
                                        </tbody>
                                </table>
                        <?php endif; ?>
                </section>
                <?php
        }

        /**
         * Test-message card (unchanged behaviour, moved under the KPIs).
         */
        private static function overview_test() {
                $sender_line = self::default_sender_label();
                ?>
                <section class="uniom-card uniom-card-test" id="uniom-test">
                        <h2><?php esc_html_e( 'Send a test message', 'uniom-connect' ); ?></h2>
                        <?php if ( $sender_line ) : ?>
                                <p class="uniom-muted uniom-sender-line" data-test-sender>
                                        <?php
                                        echo esc_html(
                                                sprintf(
                                                        /* translators: %s: label of the default sending account (messenger — account) */
                                                        __( 'This message is sent from the default account: %s', 'uniom-connect' ),
                                                        $sender_line
                                                )
                                        );
                                        ?>
                                </p>
                        <?php endif; ?>
                        <p class="uniom-muted"><?php esc_html_e( 'Verify the pipeline end-to-end: your message goes through the queue exactly like an order notification.', 'uniom-connect' ); ?></p>
                        <div class="uniom-test-form">
                                <select id="uniom-test-chat" class="uniom-select" disabled>
                                        <option><?php esc_html_e( 'Loading chats…', 'uniom-connect' ); ?></option>
                                </select>
                                <button type="button" class="button button-primary" id="uniom-test-send"><?php esc_html_e( 'Send test', 'uniom-connect' ); ?></button>
                        </div>
                        <div class="uniom-inline-result" id="uniom-test-result" aria-live="polite"></div>
                </section>
                <?php
        }

        /**
         * Connection + usage cards (live AJAX panels, kept from the old
         * dashboard so no capability disappears).
         */
        private static function overview_connection() {
                $me          = Uniom_Connect_Settings::get( 'bot_identity' );
                $platform    = Uniom_Connect_Settings::get( 'credential_platform' );
                $sender_line = self::default_sender_label();
                ?>
                <div class="uniom-grid uniom-ui-connection-row">
                        <section class="uniom-card uniom-card-connection">
                                <h2><?php esc_html_e( 'Connection', 'uniom-connect' ); ?></h2>
                                <div id="uniom-connection-body" class="uniom-card-body">
                                        <p class="uniom-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Checking…', 'uniom-connect' ); ?></p>
                                </div>
                                <div class="uniom-kv">
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Messenger account', 'uniom-connect' ); ?></span>
                                                <strong id="uniom-kv-platform"><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $platform ) ); ?></strong>
                                        </div>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Identity', 'uniom-connect' ); ?></span>
                                                <strong id="uniom-kv-identity"><?php echo esc_html( $me ? $me : '—' ); ?></strong>
                                        </div>
                                        <?php if ( Uniom_Connect_Settings::get( 'account_phone' ) ) : ?>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Uniom account', 'uniom-connect' ); ?></span>
                                                <strong><?php echo esc_html( Uniom_Connect_Api::short_phone( (string) Uniom_Connect_Settings::get( 'account_phone' ) ) ); ?></strong>
                                        </div>
                                        <?php endif; ?>
                                        <div class="uniom-kv-row">
                                                <span><?php esc_html_e( 'Connected since', 'uniom-connect' ); ?></span>
                                                <strong><?php echo esc_html( Uniom_Connect_Settings::get( 'connected_at' ) ?: '—' ); ?></strong>
                                        </div>
                                </div>
                        </section>

                        <section class="uniom-card uniom-card-usage" id="uniom-usage-card">
                                <h2><?php esc_html_e( 'Usage & billing', 'uniom-connect' ); ?></h2>
                                <?php if ( $sender_line ) : ?>
                                        <p class="uniom-muted uniom-sender-line" data-usage-sender>
                                                <?php
                                                echo esc_html(
                                                        sprintf(
                                                                /* translators: %s: label of the default sending account (messenger — account) */
                                                                __( 'Sending from %s', 'uniom-connect' ),
                                                                $sender_line
                                                        )
                                                );
                                                ?>
                                        </p>
                                <?php endif; ?>
                                <div class="uniom-card-body">
                                        <?php if ( Uniom_Connect_Settings::has_account_access() ) : ?>
                                                <p class="uniom-loading"><span class="spinner is-active"></span> <?php esc_html_e( 'Loading from Uniom…', 'uniom-connect' ); ?></p>
                                        <?php else : ?>
                                                <p class="uniom-muted">
                                                        <?php esc_html_e( 'Connect your Uniom account with phone login to see plan limits, monthly usage and wallet balance here.', 'uniom-connect' ); ?>
                                                </p>
                                        <?php endif; ?>
                                </div>
                        </section>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Events (notifications) editor.
         * ------------------------------------------------------------------- */

        /**
         * Per-event sender select. Value 0 inherits the default sending account.
         *
         * @param string $event_key     Event key.
         * @param int    $selected      Stored account id (0 = default).
         * @param array  $senders       Accounts that can send (Accounts::senders()).
         * @param string $default_label Label of the inherit option.
         */
        private static function render_event_sender( $event_key, $selected, $senders, $default_label ) {
                $selected = (int) $selected;
                $ids      = array();
                foreach ( $senders as $sender ) {
                        $ids[] = (int) $sender['id'];
                }
                if ( $selected > 0 && ! in_array( $selected, $ids, true ) ) {
                        $view = Uniom_Connect_Accounts::view( $selected );
                        if ( $view ) {
                                $senders[] = $view;
                        }
                }
                ?>
                <div class="uniom-event-sender">
                        <label class="uniom-label" for="uniom-event-account-<?php echo esc_attr( $event_key ); ?>"><?php esc_html_e( 'Sender account', 'uniom-connect' ); ?></label>
                        <select class="uniom-select" id="uniom-event-account-<?php echo esc_attr( $event_key ); ?>" name="events[<?php echo esc_attr( $event_key ); ?>][account]">
                                <option value="0" <?php selected( $selected, 0 ); ?>><?php echo esc_html( $default_label ); ?></option>
                                <?php foreach ( $senders as $sender ) : ?>
                                        <option value="<?php echo esc_attr( (string) $sender['id'] ); ?>" <?php selected( $selected, (int) $sender['id'] ); ?>><?php echo esc_html( Uniom_Connect_Accounts::sender_label( $sender ) ); ?></option>
                                <?php endforeach; ?>
                        </select>
                </div>
                <?php
        }

        /**
         * Events tab.
         */
        private static function render_events() {
                $schema  = Uniom_Connect_Settings::event_schema();
                $chats   = (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
                $catalog = Uniom_Connect_Templates::placeholder_catalog();
                $groups  = array(
                        'woo'    => __( 'WooCommerce', 'uniom-connect' ),
                        'content' => __( 'Content', 'uniom-connect' ),
                        'users'  => __( 'Users & security', 'uniom-connect' ),
                );
                $modes = array(
                        'off'     => __( 'Off', 'uniom-connect' ),
                        'channel' => __( 'Channel / team chats', 'uniom-connect' ),
                        'private' => __( 'Customer private chat', 'uniom-connect' ),
                        'both'    => __( 'Channel + customer', 'uniom-connect' ),
                );
                $senders        = Uniom_Connect_Accounts::senders();
                $default_view   = self::default_account();
                $default_sender = $default_view
                        ? sprintf(
                                /* translators: %s: label of the default sending account */
                                __( 'Default (%s)', 'uniom-connect' ),
                                Uniom_Connect_Accounts::sender_label( $default_view )
                        )
                        : __( 'Default account', 'uniom-connect' );
                ?>
                <form id="uniom-events-form" class="uniom-events">
                        <?php foreach ( $groups as $group_key => $group_label ) : ?>
                                <?php $group_events = array_filter( $schema, static function ( $s ) use ( $group_key ) { return $s['group'] === $group_key; } ); ?>
                                <?php if ( ! $group_events ) { continue; } ?>
                                <section class="uniom-card">
                                        <h2><?php echo esc_html( $group_label ); ?></h2>
                                        <?php foreach ( $group_events as $event_key => $event ) : ?>
                                                <?php
                                                $config    = Uniom_Connect_Settings::get_event( $event_key );
                                                $is_dual   = ! empty( $event['dual'] );
                                                $context   = 'woo' === $event['group'] ? 'order' : ( 'content' === $event['group'] ? 'post' : 'user' );
                                                $ctx_label = array( 'site' => __( 'Site', 'uniom-connect' ), $context => ucfirst( $context ) ); $is_on = ! empty( $config['enabled'] ) && 'off' !== $config['mode']; $sel_mode = ( isset( $modes[ $config['mode'] ] ) && 'off' !== $config['mode'] ) ? $config['mode'] : $event['defaults']['mode'];
                                                ?>
                                                <div class="uniom-event<?php echo $is_dual ? ' uniom-event-dual' : ''; ?>" data-event="<?php echo esc_attr( $event_key ); ?>" data-mode-labels="<?php echo esc_attr( wp_json_encode( $modes ) ); ?>">
                                                        <div class="uniom-event-head">
                                                                <?php if ( ! $is_dual ) : ?>
                                                                <label class="uniom-switch">
                                                                        <input type="checkbox" name="events[<?php echo esc_attr( $event_key ); ?>][enabled]" value="1" <?php checked( $is_on ); ?>>
                                                                        <span class="uniom-slider" aria-hidden="true"></span>
                                                                </label>
                                                                <?php endif; ?>
                                                                <button type="button" class="uniom-event-title" aria-expanded="false">
                                                                        <strong><?php echo esc_html( $event['label'] ); ?></strong>
                                                                        <span class="uniom-event-desc"><?php echo esc_html( $event['description'] ); ?></span>
                                                                </button>
                                                                <span class="uniom-event-mode-chip" data-mode-label><?php echo esc_html( $is_on ? ( isset( $modes[ $sel_mode ] ) ? $modes[ $sel_mode ] : $modes['channel'] ) : $modes['off'] ); ?></span>
                                                                <span class="dashicons dashicons-arrow-down" aria-hidden="true"></span>
                                                        </div>
                                                        <div class="uniom-event-body">
                                                                <?php self::render_event_sender( $event_key, (int) $config['account'], $senders, $default_sender ); ?>
                                                                <?php if ( $is_dual ) : ?>
                                                                        <?php
                                                                        $team_on     = ! empty( $config['team_enabled'] );
                                                                        $cust_on     = ! empty( $config['customer_enabled'] );
                                                                        $cust_status = isset( $config['customer_statuses'] ) ? (array) $config['customer_statuses'] : array();
                                                                        $status_opts = array( 'completed', 'cancelled', 'refunded', 'processing', 'on-hold', 'pending', 'failed' );
                                                                        ?>
                                                                        <!-- Customer panel (top): no admin link. -->
                                                                        <div class="uniom-dual-panel uniom-dual-customer">
                                                                                <div class="uniom-dual-head">
                                                                                        <label class="uniom-switch">
                                                                                                <input type="checkbox" name="events[<?php echo esc_attr( $event_key ); ?>][customer_enabled]" value="1" <?php checked( $cust_on ); ?>>
                                                                                                <span class="uniom-slider" aria-hidden="true"></span>
                                                                                        </label>
                                                                                        <strong><?php esc_html_e( 'Customer message', 'uniom-connect' ); ?></strong>
                                                                                        <span class="uniom-hint"><?php esc_html_e( 'Sent to the customer — no admin link.', 'uniom-connect' ); ?></span>
                                                                                </div>
                                                                                <div class="uniom-dual-body">
                                                                                        <span class="uniom-label"><?php esc_html_e( 'Notify the customer on these statuses', 'uniom-connect' ); ?></span>
                                                                                        <div class="uniom-checks">
                                                                                                <?php foreach ( $status_opts as $st ) : ?>
                                                                                                        <label class="uniom-check">
                                                                                                                <input type="checkbox" name="events[<?php echo esc_attr( $event_key ); ?>][customer_statuses][]" value="<?php echo esc_attr( $st ); ?>" <?php checked( in_array( $st, $cust_status, true ) ); ?>>
                                                                                                                <span><?php echo esc_html( Uniom_Connect_Templates::status_message( $st ) ); ?></span>
                                                                                                        </label>
                                                                                                <?php endforeach; ?>
                                                                                        </div>
                                                                                        <div class="uniom-event-template uniom-tpl">
                                                                                                <span class="uniom-label"><?php esc_html_e( 'Customer template', 'uniom-connect' ); ?></span>
                                                                                                <textarea class="uniom-textarea" rows="4" name="events[<?php echo esc_attr( $event_key ); ?>][customer_template]"><?php echo esc_textarea( $config['customer_template'] ); ?></textarea>
                                                                                                <div class="uniom-chips">
                                                                                                        <?php foreach ( $ctx_label as $ctx_key => $ctx_name ) : ?>
                                                                                                                <?php foreach ( $catalog[ $ctx_key ] as $ph ) : ?>
                                                                                                                        <?php if ( in_array( $ph, array( 'admin_url', 'order_admin_url' ), true ) ) { continue; } ?>
                                                                                                                        <button type="button" class="button button-small" data-insert="{<?php echo esc_attr( $ph ); ?>}">{<?php echo esc_html( $ph ); ?>}</button>
                                                                                                                <?php endforeach; ?>
                                                                                                        <?php endforeach; ?>
                                                                                                </div>
                                                                                        </div>
                                                                                </div>
                                                                        </div>

                                                                        <button type="button" class="button uniom-add-team" data-add-team <?php echo $team_on ? 'hidden' : ''; ?>>+ <?php esc_html_e( 'Add team template (with link)', 'uniom-connect' ); ?></button>

                                                                        <!-- Team panel (bottom): chats + admin link. -->
                                                                        <div class="uniom-dual-panel uniom-dual-team" <?php echo $team_on ? '' : 'hidden'; ?>>
                                                                                <div class="uniom-dual-head">
                                                                                        <label class="uniom-switch">
                                                                                                <input type="checkbox" name="events[<?php echo esc_attr( $event_key ); ?>][team_enabled]" value="1" <?php checked( $team_on ); ?>>
                                                                                                <span class="uniom-slider" aria-hidden="true"></span>
                                                                                        </label>
                                                                                        <strong><?php esc_html_e( 'Team message', 'uniom-connect' ); ?></strong>
                                                                                        <button type="button" class="button-link uniom-remove-team" data-remove-team><?php esc_html_e( 'Remove', 'uniom-connect' ); ?></button>
                                                                                </div>
                                                                                <div class="uniom-dual-body">
                                                                                        <div class="uniom-event-chats">
                                                                                                <span class="uniom-label"><?php esc_html_e( 'Send to chats', 'uniom-connect' ); ?></span>
                                                                                                <div class="uniom-chat-picker" data-picker="<?php echo esc_attr( $event_key ); ?>">
                                                                                                        <div class="uniom-chat-picker-selected" data-selected-chats="<?php echo esc_attr( wp_json_encode( $config['chats'] ) ); ?>"></div>
                                                                                                        <div class="uniom-chat-picker-controls">
                                                                                                                <input type="search" class="uniom-input" data-chat-search placeholder="<?php esc_attr_e( 'Search your channels & groups…', 'uniom-connect' ); ?>">
                                                                                                                <div class="uniom-chat-picker-results" data-chat-results hidden></div>
                                                                                                        </div>
                                                                                                        <p class="uniom-hint"><?php esc_html_e( 'Leave empty to use the default team chats.', 'uniom-connect' ); ?></p>
                                                                                                </div>
                                                                                        </div>
                                                                                        <div class="uniom-event-template uniom-tpl">
                                                                                                <span class="uniom-label"><?php esc_html_e( 'Team template', 'uniom-connect' ); ?></span>
                                                                                                <textarea class="uniom-textarea" rows="4" name="events[<?php echo esc_attr( $event_key ); ?>][template]"><?php echo esc_textarea( $config['template'] ); ?></textarea>
                                                                                                <div class="uniom-chips">
                                                                                                        <?php foreach ( $ctx_label as $ctx_key => $ctx_name ) : ?>
                                                                                                                <?php foreach ( $catalog[ $ctx_key ] as $ph ) : ?>
                                                                                                                        <button type="button" class="button button-small" data-insert="{<?php echo esc_attr( $ph ); ?>}">{<?php echo esc_html( $ph ); ?>}</button>
                                                                                                                <?php endforeach; ?>
                                                                                                        <?php endforeach; ?>
                                                                                                </div>
                                                                                        </div>
                                                                                </div>
                                                                        </div>
                                                                <?php else : ?>
                                                                <div class="uniom-event-mode">
                                                                        <span class="uniom-label"><?php esc_html_e( 'Delivery mode', 'uniom-connect' ); ?></span>
                                                                        <div class="uniom-radios" role="radiogroup">
                                                                                <?php foreach ( $modes as $mode_key => $mode_label ) : if ( 'off' === $mode_key ) { continue; } ?>
                                                                                        <label class="uniom-radio">
                                                                                                <input type="radio" name="events[<?php echo esc_attr( $event_key ); ?>][mode]" value="<?php echo esc_attr( $mode_key ); ?>" <?php checked( $sel_mode, $mode_key ); ?>>
                                                                                                <span><?php echo esc_html( $mode_label ); ?></span>
                                                                                        </label>
                                                                                <?php endforeach; ?>
                                                                        </div>
                                                                        <?php if ( ! $event['customer'] ) : ?>
                                                                                <p class="uniom-hint"><?php esc_html_e( 'This event has no customer-facing variant — private mode is disabled for it.', 'uniom-connect' ); ?></p>
                                                                        <?php endif; ?>
                                                                </div>

                                                                <div class="uniom-event-chats" data-show-modes="channel both">
                                                                        <span class="uniom-label"><?php esc_html_e( 'Send to chats', 'uniom-connect' ); ?></span>
                                                                        <div class="uniom-chat-picker" data-picker="<?php echo esc_attr( $event_key ); ?>">
                                                                                <div class="uniom-chat-picker-selected" data-selected-chats="<?php echo esc_attr( wp_json_encode( $config['chats'] ) ); ?>">
                                                                                        <!-- chips rendered by JS -->
                                                                                </div>
                                                                                <div class="uniom-chat-picker-controls">
                                                                                        <input type="search" class="uniom-input" data-chat-search placeholder="<?php esc_attr_e( 'Search your channels & groups…', 'uniom-connect' ); ?>">
                                                                                        <div class="uniom-chat-picker-results" data-chat-results hidden></div>
                                                                                </div>
                                                                                <p class="uniom-hint"><?php esc_html_e( 'Leave empty to use the default team chats.', 'uniom-connect' ); ?></p>
                                                                        </div>
                                                                </div>

                                                                <div class="uniom-event-template uniom-tpl">
                                                                        <span class="uniom-label"><?php esc_html_e( 'Message template', 'uniom-connect' ); ?></span>
                                                                        <textarea class="uniom-textarea" rows="5" name="events[<?php echo esc_attr( $event_key ); ?>][template]"><?php echo esc_textarea( $config['template'] ); ?></textarea>
                                                                        <div class="uniom-chips" data-chips-for="<?php echo esc_attr( $event_key ); ?>">
                                                                                <?php
                                                                                foreach ( $ctx_label as $ctx_key => $ctx_name ) :
                                                                                        foreach ( $catalog[ $ctx_key ] as $ph ) :
                                                                                                ?>
                                                                                                <button type="button" class="button button-small" data-insert="{<?php echo esc_attr( $ph ); ?>}">{<?php echo esc_html( $ph ); ?>}</button>
                                                                                                <?php
                                                                                        endforeach;
                                                                                endforeach;
                                                                                if ( 'order_note' === $event_key ) :
                                                                                        foreach ( $catalog['note'] as $ph ) :
                                                                                                ?>
                                                                                                <button type="button" class="button button-small" data-insert="{<?php echo esc_attr( $ph ); ?>}">{<?php echo esc_html( $ph ); ?>}</button>
                                                                                                <?php
                                                                                        endforeach;
                                                                                endif;
                                                                                ?>
                                                                        </div>
                                                                </div>
                                                                <?php endif; ?>
                                                        </div>
                                                </div>
                                        <?php endforeach; ?>
                                </section>
                        <?php endforeach; ?>

                        <div class="uniom-actions">
                                <button type="submit" class="button button-primary"><?php esc_html_e( 'Save notifications', 'uniom-connect' ); ?></button>
                                <span class="uniom-save-status" aria-live="polite"></span>
                        </div>
                </form>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Inbox.
         * ------------------------------------------------------------------- */

        /**
         * Inbox tab.
         */
        private static function render_inbox() {
                $mode         = Uniom_Connect_Settings::get( 'inbox_mode', 'poll' );
                $views        = Uniom_Connect_Accounts::views();
                $health       = Uniom_Connect_Accounts::health();
                $advanced_url = admin_url( 'admin.php?page=uniom-connect&tab=settings#uniom-delivery' );
                ?>
                <div class="uniom-inbox" data-inbox>
                        <div class="uniom-inbox-topline">
                                <div class="uniom-inbox-status-line">
                                        <span class="uniom-mode-pill is-<?php echo esc_attr( $mode ); ?>">
                                                <span class="uniom-mode-dot" aria-hidden="true"></span>
                                                <?php echo esc_html( 'webhook' === $mode ? __( 'Receiving: instant', 'uniom-connect' ) : __( 'Receiving: every minute', 'uniom-connect' ) ); ?>
                                        </span>
                                        <a class="uniom-mode-link" href="<?php echo esc_url( $advanced_url ); ?>"><?php esc_html_e( 'Receiving settings', 'uniom-connect' ); ?></a>
                                        <?php if ( $views ) : ?>
                                                <span class="uniom-inbox-accounts<?php echo ( $health['missing_key'] || $health['reauth'] || $health['offline'] ) ? ' has-warning' : ''; ?>">
                                                        <?php
                                                        echo esc_html(
                                                                sprintf(
                                                                        /* translators: %d: linked account count */
                                                                        _n( '%d messenger account linked', '%d messenger accounts linked', $health['total'], 'uniom-connect' ),
                                                                        $health['total']
                                                                )
                                                        );
                                                        $bits = array();
                                                        $bits[] = sprintf( /* translators: %d: ready count */ __( '%d ready', 'uniom-connect' ), $health['ready'] );
                                                        if ( $health['missing_key'] ) {
                                                                $bits[] = sprintf( /* translators: %d: count */ __( '%d need a key', 'uniom-connect' ), $health['missing_key'] );
                                                        }
                                                        if ( $health['offline'] ) {
                                                                $bits[] = sprintf( /* translators: %d: count */ __( '%d offline', 'uniom-connect' ), $health['offline'] );
                                                        }
                                                        if ( $health['reauth'] ) {
                                                                $bits[] = sprintf( /* translators: %d: count */ __( '%d need re-login', 'uniom-connect' ), $health['reauth'] );
                                                        }
                                                        ?>
                                                        <span class="uniom-muted"><?php echo esc_html( implode( ' · ', $bits ) ); ?></span>
                                                </span>
                                        <?php endif; ?>
                                        <?php if ( $health['missing_key'] && Uniom_Connect_Settings::has_account_access() ) : ?>
                                                <button type="button" class="button button-small" id="uniom-inbox-enable-all"><?php esc_html_e( 'Enable inbox for all accounts', 'uniom-connect' ); ?></button>
                                        <?php endif; ?>
                                </div>
                        </div>

                        <section class="uniom-card uniom-inbox-shell">
                                <div class="uniom-inbox-toolbar">
                                        <div class="uniom-inbox-toolbar-row">
                                                <label class="screen-reader-text" for="uniom-inbox-account"><?php esc_html_e( 'Account', 'uniom-connect' ); ?></label>
                                                <select id="uniom-inbox-account" class="uniom-select">
                                                        <option value=""><?php esc_html_e( 'All accounts', 'uniom-connect' ); ?></option>
                                                        <?php foreach ( $views as $view ) : ?>
                                                                <option value="<?php echo esc_attr( (string) $view['id'] ); ?>" data-platform="<?php echo esc_attr( $view['platform'] ); ?>">
                                                                        <?php echo esc_html( Uniom_Connect_Accounts::filter_label( $view ) ); ?><?php echo $view['has_key'] ? '' : ' — ' . esc_html__( 'no key', 'uniom-connect' ); ?>
                                                                </option>
                                                        <?php endforeach; ?>
                                                </select>
                                                <input type="search" id="uniom-inbox-search" class="uniom-input" placeholder="<?php esc_attr_e( 'Search name, text, chat id…', 'uniom-connect' ); ?>">
                                                <label class="uniom-unread-toggle">
                                                        <input type="checkbox" id="uniom-inbox-unread">
                                                        <span><?php esc_html_e( 'Unread only', 'uniom-connect' ); ?></span>
                                                </label>
                                                <button type="button" class="button" id="uniom-inbox-refresh"><?php esc_html_e( 'Refresh', 'uniom-connect' ); ?></button>
                                        </div>
                                        <div class="uniom-inbox-toolbar-row is-secondary">
                                                <div class="uniom-inbox-platforms" id="uniom-inbox-platforms" role="group" aria-label="<?php esc_attr_e( 'Filter by platform', 'uniom-connect' ); ?>">
                                                        <button type="button" class="uniom-chip is-active" data-platform=""><?php esc_html_e( 'All platforms', 'uniom-connect' ); ?></button>
                                                        <?php
                                                        $platforms = array();
                                                        foreach ( $views as $view ) {
                                                                if ( $view['platform'] ) {
                                                                        $platforms[ $view['platform'] ] = Uniom_Connect_Accounts::platform_label( $view['platform'] );
                                                                }
                                                        }
                                                        foreach ( $platforms as $slug => $label ) :
                                                                ?>
                                                                <button type="button" class="uniom-chip" data-platform="<?php echo esc_attr( $slug ); ?>">
                                                                        <?php echo esc_html( $label ); ?> <span class="uniom-chip-count" data-count-for="<?php echo esc_attr( $slug ); ?>"></span>
                                                                </button>
                                                        <?php endforeach; ?>
                                                </div>
                                        </div>
                                </div>

                                <div class="uniom-inbox-panels">
                                        <div class="uniom-inbox-threads" id="uniom-threads" role="list" aria-label="<?php esc_attr_e( 'Conversations', 'uniom-connect' ); ?>">
                                                <div class="uniom-inbox-skeleton" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
                                                <p class="uniom-loading"><span class="spinner is-active"></span></p>
                                        </div>
                                        <div class="uniom-inbox-thread" id="uniom-thread-view">
                                                <div class="uniom-inbox-empty">
                                                        <span class="uniom-empty-glyph" aria-hidden="true"></span>
                                                        <p><?php esc_html_e( 'Select a conversation to read it and reply.', 'uniom-connect' ); ?></p>
                                                </div>
                                        </div>
                                </div>
                        </section>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Logs.
         * ------------------------------------------------------------------- */

        /**
         * Reports tab: KPI strip, breakdown tables and the audit list.
         */
        private static function render_reports() {
                $views  = Uniom_Connect_Accounts::views();
                $events = Uniom_Connect_Reports::events_available();
                ?>
                <div class="uniom-reports" id="uniom-reports"
                        data-inbox-url="<?php echo esc_url( admin_url( 'admin.php?page=uniom-connect&tab=inbox' ) ); ?>"
                        data-csv-url="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=unium_reports_csv' ), 'uniom_reports_csv' ) ); ?>">
                        <div class="uniom-reports-filters">
                                <div class="uniom-range-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Date range', 'uniom-connect' ); ?>">
                                        <button type="button" class="uniom-range is-active" data-days="1" role="tab" aria-selected="true"><?php esc_html_e( '24 hours', 'uniom-connect' ); ?></button>
                                        <button type="button" class="uniom-range" data-days="7" role="tab" aria-selected="false"><?php esc_html_e( '7 days', 'uniom-connect' ); ?></button>
                                        <button type="button" class="uniom-range" data-days="30" role="tab" aria-selected="false"><?php esc_html_e( '30 days', 'uniom-connect' ); ?></button>
                                        <button type="button" class="uniom-range" data-days="90" role="tab" aria-selected="false"><?php esc_html_e( '90 days', 'uniom-connect' ); ?></button>
                                        <button type="button" class="uniom-range" data-days="0" role="tab" aria-selected="false"><?php esc_html_e( 'All time', 'uniom-connect' ); ?></button>
                                </div>

                                <div class="uniom-reports-selects">
                                        <label class="screen-reader-text" for="uniom-report-source"><?php esc_html_e( 'Source', 'uniom-connect' ); ?></label>
                                        <select id="uniom-report-source" class="uniom-select">
                                                <option value=""><?php esc_html_e( 'All sources', 'uniom-connect' ); ?></option>
                                                <option value="system"><?php esc_html_e( 'System notifications', 'uniom-connect' ); ?></option>
                                                <option value="manual"><?php esc_html_e( 'Manual sends', 'uniom-connect' ); ?></option>
                                                <option value="inbound"><?php esc_html_e( 'Incoming replies', 'uniom-connect' ); ?></option>
                                        </select>

                                        <label class="screen-reader-text" for="uniom-report-direction"><?php esc_html_e( 'Direction', 'uniom-connect' ); ?></label>
                                        <select id="uniom-report-direction" class="uniom-select">
                                                <option value="all"><?php esc_html_e( 'All directions', 'uniom-connect' ); ?></option>
                                                <option value="out"><?php esc_html_e( 'Outgoing', 'uniom-connect' ); ?></option>
                                                <option value="in"><?php esc_html_e( 'Incoming', 'uniom-connect' ); ?></option>
                                        </select>

                                        <label class="screen-reader-text" for="uniom-report-status"><?php esc_html_e( 'Status', 'uniom-connect' ); ?></label>
                                        <select id="uniom-report-status" class="uniom-select">
                                                <option value=""><?php esc_html_e( 'All statuses', 'uniom-connect' ); ?></option>
                                                <option value="sent"><?php esc_html_e( 'Sent', 'uniom-connect' ); ?></option>
                                                <option value="queued"><?php esc_html_e( 'Queued', 'uniom-connect' ); ?></option>
                                                <option value="retrying"><?php esc_html_e( 'Retrying', 'uniom-connect' ); ?></option>
                                                <option value="failed"><?php esc_html_e( 'Failed', 'uniom-connect' ); ?></option>
                                                <option value="canceled"><?php esc_html_e( 'Canceled', 'uniom-connect' ); ?></option>
                                                <option value="received"><?php esc_html_e( 'Received', 'uniom-connect' ); ?></option>
                                        </select>

                                        <label class="screen-reader-text" for="uniom-report-event"><?php esc_html_e( 'Event', 'uniom-connect' ); ?></label>
                                        <select id="uniom-report-event" class="uniom-select">
                                                <option value=""><?php esc_html_e( 'All events', 'uniom-connect' ); ?></option>
                                                <?php foreach ( $events as $key => $label ) : ?>
                                                        <option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
                                                <?php endforeach; ?>
                                        </select>

                                        <label class="screen-reader-text" for="uniom-report-account"><?php esc_html_e( 'Account', 'uniom-connect' ); ?></label>
                                        <select id="uniom-report-account" class="uniom-select">
                                                <option value="0"><?php esc_html_e( 'All accounts', 'uniom-connect' ); ?></option>
                                                <?php foreach ( $views as $view ) : ?>
                                                        <option value="<?php echo esc_attr( (string) $view['id'] ); ?>"><?php echo esc_html( Uniom_Connect_Accounts::filter_label( $view ) ); ?></option>
                                                <?php endforeach; ?>
                                        </select>
                                </div>

                                <div class="uniom-reports-tools">
                                        <input type="search" id="uniom-report-search" class="uniom-input" placeholder="<?php esc_attr_e( 'Search text, chat…', 'uniom-connect' ); ?>">
                                        <a class="button" id="uniom-report-export" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=unium_reports_csv' ), 'uniom_reports_csv' ) ); ?>">
                                                <span class="dashicons dashicons-download" aria-hidden="true"></span>
                                                <?php esc_html_e( 'Export CSV', 'uniom-connect' ); ?>
                                        </a>
                                </div>
                        </div>

                        <div class="uniom-stats uniom-report-kpis" id="uniom-report-kpis" aria-live="polite">
                                <div class="uniom-stat"><b>—</b><span><?php esc_html_e( 'Loading…', 'uniom-connect' ); ?></span></div>
                        </div>

                        <div class="uniom-grid uniom-report-breakdowns">
                                <section class="uniom-card">
                                        <h2><?php esc_html_e( 'By account', 'uniom-connect' ); ?></h2>
                                        <div id="uniom-report-by-account"></div>
                                </section>
                                <section class="uniom-card">
                                        <h2><?php esc_html_e( 'By event', 'uniom-connect' ); ?></h2>
                                        <div id="uniom-report-by-event"></div>
                                </section>
                        </div>

                        <section class="uniom-card uniom-logs">
                                <div id="uniom-reports-table"></div>
                        </section>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Settings: accounts + the former Advanced cards, one page.
         * ------------------------------------------------------------------- */

        /**
         * Settings tab.
         *
         * Four sections, each with an anchor id so deep links such as
         * tab=settings#uniom-accounts land on the card they name:
         * accounts → delivery → messages → danger. Every card of the old
         * Advanced tab is rendered by one of the section functions below, so
         * no field, id or AJAX hook disappears.
         */
        private static function render_settings() {
                ?>
                <div class="uniom-ui-page">
                        <div class="uniom-ui-pagehead">
                                <h2 class="uniom-ui-pagehead-title"><?php esc_html_e( 'Settings', 'uniom-connect' ); ?></h2>
                                <p class="uniom-ui-pagehead-sub"><?php esc_html_e( 'Accounts, delivery behaviour and the dangerous corners.', 'uniom-connect' ); ?></p>
                        </div>

                        <nav class="uniom-ui-section-nav" aria-label="<?php esc_attr_e( 'Settings sections', 'uniom-connect' ); ?>">
                                <a href="#uniom-accounts"><?php esc_html_e( 'Accounts', 'uniom-connect' ); ?></a>
                                <a href="#uniom-delivery"><?php esc_html_e( 'Delivery', 'uniom-connect' ); ?></a>
                                <a href="#uniom-messages"><?php esc_html_e( 'Messages', 'uniom-connect' ); ?></a>
                                <a href="#uniom-danger"><?php esc_html_e( 'Danger', 'uniom-connect' ); ?></a>
                        </nav>

                        <section class="uniom-ui-section" id="uniom-accounts">
                                <div class="uniom-ui-section-head">
                                        <h3><?php esc_html_e( 'Accounts', 'uniom-connect' ); ?></h3>
                                        <p><?php esc_html_e( 'Who sends, and from which account.', 'uniom-connect' ); ?></p>
                                </div>
                                <?php Uniom_Connect_Wizard::render_accounts_manager(); ?>
                        </section>

                        <section class="uniom-ui-section" id="uniom-delivery">
                                <div class="uniom-ui-section-head">
                                        <h3><?php esc_html_e( 'Delivery', 'uniom-connect' ); ?></h3>
                                        <p><?php esc_html_e( 'Formatting, endpoint and how replies arrive.', 'uniom-connect' ); ?></p>
                                </div>
                                <div class="uniom-grid">
                                        <?php self::settings_message_formatting(); ?>
                                        <?php self::settings_api_endpoint(); ?>
                                        <?php self::settings_receiving(); ?>
                                </div>
                        </section>

                        <section class="uniom-ui-section" id="uniom-messages">
                                <div class="uniom-ui-section-head">
                                        <h3><?php esc_html_e( 'Messages', 'uniom-connect' ); ?></h3>
                                        <p><?php esc_html_e( 'How customers are messaged and how the inbox looks.', 'uniom-connect' ); ?></p>
                                </div>
                                <div class="uniom-grid">
                                        <?php self::settings_customer_messages(); ?>
                                        <?php self::settings_inbox_display(); ?>
                                        <?php self::settings_directory(); ?>
                                </div>
                        </section>

                        <section class="uniom-ui-section" id="uniom-danger">
                                <div class="uniom-ui-section-head">
                                        <h3><?php esc_html_e( 'Danger', 'uniom-connect' ); ?></h3>
                                        <p><?php esc_html_e( 'Irreversible actions.', 'uniom-connect' ); ?></p>
                                </div>
                                <?php self::settings_danger(); ?>
                        </section>

                        <div class="uniom-actions">
                                <button type="button" class="button button-primary" id="uniom-save-advanced"><?php esc_html_e( 'Save settings', 'uniom-connect' ); ?></button>
                                <span class="uniom-save-status" aria-live="polite"></span>
                        </div>
                </div>
                <?php
        }

        /**
         * Legacy entry point: the old Advanced tab is now the body of Settings.
         */
        private static function render_advanced() {
                self::render_settings();
        }

        /**
         * Delivery: message formatting card.
         */
        private static function settings_message_formatting() {
                ?>
                <section class="uniom-card">
                        <h2><?php esc_html_e( 'Message formatting', 'uniom-connect' ); ?></h2>
                        <div class="uniom-field">
                                <label class="uniom-label" for="uniom-parse-mode"><?php esc_html_e( 'Parse mode', 'uniom-connect' ); ?></label>
                                <select id="uniom-parse-mode" name="parse_mode" class="uniom-select">
                                        <option value="HTML" <?php selected( Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ), 'HTML' ); ?>><?php esc_html_e( 'HTML (recommended)', 'uniom-connect' ); ?></option>
                                        <option value="" <?php selected( Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ), '' ); ?>><?php esc_html_e( 'Plain text', 'uniom-connect' ); ?></option>
                                </select>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="disable_preview" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'disable_preview', true ) ); ?>>
                                        <span><?php esc_html_e( 'Disable link previews in messages', 'uniom-connect' ); ?></span>
                                </label>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="queue_enabled" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'queue_enabled', true ) ); ?>>
                                        <span><?php esc_html_e( 'Send through the background queue (recommended — never slows checkout)', 'uniom-connect' ); ?></span>
                                </label>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-label" for="uniom-composer-send-key"><?php esc_html_e( 'Send key', 'uniom-connect' ); ?></label>
                                <select id="uniom-composer-send-key" name="composer_send_key" class="uniom-select">
                                        <option value="enter" <?php selected( Uniom_Connect_Settings::get( 'composer_send_key', 'enter' ), 'enter' ); ?>><?php esc_html_e( 'Enter sends, Shift+Enter adds a line', 'uniom-connect' ); ?></option>
                                        <option value="ctrl-enter" <?php selected( Uniom_Connect_Settings::get( 'composer_send_key', 'enter' ), 'ctrl-enter' ); ?>><?php esc_html_e( 'Ctrl/⌘+Enter sends, Enter adds a line', 'uniom-connect' ); ?></option>
                                </select>
                                <p class="uniom-hint"><?php esc_html_e( 'Applies to the Inbox reply box. Persian and other IME compositions never send on Enter.', 'uniom-connect' ); ?></p>
                        </div>
                </section>
                <?php
        }

        /**
         * Delivery: API endpoint card.
         */
        private static function settings_api_endpoint() {
                ?>
                <section class="uniom-card">
                        <h2><?php esc_html_e( 'API endpoint', 'uniom-connect' ); ?></h2>
                        <div class="uniom-field">
                                <label class="uniom-label" for="uniom-api-base"><?php esc_html_e( 'Uniom API base URL', 'uniom-connect' ); ?></label>
                                <input type="url" id="uniom-api-base" name="api_base" class="uniom-input" value="<?php echo esc_attr( Uniom_Connect_Settings::get( 'api_base', 'https://api.uniom.ir' ) ); ?>">
                                <p class="uniom-hint"><?php esc_html_e( 'Change only if you run a proxy or a private Uniom instance.', 'uniom-connect' ); ?></p>
                        </div>
                </section>
                <?php
        }

        /**
         * Delivery: polling vs webhook, plus the webhook controls.
         */
        private static function settings_receiving() {
                $mode          = Uniom_Connect_Settings::get( 'inbox_mode', 'poll' );
                $webhook_url   = Uniom_Connect_Inbox::webhook_url();
                $webhook_https = 0 === strpos( strtolower( $webhook_url ), 'https://' );
                ?>
                <section class="uniom-card uniom-inbox-setup uniom-ui-span">
                        <h2><?php esc_html_e( 'Receiving replies', 'uniom-connect' ); ?></h2>
                        <div class="uniom-inbox-modes" role="radiogroup" aria-label="<?php esc_attr_e( 'Receiving replies', 'uniom-connect' ); ?>">
                                <label class="uniom-radio<?php echo 'poll' === $mode ? ' is-current' : ''; ?>">
                                        <input type="radio" name="inbox_mode" value="poll" <?php checked( $mode, 'poll' ); ?>>
                                        <span><strong><?php esc_html_e( 'Polling', 'uniom-connect' ); ?></strong> — <?php esc_html_e( 'checks every minute, works on any host', 'uniom-connect' ); ?></span>
                                        <?php if ( 'poll' === $mode ) : ?>
                                                <span class="uniom-tag"><?php esc_html_e( 'Current', 'uniom-connect' ); ?></span>
                                        <?php endif; ?>
                                </label>
                                <label class="uniom-radio<?php echo 'webhook' === $mode ? ' is-current' : ''; ?>">
                                        <input type="radio" name="inbox_mode" value="webhook" <?php checked( $mode, 'webhook' ); ?>>
                                        <span><strong><?php esc_html_e( 'Webhook', 'uniom-connect' ); ?></strong> — <?php esc_html_e( 'instant push, needs a public HTTPS URL', 'uniom-connect' ); ?></span>
                                        <?php if ( 'webhook' === $mode ) : ?>
                                                <span class="uniom-tag"><?php esc_html_e( 'Current', 'uniom-connect' ); ?></span>
                                        <?php endif; ?>
                                </label>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" id="uniom-inbox-self-updates" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'inbox_self_updates', true ) ); ?>>
                                        <span><?php esc_html_e( 'Show messages sent from my other devices as outgoing', 'uniom-connect' ); ?></span>
                                </label>
                                <span class="uniom-inline-result" id="uniom-inbox-self-result" aria-live="polite"></span>
                        </div>
                        <div class="uniom-inbox-webhook-row" id="uniom-webhook-row">
                                <code id="uniom-webhook-url"><?php echo esc_html( $webhook_url ); ?></code>
                                <button type="button" class="button" id="uniom-webhook-copy"><?php esc_html_e( 'Copy', 'uniom-connect' ); ?></button>
                                <button type="button" class="button button-primary" id="uniom-webhook-activate" <?php disabled( ! $webhook_https ); ?>><?php esc_html_e( 'Activate webhook', 'uniom-connect' ); ?></button>
                                <button type="button" class="button" id="uniom-webhook-remove" hidden><?php esc_html_e( 'Remove webhook', 'uniom-connect' ); ?></button>
                        </div>
                        <?php if ( ! $webhook_https ) : ?>
                                <p class="uniom-inline-result is-warn"><?php esc_html_e( 'Webhooks need a public HTTPS address. This site is HTTP, so use Polling — the inbox still syncs every minute.', 'uniom-connect' ); ?></p>
                        <?php endif; ?>
                        <p class="uniom-hint"><?php esc_html_e( 'Activate registers one webhook per account with Uniom (each URL carries the account id); replies then arrive instantly. Switching back to Polling removes them automatically.', 'uniom-connect' ); ?></p>
                </section>
                <?php
        }

        /**
         * Messages: customer messaging policy.
         */
        private static function settings_customer_messages() {
                $customer_mode = Uniom_Connect_Settings::get( 'customer_mode', 'optin' );
                ?>
                <section class="uniom-card">
                        <h2><?php esc_html_e( 'Customer messages', 'uniom-connect' ); ?></h2>
                        <div class="uniom-field">
                                <span class="uniom-label"><?php esc_html_e( 'How to message customers', 'uniom-connect' ); ?></span>
                                <div class="uniom-radios" role="radiogroup">
                                        <label class="uniom-radio">
                                                <input type="radio" name="customer_mode" value="optin" <?php checked( $customer_mode, 'optin' ); ?>>
                                                <span><strong><?php esc_html_e( 'Opt-in', 'uniom-connect' ); ?></strong> — <?php esc_html_e( 'checkout checkbox decides', 'uniom-connect' ); ?></span>
                                        </label>
                                        <label class="uniom-radio">
                                                <input type="radio" name="customer_mode" value="direct" <?php checked( $customer_mode, 'direct' ); ?>>
                                                <span><strong><?php esc_html_e( 'Direct', 'uniom-connect' ); ?></strong> — <?php esc_html_e( 'always message the billing phone', 'uniom-connect' ); ?></span>
                                        </label>
                                        <label class="uniom-radio">
                                                <input type="radio" name="customer_mode" value="off" <?php checked( $customer_mode, 'off' ); ?>>
                                                <span><strong><?php esc_html_e( 'Never', 'uniom-connect' ); ?></strong> — <?php esc_html_e( 'team chats only', 'uniom-connect' ); ?></span>
                                        </label>
                                </div>
                                <p class="uniom-hint"><?php esc_html_e( 'Uniom resolves the billing phone number to a private chat on your connected messenger — the customer does not need to message you first.', 'uniom-connect' ); ?></p>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="checkout_field" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'checkout_field', true ) ); ?>>
                                        <span><?php esc_html_e( 'Show the opt-in checkbox at checkout (opt-in mode only)', 'uniom-connect' ); ?></span>
                                </label>
                                <p class="uniom-hint uniom-consent-warning"><?php esc_html_e( 'Turning this off hides the consent field at checkout, so messages go to every customer without their explicit opt-in. To respect your customers’ privacy, we recommend keeping it on, or choosing “Never” above.', 'uniom-connect' ); ?></p>
                        </div>
                </section>
                <?php
        }

        /**
         * Messages: how the inbox looks, including quick replies.
         */
        private static function settings_inbox_display() {
                ?>
                <section class="uniom-card">
                        <h2><?php esc_html_e( 'Inbox display', 'uniom-connect' ); ?></h2>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="inbox_show_account" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'inbox_show_account', true ) ); ?>>
                                        <span><?php esc_html_e( 'Show the messenger and account name under each conversation', 'uniom-connect' ); ?></span>
                                </label>
                                <p class="uniom-hint"><?php esc_html_e( 'Turn this off if you only care about the message itself — the messenger icon still shows where it came from.', 'uniom-connect' ); ?></p>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="inbox_show_admin_chats" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'inbox_show_admin_chats', false ) ); ?>>
                                        <span><?php esc_html_e( 'Show my groups and channels in the Inbox', 'uniom-connect' ); ?></span>
                                </label>
                                <p class="uniom-hint"><?php esc_html_e( 'Private chats always show. Groups and channels appear only where this account is their creator or administrator — there you can also post from the Inbox. Messages from chats you do not own are never stored.', 'uniom-connect' ); ?></p>
                        </div>
                        <div class="uniom-field">
                                <label class="uniom-label" for="uniom-quick-replies"><?php esc_html_e( 'Quick replies', 'uniom-connect' ); ?></label>
                                <textarea id="uniom-quick-replies" name="quick_replies" class="uniom-input uniom-quick-replies-input" rows="3" placeholder="<?php esc_attr_e( 'Hello! How can I help?', 'uniom-connect' ); ?>"><?php echo esc_textarea( (string) Uniom_Connect_Settings::get( 'quick_replies', '' ) ); ?></textarea>
                                <p class="uniom-hint"><?php esc_html_e( 'One reply per line. They appear as chips above the reply box in the Inbox. Up to 8 replies, 60 characters each.', 'uniom-connect' ); ?></p>
                        </div>
                </section>
                <?php
        }

        /**
         * Messages: the contacts & chat directory (it feeds the inbox composer,
         * so it lives with the inbox cards rather than under Delivery).
         */
        private static function settings_directory() {
                $views      = Uniom_Connect_Accounts::views();
                $dir_states = Uniom_Connect_Directory::states();
                ?>
                <section class="uniom-card uniom-ui-span">
                        <h2><?php esc_html_e( 'Contacts & chat directory', 'uniom-connect' ); ?></h2>
                        <div class="uniom-field uniom-directory">
                                <ul class="uniom-dir-accounts" id="uniom-dir-accounts">
                                        <?php foreach ( $views as $view ) : ?>
                                                <?php
                                                $vid    = (int) $view['id'];
                                                $state  = isset( $dir_states[ $vid ] ) ? $dir_states[ $vid ] : null;
                                                $caps   = Uniom_Connect_Directory::platform_capabilities( $view['platform'] );

                                                if ( ! $view['has_key'] ) {
                                                        $line = __( 'No API key yet', 'uniom-connect' );
                                                } elseif ( $state && ! empty( $state['last_sync_ts'] ) ) {
                                                        $line = sprintf(
                                                                /* translators: %s: human time diff, e.g. "2 hours" */
                                                                __( 'Synced %s ago', 'uniom-connect' ),
                                                                human_time_diff( (int) $state['last_sync_ts'] )
                                                        );
                                                        if ( ! empty( $state['counts'] ) ) {
                                                                $line .= ' · ' . sprintf(
                                                                        /* translators: 1: chat count, 2: contact count, 3: owned chat count */
                                                                        __( '%1$d chats, %2$d contacts, %3$d owned', 'uniom-connect' ),
                                                                        (int) $state['counts']['dialogs'],
                                                                        (int) $state['counts']['contacts'],
                                                                        (int) $state['counts']['admins']
                                                                );
                                                        }
                                                        if ( isset( $state['status'] ) && 'ok' !== $state['status'] ) {
                                                                $line .= ' · ' . __( 'some items could not be read', 'uniom-connect' );
                                                        }
                                                } else {
                                                        $line = __( 'Never synced', 'uniom-connect' );
                                                }

                                                $cap_bits = array();
                                                if ( ! $caps['contacts'] ) {
                                                        $cap_bits[] = __( 'this messenger does not expose a contact list — its directory is built from chats', 'uniom-connect' );
                                                }
                                                if ( ! $caps['history'] ) {
                                                        $cap_bits[] = __( 'history will be fetched once the messenger service is reachable', 'uniom-connect' );
                                                }
                                                ?>
                                                <li class="uniom-dir-account" data-credential="<?php echo esc_attr( (string) $vid ); ?>">
                                                        <span class="uniom-dir-name"><?php echo esc_html( Uniom_Connect_Accounts::filter_label( $view ) ); ?></span>
                                                        <span class="uniom-dir-state" data-dir-state>
                                                                <?php echo esc_html( $line ); ?>
                                                                <?php if ( $cap_bits ) : ?>
                                                                        <span class="uniom-muted"> — <?php echo esc_html( implode( '; ', $cap_bits ) ); ?></span>
                                                                <?php endif; ?>
                                                        </span>
                                                        <button type="button" class="button button-small uniom-dir-sync" data-credential="<?php echo esc_attr( (string) $vid ); ?>" <?php disabled( ! $view['has_key'] ); ?>><?php esc_html_e( 'Sync now', 'uniom-connect' ); ?></button>
                                                </li>
                                        <?php endforeach; ?>
                                </ul>
                                <div class="uniom-field-row">
                                        <button type="button" class="button" id="uniom-directory-sync-all"><?php esc_html_e( 'Sync all accounts', 'uniom-connect' ); ?></button>
                                        <span class="uniom-inline-result" id="uniom-directory-result" aria-live="polite"></span>
                                </div>
                                <p class="uniom-hint"><?php esc_html_e( 'The directory refreshes automatically every day. Syncing also brings in the last two days of messages from private chats and chats you own, and marks which groups and channels you can post to.', 'uniom-connect' ); ?></p>
                        </div>
                </section>
                <?php
        }

        /**
         * Danger: connection management behind a typed confirmation.
         */
        private static function settings_danger() {
                $confirm_word = __( 'disconnect', 'uniom-connect' );
                ?>
                <section class="uniom-card uniom-card-danger uniom-ui-danger">
                        <h2><?php esc_html_e( 'Connection management', 'uniom-connect' ); ?></h2>
                        <p class="uniom-muted"><?php esc_html_e( 'Disconnect removes the stored PAT and API key from this site. Your Uniom account and linked messengers are untouched.', 'uniom-connect' ); ?></p>
                        <div class="uniom-field">
                                <label class="uniom-check">
                                        <input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( (bool) Uniom_Connect_Settings::get( 'delete_data_on_uninstall', false ) ); ?>>
                                        <span><?php esc_html_e( 'Delete all Uniom Connect data (tables, settings, logs) when the plugin is deleted', 'uniom-connect' ); ?></span>
                                </label>
                        </div>
                        <p class="uniom-ui-danger-note"><?php esc_html_e( 'Disconnecting unlinks every account from this site and stops sending. Previous messages are kept.', 'uniom-connect' ); ?></p>
                        <button type="button" class="button button-link-delete" id="uniom-disconnect" data-confirm-word="<?php echo esc_attr( $confirm_word ); ?>"><?php esc_html_e( 'Disconnect Uniom', 'uniom-connect' ); ?></button>
                </section>

                <div class="uniom-ui-scrim" id="uniom-disconnect-scrim" hidden></div>
                <div class="uniom-ui-modal" id="uniom-disconnect-dialog" role="dialog" aria-modal="true" aria-labelledby="uniom-disconnect-title" hidden>
                        <h2 id="uniom-disconnect-title"><?php esc_html_e( 'Disconnect Uniom', 'uniom-connect' ); ?></h2>
                        <p><?php esc_html_e( 'Disconnecting unlinks every account from this site and stops sending. Previous messages are kept.', 'uniom-connect' ); ?></p>
                        <label class="uniom-label" for="uniom-disconnect-word">
                                <?php esc_html_e( 'To confirm, type the word disconnect', 'uniom-connect' ); ?>
                                <code class="uniom-ui-word"><?php echo esc_html( $confirm_word ); ?></code>
                        </label>
                        <input type="text" id="uniom-disconnect-word" class="uniom-input" autocomplete="off" autocapitalize="off" spellcheck="false">
                        <div class="uniom-ui-modal-actions">
                                <button type="button" class="button button-primary" id="uniom-disconnect-go" disabled><?php esc_html_e( 'Disconnect Uniom', 'uniom-connect' ); ?></button>
                                <button type="button" class="button" id="uniom-disconnect-cancel"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
                        </div>
                </div>
                <?php
        }

        /* =====================================================================
         * AJAX endpoints.
         * =================================================================== */

        /**
         * Guard: nonce + capability for all admin AJAX.
         *
         * @param string $action Nonce action.
         */
        private static function guard( $action = 'uniom_admin' ) {
                check_ajax_referer( $action, 'nonce' );
                if ( ! current_user_can( self::CAPABILITY ) ) {
                        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
                }
        }

        /**
         * Save events/advanced settings (AJAX).
         */
        public static function ajax_save_settings() {
                self::guard();

                $payload = isset( $_POST['settings'] ) ? json_decode( wp_unslash( $_POST['settings'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized via Settings::sanitize.
                if ( ! is_array( $payload ) ) {
                        wp_send_json_error( array( 'message' => __( 'Invalid payload.', 'uniom-connect' ) ) );
                }

                $clean = Uniom_Connect_Settings::sanitize( $payload );
                Uniom_Connect_Settings::set( $clean );

                wp_send_json_success( array( 'message' => __( 'Settings saved.', 'uniom-connect' ) ) );
        }

        /**
         * Test send (AJAX): through the real pipeline.
         */
        public static function ajax_test_send() {
                self::guard();

                $chat_id = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $custom  = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';

                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'Pick a chat first.', 'uniom-connect' ) ) );
                }

                $text = $custom ? $custom : sprintf(
                        /* translators: 1: site name */
                        __( '✅ Uniom Connect test from %1$s', 'uniom-connect' ),
                        get_bloginfo( 'name' )
                ) . "\n\n" . __( 'If you can read this, notifications will reach this chat.', 'uniom-connect' );

                $queued = Uniom_Connect_Queue::push(
                        'test',
                        $chat_id,
                        $text,
                        Uniom_Connect_Events::send_extras(),
                        '',
                        Uniom_Connect_Events::chat_label( $chat_id )
                );
                if ( false === $queued ) {
                        wp_send_json_error( array( 'message' => Uniom_Connect_Api::instance()->last_error() ) );
                }

                $message = Uniom_Connect_Settings::get( 'queue_enabled', true )
                        ? __( 'Test message queued. Delivery appears in Reports within a minute.', 'uniom-connect' )
                        : __( 'Test message delivered.', 'uniom-connect' );
                wp_send_json_success( array( 'message' => $message ) );
        }

        /**
         * Browse dialogs (AJAX) — one account per call, cached for 5 minutes.
         *
         * Accepts:
         *  - credential_id: chats of one linked account (omitted/0 = the default account).
         *  - query:         legacy server-side name filter (old callers); bypasses the cache.
         *  - context:       'test' keeps only chats that can plausibly receive a test.
         */
        public static function ajax_dialogs() {
                self::guard();

                $query     = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
                $context   = isset( $_POST['context'] ) ? sanitize_key( wp_unslash( $_POST['context'] ) ) : '';
                $requested = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $cred      = $requested > 0 ? $requested : (int) Uniom_Connect_Settings::get_default_credential_id();

                if ( $cred > 0 && null === Uniom_Connect_Settings::get_account( $cred ) ) {
                        wp_send_json_error( array( 'message' => __( 'Unknown account.', 'uniom-connect' ) ) );
                }

                $out = '' === $query ? self::cached_dialogs( $cred ) : self::query_dialogs( $cred, $query );
                if ( is_wp_error( $out ) ) {
                        wp_send_json_error( array( 'message' => $out->get_error_message() ) );
                }

                /*
                 * Test-send picker: only chats the account can plausibly post to.
                 * Channels the account merely follows are noise — they are only
                 * kept when explicitly configured as a store target.
                 */
                if ( 'test' === $context ) {
                        $targets  = array_map( 'strval', (array) Uniom_Connect_Settings::get( 'admin_chats', array() ) );
                        $default  = (string) Uniom_Connect_Settings::get( 'default_channel', '' );
                        $sendable = array();
                        foreach ( $out as $row ) {
                                if ( in_array( $row['type'], array( 'private', 'group', 'supergroup' ), true ) ) {
                                        $sendable[] = $row;
                                } elseif ( in_array( $row['id'], $targets, true ) || $row['id'] === $default ) {
                                        $sendable[] = $row;
                                }
                        }
                        $out = $sendable;
                }

                wp_send_json_success(
                        array(
                                'dialogs'       => $out,
                                'credential_id' => $cred,
                        )
                );
        }

        /**
         * Normalised dialogs of one account, cached in one transient array
         * (key = credential id, TTL 5 minutes). Invalidated by directory sync,
         * account add/remove and the inbox poll.
         *
         * @param int $cred Credential id (0 = legacy single-account install).
         * @return array|WP_Error
         */
        private static function cached_dialogs( $cred ) {
                $cred  = (int) $cred;
                $cache = get_transient( Uniom_Connect_Directory::DIALOGS_CACHE );
                $cache = is_array( $cache ) ? $cache : array();
                if ( isset( $cache[ $cred ]['dialogs'] ) && is_array( $cache[ $cred ]['dialogs'] ) ) {
                        return $cache[ $cred ]['dialogs'];
                }

                $raw = self::raw_dialogs( $cred, '' );
                if ( is_wp_error( $raw ) ) {
                        return $raw;
                }
                $rows = self::build_dialog_rows( $raw, $cred );

                // Re-read right before writing: the picker asks every account in
                // parallel, so a stale local copy would drop a sibling's entry.
                $fresh          = get_transient( Uniom_Connect_Directory::DIALOGS_CACHE );
                $fresh          = is_array( $fresh ) ? $fresh : $cache;
                $fresh[ $cred ] = array(
                        'fetched_at' => time(),
                        'dialogs'    => $rows,
                );
                set_transient( Uniom_Connect_Directory::DIALOGS_CACHE, $fresh, Uniom_Connect_Directory::CACHE_TTL );
                return $rows;
        }

        /**
         * Server-side filtered dialogs (legacy callers). Never cached.
         *
         * @param int    $cred  Credential id.
         * @param string $query Name filter.
         * @return array|WP_Error
         */
        private static function query_dialogs( $cred, $query ) {
                $raw = self::raw_dialogs( $cred, $query );
                if ( is_wp_error( $raw ) ) {
                        return $raw;
                }
                return self::build_dialog_rows( $raw, $cred );
        }

        /**
         * @param int    $cred  Credential id.
         * @param string $query Name filter.
         * @return array|WP_Error Raw getDialogs rows.
         */
        private static function raw_dialogs( $cred, $query ) {
                $api = $cred ? Uniom_Connect_Api::instance()->for_credential( $cred ) : Uniom_Connect_Api::instance();
                // Picker path: one fast attempt per account. The browser asks
                // every account in parallel, so a dead platform must fail in
                // 8 s instead of holding the list (and an Apache worker) for
                // 3 x 25 s. Directory sync keeps the generous default.
                $raw = $api->get_dialogs( 100, $query, 0, array( 'timeout' => 8, 'retries' => 0 ) );
                if ( ! is_wp_error( $raw ) && '' === $query ) {
                        Uniom_Connect_Events::cache_chat_index( $raw );
                }
                return $raw;
        }

        /**
         * Shape raw dialogs for the picker, stamped with their account.
         *
         * @param array $dialogs Raw getDialogs rows.
         * @param int   $cred    Credential id.
         * @return array
         */
        private static function build_dialog_rows( $dialogs, $cred ) {
                $cred       = (int) $cred;
                $view       = $cred ? Uniom_Connect_Accounts::view( $cred ) : null;
                $platform   = $view ? (string) $view['platform'] : (string) Uniom_Connect_Settings::get( 'credential_platform' );
                $acc_name   = $view ? (string) $view['identity_name'] : (string) Uniom_Connect_Settings::get( 'bot_identity' );
                $acc_handle = $view
                        ? Uniom_Connect_Accounts::sender_handle( $view )
                        : Uniom_Connect_Api::short_phone( (string) Uniom_Connect_Settings::get( 'credential_phone' ) );
                if ( '' === $acc_handle ) {
                        $acc_handle = $acc_name;
                }
                $acc_label = $view
                        ? Uniom_Connect_Accounts::sender_label( $view )
                        : trim( Uniom_Connect_Accounts::platform_short_label( $platform ) . ( '' !== $acc_handle ? ' — ' . $acc_handle : '' ) );

                // Ownership map of THIS account (never the default's): flag channels it cannot post to.
                $access_map = Uniom_Connect_Directory::access_map( $cred );

                $out = array();
                foreach ( (array) $dialogs as $d ) {
                        $id     = isset( $d['id'] ) ? (string) $d['id'] : '';
                        $type   = isset( $d['type'] ) ? strtolower( (string) $d['type'] ) : '';
                        $access = true;
                        if ( 'channel' === $type ) {
                                $key = Uniom_Connect_Directory::id_key( $id );
                                if ( isset( $access_map[ $key ] ) ) {
                                        $m = $access_map[ $key ];
                                        if ( 1 === $m['is_admin'] ) {
                                                $access = true;
                                        } elseif ( in_array( $m['member_status'], array( 'member', 'left', 'kicked', 'notfound', 'restricted' ), true ) ) {
                                                $access = false;
                                        }
                                }
                        }
                        $out[] = array(
                                'id'             => $id,
                                'type'           => $type,
                                'title'          => isset( $d['title'] ) ? (string) $d['title'] : '',
                                'name'           => trim( ( isset( $d['first_name'] ) ? $d['first_name'] : '' ) . ' ' . ( isset( $d['last_name'] ) ? $d['last_name'] : '' ) ),
                                'username'       => isset( $d['username'] ) ? (string) $d['username'] : '',
                                'access'         => $access,
                                'credential_id'  => $cred,
                                'platform'       => $platform,
                                'account_name'   => $acc_name,
                                'account_handle' => $acc_handle,
                                'account_label'  => $acc_label,
                        );
                }
                return $out;
        }

        /* ---------------------------------------------------------------------
         * Reports (audit over log + inbox).
         * ------------------------------------------------------------------- */

        /**
         * Read the report filters from the request.
         *
         * @return array Normalised args.
         */
        private static function report_args() {
                // phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() runs first.
                $raw = array(
                        'days'          => isset( $_POST['days'] ) ? (int) $_POST['days'] : 1,
                        'direction'     => isset( $_POST['direction'] ) ? sanitize_key( wp_unslash( $_POST['direction'] ) ) : 'all',
                        'status'        => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
                        'source'        => isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : '',
                        'event'         => isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '',
                        'credential_id' => isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0,
                        'search'        => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
                        'page'          => isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1,
                );
                // phpcs:enable WordPress.Security.NonceVerification.Missing
                return Uniom_Connect_Reports::normalize( $raw );
        }

        /**
         * Reports list + KPI strip (AJAX).
         */
        public static function ajax_reports() {
                self::guard();

                $args = self::report_args();
                wp_send_json_success(
                        array(
                                'list'    => Uniom_Connect_Reports::query( $args ),
                                'summary' => Uniom_Connect_Reports::summary( $args ),
                        )
                );
        }

        /**
         * Retry a failed report row (AJAX).
         */
        public static function ajax_report_retry() {
                self::guard();

                $queue_id = isset( $_POST['queue_id'] ) ? (int) $_POST['queue_id'] : 0;
                $ok       = $queue_id ? Uniom_Connect_Queue::retry( $queue_id ) : false;
                wp_send_json_success(
                        array(
                                'retried' => (bool) $ok,
                                'message' => $ok ? __( 'Queued for retry.', 'uniom-connect' ) : __( 'This item cannot be retried.', 'uniom-connect' ),
                        )
                );
        }

        /**
         * Cancel a queued report row (AJAX).
         */
        public static function ajax_report_cancel() {
                self::guard();

                $queue_id = isset( $_POST['queue_id'] ) ? (int) $_POST['queue_id'] : 0;
                $ok       = $queue_id ? Uniom_Connect_Queue::cancel( $queue_id ) : false;
                wp_send_json_success(
                        array(
                                'canceled' => (bool) $ok,
                                'message'  => $ok ? __( 'Removed from the queue.', 'uniom-connect' ) : __( 'This item can no longer be canceled.', 'uniom-connect' ),
                        )
                );
        }

        /**
         * CSV export of the current filters (admin-post, nonce + capability).
         */
        public static function export_reports_csv() {
                if ( ! current_user_can( self::CAPABILITY ) ) {
                        wp_die( esc_html__( 'You do not have permission to export reports.', 'uniom-connect' ) );
                }
                check_admin_referer( 'uniom_reports_csv' );

                // phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified above.
                $raw = array(
                        'days'          => isset( $_GET['days'] ) ? (int) $_GET['days'] : 1,
                        'direction'     => isset( $_GET['direction'] ) ? sanitize_key( wp_unslash( $_GET['direction'] ) ) : 'all',
                        'status'        => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
                        'source'        => isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : '',
                        'event'         => isset( $_GET['event'] ) ? sanitize_key( wp_unslash( $_GET['event'] ) ) : '',
                        'credential_id' => isset( $_GET['credential_id'] ) ? (int) $_GET['credential_id'] : 0,
                        'search'        => isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '',
                );
                // phpcs:enable WordPress.Security.NonceVerification.Recommended

                $args  = Uniom_Connect_Reports::normalize( $raw );
                $items = Uniom_Connect_Reports::export( $args );

                $platforms = array();
                foreach ( Uniom_Connect_Accounts::views() as $view ) {
                        $platforms[ (int) $view['id'] ] = Uniom_Connect_Accounts::filter_label( $view );
                }

                nocache_headers();
                header( 'Content-Type: text/csv; charset=utf-8' );
                header( 'Content-Disposition: attachment; filename="uniom-reports-' . wp_date( 'Ymd-His' ) . '.csv"' );

                $out = fopen( 'php://output', 'w' );
                // BOM so Excel opens Persian/Arabic text in UTF-8.
                fwrite( $out, "\xEF\xBB\xBF" );

                fputcsv(
                        $out,
                        array(
                                __( 'Time', 'uniom-connect' ),
                                __( 'Source', 'uniom-connect' ),
                                __( 'Event', 'uniom-connect' ),
                                __( 'Account', 'uniom-connect' ),
                                __( 'Recipient', 'uniom-connect' ),
                                __( 'Kind', 'uniom-connect' ),
                                __( 'Status', 'uniom-connect' ),
                                __( 'Attempts', 'uniom-connect' ),
                                __( 'Message', 'uniom-connect' ),
                                __( 'Error', 'uniom-connect' ),
                        )
                );

                $source_labels = array(
                        'system'  => __( 'System', 'uniom-connect' ),
                        'manual'  => __( 'Manual', 'uniom-connect' ),
                        'inbound' => __( 'Incoming', 'uniom-connect' ),
                );

                foreach ( $items as $item ) {
                        fputcsv(
                                $out,
                                array(
                                        $item['created'],
                                        isset( $source_labels[ $item['source'] ] ) ? $source_labels[ $item['source'] ] : $item['source'],
                                        $item['event_label'],
                                        isset( $platforms[ $item['credential_id'] ] ) ? $platforms[ $item['credential_id'] ] : $item['platform'],
                                        $item['recipient'],
                                        $item['kind'],
                                        Uniom_Connect_Reports::status_label( $item['status'] ),
                                        (string) $item['attempts'],
                                        // Formula-injection guard: a body starting
                                        // with = + - @ would run in Excel.
                                        '=' === substr( $item['body'], 0, 1 ) ? "'" . $item['body'] : $item['body'],
                                        $item['error'],
                                )
                        );
                }
                fclose( $out );
                exit;
        }

        /**
         * Usage & billing (AJAX, cached 5 min).
         *
         * The four Uniom endpoints are fetched in PARALLEL via the bundled
         * Requests library — sequential calls measured ~22s from Iran-adjacent
         * hosts; parallel cuts the wait to the slowest single call.
         */
        public static function ajax_usage() {
                self::guard();

                if ( ! Uniom_Connect_Settings::has_account_access() ) {
                        wp_send_json_error( array( 'message' => __( 'No PAT connected.', 'uniom-connect' ) ) );
                }

                $cached = get_transient( 'unium_connect_usage_cache' );
                if ( is_array( $cached ) ) {
                        wp_send_json_success( $cached );
                }

                $account = Uniom_Connect_Account::instance();
                $pat     = Uniom_Connect_Settings::get_pat();
                $base    = $account->base_url();
                $auth    = array(
                        'Accept'        => 'application/json',
                        'Authorization' => 'apikey ' . $pat,
                );

                $endpoints = array(
                        'me'       => '/user/me',
                        'usage'    => '/user/usage',
                        'wallet'   => '/user/wallet',
                        'accounts' => '/user/usage/accounts',
                        'plans'    => '/plans',
                );

                $results = array();

                if ( class_exists( '\WpOrg\Requests\Requests' ) ) {
                        $requests = array();
                        foreach ( $endpoints as $key => $path ) {
                                $requests[ $key ] = array(
                                        'url'     => $base . $path,
                                        'headers' => $auth,
                                        // Short on purpose: this call renders the dashboard
                                        // usage card — a hung link must not spin the card
                                        // for the full 20s the sequential path would take.
                                        'timeout' => 8,
                                );
                        }
                        try {
                                $multi = \WpOrg\Requests\Requests::request_multiple(
                                        $requests,
                                        array(
                                                'timeout'          => 8,
                                                // The PAT rides in the Authorization header:
                                                // a redirect must never forward it elsewhere.
                                                'follow_redirects' => false,
                                                'redirects'        => 0,
                                        )
                                );
                                foreach ( $multi as $key => $response ) {
                                        if ( ! is_object( $response ) ) {
                                                continue;
                                        }
                                        // body is a public property on every Requests version.
                                        $body = isset( $response->body ) ? (string) $response->body : '';
                                        if ( isset( $response->status_code ) && (int) $response->status_code >= 400 ) {
                                                continue; // Let the sequential fallback report the error.
                                        }
                                        $decoded = json_decode( $body, true );
                                        if ( is_array( $decoded ) ) {
                                                $results[ $key ] = $decoded;
                                        }
                                }
                        } catch ( Exception $e ) {
                                $results = array(); // Fall through to sequential below.
                        }
                }

                // Sequential fallback (old WP or parallel failed) — only missing keys.
                foreach ( $endpoints as $key => $path ) {
                        if ( isset( $results[ $key ] ) ) {
                                continue;
                        }
                        $call = $account->request( 'GET', $path, array( 'pat' => $pat ) );
                        if ( ! is_wp_error( $call ) ) {
                                $results[ $key ] = $call;
                        }
                }

                if ( ! isset( $results['me'] ) ) {
                        wp_send_json_error( array( 'message' => __( 'Could not reach the Uniom API.', 'uniom-connect' ) ) );
                }

                $me       = $results['me'];
                $plan_all = array();
                if ( isset( $results['plans']['plans'] ) && is_array( $results['plans']['plans'] ) ) {
                        $plan_all = $results['plans']['plans'];
                } elseif ( isset( $results['plans'] ) && is_array( $results['plans'] ) ) {
                        $plan_all = $results['plans'];
                }

                // Match the account's plan tier to the documented display name.
                $plan = null;
                foreach ( $plan_all as $candidate ) {
                        if ( ! is_array( $candidate ) || empty( $candidate['name'] ) ) {
                                continue;
                        }
                        if ( isset( $me['plan_name'] ) && (string) $me['plan_name'] === (string) $candidate['name'] ) {
                                $plan = $candidate;
                                break;
                        }
                        if ( empty( $me['plan_name'] ) && ! empty( $candidate['recommended'] ) ) {
                                $plan = $candidate;
                        }
                }
                if ( ! $plan ) {
                        $fallback = array(
                                'free'     => 'رایگان',
                                'standard' => 'رشد',
                        );
                        $slug     = isset( $me['plan_name'] ) ? (string) $me['plan_name'] : '';
                        $plan     = array(
                                'name'         => $slug,
                                'display_name' => isset( $fallback[ $slug ] ) ? $fallback[ $slug ] : $slug,
                                'currency'     => 'تومان',
                        );
                }

                $accounts = isset( $results['accounts']['accounts'] ) ? $results['accounts']['accounts'] : array();
                foreach ( $accounts as &$account_row ) {
                        if ( isset( $account_row['phone'] ) ) {
                                $account_row['phone'] = Uniom_Connect_Api::short_phone( $account_row['phone'] );
                        }
                }
                unset( $account_row );

                $data = array(
                        'me'          => $me,
                        'usage'       => isset( $results['usage'] ) ? $results['usage'] : null,
                        'wallet'      => isset( $results['wallet'] ) ? $results['wallet'] : null,
                        'accounts'    => $accounts,
                        'plan'        => array(
                                'name'                  => isset( $plan['name'] ) ? (string) $plan['name'] : '',
                                'display_name'          => isset( $plan['display_name'] ) ? (string) $plan['display_name'] : '',
                                'currency'              => isset( $plan['currency'] ) ? (string) $plan['currency'] : '',
                                'monthly_message_limit' => array_key_exists( 'monthly_message_limit', $plan ) ? $plan['monthly_message_limit'] : null,
                                'message_normal_usage_cap' => isset( $plan['message_normal_usage_cap'] ) ? $plan['message_normal_usage_cap'] : null,
                                'message_cap_is_soft'   => ! empty( $plan['message_cap_is_soft'] ),
                                'pricing_model'         => isset( $plan['pricing_model'] ) ? (string) $plan['pricing_model'] : '',
                                'price_display'         => isset( $plan['price_display'] ) ? (string) $plan['price_display'] : '',
                        ),
                        'fetched_at'  => current_time( 'mysql' ),
                );

                set_transient( 'unium_connect_usage_cache', $data, 5 * MINUTE_IN_SECONDS );
                wp_send_json_success( $data );
        }

        /**
         * Connection status (AJAX): getMe + webhook info + queue stats.
         */
        public static function ajax_connection() {
                self::guard();

                $api = Uniom_Connect_Api::instance();
                $me  = $api->get_me();

                if ( is_wp_error( $me ) ) {
                        wp_send_json_success(
                                array(
                                        'ok'     => false,
                                        'error'  => $me->get_error_message(),
                                        'queue'  => Uniom_Connect_Queue::counts(),
                                )
                        );
                }

                // Refresh cached identity.
                Uniom_Connect_Settings::set(
                        array(
                                'bot_identity'     => isset( $me['first_name'] ) ? $me['first_name'] : '',
                                'bot_identity_id'  => isset( $me['id'] ) ? (int) $me['id'] : 0,
                        )
                );

                $webhook = $api->get_webhook_info();
                wp_send_json_success(
                        array(
                                'ok'       => true,
                                'identity' => $me,
                                'webhook'  => is_wp_error( $webhook ) ? null : $webhook,
                                'queue'    => Uniom_Connect_Queue::counts(),
                        )
                );
        }

        /**
         * Manually pump the queue (AJAX, for the impatient).
         */
        public static function ajax_queue_process() {
                self::guard();
                $stats = Uniom_Connect_Queue::process( 20 );
                wp_send_json_success( array( 'stats' => $stats ) );
        }
}
