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
                add_action( 'wp_ajax_unium_disconnect', array( __CLASS__, 'ajax_disconnect' ) );
                add_action( 'wp_ajax_unium_inbox_threads', array( __CLASS__, 'ajax_inbox_threads' ) );
                add_action( 'wp_ajax_unium_inbox_messages', array( __CLASS__, 'ajax_inbox_messages' ) );
                add_action( 'wp_ajax_unium_inbox_reply', array( __CLASS__, 'ajax_inbox_reply' ) );
                add_action( 'wp_ajax_unium_webhook_set', array( __CLASS__, 'ajax_webhook_set' ) );
                add_action( 'wp_ajax_unium_inbox_self_updates', array( __CLASS__, 'ajax_inbox_self_updates' ) );
                add_action( 'wp_ajax_unium_inbox_sync', array( __CLASS__, 'ajax_inbox_sync' ) );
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
         * Credential row card (shared by list rendering).
         *
         * @param array $c Credential.
         * @param bool  $selected Is this the active one?
         * @return string HTML.
         */
        private static function credential_card( $c, $selected ) {
                $platform  = isset( $c['platform_name'] ) ? $c['platform_name'] : '';
                $icon      = self::platform_badge( $platform );
                /*
                 * Prefer our own localized platform name ("بله (Bale)"); the API's
                 * platform_display_name is raw backend data ("بله-حساب") and reads
                 * like an internal label — use it only for unknown platforms.
                 */
                $display   = Uniom_Connect_Woo::platform_known( $platform )
                        ? Uniom_Connect_Woo::platform_display_name( $platform )
                        : ( isset( $c['platform_display_name'] ) && '' !== $c['platform_display_name'] ? $c['platform_display_name'] : Uniom_Connect_Woo::platform_display_name( $platform ) );
                $phone     = isset( $c['phone'] ) ? Uniom_Connect_Api::mask_secret( (string) $c['phone'] ) : '';
                $active    = ! empty( $c['is_active'] );
                $on        = ! empty( $c['is_on'] );
                $reauth    = ! empty( $c['needs_reauth'] );

                $badges = '';
                if ( $selected ) {
                        $badges .= '<span class="uniom-pill uniom-pill-active">' . esc_html__( 'Sending from this', 'uniom-connect' ) . '</span>';
                }
                $badges .= $on
                        ? '<span class="uniom-pill uniom-pill-on">' . esc_html__( 'online', 'uniom-connect' ) . '</span>'
                        : '<span class="uniom-pill uniom-pill-off">' . esc_html__( 'offline', 'uniom-connect' ) . '</span>';
                if ( $reauth ) {
                        $badges .= '<span class="uniom-pill uniom-pill-warn">' . esc_html__( 'needs re-login', 'uniom-connect' ) . '</span>';
                }

                $actions = '<button type="button" class="button button-small" data-cred-test="' . esc_attr( (string) ( $c['id'] ?? 0 ) ) . '">' . esc_html__( 'Test', 'uniom-connect' ) . '</button>';
                if ( ! $selected ) {
                        $actions .= '<button type="button" class="button button-small" data-cred-select="' . esc_attr( (string) ( $c['id'] ?? 0 ) ) . '">' . esc_html__( 'Use this', 'uniom-connect' ) . '</button>';
                }
                $actions .= '<button type="button" class="button button-small button-link-delete" data-cred-delete="' . esc_attr( (string) ( $c['id'] ?? 0 ) ) . '">' . esc_html__( 'Unlink', 'uniom-connect' ) . '</button>';

                return '<div class="uniom-credential' . ( $selected ? ' is-selected' : '' ) . '" data-credential-id="' . esc_attr( (string) $c['id'] ) . '">'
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

                $pat = Uniom_Connect_Settings::get_pat();
                if ( ! $pat ) {
                        wp_send_json_error( array( 'message' => __( 'No PAT connected — use phone login or paste a token.', 'uniom-connect' ) ) );
                }

                $result = Uniom_Connect_Account::instance()->list_credentials( $pat );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                $creds       = isset( $result['credentials'] ) ? (array) $result['credentials'] : array();
                $selected_id = (int) Uniom_Connect_Settings::get( 'credential_id' );

                $html = '';
                foreach ( $creds as $c ) {
                        $html .= self::credential_card( $c, (int) $c['id'] === $selected_id );
                }
                if ( '' === $html ) {
                        $html = '<p class="uniom-muted">' . esc_html__( 'No messenger accounts linked yet — add one below.', 'uniom-connect' ) . '</p>';
                }

                // Whitelist what reaches the browser: ids, labels and states —
                // phones masked, nothing else from the raw API payload.
                $safe = array();
                foreach ( $creds as $c ) {
                        $safe[] = array(
                                'id'          => isset( $c['id'] ) ? (int) $c['id'] : 0,
                                'platform'    => isset( $c['platform_name'] ) ? (string) $c['platform_name'] : '',
                                'display'     => isset( $c['platform_display_name'] ) ? (string) $c['platform_display_name'] : '',
                                'phone'       => isset( $c['phone'] ) ? Uniom_Connect_Api::mask_secret( (string) $c['phone'] ) : '',
                                'is_active'   => ! empty( $c['is_active'] ),
                                'is_on'       => ! empty( $c['is_on'] ),
                                'needs_reauth' => ! empty( $c['needs_reauth'] ),
                        );
                }

                wp_send_json_success(
                        array(
                                'html'        => $html,
                                'credentials' => $safe,
                                'selected_id' => $selected_id,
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
         * Select which credential sends (AJAX) — creates a fresh API key for it.
         */
        public static function ajax_select_credential() {
                self::guard();

                $pat            = Uniom_Connect_Settings::get_pat();
                $credential_id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
                if ( ! $pat || ! $credential_id ) {
                        wp_send_json_error( array( 'message' => __( 'Invalid selection.', 'uniom-connect' ) ) );
                }

                $account = Uniom_Connect_Account::instance();

                // Fetch credential detail for platform/phone.
                $detail = $account->get_credential( $pat, $credential_id );
                if ( is_wp_error( $detail ) ) {
                        wp_send_json_error( array( 'message' => $detail->get_error_message() ) );
                }

                $key_name = 'WordPress — ' . ( isset( $detail['platform_display_name'] ) && '' !== $detail['platform_display_name'] ? $detail['platform_display_name'] : $detail['platform_name'] );
                $key      = $account->create_api_key( $pat, $key_name, $credential_id, array( 'read', 'write' ) );
                if ( is_wp_error( $key ) || empty( $key['api_key'] ) ) {
                        wp_send_json_error(
                                array(
                                        'message' => is_wp_error( $key ) ? $key->get_error_message() : __( 'Key creation failed.', 'uniom-connect' ),
                                )
                        );
                }

                Uniom_Connect_Settings::set_api_key( $key['api_key'], array( 'id' => isset( $key['id'] ) ? (int) $key['id'] : 0 ) );
                Uniom_Connect_Settings::set(
                        array(
                                'credential_id'       => $credential_id,
                                'credential_platform' => isset( $detail['platform_name'] ) ? (string) $detail['platform_name'] : '',
                                'credential_phone'    => isset( $detail['phone'] ) ? (string) $detail['phone'] : '',
                        )
                );

                // Verify with getMe and cache the identity.
                $me = Uniom_Connect_Api::instance()->get_me();
                if ( is_wp_error( $me ) ) {
                        wp_send_json_error( array( 'message' => $me->get_error_message() ) );
                }
                Uniom_Connect_Settings::set(
                        array(
                                'bot_identity'    => isset( $me['first_name'] ) ? $me['first_name'] : '',
                                'bot_identity_id' => isset( $me['id'] ) ? (int) $me['id'] : 0,
                        )
                );

                wp_send_json_success(
                        array(
                                'message'  => __( 'Messenger selected and a dedicated key was created.', 'uniom-connect' ),
                                'identity' => $me,
                                'key_id'   => isset( $key['id'] ) ? (int) $key['id'] : 0,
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
                wp_send_json_success( array( 'message' => __( 'Account unlinked.', 'uniom-connect' ) ) );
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
         * Inbox threads (AJAX).
         */
        public static function ajax_inbox_threads() {
                self::guard();

                $threads = Uniom_Connect_Inbox::threads();
                wp_send_json_success( array( 'threads' => $threads ) );
        }

        /**
         * Inbox messages for one chat (AJAX).
         */
        public static function ajax_inbox_messages() {
                self::guard();

                $chat_id = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                if ( '' === $chat_id ) {
                        wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
                }

                $messages = Uniom_Connect_Inbox::messages( $chat_id );
                Uniom_Connect_Inbox::mark_read( $chat_id );

                wp_send_json_success(
                        array(
                                'messages' => $messages,
                                'unread'   => Uniom_Connect_Inbox::unread_count(),
                        )
                );
        }

        /**
         * Reply from the inbox (AJAX).
         */
        public static function ajax_inbox_reply() {
                self::guard();

                $chat_id = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
                $text    = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';

                if ( '' === $chat_id || '' === $text ) {
                        wp_send_json_error( array( 'message' => __( 'Write a message first.', 'uniom-connect' ) ) );
                }

                $api    = Uniom_Connect_Api::instance();
                $result = $api->send_message( $chat_id, $text );

                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                Uniom_Connect_Inbox::record_outbound( $chat_id, $text, isset( $result['message_id'] ) ? (int) $result['message_id'] : 0 );
                wp_send_json_success( array( 'message' => __( 'Sent.', 'uniom-connect' ) ) );
        }

        /**
         * Set / remove the receive webhook (AJAX).
         */
        public static function ajax_webhook_set() {
                self::guard();

                $remove = ! empty( $_POST['remove'] );

                $api = Uniom_Connect_Api::instance();
                if ( $remove ) {
                        $result = $api->set_webhook( '' );
                        if ( is_wp_error( $result ) ) {
                                wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                        }
                        Uniom_Connect_Settings::set( 'inbox_mode', 'poll' );
                        $message = __( 'Webhook removed — polling is active again.', 'uniom-connect' );
                } else {
                        $webhook_url = Uniom_Connect_Inbox::webhook_url();
                        if ( 0 !== strpos( strtolower( $webhook_url ), 'https://' ) ) {
                                wp_send_json_error( array( 'message' => __( 'Webhook needs a public HTTPS address. This site is HTTP — use Polling, or enable HTTPS and try again.', 'uniom-connect' ) ) );
                        }
                        $result = $api->set_webhook(
                                $webhook_url,
                                Uniom_Connect_Inbox::webhook_secret_token(),
                                array( 'message', 'edited_message', 'channel_post' )
                        );
                        if ( is_wp_error( $result ) ) {
                                wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                        }
                        Uniom_Connect_Settings::set( 'inbox_mode', 'webhook' );
                        $message = __( 'Webhook activated — replies now arrive instantly.', 'uniom-connect' );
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

                Uniom_Connect_Inbox::poll();
                wp_send_json_success(
                        array(
                                'synced' => true,
                                'unread' => Uniom_Connect_Inbox::unread_count(),
                        )
                );
        }

        /**
         * Toggle "include messages sent from other devices" on the credential.
         */
        public static function ajax_inbox_self_updates() {
                self::guard();

                $enabled = ! empty( $_POST['enabled'] );
                Uniom_Connect_Settings::set( 'inbox_self_updates', $enabled );

                $credential_id = (int) Uniom_Connect_Settings::get( 'credential_id' );
                if ( ! Uniom_Connect_Settings::has_account_access() || ! $credential_id ) {
                        wp_send_json_success(
                                array(
                                        'message' => __( 'Saved on this site. Connect the account with phone login to apply it to Uniom.', 'uniom-connect' ),
                                )
                        );
                }

                delete_transient( 'unium_connect_self_updates_' . $credential_id );
                $result = Uniom_Connect_Account::instance()->update_credential_settings(
                        Uniom_Connect_Settings::get_pat(),
                        $credential_id,
                        array( 'include_self_updates' => $enabled )
                );
                if ( is_wp_error( $result ) ) {
                        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
                }

                if ( $enabled ) {
                        set_transient( 'unium_connect_self_updates_' . $credential_id, 1, DAY_IN_SECONDS );
                        $message = __( 'Synced. Messages sent from your other devices will appear as outgoing.', 'uniom-connect' );
                } else {
                        $message = __( 'Synced. Messages from other devices are no longer sent to this inbox.', 'uniom-connect' );
                }
                wp_send_json_success( array( 'message' => $message ) );
        }
}
