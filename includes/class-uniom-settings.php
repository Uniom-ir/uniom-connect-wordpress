<?php
/**
 * Settings container: options, AES-256-GCM secret encryption, multi-account
 * storage, event schema with separate team/customer templates, SSRF validation,
 * and automatic v2 -> v3 migration.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Settings {

	/** Option name for non-secret settings. */
	const OPTION = 'uniom_connect_settings';

	/** Option name for encrypted secrets bundle. */
	const SECRET_OPTION = 'uniom_connect_secrets';

	/** Preset gateway URLs. */
	const GATEWAY_IRAN = 'https://api.uniom.ir';
	const GATEWAY_INTL = 'https://api.uniomi.ir';

	/** @var Uniom_Connect_Settings|null */
	private static $instance = null;

	/** @var array */
	private $settings = array();

	/** @var array */
	private $secrets = array();

	/**
	 * Singleton.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		self::maybe_migrate_legacy();

		$stored         = get_option( self::OPTION, null );
		$this->settings = is_array( $stored ) ? self::merge_config( self::defaults(), $stored ) : self::defaults();

		$secrets       = get_option( self::SECRET_OPTION, array() );
		$this->secrets = is_array( $secrets ) ? $secrets : array();
	}

	/**
	 * One-time seamless migration from v2.x `unium_connect_*` options/meta.
	 */
	public static function maybe_migrate_legacy() {
		if ( get_option( 'uniom_connect_migrated_v3' ) ) {
			return;
		}

		$old_settings = get_option( 'unium_connect_settings', null );
		$new_settings = get_option( self::OPTION, null );
		if ( is_array( $old_settings ) && null === $new_settings ) {
			// Migrate single template to template_team + template_customer on each event.
			if ( isset( $old_settings['events'] ) && is_array( $old_settings['events'] ) ) {
				foreach ( $old_settings['events'] as $key => $ev ) {
					if ( ! is_array( $ev ) ) {
						continue;
					}
					if ( isset( $ev['template'] ) && ! isset( $ev['template_team'] ) ) {
						$old_settings['events'][ $key ]['template_team'] = (string) $ev['template'];
					}
					if ( isset( $ev['template'] ) && ! isset( $ev['template_customer'] ) ) {
						$clean_cust = str_replace( array( "{admin_url}\n", "\n{admin_url}", '{admin_url}', "{order_admin_url}\n", "\n{order_admin_url}", '{order_admin_url}' ), '', (string) $ev['template'] );
						$old_settings['events'][ $key ]['template_customer'] = trim( $clean_cust );
					}
				}
			}
			// Infer gateway preset from api_base.
			if ( ! empty( $old_settings['api_base'] ) ) {
				$base = untrailingslashit( (string) $old_settings['api_base'] );
				if ( self::GATEWAY_INTL === $base ) {
					$old_settings['api_gateway'] = 'intl';
				} elseif ( self::GATEWAY_IRAN === $base ) {
					$old_settings['api_gateway'] = 'iran';
				} else {
					$old_settings['api_gateway'] = 'custom';
				}
			}
			update_option( self::OPTION, $old_settings, false );
		}

		$old_secrets = get_option( 'unium_connect_secrets', null );
		$new_secrets = get_option( self::SECRET_OPTION, null );
		if ( is_array( $old_secrets ) && null === $new_secrets ) {
			if ( ! empty( $old_secrets['api_key'] ) && ! empty( $old_settings['credential_id'] ) ) {
				$old_secrets['credential_keys'][ (string) (int) $old_settings['credential_id'] ] = $old_secrets['api_key'];
			}
			update_option( self::SECRET_OPTION, $old_secrets, false );
		}

		$old_offset = get_option( 'unium_connect_updates_offset', null );
		if ( null !== $old_offset && false === get_option( 'uniom_connect_updates_offset', false ) ) {
			update_option( 'uniom_connect_updates_offset', (int) $old_offset, false );
		}

		$old_wh = get_option( 'unium_connect_webhook_path', null );
		if ( is_string( $old_wh ) && '' !== $old_wh && ! get_option( 'uniom_connect_webhook_path' ) ) {
			update_option( 'uniom_connect_webhook_path', $old_wh, false );
		}

		// Migrate active single account into accounts map if missing.
		$cur = get_option( self::OPTION, array() );
		if ( is_array( $cur ) && ! empty( $cur['credential_id'] ) && empty( $cur['accounts'] ) ) {
			$cid = (int) $cur['credential_id'];
			$cur['accounts'] = array(
				(string) $cid => array(
					'credential_id'   => $cid,
					'platform'        => isset( $cur['credential_platform'] ) ? (string) $cur['credential_platform'] : '',
					'phone'           => isset( $cur['credential_phone'] ) ? (string) $cur['credential_phone'] : '',
					'display_name'    => isset( $cur['bot_identity'] ) ? (string) $cur['bot_identity'] : '',
					'api_key_id'      => isset( $cur['api_key_id'] ) ? (int) $cur['api_key_id'] : 0,
					'bot_identity'    => isset( $cur['bot_identity'] ) ? (string) $cur['bot_identity'] : '',
					'bot_identity_id' => isset( $cur['bot_identity_id'] ) ? (string) $cur['bot_identity_id'] : '',
					'is_default'      => true,
					'webhook_active'  => ( isset( $cur['inbox_mode'] ) && 'webhook' === $cur['inbox_mode'] ),
					'updates_offset'  => (int) get_option( 'uniom_connect_updates_offset', 0 ),
				),
			);
			update_option( self::OPTION, $cur, false );
		}

		// Migrate health notice transient if set.
		$old_notice = get_transient( 'unium_connect_health_notice' );
		if ( $old_notice && ! get_transient( 'uniom_connect_health_notice' ) ) {
			set_transient( 'uniom_connect_health_notice', $old_notice, DAY_IN_SECONDS );
			delete_transient( 'unium_connect_health_notice' );
		}

		update_option( 'uniom_connect_migrated_v3', 1, false );
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		$defaults = array(
			// Connection.
			'api_gateway'              => 'iran', // iran|intl|custom.
			'api_base'                 => self::GATEWAY_IRAN,
			'connected_at'             => '',
			'account_phone'            => '',
			'account_user_id'          => 0,
			'pat_id'                   => 0,
			'pat_expires_at'           => '',
			'credential_id'            => 0,
			'credential_platform'      => '',
			'credential_phone'         => '',
			'api_key_id'               => 0,
			'bot_identity'             => '',
			'bot_identity_id'          => '',
			'accounts'                 => array(), // credential_id => metadata map.

			// Targets.
			'admin_chats'              => array(),
			'default_channel'          => '',
			'default_channels'         => array(),

			// Behaviour.
			'customer_mode'            => 'optin', // direct|optin|off.
			'checkout_field'           => true,
			'checkout_field_label'     => __( 'Send order updates to my messenger', 'uniom-connect' ),
			'parse_mode'               => 'HTML', // HTML|''.
			'disable_preview'          => true,
			'queue_enabled'            => true,
			'inbox_enabled'            => true,
			'inbox_mode'               => 'poll', // poll|webhook.
			'webhook_secret'           => '',
			'log_retention_days'       => 30,
			'inbox_retention_days'     => 60,
			'delete_data_on_uninstall' => false,

			// Storefront floating messenger widget (opt-in, off by default).
			'widget_enabled'           => false,
			'widget_position'          => 'end', // end|start.
			'widget_color'             => '#297AFC',
			'widget_greeting'          => __( 'Need help? Message us on:', 'uniom-connect' ),
			'widget_channels'          => array(), // [ { platform, label, url } ].

			// Per-WooCommerce-status template overrides.
			'order_status_overrides'   => array(), // status_slug => { enabled, mode, template_team, template_customer }.

			// Events.
			'events'                   => array(),
		);

		foreach ( self::event_schema() as $key => $schema ) {
			$defaults['events'][ $key ] = $schema['defaults'];
		}

		return $defaults;
	}

	/**
	 * Event registry. Every event supports:
	 * - enabled, mode (off|channel|private|both), chats, credential_id
	 * - template_team, template_customer (separate templates to never leak admin URLs)
	 * - send_image, sync_edits (content/product events)
	 * - inline_button_text, inline_button_url (bot accounts)
	 *
	 * @return array
	 */
	public static function event_schema() {
		$events = array(
			'order_new'             => array(
				'label'       => __( 'New order', 'uniom-connect' ),
				'group'       => 'woo',
				'context'     => 'order',
				'description' => __( 'Sent when a new order is placed.', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'both',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "🛒 New order #{order_number}\n👤 {customer_name}\n📞 {customer_phone}\n💳 {payment_method}\n💰 Total: {order_total}\n{order_items}\n{order_admin_url}", 'uniom-connect' ),
					'template_customer'  => __( "Thank you for your order at {site_name}.\nOrder #{order_number}\n{order_items}\nTotal: {order_total}\n\nTrack order: {order_url}", 'uniom-connect' ),
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'order_status'          => array(
				'label'       => __( 'Order status changed', 'uniom-connect' ),
				'group'       => 'woo',
				'context'     => 'order',
				'description' => __( 'Sent when an order moves to processing, completed, cancelled, or another status. You can customize templates per status below.', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'both',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "📦 Order #{order_number} updated\nStatus: {order_status}\n👤 {customer_name}\n{order_admin_url}", 'uniom-connect' ),
					'template_customer'  => __( "Your order #{order_number} at {site_name} is now: {order_status}\n{tracking_line}\n{order_url}", 'uniom-connect' ),
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'customer_invoice'      => array(
				'label'       => __( 'Payment receipt', 'uniom-connect' ),
				'group'       => 'woo',
				'context'     => 'order',
				'description' => __( 'Sent to the customer after payment completes.', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'private',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "🧾 Payment received for order #{order_number}\n💰 {order_total}\n{order_admin_url}", 'uniom-connect' ),
					'template_customer'  => __( "🧾 Payment receipt from {site_name}\nOrder #{order_number}\n{order_items}\nPaid: {order_total}\n\nView order: {order_url}", 'uniom-connect' ),
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'order_note_customer'   => array(
				'label'       => __( 'Customer order note', 'uniom-connect' ),
				'group'       => 'woo',
				'context'     => 'note',
				'description' => __( 'Public note added for the customer on an order.', 'uniom-connect' ),
				'customer'    => true,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'private',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "📝 Note sent to customer on order #{order_number}:\n{note_text}", 'uniom-connect' ),
					'template_customer'  => __( "Update on your order #{order_number} from {site_name}:\n{note_text}\n\n{order_url}", 'uniom-connect' ),
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'order_note_admin'      => array(
				'label'       => __( 'Private staff note', 'uniom-connect' ),
				'group'       => 'woo',
				'context'     => 'note',
				'description' => __( 'Internal order notes visible only to store managers.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => false,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "📝 Staff note on order #{order_number}\n{note_text}\nBy: {note_author}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'low_stock'             => array(
				'label'       => __( 'Low stock alert', 'uniom-connect' ),
				'group'       => 'inventory',
				'context'     => 'product',
				'description' => __( 'Product stock fell below the low-stock threshold.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "⚠️ Low stock: {product_name}\nRemaining: {stock_quantity}\nSKU: {sku}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'out_of_stock'          => array(
				'label'       => __( 'Out of stock', 'uniom-connect' ),
				'group'       => 'inventory',
				'context'     => 'product',
				'description' => __( 'Product became unavailable.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "❌ Out of stock: {product_name}\nSKU: {sku}\n{product_url}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'product_back_in_stock' => array(
				'label'       => __( 'Back in stock', 'uniom-connect' ),
				'group'       => 'inventory',
				'context'     => 'product',
				'description' => __( 'Announce in your channel when a product returns to stock.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => false,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "✅ Back in stock: {product_name}\nPrice: {product_price}\n{product_url}", 'uniom-connect' ),
					'template_customer'  => '',
					'send_image'         => true,
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'post_published'        => array(
				'label'       => __( 'New post published', 'uniom-connect' ),
				'group'       => 'content',
				'context'     => 'post',
				'description' => __( 'Automatically or manually publish WordPress posts to your channels and optionally sync edits.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "✨ {post_title}\n\n{post_excerpt}\n\n🔗 {post_url}", 'uniom-connect' ),
					'template_customer'  => '',
					'send_image'         => true,
					'sync_edits'         => true,
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'product_published'     => array(
				'label'       => __( 'New product published', 'uniom-connect' ),
				'group'       => 'content',
				'context'     => 'product',
				'description' => __( 'Automatically or manually publish WooCommerce products to your channels and update posts when prices change.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => true,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "🏷️ {product_name}\n💰 {product_price}\n📦 {stock_status}\n\n🔗 {product_url}", 'uniom-connect' ),
					'template_customer'  => '',
					'send_image'         => true,
					'sync_edits'         => true,
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'user_register'         => array(
				'label'       => __( 'New user registration', 'uniom-connect' ),
				'group'       => 'users',
				'context'     => 'user',
				'description' => __( 'Alert when a new customer or member registers.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => false,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "👤 New user: {user_name}\nEmail: {user_email}\nRole: {user_role}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'failed_login'          => array(
				'label'       => __( 'Repeated failed logins', 'uniom-connect' ),
				'group'       => 'users',
				'context'     => 'user',
				'description' => __( 'Security alert after 3 failed login attempts within 15 minutes.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => false,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "🔐 Failed login alert on {site_name}\nUsername: {user_name}\nIP: {user_ip}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
			'form_submitted'        => array(
				'label'       => __( 'Contact form submission', 'uniom-connect' ),
				'group'       => 'forms',
				'context'     => 'form',
				'description' => __( 'Supports Contact Form 7, WPForms, Gravity Forms, and Elementor Pro Forms.', 'uniom-connect' ),
				'customer'    => false,
				'defaults'    => array(
					'enabled'            => false,
					'mode'               => 'channel',
					'chats'              => array(),
					'credential_id'      => 0,
					'template_team'      => __( "📨 Form submitted: {form_name}\n{form_fields}", 'uniom-connect' ),
					'template_customer'  => '',
					'inline_button_text' => '',
					'inline_button_url'  => '',
				),
			),
		);

		/**
		 * Filter the notification event schema.
		 *
		 * @param array $events Event definitions.
		 */
		$events = apply_filters( 'uniom_connect_event_schema', $events );

		if ( has_filter( 'unium_connect_event_schema' ) ) {
			$events = apply_filters( 'unium_connect_event_schema', $events );
		}

		return $events;
	}

	/**
	 * WooCommerce status labels used for per-status notification overrides.
	 *
	 * @return array<string,string>
	 */
	public static function woo_statuses() {
		if ( function_exists( 'wc_get_order_statuses' ) ) {
			$out = array();
			foreach ( wc_get_order_statuses() as $slug => $label ) {
				$clean         = ( 0 === strpos( $slug, 'wc-' ) ) ? substr( $slug, 3 ) : $slug;
				$out[ $clean ] = $label;
			}
			return $out;
		}
		return array(
			'pending'    => __( 'Pending payment', 'uniom-connect' ),
			'processing' => __( 'Processing', 'uniom-connect' ),
			'on-hold'    => __( 'On hold', 'uniom-connect' ),
			'completed'  => __( 'Completed', 'uniom-connect' ),
			'cancelled'  => __( 'Cancelled', 'uniom-connect' ),
			'refunded'   => __( 'Refunded', 'uniom-connect' ),
			'failed'     => __( 'Failed', 'uniom-connect' ),
		);
	}

	/**
	 * Get one setting value (dot-free top-level key).
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$self = self::instance();
		if ( array_key_exists( $key, $self->settings ) ) {
			return $self->settings[ $key ];
		}
		$defaults = self::defaults();
		return array_key_exists( $key, $defaults ) ? $defaults[ $key ] : $default;
	}

	/**
	 * Resolved list of default broadcast channels (supports multi-channel
	 * `default_channels` with fallback to legacy `default_channel`).
	 *
	 * @return string[]
	 */
	public static function default_channels() {
		$list = self::get( 'default_channels', array() );
		if ( is_array( $list ) && ! empty( $list ) ) {
			$clean = array_values( array_unique( array_filter( array_map( 'strval', $list ) ) ) );
			if ( ! empty( $clean ) ) {
				return $clean;
			}
		}
		$legacy = trim( (string) self::get( 'default_channel', '' ) );
		return '' !== $legacy ? array( $legacy ) : array();
	}

	/**
	 * Get all settings.
	 *
	 * @return array
	 */
	public static function all() {
		return self::instance()->settings;
	}

	/**
	 * Persist partial settings updates. Sequential/indexed arrays replace rather
	 * than recursively merging by numeric index.
	 *
	 * @param array $values Settings patch.
	 */
	public static function set( $values ) {
		$self           = self::instance();
		$self->settings = self::merge_config( $self->settings, (array) $values );
		update_option( self::OPTION, $self->settings, false );
	}

	/**
	 * Get merged config for one event.
	 *
	 * @param string $event Event key.
	 * @return array
	 */
	public static function get_event( $event ) {
		$schema   = self::event_schema();
		$defaults = isset( $schema[ $event ]['defaults'] ) ? $schema[ $event ]['defaults'] : array(
			'enabled'            => false,
			'mode'               => 'channel',
			'chats'              => array(),
			'credential_id'      => 0,
			'template_team'      => '',
			'template_customer'  => '',
			'send_image'         => false,
			'sync_edits'         => false,
			'inline_button_text' => '',
			'inline_button_url'  => '',
		);
		$events   = (array) self::get( 'events', array() );
		$saved    = isset( $events[ $event ] ) && is_array( $events[ $event ] ) ? $events[ $event ] : array();
		$merged   = array_merge( $defaults, $saved );

		// Legacy compatibility if only `template` existed.
		if ( '' === $merged['template_team'] && ! empty( $saved['template'] ) ) {
			$merged['template_team'] = (string) $saved['template'];
		}
		if ( '' === $merged['template_customer'] && ! empty( $saved['template'] ) && ! empty( $schema[ $event ]['customer'] ) ) {
			$merged['template_customer'] = trim( str_replace( array( '{admin_url}', '{order_admin_url}' ), '', (string) $saved['template'] ) );
		}

		// Force team-only events off private/both modes.
		if ( isset( $schema[ $event ] ) && empty( $schema[ $event ]['customer'] ) ) {
			if ( in_array( $merged['mode'], array( 'private', 'both' ), true ) ) {
				$merged['mode'] = 'channel';
			}
		}

		return $merged;
	}

	/**
	 * Resolved effective API base URL from gateway preset / custom field.
	 *
	 * @return string
	 */
	public static function api_base() {
		$gw = (string) self::get( 'api_gateway', 'iran' );
		if ( 'intl' === $gw ) {
			$base = self::GATEWAY_INTL;
		} elseif ( 'iran' === $gw ) {
			$base = self::GATEWAY_IRAN;
		} else {
			$base = (string) self::get( 'api_base', self::GATEWAY_IRAN );
			if ( '' === $base ) {
				$base = self::GATEWAY_IRAN;
			}
		}
		return untrailingslashit( $base );
	}

	/**
	 * Is the plugin connected to Uniom (PAT or API key)?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		return (bool) self::get_api_key() || (bool) self::get_pat();
	}

	/**
	 * Safe config merge: recurses only into associative arrays.
	 * List/indexed arrays are replaced wholesale so deletions work properly.
	 *
	 * @param array $base  Base config.
	 * @param array $patch Incoming patch.
	 * @return array
	 */
	private static function merge_config( $base, $patch ) {
		foreach ( $patch as $key => $val ) {
			if ( is_array( $val ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! self::is_list_array( $val ) && ! self::is_list_array( $base[ $key ] ) ) {
				$base[ $key ] = self::merge_config( $base[ $key ], $val );
			} else {
				$base[ $key ] = $val;
			}
		}
		return $base;
	}

	/**
	 * PHP 7.4+ polyfill for array_is_list().
	 *
	 * @param array $arr Input array.
	 * @return bool
	 */
	public static function is_list_array( $arr ) {
		if ( function_exists( 'array_is_list' ) ) {
			return array_is_list( $arr );
		}
		if ( array() === $arr ) {
			return true;
		}
		return array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}

	/* ---------------------------------------------------------------------
	 * Multi-account helpers.
	 * ------------------------------------------------------------------- */

	/**
	 * All configured accounts on this site (credential_id => metadata).
	 *
	 * @return array<string,array>
	 */
	public static function get_accounts() {
		$accounts = self::get( 'accounts', array() );
		return is_array( $accounts ) ? $accounts : array();
	}

	/**
	 * Store/update an account entry and optionally its encrypted API key.
	 *
	 * @param int    $credential_id Credential ID.
	 * @param array  $meta          Account metadata.
	 * @param string $api_key       Optional raw API key to encrypt and store.
	 * @param bool   $make_default  Make this the default sending account.
	 */
	public static function save_account( $credential_id, $meta, $api_key = '', $make_default = false ) {
		$credential_id = (int) $credential_id;
		if ( $credential_id <= 0 ) {
			return;
		}

		$accounts = self::get_accounts();
		$existing = isset( $accounts[ (string) $credential_id ] ) && is_array( $accounts[ (string) $credential_id ] )
			? $accounts[ (string) $credential_id ]
			: array();

		$merged = array_merge(
			array(
				'credential_id'   => $credential_id,
				'platform'        => '',
				'phone'           => '',
				'display_name'    => '',
				'api_key_id'      => 0,
				'bot_identity'    => '',
				'bot_identity_id' => '',
				'is_default'      => false,
				'webhook_active'  => false,
				'updates_offset'  => 0,
			),
			$existing,
			(array) $meta
		);

		$merged['credential_id'] = $credential_id;

		if ( $make_default ) {
			foreach ( $accounts as $cid => $acct ) {
				$accounts[ $cid ]['is_default'] = false;
			}
			$merged['is_default'] = true;
		}

		$accounts[ (string) $credential_id ] = $merged;

		$patch = array( 'accounts' => $accounts );
		if ( $make_default ) {
			$patch['credential_id']       = $credential_id;
			$patch['credential_platform'] = (string) $merged['platform'];
			$patch['credential_phone']    = (string) $merged['phone'];
			$patch['api_key_id']          = (int) $merged['api_key_id'];
			$patch['bot_identity']        = (string) $merged['bot_identity'];
			$patch['bot_identity_id']     = (string) $merged['bot_identity_id'];
			if ( empty( self::get( 'connected_at' ) ) ) {
				$patch['connected_at'] = current_time( 'mysql', true );
			}
		}

		$self           = self::instance();
		$self->settings = array_merge( $self->settings, $patch );
		update_option( self::OPTION, $self->settings, false );

		if ( '' !== $api_key ) {
			self::set_credential_api_key( $credential_id, $api_key, $make_default );
		}
	}

	/**
	 * Remove an account from local routing/secrets (does not unlink on Uniom).
	 *
	 * @param int $credential_id Credential ID.
	 */
	public static function remove_account( $credential_id ) {
		$key      = (string) (int) $credential_id;
		$self     = self::instance();
		$accounts = self::get_accounts();
		unset( $accounts[ $key ] );
		$self->settings['accounts'] = $accounts;
		update_option( self::OPTION, $self->settings, false );

		if ( isset( $self->secrets['credential_keys'][ $key ] ) ) {
			unset( $self->secrets['credential_keys'][ $key ] );
			update_option( self::SECRET_OPTION, $self->secrets, false );
		}
	}

	/**
	 * Check whether a credential has a stored API key on this site.
	 *
	 * @param int $credential_id Credential ID.
	 * @return bool
	 */
	public static function has_credential_key( $credential_id ) {
		return '' !== self::get_credential_api_key( $credential_id, false );
	}

	/**
	 * Return API key bound to a credential ID (or default key if $fallback is true).
	 *
	 * @param int  $credential_id Credential ID.
	 * @param bool $fallback      Fall back to default key when missing.
	 * @return string
	 */
	public static function get_credential_api_key( $credential_id = 0, $fallback = true ) {
		$self = self::instance();
		$cid  = (int) $credential_id;
		if ( $cid > 0 && isset( $self->secrets['credential_keys'][ (string) $cid ] ) ) {
			$dec = self::decrypt( $self->secrets['credential_keys'][ (string) $cid ] );
			if ( '' !== $dec ) {
				return $dec;
			}
		}
		return $fallback ? self::get_api_key() : '';
	}

	/**
	 * Encrypt and store an API key for a specific credential.
	 *
	 * @param int    $credential_id Credential ID.
	 * @param string $api_key       Plaintext API key.
	 * @param bool   $sync_default  Also update the primary api_key slot.
	 */
	public static function set_credential_api_key( $credential_id, $api_key, $sync_default = false ) {
		$self = self::instance();
		if ( ! isset( $self->secrets['credential_keys'] ) || ! is_array( $self->secrets['credential_keys'] ) ) {
			$self->secrets['credential_keys'] = array();
		}
		$enc = self::encrypt( (string) $api_key );
		$self->secrets['credential_keys'][ (string) (int) $credential_id ] = $enc;
		if ( $sync_default ) {
			$self->secrets['api_key'] = $enc;
		}
		$self->secrets['salt_fp'] = self::salt_fingerprint();
		update_option( self::SECRET_OPTION, $self->secrets, false );
	}

	/* ---------------------------------------------------------------------
	 * Secrets (AES-256-GCM encrypted at rest).
	 * ------------------------------------------------------------------- */

	/**
	 * Derived 32-byte key from WP auth salts.
	 *
	 * @return string
	 */
	private static function crypto_key() {
		$material = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . '|' . ( defined( 'LOGGED_IN_KEY' ) ? LOGGED_IN_KEY : '' ) . '|' . ABSPATH;
		return hash( 'sha256', $material, true );
	}

	/**
	 * Short fingerprint of current encryption key to detect salt rotation.
	 *
	 * @return string
	 */
	private static function salt_fingerprint() {
		return substr( hash( 'sha256', self::crypto_key() ), 0, 12 );
	}

	/**
	 * Has the WP salt changed since secrets were encrypted?
	 *
	 * @return bool
	 */
	public static function salts_rotated() {
		$self = self::instance();
		if ( empty( $self->secrets['salt_fp'] ) || ( empty( $self->secrets['pat'] ) && empty( $self->secrets['api_key'] ) ) ) {
			return false;
		}
		return ! hash_equals( (string) $self->secrets['salt_fp'], self::salt_fingerprint() );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plain Plaintext.
	 * @return string
	 */
	private static function encrypt( $plain ) {
		if ( '' === $plain ) {
			return '';
		}
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return 'b64:' . base64_encode( $plain );
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $ct ) {
			return 'b64:' . base64_encode( $plain );
		}
		return 'gcm:' . base64_encode( $iv . $tag . $ct );
	}

	/**
	 * Decrypt a secret.
	 *
	 * @param string $blob Encoded blob.
	 * @return string
	 */
	private static function decrypt( $blob ) {
		if ( ! is_string( $blob ) || '' === $blob ) {
			return '';
		}
		if ( 0 === strpos( $blob, 'gcm:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw = base64_decode( substr( $blob, 4 ), true );
			if ( false === $raw || strlen( $raw ) < 29 ) {
				return '';
			}
			$iv    = substr( $raw, 0, 12 );
			$tag   = substr( $raw, 12, 16 );
			$ct    = substr( $raw, 28 );
			$plain = openssl_decrypt( $ct, 'aes-256-gcm', self::crypto_key(), OPENSSL_RAW_DATA, $iv, $tag );
			return is_string( $plain ) ? $plain : '';
		}
		if ( 0 === strpos( $blob, 'b64:' ) ) {
			$dec = base64_decode( substr( $blob, 4 ), true );
			return is_string( $dec ) ? $dec : '';
		}
		return '';
	}

	/**
	 * Store PAT encrypted.
	 *
	 * @param string $pat  Personal Access Token.
	 * @param array  $meta Optional metadata (id, expires_at, phone, user_id).
	 */
	public static function set_pat( $pat, $meta = array() ) {
		$self                     = self::instance();
		$self->secrets['pat']     = self::encrypt( (string) $pat );
		$self->secrets['salt_fp'] = self::salt_fingerprint();
		update_option( self::SECRET_OPTION, $self->secrets, false );

		$patch = array();
		if ( ! empty( $meta['id'] ) ) {
			$patch['pat_id'] = (int) $meta['id'];
		}
		if ( ! empty( $meta['expires_at'] ) ) {
			$patch['pat_expires_at'] = sanitize_text_field( (string) $meta['expires_at'] );
		}
		if ( ! empty( $meta['phone'] ) ) {
			$patch['account_phone'] = sanitize_text_field( (string) $meta['phone'] );
		}
		if ( ! empty( $meta['user_id'] ) ) {
			$patch['account_user_id'] = (int) $meta['user_id'];
		}
		if ( empty( self::get( 'connected_at' ) ) ) {
			$patch['connected_at'] = current_time( 'mysql', true );
		}
		if ( $patch ) {
			self::set( $patch );
		}
	}

	/**
	 * Retrieve decrypted PAT.
	 *
	 * @return string
	 */
	public static function get_pat() {
		$self = self::instance();
		return isset( $self->secrets['pat'] ) ? self::decrypt( $self->secrets['pat'] ) : '';
	}

	/**
	 * Store primary Bot API key encrypted.
	 *
	 * @param string $api_key Key string (uniom_...).
	 * @param array  $meta    Optional metadata (id, credential_id).
	 */
	public static function set_api_key( $api_key, $meta = array() ) {
		$self                     = self::instance();
		$enc                      = self::encrypt( (string) $api_key );
		$self->secrets['api_key'] = $enc;
		$self->secrets['salt_fp'] = self::salt_fingerprint();
		if ( ! empty( $meta['credential_id'] ) ) {
			if ( ! isset( $self->secrets['credential_keys'] ) || ! is_array( $self->secrets['credential_keys'] ) ) {
				$self->secrets['credential_keys'] = array();
			}
			$self->secrets['credential_keys'][ (string) (int) $meta['credential_id'] ] = $enc;
		}
		update_option( self::SECRET_OPTION, $self->secrets, false );

		$patch = array();
		if ( ! empty( $meta['id'] ) ) {
			$patch['api_key_id'] = (int) $meta['id'];
		}
		if ( empty( self::get( 'connected_at' ) ) ) {
			$patch['connected_at'] = current_time( 'mysql', true );
		}
		if ( $patch ) {
			self::set( $patch );
		}
	}

	/**
	 * Retrieve decrypted primary API key.
	 *
	 * @return string
	 */
	public static function get_api_key() {
		$self = self::instance();
		return isset( $self->secrets['api_key'] ) ? self::decrypt( $self->secrets['api_key'] ) : '';
	}

	/**
	 * Wipe all stored connection secrets & account bindings (disconnect).
	 */
	public static function clear_secrets() {
		$self          = self::instance();
		$self->secrets = array();
		delete_option( self::SECRET_OPTION );
		$reset = array(
			'connected_at'        => '',
			'account_phone'       => '',
			'account_user_id'     => 0,
			'pat_id'              => 0,
			'pat_expires_at'      => '',
			'credential_id'       => 0,
			'credential_platform' => '',
			'credential_phone'    => '',
			'api_key_id'          => 0,
			'bot_identity'        => '',
			'bot_identity_id'     => '',
			'accounts'            => array(),
			'webhook_secret'      => '',
			'inbox_mode'          => 'poll',
		);
		$self->settings = array_merge( $self->settings, $reset );
		update_option( self::OPTION, $self->settings, false );
		delete_transient( 'uniom_connect_usage_cache' );
		delete_transient( 'uniom_connect_chat_index' );
		delete_transient( 'uniom_connect_circuit' );
		delete_transient( 'uniom_connect_capabilities' );
	}

	/* ---------------------------------------------------------------------
	 * Sanitizer & SSRF guard.
	 * ------------------------------------------------------------------- */

	/**
	 * Sanitize incoming settings payload from admin AJAX forms.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$clean = array();

		if ( isset( $input['admin_chats'] ) ) {
			$clean['admin_chats'] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_text_field', (array) $input['admin_chats'] )
					)
				)
			);
		}
		if ( isset( $input['default_channels'] ) ) {
			$clean['default_channels'] = array_values(
				array_unique(
					array_filter(
						array_map( 'sanitize_text_field', (array) $input['default_channels'] )
					)
				)
			);
			$clean['default_channel']  = isset( $clean['default_channels'][0] ) ? $clean['default_channels'][0] : '';
		} elseif ( isset( $input['default_channel'] ) ) {
			$clean['default_channel']  = sanitize_text_field( (string) $input['default_channel'] );
			$clean['default_channels'] = '' !== $clean['default_channel'] ? array( $clean['default_channel'] ) : array();
		}
		if ( isset( $input['customer_mode'] ) ) {
			$clean['customer_mode'] = in_array( $input['customer_mode'], array( 'direct', 'optin', 'off' ), true ) ? $input['customer_mode'] : 'optin';
		}
		if ( isset( $input['checkout_field'] ) ) {
			$clean['checkout_field'] = (bool) $input['checkout_field'];
		}
		if ( isset( $input['checkout_field_label'] ) ) {
			$clean['checkout_field_label'] = sanitize_text_field( (string) $input['checkout_field_label'] );
		}
		if ( isset( $input['parse_mode'] ) ) {
			$clean['parse_mode'] = in_array( $input['parse_mode'], array( 'HTML', '' ), true ) ? $input['parse_mode'] : 'HTML';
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
		if ( isset( $input['log_retention_days'] ) ) {
			$clean['log_retention_days'] = max( 1, min( 365, (int) $input['log_retention_days'] ) );
		}
		if ( isset( $input['inbox_retention_days'] ) ) {
			$clean['inbox_retention_days'] = max( 7, min( 365, (int) $input['inbox_retention_days'] ) );
		}
		if ( isset( $input['delete_data_on_uninstall'] ) ) {
			$clean['delete_data_on_uninstall'] = (bool) $input['delete_data_on_uninstall'];
		}

		// Gateway & API base URL.
		if ( isset( $input['api_gateway'] ) ) {
			$gw                   = in_array( $input['api_gateway'], array( 'iran', 'intl', 'custom' ), true ) ? $input['api_gateway'] : 'iran';
			$clean['api_gateway'] = $gw;
			if ( 'iran' === $gw ) {
				$clean['api_base'] = self::GATEWAY_IRAN;
			} elseif ( 'intl' === $gw ) {
				$clean['api_base'] = self::GATEWAY_INTL;
			}
		}
		if ( isset( $input['api_base'] ) && ( ! isset( $clean['api_gateway'] ) || 'custom' === $clean['api_gateway'] ) ) {
			$base = esc_url_raw( trim( (string) $input['api_base'] ) );
			if ( '' === $base ) {
				$clean['api_base'] = self::GATEWAY_IRAN;
			} elseif ( preg_match( '#^https://[a-z0-9.-]+(?::\d+)?#i', $base ) && self::is_safe_api_host( (string) wp_parse_url( $base, PHP_URL_HOST ) ) ) {
				$clean['api_base'] = untrailingslashit( $base );
			}
		}

		// Widget settings.
		if ( isset( $input['widget_enabled'] ) ) {
			$clean['widget_enabled'] = (bool) $input['widget_enabled'];
		}
		if ( isset( $input['widget_position'] ) ) {
			$clean['widget_position'] = in_array( $input['widget_position'], array( 'end', 'start' ), true ) ? $input['widget_position'] : 'end';
		}
		if ( isset( $input['widget_color'] ) ) {
			$hex                   = sanitize_hex_color( (string) $input['widget_color'] );
			$clean['widget_color'] = $hex ? $hex : '#297AFC';
		}
		if ( isset( $input['widget_greeting'] ) ) {
			$clean['widget_greeting'] = sanitize_text_field( (string) $input['widget_greeting'] );
		}
		if ( isset( $input['widget_channels'] ) && is_array( $input['widget_channels'] ) ) {
			$channels = array();
			foreach ( $input['widget_channels'] as $ch ) {
				if ( ! is_array( $ch ) ) {
					continue;
				}
				$url = isset( $ch['url'] ) ? esc_url_raw( trim( (string) $ch['url'] ) ) : '';
				if ( '' === $url ) {
					continue;
				}
				$channels[] = array(
					'platform' => sanitize_key( isset( $ch['platform'] ) ? $ch['platform'] : 'eitaa' ),
					'label'    => sanitize_text_field( isset( $ch['label'] ) ? $ch['label'] : '' ),
					'url'      => $url,
				);
			}
			$clean['widget_channels'] = $channels;
		}

		// Events.
		if ( isset( $input['events'] ) && is_array( $input['events'] ) ) {
			$schema = self::event_schema();
			$events = array();
			foreach ( $schema as $key => $meta ) {
				if ( ! isset( $input['events'][ $key ] ) || ! is_array( $input['events'][ $key ] ) ) {
					continue;
				}
				$e    = $input['events'][ $key ];
				$mode = isset( $e['mode'] ) && in_array( $e['mode'], array( 'off', 'channel', 'private', 'both' ), true )
					? $e['mode']
					: $meta['defaults']['mode'];

				if ( empty( $meta['customer'] ) && in_array( $mode, array( 'private', 'both' ), true ) ) {
					$mode = 'channel';
				}

				$chats = array();
				if ( isset( $e['chats'] ) && is_array( $e['chats'] ) ) {
					$chats = array_values(
						array_unique(
							array_filter( array_map( 'sanitize_text_field', $e['chats'] ) )
						)
					);
				}

				$btn_url = isset( $e['inline_button_url'] ) ? esc_url_raw( trim( (string) $e['inline_button_url'] ) ) : '';
				if ( '' !== $btn_url && ! preg_match( '#^https?://#i', $btn_url ) ) {
					// Preserve pure placeholder URLs like {order_url} or {product_url}.
					if ( ! preg_match( '/^\{[a-z0-9_]+\}$/i', trim( (string) $e['inline_button_url'] ) ) ) {
						$btn_url = '';
					} else {
						$btn_url = trim( (string) $e['inline_button_url'] );
					}
				}

				$events[ $key ] = array(
					'enabled'            => ! empty( $e['enabled'] ),
					'mode'               => $mode,
					'chats'              => $chats,
					'credential_id'      => isset( $e['credential_id'] ) ? max( 0, (int) $e['credential_id'] ) : 0,
					'template_team'      => isset( $e['template_team'] ) ? wp_check_invalid_utf8( (string) $e['template_team'] ) : $meta['defaults']['template_team'],
					'template_customer'  => isset( $e['template_customer'] ) ? wp_check_invalid_utf8( (string) $e['template_customer'] ) : $meta['defaults']['template_customer'],
					'send_image'         => ! empty( $e['send_image'] ),
					'sync_edits'         => ! empty( $e['sync_edits'] ),
					'inline_button_text' => isset( $e['inline_button_text'] ) ? sanitize_text_field( (string) $e['inline_button_text'] ) : '',
					'inline_button_url'  => $btn_url,
				);
			}
			$clean['events'] = $events;
		}

		// Per-WooCommerce-status overrides.
		if ( isset( $input['order_status_overrides'] ) && is_array( $input['order_status_overrides'] ) ) {
			$overrides = array();
			$statuses  = self::woo_statuses();
			foreach ( $input['order_status_overrides'] as $slug => $ov ) {
				$clean_slug = sanitize_key( $slug );
				if ( ! isset( $statuses[ $clean_slug ] ) || ! is_array( $ov ) ) {
					continue;
				}
				$overrides[ $clean_slug ] = array(
					'enabled'           => ! empty( $ov['enabled'] ),
					'mode'              => isset( $ov['mode'] ) && in_array( $ov['mode'], array( 'default', 'off', 'channel', 'private', 'both' ), true ) ? $ov['mode'] : 'default',
					'template_team'     => isset( $ov['template_team'] ) ? wp_check_invalid_utf8( (string) $ov['template_team'] ) : '',
					'template_customer' => isset( $ov['template_customer'] ) ? wp_check_invalid_utf8( (string) $ov['template_customer'] ) : '',
				);
			}
			$clean['order_status_overrides'] = $overrides;
		}

		return $clean;
	}

	/**
	 * SSRF guard for admin-configured API hosts and server-side media/avatar fetches.
	 * Rejects localhost, private/reserved IPs, internal hostnames, non-canonical
	 * numeric IP labels, and hostnames that resolve to private/loopback ranges.
	 *
	 * @param string $host Hostname or IP.
	 * @return bool
	 */
	public static function is_safe_api_host( $host ) {
		$host = strtolower( trim( (string) $host ) );
		if ( '' === $host ) {
			return false;
		}
		$host = trim( $host, '[]' );

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}

		if ( false === strpos( $host, '.' ) ) {
			return false;
		}
		if ( preg_match( '/\.(local|test|example|invalid|localhost|internal|home|lan)$/', $host ) ) {
			return false;
		}
		foreach ( explode( '.', rtrim( $host, '.' ) ) as $label ) {
			if ( '' === $label || preg_match( '/^(0[xX][0-9a-fA-F]+|0[0-7]+|[0-9]+)$/', $label ) ) {
				return false;
			}
		}

		// Known official Uniom hosts pass without blocking DNS lookup on offline boxes.
		if ( in_array( $host, array( 'api.uniom.ir', 'api.uniomi.ir', 'uniom.ir', 'uniomi.ir' ), true ) ) {
			return true;
		}

		// Resolve DNS for custom hosts to guard against private-IP / rebinding targets.
		if ( function_exists( 'gethostbynamel' ) ) {
			$ips = @gethostbynamel( $host ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_array( $ips ) && ! empty( $ips ) ) {
				foreach ( $ips as $ip ) {
					if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Validate a full URL for outbound server-side fetches (HTTPS + safe host).
	 *
	 * @param string $url URL string.
	 * @return bool
	 */
	public static function is_safe_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return false;
		}
		return self::is_safe_api_host( $parts['host'] );
	}
}
