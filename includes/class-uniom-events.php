<?php
/**
 * Event dispatch pipeline: separate team vs customer templates, multi-account
 * routing, optional inline buttons, media support, accurate dedupe, and
 * safe dry-run previews.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Events {

	/**
	 * Dispatch an event into the background queue.
	 *
	 * @param string $event Event key.
	 * @param array  $data  Placeholder values.
	 * @param array  $opts  customer_phone, customer_optin, customer_user_id, dedupe, chats,
	 *                      override_mode, override_team_template, override_customer_template,
	 *                      photo_url, post_id, credential_id.
	 * @return array{queued:int,skipped:bool}
	 */
	public static function dispatch( $event, $data, $opts = array() ) {
		$config = Uniom_Connect_Settings::get_event( $event );

		$enabled = ! empty( $opts['force_enabled'] ) ? true : ! empty( $config['enabled'] );
		$mode    = ! empty( $opts['override_mode'] ) ? (string) $opts['override_mode'] : (string) $config['mode'];

		if ( ! $enabled || 'off' === $mode ) {
			return array( 'queued' => 0, 'skipped' => true );
		}

		$dedupe = isset( $opts['dedupe'] ) ? (string) $opts['dedupe'] : '';
		if ( '' !== $dedupe && self::recently_dispatched( $event, $dedupe ) ) {
			return array( 'queued' => 0, 'skipped' => true );
		}

		$cred_id    = isset( $opts['credential_id'] ) ? (int) $opts['credential_id'] : (int) ( $config['credential_id'] ?? 0 );
		$extra      = self::send_extras( $config, $data );
		$want_image = array_key_exists( 'send_image', $opts ) ? (bool) $opts['send_image'] : ! empty( $config['send_image'] );
		$method     = 'sendMessage';
		$media      = '';
		if ( $want_image && ( ! empty( $opts['photo_url'] ) || ! empty( $opts['attachment_id'] ) ) ) {
			$method = 'sendPhoto';
			$media  = ! empty( $opts['photo_url'] ) ? (string) $opts['photo_url'] : '';
		}

		$meta = array();
		if ( ! empty( $opts['post_id'] ) ) {
			$meta['post_id'] = (int) $opts['post_id'];
		}
		if ( ! empty( $opts['attachment_id'] ) ) {
			$meta['attachment_id'] = (int) $opts['attachment_id'];
		}

		$queued = 0;

		// 1. Team / channel targets.
		if ( in_array( $mode, array( 'channel', 'both' ), true ) ) {
			$chats = isset( $opts['chats'] ) ? (array) $opts['chats'] : self::target_chats( $event );
			$tpl   = isset( $opts['override_team_template'] ) && '' !== $opts['override_team_template']
				? (string) $opts['override_team_template']
				: (string) $config['template_team'];
			$text  = Uniom_Connect_Templates::render( $tpl, $data );

			foreach ( $chats as $chat_id ) {
				$target = Uniom_Connect_Api::canonicalize_chat_id( $chat_id );
				if ( '' === $target ) {
					continue;
				}
				$label = self::chat_label( $target );
				if ( false !== Uniom_Connect_Queue::push( $event, $target, $text, $extra, $dedupe, $label, $cred_id, $method, $media, $meta ) ) {
					$queued++;
				}
			}
		}

		// 2. Customer private DM (uses separate customer template — never leaks admin URLs!).
		if ( in_array( $mode, array( 'private', 'both' ), true ) && ! empty( $opts['customer_phone'] ) ) {
			$phone = Uniom_Connect_Api::normalize_phone( (string) $opts['customer_phone'] );
			if ( '' !== $phone && self::customer_allows_dm( $opts ) ) {
				$tpl_c    = isset( $opts['override_customer_template'] ) && '' !== $opts['override_customer_template']
					? (string) $opts['override_customer_template']
					: ( '' !== (string) $config['template_customer'] ? (string) $config['template_customer'] : self::strip_admin_tokens( (string) $config['template_team'] ) );
				$text_c   = Uniom_Connect_Templates::render( $tpl_c, $data );
				$dm_dedup = '' !== $dedupe ? $dedupe . ':pv' : '';
				if ( false !== Uniom_Connect_Queue::push( $event, $phone, $text_c, $extra, $dm_dedup, __( 'Customer private chat', 'uniom-connect' ), $cred_id, 'sendMessage', '', array() ) ) {
					$queued++;
				}
			}
		}

		// Only mark dedupe if at least one message was actually queued!
		if ( $queued > 0 && '' !== $dedupe ) {
			self::mark_dispatched( $event, $dedupe );
		}

		/**
		 * Fires after an event dispatch finishes.
		 *
		 * @param string $event  Event key.
		 * @param int    $queued Queued message count.
		 * @param array  $data   Event placeholder data.
		 */
		do_action( 'uniom_connect_dispatched', $event, $queued, $data );
		if ( has_action( 'unium_connect_dispatched' ) ) {
			do_action( 'unium_connect_dispatched', $event, $queued, $data );
		}

		return array( 'queued' => $queued, 'skipped' => 0 === $queued );
	}

	/**
	 * Build sendMessage/sendPhoto extras from global & per-event settings.
	 *
	 * @param array $event_config Optional event config.
	 * @param array $data         Optional placeholder values for button URL.
	 * @return array
	 */
	public static function send_extras( $event_config = array(), $data = array() ) {
		$extra = array();
		$mode  = (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' );
		if ( '' !== $mode ) {
			$extra['parse_mode'] = $mode;
		}
		if ( Uniom_Connect_Settings::get( 'disable_preview', true ) ) {
			$extra['link_preview_options'] = array( 'is_disabled' => true );
		}
		if ( ! empty( $event_config['inline_button_text'] ) && ! empty( $event_config['inline_button_url'] ) ) {
			$url = Uniom_Connect_Templates::render( (string) $event_config['inline_button_url'], $data, '' );
			if ( preg_match( '#^https?://#i', $url ) ) {
				$extra['reply_markup'] = array(
					'inline_keyboard' => array(
						array(
							array(
								'text' => (string) $event_config['inline_button_text'],
								'url'  => $url,
							),
						),
					),
				);
			}
		}
		return $extra;
	}

	/**
	 * Target team chats for an event: event-specific override, default channel (for content),
	 * or global admin_chats.
	 *
	 * @param string $event Event key.
	 * @return string[]
	 */
	public static function target_chats( $event ) {
		$config = Uniom_Connect_Settings::get_event( $event );
		if ( ! empty( $config['chats'] ) ) {
			$chats = (array) $config['chats'];
		} elseif ( in_array( $event, array( 'post_published', 'product_published', 'product_back_in_stock' ), true ) ) {
			$default_channels = Uniom_Connect_Settings::default_channels();
			$chats            = ! empty( $default_channels ) ? $default_channels : (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
		} else {
			$chats = (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $chats ) ) ) );
	}

	/**
	 * Check whether customer DM is permitted (global mode + checkout opt-in + user opt-out).
	 *
	 * @param array $opts Dispatch options.
	 * @return bool
	 */
	public static function customer_allows_dm( $opts ) {
		$mode = (string) Uniom_Connect_Settings::get( 'customer_mode', 'optin' );
		if ( 'off' === $mode ) {
			return false;
		}
		if ( ! empty( $opts['customer_user_id'] ) && get_user_meta( (int) $opts['customer_user_id'], '_uniom_user_opt_out', true ) ) {
			return false;
		}
		if ( 'direct' === $mode ) {
			return true;
		}
		// optin mode requires explicit opt-in consent.
		return ! empty( $opts['customer_optin'] );
	}

	/**
	 * Safe fallback stripping admin-only URL placeholders from customer messages.
	 */
	private static function strip_admin_tokens( $template ) {
		return trim( str_replace( array( '{admin_url}', '{order_admin_url}' ), '', $template ) );
	}

	/**
	 * Dry-run preview: renders templates with the latest real WP/Woo record (or sample data).
	 * Never sends a message.
	 *
	 * @param string $event        Event key.
	 * @param string $team_tpl     Optional live team template override.
	 * @param string $customer_tpl Optional live customer template override.
	 * @return array{source:string,team:string,customer:string}
	 */
	public static function dry_run_preview( $event, $team_tpl = '', $customer_tpl = '' ) {
		$config = Uniom_Connect_Settings::get_event( $event );
		$schema = Uniom_Connect_Settings::event_schema();
		$ctx    = isset( $schema[ $event ]['context'] ) ? $schema[ $event ]['context'] : 'site';
		$data   = Uniom_Connect_Templates::sample_data();
		$source = __( 'Sample data', 'uniom-connect' );

		if ( 'order' === $ctx && function_exists( 'wc_get_orders' ) ) {
			$orders = wc_get_orders( array( 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC' ) );
			if ( ! empty( $orders ) ) {
				$data   = array_merge( $data, Uniom_Connect_Templates::order_data( $orders[0] ) );
				/* translators: %s: order number */
				$source = sprintf( __( 'Latest order #%s', 'uniom-connect' ), $orders[0]->get_order_number() );
			}
		} elseif ( 'product' === $ctx && function_exists( 'wc_get_products' ) ) {
			$products = wc_get_products( array( 'limit' => 1, 'orderby' => 'date', 'order' => 'DESC' ) );
			if ( ! empty( $products ) ) {
				$data   = array_merge( $data, Uniom_Connect_Templates::product_data( $products[0] ) );
				/* translators: %s: product name */
				$source = sprintf( __( 'Latest product: %s', 'uniom-connect' ), $products[0]->get_name() );
			}
		} elseif ( 'post' === $ctx ) {
			$posts = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish' ) );
			if ( ! empty( $posts ) ) {
				$data   = array_merge( $data, Uniom_Connect_Templates::post_data( $posts[0] ) );
				/* translators: %s: post title */
				$source = sprintf( __( 'Latest post: %s', 'uniom-connect' ), get_the_title( $posts[0] ) );
			}
		}

		$tpl_t = '' !== $team_tpl ? $team_tpl : (string) $config['template_team'];
		$tpl_c = '' !== $customer_tpl ? $customer_tpl : (string) $config['template_customer'];

		return array(
			'source'   => $source,
			'team'     => Uniom_Connect_Templates::render( $tpl_t, $data, '' ),
			'customer' => '' !== $tpl_c ? Uniom_Connect_Templates::render( $tpl_c, $data, '' ) : '',
		);
	}

	private static function recently_dispatched( $event, $seed ) {
		return false !== get_transient( 'uniom_dedupe_' . md5( $event . '|' . $seed ) );
	}

	private static function mark_dispatched( $event, $seed ) {
		set_transient( 'uniom_dedupe_' . md5( $event . '|' . $seed ), 1, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Friendly label for a chat ID from cached dialogs index.
	 *
	 * @param string $chat_id Chat ID.
	 * @return string
	 */
	public static function chat_label( $chat_id ) {
		$index = get_transient( 'uniom_connect_chat_index' );
		if ( is_array( $index ) && isset( $index[ (string) $chat_id ] ) ) {
			return (string) $index[ (string) $chat_id ];
		}
		if ( 0 === strpos( (string) $chat_id, '+' ) ) {
			return __( 'Customer private chat', 'uniom-connect' );
		}
		return (string) $chat_id;
	}

	/**
	 * Cache dialog labels after browsing chats.
	 *
	 * @param array $dialogs getDialogs rows.
	 */
	public static function cache_chat_index( $dialogs ) {
		$index = get_transient( 'uniom_connect_chat_index' );
		if ( ! is_array( $index ) ) {
			$index = array();
		}
		foreach ( (array) $dialogs as $d ) {
			$label = '';
			if ( ! empty( $d['title'] ) ) {
				$label = (string) $d['title'];
			} elseif ( ! empty( $d['first_name'] ) ) {
				$label = trim( $d['first_name'] . ' ' . ( isset( $d['last_name'] ) ? $d['last_name'] : '' ) );
			} elseif ( ! empty( $d['username'] ) ) {
				$label = '@' . $d['username'];
			}
			if ( isset( $d['id'] ) && '' !== $label ) {
				$index[ (string) $d['id'] ] = $label;
			}
		}
		set_transient( 'uniom_connect_chat_index', $index, 12 * HOUR_IN_SECONDS );
	}
}
