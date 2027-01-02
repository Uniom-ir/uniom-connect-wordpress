<?php
/**
 * WordPress Admin UI for Uniom Connect v3.0.0.
 *
 * Pages:
 *  - Dashboard (status cards, queue actions, usage & billing, test send)
 *  - Inbox (mounts #uniom-chat-app and localizes window.UniomChat)
 *  - Notifications (grouped event accordions, ChatPicker, team/customer templates, Woo status overrides)
 *  - Connected Accounts (sync, power toggle, test, reauth modal, default, inline unlink, add account modal)
 *  - Logs (wp-list-table, filters, delivery state refresh, expandable message, retry, bidi-safe pagination)
 *  - Settings (gateway, privacy/opt-in, inbox mode/webhook, floating widget editor, formatting/retention, danger zone)
 *  - Setup Wizard alias (?page=uniom-connect&tab=wizard)
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Admin {

	/** Menu slug prefix. */
	const SLUG = 'uniom-connect';

	/** Capability matching Uniom_Connect_Inbox::guard(). */
	const CAP = 'manage_options';

	/** @var array<string,string>|null Cached platform icon map. */
	private static $icons_cache = null;

	/**
	 * Wire admin hooks.
	 */
	public static function init() {
		// Connect checkout opt-in default setting to WooCommerce filter.
		add_filter( 'uniom_connect_checkout_optin_default', array( __CLASS__, 'filter_checkout_optin_default' ) );

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_redirect_after_activation' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post_actions' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . UNIOM_CONNECT_BASENAME, array( __CLASS__, 'plugin_action_links' ) );

		$ajax = array(
			'uniom_usage'                  => 'ajax_usage',
			'uniom_queue_process'          => 'ajax_queue_process',
			'uniom_test_send'              => 'ajax_test_send',
			'uniom_health_check'           => 'ajax_health_check',
			'uniom_dismiss_notice'         => 'ajax_dismiss_notice',
			'uniom_dialogs'                => 'ajax_dialogs',
			'uniom_event_preview'          => 'ajax_event_preview',
			'uniom_accounts_list'          => 'ajax_accounts_list',
			'uniom_account_power'          => 'ajax_account_power',
			'uniom_account_test'           => 'ajax_account_test',
			'uniom_account_default'        => 'ajax_account_default',
			'uniom_account_delete'         => 'ajax_account_delete',
			'uniom_account_reauth_start'   => 'ajax_account_reauth_start',
			'uniom_account_reauth_verify'  => 'ajax_account_reauth_verify',
			'uniom_account_reauth_resend'  => 'ajax_account_reauth_resend',
			'uniom_account_reauth_token'   => 'ajax_account_reauth_token',
			'uniom_logs_query'             => 'ajax_logs_query',
			'uniom_logs_refresh_states'    => 'ajax_logs_refresh_states',
			'uniom_logs_clear'             => 'ajax_logs_clear',
			'uniom_log_retry'              => 'ajax_log_retry',
			'uniom_disconnect'             => 'ajax_disconnect',
		);
		foreach ( $ajax as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Filter WooCommerce classic checkout opt-in default from saved preference.
	 *
	 * @param bool $default Current default.
	 * @return bool
	 */
	public static function filter_checkout_optin_default( $default ) {
		$stored = Uniom_Connect_Settings::get( 'checkout_optin_default', null );
		if ( null === $stored ) {
			return (bool) $default;
		}
		return (bool) $stored;
	}

	/* ---------------------------------------------------------------------
	 * Required Public Cross-Class Asset Helpers.
	 * ------------------------------------------------------------------- */

	/**
	 * Map of platform icon slugs to plugin asset URLs.
	 *
	 * @return array<string,string>
	 */
	public static function platform_icons() {
		if ( null !== self::$icons_cache ) {
			return self::$icons_cache;
		}
		$base              = UNIOM_CONNECT_URL . 'assets/icons/';
		self::$icons_cache = array(
			'bale'        => $base . 'bale.png',
			'basalam'     => $base . 'basalam.svg',
			'eitaa'       => $base . 'eitaa.svg',
			'instagram'   => $base . 'instagram.svg',
			'rubika'      => $base . 'rubika.png',
			'soroushplus' => $base . 'soroushplus.svg',
			'telegram'    => $base . 'telegram.svg',
			'virasty'     => $base . 'virasty.png',
			'whatsapp'    => $base . 'whatsapp.svg',
		);
		return self::$icons_cache;
	}

	/**
	 * Asset URL for a platform icon (or empty string if unknown).
	 *
	 * @param string $platform Platform slug.
	 * @return string
	 */
	public static function platform_icon_url( $platform ) {
		$slug = class_exists( 'Uniom_Connect_Woo' )
			? Uniom_Connect_Woo::platform_icon_slug( $platform )
			: strtolower( trim( (string) $platform ) );
		$icons = self::platform_icons();
		return ( '' !== $slug && isset( $icons[ $slug ] ) ) ? $icons[ $slug ] : '';
	}

	/**
	 * Full-color Uniom brand logo URL.
	 *
	 * @return string
	 */
	public static function brand_logo_url() {
		return UNIOM_CONNECT_URL . 'assets/uniom-logo.svg';
	}

	/**
	 * Monochrome base64-encoded SVG data URI for WP admin menu icon
	 * so WordPress color schemes recolor it cleanly.
	 *
	 * @return string
	 */
	public static function icon_svg() {
		$path = UNIOM_CONNECT_DIR . 'assets/icon.svg';
		if ( is_readable( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$svg = file_get_contents( $path );
			if ( is_string( $svg ) && '' !== trim( $svg ) ) {
				return 'data:image/svg+xml;base64,' . base64_encode( $svg );
			}
		}
		return 'dashicons-format-chat';
	}

	/* ---------------------------------------------------------------------
	 * Menu, Routing & Redirects.
	 * ------------------------------------------------------------------- */

	/**
	 * Register top-level menu and native submenus.
	 */
	public static function register_menu() {
		$unread     = class_exists( 'Uniom_Connect_Inbox' ) ? Uniom_Connect_Inbox::unread_count() : 0;
		$badge_html = '';
		if ( $unread > 0 ) {
			$badge_text = Uniom_Connect_Jalali::localize_digits( (string) ( $unread > 99 ? '99+' : $unread ) );
			$badge_html = ' <span class="update-plugins count-' . (int) $unread . '"><span class="plugin-count">' . esc_html( $badge_text ) . '</span></span>';
		}

		add_menu_page(
			__( 'Uniom Connect', 'uniom-connect' ),
			__( 'Uniom Connect', 'uniom-connect' ) . $badge_html,
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			self::icon_svg(),
			58
		);

		$submenus = array(
			self::SLUG                   => __( 'Dashboard', 'uniom-connect' ),
			self::SLUG . '-inbox'        => __( 'Inbox', 'uniom-connect' ) . $badge_html,
			self::SLUG . '-notifications' => __( 'Notifications', 'uniom-connect' ),
			self::SLUG . '-accounts'     => __( 'Accounts', 'uniom-connect' ),
			self::SLUG . '-logs'         => __( 'Logs', 'uniom-connect' ),
			self::SLUG . '-settings'     => __( 'Settings', 'uniom-connect' ),
		);

		foreach ( $submenus as $slug => $label ) {
			add_submenu_page(
				self::SLUG,
				wp_strip_all_tags( $label ) . ' - ' . __( 'Uniom Connect', 'uniom-connect' ),
				$label,
				self::CAP,
				$slug,
				array( __CLASS__, 'render_page' )
			);
		}
	}

	/**
	 * Add Settings shortcut link on Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public static function plugin_action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG . ( Uniom_Connect_Settings::is_connected() ? '-settings' : '' ) );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'uniom-connect' ) . '</a>'
		);
		return $links;
	}

	/**
	 * One-time activation redirect to setup wizard when disconnected.
	 */
	public static function maybe_redirect_after_activation() {
		if ( ! get_transient( 'uniom_connect_just_activated' ) ) {
			return;
		}
		delete_transient( 'uniom_connect_just_activated' );
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( self::CAP ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['activate-multi'] ) ) {
			return;
		}
		if ( ! Uniom_Connect_Settings::is_connected() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&tab=wizard' ) );
			exit;
		}
	}

	/**
	 * Determine current admin tab from submenu slug or ?tab= query param.
	 *
	 * @return string
	 */
	public static function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		$page_map = array(
			self::SLUG . '-inbox'         => 'inbox',
			self::SLUG . '-notifications' => 'notifications',
			self::SLUG . '-accounts'      => 'accounts',
			self::SLUG . '-logs'          => 'logs',
			self::SLUG . '-settings'      => 'settings',
		);

		if ( isset( $page_map[ $page ] ) ) {
			return $page_map[ $page ];
		}

		$allowed = array( 'dashboard', 'wizard', 'inbox', 'notifications', 'accounts', 'logs', 'settings' );
		if ( '' !== $tab && in_array( $tab, $allowed, true ) ) {
			return $tab;
		}

		// Show Setup Wizard by default on root page when disconnected unless bypassed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$skip = ! empty( $_GET['skip_wizard'] );
		if ( ! Uniom_Connect_Settings::is_connected() && ! $skip && ! get_option( 'uniom_connect_wizard_done' ) ) {
			return 'wizard';
		}

		return 'dashboard';
	}

	/**
	 * Canonical URL for a tab.
	 *
	 * @param string $tab Tab slug.
	 * @return string
	 */
	public static function tab_url( $tab ) {
		switch ( $tab ) {
			case 'inbox':
				return admin_url( 'admin.php?page=' . self::SLUG . '-inbox' );
			case 'notifications':
				return admin_url( 'admin.php?page=' . self::SLUG . '-notifications' );
			case 'accounts':
				return admin_url( 'admin.php?page=' . self::SLUG . '-accounts' );
			case 'logs':
				return admin_url( 'admin.php?page=' . self::SLUG . '-logs' );
			case 'settings':
				return admin_url( 'admin.php?page=' . self::SLUG . '-settings' );
			case 'wizard':
				return admin_url( 'admin.php?page=' . self::SLUG . '&tab=wizard' );
			default:
				return admin_url( 'admin.php?page=' . self::SLUG . '&tab=dashboard' );
		}
	}

	/**
	 * Check if current admin hook belongs to Uniom Connect.
	 *
	 * @param string $hook Hook suffix.
	 * @return bool
	 */
	private static function is_plugin_screen( $hook = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 0 === strpos( $page, self::SLUG ) ) {
			return true;
		}
		return '' !== $hook && false !== strpos( $hook, self::SLUG );
	}

	/* ---------------------------------------------------------------------
	 * Asset Enqueuing & Localization.
	 * ------------------------------------------------------------------- */

	/**
	 * Enqueue CSS/JS strictly on Uniom Connect screens.
	 * Chat assets are enqueued ONLY on the Inbox screen.
	 *
	 * @param string $hook Current screen hook suffix.
	 */
	public static function enqueue_assets( $hook ) {
		if ( ! self::is_plugin_screen( $hook ) ) {
			return;
		}

		$tab = self::current_tab();

		wp_enqueue_style(
			'uniom-connect-admin',
			UNIOM_CONNECT_URL . 'admin/css/uniom-admin.css',
			array(),
			UNIOM_CONNECT_VERSION
		);

		wp_enqueue_script(
			'uniom-connect-admin',
			UNIOM_CONNECT_URL . 'admin/js/uniom-admin.js',
			array( 'jquery' ),
			UNIOM_CONNECT_VERSION,
			true
		);

		$is_fa    = Uniom_Connect_Jalali::is_persian();
		$is_rtl   = is_rtl();
		$accounts = array();
		foreach ( Uniom_Connect_Settings::get_accounts() as $a ) {
			$cid        = isset( $a['credential_id'] ) ? (int) $a['credential_id'] : 0;
			$plat       = isset( $a['platform'] ) ? (string) $a['platform'] : '';
			$name       = ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $cid );
			$accounts[] = array(
				'id'            => $cid,
				'platform'      => $plat,
				'platform_name' => Uniom_Connect_Woo::platform_display_name( $plat ),
				'icon_url'      => self::platform_icon_url( $plat ),
				'display_name'  => $name,
				'is_default'    => ! empty( $a['is_default'] ),
			);
		}

		wp_localize_script(
			'uniom-connect-admin',
			'UniomAdmin',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'uniom_admin' ),
				'tab'        => $tab,
				'isRtl'      => $is_rtl,
				'isFa'       => $is_fa,
				'locale'     => determine_locale(),
				'connected'  => Uniom_Connect_Settings::is_connected(),
				'hasPat'     => Uniom_Connect_Account::has_pat(),
				'defaultCid' => (int) Uniom_Connect_Settings::get( 'credential_id', 0 ),
				'accounts'   => $accounts,
				'icons'      => self::platform_icons(),
				'sampleData' => Uniom_Connect_Templates::sample_data(),
				'urls'       => array(
					'dashboard'     => self::tab_url( 'dashboard' ),
					'notifications' => self::tab_url( 'notifications' ),
					'accounts'      => self::tab_url( 'accounts' ),
					'wizard'        => self::tab_url( 'wizard' ),
					'inbox'         => self::tab_url( 'inbox' ),
				),
				'i18n'       => array(
					'loading'            => __( 'Loading…', 'uniom-connect' ),
					'saving'             => __( 'Saving…', 'uniom-connect' ),
					'sending'            => __( 'Sending…', 'uniom-connect' ),
					'failed'             => __( 'Request failed. Please try again.', 'uniom-connect' ),
					'filterChats'        => __( 'Filter chats…', 'uniom-connect' ),
					'noResults'          => __( 'No results found.', 'uniom-connect' ),
					'noDialogs'          => __( 'No chats found. You can enter a @username, +phone, or chat ID manually.', 'uniom-connect' ),
					'noPlatforms'        => __( 'No messenger platforms are currently available.', 'uniom-connect' ),
					'chooseMethod'       => __( 'Choose method', 'uniom-connect' ),
					'remove'             => __( 'Remove', 'uniom-connect' ),
					'defaultBadge'       => __( 'Default', 'uniom-connect' ),
					'activeBadge'        => __( 'Active', 'uniom-connect' ),
					'pausedBadge'        => __( 'Paused', 'uniom-connect' ),
					'expiredBadge'       => __( 'Needs re-auth', 'uniom-connect' ),
					'noKeyBadge'         => __( 'No API key', 'uniom-connect' ),
					'powerOn'            => __( 'Resume', 'uniom-connect' ),
					'powerOff'           => __( 'Pause', 'uniom-connect' ),
					'test'               => __( 'Test', 'uniom-connect' ),
					'reauth'             => __( 'Re-auth', 'uniom-connect' ),
					'setDefault'         => __( 'Set default', 'uniom-connect' ),
					'unlink'             => __( 'Unlink', 'uniom-connect' ),
					'confirmUnlink'      => __( 'Unlink this account from Uniom?', 'uniom-connect' ),
					'confirmBtn'         => __( 'Confirm', 'uniom-connect' ),
					'cancelBtn'          => __( 'Cancel', 'uniom-connect' ),
					'selectBtn'          => __( 'Use this account', 'uniom-connect' ),
					'connected'          => __( 'Connected', 'uniom-connect' ),
					'reauthDone'         => __( 'Account re-authenticated.', 'uniom-connect' ),
					'copied'             => __( 'Copied!', 'uniom-connect' ),
					'copyFailed'         => __( 'Could not copy automatically. Select the URL and copy it manually.', 'uniom-connect' ),
					'billingDisabled'    => __( 'Billing and monetary reports are disabled on this gateway.', 'uniom-connect' ),
					'billingSuspended'   => __( 'Your Uniom account is currently suspended due to billing. Top up your wallet to resume sending.', 'uniom-connect' ),
					'freePlan'           => __( 'Free plan', 'uniom-connect' ),
					'paygPlan'           => __( 'Pay-as-you-go', 'uniom-connect' ),
					'unlimited'          => __( 'Unlimited', 'uniom-connect' ),
					'messages'           => __( 'Messages', 'uniom-connect' ),
					'voiceMinutes'       => __( 'Voice minutes', 'uniom-connect' ),
					'apiOps'             => __( 'API calls', 'uniom-connect' ),
					'walletBalance'      => __( 'Wallet balance', 'uniom-connect' ),
					'periodCost'         => __( 'Period cost', 'uniom-connect' ),
					'accountCosts'       => __( 'Per-account usage & connection cost', 'uniom-connect' ),
					'account'            => __( 'Account', 'uniom-connect' ),
					'dailyCost'          => __( 'Daily cost', 'uniom-connect' ),
					'totalCost'          => __( 'Total cost', 'uniom-connect' ),
					'noAccounts'         => __( 'No messenger accounts connected yet.', 'uniom-connect' ),
					'noAccountsHint'     => __( 'Click Add account to link Eitaa, Bale, Telegram, WhatsApp, or another messenger.', 'uniom-connect' ),
					'retry'              => __( 'Retry', 'uniom-connect' ),
					'showMessage'        => __( 'View message', 'uniom-connect' ),
					'hideMessage'        => __( 'Hide message', 'uniom-connect' ),
					'noLogs'             => __( 'No log entries match your filters.', 'uniom-connect' ),
					'logsCleared'        => __( 'Old logs cleared.', 'uniom-connect' ),
					'statesRefreshed'    => __( 'Delivery states refreshed.', 'uniom-connect' ),
					'queuedRetry'        => __( 'Message queued for retry.', 'uniom-connect' ),
					'uncertainTip'       => __( 'Gateway timed out (504). Outcome unknown; not retried automatically to avoid duplicates.', 'uniom-connect' ),
					'webhookActive'      => __( 'Webhook active', 'uniom-connect' ),
					'pollingActive'      => __( 'Polling active (1 min)', 'uniom-connect' ),
					'enableWebhook'      => __( 'Switch to webhook', 'uniom-connect' ),
					'disableWebhook'     => __( 'Switch to polling', 'uniom-connect' ),
					'qrTimeout'          => __( 'QR pairing timed out. Start a new session to try again.', 'uniom-connect' ),
					'waitingConfirm'     => __( 'Waiting for confirmation in the messenger app…', 'uniom-connect' ),
					'pairCodePrompt'     => __( 'Enter this pairing code inside your messenger app under Linked Devices.', 'uniom-connect' ),
					'qrPrompt'           => __( 'Scan this QR code from your messenger app under Linked Devices.', 'uniom-connect' ),
					'redirectPrompt'     => __( 'Open the authorization page in a new tab, finish signing in, then click the button below.', 'uniom-connect' ),
					'previewSource'      => __( 'Source:', 'uniom-connect' ),
					'emptyPreview'       => __( '(empty message)', 'uniom-connect' ),
					'pageOf'             => __( 'Page %1$s of %2$s', 'uniom-connect' ),
					'totalItems'         => __( '%s items', 'uniom-connect' ),
					'statusLabels'       => array(
						'sent'      => __( 'Sent', 'uniom-connect' ),
						'delivered' => __( 'Delivered', 'uniom-connect' ),
						'read'      => __( 'Read', 'uniom-connect' ),
						'seen'      => __( 'Read', 'uniom-connect' ),
						'failed'    => __( 'Failed', 'uniom-connect' ),
						'retrying'  => __( 'Retrying', 'uniom-connect' ),
						'queued'    => __( 'Queued', 'uniom-connect' ),
						'uncertain' => __( 'Uncertain', 'uniom-connect' ),
						'deleted'   => __( 'Deleted', 'uniom-connect' ),
					),
					'statusIcons'        => array(
						'sent'      => '✓',
						'delivered' => '✓✓',
						'read'      => '✓✓',
						'seen'      => '✓✓',
					),
					'queueProcessed'     => __( 'Processed: %1$s sent, %2$s retried, %3$s failed, %4$s uncertain.', 'uniom-connect' ),
					'disconnected'       => __( 'Disconnected from Uniom.', 'uniom-connect' ),
					'channelPlaceholder' => __( 'Label (e.g. Support)', 'uniom-connect' ),
					'urlPlaceholder'     => 'https://eitaa.com/yourshop',
					'widgetRowRemoved'   => __( 'Link removed.', 'uniom-connect' ),
					'reauthSendOtp'      => __( 'Send code', 'uniom-connect' ),
					'reauthOtpSent'      => __( 'Verification code sent.', 'uniom-connect' ),
					'reauthNeeds2fa'     => __( 'Enter your two-step verification password.', 'uniom-connect' ),
				),
			)
		);

		// Enqueue Inbox / Live Chat assets ONLY on the Inbox screen.
		if ( 'inbox' === $tab ) {
			$chat_css = UNIOM_CONNECT_DIR . 'admin/css/uniom-chat.css';
			$chat_js  = UNIOM_CONNECT_DIR . 'admin/js/uniom-chat.js';

			if ( file_exists( $chat_css ) ) {
				wp_enqueue_style(
					'uniom-connect-chat',
					UNIOM_CONNECT_URL . 'admin/css/uniom-chat.css',
					array( 'uniom-connect-admin' ),
					UNIOM_CONNECT_VERSION
				);
			}

			wp_register_script(
				'uniom-connect-chat',
				UNIOM_CONNECT_URL . 'admin/js/uniom-chat.js',
				array(),
				UNIOM_CONNECT_VERSION,
				true
			);

			wp_localize_script(
				'uniom-connect-chat',
				'UniomChat',
				array(
					'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
					'nonce'      => wp_create_nonce( 'uniom_admin' ),
					'restNonce'  => wp_create_nonce( 'wp_rest' ),
					'isRtl'      => $is_rtl,
					'isFa'       => $is_fa,
					'locale'     => determine_locale(),
					'patternUrl' => UNIOM_CONNECT_URL . 'assets/chat-pattern.svg',
					'icons'      => self::platform_icons(),
					'inboxMode'  => (string) Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ),
					'webhookUrl' => Uniom_Connect_Inbox::webhook_url(),
					'i18n'       => array(
						'account'              => __( 'Account', 'uniom-connect' ),
						'add'                  => __( 'Add', 'uniom-connect' ),
						'all_accounts'         => __( 'All accounts', 'uniom-connect' ),
						'archive'              => __( 'Archive', 'uniom-connect' ),
						'attach_file'          => __( 'Attach file', 'uniom-connect' ),
						'audio_error'          => __( 'Could not play audio.', 'uniom-connect' ),
						'back'                 => __( 'Back', 'uniom-connect' ),
						'bio'                  => __( 'Bio', 'uniom-connect' ),
						'cancel'               => __( 'Cancel', 'uniom-connect' ),
						'chat_actions'         => __( 'Chat actions', 'uniom-connect' ),
						'chat_id_label'        => __( 'Chat ID', 'uniom-connect' ),
						'chat_info'            => __( 'Chat info', 'uniom-connect' ),
						'chats'                => __( 'Chats', 'uniom-connect' ),
						'clear_search'         => __( 'Clear search', 'uniom-connect' ),
						'close'                => __( 'Close', 'uniom-connect' ),
						'close_poll'           => __( 'Close poll', 'uniom-connect' ),
						'composer_placeholder' => __( 'Write a message…', 'uniom-connect' ),
						'contact'              => __( 'Contact', 'uniom-connect' ),
						'contacts'             => __( 'Contacts', 'uniom-connect' ),
						'copied'               => __( 'Copied!', 'uniom-connect' ),
						'copy'                 => __( 'Copy', 'uniom-connect' ),
						'copy_url'             => __( 'Copy URL', 'uniom-connect' ),
						'current_mode'         => __( 'Current mode', 'uniom-connect' ),
						'delete'               => __( 'Delete', 'uniom-connect' ),
						'delete_confirm_in'    => __( 'Remove this incoming message from the local inbox?', 'uniom-connect' ),
						'delete_confirm_out'   => __( 'Delete this message from the chat?', 'uniom-connect' ),
						'delete_message'       => __( 'Delete message', 'uniom-connect' ),
						'deleted'              => __( 'Deleted', 'uniom-connect' ),
						'density'              => __( 'Density', 'uniom-connect' ),
						'density_comfortable'  => __( 'Comfortable', 'uniom-connect' ),
						'density_compact'      => __( 'Compact', 'uniom-connect' ),
						'disable_webhook'      => __( 'Switch to polling', 'uniom-connect' ),
						'download'             => __( 'Download', 'uniom-connect' ),
						'draft_prefix'         => __( 'Draft:', 'uniom-connect' ),
						'drop_file_here'       => __( 'Drop file here to send', 'uniom-connect' ),
						'edit'                 => __( 'Edit', 'uniom-connect' ),
						'edit_order'           => __( 'Edit order', 'uniom-connect' ),
						'edited'               => __( 'edited', 'uniom-connect' ),
						'editing_message'      => __( 'Editing message', 'uniom-connect' ),
						'emoji'                => __( 'Emoji', 'uniom-connect' ),
						'enable_webhook'       => __( 'Switch to webhook', 'uniom-connect' ),
						'error_generic'        => __( 'Something went wrong.', 'uniom-connect' ),
						'error_network'        => __( 'Network error. Please try again.', 'uniom-connect' ),
						'fmt_bold'             => __( 'Bold', 'uniom-connect' ),
						'fmt_code'             => __( 'Code', 'uniom-connect' ),
						'fmt_italic'           => __( 'Italic', 'uniom-connect' ),
						'fmt_link'             => __( 'Link', 'uniom-connect' ),
						'folder_all'           => __( 'All', 'uniom-connect' ),
						'folder_archived'      => __( 'Archived', 'uniom-connect' ),
						'folder_bots'          => __( 'Bots', 'uniom-connect' ),
						'folder_channels'      => __( 'Channels', 'uniom-connect' ),
						'folder_direct'        => __( 'Direct', 'uniom-connect' ),
						'folder_groups'        => __( 'Groups', 'uniom-connect' ),
						'folder_unread'        => __( 'Unread', 'uniom-connect' ),
						'font_size'            => __( 'Font size', 'uniom-connect' ),
						'forward'              => __( 'Forward', 'uniom-connect' ),
						'forward_message'      => __( 'Forward message', 'uniom-connect' ),
						'forwarded'            => __( 'Message forwarded.', 'uniom-connect' ),
						'forwarded_from'       => __( 'Forwarded from', 'uniom-connect' ),
						'hide_sender_copy'     => __( 'Send as copy (hide sender)', 'uniom-connect' ),
						'inbox_title'          => __( 'Inbox', 'uniom-connect' ),
						'insert'               => __( 'Insert', 'uniom-connect' ),
						'insert_order'         => __( 'Insert order summary', 'uniom-connect' ),
						'invalid_url'          => __( 'Enter a valid http:// or https:// URL.', 'uniom-connect' ),
						'link_text'            => __( 'Link text', 'uniom-connect' ),
						'link_text_ph'         => __( 'Example link', 'uniom-connect' ),
						'load_older'           => __( 'Load older messages', 'uniom-connect' ),
						'loading'              => __( 'Loading…', 'uniom-connect' ),
						'location'             => __( 'Location', 'uniom-connect' ),
						'mark_read'            => __( 'Mark as read', 'uniom-connect' ),
						'mark_unread'          => __( 'Mark as unread', 'uniom-connect' ),
						'message_edited'       => __( 'Message edited.', 'uniom-connect' ),
						'mode_polling'         => __( 'Polling (1 min)', 'uniom-connect' ),
						'mode_webhook'         => __( 'Webhook (instant)', 'uniom-connect' ),
						'msg_not_loaded'       => __( 'Referenced message is not loaded yet.', 'uniom-connect' ),
						'mute'                 => __( 'Mute', 'uniom-connect' ),
						'muted'                => __( 'Muted', 'uniom-connect' ),
						'new_chat'             => __( 'New chat', 'uniom-connect' ),
						'new_chat_target'      => __( 'Phone, @username, or chat ID', 'uniom-connect' ),
						'next'                 => __( 'Next', 'uniom-connect' ),
						'next_match'           => __( 'Next match', 'uniom-connect' ),
						'no_chats'             => __( 'No conversations yet. Sync chats or wait for incoming messages.', 'uniom-connect' ),
						'no_contacts'          => __( 'No contacts found.', 'uniom-connect' ),
						'no_items'             => __( 'No items found.', 'uniom-connect' ),
						'no_messages'          => __( 'No messages yet.', 'uniom-connect' ),
						'no_quick_replies'     => __( 'No quick replies saved.', 'uniom-connect' ),
						'no_results'           => __( 'No results found.', 'uniom-connect' ),
						'notification_sound'   => __( 'Notification sound', 'uniom-connect' ),
						'open_image'           => __( 'Open image', 'uniom-connect' ),
						'open_map'             => __( 'Open map', 'uniom-connect' ),
						'order_label'          => __( 'Order', 'uniom-connect' ),
						'orders_count'         => __( 'Orders', 'uniom-connect' ),
						'pause'                => __( 'Pause', 'uniom-connect' ),
						'phone'                => __( 'Phone', 'uniom-connect' ),
						'pin'                  => __( 'Pin', 'uniom-connect' ),
						'pinned'               => __( 'Pinned', 'uniom-connect' ),
						'pinned_message'       => __( 'Pinned message', 'uniom-connect' ),
						'play'                 => __( 'Play', 'uniom-connect' ),
						'playback_speed'       => __( 'Playback speed', 'uniom-connect' ),
						'poll'                 => __( 'Poll', 'uniom-connect' ),
						'poll_closed'          => __( 'Poll closed', 'uniom-connect' ),
						'prev'                 => __( 'Previous', 'uniom-connect' ),
						'prev_match'           => __( 'Previous match', 'uniom-connect' ),
						'preview'              => __( 'Preview', 'uniom-connect' ),
						'preview_error'        => __( 'Could not load preview.', 'uniom-connect' ),
						'qr_text_ph'           => __( 'Reply text…', 'uniom-connect' ),
						'qr_title_ph'          => __( 'Title (e.g. Greeting)', 'uniom-connect' ),
						'quick_replies'        => __( 'Quick replies', 'uniom-connect' ),
						'quick_replies_editor' => __( 'Manage quick replies', 'uniom-connect' ),
						'react'                => __( 'React', 'uniom-connect' ),
						'remove_file'          => __( 'Remove file', 'uniom-connect' ),
						'reply'                => __( 'Reply', 'uniom-connect' ),
						'replying_to'          => __( 'Replying to', 'uniom-connect' ),
						'resolve_placeholder'  => __( '+989123456789, @username, or ID', 'uniom-connect' ),
						'save_quick_replies'   => __( 'Save quick replies', 'uniom-connect' ),
						'saved'                => __( 'Saved.', 'uniom-connect' ),
						'scroll_bottom'        => __( 'Scroll to bottom', 'uniom-connect' ),
						'search_chats'         => __( 'Search chats…', 'uniom-connect' ),
						'search_emoji'         => __( 'Search emoji…', 'uniom-connect' ),
						'search_in_chat'       => __( 'Search in chat', 'uniom-connect' ),
						'search_in_chat_ph'    => __( 'Find in conversation…', 'uniom-connect' ),
						'search_placeholder'   => __( 'Search chats, messages, files…', 'uniom-connect' ),
						'searching'            => __( 'Searching…', 'uniom-connect' ),
						'seek_audio'           => __( 'Seek audio', 'uniom-connect' ),
						'select_chat_desc'     => __( 'Choose a conversation from the list to view history and reply.', 'uniom-connect' ),
						'select_chat_title'    => __( 'Select a chat', 'uniom-connect' ),
						'select_target_chat'   => __( 'Select target chat', 'uniom-connect' ),
						'send'                 => __( 'Send', 'uniom-connect' ),
						'send_as_file'         => __( 'Send as file', 'uniom-connect' ),
						'send_hotkey'          => __( 'Ctrl+Enter to send', 'uniom-connect' ),
						'settings'             => __( 'Settings', 'uniom-connect' ),
						'silent_send'          => __( 'Send silently', 'uniom-connect' ),
						'start'                => __( 'Start', 'uniom-connect' ),
						'start_chat'           => __( 'Start chat', 'uniom-connect' ),
						'state_delivered'      => __( 'Delivered', 'uniom-connect' ),
						'state_failed'         => __( 'Failed', 'uniom-connect' ),
						'state_read'           => __( 'Read', 'uniom-connect' ),
						'state_sent'           => __( 'Sent', 'uniom-connect' ),
						'state_uncertain'      => __( 'Uncertain', 'uniom-connect' ),
						'states_updated'       => __( 'Read states updated.', 'uniom-connect' ),
						'sync_dialogs'         => __( 'Sync chats', 'uniom-connect' ),
						'sync_states'          => __( 'Sync read states', 'uniom-connect' ),
						'synced_dialogs'       => __( 'Chats synced.', 'uniom-connect' ),
						'tab_chats'            => __( 'Chats', 'uniom-connect' ),
						'tab_files'            => __( 'Files', 'uniom-connect' ),
						'tab_links'            => __( 'Links', 'uniom-connect' ),
						'tab_media'            => __( 'Media', 'uniom-connect' ),
						'tab_members'          => __( 'Members', 'uniom-connect' ),
						'tab_messages'         => __( 'Messages', 'uniom-connect' ),
						'tab_voice'            => __( 'Voice', 'uniom-connect' ),
						'theme'                => __( 'Theme', 'uniom-connect' ),
						'theme_auto'           => __( 'Auto', 'uniom-connect' ),
						'theme_dark'           => __( 'Dark', 'uniom-connect' ),
						'theme_light'          => __( 'Light', 'uniom-connect' ),
						'today'                => __( 'Today', 'uniom-connect' ),
						'total_spent'          => __( 'Total spent', 'uniom-connect' ),
						'tracking_code'        => __( 'Tracking code', 'uniom-connect' ),
						'unarchive'            => __( 'Unarchive', 'uniom-connect' ),
						'unmute'               => __( 'Unmute', 'uniom-connect' ),
						'unpin'                => __( 'Unpin', 'uniom-connect' ),
						'url'                  => __( 'URL', 'uniom-connect' ),
						'username'             => __( 'Username', 'uniom-connect' ),
						'vote_recorded'        => __( 'Vote recorded.', 'uniom-connect' ),
						'votes'                => __( 'votes', 'uniom-connect' ),
						'wallpaper_pattern'    => __( 'Wallpaper pattern', 'uniom-connect' ),
						'wallpapers_dark'      => __( 'Dark wallpapers', 'uniom-connect' ),
						'wallpapers_light'     => __( 'Light wallpapers', 'uniom-connect' ),
						'webhook_hint'         => __( 'Webhook delivers incoming messages instantly over HTTPS.', 'uniom-connect' ),
						'webhook_status_title' => __( 'Webhook status', 'uniom-connect' ),
						'webhook_url'          => __( 'Webhook URL', 'uniom-connect' ),
						'woo_customer'         => __( 'WooCommerce customer', 'uniom-connect' ),
						'yesterday'            => __( 'Yesterday', 'uniom-connect' ),
						'you'                  => __( 'You', 'uniom-connect' ),
						'zoom_in'              => __( 'Zoom in', 'uniom-connect' ),
						'zoom_out'             => __( 'Zoom out', 'uniom-connect' ),
					),
				)
			);

			if ( file_exists( $chat_js ) ) {
				wp_enqueue_script( 'uniom-connect-chat' );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Form POST Handlers (Notifications & Settings with PRG Redirect).
	 * ------------------------------------------------------------------- */

	/**
	 * Handle admin POST form submissions before output starts.
	 */
	public static function handle_post_actions() {
		if ( ! isset( $_POST['uniom_action'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Permission denied.', 'uniom-connect' ), 403 );
		}
		check_admin_referer( 'uniom_admin', 'uniom_nonce' );

		$action = sanitize_key( wp_unslash( $_POST['uniom_action'] ) );
		if ( 'save_notifications' === $action ) {
			self::handle_save_notifications();
		} elseif ( 'save_settings' === $action ) {
			self::handle_save_settings();
		}
	}

	/**
	 * Persist Notifications form (events, global targets, Woo status overrides).
	 */
	private static function handle_save_notifications() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$raw_admin_chats = isset( $_POST['admin_chats'] ) ? (array) wp_unslash( $_POST['admin_chats'] ) : array();
		$admin_chats     = array();
		foreach ( $raw_admin_chats as $cid ) {
			$canon = Uniom_Connect_Api::canonicalize_chat_id( (string) $cid );
			if ( '' !== $canon ) {
				$admin_chats[] = $canon;
			}
		}

		$default_channels = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['default_channels'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$raw_default_channels = (array) wp_unslash( $_POST['default_channels'] );
			foreach ( $raw_default_channels as $cid ) {
				$canon = Uniom_Connect_Api::canonicalize_chat_id( (string) $cid );
				if ( '' !== $canon ) {
					$default_channels[] = $canon;
				}
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( isset( $_POST['default_channel'] ) ) {
			// Backward compatibility if legacy single default_channel field was posted directly.
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$legacy_channel = Uniom_Connect_Api::canonicalize_chat_id( (string) wp_unslash( $_POST['default_channel'] ) );
			if ( '' !== $legacy_channel ) {
				$default_channels[] = $legacy_channel;
			}
		}
		$default_channels = array_values( array_unique( $default_channels ) );

		// Persist any posted chat label index updates so chips keep friendly titles.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$label_map_raw = isset( $_POST['chat_labels_json'] ) ? (string) wp_unslash( $_POST['chat_labels_json'] ) : '';
		if ( '' !== $label_map_raw ) {
			$label_map = json_decode( $label_map_raw, true );
			if ( is_array( $label_map ) && ! empty( $label_map ) ) {
				$index = get_transient( 'uniom_connect_chat_index' );
				if ( ! is_array( $index ) ) {
					$index = array();
				}
				foreach ( $label_map as $cid => $lbl ) {
					$c = sanitize_text_field( (string) $cid );
					$l = sanitize_text_field( (string) $lbl );
					if ( '' !== $c && '' !== $l ) {
						$index[ $c ] = $l;
					}
				}
				set_transient( 'uniom_connect_chat_index', $index, 12 * HOUR_IN_SECONDS );
			}
		}

		$schema = Uniom_Connect_Settings::event_schema();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_events = isset( $_POST['events'] ) && is_array( $_POST['events'] ) ? wp_unslash( $_POST['events'] ) : array();
		$events_in  = array();

		foreach ( $schema as $key => $meta ) {
			$e = isset( $raw_events[ $key ] ) && is_array( $raw_events[ $key ] ) ? $raw_events[ $key ] : array();
			$chats = array();
			if ( isset( $e['chats'] ) && is_array( $e['chats'] ) ) {
				foreach ( $e['chats'] as $cid ) {
					$canon = Uniom_Connect_Api::canonicalize_chat_id( (string) $cid );
					if ( '' !== $canon ) {
						$chats[] = $canon;
					}
				}
			}
			$events_in[ $key ] = array(
				'enabled'            => ! empty( $e['enabled'] ),
				'mode'               => isset( $e['mode'] ) ? sanitize_key( (string) $e['mode'] ) : $meta['defaults']['mode'],
				'chats'              => array_values( array_unique( $chats ) ),
				'credential_id'      => isset( $e['credential_id'] ) ? max( 0, (int) $e['credential_id'] ) : 0,
				'template_team'      => isset( $e['template_team'] ) ? (string) $e['template_team'] : '',
				'template_customer'  => isset( $e['template_customer'] ) ? (string) $e['template_customer'] : '',
				'send_image'         => ! empty( $e['send_image'] ),
				'sync_edits'         => ! empty( $e['sync_edits'] ),
				'inline_button_text' => isset( $e['inline_button_text'] ) ? (string) $e['inline_button_text'] : '',
				'inline_button_url'  => isset( $e['inline_button_url'] ) ? (string) $e['inline_button_url'] : '',
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_ov = isset( $_POST['order_status_overrides'] ) && is_array( $_POST['order_status_overrides'] ) ? wp_unslash( $_POST['order_status_overrides'] ) : array();
		$ov_in  = array();
		foreach ( Uniom_Connect_Settings::woo_statuses() as $slug => $label ) {
			$o              = isset( $raw_ov[ $slug ] ) && is_array( $raw_ov[ $slug ] ) ? $raw_ov[ $slug ] : array();
			$ov_in[ $slug ] = array(
				'enabled'           => ! empty( $o['enabled'] ),
				'mode'              => isset( $o['mode'] ) ? sanitize_key( (string) $o['mode'] ) : 'default',
				'template_team'     => isset( $o['template_team'] ) ? (string) $o['template_team'] : '',
				'template_customer' => isset( $o['template_customer'] ) ? (string) $o['template_customer'] : '',
			);
		}

		$clean = Uniom_Connect_Settings::sanitize(
			array(
				'admin_chats'            => array_values( array_unique( $admin_chats ) ),
				'default_channels'       => $default_channels,
				'events'                 => $events_in,
				'order_status_overrides' => $ov_in,
			)
		);
		Uniom_Connect_Settings::set( $clean );

		set_transient( 'uniom_admin_flash_' . get_current_user_id(), array( 'type' => 'success', 'message' => __( 'Notification settings saved.', 'uniom-connect' ) ), 60 );
		wp_safe_redirect( self::tab_url( 'notifications' ) );
		exit;
	}

	/**
	 * Persist Settings form with strict gateway SSRF validation.
	 */
	private static function handle_save_settings() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in handle_post_actions().
		$gw     = isset( $_POST['api_gateway'] ) ? sanitize_key( wp_unslash( $_POST['api_gateway'] ) ) : 'iran';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$custom = isset( $_POST['api_base'] ) ? trim( (string) wp_unslash( $_POST['api_base'] ) ) : '';

		$error_msg = '';
		if ( 'custom' === $gw ) {
			$parts = wp_parse_url( $custom );
			if ( '' === $custom || ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				$error_msg = __( 'Custom gateway URL must be a valid https:// address. Previous gateway URL was kept.', 'uniom-connect' );
				$gw        = (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
				$custom    = (string) Uniom_Connect_Settings::get( 'api_base', Uniom_Connect_Settings::GATEWAY_IRAN );
			} elseif ( ! Uniom_Connect_Settings::is_safe_api_host( $parts['host'] ) ) {
				$error_msg = __( 'Custom gateway host was blocked by security checks. Previous gateway URL was kept.', 'uniom-connect' );
				$gw        = (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
				$custom    = (string) Uniom_Connect_Settings::get( 'api_base', Uniom_Connect_Settings::GATEWAY_IRAN );
			}
		}

		// Build widget channels array (explicitly supports clearing all rows).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_channels = isset( $_POST['widget_channels'] ) && is_array( $_POST['widget_channels'] ) ? wp_unslash( $_POST['widget_channels'] ) : array();
		$channels_in  = array();
		foreach ( $raw_channels as $ch ) {
			if ( ! is_array( $ch ) ) {
				continue;
			}
			$channels_in[] = array(
				'platform' => isset( $ch['platform'] ) ? (string) $ch['platform'] : 'eitaa',
				'label'    => isset( $ch['label'] ) ? (string) $ch['label'] : '',
				'url'      => isset( $ch['url'] ) ? (string) $ch['url'] : '',
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payload = array(
			'api_gateway'              => $gw,
			'api_base'                 => 'custom' === $gw ? untrailingslashit( $custom ) : ( 'intl' === $gw ? Uniom_Connect_Settings::GATEWAY_INTL : Uniom_Connect_Settings::GATEWAY_IRAN ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'customer_mode'            => isset( $_POST['customer_mode'] ) ? (string) wp_unslash( $_POST['customer_mode'] ) : 'optin',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'checkout_field'           => ! empty( $_POST['checkout_field'] ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'checkout_field_label'     => isset( $_POST['checkout_field_label'] ) ? (string) wp_unslash( $_POST['checkout_field_label'] ) : '',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'inbox_enabled'            => ! empty( $_POST['inbox_enabled'] ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'widget_enabled'           => ! empty( $_POST['widget_enabled'] ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'widget_position'          => isset( $_POST['widget_position'] ) ? (string) wp_unslash( $_POST['widget_position'] ) : 'end',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'widget_color'             => isset( $_POST['widget_color'] ) ? (string) wp_unslash( $_POST['widget_color'] ) : '#297AFC',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'widget_greeting'          => isset( $_POST['widget_greeting'] ) ? (string) wp_unslash( $_POST['widget_greeting'] ) : '',
			'widget_channels'          => $channels_in,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'parse_mode'               => isset( $_POST['parse_mode'] ) ? (string) wp_unslash( $_POST['parse_mode'] ) : 'HTML',
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'disable_preview'          => ! empty( $_POST['disable_preview'] ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'queue_enabled'            => ! empty( $_POST['queue_enabled'] ),
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'log_retention_days'       => isset( $_POST['log_retention_days'] ) ? (int) $_POST['log_retention_days'] : 30,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'inbox_retention_days'     => isset( $_POST['inbox_retention_days'] ) ? (int) $_POST['inbox_retention_days'] : 60,
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			'delete_data_on_uninstall' => ! empty( $_POST['delete_data_on_uninstall'] ),
		);

		$prev_base = Uniom_Connect_Settings::api_base();
		$clean     = Uniom_Connect_Settings::sanitize( $payload );
		// Persist checkout_optin_default alongside settings (read by filter_checkout_optin_default).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$clean['checkout_optin_default'] = ! empty( $_POST['checkout_optin_default'] );
		Uniom_Connect_Settings::set( $clean );

		if ( isset( $clean['api_base'] ) && $clean['api_base'] !== $prev_base ) {
			delete_transient( 'uniom_connect_capabilities' );
			delete_transient( 'uniom_connect_usage_cache' );
			delete_transient( 'uniom_connect_circuit' );
		}

		$flash = '' !== $error_msg
			? array( 'type' => 'warning', 'message' => $error_msg . ' ' . __( 'Other settings were saved.', 'uniom-connect' ) )
			: array( 'type' => 'success', 'message' => __( 'Settings saved.', 'uniom-connect' ) );

		set_transient( 'uniom_admin_flash_' . get_current_user_id(), $flash, 60 );
		wp_safe_redirect( self::tab_url( 'settings' ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * AJAX Guard & Handlers.
	 * ------------------------------------------------------------------- */

	private static function guard() {
		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
	}

	/**
	 * Localize known plan slugs so cached usage data never leaks across locales.
	 *
	 * @param string $plan_slug Plan slug.
	 * @param string $fallback  Fallback label from gateway.
	 * @return string
	 */
	private static function format_plan_name( $plan_slug, $fallback = '' ) {
		if ( 'free' === $plan_slug ) {
			return __( 'Free', 'uniom-connect' );
		}
		if ( 'standard' === $plan_slug || 'payg' === $plan_slug ) {
			return __( 'Pay-as-you-go', 'uniom-connect' );
		}
		return '' !== $fallback ? $fallback : $plan_slug;
	}

	/**
	 * Dashboard Usage & Billing endpoint (handles Free, PAYG, billing_disabled, suspended).
	 */
	public static function ajax_usage() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Connect your Uniom account to view usage and billing.', 'uniom-connect' ), 'no_pat' => true ) );
		}

		$period    = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		$force     = ! empty( $_POST['force'] );
		$cache_key = 'uniom_connect_usage_cache' . ( '' !== $period ? '_' . md5( $period ) : '' );

		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				if ( isset( $cached['cached_at_ts'] ) ) {
					$cached['cached_at'] = Uniom_Connect_Jalali::format_datetime( (int) $cached['cached_at_ts'], true );
				}
				if ( isset( $cached['plan'] ) && is_array( $cached['plan'] ) ) {
					$cached_slug = isset( $cached['plan_slug'] ) ? (string) $cached['plan_slug'] : ( isset( $cached['plan']['slug'] ) ? (string) $cached['plan']['slug'] : '' );
					if ( in_array( $cached_slug, array( 'free', 'standard', 'payg' ), true ) ) {
						$cached['plan']['name'] = self::format_plan_name( $cached_slug, isset( $cached['plan']['name'] ) ? (string) $cached['plan']['name'] : '' );
					}
				}
				if ( isset( $cached['period_keys'] ) && is_array( $cached['period_keys'] ) ) {
					$rebuilt_periods = array();
					foreach ( $cached['period_keys'] as $pk ) {
						$pkey = is_array( $pk ) ? (string) ( $pk['key'] ?? '' ) : (string) $pk;
						if ( '' === $pkey ) {
							continue;
						}
						$raw_lbl           = is_array( $pk ) && ! empty( $pk['label'] ) ? (string) $pk['label'] : '';
						$rebuilt_periods[] = array(
							'key'   => $pkey,
							'label' => '' !== $raw_lbl ? $raw_lbl : Uniom_Connect_Jalali::format_period( $pkey ),
						);
					}
					$cached['periods'] = $rebuilt_periods;
				} elseif ( isset( $cached['periods'] ) && is_array( $cached['periods'] ) ) {
					foreach ( $cached['periods'] as &$cp ) {
						if ( is_array( $cp ) && ! empty( $cp['key'] ) ) {
							$cp['label'] = Uniom_Connect_Jalali::format_period( (string) $cp['key'] );
						}
					}
					unset( $cp );
				}
				wp_send_json_success( $cached );
			}
		}

		$acct   = Uniom_Connect_Account::instance();
		$usage  = $acct->get_usage( $pat, $period );
		$plan   = $acct->get_billing_plan( $pat );
		$money  = $acct->get_usage_money( $pat, $period );
		$wallet = $acct->get_wallet( $pat );
		$accts  = $acct->get_usage_accounts( $pat, true, $period );
		$p_res  = $acct->get_usage_periods( $pat );
		$me     = $acct->get_me( $pat );

		if ( is_wp_error( $usage ) && is_wp_error( $me ) ) {
			wp_send_json_error( array( 'message' => $usage->get_error_message() ) );
		}

		$billing_disabled  = ( is_array( $plan ) && ! empty( $plan['billing_disabled'] ) ) || ( is_array( $money ) && ! empty( $money['billing_disabled'] ) );
		$billing_suspended = false;
		if ( is_array( $plan ) && ( ! empty( $plan['suspended'] ) || 'suspended' === ( $plan['status'] ?? '' ) || ! empty( $plan['billing_suspended'] ) ) ) {
			$billing_suspended = true;
		}
		if ( is_array( $me ) && ( ! empty( $me['billing_suspended'] ) || 'suspended' === ( $me['status'] ?? '' ) ) ) {
			$billing_suspended = true;
		}

		// Extract plan type cleanly (supports Free and PAYG `standard` where limit === null).
		$plan_raw  = is_array( $plan ) ? $plan : array();
		$plan_slug = '';
		if ( ! empty( $plan_raw['plan'] ) && is_string( $plan_raw['plan'] ) ) {
			$plan_slug = strtolower( $plan_raw['plan'] );
		} elseif ( ! empty( $plan_raw['slug'] ) ) {
			$plan_slug = strtolower( (string) $plan_raw['slug'] );
		} elseif ( ! empty( $plan_raw['code'] ) ) {
			$plan_slug = strtolower( (string) $plan_raw['code'] );
		} elseif ( is_array( $me ) && ! empty( $me['plan'] ) && is_string( $me['plan'] ) ) {
			$plan_slug = strtolower( $me['plan'] );
		}

		$raw_plan_name = ! empty( $plan_raw['name'] ) ? (string) $plan_raw['name'] : ( ! empty( $plan_raw['display_name'] ) ? (string) $plan_raw['display_name'] : $plan_slug );
		$plan_name     = self::format_plan_name( $plan_slug, $raw_plan_name );

		$u         = is_array( $usage ) && ! is_wp_error( $usage ) ? $usage : array();
		$msg_used  = isset( $u['messages_sent'] ) ? (int) $u['messages_sent'] : ( isset( $u['messages']['used'] ) ? (int) $u['messages']['used'] : ( isset( $u['messages_count'] ) ? (int) $u['messages_count'] : ( isset( $u['sent_messages'] ) ? (int) $u['sent_messages'] : 0 ) ) );
		$msg_limit = null;
		if ( array_key_exists( 'messages_limit', $u ) ) {
			$msg_limit = null === $u['messages_limit'] ? null : (int) $u['messages_limit'];
		} elseif ( isset( $u['messages'] ) && is_array( $u['messages'] ) && array_key_exists( 'limit', $u['messages'] ) ) {
			$msg_limit = null === $u['messages']['limit'] ? null : (int) $u['messages']['limit'];
		} elseif ( array_key_exists( 'message_limit', $plan_raw ) ) {
			$msg_limit = null === $plan_raw['message_limit'] ? null : (int) $plan_raw['message_limit'];
		} elseif ( is_array( $me ) && isset( $me['limits'] ) && is_array( $me['limits'] ) && array_key_exists( 'messages_per_month', $me['limits'] ) ) {
			$msg_limit = null === $me['limits']['messages_per_month'] ? null : (int) $me['limits']['messages_per_month'];
		}

		$is_payg = ( 'standard' === $plan_slug || 'payg' === $plan_slug || ( null === $msg_limit && ! empty( $plan_slug ) && 'free' !== $plan_slug ) );
		$is_free = ( 'free' === $plan_slug || ( '' === $plan_slug && null !== $msg_limit ) );

		$voice_used  = isset( $u['voice_minutes'] ) ? (float) $u['voice_minutes'] : ( isset( $u['voice']['used'] ) ? (float) $u['voice']['used'] : ( isset( $u['audio_minutes'] ) ? (float) $u['audio_minutes'] : 0.0 ) );
		$voice_limit = isset( $u['voice']['limit'] ) ? ( null === $u['voice']['limit'] ? null : (float) $u['voice']['limit'] ) : ( array_key_exists( 'voice_minutes_limit', $u ) ? ( null === $u['voice_minutes_limit'] ? null : (float) $u['voice_minutes_limit'] ) : null );
		$api_ops     = isset( $u['api_ops'] ) ? (int) $u['api_ops'] : ( isset( $u['api_calls'] ) ? (int) $u['api_calls'] : ( isset( $u['requests'] ) ? (int) $u['requests'] : 0 ) );

		// Periods list.
		$periods     = array();
		$period_keys = array();
		if ( is_array( $p_res ) && ! is_wp_error( $p_res ) ) {
			$plist = isset( $p_res['periods'] ) && is_array( $p_res['periods'] )
				? $p_res['periods']
				: ( isset( $p_res['items'] ) && is_array( $p_res['items'] ) ? $p_res['items'] : ( Uniom_Connect_Settings::is_list_array( $p_res ) ? $p_res : array() ) );
			foreach ( $plist as $p_item ) {
				$pkey = is_array( $p_item ) ? (string) ( $p_item['period'] ?? $p_item['id'] ?? $p_item['key'] ?? '' ) : (string) $p_item;
				if ( '' === $pkey ) {
					continue;
				}
				$is_ym   = ( 1 === preg_match( '/^\d{4}-\d{2}$/', $pkey ) );
				$raw_lbl = ( ! $is_ym && is_array( $p_item ) && ! empty( $p_item['label'] ) ) ? (string) $p_item['label'] : '';
				$plbl    = '' !== $raw_lbl ? $raw_lbl : Uniom_Connect_Jalali::format_period( $pkey );
				$period_keys[] = array(
					'key'   => $pkey,
					'label' => $raw_lbl,
				);
				$periods[]     = array(
					'key'   => $pkey,
					'label' => $plbl,
				);
			}
		}

		// Per-account rows & connection costs.
		$account_rows = array();
		if ( is_array( $accts ) && ! is_wp_error( $accts ) ) {
			$alist = isset( $accts['accounts'] ) && is_array( $accts['accounts'] )
				? $accts['accounts']
				: ( isset( $accts['items'] ) && is_array( $accts['items'] ) ? $accts['items'] : ( Uniom_Connect_Settings::is_list_array( $accts ) ? $accts : array() ) );
			foreach ( $alist as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$plat = isset( $row['platform'] ) ? (string) $row['platform'] : '';
				$account_rows[] = array(
					'credential_id' => isset( $row['credential_id'] ) ? (int) $row['credential_id'] : ( isset( $row['id'] ) ? (int) $row['id'] : 0 ),
					'platform'      => $plat,
					'platform_name' => Uniom_Connect_Woo::platform_display_name( $plat ),
					'icon_url'      => self::platform_icon_url( $plat ),
					'label'         => isset( $row['display_name'] ) ? (string) $row['display_name'] : ( isset( $row['identity'] ) ? (string) $row['identity'] : ( isset( $row['phone'] ) ? Uniom_Connect_Api::mask_phone( (string) $row['phone'] ) : '#' . (int) ( $row['credential_id'] ?? $row['id'] ?? 0 ) ) ),
					'messages'      => isset( $row['messages_sent'] ) ? (int) $row['messages_sent'] : ( isset( $row['messages'] ) ? (int) $row['messages'] : 0 ),
					'daily_cost'    => isset( $row['daily_connection_cost'] ) ? (float) $row['daily_connection_cost'] : ( isset( $row['daily_cost'] ) ? (float) $row['daily_cost'] : null ),
					'total_cost'    => isset( $row['connection_cost'] ) ? (float) $row['connection_cost'] : ( isset( $row['total_cost'] ) ? (float) $row['total_cost'] : null ),
					'currency'      => isset( $row['currency'] ) ? (string) $row['currency'] : '',
				);
			}
		}

		$wallet_arr = is_array( $wallet ) && ! is_wp_error( $wallet ) && empty( $wallet['billing_disabled'] ) ? $wallet : array();
		$money_arr  = is_array( $money ) && ! is_wp_error( $money ) && empty( $money['billing_disabled'] ) ? $money : array();

		$data = array(
			'billing_disabled'  => $billing_disabled,
			'billing_suspended' => $billing_suspended,
			'period'            => '' !== $period ? $period : ( isset( $u['period'] ) ? (string) $u['period'] : '' ),
			'periods'           => $periods,
			'period_keys'       => $period_keys,
			'plan_slug'         => $plan_slug,
			'plan'              => array(
				'slug'    => $plan_slug,
				'name'    => $plan_name,
				'is_payg' => $is_payg,
				'is_free' => $is_free,
			),
			'usage'             => array(
				'messages_sent'  => $msg_used,
				'messages_limit' => $msg_limit,
				'voice_minutes'  => round( $voice_used, 2 ),
				'voice_limit'    => $voice_limit,
				'api_ops'        => $api_ops,
			),
			'money'             => array(
				'total'    => isset( $money_arr['total'] ) ? (float) $money_arr['total'] : ( isset( $money_arr['total_cost'] ) ? (float) $money_arr['total_cost'] : null ),
				'currency' => isset( $money_arr['currency'] ) ? (string) $money_arr['currency'] : ( isset( $wallet_arr['currency'] ) ? (string) $wallet_arr['currency'] : 'IRT' ),
			),
			'wallet'            => array(
				'balance'  => isset( $wallet_arr['balance'] ) ? (float) $wallet_arr['balance'] : null,
				'currency' => isset( $wallet_arr['currency'] ) ? (string) $wallet_arr['currency'] : 'IRT',
			),
			'accounts'          => $account_rows,
			'cached_at_ts'      => time(),
			'cached_at'         => Uniom_Connect_Jalali::format_datetime( current_time( 'mysql', true ), true ),
		);

		set_transient( $cache_key, $data, 5 * MINUTE_IN_SECONDS );
		wp_send_json_success( $data );
	}

	/**
	 * Process pending queue jobs immediately.
	 */
	public static function ajax_queue_process() {
		self::guard();
		$stats  = Uniom_Connect_Queue::process( 25 );
		$counts = Uniom_Connect_Queue::counts();
		$stats24 = Uniom_Connect_Logger::stats_24h();
		wp_send_json_success(
			array(
				'stats'     => $stats,
				'counts'    => $counts,
				'uncertain' => (int) $stats24['uncertain'],
			)
		);
	}

	/**
	 * Send a test message from the Dashboard card.
	 */
	public static function ajax_test_send() {
		self::guard();
		$cred_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$raw_to  = isset( $_POST['chat_id'] ) ? wp_unslash( (string) $_POST['chat_id'] ) : '';
		$chat_id = Uniom_Connect_Api::canonicalize_chat_id( $raw_to );
		$text    = isset( $_POST['text'] ) ? trim( wp_unslash( (string) $_POST['text'] ) ) : '';

		if ( '' === $chat_id ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid destination (@username, +phone, or chat ID).', 'uniom-connect' ) ) );
		}
		if ( '' === $text ) {
			$text = sprintf(
				/* translators: %s: site name */
				__( 'Test message from %s via Uniom Connect.', 'uniom-connect' ),
				get_bloginfo( 'name' )
			);
		}

		$log_id = Uniom_Connect_Logger::log( 'test_message', $chat_id, $text, 'queued', Uniom_Connect_Events::chat_label( $chat_id ), $cred_id, 0 );
		$extra  = array();
		if ( 'HTML' === Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ) ) {
			$extra['parse_mode'] = 'HTML';
		}

		$idem_key = 'wp-test-' . get_current_user_id() . '-' . md5( $cred_id . '|' . $chat_id . '|' . microtime( true ) );
		$res      = Uniom_Connect_Api::for_credential( $cred_id )->send_message( $chat_id, $text, $extra, array( 'idempotency_key' => $idem_key ) );

		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( is_array( $data ) && ! empty( $data['outcome_unknown'] ) ) {
				Uniom_Connect_Logger::mark_uncertain( $log_id, $res->get_error_message(), 1 );
				wp_send_json_success(
					array(
						'kind'    => 'warn',
						'message' => $res->get_error_message(),
					)
				);
			}
			Uniom_Connect_Logger::mark_failed( $log_id, $res->get_error_message(), 1 );
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		$msg_id = isset( $res['message_id'] ) ? (int) $res['message_id'] : 0;
		Uniom_Connect_Logger::mark_sent( $log_id, $msg_id, 1 );
		wp_send_json_success(
			array(
				'kind'       => 'ok',
				'message_id' => $msg_id,
				'message'    => __( 'Test message sent successfully.', 'uniom-connect' ),
			)
		);
	}

	/**
	 * Live gateway + default credential health check.
	 */
	public static function ajax_health_check() {
		self::guard();
		$api  = Uniom_Connect_Api::instance();
		$caps = $api->discover_capabilities( true );
		$me   = $api->get_me( true );

		if ( is_wp_error( $me ) ) {
			wp_send_json_error(
				array(
					'message' => $me->get_error_message(),
					'gateway' => Uniom_Connect_Settings::api_base(),
					'version' => isset( $caps['version'] ) ? (string) $caps['version'] : '',
				)
			);
		}

		$identity = ! empty( $me['username'] ) ? '@' . ltrim( (string) $me['username'], '@' ) : trim( ( $me['first_name'] ?? '' ) . ' ' . ( $me['last_name'] ?? '' ) );
		wp_send_json_success(
			array(
				'gateway'  => Uniom_Connect_Settings::api_base(),
				'version'  => isset( $caps['version'] ) ? (string) $caps['version'] : '',
				'identity' => $identity,
				'message'  => sprintf(
					/* translators: 1: API base URL, 2: account identity */
					__( 'Connected to %1$s (%2$s).', 'uniom-connect' ),
					Uniom_Connect_Settings::api_base(),
					$identity ? $identity : __( 'OK', 'uniom-connect' )
				),
			)
		);
	}

	/**
	 * Dismiss scoped plugin admin notices.
	 */
	public static function ajax_dismiss_notice() {
		self::guard();
		$notice = isset( $_POST['notice'] ) ? sanitize_key( wp_unslash( $_POST['notice'] ) ) : '';
		if ( 'health' === $notice ) {
			delete_transient( 'uniom_connect_health_notice' );
		} elseif ( 'limited' === $notice ) {
			update_user_meta( get_current_user_id(), '_uniom_dismiss_limited_notice', 1 );
		}
		wp_send_json_success( array( 'dismissed' => true ) );
	}

	/**
	 * Load dialogs for ChatPicker dropdown, caching friendly labels.
	 */
	public static function ajax_dialogs() {
		self::guard();
		$cred_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$query   = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';

		$dialogs = Uniom_Connect_Api::for_credential( $cred_id )->get_dialogs( 100, $query );
		if ( is_wp_error( $dialogs ) ) {
			wp_send_json_error( array( 'message' => $dialogs->get_error_message() ) );
		}

		Uniom_Connect_Events::cache_chat_index( $dialogs );

		$items = array();
		foreach ( (array) $dialogs as $d ) {
			if ( ! is_array( $d ) || ! isset( $d['id'] ) ) {
				continue;
			}
			$id    = (string) $d['id'];
			$label = '';
			if ( ! empty( $d['title'] ) ) {
				$label = (string) $d['title'];
			} elseif ( ! empty( $d['first_name'] ) ) {
				$label = trim( $d['first_name'] . ' ' . ( $d['last_name'] ?? '' ) );
			} elseif ( ! empty( $d['username'] ) ) {
				$label = '@' . ltrim( (string) $d['username'], '@' );
			} else {
				$label = $id;
			}
			$items[] = array(
				'id'       => $id,
				'label'    => $label,
				'type'     => isset( $d['type'] ) ? sanitize_key( (string) $d['type'] ) : 'private',
				'username' => isset( $d['username'] ) ? (string) $d['username'] : '',
				'phone'    => isset( $d['phone'] ) ? Uniom_Connect_Api::mask_phone( (string) $d['phone'] ) : '',
			);
		}

		wp_send_json_success( array( 'dialogs' => $items ) );
	}

	/**
	 * Dry-run event template preview using latest real WP/Woo record or sample data.
	 */
	public static function ajax_event_preview() {
		self::guard();
		$event        = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : 'order_new';
		$team_tpl     = isset( $_POST['template_team'] ) ? (string) wp_unslash( $_POST['template_team'] ) : '';
		$customer_tpl = isset( $_POST['template_customer'] ) ? (string) wp_unslash( $_POST['template_customer'] ) : '';

		$res = Uniom_Connect_Events::dry_run_preview( $event, $team_tpl, $customer_tpl );
		wp_send_json_success( $res );
	}

	/* ---------------------------------------------------------------------
	 * Connected Accounts AJAX Handlers.
	 * ------------------------------------------------------------------- */

	/**
	 * Sync credentials from Uniom account API with local storage (never returns secrets).
	 */
	public static function ajax_accounts_list() {
		self::guard();
		$pat         = Uniom_Connect_Settings::get_pat();
		$local       = Uniom_Connect_Settings::get_accounts();
		$default_cid = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$items       = array();

		if ( '' !== $pat ) {
			$res = Uniom_Connect_Account::instance()->list_credentials( $pat, array( 'limit' => 100 ) );
			if ( ! is_wp_error( $res ) ) {
				$rows = isset( $res['credentials'] ) && is_array( $res['credentials'] )
					? $res['credentials']
					: ( isset( $res['items'] ) && is_array( $res['items'] ) ? $res['items'] : ( Uniom_Connect_Settings::is_list_array( $res ) ? $res : array() ) );

				foreach ( $rows as $row ) {
					if ( ! is_array( $row ) || empty( $row['id'] ) ) {
						continue;
					}
					$cid      = (int) $row['id'];
					$platform = isset( $row['platform'] ) ? (string) $row['platform'] : '';
					$phone    = isset( $row['phone'] ) ? (string) $row['phone'] : ( isset( $row['phone_number'] ) ? (string) $row['phone_number'] : '' );
					$name     = '';
					foreach ( array( 'display_name', 'username', 'name', 'title', 'bot_username', 'identity' ) as $nk ) {
						if ( ! empty( $row[ $nk ] ) ) {
							$name = (string) $row[ $nk ];
							break;
						}
					}
					$status  = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : 'active';
					$enabled = isset( $row['enabled'] ) ? (bool) $row['enabled'] : ( isset( $row['is_enabled'] ) ? (bool) $row['is_enabled'] : ( 'paused' !== $status ) );

					if ( isset( $local[ (string) $cid ] ) ) {
						Uniom_Connect_Settings::save_account(
							$cid,
							array(
								'platform'     => $platform ? $platform : $local[ (string) $cid ]['platform'],
								'phone'        => $phone ? $phone : $local[ (string) $cid ]['phone'],
								'display_name' => $name ? $name : $local[ (string) $cid ]['display_name'],
							),
							'',
							$cid === $default_cid
						);
					}

					$key_raw = Uniom_Connect_Settings::get_credential_api_key( $cid, false );
					$items[] = array(
						'id'            => $cid,
						'platform'      => $platform,
						'platform_name' => Uniom_Connect_Woo::platform_display_name( $platform ),
						'icon_url'      => self::platform_icon_url( $platform ),
						'display_name'  => $name ? $name : ( $phone ? Uniom_Connect_Api::mask_phone( $phone ) : '#' . $cid ),
						'phone_masked'  => Uniom_Connect_Api::mask_phone( $phone ),
						'status'        => $status,
						'enabled'       => $enabled,
						'is_default'    => ( $cid === $default_cid ),
						'has_key'       => '' !== $key_raw,
						'key_masked'    => Uniom_Connect_Api::mask_secret( $key_raw ),
						'is_bot'        => ( false !== strpos( strtolower( $platform ), '_bot' ) ),
					);
				}
			}
		}

		// Fallback to locally known accounts when disconnected from PAT or API unreachable.
		if ( empty( $items ) && ! empty( $local ) ) {
			foreach ( $local as $cid_key => $a ) {
				$cid     = (int) ( $a['credential_id'] ?? $cid_key );
				$plat    = (string) ( $a['platform'] ?? '' );
				$key_raw = Uniom_Connect_Settings::get_credential_api_key( $cid, false );
				$items[] = array(
					'id'            => $cid,
					'platform'      => $plat,
					'platform_name' => Uniom_Connect_Woo::platform_display_name( $plat ),
					'icon_url'      => self::platform_icon_url( $plat ),
					'display_name'  => ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $cid ),
					'phone_masked'  => Uniom_Connect_Api::mask_phone( (string) ( $a['phone'] ?? '' ) ),
					'status'        => '' !== $key_raw ? 'active' : 'no_key',
					'enabled'       => true,
					'is_default'    => ( $cid === $default_cid ),
					'has_key'       => '' !== $key_raw,
					'key_masked'    => Uniom_Connect_Api::mask_secret( $key_raw ),
					'is_bot'        => ( false !== strpos( strtolower( $plat ), '_bot' ) ),
				);
			}
		}

		wp_send_json_success(
			array(
				'accounts' => $items,
				'has_pat'  => '' !== $pat,
			)
		);
	}

	public static function ajax_account_power() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account to pause or resume credentials.', 'uniom-connect' ) ) );
		}
		$cid     = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$enabled = ! empty( $_POST['enabled'] );
		$res     = Uniom_Connect_Account::instance()->set_credential_power( $pat, $cid, $enabled );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'enabled' => $enabled,
				'message' => $enabled ? __( 'Account resumed.', 'uniom-connect' ) : __( 'Account paused. Daily connection charges are stopped.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_account_test() {
		self::guard();
		$cid = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$pat = Uniom_Connect_Settings::get_pat();

		if ( '' !== $pat && $cid > 0 ) {
			$res = Uniom_Connect_Account::instance()->test_credential( $pat, $cid );
			if ( ! is_wp_error( $res ) ) {
				wp_send_json_success( array( 'message' => __( 'Connection healthy.', 'uniom-connect' ) ) );
			}
			// Fall back to Bot API getMe check if PAT test endpoint reports an error.
			$fallback = Uniom_Connect_Api::for_credential( $cid )->get_me( true );
			if ( ! is_wp_error( $fallback ) ) {
				wp_send_json_success( array( 'message' => __( 'Bot API connection healthy.', 'uniom-connect' ) ) );
			}
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		$me = Uniom_Connect_Api::for_credential( $cid )->get_me( true );
		if ( is_wp_error( $me ) ) {
			wp_send_json_error( array( 'message' => $me->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Connection healthy.', 'uniom-connect' ) ) );
	}

	public static function ajax_account_default() {
		self::guard();
		$cid = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		if ( $cid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid account.', 'uniom-connect' ) ) );
		}
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' !== $pat ) {
			$bound = Uniom_Connect_Wizard::bind_credential( $pat, $cid, array(), true );
			if ( is_wp_error( $bound ) ) {
				wp_send_json_error( array( 'message' => $bound->get_error_message() ) );
			}
			wp_send_json_success( array( 'message' => __( 'Default account updated.', 'uniom-connect' ), 'credential' => $bound ) );
		}

		$accts = Uniom_Connect_Settings::get_accounts();
		if ( ! isset( $accts[ (string) $cid ] ) ) {
			wp_send_json_error( array( 'message' => __( 'No stored API key for this account.', 'uniom-connect' ) ) );
		}
		Uniom_Connect_Settings::save_account( $cid, array(), '', true );
		wp_send_json_success( array( 'message' => __( 'Default account updated.', 'uniom-connect' ) ) );
	}

	public static function ajax_account_delete() {
		self::guard();
		$cid = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		if ( $cid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid account.', 'uniom-connect' ) ) );
		}
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' !== $pat ) {
			$res = Uniom_Connect_Account::instance()->delete_credential( $pat, $cid );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ) );
			}
		}

		Uniom_Connect_Settings::remove_account( $cid );

		// Promote another local account to default if the removed one was active.
		if ( (int) Uniom_Connect_Settings::get( 'credential_id', 0 ) === $cid ) {
			$remaining = Uniom_Connect_Settings::get_accounts();
			if ( ! empty( $remaining ) ) {
				$first = reset( $remaining );
				Uniom_Connect_Settings::save_account( (int) $first['credential_id'], array(), '', true );
			} else {
				Uniom_Connect_Settings::set(
					array(
						'credential_id'       => 0,
						'credential_platform' => '',
						'credential_phone'    => '',
						'bot_identity'        => '',
						'bot_identity_id'     => '',
					)
				);
			}
		}

		wp_send_json_success( array( 'message' => __( 'Account unlinked.', 'uniom-connect' ) ) );
	}

	public static function ajax_account_reauth_start() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}
		$cid      = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$phone    = isset( $_POST['phone'] ) ? Uniom_Connect_Api::normalize_phone( wp_unslash( (string) $_POST['phone'] ) ) : '';
		$body     = array();
		if ( '' !== $phone ) {
			$body['phone'] = $phone;
		}
		$res = Uniom_Connect_Account::instance()->reauth_start( $pat, $platform, $cid, $body );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$session_id = isset( $res['session_id'] ) ? (string) $res['session_id'] : '';
		set_transient(
			'uniom_reauth_' . get_current_user_id() . '_' . $cid,
			array(
				'session_id' => $session_id,
				'platform'   => $platform,
			),
			900
		);
		wp_send_json_success(
			array(
				'session_id'        => $session_id,
				'password_required' => ! empty( $res['password_required'] ),
				'message'           => __( 'Verification code sent.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_account_reauth_verify() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}
		$cid     = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$session = get_transient( 'uniom_reauth_' . get_current_user_id() . '_' . $cid );
		if ( ! is_array( $session ) || empty( $session['session_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Re-auth session expired. Start again.', 'uniom-connect' ) ) );
		}
		$is_pw_step = ! empty( $_POST['password_step'] );
		$password   = isset( $_POST['password'] ) ? wp_unslash( (string) $_POST['password'] ) : '';
		$otp        = ( ! $is_pw_step && '' === $password && isset( $_POST['otp'] ) )
			? preg_replace( '/\s+/', '', Uniom_Connect_Jalali::to_latin_digits( trim( wp_unslash( (string) $_POST['otp'] ) ) ) )
			: '';

		$res = Uniom_Connect_Account::instance()->reauth_verify( $pat, (string) $session['platform'], $cid, (string) $session['session_id'], $otp, $password );
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			$body = is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
			if ( ! empty( $body['password_required'] ) ) {
				wp_send_json_success( array( 'status' => 'password_required', 'message' => __( 'Enter your two-step verification password.', 'uniom-connect' ) ) );
			}
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		if ( ! empty( $res['password_required'] ) || ( isset( $res['status'] ) && 'password_required' === $res['status'] ) ) {
			wp_send_json_success( array( 'status' => 'password_required', 'message' => __( 'Enter your two-step verification password.', 'uniom-connect' ) ) );
		}
		delete_transient( 'uniom_reauth_' . get_current_user_id() . '_' . $cid );
		wp_send_json_success( array( 'status' => 'ok', 'message' => __( 'Account re-authenticated successfully.', 'uniom-connect' ) ) );
	}

	public static function ajax_account_reauth_resend() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}
		$cid     = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$session = get_transient( 'uniom_reauth_' . get_current_user_id() . '_' . $cid );
		if ( ! is_array( $session ) || empty( $session['session_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Re-auth session expired. Start again.', 'uniom-connect' ) ) );
		}
		$res = Uniom_Connect_Account::instance()->reauth_otp_resend( $pat, (string) $session['platform'], $cid, (string) $session['session_id'] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'A new verification code was sent.', 'uniom-connect' ) ) );
	}

	public static function ajax_account_reauth_token() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}
		$cid      = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$token    = isset( $_POST['bot_token'] ) ? trim( wp_unslash( (string) $_POST['bot_token'] ) ) : '';
		if ( '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Enter a new bot token.', 'uniom-connect' ) ) );
		}
		$res = Uniom_Connect_Account::instance()->reauth_token( $pat, $platform, $cid, $token );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Bot token updated.', 'uniom-connect' ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Logs AJAX Handlers.
	 * ------------------------------------------------------------------- */

	/**
	 * Query paginated message logs (adds credential_id and delivery_state filtering).
	 */
	public static function ajax_logs_query() {
		self::guard();
		global $wpdb;

		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$event    = isset( $_POST['event'] ) ? sanitize_key( wp_unslash( $_POST['event'] ) ) : '';
		$cred_id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$search   = isset( $_POST['search'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['search'] ) ) ) : '';
		$page     = isset( $_POST['page'] ) ? max( 1, (int) $_POST['page'] ) : 1;
		$per_page = isset( $_POST['per_page'] ) ? max( 5, min( 100, (int) $_POST['per_page'] ) ) : 25;

		$where  = array( '1=1' );
		$params = array();

		if ( 'delivered' === $status ) {
			$where[] = "delivery_state = 'delivered'";
		} elseif ( 'read' === $status ) {
			$where[] = "delivery_state IN ('read','seen')";
		} elseif ( '' !== $status && 'all' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( '' !== $event && 'all' !== $event ) {
			$where[]  = 'event = %s';
			$params[] = $event;
		}
		if ( $cred_id > 0 ) {
			$where[]  = 'credential_id = %d';
			$params[] = $cred_id;
		}
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(text LIKE %s OR chat_id LIKE %s OR chat_label LIKE %s OR error LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$table     = Uniom_Connect_Logger::table();
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}";
		if ( $params ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $count_sql );

		$offset      = ( $page - 1 ) * $per_page;
		$list_params = array_merge( $params, array( $per_page, $offset ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $list_params ), ARRAY_A );

		$schema   = Uniom_Connect_Settings::event_schema();
		$accounts = Uniom_Connect_Settings::get_accounts();
		$items    = array();

		foreach ( (array) $rows as $r ) {
			$ekey       = (string) $r['event'];
			$ev_label   = isset( $schema[ $ekey ]['label'] ) ? (string) $schema[ $ekey ]['label'] : ( 'test_message' === $ekey ? __( 'Test message', 'uniom-connect' ) : ucfirst( str_replace( '_', ' ', $ekey ) ) );
			$rcid       = (int) $r['credential_id'];
			$acct_info  = isset( $accounts[ (string) $rcid ] ) ? $accounts[ (string) $rcid ] : array();
			$plat       = isset( $acct_info['platform'] ) ? (string) $acct_info['platform'] : '';
			$acct_label = ! empty( $acct_info['display_name'] ) ? (string) $acct_info['display_name'] : ( ! empty( $acct_info['bot_identity'] ) ? (string) $acct_info['bot_identity'] : ( $rcid > 0 ? '#' . $rcid : __( 'Default', 'uniom-connect' ) ) );

			$chat_id_display = 0 === strpos( (string) $r['chat_id'], '+' )
				? Uniom_Connect_Api::mask_phone( (string) $r['chat_id'] )
				: (string) $r['chat_id'];
			$recipient = ! empty( $r['chat_label'] ) && $r['chat_label'] !== $r['chat_id']
				? (string) $r['chat_label']
				: $chat_id_display;

			$items[] = array(
				'id'             => (int) $r['id'],
				'queue_id'       => (int) $r['queue_id'],
				'created_fmt'    => Uniom_Connect_Jalali::format_datetime( (string) $r['created'], true ),
				'event'          => $ekey,
				'event_label'    => $ev_label,
				'status'         => (string) $r['status'],
				'delivery_state' => (string) $r['delivery_state'],
				'attempts'       => (int) $r['attempts'],
				'account_label'  => $acct_label,
				'account_icon'   => self::platform_icon_url( $plat ),
				'recipient'      => $recipient,
				'recipient_sub'  => $recipient !== $chat_id_display ? $chat_id_display : '',
				'text'           => Uniom_Connect_Api::scrub_secrets( (string) $r['text'] ),
				'text_snippet'   => Uniom_Connect_Logger::substr( preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) $r['text'] ) ), 0, 80 ),
				'error'          => Uniom_Connect_Api::scrub_secrets( (string) $r['error'] ),
				'can_retry'      => in_array( (string) $r['status'], array( 'failed', 'uncertain' ), true ),
			);
		}

		wp_send_json_success(
			array(
				'items'       => $items,
				'total'       => $total,
				'page'        => $page,
				'per_page'    => $per_page,
				'total_pages' => max( 1, (int) ceil( $total / $per_page ) ),
			)
		);
	}

	public static function ajax_logs_refresh_states() {
		self::guard();
		$updated = Uniom_Connect_Logger::refresh_states( 50 );
		wp_send_json_success(
			array(
				'updated' => $updated,
				/* translators: %s: count */
				'message' => sprintf( __( 'Updated %s delivery state(s).', 'uniom-connect' ), Uniom_Connect_Jalali::localize_digits( (string) $updated ) ),
			)
		);
	}

	public static function ajax_logs_clear() {
		self::guard();
		$days    = isset( $_POST['days'] ) ? max( 0, (int) $_POST['days'] ) : 30;
		$deleted = Uniom_Connect_Logger::clear_old( $days );
		wp_send_json_success(
			array(
				'deleted' => $deleted,
				/* translators: %s: count */
				'message' => sprintf( __( 'Removed %s log row(s).', 'uniom-connect' ), Uniom_Connect_Jalali::localize_digits( (string) $deleted ) ),
			)
		);
	}

	public static function ajax_log_retry() {
		self::guard();
		global $wpdb;
		$log_id = isset( $_POST['log_id'] ) ? (int) $_POST['log_id'] : 0;
		$table  = Uniom_Connect_Logger::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $log_id ), ARRAY_A );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Log entry not found.', 'uniom-connect' ) ) );
		}

		$queue_id = (int) $row['queue_id'];
		$ok       = false;
		if ( $queue_id > 0 ) {
			$ok = Uniom_Connect_Queue::retry( $queue_id );
		}
		if ( ! $ok ) {
			// Fallback: re-enqueue directly from log row (handles deleted queue rows or direct test sends).
			$extra = array();
			if ( 'HTML' === Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ) ) {
				$extra['parse_mode'] = 'HTML';
			}
			$new_qid = Uniom_Connect_Queue::push(
				(string) $row['event'],
				(string) $row['chat_id'],
				(string) $row['text'],
				$extra,
				'',
				(string) $row['chat_label'],
				(int) $row['credential_id']
			);
			$ok = ( false !== $new_qid );
		}

		if ( $ok ) {
			wp_send_json_success( array( 'message' => __( 'Message queued for retry.', 'uniom-connect' ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'Could not requeue message.', 'uniom-connect' ) ) );
	}

	/**
	 * Disconnect site from Uniom (clears local secrets & best-effort deletes webhook).
	 */
	public static function ajax_disconnect() {
		self::guard();
		if ( 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
			Uniom_Connect_Api::instance()->delete_webhook( false );
		}
		Uniom_Connect_Settings::clear_secrets();
		delete_option( 'uniom_connect_wizard_done' );
		wp_send_json_success(
			array(
				'redirect' => self::tab_url( 'wizard' ),
				'message'  => __( 'Disconnected from Uniom.', 'uniom-connect' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Page Shell & Navigation.
	 * ------------------------------------------------------------------- */

	/**
	 * Render active plugin admin page.
	 * Rules:
	 *  - No dir="auto" on .wrap
	 *  - h1.wp-heading-inline and hr.wp-header-end are DIRECT children of .wrap
	 *  - Navigation uses <nav class="nav-tab-wrapper"><a> with aria-current="page" (no role="tab")
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Permission denied.', 'uniom-connect' ), 403 );
		}

		$tab     = self::current_tab();
		$is_rtl  = is_rtl();
		$unread  = class_exists( 'Uniom_Connect_Inbox' ) ? Uniom_Connect_Inbox::unread_count() : 0;
		$titles  = array(
			'dashboard'     => __( 'Uniom Connect', 'uniom-connect' ),
			'wizard'        => __( 'Uniom Connect Setup', 'uniom-connect' ),
			'inbox'         => __( 'Uniom Inbox', 'uniom-connect' ),
			'notifications' => __( 'Notifications', 'uniom-connect' ),
			'accounts'      => __( 'Connected Accounts', 'uniom-connect' ),
			'logs'          => __( 'Message Logs', 'uniom-connect' ),
			'settings'      => __( 'Uniom Settings', 'uniom-connect' ),
		);
		$heading = isset( $titles[ $tab ] ) ? $titles[ $tab ] : __( 'Uniom Connect', 'uniom-connect' );
		$classes = 'wrap uniom-wrap uniom-tab-' . $tab . ( $is_rtl ? ' is-rtl' : '' );
		?>
		<div class="<?php echo esc_attr( $classes ); ?>">
			<h1 class="wp-heading-inline uniom-page-title">
				<img src="<?php echo esc_url( self::brand_logo_url() ); ?>" alt="" width="28" height="28" class="uniom-title-logo" />
				<span><?php echo esc_html( $heading ); ?></span>
			</h1>
			<?php if ( 'dashboard' === $tab ) : ?>
				<a href="<?php echo esc_url( self::tab_url( 'wizard' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Setup wizard', 'uniom-connect' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php self::render_notices( $tab ); ?>

			<?php if ( 'wizard' !== $tab ) : ?>
				<nav class="nav-tab-wrapper uniom-tabs" aria-label="<?php esc_attr_e( 'Uniom Connect navigation', 'uniom-connect' ); ?>">
					<?php
					$nav_items = array(
						'dashboard'     => __( 'Dashboard', 'uniom-connect' ),
						'inbox'         => __( 'Inbox', 'uniom-connect' ),
						'notifications' => __( 'Notifications', 'uniom-connect' ),
						'accounts'      => __( 'Accounts', 'uniom-connect' ),
						'logs'          => __( 'Logs', 'uniom-connect' ),
						'settings'      => __( 'Settings', 'uniom-connect' ),
					);
					foreach ( $nav_items as $slug => $label ) :
						$active = ( $tab === $slug );
						?>
						<a href="<?php echo esc_url( self::tab_url( $slug ) ); ?>" class="nav-tab<?php echo $active ? ' nav-tab-active' : ''; ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>>
							<span><?php echo esc_html( $label ); ?></span>
							<?php if ( 'inbox' === $slug && $unread > 0 ) : ?>
								<span class="uniom-tab-badge"><?php echo esc_html( Uniom_Connect_Jalali::localize_digits( (string) ( $unread > 99 ? '99+' : $unread ) ) ); ?></span>
							<?php endif; ?>
						</a>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>

			<div class="uniom-content">
				<?php
				switch ( $tab ) {
					case 'wizard':
						Uniom_Connect_Wizard::render();
						break;
					case 'inbox':
						self::render_inbox();
						break;
					case 'notifications':
						self::render_notifications();
						break;
					case 'accounts':
						self::render_accounts();
						break;
					case 'logs':
						self::render_logs();
						break;
					case 'settings':
						self::render_settings();
						break;
					default:
						self::render_dashboard();
						break;
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render scoped plugin notices (never spams outside Uniom Connect screens).
	 *
	 * @param string $tab Current tab.
	 */
	private static function render_notices( $tab ) {
		// Flash message from PRG POST save.
		$flash_key = 'uniom_admin_flash_' . get_current_user_id();
		$flash     = get_transient( $flash_key );
		if ( is_array( $flash ) && ! empty( $flash['message'] ) ) {
			delete_transient( $flash_key );
			$ntype = isset( $flash['type'] ) ? sanitize_key( $flash['type'] ) : 'success';
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $ntype ),
				esc_html( (string) $flash['message'] )
			);
		}

		// Salt rotation warning.
		if ( Uniom_Connect_Settings::salts_rotated() ) {
			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s <a href="%s">%s</a></p></div>',
				esc_html__( 'Encryption keys changed.', 'uniom-connect' ),
				esc_html__( 'WordPress security salts were rotated, so stored Uniom tokens could not be decrypted. Please reconnect your account.', 'uniom-connect' ),
				esc_url( self::tab_url( 'wizard' ) ),
				esc_html__( 'Open setup wizard', 'uniom-connect' )
			);
		}

		// Daily high-failure health notice (dismissible).
		$health = get_transient( 'uniom_connect_health_notice' );
		if ( is_string( $health ) && '' !== $health ) {
			printf(
				'<div class="notice notice-warning uniom-dismissible" data-dismiss-notice="health"><p>%s <a href="%s">%s</a></p><button type="button" class="notice-dismiss"><span class="screen-reader-text">%s</span></button></div>',
				esc_html( $health ),
				esc_url( self::tab_url( 'logs' ) ),
				esc_html__( 'View logs', 'uniom-connect' ),
				esc_html__( 'Dismiss this notice.', 'uniom-connect' )
			);
		}

		// Disconnected notice when browsing non-wizard tabs.
		if ( 'wizard' !== $tab && ! Uniom_Connect_Settings::is_connected() ) {
			printf(
				'<div class="notice notice-info"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Uniom Connect is not connected yet. Connect your account to send order alerts and use the inbox.', 'uniom-connect' ),
				esc_url( self::tab_url( 'wizard' ) ),
				esc_html__( 'Start setup wizard', 'uniom-connect' )
			);
		} elseif ( 'wizard' !== $tab && Uniom_Connect_Settings::is_connected() && ! Uniom_Connect_Account::has_pat() && ! get_user_meta( get_current_user_id(), '_uniom_dismiss_limited_notice', true ) ) {
			printf(
				'<div class="notice notice-info uniom-dismissible" data-dismiss-notice="limited"><p>%s <a href="%s">%s</a></p><button type="button" class="notice-dismiss"><span class="screen-reader-text">%s</span></button></div>',
				esc_html__( 'Limited mode: connected with a Bot API key only. Sign in via the wizard to unlock account linking, usage reports, and credential controls.', 'uniom-connect' ),
				esc_url( self::tab_url( 'wizard' ) ),
				esc_html__( 'Sign in', 'uniom-connect' ),
				esc_html__( 'Dismiss this notice.', 'uniom-connect' )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Tab: Dashboard.
	 * ------------------------------------------------------------------- */

	private static function render_dashboard() {
		$connected = Uniom_Connect_Settings::is_connected();
		$has_pat   = Uniom_Connect_Account::has_pat();
		$accounts  = Uniom_Connect_Settings::get_accounts();
		$q_counts  = Uniom_Connect_Queue::counts();
		$stats24   = Uniom_Connect_Logger::stats_24h();
		$unread    = Uniom_Connect_Inbox::unread_count();
		$gw        = (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
		$gw_labels = array(
			'iran'   => __( 'Iran', 'uniom-connect' ),
			'intl'   => __( 'International', 'uniom-connect' ),
			'custom' => __( 'Custom', 'uniom-connect' ),
		);
		$def_cid          = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$admin_ch         = (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
		$first_to         = ! empty( $admin_ch[0] ) ? (string) $admin_ch[0] : '';
		$default_channels = method_exists( 'Uniom_Connect_Settings', 'default_channels' )
			? Uniom_Connect_Settings::default_channels()
			: array_values( array_filter( array( (string) Uniom_Connect_Settings::get( 'default_channel', '' ) ) ) );
		$ch_count         = count( $default_channels );
		$post_ev          = Uniom_Connect_Settings::get_event( 'post_published' );
		$prod_ev          = Uniom_Connect_Settings::get_event( 'product_published' );
		$auto_parts       = array();
		if ( ! empty( $post_ev['enabled'] ) && 'off' !== (string) $post_ev['mode'] ) {
			$auto_parts[] = __( 'Posts', 'uniom-connect' );
		}
		if ( ! empty( $prod_ev['enabled'] ) && 'off' !== (string) $prod_ev['mode'] ) {
			$auto_parts[] = __( 'Products', 'uniom-connect' );
		}
		?>
		<div class="uniom-stats-grid">
			<div class="uniom-card uniom-stat-card">
				<div class="uniom-stat-label"><?php esc_html_e( 'Connection', 'uniom-connect' ); ?></div>
				<div class="uniom-stat-value">
					<?php if ( $connected ) : ?>
						<span class="uniom-badge is-ok"><?php esc_html_e( 'Connected', 'uniom-connect' ); ?></span>
					<?php else : ?>
						<span class="uniom-badge is-bad"><?php esc_html_e( 'Disconnected', 'uniom-connect' ); ?></span>
					<?php endif; ?>
				</div>
				<div class="uniom-stat-meta">
					<?php
					printf(
						/* translators: %s: count */
						esc_html__( '%s active account(s)', 'uniom-connect' ),
						esc_html( Uniom_Connect_Jalali::localize_digits( (string) count( $accounts ) ) )
					);
					?>
				</div>
			</div>

			<div class="uniom-card uniom-stat-card">
				<div class="uniom-stat-label"><?php esc_html_e( 'Queue status', 'uniom-connect' ); ?></div>
				<div class="uniom-stat-value" id="uniom-dash-queue-pending"><?php echo esc_html( Uniom_Connect_Jalali::localize_digits( (string) $q_counts['pending'] ) ); ?></div>
				<div class="uniom-stat-meta">
					<?php
					printf(
						/* translators: 1: failed count, 2: uncertain count */
						esc_html__( 'Failed: %1$s · Uncertain (24h): %2$s', 'uniom-connect' ),
						'<span id="uniom-dash-queue-failed">' . esc_html( Uniom_Connect_Jalali::localize_digits( (string) $q_counts['failed'] ) ) . '</span>',
						'<span id="uniom-dash-queue-uncertain">' . esc_html( Uniom_Connect_Jalali::localize_digits( (string) $stats24['uncertain'] ) ) . '</span>'
					);
					?>
				</div>
				<div class="uniom-stat-action">
					<button type="button" class="button button-small" id="uniom-process-queue-btn"><?php esc_html_e( 'Process queue now', 'uniom-connect' ); ?></button>
					<span class="uniom-inline-msg" id="uniom-queue-msg" role="status" hidden></span>
				</div>
			</div>

			<div class="uniom-card uniom-stat-card">
				<div class="uniom-stat-label"><?php esc_html_e( 'Unread inbox', 'uniom-connect' ); ?></div>
				<div class="uniom-stat-value"><?php echo esc_html( Uniom_Connect_Jalali::localize_digits( (string) $unread ) ); ?></div>
				<div class="uniom-stat-meta">
					<a href="<?php echo esc_url( self::tab_url( 'inbox' ) ); ?>"><?php esc_html_e( 'Open inbox', 'uniom-connect' ); ?> <?php echo is_rtl() ? '&larr;' : '&rarr;'; ?></a>
				</div>
			</div>

			<div class="uniom-card uniom-stat-card">
				<div class="uniom-stat-label"><?php esc_html_e( 'Gateway', 'uniom-connect' ); ?></div>
				<div class="uniom-stat-value uniom-stat-sm"><?php echo esc_html( isset( $gw_labels[ $gw ] ) ? $gw_labels[ $gw ] : $gw ); ?></div>
				<div class="uniom-stat-meta">
					<code dir="ltr"><?php echo esc_html( Uniom_Connect_Settings::api_base() ); ?></code>
				</div>
				<div class="uniom-stat-meta">
					<?php echo 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ? esc_html__( 'Mode: Webhook', 'uniom-connect' ) : esc_html__( 'Mode: Polling', 'uniom-connect' ); ?>
				</div>
			</div>
		</div>

		<section class="uniom-card uniom-quick-strip" aria-label="<?php esc_attr_e( 'Channel Publishing', 'uniom-connect' ); ?>">
			<div class="uniom-quick-strip-info">
				<div class="uniom-quick-strip-head">
					<strong><?php esc_html_e( 'Channel Publishing', 'uniom-connect' ); ?></strong>
					<?php if ( $ch_count > 0 ) : ?>
						<span class="uniom-badge is-ok">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: configured channel count */
									_n( '%s channel', '%s channels', $ch_count, 'uniom-connect' ),
									Uniom_Connect_Jalali::localize_digits( (string) $ch_count )
								)
							);
							?>
						</span>
					<?php else : ?>
						<span class="uniom-badge is-neutral"><?php esc_html_e( 'No default channel', 'uniom-connect' ); ?></span>
					<?php endif; ?>
					<?php if ( ! empty( $auto_parts ) ) : ?>
						<span class="uniom-badge is-brand">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: auto-published content types */
									__( 'Auto: %s', 'uniom-connect' ),
									implode( Uniom_Connect_Jalali::is_persian() ? '، ' : ', ', $auto_parts )
								)
							);
							?>
						</span>
					<?php endif; ?>
				</div>
				<p class="uniom-muted-text"><?php esc_html_e( 'Publish posts and WooCommerce products automatically, or send individual items from the editor sidebar and list bulk actions.', 'uniom-connect' ); ?></p>
			</div>
			<div class="uniom-quick-strip-actions">
				<a href="<?php echo esc_url( self::tab_url( 'notifications' ) . '#uniom-group-content' ); ?>" class="button button-small"><?php esc_html_e( 'Channel settings', 'uniom-connect' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="button button-small"><?php esc_html_e( 'Posts', 'uniom-connect' ); ?></a>
				<?php if ( post_type_exists( 'product' ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=product' ) ); ?>" class="button button-small"><?php esc_html_e( 'Products', 'uniom-connect' ); ?></a>
				<?php endif; ?>
			</div>
		</section>

		<div class="uniom-dash-grid">
			<!-- Usage & Billing -->
			<section class="uniom-card" id="uniom-usage-card" data-has-pat="<?php echo $has_pat ? '1' : '0'; ?>">
				<div class="uniom-card-head">
					<h2><?php esc_html_e( 'Usage & Billing', 'uniom-connect' ); ?></h2>
					<?php if ( $has_pat ) : ?>
						<div class="uniom-card-controls">
							<label for="uniom-usage-period" class="screen-reader-text"><?php esc_html_e( 'Billing period', 'uniom-connect' ); ?></label>
							<select id="uniom-usage-period" hidden></select>
							<button type="button" class="button button-small" id="uniom-usage-refresh"><?php esc_html_e( 'Refresh', 'uniom-connect' ); ?></button>
						</div>
					<?php endif; ?>
				</div>
				<div id="uniom-usage-body">
					<?php if ( $has_pat ) : ?>
						<p class="uniom-muted-text">
							<span class="spinner is-active" aria-hidden="true"></span>
							<?php esc_html_e( 'Loading usage and billing summary…', 'uniom-connect' ); ?>
						</p>
					<?php else : ?>
						<p class="uniom-muted-text"><?php esc_html_e( 'Sign in with your Uniom account to view plan usage, wallet balance, and per-account costs.', 'uniom-connect' ); ?></p>
						<a href="<?php echo esc_url( self::tab_url( 'wizard' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Connect account', 'uniom-connect' ); ?></a>
					<?php endif; ?>
				</div>
			</section>

			<!-- Send Test Message -->
			<section class="uniom-card">
				<div class="uniom-card-head">
					<h2><?php esc_html_e( 'Send Test Message', 'uniom-connect' ); ?></h2>
				</div>
				<div class="uniom-field">
					<label for="uniom-test-account"><?php esc_html_e( 'From account', 'uniom-connect' ); ?></label>
					<select id="uniom-test-account" class="widefat">
						<?php if ( empty( $accounts ) ) : ?>
							<option value="0"><?php esc_html_e( 'Default account', 'uniom-connect' ); ?></option>
						<?php else : ?>
							<?php foreach ( $accounts as $a ) : ?>
								<?php
								$acid  = (int) ( $a['credential_id'] ?? 0 );
								$aplat = (string) ( $a['platform'] ?? '' );
								$aname = ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $acid );
								?>
								<option value="<?php echo esc_attr( $acid ); ?>" <?php selected( $acid, $def_cid ); ?>>
									<?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $aplat ) . ' - ' . $aname ); ?>
								</option>
							<?php endforeach; ?>
						<?php endif; ?>
					</select>
				</div>
				<div class="uniom-field">
					<label for="uniom-test-to"><?php esc_html_e( 'Recipient', 'uniom-connect' ); ?></label>
					<input type="text" id="uniom-test-to" class="widefat" dir="auto" value="<?php echo esc_attr( $first_to ); ?>" placeholder="<?php esc_attr_e( '@username, +989123456789, or chat ID', 'uniom-connect' ); ?>" />
				</div>
				<div class="uniom-field">
					<label for="uniom-test-text"><?php esc_html_e( 'Message', 'uniom-connect' ); ?></label>
					<textarea id="uniom-test-text" class="widefat" rows="3" dir="auto" placeholder="<?php esc_attr_e( 'Hello from Uniom Connect!', 'uniom-connect' ); ?>"></textarea>
				</div>
				<div class="uniom-actions-row">
					<button type="button" class="button button-primary" id="uniom-test-send-btn" <?php disabled( ! $connected ); ?>><?php esc_html_e( 'Send test message', 'uniom-connect' ); ?></button>
				</div>
				<div class="uniom-inline-msg" id="uniom-test-send-msg" role="status" hidden></div>
			</section>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Tab: Inbox (mounts uniom-chat.js SPA).
	 * ------------------------------------------------------------------- */

	private static function render_inbox() {
		if ( ! Uniom_Connect_Settings::is_connected() ) {
			?>
			<div class="uniom-card">
				<h2><?php esc_html_e( 'Connect an account to use Inbox', 'uniom-connect' ); ?></h2>
				<p class="uniom-muted-text"><?php esc_html_e( 'Once connected, incoming messages from all your messengers will appear here for real-time replies.', 'uniom-connect' ); ?></p>
				<a href="<?php echo esc_url( self::tab_url( 'wizard' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Open setup wizard', 'uniom-connect' ); ?></a>
			</div>
			<?php
			return;
		}
		?>
		<div id="uniom-chat-app" class="uniom-chat-app"></div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Tab: Connected Accounts.
	 * ------------------------------------------------------------------- */

	private static function render_accounts() {
		$has_pat = Uniom_Connect_Account::has_pat();
		?>
		<div class="uniom-card">
			<div class="uniom-card-head">
				<div>
					<h2><?php esc_html_e( 'Connected messenger accounts', 'uniom-connect' ); ?></h2>
					<p class="uniom-muted-text">
						<?php esc_html_e( 'Pause an account to stop daily connection fees without losing its session. Route individual events to different accounts on the Notifications tab.', 'uniom-connect' ); ?>
						<a href="<?php echo esc_url( self::tab_url( 'notifications' ) ); ?>"><?php esc_html_e( 'Configure routing', 'uniom-connect' ); ?></a>
					</p>
				</div>
				<div class="uniom-card-controls">
					<button type="button" class="button" id="uniom-accounts-refresh"><?php esc_html_e( 'Refresh', 'uniom-connect' ); ?></button>
					<?php if ( $has_pat ) : ?>
						<button type="button" class="button button-primary" id="uniom-add-account-btn"><?php esc_html_e( 'Add account', 'uniom-connect' ); ?></button>
					<?php endif; ?>
				</div>
			</div>

			<div class="uniom-inline-msg" id="uniom-accounts-msg" role="status" hidden></div>

			<div id="uniom-accounts-list" class="uniom-accounts-list">
				<p class="uniom-muted-text">
					<span class="spinner is-active" aria-hidden="true"></span>
					<?php esc_html_e( 'Loading connected accounts…', 'uniom-connect' ); ?>
				</p>
			</div>
		</div>

		<!-- Add Account Modal -->
		<div class="uniom-modal" id="uniom-add-account-modal" role="dialog" aria-modal="true" aria-labelledby="uniom-add-account-title" hidden>
			<div class="uniom-modal-backdrop" data-close-modal="uniom-add-account-modal"></div>
			<div class="uniom-modal-dialog">
				<div class="uniom-modal-head">
					<h2 id="uniom-add-account-title"><?php esc_html_e( 'Add messenger account', 'uniom-connect' ); ?></h2>
					<button type="button" class="uniom-modal-close" data-close-modal="uniom-add-account-modal" aria-label="<?php esc_attr_e( 'Close', 'uniom-connect' ); ?>">&times;</button>
				</div>
				<div class="uniom-modal-body">
					<?php Uniom_Connect_Wizard::render_link_flow( 'modal' ); ?>
				</div>
			</div>
		</div>

		<!-- Re-authenticate Modal -->
		<div class="uniom-modal" id="uniom-reauth-modal" role="dialog" aria-modal="true" aria-labelledby="uniom-reauth-title" hidden>
			<div class="uniom-modal-backdrop" data-close-modal="uniom-reauth-modal"></div>
			<div class="uniom-modal-dialog uniom-modal-sm">
				<div class="uniom-modal-head">
					<h2 id="uniom-reauth-title"><?php esc_html_e( 'Re-authenticate account', 'uniom-connect' ); ?></h2>
					<button type="button" class="uniom-modal-close" data-close-modal="uniom-reauth-modal" aria-label="<?php esc_attr_e( 'Close', 'uniom-connect' ); ?>">&times;</button>
				</div>
				<div class="uniom-modal-body">
					<p class="uniom-muted-text" id="uniom-reauth-account-label"></p>
					<input type="hidden" id="uniom-reauth-cid" value="" />
					<input type="hidden" id="uniom-reauth-platform" value="" />

					<div id="uniom-reauth-bot-pane" hidden>
						<div class="uniom-field">
							<label for="uniom-reauth-bot-token"><?php esc_html_e( 'New bot token', 'uniom-connect' ); ?></label>
							<input type="password" id="uniom-reauth-bot-token" class="widefat" dir="ltr" autocomplete="off" />
						</div>
						<div class="uniom-actions-row">
							<button type="button" class="button button-primary" id="uniom-reauth-bot-submit"><?php esc_html_e( 'Update token', 'uniom-connect' ); ?></button>
						</div>
					</div>

					<div id="uniom-reauth-otp-pane" hidden>
						<div class="uniom-field">
							<label for="uniom-reauth-phone"><?php esc_html_e( 'Mobile number (optional)', 'uniom-connect' ); ?></label>
							<input type="tel" id="uniom-reauth-phone" class="widefat" dir="ltr" placeholder="+989123456789" />
						</div>
						<div class="uniom-actions-row">
							<button type="button" class="button button-primary" id="uniom-reauth-start-btn"><?php esc_html_e( 'Send code', 'uniom-connect' ); ?></button>
						</div>

						<div id="uniom-reauth-verify-wrap" hidden>
							<div class="uniom-field uniom-field-spaced">
								<label for="uniom-reauth-otp"><?php esc_html_e( 'Verification code', 'uniom-connect' ); ?></label>
								<input type="text" id="uniom-reauth-otp" class="widefat" dir="ltr" inputmode="numeric" />
							</div>
							<div class="uniom-actions-row">
								<button type="button" class="button button-primary" id="uniom-reauth-verify-btn"><?php esc_html_e( 'Verify', 'uniom-connect' ); ?></button>
								<button type="button" class="button" id="uniom-reauth-resend-btn"><?php esc_html_e( 'Resend code', 'uniom-connect' ); ?></button>
							</div>
						</div>

						<div id="uniom-reauth-2fa-wrap" hidden>
							<div class="uniom-field uniom-field-spaced">
								<label for="uniom-reauth-password"><?php esc_html_e( 'Two-step verification password', 'uniom-connect' ); ?></label>
								<input type="password" id="uniom-reauth-password" class="widefat" dir="ltr" autocomplete="current-password" />
							</div>
							<div class="uniom-actions-row">
								<button type="button" class="button button-primary" id="uniom-reauth-2fa-btn"><?php esc_html_e( 'Submit password', 'uniom-connect' ); ?></button>
							</div>
						</div>
					</div>

					<div class="uniom-inline-msg" id="uniom-reauth-msg" role="alert" hidden></div>
				</div>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Tab: Notifications.
	 * ------------------------------------------------------------------- */

	private static function render_notifications() {
		$schema   = Uniom_Connect_Settings::event_schema();
		$catalog  = Uniom_Connect_Templates::placeholder_catalog();
		$accounts = Uniom_Connect_Settings::get_accounts();
		$def_cid  = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );

		$groups = array(
			'woo'       => __( 'Orders', 'uniom-connect' ),
			'content'   => __( 'Channel Publishing (Posts & Products)', 'uniom-connect' ),
			'inventory' => __( 'Products & Inventory', 'uniom-connect' ),
			'users'     => __( 'Customers & Security', 'uniom-connect' ),
			'forms'     => __( 'Forms', 'uniom-connect' ),
		);

		$grouped = array();
		foreach ( $schema as $key => $meta ) {
			$g = isset( $meta['group'] ) ? (string) $meta['group'] : 'content';
			if ( ! isset( $grouped[ $g ] ) ) {
				$grouped[ $g ] = array();
			}
			$grouped[ $g ][ $key ] = $meta;
		}

		$admin_chats      = (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
		$admin_chat_items = array();
		foreach ( $admin_chats as $cid ) {
			$admin_chat_items[] = array(
				'id'    => (string) $cid,
				'label' => Uniom_Connect_Events::chat_label( (string) $cid ),
			);
		}
		$default_channels = method_exists( 'Uniom_Connect_Settings', 'default_channels' )
			? Uniom_Connect_Settings::default_channels()
			: array_values( array_filter( array( (string) Uniom_Connect_Settings::get( 'default_channel', '' ) ) ) );
		$default_ch_items = array();
		foreach ( $default_channels as $cid ) {
			$default_ch_items[] = array(
				'id'    => (string) $cid,
				'label' => Uniom_Connect_Events::chat_label( (string) $cid ),
			);
		}
		$statuses  = Uniom_Connect_Settings::woo_statuses();
		$overrides = (array) Uniom_Connect_Settings::get( 'order_status_overrides', array() );
		?>
		<form method="post" action="" id="uniom-notifications-form">
			<?php wp_nonce_field( 'uniom_admin', 'uniom_nonce' ); ?>
			<input type="hidden" name="uniom_action" value="save_notifications" />
			<input type="hidden" name="chat_labels_json" id="uniom-chat-labels-json" value="{}" />

			<section class="uniom-card">
				<h2><?php esc_html_e( 'Default destinations', 'uniom-connect' ); ?></h2>
				<div class="uniom-two-col">
					<div class="uniom-field">
						<label for="uniom-global-admin-picker"><?php esc_html_e( 'Team notification chats', 'uniom-connect' ); ?></label>
						<p class="description"><?php esc_html_e( 'Used by events that do not specify custom chats.', 'uniom-connect' ); ?></p>
						<div class="uniom-chat-picker" data-picker-id="global-admin" data-credential-id="<?php echo esc_attr( $def_cid ); ?>" data-initial="<?php echo esc_attr( wp_json_encode( $admin_chat_items ) ); ?>" data-input-name="admin_chats[]">
							<div class="uniom-chip-list" data-role="chips"></div>
							<div class="uniom-picker-controls">
								<input type="text" id="uniom-global-admin-picker" data-role="manual-input" dir="auto" class="regular-text" placeholder="<?php esc_attr_e( '@teamgroup, +989123456789, or ID', 'uniom-connect' ); ?>" />
								<button type="button" class="button" data-action="add-manual"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
								<button type="button" class="button" data-action="browse-dialogs"><?php esc_html_e( 'Browse', 'uniom-connect' ); ?></button>
							</div>
							<div class="uniom-picker-dropdown" data-role="dropdown" hidden></div>
						</div>
					</div>
					<div class="uniom-field">
						<label for="uniom-default-channel-picker"><?php esc_html_e( 'Default broadcast channels', 'uniom-connect' ); ?></label>
						<p class="description"><?php esc_html_e( 'Used for publishing posts, WooCommerce products, and back-in-stock alerts to your channels.', 'uniom-connect' ); ?></p>
						<div class="uniom-chat-picker" data-picker-id="default-channels" data-credential-id="<?php echo esc_attr( $def_cid ); ?>" data-initial="<?php echo esc_attr( wp_json_encode( $default_ch_items ) ); ?>" data-input-name="default_channels[]">
							<div class="uniom-chip-list" data-role="chips"></div>
							<div class="uniom-picker-controls">
								<input type="text" id="uniom-default-channel-picker" data-role="manual-input" dir="auto" class="regular-text" placeholder="<?php esc_attr_e( '@yourchannel or channel ID', 'uniom-connect' ); ?>" />
								<button type="button" class="button" data-action="add-manual"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
								<button type="button" class="button" data-action="browse-dialogs"><?php esc_html_e( 'Browse', 'uniom-connect' ); ?></button>
							</div>
							<div class="uniom-picker-dropdown" data-role="dropdown" hidden></div>
						</div>
					</div>
				</div>
			</section>

			<?php foreach ( $groups as $group_key => $group_label ) : ?>
				<?php if ( empty( $grouped[ $group_key ] ) ) { continue; } ?>
				<section class="uniom-group-section"<?php echo 'content' === $group_key ? ' id="uniom-group-content"' : ''; ?>>
					<h2 class="uniom-group-heading"><?php echo esc_html( $group_label ); ?></h2>
					<?php if ( 'content' === $group_key ) : ?>
						<p class="uniom-group-note description"><?php esc_html_e( 'You can also send, update, or remove individual posts and products directly from their editor sidebar or list bulk actions.', 'uniom-connect' ); ?></p>
					<?php endif; ?>
					<?php foreach ( $grouped[ $group_key ] as $ev_key => $meta ) : ?>
						<?php
						$cfg              = Uniom_Connect_Settings::get_event( $ev_key );
						$customer_allowed = ! empty( $meta['customer'] );
						$context          = isset( $meta['context'] ) ? (string) $meta['context'] : 'site';
						$chips            = array_values( array_unique( array_merge( isset( $catalog[ $context ] ) ? $catalog[ $context ] : array(), $catalog['site'] ) ) );
						$ev_chat_items    = array();
						foreach ( (array) $cfg['chats'] as $cid ) {
							$ev_chat_items[] = array(
								'id'    => (string) $cid,
								'label' => Uniom_Connect_Events::chat_label( (string) $cid ),
							);
						}
						$supports_image = array_key_exists( 'send_image', $meta['defaults'] );
						$supports_sync  = array_key_exists( 'sync_edits', $meta['defaults'] );
						$ev_cid         = (int) ( $cfg['credential_id'] ?? 0 );
						$acc_id_base    = 'uniom-ev-' . sanitize_html_class( $ev_key );
						?>
						<div class="uniom-accordion" data-event-key="<?php echo esc_attr( $ev_key ); ?>">
							<div class="uniom-accordion-head">
								<label class="uniom-toggle" for="<?php echo esc_attr( $acc_id_base ); ?>-enabled">
									<input type="checkbox" id="<?php echo esc_attr( $acc_id_base ); ?>-enabled" name="events[<?php echo esc_attr( $ev_key ); ?>][enabled]" value="1" <?php checked( ! empty( $cfg['enabled'] ) ); ?> />
									<span class="uniom-toggle-slider" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: event label */ __( 'Enable %s', 'uniom-connect' ), $meta['label'] ) ); ?></span>
								</label>
								<button type="button" class="uniom-accordion-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $acc_id_base ); ?>-body">
									<span class="uniom-accordion-title"><?php echo esc_html( $meta['label'] ); ?></span>
									<?php if ( ! $customer_allowed ) : ?>
										<span class="uniom-badge is-neutral"><?php esc_html_e( 'Team only', 'uniom-connect' ); ?></span>
									<?php endif; ?>
									<span class="uniom-accordion-desc"><?php echo esc_html( $meta['description'] ); ?></span>
									<span class="uniom-chevron" aria-hidden="true"></span>
								</button>
							</div>

							<div class="uniom-accordion-body" id="<?php echo esc_attr( $acc_id_base ); ?>-body" hidden>
								<div class="uniom-two-col">
									<div class="uniom-field">
										<label for="<?php echo esc_attr( $acc_id_base ); ?>-cred"><?php esc_html_e( 'Sending account', 'uniom-connect' ); ?></label>
										<select id="<?php echo esc_attr( $acc_id_base ); ?>-cred" name="events[<?php echo esc_attr( $ev_key ); ?>][credential_id]" class="widefat uniom-event-account-select">
											<option value="0" <?php selected( $ev_cid, 0 ); ?>><?php esc_html_e( 'Default account', 'uniom-connect' ); ?></option>
											<?php foreach ( $accounts as $a ) : ?>
												<?php
												$acid  = (int) ( $a['credential_id'] ?? 0 );
												$aplat = (string) ( $a['platform'] ?? '' );
												$aname = ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $acid );
												?>
												<option value="<?php echo esc_attr( $acid ); ?>" <?php selected( $ev_cid, $acid ); ?>>
													<?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $aplat ) . ' - ' . $aname ); ?>
												</option>
											<?php endforeach; ?>
										</select>
									</div>

									<fieldset class="uniom-field uniom-fieldset-inline">
										<legend><?php esc_html_e( 'Audience', 'uniom-connect' ); ?></legend>
										<div class="uniom-radio-row">
											<label for="<?php echo esc_attr( $acc_id_base ); ?>-m-channel">
												<input type="radio" id="<?php echo esc_attr( $acc_id_base ); ?>-m-channel" name="events[<?php echo esc_attr( $ev_key ); ?>][mode]" value="channel" <?php checked( $cfg['mode'], 'channel' ); ?> />
												<span><?php esc_html_e( 'Team', 'uniom-connect' ); ?></span>
											</label>
											<label for="<?php echo esc_attr( $acc_id_base ); ?>-m-private" class="<?php echo $customer_allowed ? '' : 'is-disabled'; ?>">
												<input type="radio" id="<?php echo esc_attr( $acc_id_base ); ?>-m-private" name="events[<?php echo esc_attr( $ev_key ); ?>][mode]" value="private" <?php checked( $cfg['mode'], 'private' ); ?> <?php disabled( ! $customer_allowed ); ?> />
												<span><?php esc_html_e( 'Customer', 'uniom-connect' ); ?></span>
											</label>
											<label for="<?php echo esc_attr( $acc_id_base ); ?>-m-both" class="<?php echo $customer_allowed ? '' : 'is-disabled'; ?>">
												<input type="radio" id="<?php echo esc_attr( $acc_id_base ); ?>-m-both" name="events[<?php echo esc_attr( $ev_key ); ?>][mode]" value="both" <?php checked( $cfg['mode'], 'both' ); ?> <?php disabled( ! $customer_allowed ); ?> />
												<span><?php esc_html_e( 'Both', 'uniom-connect' ); ?></span>
											</label>
										</div>
										<?php if ( ! $customer_allowed ) : ?>
											<p class="description"><?php esc_html_e( 'Customer option is disabled for team-only events.', 'uniom-connect' ); ?></p>
										<?php endif; ?>
									</fieldset>
								</div>

								<div class="uniom-field">
									<label for="<?php echo esc_attr( $acc_id_base ); ?>-picker"><?php esc_html_e( 'Custom team chats (optional)', 'uniom-connect' ); ?></label>
									<div class="uniom-chat-picker" data-picker-id="ev-<?php echo esc_attr( $ev_key ); ?>" data-credential-id="<?php echo esc_attr( $ev_cid > 0 ? $ev_cid : $def_cid ); ?>" data-initial="<?php echo esc_attr( wp_json_encode( $ev_chat_items ) ); ?>" data-input-name="events[<?php echo esc_attr( $ev_key ); ?>][chats][]">
										<div class="uniom-chip-list" data-role="chips"></div>
										<div class="uniom-picker-controls">
											<input type="text" id="<?php echo esc_attr( $acc_id_base ); ?>-picker" data-role="manual-input" dir="auto" class="regular-text" placeholder="<?php esc_attr_e( '@channel, +989123456789, or chat ID', 'uniom-connect' ); ?>" />
											<button type="button" class="button" data-action="add-manual"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
											<button type="button" class="button" data-action="browse-dialogs"><?php esc_html_e( 'Browse', 'uniom-connect' ); ?></button>
										</div>
										<div class="uniom-picker-dropdown" data-role="dropdown" hidden></div>
									</div>
								</div>

								<!-- Template Tabs: Team / Customer -->
								<div class="uniom-tpl-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Message templates', 'uniom-connect' ); ?>">
									<button type="button" role="tab" aria-selected="true" aria-controls="<?php echo esc_attr( $acc_id_base ); ?>-tpl-team" class="uniom-tpl-tab is-active" data-tpl-target="team"><?php esc_html_e( 'Team template', 'uniom-connect' ); ?></button>
									<?php if ( $customer_allowed ) : ?>
										<button type="button" role="tab" aria-selected="false" aria-controls="<?php echo esc_attr( $acc_id_base ); ?>-tpl-customer" class="uniom-tpl-tab" data-tpl-target="customer"><?php esc_html_e( 'Customer template', 'uniom-connect' ); ?></button>
									<?php endif; ?>
								</div>

								<div class="uniom-tpl-split">
									<div class="uniom-tpl-editor">
										<div id="<?php echo esc_attr( $acc_id_base ); ?>-tpl-team" role="tabpanel" data-tpl-pane="team">
											<label for="<?php echo esc_attr( $acc_id_base ); ?>-ta-team" class="screen-reader-text"><?php esc_html_e( 'Team message template', 'uniom-connect' ); ?></label>
											<textarea id="<?php echo esc_attr( $acc_id_base ); ?>-ta-team" name="events[<?php echo esc_attr( $ev_key ); ?>][template_team]" class="widefat uniom-tpl-textarea" rows="5" dir="auto" data-preview-role="team"><?php echo esc_textarea( (string) $cfg['template_team'] ); ?></textarea>
										</div>
										<?php if ( $customer_allowed ) : ?>
											<div id="<?php echo esc_attr( $acc_id_base ); ?>-tpl-customer" role="tabpanel" data-tpl-pane="customer" hidden>
												<label for="<?php echo esc_attr( $acc_id_base ); ?>-ta-customer" class="screen-reader-text"><?php esc_html_e( 'Customer message template', 'uniom-connect' ); ?></label>
												<textarea id="<?php echo esc_attr( $acc_id_base ); ?>-ta-customer" name="events[<?php echo esc_attr( $ev_key ); ?>][template_customer]" class="widefat uniom-tpl-textarea" rows="5" dir="auto" data-preview-role="customer"><?php echo esc_textarea( (string) $cfg['template_customer'] ); ?></textarea>
											</div>
										<?php endif; ?>

										<div class="uniom-placeholder-chips" aria-label="<?php esc_attr_e( 'Insert placeholder', 'uniom-connect' ); ?>">
											<?php foreach ( $chips as $token ) : ?>
												<button type="button" class="uniom-token-chip" data-token="<?php echo esc_attr( '{' . $token . '}' ); ?>" dir="ltr">{<?php echo esc_html( $token ); ?>}</button>
											<?php endforeach; ?>
										</div>
									</div>

									<div class="uniom-tpl-preview">
										<div class="uniom-preview-head">
											<span><?php esc_html_e( 'Preview', 'uniom-connect' ); ?></span>
											<button type="button" class="button button-small" data-action="dry-run-preview" data-event="<?php echo esc_attr( $ev_key ); ?>"><?php esc_html_e( 'Dry-run preview', 'uniom-connect' ); ?></button>
										</div>
										<div class="uniom-bubble" data-role="preview-bubble" dir="auto"></div>
										<div class="uniom-preview-source description" data-role="preview-source"></div>
									</div>
								</div>

								<div class="uniom-extras-grid">
									<?php if ( $supports_image ) : ?>
										<label class="uniom-check-row" for="<?php echo esc_attr( $acc_id_base ); ?>-img">
											<input type="checkbox" id="<?php echo esc_attr( $acc_id_base ); ?>-img" name="events[<?php echo esc_attr( $ev_key ); ?>][send_image]" value="1" <?php checked( ! empty( $cfg['send_image'] ) ); ?> />
											<span><?php esc_html_e( 'Attach featured image', 'uniom-connect' ); ?></span>
										</label>
									<?php endif; ?>
									<?php if ( $supports_sync ) : ?>
										<label class="uniom-check-row" for="<?php echo esc_attr( $acc_id_base ); ?>-sync">
											<input type="checkbox" id="<?php echo esc_attr( $acc_id_base ); ?>-sync" name="events[<?php echo esc_attr( $ev_key ); ?>][sync_edits]" value="1" <?php checked( ! empty( $cfg['sync_edits'] ) ); ?> />
											<span><?php esc_html_e( 'Sync edits to channel post', 'uniom-connect' ); ?></span>
										</label>
									<?php endif; ?>
									<div class="uniom-field">
										<label for="<?php echo esc_attr( $acc_id_base ); ?>-btn-text"><?php esc_html_e( 'Inline button label (optional)', 'uniom-connect' ); ?></label>
										<input type="text" id="<?php echo esc_attr( $acc_id_base ); ?>-btn-text" name="events[<?php echo esc_attr( $ev_key ); ?>][inline_button_text]" class="widefat" dir="auto" value="<?php echo esc_attr( (string) ( $cfg['inline_button_text'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'View order', 'uniom-connect' ); ?>" />
									</div>
									<div class="uniom-field">
										<label for="<?php echo esc_attr( $acc_id_base ); ?>-btn-url"><?php esc_html_e( 'Inline button URL (optional)', 'uniom-connect' ); ?></label>
										<input type="text" id="<?php echo esc_attr( $acc_id_base ); ?>-btn-url" name="events[<?php echo esc_attr( $ev_key ); ?>][inline_button_url]" class="widefat" dir="ltr" value="<?php echo esc_attr( (string) ( $cfg['inline_button_url'] ?? '' ) ); ?>" placeholder="{order_url}" />
									</div>
								</div>
							</div>
						</div>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>

			<!-- WooCommerce Per-Status Overrides -->
			<section class="uniom-group-section">
				<h2 class="uniom-group-heading"><?php esc_html_e( 'WooCommerce per-status overrides', 'uniom-connect' ); ?></h2>
				<div class="uniom-card">
					<p class="uniom-muted-text"><?php esc_html_e( 'Optionally override the audience or templates for specific order statuses. Leave templates blank to use the default Order status changed templates.', 'uniom-connect' ); ?></p>
					<?php foreach ( $statuses as $slug => $label ) : ?>
						<?php
						$ov     = isset( $overrides[ $slug ] ) && is_array( $overrides[ $slug ] ) ? $overrides[ $slug ] : array();
						$ov_id  = 'uniom-ov-' . sanitize_html_class( $slug );
						$ov_mod = isset( $ov['mode'] ) ? (string) $ov['mode'] : 'default';
						?>
						<div class="uniom-accordion uniom-accordion-compact">
							<div class="uniom-accordion-head">
								<label class="uniom-toggle" for="<?php echo esc_attr( $ov_id ); ?>-en">
									<input type="checkbox" id="<?php echo esc_attr( $ov_id ); ?>-en" name="order_status_overrides[<?php echo esc_attr( $slug ); ?>][enabled]" value="1" <?php checked( ! empty( $ov['enabled'] ) ); ?> />
									<span class="uniom-toggle-slider" aria-hidden="true"></span>
									<span class="screen-reader-text"><?php echo esc_html( $label ); ?></span>
								</label>
								<button type="button" class="uniom-accordion-toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $ov_id ); ?>-body">
									<span class="uniom-accordion-title"><?php echo esc_html( $label ); ?></span>
									<code dir="ltr" class="uniom-status-slug"><?php echo esc_html( $slug ); ?></code>
									<span class="uniom-chevron" aria-hidden="true"></span>
								</button>
							</div>
							<div class="uniom-accordion-body" id="<?php echo esc_attr( $ov_id ); ?>-body" hidden>
								<div class="uniom-field">
									<label for="<?php echo esc_attr( $ov_id ); ?>-mode"><?php esc_html_e( 'Audience override', 'uniom-connect' ); ?></label>
									<select id="<?php echo esc_attr( $ov_id ); ?>-mode" name="order_status_overrides[<?php echo esc_attr( $slug ); ?>][mode]">
										<option value="default" <?php selected( $ov_mod, 'default' ); ?>><?php esc_html_e( 'Use event default', 'uniom-connect' ); ?></option>
										<option value="off" <?php selected( $ov_mod, 'off' ); ?>><?php esc_html_e( 'Do not send for this status', 'uniom-connect' ); ?></option>
										<option value="channel" <?php selected( $ov_mod, 'channel' ); ?>><?php esc_html_e( 'Team only', 'uniom-connect' ); ?></option>
										<option value="private" <?php selected( $ov_mod, 'private' ); ?>><?php esc_html_e( 'Customer only', 'uniom-connect' ); ?></option>
										<option value="both" <?php selected( $ov_mod, 'both' ); ?>><?php esc_html_e( 'Both', 'uniom-connect' ); ?></option>
									</select>
								</div>
								<div class="uniom-two-col">
									<div class="uniom-field">
										<label for="<?php echo esc_attr( $ov_id ); ?>-team"><?php esc_html_e( 'Team template override', 'uniom-connect' ); ?></label>
										<textarea id="<?php echo esc_attr( $ov_id ); ?>-team" name="order_status_overrides[<?php echo esc_attr( $slug ); ?>][template_team]" class="widefat" rows="3" dir="auto"><?php echo esc_textarea( isset( $ov['template_team'] ) ? (string) $ov['template_team'] : '' ); ?></textarea>
									</div>
									<div class="uniom-field">
										<label for="<?php echo esc_attr( $ov_id ); ?>-cust"><?php esc_html_e( 'Customer template override', 'uniom-connect' ); ?></label>
										<textarea id="<?php echo esc_attr( $ov_id ); ?>-cust" name="order_status_overrides[<?php echo esc_attr( $slug ); ?>][template_customer]" class="widefat" rows="3" dir="auto"><?php echo esc_textarea( isset( $ov['template_customer'] ) ? (string) $ov['template_customer'] : '' ); ?></textarea>
									</div>
								</div>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<div class="uniom-sticky-save">
				<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save notifications', 'uniom-connect' ); ?></button>
			</div>
		</form>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Tab: Logs.
	 * ------------------------------------------------------------------- */

	private static function render_logs() {
		$schema   = Uniom_Connect_Settings::event_schema();
		$accounts = Uniom_Connect_Settings::get_accounts();
		?>
		<div class="uniom-card uniom-logs-toolbar">
			<div class="uniom-logs-filters">
				<div class="uniom-filter-item">
					<label for="uniom-log-status"><?php esc_html_e( 'Status', 'uniom-connect' ); ?></label>
					<select id="uniom-log-status">
						<option value="all"><?php esc_html_e( 'All', 'uniom-connect' ); ?></option>
						<option value="sent"><?php esc_html_e( 'Sent', 'uniom-connect' ); ?></option>
						<option value="delivered"><?php esc_html_e( 'Delivered', 'uniom-connect' ); ?></option>
						<option value="read"><?php esc_html_e( 'Read', 'uniom-connect' ); ?></option>
						<option value="failed"><?php esc_html_e( 'Failed', 'uniom-connect' ); ?></option>
						<option value="uncertain"><?php esc_html_e( 'Uncertain', 'uniom-connect' ); ?></option>
						<option value="retrying"><?php esc_html_e( 'Retrying', 'uniom-connect' ); ?></option>
						<option value="queued"><?php esc_html_e( 'Queued', 'uniom-connect' ); ?></option>
					</select>
				</div>
				<div class="uniom-filter-item">
					<label for="uniom-log-event"><?php esc_html_e( 'Event', 'uniom-connect' ); ?></label>
					<select id="uniom-log-event">
						<option value="all"><?php esc_html_e( 'All events', 'uniom-connect' ); ?></option>
						<?php foreach ( $schema as $ek => $em ) : ?>
							<option value="<?php echo esc_attr( $ek ); ?>"><?php echo esc_html( $em['label'] ); ?></option>
						<?php endforeach; ?>
						<option value="test_message"><?php esc_html_e( 'Test message', 'uniom-connect' ); ?></option>
					</select>
				</div>
				<div class="uniom-filter-item">
					<label for="uniom-log-account"><?php esc_html_e( 'Account', 'uniom-connect' ); ?></label>
					<select id="uniom-log-account">
						<option value="0"><?php esc_html_e( 'All accounts', 'uniom-connect' ); ?></option>
						<?php foreach ( $accounts as $a ) : ?>
							<?php
							$acid  = (int) ( $a['credential_id'] ?? 0 );
							$aplat = (string) ( $a['platform'] ?? '' );
							$aname = ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $acid );
							?>
							<option value="<?php echo esc_attr( $acid ); ?>"><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $aplat ) . ' - ' . $aname ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="uniom-filter-item uniom-filter-search">
					<label for="uniom-log-search"><?php esc_html_e( 'Search', 'uniom-connect' ); ?></label>
					<input type="search" id="uniom-log-search" dir="auto" placeholder="<?php esc_attr_e( 'Message, chat, or error…', 'uniom-connect' ); ?>" />
				</div>
				<div class="uniom-filter-actions">
					<button type="button" class="button" id="uniom-logs-apply"><?php esc_html_e( 'Filter', 'uniom-connect' ); ?></button>
				</div>
			</div>

			<div class="uniom-logs-bulk-actions">
				<button type="button" class="button" id="uniom-logs-refresh-states"><?php esc_html_e( 'Refresh delivery states', 'uniom-connect' ); ?></button>
				<span class="uniom-inline-confirm-wrap">
					<button type="button" class="button" id="uniom-logs-clear-trigger"><?php esc_html_e( 'Clear old logs', 'uniom-connect' ); ?></button>
					<span class="uniom-inline-confirm" id="uniom-logs-clear-confirm" hidden>
						<span><?php esc_html_e( 'Delete logs older than 30 days?', 'uniom-connect' ); ?></span>
						<button type="button" class="button button-link-delete" id="uniom-logs-clear-yes"><?php esc_html_e( 'Delete', 'uniom-connect' ); ?></button>
						<button type="button" class="button-link" id="uniom-logs-clear-no"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
					</span>
				</span>
			</div>
			<div class="uniom-inline-msg" id="uniom-logs-msg" role="status" hidden></div>
		</div>

		<div class="uniom-table-scroll">
			<table class="wp-list-table widefat fixed striped uniom-logs-table">
				<thead>
					<tr>
						<th scope="col" class="col-time"><?php esc_html_e( 'Time', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-event"><?php esc_html_e( 'Event', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-status"><?php esc_html_e( 'Status', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-account"><?php esc_html_e( 'Account', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-recipient"><?php esc_html_e( 'Recipient', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-message"><?php esc_html_e( 'Message', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-error"><?php esc_html_e( 'Error', 'uniom-connect' ); ?></th>
						<th scope="col" class="col-actions"><?php esc_html_e( 'Actions', 'uniom-connect' ); ?></th>
					</tr>
				</thead>
				<tbody id="uniom-logs-tbody">
					<tr>
						<td colspan="8" class="uniom-muted-text"><?php esc_html_e( 'Loading logs…', 'uniom-connect' ); ?></td>
					</tr>
				</tbody>
			</table>
		</div>

		<div class="tablenav bottom uniom-pagination-bar">
			<span class="displaying-num" id="uniom-logs-total"></span>
			<div class="tablenav-pages" dir="ltr">
				<button type="button" class="button" data-log-page="first" aria-label="<?php esc_attr_e( 'First page', 'uniom-connect' ); ?>">&laquo;</button>
				<button type="button" class="button" data-log-page="prev" aria-label="<?php esc_attr_e( 'Previous page', 'uniom-connect' ); ?>">&lsaquo;</button>
				<span class="paging-input" id="uniom-logs-page-info"></span>
				<button type="button" class="button" data-log-page="next" aria-label="<?php esc_attr_e( 'Next page', 'uniom-connect' ); ?>">&rsaquo;</button>
				<button type="button" class="button" data-log-page="last" aria-label="<?php esc_attr_e( 'Last page', 'uniom-connect' ); ?>">&raquo;</button>
			</div>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Tab: Settings.
	 * ------------------------------------------------------------------- */

	private static function render_settings() {
		$gw             = (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
		$api_base       = (string) Uniom_Connect_Settings::get( 'api_base', Uniom_Connect_Settings::GATEWAY_IRAN );
		$customer_mode  = (string) Uniom_Connect_Settings::get( 'customer_mode', 'optin' );
		$checkout_field = (bool) Uniom_Connect_Settings::get( 'checkout_field', true );
		$optin_default  = (bool) Uniom_Connect_Settings::get( 'checkout_optin_default', true );
		$checkout_label = (string) Uniom_Connect_Settings::get( 'checkout_field_label', __( 'Send order updates to my messenger', 'uniom-connect' ) );
		$inbox_enabled  = (bool) Uniom_Connect_Settings::get( 'inbox_enabled', true );
		$inbox_mode     = (string) Uniom_Connect_Settings::get( 'inbox_mode', 'poll' );
		$webhook_url    = Uniom_Connect_Inbox::webhook_url();
		$widget_enabled = (bool) Uniom_Connect_Settings::get( 'widget_enabled', false );
		$widget_pos     = (string) Uniom_Connect_Settings::get( 'widget_position', 'end' );
		$widget_color   = (string) Uniom_Connect_Settings::get( 'widget_color', '#297AFC' );
		$widget_greet   = (string) Uniom_Connect_Settings::get( 'widget_greeting', __( 'Need help? Message us on:', 'uniom-connect' ) );
		$widget_ch      = (array) Uniom_Connect_Settings::get( 'widget_channels', array() );
		$parse_mode     = (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' );
		$disable_prev   = (bool) Uniom_Connect_Settings::get( 'disable_preview', true );
		$queue_enabled  = (bool) Uniom_Connect_Settings::get( 'queue_enabled', true );
		$log_days       = (int) Uniom_Connect_Settings::get( 'log_retention_days', 30 );
		$inbox_days     = (int) Uniom_Connect_Settings::get( 'inbox_retention_days', 60 );
		$del_uninstall  = (bool) Uniom_Connect_Settings::get( 'delete_data_on_uninstall', false );
		$platforms_opt  = array( 'eitaa', 'bale', 'soroushplus', 'rubika', 'telegram', 'whatsapp', 'instagram', 'basalam', 'virasty' );
		?>
		<form method="post" action="" id="uniom-settings-form">
			<?php wp_nonce_field( 'uniom_admin', 'uniom_nonce' ); ?>
			<input type="hidden" name="uniom_action" value="save_settings" />

			<!-- Connection & Gateway -->
			<section class="uniom-card">
				<h2><?php esc_html_e( 'Connection & Gateway', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Gateway server', 'uniom-connect' ); ?></th>
						<td>
							<fieldset class="uniom-radio-stack">
								<legend class="screen-reader-text"><?php esc_html_e( 'Gateway server', 'uniom-connect' ); ?></legend>
								<label for="uniom-set-gw-iran">
									<input type="radio" id="uniom-set-gw-iran" name="api_gateway" value="iran" <?php checked( $gw, 'iran' ); ?> />
									<?php esc_html_e( 'Iran', 'uniom-connect' ); ?> <code dir="ltr">https://api.uniom.ir</code>
								</label>
								<label for="uniom-set-gw-intl">
									<input type="radio" id="uniom-set-gw-intl" name="api_gateway" value="intl" <?php checked( $gw, 'intl' ); ?> />
									<?php esc_html_e( 'International', 'uniom-connect' ); ?> <code dir="ltr">https://api.uniomi.ir</code>
								</label>
								<label for="uniom-set-gw-custom">
									<input type="radio" id="uniom-set-gw-custom" name="api_gateway" value="custom" <?php checked( $gw, 'custom' ); ?> />
									<?php esc_html_e( 'Custom HTTPS gateway', 'uniom-connect' ); ?>
								</label>
							</fieldset>
							<div id="uniom-set-custom-url-wrap" class="uniom-sub-field" <?php echo 'custom' !== $gw ? 'hidden' : ''; ?>>
								<label for="uniom-set-api-base" class="screen-reader-text"><?php esc_html_e( 'Custom HTTPS URL', 'uniom-connect' ); ?></label>
								<input type="url" id="uniom-set-api-base" name="api_base" class="regular-text" dir="ltr" value="<?php echo esc_attr( 'custom' === $gw ? $api_base : '' ); ?>" placeholder="https://api.example.com" />
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Active endpoint', 'uniom-connect' ); ?></th>
						<td>
							<code dir="ltr"><?php echo esc_html( Uniom_Connect_Settings::api_base() ); ?></code>
							<button type="button" class="button button-small uniom-inline-btn" id="uniom-health-check-btn"><?php esc_html_e( 'Check connection', 'uniom-connect' ); ?></button>
							<span class="uniom-inline-msg" id="uniom-health-msg" role="status" hidden></span>
						</td>
					</tr>
				</table>
			</section>

			<!-- Customer Privacy & Opt-In -->
			<section class="uniom-card">
				<h2><?php esc_html_e( 'Customer Privacy & Opt-In', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="uniom-customer-mode"><?php esc_html_e( 'Customer notifications', 'uniom-connect' ); ?></label></th>
						<td>
							<select id="uniom-customer-mode" name="customer_mode">
								<option value="optin" <?php selected( $customer_mode, 'optin' ); ?>><?php esc_html_e( 'Opt-in only (recommended)', 'uniom-connect' ); ?></option>
								<option value="direct" <?php selected( $customer_mode, 'direct' ); ?>><?php esc_html_e( 'Send to all customers with a phone number', 'uniom-connect' ); ?></option>
								<option value="off" <?php selected( $customer_mode, 'off' ); ?>><?php esc_html_e( 'Disabled (team notifications only)', 'uniom-connect' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Users can always opt out from their WordPress profile page.', 'uniom-connect' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout opt-in checkbox', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-checkout-field">
								<input type="checkbox" id="uniom-checkout-field" name="checkout_field" value="1" <?php checked( $checkout_field ); ?> />
								<span><?php esc_html_e( 'Show opt-in checkbox on classic and Block Checkout', 'uniom-connect' ); ?></span>
							</label>
							<label class="uniom-check-row uniom-sub-field" for="uniom-checkout-default">
								<input type="checkbox" id="uniom-checkout-default" name="checkout_optin_default" value="1" <?php checked( $optin_default ); ?> />
								<span><?php esc_html_e( 'Checked by default (classic checkout)', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-checkout-label"><?php esc_html_e( 'Checkbox label', 'uniom-connect' ); ?></label></th>
						<td>
							<input type="text" id="uniom-checkout-label" name="checkout_field_label" class="regular-text" dir="auto" value="<?php echo esc_attr( $checkout_label ); ?>" />
						</td>
					</tr>
				</table>
			</section>

			<!-- Inbox Mode -->
			<section class="uniom-card">
				<h2><?php esc_html_e( 'Inbox & Incoming Messages', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable inbox', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-inbox-enabled">
								<input type="checkbox" id="uniom-inbox-enabled" name="inbox_enabled" value="1" <?php checked( $inbox_enabled ); ?> />
								<span><?php esc_html_e( 'Collect incoming messages for live replies', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Receive mode', 'uniom-connect' ); ?></th>
						<td>
							<div class="uniom-webhook-box">
								<span id="uniom-webhook-badge" class="uniom-badge <?php echo 'webhook' === $inbox_mode ? 'is-ok' : 'is-neutral'; ?>">
									<?php echo 'webhook' === $inbox_mode ? esc_html__( 'Webhook active', 'uniom-connect' ) : esc_html__( 'Polling active (1 min)', 'uniom-connect' ); ?>
								</span>
								<button type="button" class="button" id="uniom-webhook-toggle-btn" data-mode="<?php echo esc_attr( $inbox_mode ); ?>">
									<?php echo 'webhook' === $inbox_mode ? esc_html__( 'Switch to polling', 'uniom-connect' ) : esc_html__( 'Switch to webhook', 'uniom-connect' ); ?>
								</button>
							</div>
							<div class="uniom-copy-row uniom-sub-field">
								<label for="uniom-webhook-url" class="screen-reader-text"><?php esc_html_e( 'Webhook URL', 'uniom-connect' ); ?></label>
								<input type="text" id="uniom-webhook-url" class="regular-text" dir="ltr" readonly value="<?php echo esc_attr( $webhook_url ); ?>" />
								<button type="button" class="button" id="uniom-webhook-copy-btn"><?php esc_html_e( 'Copy URL', 'uniom-connect' ); ?></button>
							</div>
							<p class="description"><?php esc_html_e( 'Webhook delivers replies instantly and requires a publicly accessible HTTPS site.', 'uniom-connect' ); ?></p>
							<div class="uniom-inline-msg" id="uniom-webhook-msg" role="status" hidden></div>
						</td>
					</tr>
				</table>
			</section>

			<!-- Storefront Floating Widget -->
			<section class="uniom-card">
				<h2><?php esc_html_e( 'Storefront Floating Widget', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable widget', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-widget-enabled">
								<input type="checkbox" id="uniom-widget-enabled" name="widget_enabled" value="1" <?php checked( $widget_enabled ); ?> />
								<span><?php esc_html_e( 'Show a floating messenger button on the storefront', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-widget-pos"><?php esc_html_e( 'Position', 'uniom-connect' ); ?></label></th>
						<td>
							<select id="uniom-widget-pos" name="widget_position">
								<option value="end" <?php selected( $widget_pos, 'end' ); ?>><?php esc_html_e( 'Bottom end (right in LTR, left in RTL)', 'uniom-connect' ); ?></option>
								<option value="start" <?php selected( $widget_pos, 'start' ); ?>><?php esc_html_e( 'Bottom start (left in LTR, right in RTL)', 'uniom-connect' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-widget-color"><?php esc_html_e( 'Accent color', 'uniom-connect' ); ?></label></th>
						<td>
							<input type="color" id="uniom-widget-color" name="widget_color" value="<?php echo esc_attr( $widget_color ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-widget-greeting"><?php esc_html_e( 'Greeting text', 'uniom-connect' ); ?></label></th>
						<td>
							<input type="text" id="uniom-widget-greeting" name="widget_greeting" class="regular-text" dir="auto" value="<?php echo esc_attr( $widget_greet ); ?>" />
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Messenger links', 'uniom-connect' ); ?></th>
						<td>
							<div id="uniom-widget-channels" class="uniom-widget-rows">
								<?php foreach ( $widget_ch as $idx => $ch ) : ?>
									<div class="uniom-widget-row">
										<label class="screen-reader-text" for="uniom-wc-plat-<?php echo (int) $idx; ?>"><?php esc_html_e( 'Platform', 'uniom-connect' ); ?></label>
										<select id="uniom-wc-plat-<?php echo (int) $idx; ?>" name="widget_channels[<?php echo (int) $idx; ?>][platform]">
											<?php foreach ( $platforms_opt as $ps ) : ?>
												<option value="<?php echo esc_attr( $ps ); ?>" <?php selected( isset( $ch['platform'] ) ? $ch['platform'] : 'eitaa', $ps ); ?>><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $ps ) ); ?></option>
											<?php endforeach; ?>
										</select>
										<label class="screen-reader-text" for="uniom-wc-lbl-<?php echo (int) $idx; ?>"><?php esc_html_e( 'Label', 'uniom-connect' ); ?></label>
										<input type="text" id="uniom-wc-lbl-<?php echo (int) $idx; ?>" name="widget_channels[<?php echo (int) $idx; ?>][label]" dir="auto" value="<?php echo esc_attr( isset( $ch['label'] ) ? $ch['label'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Label (e.g. Support)', 'uniom-connect' ); ?>" />
										<label class="screen-reader-text" for="uniom-wc-url-<?php echo (int) $idx; ?>"><?php esc_html_e( 'Link URL', 'uniom-connect' ); ?></label>
										<input type="url" id="uniom-wc-url-<?php echo (int) $idx; ?>" name="widget_channels[<?php echo (int) $idx; ?>][url]" dir="ltr" value="<?php echo esc_attr( isset( $ch['url'] ) ? $ch['url'] : '' ); ?>" placeholder="https://eitaa.com/yourshop" />
										<button type="button" class="button uniom-remove-widget-row"><?php esc_html_e( 'Remove', 'uniom-connect' ); ?></button>
									</div>
								<?php endforeach; ?>
							</div>
							<button type="button" class="button" id="uniom-add-widget-row"><?php esc_html_e( 'Add messenger link', 'uniom-connect' ); ?></button>
						</td>
					</tr>
				</table>
			</section>

			<!-- Formatting, Queue & Retention -->
			<section class="uniom-card">
				<h2><?php esc_html_e( 'Formatting, Queue & Retention', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="uniom-parse-mode"><?php esc_html_e( 'Message format', 'uniom-connect' ); ?></label></th>
						<td>
							<select id="uniom-parse-mode" name="parse_mode">
								<option value="HTML" <?php selected( $parse_mode, 'HTML' ); ?>><?php esc_html_e( 'HTML formatting', 'uniom-connect' ); ?></option>
								<option value="" <?php selected( $parse_mode, '' ); ?>><?php esc_html_e( 'Plain text', 'uniom-connect' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Link previews', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-disable-preview">
								<input type="checkbox" id="uniom-disable-preview" name="disable_preview" value="1" <?php checked( $disable_prev ); ?> />
								<span><?php esc_html_e( 'Disable link previews in outgoing messages', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Background queue', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-queue-enabled">
								<input type="checkbox" id="uniom-queue-enabled" name="queue_enabled" value="1" <?php checked( $queue_enabled ); ?> />
								<span><?php esc_html_e( 'Send notifications asynchronously via the retry queue (recommended)', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Date calendar', 'uniom-connect' ); ?></th>
						<td>
							<p class="description">
								<?php
								echo Uniom_Connect_Jalali::is_persian()
									? esc_html__( 'Active: Jalali (Solar Hijri) with Persian digits, matched to your WordPress locale.', 'uniom-connect' )
									: esc_html__( 'Active: Gregorian, matched to your WordPress locale.', 'uniom-connect' );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-log-days"><?php esc_html_e( 'Log retention (days)', 'uniom-connect' ); ?></label></th>
						<td>
							<input type="number" id="uniom-log-days" name="log_retention_days" min="1" max="365" value="<?php echo esc_attr( $log_days ); ?>" class="small-text" dir="ltr" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="uniom-inbox-days"><?php esc_html_e( 'Inbox retention (days)', 'uniom-connect' ); ?></label></th>
						<td>
							<input type="number" id="uniom-inbox-days" name="inbox_retention_days" min="7" max="365" value="<?php echo esc_attr( $inbox_days ); ?>" class="small-text" dir="ltr" />
						</td>
					</tr>
				</table>
			</section>

			<!-- Danger Zone -->
			<section class="uniom-card uniom-danger-card">
				<h2><?php esc_html_e( 'Danger Zone', 'uniom-connect' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Uninstall cleanup', 'uniom-connect' ); ?></th>
						<td>
							<label class="uniom-check-row" for="uniom-del-uninstall">
								<input type="checkbox" id="uniom-del-uninstall" name="delete_data_on_uninstall" value="1" <?php checked( $del_uninstall ); ?> />
								<span><?php esc_html_e( 'Delete all Uniom Connect settings, logs, and inbox data when uninstalling the plugin', 'uniom-connect' ); ?></span>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Disconnect', 'uniom-connect' ); ?></th>
						<td>
							<p class="description"><?php esc_html_e( 'Removes all stored tokens and account bindings from this WordPress site. Does not delete your Uniom account.', 'uniom-connect' ); ?></p>
							<div class="uniom-inline-confirm-wrap uniom-sub-field">
								<button type="button" class="button uniom-btn-danger" id="uniom-disconnect-trigger"><?php esc_html_e( 'Disconnect Uniom', 'uniom-connect' ); ?></button>
								<span class="uniom-inline-confirm" id="uniom-disconnect-confirm" hidden>
									<span><?php esc_html_e( 'Disconnect and wipe stored keys?', 'uniom-connect' ); ?></span>
									<button type="button" class="button button-link-delete" id="uniom-disconnect-yes"><?php esc_html_e( 'Yes, disconnect', 'uniom-connect' ); ?></button>
									<button type="button" class="button-link" id="uniom-disconnect-no"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
								</span>
							</div>
							<div class="uniom-inline-msg" id="uniom-disconnect-msg" role="status" hidden></div>
						</td>
					</tr>
				</table>
			</section>

			<div class="uniom-form-submit">
				<button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save settings', 'uniom-connect' ); ?></button>
			</div>
		</form>

		<script type="text/template" id="uniom-widget-row-tpl">
			<div class="uniom-widget-row">
				<select name="widget_channels[__IDX__][platform]">
					<?php foreach ( $platforms_opt as $ps ) : ?>
						<option value="<?php echo esc_attr( $ps ); ?>"><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $ps ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="widget_channels[__IDX__][label]" dir="auto" value="" placeholder="<?php esc_attr_e( 'Label (e.g. Support)', 'uniom-connect' ); ?>" />
				<input type="url" name="widget_channels[__IDX__][url]" dir="ltr" value="" placeholder="https://eitaa.com/yourshop" />
				<button type="button" class="button uniom-remove-widget-row"><?php esc_html_e( 'Remove', 'uniom-connect' ); ?></button>
			</div>
		</script>
		<?php
	}
}
