<?php
/**
 * Content announcements (posts, products, custom post types):
 *  - Fully asynchronous via Uniom_Connect_Queue (never blocks wp-admin save/trash)
 *  - Featured image support (sendPhoto + editMessageCaption)
 *  - Edit-in-place sync when content or product prices change
 *  - Trash/delete cleanup
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Content {

	const META_MAP = '_uniom_connect_channel_messages';

	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_updated' ), 10, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 1 );
	}

	private static function allowed_post_types() {
		$types = (array) apply_filters( 'uniom_connect_announce_post_types', array( 'post', 'product' ) );
		return array_unique( array_filter( array_map( 'sanitize_key', $types ) ) );
	}

	/**
	 * Queue channel announcement on initial publish.
	 */
	public static function on_transition( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status || ! $post || ! is_a( $post, 'WP_Post' ) ) {
			return;
		}
		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return;
		}

		$event  = ( 'product' === $post->post_type ) ? 'product_published' : 'post_published';
		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) {
			return;
		}

		$data = ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) )
			? Uniom_Connect_Templates::product_data( wc_get_product( $post->ID ) )
			: Uniom_Connect_Templates::post_data( $post );

		$photo_url = '';
		if ( ! empty( $config['send_image'] ) && has_post_thumbnail( $post->ID ) ) {
			$img = wp_get_attachment_image_url( get_post_thumbnail_id( $post->ID ), 'large' );
			if ( $img ) {
				$photo_url = (string) $img;
			}
		}

		Uniom_Connect_Events::dispatch(
			$event,
			$data,
			array(
				'dedupe'    => 'ann_' . $post->ID,
				'photo_url' => $photo_url,
				'post_id'   => $post->ID,
			)
		);
	}

	/**
	 * Queue edit-in-place sync when title, excerpt, or content of an announced post changes.
	 */
	public static function on_updated( $post_id, $after, $before ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( 'publish' !== $after->post_status ) {
			return;
		}
		if ( $after->post_title === $before->post_title && $after->post_content === $before->post_content && $after->post_excerpt === $before->post_excerpt ) {
			return;
		}

		$event  = ( 'product' === $after->post_type ) ? 'product_published' : 'post_published';
		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['enabled'] ) || empty( $config['sync_edits'] ) || 'off' === $config['mode'] ) {
			return;
		}

		$map = get_post_meta( $post_id, self::META_MAP, true );
		if ( ! is_array( $map ) || empty( $map ) ) {
			return;
		}

		$data = ( 'product' === $after->post_type && function_exists( 'wc_get_product' ) )
			? Uniom_Connect_Templates::product_data( wc_get_product( $post_id ) )
			: Uniom_Connect_Templates::post_data( $after );

		self::queue_sync_edit( $post_id, $event, $data, $map, $config );
	}

	/**
	 * Shared helper called by post_updated and WooCommerce product_updated.
	 *
	 * @param int    $post_id Post or product ID.
	 * @param string $event   Event key.
	 * @param array  $data    Placeholder map.
	 * @param array  $map     Stored chat_id => { message_id, type, credential_id } (or legacy int).
	 * @param array  $config  Event config.
	 */
	public static function queue_sync_edit( $post_id, $event, $data, $map, $config ) {
		$text  = Uniom_Connect_Templates::render( (string) $config['template_team'], $data );
		$extra = Uniom_Connect_Events::send_extras( $config, $data );

		foreach ( $map as $chat_id => $entry ) {
			if ( is_array( $entry ) ) {
				$msg_id  = isset( $entry['message_id'] ) ? (int) $entry['message_id'] : 0;
				$is_media = isset( $entry['type'] ) && 'media' === $entry['type'];
				$cred_id = isset( $entry['credential_id'] ) ? (int) $entry['credential_id'] : (int) ( $config['credential_id'] ?? 0 );
			} else {
				$msg_id  = (int) $entry;
				$is_media = false;
				$cred_id = (int) ( $config['credential_id'] ?? 0 );
			}
			if ( $msg_id <= 0 ) {
				continue;
			}
			$method          = $is_media ? 'editMessageCaption' : 'editMessageText';
			$job_extra       = $extra;
			$job_extra['message_id'] = $msg_id;
			$dedupe          = 'edit_' . $post_id . '_' . $msg_id . '_' . md5( $text );

			Uniom_Connect_Queue::push(
				$event . '_edit',
				(string) $chat_id,
				$text,
				$job_extra,
				$dedupe,
				Uniom_Connect_Events::chat_label( (string) $chat_id ),
				$cred_id,
				$method
			);
		}
	}

	/**
	 * Queue channel message deletion when content is trashed or deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ) {
		$map = get_post_meta( $post_id, self::META_MAP, true );
		if ( ! is_array( $map ) || empty( $map ) ) {
			return;
		}
		foreach ( $map as $chat_id => $entry ) {
			$msg_id  = is_array( $entry ) ? (int) ( $entry['message_id'] ?? 0 ) : (int) $entry;
			$cred_id = is_array( $entry ) ? (int) ( $entry['credential_id'] ?? 0 ) : 0;
			if ( $msg_id <= 0 ) {
				continue;
			}
			Uniom_Connect_Queue::push(
				'content_deleted',
				(string) $chat_id,
				'',
				array( 'message_id' => $msg_id ),
				'del_' . $post_id . '_' . $msg_id,
				Uniom_Connect_Events::chat_label( (string) $chat_id ),
				$cred_id,
				'deleteMessage'
			);
		}
		delete_post_meta( $post_id, self::META_MAP );
	}
}
