<?php
/**
 * Setup wizard + linked-accounts manager.
 *
 * Wizard (shown until connected):
 *   1. Connect   — phone+OTP login, paste PAT, or paste API key
 *   2. Token     — automatic: a PAT is created for the site
 *   3. Account   — pick the messenger account (or link a new one inline)
 *   4. Key       — automatic: an API key is created & verified (getMe)
 *   5. Targets   — pick team chats & default channel, send a test, finish
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Wizard {

        /**
         * Wire AJAX.
         */
        public static function init() {
                add_action( 'wp_ajax_unium_wizard_send_otp', array( __CLASS__, 'ajax_send_otp' ) );
                add_action( 'wp_ajax_unium_wizard_verify_otp', array( __CLASS__, 'ajax_verify_otp' ) );
                add_action( 'wp_ajax_unium_wizard_save_pat', array( __CLASS__, 'ajax_save_pat' ) );
                add_action( 'wp_ajax_unium_wizard_save_key', array( __CLASS__, 'ajax_save_key' ) );
                add_action( 'wp_ajax_unium_wizard_credentials', array( __CLASS__, 'ajax_credentials' ) );
                add_action( 'wp_ajax_unium_wizard_platforms', array( __CLASS__, 'ajax_platforms' ) );
                add_action( 'wp_ajax_unium_wizard_link_start', array( __CLASS__, 'ajax_link_start' ) );
                add_action( 'wp_ajax_unium_wizard_link_verify', array( __CLASS__, 'ajax_link_verify' ) );
                add_action( 'wp_ajax_unium_wizard_link_bot', array( __CLASS__, 'ajax_link_bot' ) );
                add_action( 'wp_ajax_unium_wizard_select_credential', array( __CLASS__, 'ajax_select_credential' ) );
                add_action( 'wp_ajax_unium_wizard_finish', array( __CLASS__, 'ajax_finish' ) );
                add_action( 'wp_ajax_unium_accounts_delete', array( __CLASS__, 'ajax_accounts_delete' ) );
                add_action( 'wp_ajax_unium_accounts_test', array( __CLASS__, 'ajax_accounts_test' ) );
                add_action( 'wp_ajax_unium_accounts_enable', array( __CLASS__, 'ajax_accounts_enable' ) );
                add_action( 'wp_ajax_unium_accounts_enable_all', array( __CLASS__, 'ajax_accounts_enable_all' ) );
                add_action( 'wp_ajax_unium_disconnect', array( __CLASS__, 'ajax_disconnect' ) );
                add_action( 'wp_ajax_unium_inbox_threads', array( __CLASS__, 'ajax_inbox_threads' ) );
                add_action( 'wp_ajax_unium_inbox_messages', array( __CLASS__, 'ajax_inbox_messages' ) );
                add_action( 'wp_ajax_unium_inbox_reply', array( __CLASS__, 'ajax_inbox_reply' ) );
                add_action( 'wp_ajax_unium_webhook_set', array( __CLASS__, 'ajax_webhook_set' ) );
                add_action( 'wp_ajax_unium_inbox_self_updates', array( __CLASS__, 'ajax_inbox_self_updates' ) );
                add_action( 'wp_ajax_unium_inbox_sync', array( __CLASS__, 'ajax_inbox_sync' ) );
                add_action( 'wp_ajax_unium_directory_sync', array( __CLASS__, 'ajax_directory_sync' ) );
                add_action( 'wp_ajax_unium_directory_search', array( __CLASS__, 'ajax_directory_search' ) );
        }

        private static function guard() {
                check_ajax_referer( 'uniom_admin', 'nonce' );
                if ( ! current_user_can( 'manage_options' ) ) {
                        wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
                }
        }

        /* ---------------------------------------------------------------------
         * Wizard markup.
         * ------------------------------------------------------------------- */

        /**
         * Full-screen wizard.
         */
        public static function render_wizard() {
                $pat_set = Uniom_Connect_Settings::has_account_access();
                ?>
                <div class="wrap uniom-wrap uniom-wizard" dir="auto">
                        <header class="uniom-header uniom-wizard-header">
                                <div class="uniom-brand">
                                        <img class="uniom-logo" src="<?php echo esc_url( Uniom_Connect_Admin::brand_logo_url() ); ?>" alt="Uniom" width="46" height="46" />
                                        <div>
                                                <h1><?php esc_html_e( 'Uniom Connect', 'uniom-connect' ); ?></h1>
                                                <p class="uniom-tagline">
                                                        <span class="uniom-i18n-fa">یونیوم — یک اتصال، همه پیام‌رسان‌ها: ایتا، بله، سروش‌پلاس، تلگرام و…</span>
                                                        <span class="uniom-i18n-en">Uniom — one connection for every messenger: Eitaa, Bale, Soroush Plus, Telegram &amp; more</span>
                                                </p>
                                        </div>
                                </div>
                        </header>

                        <ol class="uniom-steps" data-step-labels>
                                <li data-step="1" class="is-active"><span>۱</span><?php esc_html_e( 'Connect', 'uniom-connect' ); ?></li>
                                <li data-step="2"><span>۲</span><?php esc_html_e( 'Secure token', 'uniom-connect' ); ?></li>
                                <li data-step="3"><span>۳</span><?php esc_html_e( 'Messenger', 'uniom-connect' ); ?></li>
                                <li data-step="4"><span>۴</span><?php esc_html_e( 'API key', 'uniom-connect' ); ?></li>
                                <li data-step="5"><span>۵</span><?php esc_html_e( 'Targets', 'uniom-connect' ); ?></li>
                        </ol>

                        <div class="uniom-content">
                                <!-- Step 1: connect method -->
                                <section class="uniom-card uniom-step" data-step-panel="1">
                                        <h2><?php esc_html_e( 'How do you want to connect?', 'uniom-connect' ); ?></h2>
                                        <div class="uniom-choice-grid">
                                                <button type="button" class="uniom-choice is-selected" data-method="login">
                                                        <strong><?php esc_html_e( 'Log in with phone', 'uniom-connect' ); ?></strong>
                                                        <span><?php esc_html_e( 'Receive a verification code by SMS — we create everything for you automatically. Full features.', 'uniom-connect' ); ?></span>
                                                </button>
                                                <button type="button" class="uniom-choice" data-method="pat">
                                                        <strong><?php esc_html_e( 'Paste a personal token (PAT)', 'uniom-connect' ); ?></strong>
                                                        <span><?php esc_html_e( 'Created in the Uniom dashboard → Settings → API tokens. Full features.', 'uniom-connect' ); ?></span>
                                                </button>
                                                <button type="button" class="uniom-choice" data-method="key">
                                                        <strong><?php esc_html_e( 'Paste an API key', 'uniom-connect' ); ?></strong>
                                                        <span><?php esc_html_e( 'Already have a uniom_… key? Fastest, but account & billing panels stay off.', 'uniom-connect' ); ?></span>
                                                </button>
                                        </div>

                                        <div class="uniom-method-panel" data-panel="login">
                                                <div class="uniom-field">
                                                        <span class="uniom-label"><?php esc_html_e( 'Your Uniom phone number', 'uniom-connect' ); ?></span>
                                                        <input type="tel" id="uniom-login-phone" class="uniom-input" placeholder="0912 345 6789" autocomplete="tel" dir="ltr">
                                                </div>
                                                <button type="button" class="button button-primary" id="uniom-send-otp"><?php esc_html_e( 'Send verification code', 'uniom-connect' ); ?></button>
                                                <div class="uniom-otp-row" hidden>
                                                        <div class="uniom-field">
                                                                <span class="uniom-label"><?php esc_html_e( 'Verification code', 'uniom-connect' ); ?></span>
                                                                <input type="text" id="uniom-otp-code" class="uniom-input uniom-otp" inputmode="numeric" placeholder="------" dir="ltr">
                                                        </div>
                                                        <button type="button" class="button button-primary" id="uniom-verify-otp"><?php esc_html_e( 'Verify & continue', 'uniom-connect' ); ?></button>
                                                </div>
                                        </div>

                                        <div class="uniom-method-panel" data-panel="pat" hidden>
                                                <div class="uniom-field">
                                                        <span class="uniom-label"><?php esc_html_e( 'Personal access token', 'uniom-connect' ); ?></span>
                                                        <input type="password" id="uniom-pat-input" class="uniom-input" placeholder="pat_…" dir="ltr">
                                                </div>
                                                <button type="button" class="button button-primary" id="uniom-save-pat"><?php esc_html_e( 'Save token & continue', 'uniom-connect' ); ?></button>
                                        </div>

                                        <div class="uniom-method-panel" data-panel="key" hidden>
                                                <div class="uniom-field">
                                                        <span class="uniom-label"><?php esc_html_e( 'API key', 'uniom-connect' ); ?></span>
                                                        <input type="password" id="uniom-key-input" class="uniom-input" placeholder="uniom_…" dir="ltr">
                                                </div>
                                                <button type="button" class="button button-primary" id="uniom-save-key"><?php esc_html_e( 'Save key & finish', 'uniom-connect' ); ?></button>
                                        </div>

                                        <div class="uniom-inline-result" id="uniom-step1-result" aria-live="polite"></div>
                                </section>

                                <!-- Step 2: PAT (automatic or done) -->
                                <section class="uniom-card uniom-step" data-step-panel="2" hidden>
                                        <h2><?php esc_html_e( 'Secure site token', 'uniom-connect' ); ?></h2>
                                        <div id="uniom-step2-body">
                                                <p class="uniom-muted"><?php esc_html_e( 'A dedicated personal token is being created for this website — it can be revoked independently of your other sessions.', 'uniom-connect' ); ?></p>
                                        </div>
                                </section>

                                <!-- Step 3: messenger account -->
                                <section class="uniom-card uniom-step" data-step-panel="3" hidden>
                                        <h2><?php esc_html_e( 'Which messenger should send your notifications?', 'uniom-connect' ); ?></h2>
                                        <div id="uniom-credentials-list" class="uniom-credentials">
                                                <p class="uniom-loading"><span class="spinner is-active"></span></p>
                                        </div>
                                        <details class="uniom-add-account" id="uniom-add-account">
                                                <summary><?php esc_html_e( '+ Link another messenger account', 'uniom-connect' ); ?></summary>
                                                <div class="uniom-add-account-body">
                                                        <select id="uniom-link-platform" class="uniom-select"></select>
                                                        <div id="uniom-link-form"></div>
                                                </div>
                                        </details>
                                        <div class="uniom-inline-result" id="uniom-step3-result" aria-live="polite"></div>
                                </section>

                                <!-- Step 4: API key -->
                                <section class="uniom-card uniom-step" data-step-panel="4" hidden>
                                        <h2><?php esc_html_e( 'Messaging key', 'uniom-connect' ); ?></h2>
                                        <div id="uniom-step4-body">
                                                <p class="uniom-muted"><?php esc_html_e( 'A dedicated uniom_ key is being created and bound to the selected messenger account.', 'uniom-connect' ); ?></p>
                                        </div>
                                </section>

                                <!-- Step 5: targets -->
                                <section class="uniom-card uniom-step" data-step-panel="5" hidden>
                                        <h2><?php esc_html_e( 'Pick your notification targets', 'uniom-connect' ); ?></h2>
                                        <div class="uniom-field">
                                                <span class="uniom-label"><?php esc_html_e( 'Team chats (order alerts)', 'uniom-connect' ); ?></span>
                                                <div class="uniom-chat-picker" data-picker="wizard_admin">
                                                        <div class="uniom-chat-picker-selected" data-selected-chats="<?php echo esc_attr( wp_json_encode( (array) Uniom_Connect_Settings::get( 'admin_chats', array() ) ) ); ?>"></div>
                                                        <div class="uniom-chat-picker-controls">
                                                                <input type="search" class="uniom-input" data-chat-search placeholder="<?php esc_attr_e( 'Search channels, groups, chats…', 'uniom-connect' ); ?>">
                                                                <div class="uniom-chat-picker-results" data-chat-results hidden></div>
                                                        </div>
                                                </div>
                                        </div>
                                        <div class="uniom-field">
                                                <span class="uniom-label"><?php esc_html_e( 'Default channel (content announcements)', 'uniom-connect' ); ?></span>
                                                <select id="uniom-default-channel" class="uniom-select"></select>
                                        </div>
                                        <div class="uniom-inline-result" id="uniom-step5-result" aria-live="polite"></div>
                                        <div class="uniom-actions">
                                                <button type="button" class="button button-primary button-hero" id="uniom-finish" <?php disabled( ! $pat_set && ! Uniom_Connect_Settings::is_connected() ); ?>>
                                                        <?php esc_html_e( 'Send a test message & finish', 'uniom-connect' ); ?>
                                                </button>
                                        </div>
                                </section>
                        </div>
                </div>
                <?php
        }

        /* ---------------------------------------------------------------------
         * Accounts tab (post-setup).
         * ------------------------------------------------------------------- */

        /**
         * Accounts manager tab.
         */
        public static function render_accounts_manager() {
                if ( ! Uniom_Connect_Settings::has_account_access() ) {
                        echo '<section class="uniom-card"><h2>' . esc_html__( 'Account management', 'uniom-connect' ) . '</h2>'
                                . '<p class="uniom-muted">' . esc_html__( 'You connected with a bare API key. Reconnect via phone login (or a PAT) to manage linked messenger accounts from here.', 'uniom-connect' ) . '</p></section>';
                        return;
                }
                ?>
                <section class="uniom-card">
                        <h2><?php esc_html_e( 'Linked messenger accounts', 'uniom-connect' ); ?></h2>
                        <p class="uniom-muted"><?php esc_html_e( 'Every account with a key also feeds the Inbox. “Sending from this” is the account that WooCommerce alerts and channel posts use.', 'uniom-connect' ); ?></p>
                        <div class="uniom-accounts-toolbar">
                                <button type="button" class="button" id="uniom-accounts-enable-all"><?php esc_html_e( 'Enable inbox for all accounts', 'uniom-connect' ); ?></button>
                        </div>
                        <div id="uniom-credentials-list" class="uniom-credentials">
                                <p class="uniom-loading"><span class="spinner is-active"></span></p>
                        </div>
                        <details class="uniom-add-account" id="uniom-add-account">
                                <summary><?php esc_html_e( '+ Link another messenger account', 'uniom-connect' ); ?></summary>
                                <div class="uniom-add-account-body">
                                        <select id="uniom-link-platform" class="uniom-select"></select>
                                        <div id="uniom-link-form"></div>
                                </div>
                        </details>
                        <div class="uniom-inline-result" id="uniom-accounts-result" aria-live="polite"></div>
                </section>
                <p class="uniom-hint">
                        <?php esc_html_e( 'Adding or removing accounts here talks to Uniom directly — your messengers stay connected even when this plugin is off.', 'uniom-connect' ); ?>
                </p>
                <?php
        }

        /* =====================================================================
         * AJAX: login & PAT.
         * =================================================================== */

        /**
         * Step 1: send OTP.
         */
        public static function ajax_send_otp() {
                self::guard();

                $phone_raw = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
                $phone     = Uniom_Connect_Api::normalize_phone( $phone_raw );
                if ( ! $phone ) {
                        wp_send_json_error( array( 'message' => __( 'Enter a valid phone number.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->send_otp( $phone );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                // Remember phone + client marker for the verify step (short-lived).
                set_transient(
                        'uniom_wizard_otp_' . get_current_user_id(),
                        array(
                                'phone'      => $phone,
                                'client_id'  => isset( $result['client_id'] ) ? (string) $result['client_id'] : '',
                                'expires'    => time() + (int) ( isset( $result['expires_in'] ) ? $result['expires_in'] : 120 ),
                        ),
                        5 * MINUTE_IN_SECONDS
                );

                wp_send_json_success(
                        array(
                                'message'  => isset( $result['message'] ) ? $result['message'] : __( 'Code sent.', 'uniom-connect' ),
                                'expires'  => isset( $result['expires_in'] ) ? (int) $result['expires_in'] : 120,
                        )
                );
        }

        /**
         * Step 1→2: verify OTP → login → create the site PAT.
         */
        public static function ajax_verify_otp() {
                self::guard();

                $otp = isset( $_POST['otp'] ) ? sanitize_text_field( wp_unslash( $_POST['otp'] ) ) : '';
                $state = get_transient( 'uniom_wizard_otp_' . get_current_user_id() );

                if ( ! is_array( $state ) || empty( $state['phone'] ) ) {
                        wp_send_json_error( array( 'message' => __( 'Session expired — request a new code.', 'uniom-connect' ) ) );
                }
                if ( '' === $otp ) {
                        wp_send_json_error( array( 'message' => __( 'Enter the code you received.', 'uniom-connect' ) ) );
                }

                $account = Uniom_Connect_Account::instance();
                $login   = $account->login( $state['phone'], $otp, isset( $state['client_id'] ) ? $state['client_id'] : '' );
                if ( is_wp_error( $login ) || empty( $login['access_token'] ) ) {
                        wp_send_json_error(
                                array(
                                        'message' => is_wp_error( $login )
                                                ? $login->get_error_message()
                                                : __( 'Login failed — wrong code?', 'uniom-connect' ),
                                )
                        );
                }

                delete_transient( 'uniom_wizard_otp_' . get_current_user_id() );

                // Auto-create the site PAT.
                $pat_name = 'WordPress — ' . preg_replace( '/[^\w\s\-\.\(\)]/u', '', get_bloginfo( 'name' ) );
                $pat      = $account->create_pat(
                        $login['access_token'],
                        '',
                        $pat_name,
                        Uniom_Connect_Account::wizard_scopes(),
                        365
                );

                if ( is_wp_error( $pat ) || empty( $pat['token'] ) ) {
                        wp_send_json_error(
                                array(
                                        'message' => is_wp_error( $pat )
                                                ? $pat->get_error_message()
                                                : __( 'Could not create the site token.', 'uniom-connect' ),
                                )
                        );
                }

                Uniom_Connect_Settings::set_pat(
                        $pat['token'],
                        array(
                                'pat_id'         => isset( $pat['id'] ) ? (int) $pat['id'] : 0,
                                'pat_expires_at' => isset( $pat['expires_at'] ) ? (string) $pat['expires_at'] : '',
                                'account_phone'  => isset( $login['phone'] ) ? (string) $login['phone'] : '',
                                'user_id'        => isset( $login['user_id'] ) ? (int) $login['user_id'] : 0,
                        )
                );
                Uniom_Connect_Settings::set( 'account_phone', isset( $login['phone'] ) ? (string) $login['phone'] : '' );

                wp_send_json_success(
                        array(
                                'message'   => __( 'Logged in. A dedicated token for this site was created.', 'uniom-connect' ),
                                'pat_name'  => isset( $pat['name'] ) ? $pat['name'] : '',
                                'expires'   => isset( $pat['expires_at'] ) ? $pat['expires_at'] : '',
                        )
                );
        }

        /**
         * Step 1 (alt): paste a PAT.
         */
        public static function ajax_save_pat() {
                self::guard();

                $pat = isset( $_POST['pat'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['pat'] ) ) ) : '';
                if ( 0 !== strpos( $pat, 'pat_' ) ) {
                        wp_send_json_error( array( 'message' => __( 'Tokens start with pat_.', 'uniom-connect' ) ) );
                }

                $me = Uniom_Connect_Account::instance()->get_me( $pat );
                if ( is_wp_error( $me ) ) {
                        wp_send_json_error( array( 'message' => $me->get_error_message() ) );
                }

                Uniom_Connect_Settings::set_pat( $pat );

                wp_send_json_success( array( 'message' => __( 'Token verified and saved.', 'uniom-connect' ) ) );
        }

        /**
         * Step 1 (alt): paste a bare API key.
         */
        public static function ajax_save_key() {
                self::guard();

                $key = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
                if ( 0 !== strpos( $key, 'uniom_' ) ) {
                        wp_send_json_error( array( 'message' => __( 'API keys start with uniom_.', 'uniom-connect' ) ) );
                }

                $me = Uniom_Connect_Api::instance()->with_key( $key )->get_me();
                if ( is_wp_error( $me ) ) {
                        wp_send_json_error( array( 'message' => $me->get_error_message() ) );
                }

                Uniom_Connect_Settings::set_api_key( $key );
                Uniom_Connect_Settings::set(
                        array(
                                'bot_identity'    => isset( $me['first_name'] ) ? $me['first_name'] : '',
                                'bot_identity_id' => isset( $me['id'] ) ? (int) $me['id'] : 0,
                                'connected_at'    => current_time( 'mysql' ),
                        )
                );

                wp_send_json_success(
                        array(
                                'message'  => __( 'Key verified — connected in limited mode.', 'uniom-connect' ),
                                'identity' => isset( $me['first_name'] ) ? $me['first_name'] : '',
                        )
                );
        }

        /* =====================================================================
         * AJAX: credentials & linking.
         * =================================================================== */

        /**
         * Account card (shared by the wizard and the Accounts tab).
         *
         * @param array $view     Account view from Uniom_Connect_Accounts::views().
         * @param bool  $selected Is this the default sending account?
         * @return string HTML.
         */
        private static function credential_card( $view, $selected ) {
                $id       = isset( $view['id'] ) ? (int) $view['id'] : 0;
                $platform = isset( $view['platform'] ) ? (string) $view['platform'] : '';
                $icon     = self::platform_badge( $platform );
                $display  = isset( $view['platform_label'] ) && '' !== $view['platform_label']
                        ? $view['platform_label']
                        : Uniom_Connect_Woo::platform_display_name( $platform );
                $phone    = isset( $view['phone_masked'] ) ? (string) $view['phone_masked'] : '';
                $on       = ! empty( $view['is_on'] );
                $reauth   = ! empty( $view['needs_reauth'] );
                $has_key  = ! empty( $view['has_key'] );

                $badges = '';
                if ( $selected ) {
                        $badges .= '<span class="uniom-pill uniom-pill-active">' . esc_html__( 'Sending from this', 'uniom-connect' ) . '</span>';
                }
                $badges .= $on
                        ? '<span class="uniom-pill uniom-pill-on">' . esc_html__( 'online', 'uniom-connect' ) . '</span>'
                        : '<span class="uniom-pill uniom-pill-off">' . esc_html__( 'offline', 'uniom-connect' ) . '</span>';
                $badges .= $has_key
                        ? '<span class="uniom-pill uniom-pill-key">' . esc_html__( 'inbox on', 'uniom-connect' ) . '</span>'
                        : '<span class="uniom-pill uniom-pill-warn">' . esc_html__( 'inbox off', 'uniom-connect' ) . '</span>';
                if ( $reauth ) {
                        $badges .= '<span class="uniom-pill uniom-pill-warn">' . esc_html__( 'needs re-login', 'uniom-connect' ) . '</span>';
                }

                $actions = '<button type="button" class="button button-small" data-cred-test="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Test', 'uniom-connect' ) . '</button>';
                if ( ! $has_key ) {
                        $actions .= '<button type="button" class="button button-small" data-cred-enable="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Enable inbox', 'uniom-connect' ) . '</button>';
                }
                if ( ! $selected ) {
                        $actions .= '<button type="button" class="button button-small" data-cred-select="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Use this', 'uniom-connect' ) . '</button>';
                }
                $actions .= '<button type="button" class="button button-small button-link-delete" data-cred-delete="' . esc_attr( (string) $id ) . '">' . esc_html__( 'Unlink', 'uniom-connect' ) . '</button>';

                return '<div class="uniom-credential' . ( $selected ? ' is-selected' : '' ) . '" data-credential-id="' . esc_attr( (string) $id ) . '">'
                        . $icon
                        . '<div class="uniom-credential-info">'
                        . '<strong>' . esc_html( $display ) . '</strong>'
                        . '<span class="uniom-credential-phone">' . esc_html( $phone ) . '</span>'
                        . '<span class="uniom-credential-badges">' . $badges . '</span>'
                        . '</div>'
                        . '<div class="uniom-credential-actions">' . $actions . '</div>'
                        . '</div>';
        }

        /**
         * Platform badge for a credential card: the official messenger logo
         * (same asset set as the Uniom dashboard) on a white chip, falling
         * back to a brand-colored initial for platforms without an official
         * icon (e.g. Basalam).
         *
         * @param string $platform Slug.
         * @return string HTML.
         */
        public static function platform_badge( $platform ) {
                $icon = Uniom_Connect_Admin::platform_icon_url( $platform );
                if ( '' !== $icon ) {
                        $display = Uniom_Connect_Woo::platform_display_name( $platform );
                        return '<img class="uniom-platform-badge is-logo" src="' . esc_url( $icon ) . '" alt="' . esc_attr( $display ) . '" width="42" height="42" loading="lazy" />';
                }

                static $colors = array(
                        'eitaa'       => '#f25e23',
                        'bale'        => '#00b14f',
                        'soroushplus' => '#f59e0b',
                        'telegram'    => '#229ed9',
                        'rubika'      => '#e6006f',
                        'whatsapp'    => '#25d366',
                        'instagram'   => '#c13584',
                        'basalam'     => '#ff6b35',
                );
                $color = isset( $colors[ $platform ] ) ? $colors[ $platform ] : '#2563eb';
                $initial = strtoupper( function_exists( 'mb_substr' ) ? mb_substr( $platform, 0, 1 ) : substr( $platform, 0, 1 ) );
                return '<span class="uniom-platform-badge" style="--uniom-badge:' . esc_attr( $color ) . '">' . esc_html( $initial ) . '</span>';
        }

        /**
         * List credentials (AJAX).
         */
        public static function ajax_credentials() {
                self::guard();

                $pat   = Uniom_Connect_Settings::get_pat();
                $error = '';

                if ( $pat ) {
                        $sync = Uniom_Connect_Accounts::sync_from_uniom( $pat );
                        if ( is_wp_error( $sync ) ) {
                                // Live call failed — still show the stored registry
                                // so the tab stays usable during an outage.
                                $error = $sync->get_error_message();
                        }
                }

                $views       = Uniom_Connect_Accounts::views();
                $selected_id = (int) Uniom_Connect_Settings::get_default_credential_id();

                $html = '';
                foreach ( $views as $view ) {
                        $html .= self::credential_card( $view, (int) $view['id'] === $selected_id );
                }
                if ( '' === $html ) {
                        $html = '<p class="uniom-muted">' . esc_html__( 'No messenger accounts linked yet — add one below.', 'uniom-connect' ) . '</p>';
                }

                // Whitelist what reaches the browser: ids, labels and states —
                // phones masked, nothing else from the raw API payload.
                $safe = array();
                foreach ( $views as $view ) {
                        $safe[] = array(
                                'id'           => (int) $view['id'],
                                'platform'     => (string) $view['platform'],
                                'display'      => (string) $view['platform_label'],
                                'phone'        => (string) $view['phone_masked'],
                                'is_active'    => (bool) $view['is_active'],
                                'is_on'        => (bool) $view['is_on'],
                                'needs_reauth' => (bool) $view['needs_reauth'],
                                'has_key'      => (bool) $view['has_key'],
                                'is_default'   => (bool) $view['is_default'],
                        );
                }

                wp_send_json_success(
                        array(
                                'html'        => $html,
                                'credentials' => $safe,
                                'selected_id' => $selected_id,
                                'health'      => Uniom_Connect_Accounts::health(),
                                'warning'     => $error,
                                'can_sync'    => (bool) $pat,
                        )
                );
        }

        /**
         * Platforms list for the add-account dropdown (AJAX).
         */
        public static function ajax_platforms() {
                self::guard();

                $pat = Uniom_Connect_Settings::get_pat();
                $result = Uniom_Connect_Account::instance()->get_platforms( $pat );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $platforms = isset( $result['platforms'] ) ? (array) $result['platforms'] : array();
                $out = array();
                foreach ( $platforms as $p ) {
                        if ( empty( $p['enabled'] ) ) {
                                continue;
                        }
                        $out[] = array(
                                'name'         => isset( $p['name'] ) ? (string) $p['name'] : '',
                                'display_name' => isset( $p['display_name'] ) ? (string) $p['display_name'] : '',
                                'auth_types'   => isset( $p['auth_types'] ) && is_array( $p['auth_types'] ) ? $p['auth_types'] : array(),
                        );
                }

                wp_send_json_success( array( 'platforms' => $out ) );
        }

        /**
         * Start linking a new messenger (AJAX).
         */
        public static function ajax_link_start() {
                self::guard();

                $pat      = Uniom_Connect_Settings::get_pat();
                $platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
                $phone    = isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
                $method   = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';

                if ( ! $pat || '' === $platform ) {
                        wp_send_json_error( array( 'message' => __( 'Choose a platform first.', 'uniom-connect' ) ) );
                }

                $normalized = $phone ? Uniom_Connect_Api::normalize_phone( $phone ) : '';
                $result = Uniom_Connect_Account::instance()->link_start( $pat, $platform, $normalized ? $normalized : $phone, $method );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                // Stash the session for verify.
                set_transient(
                        'uniom_link_' . get_current_user_id(),
                        array(
                                'platform'   => $platform,
                                'session_id' => isset( $result['session_id'] ) ? (string) $result['session_id'] : '',
                                'expires'    => time() + (int) ( isset( $result['expires_in'] ) ? $result['expires_in'] : 300 ),
                        ),
                        10 * MINUTE_IN_SECONDS
                );

                wp_send_json_success( array( 'link' => $result ) );
        }

        /**
         * Verify a linking session (AJAX).
         */
        public static function ajax_link_verify() {
                self::guard();

                $pat      = Uniom_Connect_Settings::get_pat();
                $otp      = isset( $_POST['otp'] ) ? sanitize_text_field( wp_unslash( $_POST['otp'] ) ) : '';
                $password = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
                $make_default = ! empty( $_POST['make_default'] );
                $state    = get_transient( 'uniom_link_' . get_current_user_id() );

                if ( ! $pat || ! is_array( $state ) || empty( $state['session_id'] ) ) {
                        wp_send_json_error( array( 'message' => __( 'Linking session expired — start again.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->link_verify( $pat, $state['platform'], $state['session_id'], $otp, $password );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $credential_id = ! empty( $result['credential_id'] ) ? (int) $result['credential_id'] : 0;
                if ( $credential_id ) {
                        delete_transient( 'uniom_link_' . get_current_user_id() );

                        Uniom_Connect_Accounts::sync_from_uniom( $pat );
                        $key = Uniom_Connect_Accounts::ensure_key( $credential_id, $pat );
                        if ( ! is_wp_error( $key ) && $make_default ) {
                                Uniom_Connect_Settings::set_default_account( $credential_id );
                        }
                }

                wp_send_json_success(
                        array(
                                'verify'        => $result,
                                'credential_id' => $credential_id,
                        )
                );
        }

        /**
         * Link a bot-token platform (telegram/bale/rubika/soroushplus bots).
         */
        public static function ajax_link_bot() {
                self::guard();

                $pat      = Uniom_Connect_Settings::get_pat();
                $platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
                $token    = isset( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['token'] ) ) ) : '';

                if ( ! $pat || '' === $platform || '' === $token ) {
                        wp_send_json_error( array( 'message' => __( 'Enter the bot token first.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->link_bot( $pat, $platform, $token );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                wp_send_json_success( array( 'link' => $result ) );
        }

        /**
         * Select which account sends events (AJAX). Existing keys are reused.
         */
        public static function ajax_select_credential() {
                self::guard();

                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( ! $credential_id ) {
                        wp_send_json_error( array( 'message' => __( 'Invalid selection.', 'uniom-connect' ) ) );
                }

                $me = Uniom_Connect_Accounts::set_default( $credential_id );
                if ( is_wp_error( $me ) ) {
                        wp_send_json_error( array( 'message' => $me->get_error_message() ) );
                }

                wp_send_json_success(
                        array(
                                'message'     => __( 'Messenger selected — messages from this site use it now.', 'uniom-connect' ),
                                'identity'    => $me,
                                'selected_id' => $credential_id,
                        )
                );
        }

        /**
         * Wizard finish (AJAX): save admin chats + default channel + test send.
         */
        public static function ajax_finish() {
                self::guard();

                $chats   = isset( $_POST['chats'] ) ? array_map( 'strval', (array) $_POST['chats'] ) : array();
                $channel = isset( $_POST['default_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['default_channel'] ) ) : '';

                Uniom_Connect_Settings::set(
                        array(
                                'admin_chats'     => array_values( array_filter( $chats ) ),
                                'default_channel' => $channel,
                        )
                );

                // Test to the first chat.
                $test_ok = null;
                if ( ! empty( $chats ) ) {
                        $test_ok = ( false !== Uniom_Connect_Events::deliver_now(
                                'test',
                                $chats[0],
                                sprintf(
                                        /* translators: %s: site name */
                                        __( "✅ Uniom Connect is live!\nThis is a test from %s — order alerts will arrive like this.", 'uniom-connect' ),
                                        get_bloginfo( 'name' )
                                ),
                                Uniom_Connect_Events::send_extras()
                        ) );
                }

                wp_send_json_success(
                        array(
                                'message' => __( 'Setup complete!', 'uniom-connect' ),
                                'test_ok' => $test_ok,
                                'redirect' => admin_url( 'admin.php?page=uniom-connect' ),
                        )
                );
        }

        /* =====================================================================
         * AJAX: accounts management actions.
         * =================================================================== */

        /**
         * Unlink a messenger account (AJAX).
         */
        public static function ajax_accounts_delete() {
                self::guard();

                $pat = Uniom_Connect_Settings::get_pat();
                $id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( ! $pat || ! $id ) {
                        wp_send_json_error( array( 'message' => __( 'Invalid request.', 'uniom-connect' ) ) );
                }
                if ( (int) Uniom_Connect_Settings::get( 'credential_id' ) === $id ) {
                        wp_send_json_error( array( 'message' => __( 'This account is currently sending for the site — pick another one first.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->delete_credential( $pat, $id );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                Uniom_Connect_Accounts::remove( $id );
                wp_send_json_success( array( 'message' => __( 'Account unlinked.', 'uniom-connect' ) ) );
        }

        /**
         * Create the API key for one account (AJAX) — turns its inbox on.
         */
        public static function ajax_accounts_enable() {
                self::guard();

                $id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $pat = Uniom_Connect_Settings::get_pat();
                if ( ! $pat || ! $id ) {
                        wp_send_json_error( array( 'message' => __( 'Connect with phone login to manage account keys.', 'uniom-connect' ) ) );
                }

                $key = Uniom_Connect_Accounts::ensure_key( $id, $pat );
                if ( is_wp_error( $key ) ) {
                        wp_send_json_error( array( 'message' => $key->get_error_message() ) );
                }

                $message = ! empty( $key['created'] )
                        ? __( 'Inbox enabled for this account.', 'uniom-connect' )
                        : __( 'This account already has a key.', 'uniom-connect' );
                wp_send_json_success( array( 'message' => $message, 'created' => ! empty( $key['created'] ) ) );
        }

        /**
         * Create missing keys for every active account (AJAX).
         */
        public static function ajax_accounts_enable_all() {
                self::guard();

                if ( ! Uniom_Connect_Settings::has_account_access() ) {
                        wp_send_json_error( array( 'message' => __( 'Connect with phone login to manage account keys.', 'uniom-connect' ) ) );
                }

                $sync = Uniom_Connect_Accounts::sync_from_uniom();
                if ( is_wp_error( $sync ) ) {
                        wp_send_json_error( array( 'message' => $sync->get_error_message() ) );
                }

                $out     = Uniom_Connect_Accounts::enable_all();
                $created = count( $out['activated'] );
                $reused  = count( $out['reused'] );
                $message = sprintf(
                        /* translators: 1: created count, 2: reused count */
                        __( 'Inbox enabled — %1$d new key(s), %2$d already ready.', 'uniom-connect' ),
                        $created,
                        $reused
                );
                if ( $out['errors'] ) {
                        $message .= ' ' . implode( ' | ', $out['errors'] );
                }
                wp_send_json_success( array( 'message' => $message, 'result' => $out ) );
        }

        /**
         * Test a credential (AJAX).
         */
        public static function ajax_accounts_test() {
                self::guard();

                $pat = Uniom_Connect_Settings::get_pat();
                $id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( ! $pat || ! $id ) {
                        wp_send_json_error( array( 'message' => __( 'Invalid request.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->test_credential( $pat, $id );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                wp_send_json_success( array( 'message' => __( 'Connection test passed.', 'uniom-connect' ), 'result' => $result ) );
        }

        /**
         * Disconnect the site (AJAX).
         */
        public static function ajax_disconnect() {
                self::guard();

                // Best-effort: remove the webhook if we set one.
                if ( 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
                        Uniom_Connect_Api::instance()->set_webhook( '' );
                }
                Uniom_Connect_Settings::reset();
                delete_transient( 'unium_connect_usage_cache' );

                wp_send_json_success(
                        array(
                                'message'  => __( 'Disconnected. You can reconnect any time.', 'uniom-connect' ),
                                'redirect' => admin_url( 'admin.php?page=uniom-connect' ),
                        )
                );
        }

        /* =====================================================================
         * AJAX: inbox.
         * =================================================================== */

        /**
         * Inbox threads (AJAX) with account/platform/read filters.
         */
        public static function ajax_inbox_threads() {
                self::guard();

                $args = array(
                        'credential_id' => isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0,
                        'platform'      => isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '',
                        'unread'        => ! empty( $_POST['unread'] ),
                        'type'          => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '',
                        'search'        => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
                );

                wp_send_json_success(
                        array(
                                'threads'  => Uniom_Connect_Inbox::threads( $args ),
                                'facets'   => Uniom_Connect_Inbox::facets(),
                                'accounts' => array_values( Uniom_Connect_Accounts::views() ),
                                'health'   => Uniom_Connect_Accounts::health(),
                        )
                );
        }

        /**
         * Inbox messages for one account chat (AJAX).
         */
        public static function ajax_inbox_messages() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }

                $thread_id = null;
                        if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                                $thread_id = max( 0, (int) $_POST['thread_id'] );
                        }

                        $meta     = Uniom_Connect_Inbox::chat_meta( $credential_id, $chat_id );
                        $topics   = Uniom_Connect_Inbox::topics( $credential_id, $chat_id );
                        $messages = Uniom_Connect_Inbox::messages( $credential_id, $chat_id, 50, $thread_id );

                        // A forum chat with topics: read only the topic the admin opened.
                        $has_topic_rail = count( $topics ) > 1 || ( $topics && (int) $topics[0]['thread_id'] > 0 );
                        if ( null !== $thread_id ) {
                                Uniom_Connect_Inbox::mark_read( $credential_id, $chat_id, $thread_id );
                        } elseif ( ! $has_topic_rail ) {
                                Uniom_Connect_Inbox::mark_read( $credential_id, $chat_id );
                        }
                        if ( $has_topic_rail ) {
                                $topics = Uniom_Connect_Inbox::topics( $credential_id, $chat_id );
                        }

                        $meta['type_group'] = Uniom_Connect_Inbox::type_group( $meta['chat_type'] );

                wp_send_json_success(
                        array(
                                'messages' => $messages,
                                        'topics'   => $topics,
                                        'chat'     => $meta,
                                'unread'   => Uniom_Connect_Inbox::unread_count(),
                        )
                );
        }

        /**
         * Reply from the inbox (AJAX) — sent from the account that owns the chat.
         */
        public static function ajax_inbox_reply() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $text          = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';

                if ( '' === $chat_id || '' === $text ) {
                        wp_send_json_error( array( 'message' => __( 'Write a message first.', 'uniom-connect' ) ) );
                }

                $api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_error( array( 'message' => __( 'This account has no API key. Enable it on the Accounts tab.', 'uniom-connect' ) ) );
                }

                $thread_id = null;
                if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                        $thread_id = max( 0, (int) $_POST['thread_id'] );
                }

                $extra  = ( null !== $thread_id && $thread_id > 0 ) ? array( 'message_thread_id' => $thread_id ) : array();
                $result = $api->send_message( $chat_id, $text, $extra );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
                Uniom_Connect_Inbox::record_outbound(
                        isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $chat_id,
                        $text,
                        isset( $result['message_id'] ) ? (int) $result['message_id'] : 0,
                        $sent_chat,
                        $credential_id,
                        isset( $result['message_thread_id'] ) ? (int) $result['message_thread_id'] : ( null !== $thread_id ? $thread_id : 0 )
                );
                wp_send_json_success( array( 'message' => __( 'Sent.', 'uniom-connect' ) ) );
        }

        /**
         * Sync one account's directory (chats, contacts, ownership) and
         * backfill its last two days of history. One account per request so
         * a site with many accounts never hits a PHP timeout; the UI loops.
         */
        public static function ajax_directory_sync() {
                self::guard();

                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $backfill      = ! isset( $_POST['backfill'] ) || ! empty( $_POST['backfill'] );

                $result = Uniom_Connect_Directory::sync( $credential_id, array( 'backfill' => $backfill ) );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $states = Uniom_Connect_Directory::states();
                $state  = isset( $states[ $credential_id ] ) ? $states[ $credential_id ] : array();

                wp_send_json_success(
                        array(
                                'message' => sprintf(
                                        /* translators: 1: chat count, 2: contact count, 3: owned chat count, 4: backfilled message count */
                                        __( '%1$d chats, %2$d contacts, %3$d owned chats. %4$d history messages stored.', 'uniom-connect' ),
                                        (int) $result['dialogs'],
                                        (int) $result['contacts'],
                                        (int) $result['admins'],
                                        (int) $result['backfill_messages']
                                ),
                                'state'   => $state,
                                'stats'   => $result,
                                'pending' => ! empty( $result['pending'] ),
                        )
                );
        }

        /**
         * Directory search (contacts + every chat, labeled by account).
         */
        public static function ajax_directory_search() {
                self::guard();

                $search        = isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;

                wp_send_json_success(
                        array(
                                'results' => Uniom_Connect_Directory::search(
                                        array(
                                                'search'        => $search,
                                                'credential_id' => $credential_id,
                                                'limit'         => 30,
                                        )
                                ),
                        )
                );
        }

        /**
         * Set / remove the receive webhook for every enabled account (AJAX).
         */
        public static function ajax_webhook_set() {
                self::guard();

                $remove = ! empty( $_POST['remove'] );

                if ( ! $remove ) {
                        $probe = Uniom_Connect_Inbox::webhook_url();
                        if ( 0 !== strpos( strtolower( $probe ), 'https://' ) ) {
                                wp_send_json_error( array( 'message' => __( 'Webhook needs a public HTTPS address. This site is HTTP — use Polling, or enable HTTPS and try again.', 'uniom-connect' ) ) );
                        }
                }

                $targets = array();
                foreach ( Uniom_Connect_Settings::get_accounts() as $id => $account ) {
                        $id = (int) $id;
                        if ( Uniom_Connect_Settings::has_account_key( $id ) ) {
                                $targets[] = $id;
                        }
                }
                if ( ! $targets && Uniom_Connect_Settings::is_connected() ) {
                        // Pre-registry install with only a raw key.
                        $targets[] = 0;
                }
                if ( ! $targets ) {
                        wp_send_json_error( array( 'message' => __( 'No account is ready yet — enable accounts first.', 'uniom-connect' ) ) );
                }

                $errors  = array();
                $success = 0;
                foreach ( $targets as $id ) {
                        $api    = $id ? Uniom_Connect_Api::instance()->for_credential( $id ) : Uniom_Connect_Api::instance();
                        $result = $remove
                                ? $api->set_webhook( '' )
                                : $api->set_webhook(
                                        Uniom_Connect_Inbox::webhook_url( $id ),
                                        Uniom_Connect_Inbox::webhook_secret_token( $id ),
                                        array( 'message', 'edited_message', 'channel_post' )
                                );
                        if ( is_wp_error( $result ) ) {
                                $view     = $id ? Uniom_Connect_Accounts::view( $id ) : null;
                                $label    = $view ? Uniom_Connect_Accounts::filter_label( $view ) : __( 'Default account', 'uniom-connect' );
                                $errors[] = $label . ': ' . $result->get_error_message();
                                continue;
                        }
                        $success++;
                }

                if ( ! $success ) {
                        wp_send_json_error( array( 'message' => implode( ' | ', $errors ) ) );
                }

                Uniom_Connect_Settings::set( 'inbox_mode', $remove ? 'poll' : 'webhook' );
                $message = $remove
                        ? __( 'Webhook removed — polling is active again.', 'uniom-connect' )
                        : sprintf(
                                /* translators: %d: number of accounts */
                                __( 'Webhook activated for %d account(s) — replies now arrive instantly.', 'uniom-connect' ),
                                $success
                        );
                if ( $errors ) {
                        $message .= ' ' . implode( ' | ', $errors );
                }
                wp_send_json_success( array( 'message' => $message ) );
        }

        /**
         * Pull pending updates when the Inbox tab is opened. WP-Cron only runs
         * on site traffic, so this keeps a quiet store's inbox current.
         */
        public static function ajax_inbox_sync() {
                self::guard();

                if ( 'poll' !== Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
                        wp_send_json_success( array( 'synced' => false ) );
                }
                if ( get_transient( 'unium_connect_inbox_sync_lock' ) ) {
                        wp_send_json_success( array( 'synced' => false ) );
                }
                set_transient( 'unium_connect_inbox_sync_lock', 1, 15 );

                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $stats         = Uniom_Connect_Inbox::poll( $credential_id );
                wp_send_json_success(
                        array(
                                'synced'  => true,
                                'stats'   => $stats,
                                'unread'  => Uniom_Connect_Inbox::unread_count(),
                                'facets'  => Uniom_Connect_Inbox::facets(),
                        )
                );
        }

        /**
         * Toggle "include messages sent from other devices" on every account.
         */
        public static function ajax_inbox_self_updates() {
                self::guard();

                $enabled = ! empty( $_POST['enabled'] );
                Uniom_Connect_Settings::set( 'inbox_self_updates', $enabled );

                if ( ! Uniom_Connect_Settings::has_account_access() ) {
                        wp_send_json_success(
                                array(
                                        'message' => __( 'Saved on this site. Connect the account with phone login to apply it to Uniom.', 'uniom-connect' ),
                                )
                        );
                }

                $pat    = Uniom_Connect_Settings::get_pat();
                $errors = array();
                $done   = 0;
                foreach ( Uniom_Connect_Settings::get_accounts() as $id => $account ) {
                        $id = (int) $id;
                        if ( ! Uniom_Connect_Settings::has_account_key( $id ) ) {
                                continue;
                        }
                        delete_transient( 'unium_connect_self_updates_' . $id );
                        $current = Uniom_Connect_Account::instance()->update_credential_settings(
                                $pat,
                                $id,
                                array( 'include_self_updates' => $enabled )
                        );
                        if ( is_wp_error( $current ) ) {
                                $errors[] = Uniom_Connect_Accounts::platform_label( isset( $account['platform'] ) ? $account['platform'] : '' ) . ': ' . $current->get_error_message();
                                continue;
                        }
                        if ( $enabled ) {
                                set_transient( 'unium_connect_self_updates_' . $id, 1, DAY_IN_SECONDS );
                        }
                        $done++;
                }

                if ( ! $done && $errors ) {
                        wp_send_json_error( array( 'message' => implode( ' | ', $errors ) ) );
                }

                if ( $enabled ) {
                        $message = __( 'Synced. Messages sent from your other devices will appear as outgoing.', 'uniom-connect' );
                } else {
                        $message = __( 'Synced. Messages from other devices are no longer sent to this inbox.', 'uniom-connect' );
                }
                if ( $errors ) {
                        $message .= ' ' . implode( ' | ', $errors );
                }
                wp_send_json_success( array( 'message' => $message, 'accounts' => $done ) );
        }
}
