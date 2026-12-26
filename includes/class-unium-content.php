<?php
/**
 * Content announcements: posts & products published to a channel, with
 * editMessageText sync when the content changes and deleteMessage when
 * it is trashed. Message ids are stored per (post, chat).
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Content {

	/**
	 * Meta key: [chat_id => message_id] map for the published announcement.
	 */
	const META_MAP = '_uniom_connect_channel_messages';

	/**
	 * Wire hooks.
	 */
	public static function init() {
		// Publish announcements.
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );

		// Keep the channel post in sync on edits (only when already announced).
		add_action( 'post_updated', array( __CLASS__, 'maybe_sync_edit' ), 10, 3 );

		// Remove the channel post when the content is trashed.
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_delete' ) );
	}

	/**
	 * Should this post type be announced?
	 *
	 * @param string $post_type Post type.
	 * @param string $event     Event key (post_published|product_published).
	 * @return bool
	 */
	private static function supports( $post_type, $event ) {
		if ( 'product_published' === $event ) {
			return 'product' === $post_type && class_exists( 'WooCommerce' );
		}
		$enabled = apply_filters( 'uniom_connect_announce_post_types', array( 'post', 'page' ) );
		return in_array( $post_type, $enabled, true );
	}

	/**
	 * Publish transition hook.
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public static function on_transition( $new, $old, $post ) {
		if ( 'publish' !== $new || 'publish' === $old ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}

		$event = ( 'product' === $post->post_type ) ? 'product_published' : 'post_published';
		if ( ! self::supports( $post->post_type, $event ) ) {
			return;
		}

		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) {
			return;
		}

		// Guard against the block editor's double-fire (two transitions < 5s).
		if ( self::recently_announced( $post->ID, $event ) ) {
			return;
		}
		self::mark_announced( $post->ID, $event );

		$data = array_merge(
			'product' === $post->post_type && function_exists( 'wc_get_product' )
				? Uniom_Connect_Templates::product_data( wc_get_product( $post->ID ) )
				: Uniom_Connect_Templates::post_data( $post ),
			Uniom_Connect_Templates::site_data()
		);

		$chats = self::target_chats( $event );
		$text  = Uniom_Connect_Templates::render( $config['template'], $data );
		$extra = Uniom_Connect_Events::send_extras();

		if ( ! $chats ) {
			Uniom_Connect_Logger::log( $event, '', $text, 'failed', __( 'No channel configured — announcement skipped', 'uniom-connect' ) );
			return;
		}

		// Content announcements send immediately (admin context, not checkout)
		// so the editor sees failures right away and the message id can be stored.
		$credential_id = Uniom_Connect_Events::credential_for( $event );
		$account       = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;
		$platform      = is_array( $account ) && ! empty( $account['platform'] ) ? (string) $account['platform'] : '';
		$api           = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
		$map = array();
		foreach ( $chats as $chat_id ) {
			$log_id = Uniom_Connect_Logger::log( $event, $chat_id, $text, 'queued', Uniom_Connect_Events::chat_label( $chat_id ), $credential_id, $platform );
			$result = $api->send_message( $chat_id, $text, $extra );
			if ( is_wp_error( $result ) ) {
				Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message() );
				continue;
			}
			Uniom_Connect_Logger::mark_sent( $log_id, isset( $result['message_id'] ) ? (int) $result['message_id'] : 0 );
			if ( ! empty( $result['message_id'] ) ) {
				$map[ (string) $chat_id ] = (int) $result['message_id'];
			}
		}

		if ( $map ) {
			update_post_meta( $post->ID, self::META_MAP, $map );
		}
	}

	/**
	 * Sync channel messages when announced content is edited.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $after   Updated post.
	 * @param WP_Post $before  Previous post.
	 */
	public static function maybe_sync_edit( $post_id, $after, $before ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( $after->post_content === $before->post_content && $after->post_title === $before->post_title && $after->post_excerpt === $before->post_excerpt ) {
			return; // Nothing visible changed.
		}
		if ( 'publish' !== $after->post_status ) {
			return;
		}

		$map = get_post_meta( $post_id, self::META_MAP, true );
		if ( ! is_array( $map ) || ! $map ) {
			return;
		}

		$event = ( 'product' === $after->post_type ) ? 'product_published' : 'post_published';
		if ( ! self::supports( $after->post_type, $event ) ) {
			return;
		}

		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) {
			return;
		}
		$data   = array_merge(
			'product' === $after->post_type && function_exists( 'wc_get_product' )
				? Uniom_Connect_Templates::product_data( wc_get_product( $post_id ) )
				: Uniom_Connect_Templates::post_data( $after ),
			Uniom_Connect_Templates::site_data()
		);
		$text = Uniom_Connect_Templates::render( $config['template'], $data );

		$credential_id = Uniom_Connect_Events::credential_for( $event );
		$api   = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
		$extra = Uniom_Connect_Events::send_extras(); // Keep HTML formatting on edits.
		foreach ( $map as $chat_id => $message_id ) {
			$result = $api->edit_message_text( $chat_id, $message_id, $text, $extra );
			// 400 = "message is not modified" or edit window expired; ignore.
			if ( is_wp_error( $result ) ) {
				$log_id = Uniom_Connect_Logger::log( $event . '_edit', $chat_id, $text, 'failed', Uniom_Connect_Events::chat_label( $chat_id ) );
				Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message() );
			}
		}
	}

	/**
	 * Delete channel messages when the content goes away.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_delete( $post_id ) {
		$map = get_post_meta( $post_id, self::META_MAP, true );
		if ( ! is_array( $map ) || ! $map ) {
			return;
		}

		$event         = ( 'product' === get_post_type( $post_id ) ) ? 'product_published' : 'post_published';
		$credential_id = Uniom_Connect_Events::credential_for( $event );
		$api           = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();
		foreach ( $map as $chat_id => $message_id ) {
			$api->delete_message( $chat_id, $message_id );
		}
		delete_post_meta( $post_id, self::META_MAP );
	}

	/**
	 * Target chats for content events: event chats, else the default channel.
	 *
	 * @param string $event Event key.
	 * @return string[]
	 */
	private static function target_chats( $event ) {
		$config = Uniom_Connect_Settings::get_event( $event );
		$chats  = ! empty( $config['chats'] ) ? $config['chats'] : array();
		if ( ! $chats ) {
			$default = (string) Uniom_Connect_Settings::get( 'default_channel' );
			// Announcements go to a channel only — never fall back to the private
			// team chats, or a product promo lands in the staff group.
			$chats = $default ? array( $default ) : array();
		}
		return array_values( array_unique( array_filter( array_map( 'strval', $chats ) ) ) );
	}

	/**
	 * @param int    $post_id Post id.
	 * @param string $event   Event key.
	 * @return bool
	 */
	private static function recently_announced( $post_id, $event ) {
		return false !== get_transient( 'uniom_ann_' . md5( $event . '|' . $post_id ) );
	}

	/**
	 * @param int    $post_id Post id.
	 * @param string $event   Event key.
	 */
	private static function mark_announced( $post_id, $event ) {
		set_transient( 'uniom_ann_' . md5( $event . '|' . $post_id ), 1, 5 * MINUTE_IN_SECONDS );
	}
}
