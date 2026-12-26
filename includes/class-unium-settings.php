<?php
/**
 * Settings container: option storage, secret encryption, event schema with
 * delivery modes (off / channel / private / both).
 *
 * Secrets (PAT + API key) are encrypted at rest with AES-256-GCM using a
 * key derived from the WP auth salt — never stored or echoed in plaintext.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Settings {

	/** Option name for everything except secrets. */
	const OPTION = 'unium_connect_settings';

	/** Option name for the encrypted secrets bundle. */
	const SECRET_OPTION = 'unium_connect_secrets';

	/**
	 * Singleton.
	 *
	 * @var Uniom_Connect_Settings
	 */
	private static $instance = null;

	/** @var array */
	private $settings = null;

	/** @var array */
	private $secrets = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings = get_option( self::OPTION, null );
		if ( ! is_array( $this->settings ) ) {
			$this->settings = self::defaults();
		}
		$this->secrets = get_option( self::SECRET_OPTION, array() );
		if ( ! is_array( $this->secrets ) ) {
			$this->secrets = array();
		}
	}

	/* ---------------------------------------------------------------------
	 * Defaults + schema.
	 * ------------------------------------------------------------------- */

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = array(
			// Connection.
			'api_base'            => 'https://api.uniom.ir',
			'connected_at'        => '',
			'account_phone'       => '',
			'account_user_id'     => 0,
			'pat_id'              => 0,
			'pat_expires_at'      => '',
			'credential_id'       => 0,
			'credential_platform' => '',
			'credential_phone'    => '',
			'api_key_id'          => 0,
			'bot_identity'        => '', // getMe first_name, cached for the UI.
			'bot_identity_id'     => 0,
			'accounts'            => array(), // Linked accounts keyed by credential id (no secrets).

			// Targets.
			'admin_chats'         => array(), // numeric chat ids for channel/group/private.
			'default_channel'     => '',      // chat id used for content announcements.

			// Behaviour.
			'customer_mode'       => 'optin', // direct|optin|off — how customer DMs are sent.
			'checkout_field'      => true,    // show the messenger opt-in field at checkout.
			'checkout_platform'   => '',      // label shown in the opt-in field (e.g. ایتا).
			'parse_mode'          => 'HTML',
			'disable_preview'     => true,
			'queue_enabled'       => true,
			'inbox_enabled'       => true,
			'inbox_mode'          => 'poll',  // poll|webhook.
			'inbox_self_updates'  => true,    // include messages sent from the account's other devices.
			'inbox_show_account'  => true,    // show platform + account line under conversations.
			'inbox_media_enabled' => true,    // inbox media module (attachments, voice, players).
			'inbox_media_autodownload' => 'images', // images|all|none — gate used by the media module.
			'composer_send_key'   => 'enter',  // enter|ctrl-enter — Enter sends, or Ctrl/⌘+Enter.
			'quick_replies'       => '',      // one canned reply per line (see quick_replies()).
			'webhook_secret'      => '',
			'send_on_error'       => false,   // when true, critical errors notify admins.
			'delete_data_on_uninstall' => false, // wipe tables/options when the plugin is deleted.

			// Events (see event_schema()).
			'events'              => array(),
		);

		foreach ( self::event_schema() as $key => $schema ) {
			$defaults['events'][ $key ]            = $schema['defaults'];
			$defaults['events'][ $key ]['account'] = 0; // 0 = inherit the default sender.
		}

		return $defaults;
	}

	/**
	 * Canned replies shown above the Inbox composer.
	 *
	 * @return string[]
	 */
	public static function quick_replies() {
		return self::normalize_quick_replies( (string) self::get( 'quick_replies', '' ) );
	}

	/**
	 * Split and cap a raw quick-replies textarea value (one reply per line).
	 * The caps keep the chip row from ever overflowing the layout:
	 * at most 8 replies, 60 characters each, 400 characters in total.
	 *
	 * @param string $raw Raw textarea value.
	 * @return string[]
	 */
	public static function normalize_quick_replies( $raw ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $raw );
		$clean = array();
		$total = 0;
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$line = trim( sanitize_text_field( $line ) );
			if ( '' === $line ) {
				continue;
			}
			$line = mb_substr( $line, 0, 60 );
			if ( count( $clean ) >= 8 || $total + mb_strlen( $line ) > 400 ) {
				break;
			}
			$clean[] = $line;
			$total  += mb_strlen( $line );
		}
		return $clean;
	}

	/**
	 * Event registry. Every event supports:
	 *  - enabled: master toggle
	 *  - mode:    delivery mode — off|channel|private|both
	 *  - chats:   channel/group targets (subset of admin_chats or any chat id)
	 *  - template: message template with {placeholders}
	 *  - account: optional sender credential id (0 = inherit the default sender)
	 *
	 * @return array
	 */
	public static function event_schema() {
		$events = array(
			'order_new'          => array(
				'label'       => __( 'New order', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'Fires the moment an order is created (checkout, admin, REST).', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'  => true,
					// Team-only by default: the customer gets the payment receipt
					// (customer_invoice) instead of a duplicate "new order" DM.
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "🛒 New order #{order_id}\n👤 {customer_name}\n📞 {customer_phone}\n💳 {payment_method}\n🧾 Total: {order_total}\n{order_items}\n{order_admin_url}", 'uniom-connect' ),
				),
			),
			'order_status'       => array(
				'label'       => __( 'Order status changed', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'Any status transition (processing, completed, cancelled …).', 'uniom-connect' ),
				'customer'    => true,
				'dual'        => true,
				'defaults'    => array(
					'enabled'           => true,
					'mode'              => 'both',
					'chats'             => array(),
					// Team copy carries the order edit link.
					'template'          => __( "📦 Order #{order_id} → {order_status}\n👤 {customer_name}\n{order_admin_url}", 'uniom-connect' ),
					'team_enabled'      => true,
					'customer_enabled'  => true,
					// Customer copy: no admin link, only the statuses the shop picks.
					'customer_statuses' => array( 'completed', 'cancelled', 'refunded' ),
					'customer_template' => __( "📦 سفارش #{order_id} {status_message}\nبا تشکر، {site_name}", 'uniom-connect' ),
				),
			),
			'customer_invoice'   => array(
				'label'       => __( 'Customer invoice / receipt', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'A clean receipt note sent to the customer when payment completes.', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'  => true,
					'mode'     => 'private',
					'chats'    => array(),
					'template' => __( "🧾 رسید پرداخت — سفارش #{order_id}\n{order_items}\n💰 مبلغ پرداخت‌شده: {order_total}\n\nپرداخت شما انجام شد و سفارش شما ثبت شد.\nبا تشکر، {site_name}", 'uniom-connect' ),
				),
			),
			'order_note'         => array(
				'label'       => __( 'Order note added', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'Admin/staff notes on an order.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => false,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "📝 Note on order #{order_id}\n{note_text}\n— {note_author}", 'uniom-connect' ),
				),
			),
			'low_stock'          => array(
				'label'       => __( 'Low stock', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'Product stock fell below its threshold.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => true,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "⚠️ Low stock: {product_name}\nRemaining: {stock_quantity}", 'uniom-connect' ),
				),
			),
			'out_of_stock'       => array(
				'label'       => __( 'Out of stock', 'uniom-connect' ),
				'group'       => 'woo',
				'description' => __( 'Product went out of stock.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => true,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "❌ OUT OF STOCK: {product_name}\n{admin_url}", 'uniom-connect' ),
				),
			),
			'post_published'     => array(
				'label'       => __( 'Post published → channel', 'uniom-connect' ),
				'group'       => 'content',
				'description' => __( 'Announce new content in your channel; edits are synced automatically.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => true,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "✨ {post_title}\n\n{post_excerpt}\n\n🔗 {post_url}", 'uniom-connect' ),
				),
			),
			'product_published'  => array(
				'label'       => __( 'Product published → channel', 'uniom-connect' ),
				'group'       => 'content',
				'description' => __( 'Announce new products; price edits keep the channel post in sync.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => false,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "🏷️ New product: {product_name}\n💰 {product_price}\n\n{product_url}", 'uniom-connect' ),
				),
			),
			'user_register'      => array(
				'label'       => __( 'New user registered', 'uniom-connect' ),
				'group'       => 'users',
				'description' => __( 'A new customer account was created.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => false,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "👤 New user: {user_name} ({user_email})\nRole: {user_role}", 'uniom-connect' ),
				),
			),
			'failed_login'       => array(
				'label'       => __( 'Failed login attempts', 'uniom-connect' ),
				'group'       => 'users',
				'description' => __( 'Security alert for repeated failed logins.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'  => false,
					'mode'     => 'channel',
					'chats'    => array(),
					'template' => __( "🔐 Failed login: {user_name}\nIP: {user_ip} — {site_name}", 'uniom-connect' ),
				),
			),
		);

		return apply_filters( 'uniom_connect_event_schema', $events );
	}

	/* ---------------------------------------------------------------------
	 * Accessors.
	 * ------------------------------------------------------------------- */

	/**
	 * Get a setting by key (dot-notation into events supported).
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = false ) {
		$settings = self::instance()->settings;

		if ( strpos( $key, 'events.' ) === 0 ) {
			$parts = explode( '.', $key );
			$value = $settings;
			foreach ( $parts as $part ) {
				if ( is_array( $value ) && array_key_exists( $part, $value ) ) {
					$value = $value[ $part ];
				} else {
					return $default;
				}
			}
			return $value;
		}

		if ( array_key_exists( $key, $settings ) ) {
			return $settings[ $key ];
		}
		return $default;
	}

	/**
	 * Full settings array (secrets never included).
	 *
	 * @return array
	 */
	public static function all() {
		return self::instance()->settings;
	}

	/**
	 * Update one or many settings.
	 *
	 * @param string|array $keyOrArray Key or key=>value map.
	 * @param mixed        $value      Value when $keyOrArray is a key.
	 */
	public static function set( $keyOrArray, $value = null ) {
		$settings = self::instance()->settings;

		if ( is_array( $keyOrArray ) ) {
			$settings = self::merge_recursive( $settings, $keyOrArray );
		} else {
			$settings[ $keyOrArray ] = $value;
		}

		self::instance()->settings = $settings;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * Event config (merged with defaults).
	 *
	 * @param string $event Event key.
	 * @return array
	 */
	public static function get_event( $event ) {
		$schema = self::event_schema();
		if ( ! isset( $schema[ $event ] ) ) {
			return array();
		}
		$stored = self::get( 'events' );
		$config = isset( $stored[ $event ] ) && is_array( $stored[ $event ] ) ? $stored[ $event ] : array();
		$config = wp_parse_args( $config, $schema[ $event ]['defaults'] );
		$config['account'] = isset( $config['account'] ) ? max( 0, (int) $config['account'] ) : 0;

		// Dual-template events derive their mode from the two leg toggles, so an
		// older stored mode never contradicts the customer/team switches.
		if ( ! empty( $schema[ $event ]['dual'] ) ) {
			$team = ! empty( $config['team_enabled'] );
			$cust = ! empty( $config['customer_enabled'] );
			$config['mode']    = $team && $cust ? 'both' : ( $team ? 'channel' : ( $cust ? 'private' : 'off' ) );
			$config['enabled'] = $team || $cust;
		}

		return $config;
	}

	/**
	 * Merge helper that respects nested keys without clobbering siblings.
	 *
	 * @param array $base  Existing.
	 * @param array $patch New.
	 * @return array
	 */
	private static function merge_recursive( $base, $patch ) {
		foreach ( $patch as $k => $v ) {
			if ( is_array( $v ) && isset( $base[ $k ] ) && is_array( $base[ $k ] ) && ! self::is_list( $v ) ) {
				$base[ $k ] = self::merge_recursive( $base[ $k ], $v );
			} else {
				$base[ $k ] = $v;
			}
		}
		return $base;
	}

	/**
	 * Sequential (list) array check — PHP 7.4 compatible array_is_list().
	 *
	 * @param array $arr Array.
	 * @return bool
	 */
	private static function is_list( $arr ) {
		$i = 0;
		foreach ( $arr as $key => $unused ) {
			if ( $key !== $i ) {
				return false;
			}
			$i++;
		}
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Secrets (PAT + API key) — encrypted at rest.
	 * ------------------------------------------------------------------- */

	/**
	 * Encryption key derived from WP salts (never stored).
	 *
	 * @return string 32 raw bytes (hex).
	 */
	private static function crypto_key() {
		$material = defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
		$material .= defined( 'LOGGED_IN_KEY' ) ? LOGGED_IN_KEY : '';
		$material .= 'uniom-connect-v2';
		return hash( 'sha256', $material, true );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plaintext Raw secret.
	 * @return string Encrypted payload "iv:tag:ciphertext" (base64 parts).
	 */
	private static function encrypt( $plaintext ) {
		if ( '' === $plaintext ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			// Graceful fallback: base64 obfuscation (host has no OpenSSL).
			return 'b64:' . base64_encode( $plaintext );
		}
		$key     = self::crypto_key();
		$iv      = random_bytes( 12 );
		$tag     = '';
		$cipher  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) {
			return 'b64:' . base64_encode( $plaintext );
		}
		return 'gcm:' . base64_encode( $iv ) . ':' . base64_encode( $tag ) . ':' . base64_encode( $cipher );
	}

	/**
	 * Decrypt a secret.
	 *
	 * @param string $payload Encrypted payload.
	 * @return string Raw secret or ''.
	 */
	private static function decrypt( $payload ) {
		if ( '' === $payload ) {
			return '';
		}
		if ( 0 === strpos( $payload, 'b64:' ) ) {
			return base64_decode( substr( $payload, 4 ) );
		}
		if ( 0 !== strpos( $payload, 'gcm:' ) ) {
			return '';
		}
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$parts = explode( ':', substr( $payload, 4 ) );
		if ( 3 !== count( $parts ) ) {
			return '';
		}
		$plain = openssl_decrypt(
			base64_decode( $parts[2] ),
			'aes-256-gcm',
			self::crypto_key(),
			OPENSSL_RAW_DATA,
			base64_decode( $parts[0] ),
			base64_decode( $parts[1] )
		);
		return false === $plain ? '' : $plain;
	}

	/**
	 * Store the PAT (and metadata).
	 *
	 * @param string $pat       Raw PAT.
	 * @param array  $meta      { id, expires_at, account_phone, user_id }.
	 */
	public static function set_pat( $pat, $meta = array() ) {
		$secrets = self::instance()->secrets;
		$secrets['pat'] = self::encrypt( $pat );
		self::instance()->secrets = $secrets;
		update_option( self::SECRET_OPTION, $secrets, false );

		$meta = wp_parse_args(
			$meta,
			array(
				'pat_id'         => 0,
				'pat_expires_at' => '',
				'connected_at'   => current_time( 'mysql' ),
			)
		);
		self::set(
			array(
				'pat_id'         => (int) $meta['pat_id'],
				'pat_expires_at' => (string) $meta['pat_expires_at'],
				'connected_at'   => (string) $meta['connected_at'],
			)
		);
	}

	/**
	 * Raw PAT (decrypted) or ''.
	 *
	 * @return string
	 */
	public static function get_pat() {
		$secrets = self::instance()->secrets;
		return isset( $secrets['pat'] ) ? self::decrypt( $secrets['pat'] ) : '';
	}

	/**
	 * Store the API key (and metadata).
	 *
	 * @param string $api_key Raw uniom_… key.
	 * @param array  $meta    { id }.
	 */
	public static function set_api_key( $api_key, $meta = array() ) {
		$secrets = self::instance()->secrets;
		$enc     = self::encrypt( $api_key );
		$id      = self::get_default_credential_id();

		if ( $id ) {
			$secrets['api_keys'][ $id ] = $enc;
			self::instance()->secrets    = $secrets;
			update_option( self::SECRET_OPTION, $secrets, false );
			if ( isset( $meta['id'] ) ) {
				self::save_account( $id, array( 'api_key_id' => (int) $meta['id'] ) );
			}
			return;
		}

		$secrets['api_key'] = $enc;
		self::instance()->secrets = $secrets;
		update_option( self::SECRET_OPTION, $secrets, false );
		if ( isset( $meta['id'] ) ) {
			self::set( 'api_key_id', (int) $meta['id'] );
		}
	}

	/**
	 * Raw API key (decrypted) or '' — the default account's key.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		$secrets = self::instance()->secrets;
		$id      = self::get_default_credential_id();

		if ( $id ) {
			if ( ! empty( $secrets['api_keys'][ $id ] ) ) {
				return self::decrypt( $secrets['api_keys'][ $id ] );
			}
			/*
			 * Pre-migration installs have the key in the legacy slot only.
			 * Once the registry exists, never use that slot for another
			 * account — one key is bound to one credential.
			 */
			if ( empty( self::stored_accounts() ) ) {
				return isset( $secrets['api_key'] ) ? self::decrypt( $secrets['api_key'] ) : '';
			}
			return '';
		}

		return isset( $secrets['api_key'] ) ? self::decrypt( $secrets['api_key'] ) : '';
	}

	/* ---------------------------------------------------------------------
	 * Linked-account registry (one API key per account).
	 * ------------------------------------------------------------------- */

	/**
	 * Account registry as stored (no secrets).
	 *
	 * @return array
	 */
	private static function stored_accounts() {
		$accounts = self::get( 'accounts', array() );
		return is_array( $accounts ) ? $accounts : array();
	}

	/**
	 * All linked accounts. A pre-migration install is represented by its
	 * legacy single-account fields until the upgrade writes the registry.
	 *
	 * @return array Keyed by credential id.
	 */
	public static function get_accounts() {
		$accounts = self::stored_accounts();
		if ( $accounts ) {
			return $accounts;
		}

		$legacy_id = (int) self::get( 'credential_id' );
		if ( $legacy_id ) {
			$accounts[ $legacy_id ] = array(
				'id'             => $legacy_id,
				'platform'       => (string) self::get( 'credential_platform' ),
				'phone'          => (string) self::get( 'credential_phone' ),
				'identity_name'  => (string) self::get( 'bot_identity' ),
				'identity_id'    => (int) self::get( 'bot_identity_id' ),
				'api_key_id'     => (int) self::get( 'api_key_id' ),
				'is_active'      => true,
				'is_on'          => true,
				'needs_reauth'   => false,
			);
		}
		return $accounts;
	}

	/**
	 * One account or null.
	 *
	 * @param int $id Credential id.
	 * @return array|null
	 */
	public static function get_account( $id ) {
		$accounts = self::get_accounts();
		$id       = (int) $id;
		return isset( $accounts[ $id ] ) ? $accounts[ $id ] : null;
	}

	/**
	 * Insert/update one account. Writes the whole registry so removals work
	 * and the default-account legacy fields stay in sync.
	 *
	 * @param int   $id   Credential id.
	 * @param array $data Account metadata (no secrets).
	 * @return array|false
	 */
	public static function save_account( $id, $data ) {
		$id = (int) $id;
		if ( ! $id || ! is_array( $data ) ) {
			return false;
		}

		$accounts = self::stored_accounts();
		$existing = isset( $accounts[ $id ] ) && is_array( $accounts[ $id ] ) ? $accounts[ $id ] : array();
		$account  = array_merge( $existing, $data, array( 'id' => $id ) );

		foreach ( array( 'platform', 'phone', 'identity_name' ) as $key ) {
			if ( isset( $account[ $key ] ) ) {
				$account[ $key ] = sanitize_text_field( (string) $account[ $key ] );
			}
		}
		foreach ( array( 'identity_id', 'api_key_id' ) as $key ) {
			if ( isset( $account[ $key ] ) ) {
				$account[ $key ] = (int) $account[ $key ];
			}
		}

		$accounts[ $id ] = $account;
		self::write_accounts( $accounts );

		if ( $id === (int) self::get( 'credential_id' ) ) {
			self::sync_default_fields( $account );
		}
		self::forget_picker_caches( $id );
		return $account;
	}

	/**
	 * Drop the picker caches (dialogs + ownership map) for one account.
	 *
	 * @param int $id Credential id.
	 */
	private static function forget_picker_caches( $id ) {
		if ( class_exists( 'Uniom_Connect_Directory' ) ) {
			Uniom_Connect_Directory::forget_caches( (int) $id );
		}
	}

	/**
	 * Remove one account and its secret key.
	 *
	 * @param int $id Credential id.
	 */
	public static function delete_account( $id ) {
		$id       = (int) $id;
		$accounts = self::stored_accounts();
		unset( $accounts[ $id ] );
		self::write_accounts( $accounts );
		self::delete_account_api_key( $id );
		self::forget_picker_caches( $id );
		delete_option( 'unium_connect_updates_offset_' . $id );

		if ( $id !== (int) self::get( 'credential_id' ) ) {
			return;
		}

		$next = $accounts ? (int) array_key_first( $accounts ) : 0;
		self::set(
			array(
				'credential_id'       => $next,
				'credential_platform' => '',
				'credential_phone'    => '',
				'api_key_id'          => 0,
				'bot_identity'        => '',
				'bot_identity_id'     => 0,
			)
		);
		if ( $next && isset( $accounts[ $next ] ) ) {
			self::sync_default_fields( $accounts[ $next ] );
		}
	}

	/**
	 * Replace the registry array (used by save/delete only).
	 *
	 * @param array $accounts Accounts.
	 */
	private static function write_accounts( $accounts ) {
		$settings                 = self::instance()->settings;
		$settings['accounts']     = array_filter( $accounts, 'is_array' );
		self::instance()->settings = $settings;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * Copy account fields into the legacy single-account slots used by the
	 * dashboard, events and older templates.
	 *
	 * @param array $account Account.
	 */
	private static function sync_default_fields( $account ) {
		self::set(
			array(
				'credential_id'       => (int) $account['id'],
				'credential_platform' => isset( $account['platform'] ) ? (string) $account['platform'] : '',
				'credential_phone'    => isset( $account['phone'] ) ? (string) $account['phone'] : '',
				'api_key_id'          => isset( $account['api_key_id'] ) ? (int) $account['api_key_id'] : 0,
				'bot_identity'        => isset( $account['identity_name'] ) ? (string) $account['identity_name'] : '',
				'bot_identity_id'     => isset( $account['identity_id'] ) ? (int) $account['identity_id'] : 0,
			)
		);
	}

	/**
	 * Default account id used for outgoing events.
	 *
	 * @return int
	 */
	public static function get_default_credential_id() {
		$accounts = self::get_accounts();
		$id       = (int) self::get( 'credential_id' );
		if ( $id && isset( $accounts[ $id ] ) ) {
			return $id;
		}
		if ( $accounts ) {
			return (int) array_key_first( $accounts );
		}
		return $id;
	}

	/**
	 * Make one account the default sender.
	 *
	 * @param int $id Credential id.
	 * @return bool
	 */
	public static function set_default_account( $id ) {
		$account = self::get_account( $id );
		if ( ! $account ) {
			return false;
		}
		self::set( 'credential_id', (int) $id );
		self::sync_default_fields( $account );
		if ( ! empty( self::instance()->secrets['api_keys'][ (int) $id ] ) ) {
			self::set( 'api_key_id', isset( $account['api_key_id'] ) ? (int) $account['api_key_id'] : 0 );
		}
		return true;
	}

	/**
	 * Per-account key (decrypted) or ''.
	 *
	 * @param int $id Credential id.
	 * @return string
	 */
	public static function get_account_api_key( $id ) {
		$id      = (int) $id;
		$secrets = self::instance()->secrets;
		if ( ! empty( $secrets['api_keys'][ $id ] ) ) {
			return self::decrypt( $secrets['api_keys'][ $id ] );
		}
		if ( $id && $id === (int) self::get( 'credential_id' ) && empty( self::stored_accounts() ) ) {
			return isset( $secrets['api_key'] ) ? self::decrypt( $secrets['api_key'] ) : '';
		}
		return '';
	}

	/**
	 * Store an account-bound key.
	 *
	 * @param int    $id      Credential id.
	 * @param string $api_key Raw key.
	 * @param array  $meta    { id: key id }.
	 */
	public static function set_account_api_key( $id, $api_key, $meta = array() ) {
		$id = (int) $id;
		if ( ! $id || '' === (string) $api_key ) {
			return;
		}
		$secrets = self::instance()->secrets;
		$secrets['api_keys'][ $id ] = self::encrypt( (string) $api_key );
		self::instance()->secrets    = $secrets;
		update_option( self::SECRET_OPTION, $secrets, false );

		if ( isset( $meta['id'] ) ) {
			self::save_account( $id, array( 'api_key_id' => (int) $meta['id'] ) );
		}
	}

	/**
	 * @param int $id Credential id.
	 * @return bool
	 */
	public static function has_account_key( $id ) {
		return '' !== self::get_account_api_key( $id );
	}

	/**
	 * @param int $id Credential id.
	 */
	public static function delete_account_api_key( $id ) {
		$id = (int) $id;
		$secrets = self::instance()->secrets;
		if ( isset( $secrets['api_keys'][ $id ] ) ) {
			unset( $secrets['api_keys'][ $id ] );
			self::instance()->secrets = $secrets;
			update_option( self::SECRET_OPTION, $secrets, false );
		}
	}

	/**
	 * Move the one legacy key/account into the registry (idempotent).
	 *
	 * @return bool Changed?
	 */
	public static function migrate_legacy_account() {
		$id = (int) self::get( 'credential_id' );
		if ( ! $id ) {
			return false;
		}

		$changed  = false;
		$accounts = self::stored_accounts();
		if ( ! isset( $accounts[ $id ] ) ) {
			$accounts[ $id ] = array(
				'id'            => $id,
				'platform'      => (string) self::get( 'credential_platform' ),
				'phone'         => (string) self::get( 'credential_phone' ),
				'identity_name' => (string) self::get( 'bot_identity' ),
				'identity_id'   => (int) self::get( 'bot_identity_id' ),
				'api_key_id'    => (int) self::get( 'api_key_id' ),
				'is_active'     => true,
				'is_on'         => true,
				'needs_reauth'  => false,
			);
			self::write_accounts( $accounts );
			$changed = true;
		}

		$secrets = self::instance()->secrets;
		if ( empty( $secrets['api_keys'][ $id ] ) && ! empty( $secrets['api_key'] ) ) {
			$secrets['api_keys'][ $id ] = $secrets['api_key'];
			self::instance()->secrets    = $secrets;
			update_option( self::SECRET_OPTION, $secrets, false );
			$changed = true;
		}

		$legacy_offset = get_option( 'unium_connect_updates_offset', null );
		if ( null !== $legacy_offset && false === get_option( 'unium_connect_updates_offset_' . $id, false ) ) {
			update_option( 'unium_connect_updates_offset_' . $id, (int) $legacy_offset, false );
			$changed = true;
		}

		return $changed;
	}

	/**
	 * Per-account getUpdates offset.
	 *
	 * @param int $id Credential id (0 = legacy/default).
	 * @return int
	 */
	public static function get_update_offset( $id = 0 ) {
		$id  = (int) $id;
		$key = $id ? 'unium_connect_updates_offset_' . $id : 'unium_connect_updates_offset';
		$val = get_option( $key, null );
		if ( null === $val && $id && $id === (int) self::get( 'credential_id' ) ) {
			$val = get_option( 'unium_connect_updates_offset', 0 );
		}
		return max( 0, (int) $val );
	}

	/**
	 * Store a per-account offset. Mirrors the legacy option for the default
	 * account so older code keeps working.
	 *
	 * @param int $id     Credential id (0 = legacy).
	 * @param int $offset Last update id.
	 */
	public static function set_update_offset( $id, $offset ) {
		$id  = (int) $id;
		$key = $id ? 'unium_connect_updates_offset_' . $id : 'unium_connect_updates_offset';
		update_option( $key, (int) $offset, false );
		if ( $id && $id === (int) self::get( 'credential_id' ) ) {
			update_option( 'unium_connect_updates_offset', (int) $offset, false );
		}
	}

	/**
	 * Is the plugin connected (API key present)?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) self::get_api_key();
	}

	/**
	 * Is the full account tier available (PAT present)?
	 *
	 * @return bool
	 */
	public static function has_account_access() {
		return (bool) self::get_pat();
	}

	/**
	 * Forget everything (Disconnect button).
	 */
	public static function reset() {
		global $wpdb;

		delete_option( self::SECRET_OPTION );
		delete_option( 'unium_connect_updates_offset' );
		delete_option( 'unium_connect_topic_titles' );
		$wpdb->query(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE 'unium_connect_updates_offset_%'"
		);
		self::instance()->secrets   = array();
		self::instance()->settings  = self::defaults();
		update_option( self::OPTION, self::instance()->settings, false );
	}

	/* ---------------------------------------------------------------------
	 * Sanitizer for the settings form.
	 * ------------------------------------------------------------------- */

	/**
	 * Sanitize a settings payload from the admin form / AJAX.
	 *
	 * @param array $input Raw input.
	 * @return array Clean settings.
	 */
	public static function sanitize( $input ) {
		$clean = array();

		if ( isset( $input['admin_chats'] ) ) {
			$clean['admin_chats'] = array_values( array_filter( array_map( 'strval', (array) $input['admin_chats'] ) ) );
		}
		if ( isset( $input['default_channel'] ) ) {
			$clean['default_channel'] = sanitize_text_field( (string) $input['default_channel'] );
		}
		if ( isset( $input['customer_mode'] ) ) {
			$clean['customer_mode'] = in_array( $input['customer_mode'], array( 'direct', 'optin', 'off' ), true ) ? $input['customer_mode'] : 'optin';
		}
		if ( isset( $input['checkout_field'] ) ) {
			$clean['checkout_field'] = (bool) $input['checkout_field'];
		}
		if ( isset( $input['checkout_platform'] ) ) {
			$clean['checkout_platform'] = sanitize_text_field( (string) $input['checkout_platform'] );
		}
		if ( isset( $input['parse_mode'] ) ) {
			$clean['parse_mode'] = in_array( $input['parse_mode'], array( 'HTML', 'MarkdownV2', '' ), true ) ? $input['parse_mode'] : 'HTML';
		}
		if ( isset( $input['disable_preview'] ) ) {
			$clean['disable_preview'] = (bool) $input['disable_preview'];
		}
		if ( isset( $input['queue_enabled'] ) ) {
			$clean['queue_enabled'] = (bool) $input['queue_enabled'];
		}
		if ( isset( $input['inbox_enabled'] ) ) {
			$clean['inbox_enabled'] = (bool) $input['inbox_enabled'];
		}
		if ( isset( $input['inbox_mode'] ) ) {
			$clean['inbox_mode'] = in_array( $input['inbox_mode'], array( 'poll', 'webhook' ), true ) ? $input['inbox_mode'] : 'poll';
		}
		if ( isset( $input['inbox_self_updates'] ) ) {
			$clean['inbox_self_updates'] = (bool) $input['inbox_self_updates'];
		}
		if ( isset( $input['inbox_show_account'] ) ) {
			$clean['inbox_show_account'] = (bool) $input['inbox_show_account'];
		}
		if ( isset( $input['inbox_show_admin_chats'] ) ) {
			$clean['inbox_show_admin_chats'] = (bool) $input['inbox_show_admin_chats'];
		}
		if ( isset( $input['composer_send_key'] ) ) {
			$clean['composer_send_key'] = in_array( $input['composer_send_key'], array( 'enter', 'ctrl-enter' ), true ) ? $input['composer_send_key'] : 'enter';
		}
		if ( isset( $input['quick_replies'] ) ) {
			$clean['quick_replies'] = implode( "\n", self::normalize_quick_replies( (string) $input['quick_replies'] ) );
		}
		if ( isset( $input['api_base'] ) ) {
			$base = esc_url_raw( trim( (string) $input['api_base'] ) );
			if ( '' === $base ) {
				$clean['api_base'] = 'https://api.uniom.ir';
			} else {
				$scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
				$host   = (string) wp_parse_url( $base, PHP_URL_HOST );
				// HTTPS for public hosts; HTTP allowed only for loopback/local dev hosts.
				$loopback  = self::is_loopback_api_host( $host );
				$scheme_ok = ( 'https' === $scheme ) || ( 'http' === $scheme && $loopback );
				if ( $scheme_ok && preg_match( '#^https?://[a-z0-9.:-]+#i', $base ) && self::is_safe_api_host( $host ) ) {
					$clean['api_base'] = untrailingslashit( $base );
				}
			}
		}

		if ( isset( $input['delete_data_on_uninstall'] ) ) {
			$clean['delete_data_on_uninstall'] = (bool) $input['delete_data_on_uninstall'];
		}

		// Events.
		if ( isset( $input['events'] ) && is_array( $input['events'] ) ) {
			$events = array();
			foreach ( self::event_schema() as $key => $schema ) {
				if ( ! isset( $input['events'][ $key ] ) || ! is_array( $input['events'][ $key ] ) ) {
					continue;
				}
				$e = $input['events'][ $key ];

				$chats    = isset( $e['chats'] ) ? array_values( array_filter( array_map( 'strval', (array) $e['chats'] ) ) ) : array();
				$template = isset( $e['template'] ) ? wp_check_invalid_utf8( (string) $e['template'] ) : $schema['defaults']['template'];
				$account  = isset( $e['account'] ) ? max( 0, (int) $e['account'] ) : 0;

				if ( ! empty( $schema['dual'] ) ) {
					// Dual-template event (order_status): independent team + customer legs.
					$team_enabled     = ! empty( $e['team_enabled'] );
					$customer_enabled = ! empty( $e['customer_enabled'] );
					if ( $team_enabled && $customer_enabled ) {
						$mode = 'both';
					} elseif ( $team_enabled ) {
						$mode = 'channel';
					} elseif ( $customer_enabled ) {
						$mode = 'private';
					} else {
						$mode = 'off';
					}

					$allowed_statuses = array( 'pending', 'processing', 'on-hold', 'completed', 'cancelled', 'refunded', 'failed' );
					$statuses         = isset( $e['customer_statuses'] ) ? (array) $e['customer_statuses'] : array();
					$statuses         = array_values( array_intersect( $allowed_statuses, array_map( 'strval', $statuses ) ) );

					$events[ $key ] = array(
						'enabled'           => $team_enabled || $customer_enabled,
						'mode'              => $mode,
						'chats'             => $chats,
						'template'          => $template,
						'account'           => $account,
						'team_enabled'      => $team_enabled,
						'customer_enabled'  => $customer_enabled,
						'customer_statuses' => $statuses,
						'customer_template' => isset( $e['customer_template'] ) ? wp_check_invalid_utf8( (string) $e['customer_template'] ) : $schema['defaults']['customer_template'],
					);
					continue;
				}

				$events[ $key ] = array(
					'enabled'  => ! empty( $e['enabled'] ),
					'mode'     => isset( $e['mode'] ) && in_array( $e['mode'], array( 'off', 'channel', 'private', 'both' ), true ) ? $e['mode'] : $schema['defaults']['mode'],
					'chats'    => $chats,
					'template' => $template,
					'account'  => $account,
				);
			}
			$clean['events'] = $events;
		}

		return $clean;
	}

	/**
	 * Loopback/dev host allowed over plain HTTP for local testing.
	 *
	 * @param string $host Hostname.
	 * @return bool
	 */
	public static function is_loopback_api_host( $host ) {
		$host = strtolower( trim( (string) $host, '[]' ) );
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		return (bool) preg_match( '/^127\.[0-9]+\.[0-9]+\.[0-9]+$/', $host );
	}

	/**
	 * Is this host acceptable for server-side API requests?
	 *
	 * The base URL is admin-configurable, so it must not be allowed to point
	 * the server at itself: localhost, loopback, private and reserved IP
	 * ranges, and dotless/internal hostnames are rejected (SSRF guard).
	 *
	 * Local dev exception: loopback hosts are allowed (HTTP-only, via
	 * is_loopback_api_host) so the plugin can be tested against a local API.
	 *
	 * @param string $host Hostname or IP from the configured URL.
	 * @return bool
	 */
	public static function is_safe_api_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host ) {
			return false;
		}
		// Strip IPv6 brackets (wp_parse_url keeps them).
		$host = trim( $host, '[]' );

		// Explicit local-dev allowlist (127.0.0.1 / localhost / ::1).
		if ( self::is_loopback_api_host( $host ) ) {
			return true;
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			// Public, routable IPs only.
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		// Hostnames: must be a FQDN-like name and must not smell internal.
		if ( false === strpos( $host, '.' ) ) {
			return false; // "localhost", "intranet", single-label hosts.
		}
		if ( preg_match( '/\.(local|test|example|invalid|localhost|internal)$/', $host ) ) {
			return false;
		}

		/*
		 * Reject numeric-looking labels: forms like "0x7f.0.0.1", "0177.0.0.1"
		 * or "127.0.0.1." (trailing dot) are non-canonical IP literals that
		 * FILTER_VALIDATE_IP refuses but many resolvers accept.
		 */
		foreach ( explode( '.', rtrim( $host, '.' ) ) as $label ) {
			if ( preg_match( '/^(0[xX][0-9a-fA-F]+|0[0-7]+|[0-9]+)$/', $label ) ) {
				return false;
			}
		}

		return true;
	}
}
