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
                add_action( 'wp_ajax_unium_inbox_search', array( __CLASS__, 'ajax_inbox_search' ) );
                add_action( 'wp_ajax_unium_inbox_states', array( __CLASS__, 'ajax_inbox_states' ) );
                add_action( 'wp_ajax_unium_inbox_chat_info', array( __CLASS__, 'ajax_inbox_chat_info' ) );
                add_action( 'wp_ajax_unium_inbox_media', array( __CLASS__, 'ajax_inbox_media' ) );
                add_action( 'wp_ajax_unium_inbox_send_media', array( __CLASS__, 'ajax_inbox_send_media' ) );
                add_action( 'wp_ajax_unium_inbox_edit', array( __CLASS__, 'ajax_inbox_edit' ) );
                add_action( 'wp_ajax_unium_inbox_delete', array( __CLASS__, 'ajax_inbox_delete' ) );
                add_action( 'wp_ajax_unium_inbox_forward', array( __CLASS__, 'ajax_inbox_forward' ) );
                add_action( 'wp_ajax_unium_inbox_pin', array( __CLASS__, 'ajax_inbox_pin' ) );
                add_action( 'wp_ajax_unium_inbox_react', array( __CLASS__, 'ajax_inbox_react' ) );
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
                                        <div class="uniom-actions">
                                                <button type="button" class="button button-primary" id="uniom-step3-continue" hidden>
                                                        <?php esc_html_e( 'Continue with this account', 'uniom-connect' ); ?>
                                                </button>
                                        </div>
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

                $raw   = isset( $_POST['chats'] ) ? (array) wp_unslash( $_POST['chats'] ) : array();
                $chats = array_values( array_filter( array_map( 'strval', $raw ) ) );
                $channel = isset( $_POST['default_channel'] ) ? sanitize_text_field( wp_unslash( $_POST['default_channel'] ) ) : '';

                // An empty finish (user skipped the picker) must not wipe the chats
                // already configured — keep the existing list in that case.
                $save_chats = $chats ? $chats : (array) Uniom_Connect_Settings::get( 'admin_chats', array() );

                Uniom_Connect_Settings::set(
                        array(
                                'admin_chats'     => array_values( array_filter( $save_chats ) ),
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
                        $before_id = isset( $_POST['before_id'] ) ? max( 0, (int) $_POST['before_id'] ) : 0;
                        $around_id = isset( $_POST['around_id'] ) ? max( 0, (int) $_POST['around_id'] ) : 0;

                        $meta     = Uniom_Connect_Inbox::chat_meta( $credential_id, $chat_id );
                        $topics   = Uniom_Connect_Inbox::topics( $credential_id, $chat_id );
                        if ( $around_id > 0 ) {
                                $page      = Uniom_Connect_Inbox::around( $credential_id, $chat_id, $around_id, $thread_id, 25 );
                                $has_newer = ! empty( $page['has_newer'] );
                                $focus     = (int) $page['focus'];
                        } else {
                                $page      = Uniom_Connect_Inbox::messages_page( $credential_id, $chat_id, $thread_id, $before_id, 50 );
                                $has_newer = false;
                                $focus     = 0;
                        }
                        $messages = $page['messages'];

                        // A forum chat with topics: read only the topic the admin opened.
                        $has_topic_rail = count( $topics ) > 1 || ( $topics && (int) $topics[0]['thread_id'] > 0 );
                        if ( 0 === $before_id ) {
                                if ( null !== $thread_id ) {
                                        Uniom_Connect_Inbox::mark_read( $credential_id, $chat_id, $thread_id );
                                } elseif ( ! $has_topic_rail ) {
                                        Uniom_Connect_Inbox::mark_read( $credential_id, $chat_id );
                                }
                        }
                        // topics() was already loaded above; zero the unread we
                        // just cleared instead of running the query twice.
                        if ( $has_topic_rail && 0 === $before_id && null !== $thread_id ) {
                                foreach ( $topics as $i => $topic_row ) {
                                        if ( (int) $topic_row['thread_id'] === (int) $thread_id ) {
                                                $topics[ $i ]['unread'] = 0;
                                        }
                                }
                        }

                        $meta['type_group'] = Uniom_Connect_Inbox::type_group( $meta['chat_type'] );

                wp_send_json_success(
                        array(
                                'messages' => $messages,
                                'has_more' => ! empty( $page['has_more'] ),
                                'has_newer' => $has_newer,
                                'focus'    => $focus,
                                        'topics'   => $topics,
                                        'chat'     => $meta,
                                'unread'   => Uniom_Connect_Inbox::unread_count(),
                        )
                );
        }

        /**
         * Bridges do not return pinned_message on getChat, so remember the
         * pin we set ourselves and merge it into the chat info panel.
         *
         * @param int    $credential_id Account id.
         * @param string $chat_id       Chat id the thread is stored under.
         * @return string Transient name.
         */
        private static function pin_key( $credential_id, $chat_id ) {
                return 'unium_pin_' . (int) $credential_id . '_' . md5( (string) $chat_id );
        }

        /**
         * Some bridges store a "-100…" id for channels but only accept the
         * native id on writes (SoroushPlus). Retry once with the id key when
         * the API answers "chat not found".
         *
         * @param callable $call    Callback receiving a chat-id string.
         * @param string   $chat_id The id the thread is stored under.
         * @return mixed
         */
        private static function retry_native_chat_id( $call, $chat_id ) {
                $result = $call( (string) $chat_id );
                if ( ! is_wp_error( $result ) || false === stripos( $result->get_error_message(), 'chat not found' ) ) {
                        return $result;
                }
                $alt = Uniom_Connect_Directory::id_key( $chat_id );
                if ( '' === $alt || (string) $chat_id === $alt ) {
                        return $result;
                }
                return $call( $alt );
        }

        /**
         * Reply from the inbox (AJAX) — sent from the account that owns the chat.
         */
        public static function ajax_inbox_reply() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $text          = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
                $reply_to      = isset( $_POST['reply_to'] ) ? max( 0, (int) $_POST['reply_to'] ) : 0;
                $client_msg_id = isset( $_POST['client_msg_id'] ) ? Uniom_Connect_Inbox::sanitize_client_msg_id( wp_unslash( $_POST['client_msg_id'] ) ) : '';

                if ( '' === $chat_id || '' === $text ) {
                        wp_send_json_error( array( 'message' => __( 'Write a message first.', 'uniom-connect' ) ) );
                }

                // A retried send carries the same key: return the row we already
                // stored instead of posting the message to the messenger twice.
                //
                // Limit: this is a read-then-send check, not a transaction, and
                // `account_client_msg` is a plain KEY, not UNIQUE. Two concurrent
                // requests with the same key can both miss the lookup and both
                // send. The client posts one request per key (see postRow), and
                // making the index unique would be a schema redesign — deferred.
                if ( '' !== $client_msg_id ) {
                        $stored = Uniom_Connect_Inbox::find_by_client_msg_id( $credential_id, $client_msg_id );
                        if ( $stored ) {
                                wp_send_json_success(
                                        array(
                                                'message'   => __( 'Sent.', 'uniom-connect' ),
                                                'row'       => Uniom_Connect_Inbox::ui_row( $stored ),
                                                'duplicate' => true,
                                        )
                                );
                        }
                }

                $api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_error( array( 'message' => __( 'This account has no API key. Enable it on the Accounts tab.', 'uniom-connect' ) ) );
                }

                $thread_id = null;
                if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                        $thread_id = max( 0, (int) $_POST['thread_id'] );
                }

                $extra = array();
                if ( null !== $thread_id && $thread_id > 0 ) {
                        $extra['message_thread_id'] = $thread_id;
                }
                if ( $reply_to > 0 ) {
                        $extra['reply_to_message_id'] = $reply_to;
                }

                // Formatting follows the plugin setting unless the composer asks
                // for a specific mode for this one message.
                $parse_mode = isset( $_POST['parse_mode'] ) ? (string) wp_unslash( $_POST['parse_mode'] ) : null;
                if ( null === $parse_mode ) {
                        $parse_mode = (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' );
                }
                $parse_mode = in_array( $parse_mode, array( 'HTML', 'MarkdownV2', '' ), true ) ? $parse_mode : '';
                if ( '' !== $parse_mode ) {
                        $extra['parse_mode'] = $parse_mode;
                }
                if ( Uniom_Connect_Settings::get( 'disable_preview', true ) ) {
                        $extra['link_preview_options'] = array( 'is_disabled' => true );
                }

                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $text, $extra ) {
                                return $api->send_message( $id, $text, $extra );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
                $row_id    = Uniom_Connect_Inbox::record_outbound(
                        isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $chat_id,
                        $text,
                        isset( $result['message_id'] ) ? (int) $result['message_id'] : 0,
                        $sent_chat,
                        $credential_id,
                        isset( $result['message_thread_id'] ) ? (int) $result['message_thread_id'] : ( null !== $thread_id ? $thread_id : 0 ),
                        '',
                        null,
                        $reply_to
                );
                if ( $row_id > 0 && '' !== $client_msg_id ) {
                        Uniom_Connect_Inbox::stamp_client_msg_id( $row_id, $client_msg_id );
                }

                $row = array();
                if ( $row_id > 0 ) {
                        $row = Uniom_Connect_Inbox::find_by_client_msg_id( $credential_id, $client_msg_id );
                        if ( ! $row ) {
                                global $wpdb;
                                $row = $wpdb->get_row(
                                        $wpdb->prepare( 'SELECT * FROM ' . Uniom_Connect_Inbox::table() . ' WHERE id = %d', $row_id ),
                                        ARRAY_A
                                );
                        }
                }

                wp_send_json_success(
                        array(
                                'message' => __( 'Sent.', 'uniom-connect' ),
                                'row'     => Uniom_Connect_Inbox::ui_row( $row ),
                        )
                );
        }

        /**
         * Search inside one chat (local table).
         */
        public static function ajax_inbox_search() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $q             = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
                $thread_id     = null;
                if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                        $thread_id = max( 0, (int) $_POST['thread_id'] );
                }
                if ( '' === $chat_id || '' === $q ) {
                        wp_send_json_success( array( 'results' => array() ) );
                }

                wp_send_json_success( array( 'results' => Uniom_Connect_Inbox::search( $credential_id, $chat_id, $q, $thread_id, 50 ) ) );
        }

        /**
         * Per-message states (reactions…) via the Uniom extension endpoint.
         * Cached capability per account so unsupported platforms cost nothing.
         */
        public static function ajax_inbox_states() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $thread_id     = null;
                if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                        $thread_id = max( 0, (int) $_POST['thread_id'] );
                }
                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }

                $cap_key = 'unium_cap_' . $credential_id;
                $cap     = get_transient( $cap_key );
                if ( is_array( $cap ) && isset( $cap['reactions'] ) && 'unsupported' === $cap['reactions'] ) {
                        wp_send_json_success( array( 'supported' => false, 'states' => array() ) );
                }
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_success( array( 'supported' => null, 'states' => array() ) );
                }

                $page = Uniom_Connect_Inbox::messages_page( $credential_id, $chat_id, $thread_id, 0, 50 );
                $rows = array();
                foreach ( $page['messages'] as $row ) {
                        if ( (int) $row['message_id'] > 0 ) {
                                $rows[ (string) $row['message_id'] ] = $row;
                        }
                }
                if ( ! $rows ) {
                        wp_send_json_success( array( 'supported' => null, 'states' => array() ) );
                }

                $items = array();
                foreach ( $rows as $mid => $row ) {
                        $items[] = array(
                                'chat_id'    => $chat_id,
                                'message_id' => (int) $row['message_id'],
                        );
                }

                $api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $res = $api->get_message_states( $items );
                if ( is_wp_error( $res ) ) {
                        // Slow or sleeping platform worker: back off for a while.
                        set_transient( $cap_key, array( 'reactions' => 'unknown', 'at' => time() ), 15 * MINUTE_IN_SECONDS );
                        wp_send_json_success( array( 'supported' => null, 'states' => array() ) );
                }

                $items_out = isset( $res['items'] ) && is_array( $res['items'] ) ? $res['items'] : array();
                $by_mid    = array();
                foreach ( $items_out as $it ) {
                        if ( ! empty( $it['message_id'] ) ) {
                                $by_mid[ (string) $it['message_id'] ] = $it;
                        }
                }

                $states    = array();
                $reactions = array();
                $cap_value = 'unknown';
                foreach ( $rows as $mid => $row ) {
                        if ( ! isset( $by_mid[ $mid ] ) ) {
                                continue;
                        }
                        $it = $by_mid[ $mid ];
                        if ( isset( $it['capabilities']['reactions'] ) ) {
                                $cap_value = (string) $it['capabilities']['reactions'];
                        }
                        $list = isset( $it['reactions'] ) && is_array( $it['reactions'] ) ? $it['reactions'] : array();
                        $states[ (int) $row['id'] ]    = array(
                                'reactions' => $list,
                                'edited'    => ! empty( $it['edited'] ),
                                'deleted'   => ! empty( $it['deleted'] ),
                        );
                        $reactions[ (int) $row['id'] ] = $list;
                }
                if ( $reactions ) {
                        Uniom_Connect_Inbox::set_reactions( $reactions );
                }
                set_transient( $cap_key, array( 'reactions' => $cap_value, 'at' => time() ), 6 * HOUR_IN_SECONDS );

                wp_send_json_success(
                        array(
                                'supported'  => ! in_array( $cap_value, array( 'unsupported', 'unknown' ), true ),
                                'capability' => $cap_value,
                                'states'     => $states,
                        )
                );
        }

        /**
         * Chat info for the header profile panel (getChat + member count).
         */
        public static function ajax_inbox_chat_info() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }

                $key = 'unium_ci_' . $credential_id . '_' . md5( (string) $chat_id );
                $hit = get_transient( $key );
                if ( is_array( $hit ) ) {
                        wp_send_json_success( $hit );
                }
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_error( array( 'message' => __( 'This account has no API key.', 'uniom-connect' ) ) );
                }

                $api  = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $chat = $api->get_chat( $chat_id );
                if ( is_wp_error( $chat ) ) {
                        wp_send_json_error( array( 'message' => $chat->get_error_message() ) );
                }

                $info = array(
                        'id'          => isset( $chat['id'] ) ? (string) $chat['id'] : $chat_id,
                        'type'        => isset( $chat['type'] ) ? (string) $chat['type'] : '',
                        'title'       => isset( $chat['title'] ) ? (string) $chat['title'] : '',
                        'username'    => isset( $chat['username'] ) ? (string) $chat['username'] : '',
                        'first_name'  => isset( $chat['first_name'] ) ? (string) $chat['first_name'] : '',
                        'last_name'   => isset( $chat['last_name'] ) ? (string) $chat['last_name'] : '',
                        'bio'         => isset( $chat['bio'] ) ? (string) $chat['bio'] : '',
                        'description' => isset( $chat['description'] ) ? (string) $chat['description'] : '',
                        'members'     => 0,
                        'pinned'      => null,
                );

                if ( ! empty( $chat['pinned_message'] ) && is_array( $chat['pinned_message'] ) ) {
                        $pm         = $chat['pinned_message'];
                        $pin_text   = isset( $pm['text'] ) ? (string) $pm['text'] : ( isset( $pm['caption'] ) ? (string) $pm['caption'] : '' );
                        $info['pinned'] = array(
                                'message_id' => isset( $pm['message_id'] ) ? (int) $pm['message_id'] : 0,
                                'text'       => mb_substr( $pin_text, 0, 200 ),
                        );
                }
                if ( empty( $info['pinned'] ) ) {
                        $local_pin = get_transient( self::pin_key( $credential_id, $chat_id ) );
                        if ( is_array( $local_pin ) && ! empty( $local_pin['message_id'] ) ) {
                                $local_text = isset( $local_pin['text'] ) ? (string) $local_pin['text'] : '';
                                if ( '' === $local_text ) {
                                        $local_text = '#' . (int) $local_pin['message_id'];
                                }
                                $info['pinned'] = array(
                                        'message_id' => (int) $local_pin['message_id'],
                                        'text'       => mb_substr( $local_text, 0, 200 ),
                                );
                        }
                }

                $type = strtolower( $info['type'] );
                if ( in_array( $type, array( 'group', 'supergroup', 'channel' ), true ) ) {
                        $count = $api->get_chat_member_count( $chat_id );
                        if ( ! is_wp_error( $count ) ) {
                                if ( is_array( $count ) ) {
                                        $info['members'] = isset( $count['count'] ) ? (int) $count['count'] : ( isset( $count[0] ) ? (int) $count[0] : 0 );
                                } else {
                                        $info['members'] = (int) $count;
                                }
                        }
                }

                set_transient( $key, $info, 2 * MINUTE_IN_SECONDS );
                wp_send_json_success( $info );
        }

        /**
         * Stream a chat media file through WordPress (the API key never
         * reaches the browser). Cached under uploads/uniom-connect-media.
         */
        public static function ajax_inbox_media() {
                check_ajax_referer( 'uniom_admin', 'nonce' );
                if ( ! current_user_can( 'manage_options' ) ) {
                        status_header( 403 );
                        exit;
                }

                $credential_id = isset( $_GET['c'] ) ? (int) $_GET['c'] : 0;
                $file_id       = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : '';
                $local         = isset( $_GET['l'] ) ? sanitize_file_name( wp_unslash( $_GET['l'] ) ) : '';
                $name          = isset( $_GET['n'] ) ? sanitize_file_name( wp_unslash( $_GET['n'] ) ) : '';
                $mime_hint     = isset( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
                $download      = ! empty( $_GET['dl'] );

                $dir = Uniom_Connect_Inbox::media_cache_dir();

                if ( '' !== $local ) {
                        if ( ! preg_match( '/^[a-f0-9]{40}\.[a-z0-9]{2,5}$/', $local ) ) {
                                status_header( 400 );
                                exit;
                        }
                        $path = $dir . $local;
                        if ( file_exists( $path ) ) {
                                self::stream_media_file( $path, $name, $download, $mime_hint );
                        }
                        status_header( 404 );
                        exit;
                }

                if ( '' === $file_id ) {
                        status_header( 400 );
                        exit;
                }

                $cache_key = sha1( (string) $file_id );
                $cached    = glob( $dir . $cache_key . '.*' );
                if ( is_array( $cached ) && $cached ) {
                        self::stream_media_file( $cached[0], $name, $download, $mime_hint );
                }

                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        status_header( 400 );
                        exit;
                }
                $api  = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $file = $api->get_file( $file_id );
                if ( is_wp_error( $file ) || empty( $file['file_path'] ) ) {
                        status_header( 404 );
                        exit;
                }

                $remote = (string) $file['file_path'];
                $ext    = strtolower( (string) pathinfo( $remote, PATHINFO_EXTENSION ) );
                $ext    = preg_replace( '/[^a-z0-9]/', '', $ext );
                if ( '' === $ext || strlen( $ext ) > 5 ) {
                        $ext = 'bin';
                }
                $dest = $dir . $cache_key . '.' . $ext;
                $tmp  = $dest . '.part';
                $ok   = $api->download_file( $remote, $tmp );
                if ( is_wp_error( $ok ) ) {
                        status_header( 404 );
                        exit;
                }
                // phpcs:ignore WordPress.WP.AlternativeFunctions
                @rename( $tmp, $dest );
                self::stream_media_file( $dest, '' !== $name ? $name : basename( $remote ), $download, $mime_hint );
                exit;
        }

        /**
         * Send one shared media file header + body and exit.
         *
         * @param string $path     Absolute file path.
         * @param string $name     Download filename.
         * @param bool   $download Attachment when true.
         */
        private static function stream_media_file( $path, $name = '', $download = false, $mime_hint = '' ) {
                $ext   = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
                $mimes = array(
                        'jpg'  => 'image/jpeg',
                        'jpeg' => 'image/jpeg',
                        'png'  => 'image/png',
                        'gif'  => 'image/gif',
                        'webp' => 'image/webp',
                        'ogg'  => 'audio/ogg',
                        'opus' => 'audio/ogg',
                        'mp3'  => 'audio/mpeg',
                        'm4a'  => 'audio/mp4',
                        'mp4'  => 'video/mp4',
                        'mov'  => 'video/quicktime',
                        'webm' => 'video/webm',
                        'pdf'  => 'application/pdf',
                        'zip'  => 'application/zip',
                        'tgs'  => 'application/x-tgsticker',
                );
                $allowed_hints = array(
                        'image/jpeg', 'image/png', 'image/gif', 'image/webp',
                        'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/wav',
                        'video/mp4', 'video/webm', 'video/quicktime',
                        'application/pdf', 'application/zip', 'application/x-tgsticker',
                );
                $type = isset( $mimes[ $ext ] ) ? $mimes[ $ext ] : 'application/octet-stream';
                if ( 'application/octet-stream' === $type && in_array( strtolower( $mime_hint ), $allowed_hints, true ) ) {
                        $type = strtolower( $mime_hint );
                }
                if ( '' === $name ) {
                        $name = basename( $path );
                }
                $name = str_replace( array( '"', "\r", "\n" ), '', $name );
                header( 'Content-Type: ' . $type );
                header( 'Content-Length: ' . (int) filesize( $path ) );
                header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . $name . '"' );
                header( 'Cache-Control: private, max-age=86400' );
                // phpcs:ignore WordPress.WP.AlternativeFunctions
                readfile( $path );
                exit;
        }

        /**
         * Upload one file from the composer and forward it to the messenger.
         */
        public static function ajax_inbox_send_media() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $caption       = isset( $_POST['caption'] ) ? sanitize_textarea_field( wp_unslash( $_POST['caption'] ) ) : '';
                $reply_to      = isset( $_POST['reply_to'] ) ? max( 0, (int) $_POST['reply_to'] ) : 0;
                $thread_id     = 0;
                if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
                        $thread_id = max( 0, (int) $_POST['thread_id'] );
                }

                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }
                if ( empty( $_FILES['file'] ) || ! empty( $_FILES['file']['error'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
                        wp_send_json_error( array( 'message' => __( 'Choose a file first.', 'uniom-connect' ) ) );
                }

                $tmp  = $_FILES['file']['tmp_name'];
                $size = (int) $_FILES['file']['size'];
                $name = sanitize_file_name( wp_unslash( $_FILES['file']['name'] ) );
                if ( '' === $name ) {
                        $name = 'file';
                }
                $ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

                $cap_photo = 10 * MB_IN_BYTES;
                $cap_file  = 50 * MB_IN_BYTES;

                $method = 'sendDocument';
                $kind   = 'document';
                if ( in_array( $ext, array( 'jpg', 'jpeg', 'png', 'webp' ), true ) ) {
                        if ( $size <= $cap_photo ) {
                                $method = 'sendPhoto';
                                $kind   = 'photo';
                        }
                } elseif ( 'gif' === $ext ) {
                        $method = 'sendAnimation';
                        $kind   = 'animation';
                } elseif ( in_array( $ext, array( 'mp4', 'mov', 'm4v', 'webm' ), true ) ) {
                        $method = 'sendVideo';
                        $kind   = 'video';
                } elseif ( in_array( $ext, array( 'ogg', 'opus' ), true ) ) {
                        if ( $size <= MB_IN_BYTES ) {
                                $method = 'sendVoice';
                                $kind   = 'voice';
                        } else {
                                $method = 'sendAudio';
                                $kind   = 'audio';
                        }
                } elseif ( in_array( $ext, array( 'mp3', 'm4a', 'aac', 'wav', 'flac' ), true ) ) {
                        $method = 'sendAudio';
                        $kind   = 'audio';
                }

                if ( 'sendPhoto' !== $method && 'sendAnimation' !== $method && 'sendVoice' !== $method && $size > $cap_file ) {
                        wp_send_json_error( array( 'message' => sprintf( __( 'This file is larger than the %d MB limit.', 'uniom-connect' ), (int) ( $cap_file / MB_IN_BYTES ) ) ) );
                }
                if ( $size > $cap_file ) {
                        wp_send_json_error( array( 'message' => sprintf( __( 'This file is larger than the %d MB limit.', 'uniom-connect' ), (int) ( $cap_file / MB_IN_BYTES ) ) ) );
                }

                $checked = wp_check_filetype( $name );
                $mime    = ! empty( $checked['type'] ) ? $checked['type'] : 'application/octet-stream';

                $api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_error( array( 'message' => __( 'This account has no API key. Enable it on the Accounts tab.', 'uniom-connect' ) ) );
                }

                $fields = array();
                if ( '' !== $caption ) {
                        $fields['caption'] = $caption;
                }
                if ( $reply_to > 0 ) {
                        $fields['reply_to_message_id'] = $reply_to;
                }
                if ( $thread_id > 0 ) {
                        $fields['message_thread_id'] = $thread_id;
                }

                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $method, $tmp, $name, $mime, $fields ) {
                                return $api->send_media( $method, $id, $tmp, $name, $mime, $fields );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                // Keep a local copy so the sent bubble renders immediately.
                $dir        = Uniom_Connect_Inbox::media_cache_dir();
                $local_name = sha1( $credential_id . '|' . $chat_id . '|' . microtime( true ) . '|' . wp_rand() ) . '.' . ( '' !== $ext ? $ext : 'bin' );
                @move_uploaded_file( $tmp, $dir . $local_name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

                $media = Uniom_Connect_Inbox::extract_media( is_array( $result ) ? $result : array() );
                if ( ! is_array( $media ) ) {
                        $media = array(
                                'kind'      => $kind,
                                'mime_type' => $mime,
                                'file_size' => $size,
                                'file_name' => $name,
                        );
                }
                $media['local'] = $local_name;

                $text = $caption;
                if ( '' === $text ) {
                        /* translators: %s: media kind (photo, voice …) */
                        $text = '[' . sprintf( __( '%s attachment', 'uniom-connect' ), $kind ) . ']';
                }

                $sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
                Uniom_Connect_Inbox::record_outbound(
                        isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $chat_id,
                        $text,
                        isset( $result['message_id'] ) ? (int) $result['message_id'] : 0,
                        $sent_chat,
                        $credential_id,
                        isset( $result['message_thread_id'] ) ? (int) $result['message_thread_id'] : $thread_id,
                        '',
                        $media,
                        $reply_to
                );

                wp_send_json_success( array( 'message' => __( 'Sent.', 'uniom-connect' ) ) );
        }

        /**
         * Edit an outbound message.
         */
        public static function ajax_inbox_edit() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $message_id    = isset( $_POST['message_id'] ) ? (int) $_POST['message_id'] : 0;
                $text          = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';

                if ( '' === $chat_id || $message_id <= 0 || '' === $text ) {
                        wp_send_json_error( array( 'message' => __( 'Nothing to save.', 'uniom-connect' ) ) );
                }

                $api    = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $message_id, $text ) {
                                return $api->edit_message_text( $id, $message_id, $text );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->update(
                        Uniom_Connect_Inbox::table(),
                        array( 'text' => wp_check_invalid_utf8( $text ) ),
                        array(
                                'credential_id' => $credential_id,
                                'chat_id'       => $chat_id,
                                'message_id'    => $message_id,
                                'direction'     => 'out',
                        )
                );

                $pin_key = self::pin_key( $credential_id, $chat_id );
                $local_pin = get_transient( $pin_key );
                if ( is_array( $local_pin ) && (int) $local_pin['message_id'] === $message_id ) {
                        $local_pin['text'] = mb_substr( $text, 0, 200 );
                        set_transient( $pin_key, $local_pin, 30 * DAY_IN_SECONDS );
                }

                wp_send_json_success( array( 'message' => __( 'Saved.', 'uniom-connect' ) ) );
        }

        /**
         * Delete an outbound message (for everyone on platforms that allow it).
         */
        public static function ajax_inbox_delete() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $message_id    = isset( $_POST['message_id'] ) ? (int) $_POST['message_id'] : 0;

                if ( '' === $chat_id || $message_id <= 0 ) {
                        wp_send_json_error( array( 'message' => __( 'Nothing to delete.', 'uniom-connect' ) ) );
                }

                $api    = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $message_id ) {
                                return $api->delete_message( $id, $message_id );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                $wpdb->delete(
                        Uniom_Connect_Inbox::table(),
                        array(
                                'credential_id' => $credential_id,
                                'chat_id'       => $chat_id,
                                'message_id'    => $message_id,
                        )
                );

                $pin_key   = self::pin_key( $credential_id, $chat_id );
                $local_pin = get_transient( $pin_key );
                if ( is_array( $local_pin ) && (int) $local_pin['message_id'] === $message_id ) {
                        delete_transient( $pin_key );
                }

                wp_send_json_success( array( 'message' => __( 'Deleted.', 'uniom-connect' ) ) );
        }

        /**
         * Forward one message to another chat of the same account.
         */
        public static function ajax_inbox_forward() {
                self::guard();

                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $to_chat_id    = isset( $_POST['to_chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['to_chat_id'] ) ) : '';
                $message_id    = isset( $_POST['message_id'] ) ? (int) $_POST['message_id'] : 0;

                if ( '' === $chat_id || '' === $to_chat_id || $message_id <= 0 ) {
                        wp_send_json_error( array( 'message' => __( 'Pick a destination chat.', 'uniom-connect' ) ) );
                }
                if ( $chat_id === $to_chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'Pick a different chat.', 'uniom-connect' ) ) );
                }

                $api    = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $chat_id, $message_id ) {
                                return $api->forward_message( $id, $chat_id, $message_id );
                        },
                        $to_chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }
                wp_send_json_success( array( 'message' => __( 'Forwarded.', 'uniom-connect' ) ) );
        }

        /**
         * Pin or unpin a message (owner/admin chats only).
         */
        public static function ajax_inbox_pin() {
                self::guard();

                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $message_id    = isset( $_POST['message_id'] ) ? (int) $_POST['message_id'] : 0;
                $unpin         = ! empty( $_POST['unpin'] );

                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }

                $api    = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $unpin, $message_id ) {
                                return $unpin ? $api->unpin_message( $id, $message_id ) : $api->pin_message( $id, $message_id );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                delete_transient( 'unium_ci_' . $credential_id . '_' . md5( (string) $chat_id ) );

                $pin_key = self::pin_key( $credential_id, $chat_id );
                if ( $unpin ) {
                        delete_transient( $pin_key );
                } else {
                        global $wpdb;
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $pin_text = (string) $wpdb->get_var(
                                $wpdb->prepare(
                                        'SELECT text FROM ' . Uniom_Connect_Inbox::table() . ' WHERE credential_id = %d AND chat_id = %s AND message_id = %d ORDER BY id DESC LIMIT 1',
                                        $credential_id,
                                        $chat_id,
                                        $message_id
                                )
                        );
                        set_transient(
                                $pin_key,
                                array(
                                        'message_id' => $message_id,
                                        'text'       => mb_substr( $pin_text, 0, 200 ),
                                ),
                                30 * DAY_IN_SECONDS
                        );
                }

                wp_send_json_success( array( 'message' => $unpin ? __( 'Unpinned.', 'uniom-connect' ) : __( 'Pinned.', 'uniom-connect' ) ) );
        }

        /**
         * Toggle this account's reaction on one message (AJAX).
         *
         * `emoji` empty removes the reaction. The fleet answers
         * `setMessageReaction` only where the platform supports it, so the
         * cached capability short-circuits here instead of spending an API
         * call per click. The authoritative reaction list is re-read after a
         * successful write; the client's optimistic pill is replaced by it.
         */
        public static function ajax_inbox_react() {
                self::guard();

                $chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                $message_id    = isset( $_POST['message_id'] ) ? (int) $_POST['message_id'] : 0;
                $emoji         = isset( $_POST['emoji'] ) ? sanitize_text_field( wp_unslash( $_POST['emoji'] ) ) : '';

                if ( '' === $chat_id || $message_id <= 0 ) {
                        wp_send_json_error( array( 'message' => __( 'Nothing to react to.', 'uniom-connect' ) ) );
                }

                // One emoji (or a short ZWJ sequence), never a payload.
                $emoji = trim( preg_replace( '/\s+/u', '', $emoji ) );
                if ( mb_strlen( $emoji ) > 12 ) {
                        wp_send_json_error( array( 'message' => __( 'That is not a reaction.', 'uniom-connect' ) ) );
                }

                $cap_key = 'unium_cap_' . $credential_id;
                $cap     = get_transient( $cap_key );
                if ( is_array( $cap ) && isset( $cap['reactions'] ) && 'unsupported' === $cap['reactions'] ) {
                        wp_send_json_error( array( 'message' => __( 'This platform does not support reactions.', 'uniom-connect' ) ) );
                }
                if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
                        wp_send_json_error( array( 'message' => __( 'This account has no API key.', 'uniom-connect' ) ) );
                }

                $api    = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
                $result = self::retry_native_chat_id(
                        static function ( $id ) use ( $api, $message_id, $emoji ) {
                                return $api->set_message_reaction( $id, $message_id, $emoji );
                        },
                        $chat_id
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $reactions = null;
                $fresh     = $api->get_message_states(
                        array(
                                array(
                                        'chat_id'    => $chat_id,
                                        'message_id' => $message_id,
                                ),
                        )
                );
                if ( ! is_wp_error( $fresh ) && ! empty( $fresh['items'] ) && is_array( $fresh['items'] ) ) {
                        $item      = reset( $fresh['items'] );
                        $reactions = isset( $item['reactions'] ) && is_array( $item['reactions'] ) ? array_values( $item['reactions'] ) : array();
                }

                global $wpdb;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $row = $wpdb->get_row(
                        $wpdb->prepare(
                                'SELECT * FROM ' . Uniom_Connect_Inbox::table() . ' WHERE credential_id = %d AND chat_id = %s AND message_id = %d ORDER BY id DESC LIMIT 1',
                                $credential_id,
                                $chat_id,
                                $message_id
                        ),
                        ARRAY_A
                );
                if ( $row && null !== $reactions ) {
                        Uniom_Connect_Inbox::set_reactions( array( (int) $row['id'] => $reactions ) );
                        $row['reactions'] = wp_json_encode( $reactions );
                }

                wp_send_json_success(
                        array(
                                'message'   => '' === $emoji ? __( 'Reaction removed.', 'uniom-connect' ) : __( 'Reaction saved.', 'uniom-connect' ),
                                'reactions' => null === $reactions ? array() : $reactions,
                                'row'       => $row ? Uniom_Connect_Inbox::ui_row( $row ) : null,
                        )
                );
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
