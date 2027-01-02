<?php
/**
 * Content announcements & channel publishing (posts, WooCommerce products,
 * custom post types):
 *  - Delayed shutdown publish so product price/thumbnail & metabox meta are saved first
 *  - Editor sidebar metabox (auto-send toggle, instant manual publish, chip picker,
 *    custom caption, live update-in-channel & 2-step delete)
 *  - Normalized multi-account message map (backward compatible with legacy formats)
 *  - Edit-in-place sync & guarded trash/delete cleanup
 *  - Bulk Actions ("Send to Uniom channel") & List Table "Channel" status column
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Content {

	const META_MAP    = '_uniom_connect_channel_messages';
	const META_SKIP   = '_uniom_skip_channel';
	const META_FORCE  = '_uniom_force_channel';
	const META_CUSTOM = '_uniom_custom_caption';
	const META_GEN    = '_uniom_publish_gen';

	/** @var array<int,bool> Posts that transitioned to publish during this request. */
	private static $pending_publish = array();

	/**
	 * Wire hooks.
	 */
	public static function init() {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition' ), 10, 3 );
		add_action( 'shutdown', array( __CLASS__, 'flush_pending_publishes' ), 5 );
		add_action( 'post_updated', array( __CLASS__, 'on_updated' ), 10, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_delete' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ), 10, 1 );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_boxes' ) );
		add_action( 'save_post', array( __CLASS__, 'save_metabox_meta' ), 20, 2 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_bulk_notice' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_list_table_hooks' ) );

		add_action( 'wp_ajax_uniom_content_send', array( __CLASS__, 'ajax_send' ) );
		add_action( 'wp_ajax_uniom_content_update', array( __CLASS__, 'ajax_update' ) );
		add_action( 'wp_ajax_uniom_content_delete', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'wp_ajax_uniom_content_dialogs', array( __CLASS__, 'ajax_dialogs' ) );
		add_action( 'wp_ajax_uniom_content_preview', array( __CLASS__, 'ajax_preview' ) );

		add_filter( 'post_row_actions', array( __CLASS__, 'add_row_action' ), 10, 2 );
		add_filter( 'page_row_actions', array( __CLASS__, 'add_row_action' ), 10, 2 );
		add_action( 'admin_post_uniom_send_single_post', array( __CLASS__, 'handle_single_row_send' ) );
	}

	/**
	 * Register Bulk Actions and Status Column hooks for every allowed post type.
	 */
	public static function register_list_table_hooks() {
		foreach ( self::allowed_post_types() as $pt ) {
			add_filter( "bulk_actions-edit-{$pt}", array( __CLASS__, 'register_bulk_action' ) );
			add_filter( "handle_bulk_actions-edit-{$pt}", array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'add_status_column' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'render_status_column' ), 10, 2 );
		}
	}

	/**
	 * Post types eligible for Uniom channel announcements and controls.
	 *
	 * @return string[]
	 */
	public static function allowed_post_types() {
		$types = (array) apply_filters( 'uniom_connect_announce_post_types', array( 'post', 'product' ) );
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
	}

	/**
	 * Capability check for publishing/updating/deleting channel announcements.
	 *
	 * @param int $post_id Optional post ID to also verify edit_post capability.
	 * @return bool
	 */
	public static function can_publish_to_channel( $post_id = 0 ) {
		$allowed = current_user_can( 'manage_options' )
			|| current_user_can( 'manage_woocommerce' )
			|| current_user_can( 'edit_others_posts' );

		/**
		 * Filter whether the current user may publish posts/products to Uniom channels.
		 *
		 * @param bool $allowed Default capability check result.
		 * @param int  $post_id Optional post ID.
		 */
		$allowed = (bool) apply_filters( 'uniom_connect_can_publish_channel', $allowed, (int) $post_id );
		if ( ! $allowed ) {
			return false;
		}
		if ( (int) $post_id > 0 && ! current_user_can( 'edit_post', (int) $post_id ) ) {
			return false;
		}
		return true;
	}

	/* ---------------------------------------------------------------------
	 * Automatic publish (deferred to shutdown), edit sync & delete cleanup.
	 * ------------------------------------------------------------------- */

	/**
	 * Defer channel announcement until shutdown so product meta, featured image,
	 * and metabox flags (skip/force/custom caption) have been saved first.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Previous post status.
	 * @param WP_Post $post       Post object.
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
		self::$pending_publish[ (int) $post->ID ] = true;
	}

	/**
	 * Flush deferred channel announcements recorded during this request.
	 */
	public static function flush_pending_publishes() {
		if ( empty( self::$pending_publish ) ) {
			return;
		}
		$post_ids              = array_keys( self::$pending_publish );
		self::$pending_publish = array();

		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id <= 0 ) {
				continue;
			}
			clean_post_cache( $post_id );
			$post = get_post( $post_id );
			if ( ! $post || ! is_a( $post, 'WP_Post' ) || 'publish' !== $post->post_status ) {
				continue;
			}
			if ( ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
				continue;
			}

			$event  = self::event_for_post_type( $post->post_type );
			$config = Uniom_Connect_Settings::get_event( $event );
			$skip   = '1' === (string) get_post_meta( $post_id, self::META_SKIP, true );
			$force  = '1' === (string) get_post_meta( $post_id, self::META_FORCE, true );

			if ( $skip ) {
				delete_post_meta( $post_id, self::META_FORCE );
				continue;
			}
			if ( ! $force && ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) ) {
				continue;
			}

			$data   = self::post_payload_data( $post );
			$img    = self::post_image_info( $post );
			$custom = trim( (string) get_post_meta( $post_id, self::META_CUSTOM, true ) );

			$gen = (int) get_post_meta( $post_id, self::META_GEN, true ) + 1;
			update_post_meta( $post_id, self::META_GEN, $gen );

			$opts = array(
				'dedupe'        => 'ann_' . $post_id . '_' . $gen,
				'photo_url'     => $img['photo_url'],
				'attachment_id' => $img['attachment_id'],
				'post_id'       => $post_id,
				'force_enabled' => $force,
				'override_mode' => ( $force && 'off' === $config['mode'] ) ? 'channel' : '',
			);
			if ( '' !== $custom ) {
				$opts['override_team_template'] = $custom;
			}

			Uniom_Connect_Events::dispatch( $event, $data, $opts );

			if ( $force ) {
				delete_post_meta( $post_id, self::META_FORCE );
			}
		}
	}

	/**
	 * Queue edit-in-place sync when title, excerpt, or content of an announced post changes.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after update.
	 * @param WP_Post $before  Post before update.
	 */
	public static function on_updated( $post_id, $after, $before ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! $after || ! is_a( $after, 'WP_Post' ) || 'publish' !== $after->post_status ) {
			return;
		}
		if ( ! in_array( $after->post_type, self::allowed_post_types(), true ) ) {
			return;
		}
		if ( $after->post_title === $before->post_title && $after->post_content === $before->post_content && $after->post_excerpt === $before->post_excerpt ) {
			return;
		}

		$event  = self::event_for_post_type( $after->post_type );
		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['enabled'] ) || empty( $config['sync_edits'] ) || 'off' === $config['mode'] ) {
			return;
		}

		$map = self::get_channel_map( $post_id );
		if ( empty( $map ) ) {
			return;
		}

		$data = self::post_payload_data( $after );
		self::queue_sync_edit( $post_id, $event, $data, $map, $config );
	}

	/**
	 * Shared helper called by post_updated and WooCommerce product_updated.
	 * Understands legacy bare-key maps as well as normalized multi-account maps.
	 *
	 * @param int    $post_id Post or product ID.
	 * @param string $event   Event key.
	 * @param array  $data    Placeholder map.
	 * @param array  $map     Raw or normalized channel message map.
	 * @param array  $config  Event config.
	 */
	public static function queue_sync_edit( $post_id, $event, $data, $map, $config ) {
		$entries = self::normalize_channel_map( $map );
		if ( empty( $entries ) ) {
			return;
		}

		$custom = trim( (string) get_post_meta( (int) $post_id, self::META_CUSTOM, true ) );
		$tpl    = '' !== $custom ? $custom : (string) $config['template_team'];
		$text   = Uniom_Connect_Templates::render( $tpl, $data );
		$extra  = Uniom_Connect_Events::send_extras( $config, $data );

		foreach ( $entries as $entry ) {
			$chat_id  = $entry['chat_id'];
			$msg_id   = $entry['message_id'];
			$is_media = ( 'media' === $entry['type'] );
			$cred_id  = $entry['credential_id'] > 0 ? $entry['credential_id'] : (int) ( $config['credential_id'] ?? 0 );
			if ( $msg_id <= 0 || '' === $chat_id ) {
				continue;
			}
			$method                  = $is_media ? 'editMessageCaption' : 'editMessageText';
			$job_extra               = $extra;
			$job_extra['message_id'] = $msg_id;
			$dedupe                  = 'edit_' . (int) $post_id . '_' . $cred_id . '_' . $msg_id . '_' . md5( $text );

			Uniom_Connect_Queue::push(
				$event . '_edit',
				$chat_id,
				$text,
				$job_extra,
				$dedupe,
				Uniom_Connect_Events::chat_label( $chat_id ),
				$cred_id,
				$method
			);
		}
	}

	/**
	 * Queue channel message deletion when content is trashed or deleted
	 * (only when sync_edits is enabled on the corresponding event).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ) {
		$post_id = (int) $post_id;
		$post    = get_post( $post_id );
		if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
			return;
		}
		$event  = self::event_for_post_type( $post->post_type );
		$config = Uniom_Connect_Settings::get_event( $event );
		if ( empty( $config['sync_edits'] ) ) {
			return;
		}

		$map = self::get_channel_map( $post_id );
		if ( empty( $map ) ) {
			return;
		}

		foreach ( $map as $entry ) {
			$msg_id  = $entry['message_id'];
			$cred_id = $entry['credential_id'];
			$chat_id = $entry['chat_id'];
			if ( $msg_id <= 0 || '' === $chat_id ) {
				continue;
			}
			Uniom_Connect_Queue::push(
				'content_deleted',
				$chat_id,
				'',
				array( 'message_id' => $msg_id ),
				'del_' . $post_id . '_' . $cred_id . '_' . $msg_id,
				Uniom_Connect_Events::chat_label( $chat_id ),
				$cred_id,
				'deleteMessage'
			);
		}
		delete_post_meta( $post_id, self::META_MAP );
	}

	/* ---------------------------------------------------------------------
	 * Channel message map normalization & UI formatting.
	 * ------------------------------------------------------------------- */

	/**
	 * Normalize legacy and multi-account `_uniom_connect_channel_messages` maps.
	 *
	 * Accepts:
	 *  - legacy `$chat_id => int`
	 *  - legacy `$chat_id => array( 'message_id', 'type', 'credential_id' )`
	 *  - v3.1 `"{$cid}:{$chat_id}" => array( 'chat_id', 'message_id', 'type', 'credential_id', 'sent_at' )`
	 *
	 * @param mixed $raw_map Raw postmeta value.
	 * @return array<string,array{key:string,chat_id:string,message_id:int,type:string,credential_id:int,sent_at:int}>
	 */
	public static function normalize_channel_map( $raw_map ) {
		if ( ! is_array( $raw_map ) || empty( $raw_map ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $raw_map as $raw_key => $entry ) {
			$raw_key_str = (string) $raw_key;
			if ( is_array( $entry ) ) {
				$msg_id  = isset( $entry['message_id'] ) ? (int) $entry['message_id'] : 0;
				$type    = ( isset( $entry['type'] ) && 'media' === $entry['type'] ) ? 'media' : 'text';
				$cred_id = isset( $entry['credential_id'] ) ? (int) $entry['credential_id'] : 0;
				$sent_at = isset( $entry['sent_at'] ) ? (int) $entry['sent_at'] : 0;
				if ( ! empty( $entry['chat_id'] ) ) {
					$chat_id = (string) $entry['chat_id'];
				} elseif ( preg_match( '/^(\d+):(.+)$/', $raw_key_str, $m ) ) {
					$chat_id = $m[2];
					if ( $cred_id <= 0 ) {
						$cred_id = (int) $m[1];
					}
				} else {
					$chat_id = $raw_key_str;
				}
			} else {
				$msg_id  = (int) $entry;
				$type    = 'text';
				$cred_id = 0;
				$sent_at = 0;
				if ( preg_match( '/^(\d+):(.+)$/', $raw_key_str, $m ) ) {
					$cred_id = (int) $m[1];
					$chat_id = $m[2];
				} else {
					$chat_id = $raw_key_str;
				}
			}

			if ( $msg_id <= 0 || '' === $chat_id ) {
				continue;
			}

			$normalized[ $raw_key_str ] = array(
				'key'           => $raw_key_str,
				'chat_id'       => $chat_id,
				'message_id'    => $msg_id,
				'type'          => $type,
				'credential_id' => $cred_id,
				'sent_at'       => $sent_at,
			);
		}

		return $normalized;
	}

	/**
	 * Read and normalize stored channel messages for a post/product.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string,array{key:string,chat_id:string,message_id:int,type:string,credential_id:int,sent_at:int}>
	 */
	public static function get_channel_map( $post_id ) {
		$raw = get_post_meta( (int) $post_id, self::META_MAP, true );
		return self::normalize_channel_map( $raw );
	}

	/**
	 * Enrich stored channel messages with human labels, account metadata, and Jalali timestamps.
	 *
	 * @param int $post_id Post ID.
	 * @return array[]
	 */
	public static function format_map_for_ui( $post_id ) {
		$map      = self::get_channel_map( $post_id );
		$accounts = Uniom_Connect_Settings::get_accounts();
		$def_cid  = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$items    = array();

		foreach ( $map as $entry ) {
			$cid   = $entry['credential_id'] > 0 ? $entry['credential_id'] : $def_cid;
			$acct  = isset( $accounts[ (string) $cid ] ) && is_array( $accounts[ (string) $cid ] ) ? $accounts[ (string) $cid ] : array();
			$plat  = isset( $acct['platform'] ) ? (string) $acct['platform'] : (string) Uniom_Connect_Settings::get( 'credential_platform', '' );
			$aname = '';
			if ( ! empty( $acct['display_name'] ) ) {
				$aname = (string) $acct['display_name'];
			} elseif ( ! empty( $acct['bot_identity'] ) ) {
				$aname = (string) $acct['bot_identity'];
			} elseif ( $cid > 0 ) {
				$aname = '#' . $cid;
			}

			$plat_label = '' !== $plat ? Uniom_Connect_Woo::platform_display_name( $plat ) : '';
			if ( '' !== $plat_label && '' !== $aname ) {
				$account_label = $plat_label . ' — ' . $aname;
			} elseif ( '' !== $plat_label ) {
				$account_label = $plat_label;
			} else {
				$account_label = '' !== $aname ? $aname : __( 'Default account', 'uniom-connect' );
			}

			$items[] = array(
				'key'           => $entry['key'],
				'chat_id'       => $entry['chat_id'],
				'chat_label'    => Uniom_Connect_Events::chat_label( $entry['chat_id'] ),
				'message_id'    => $entry['message_id'],
				'type'          => $entry['type'],
				'credential_id' => $cid,
				'account_label' => $account_label,
				'platform'      => $plat,
				'sent_at'       => $entry['sent_at'],
				'sent_at_fmt'   => $entry['sent_at'] > 0 ? Uniom_Connect_Jalali::format_datetime( $entry['sent_at'], true ) : '',
			);
		}

		return $items;
	}

	/* ---------------------------------------------------------------------
	 * Editor Metabox.
	 * ------------------------------------------------------------------- */

	/**
	 * Register sidebar metabox on allowed post types.
	 */
	public static function add_meta_boxes() {
		if ( ! self::can_publish_to_channel() ) {
			return;
		}
		foreach ( self::allowed_post_types() as $post_type ) {
			add_meta_box(
				'uniom-connect-channel-box',
				__( 'Uniom Channel', 'uniom-connect' ),
				array( __CLASS__, 'render_metabox' ),
				$post_type,
				'side',
				'high'
			);
		}
	}

	/**
	 * Render the Uniom Channel sidebar metabox.
	 *
	 * @param WP_Post $post Current post object.
	 */
	public static function render_metabox( $post ) {
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! self::can_publish_to_channel( $post->ID ) ) {
			return;
		}

		if ( ! Uniom_Connect_Settings::is_connected() ) {
			$wizard_url = admin_url( 'admin.php?page=uniom-connect&tab=wizard' );
			?>
			<div class="uniom-mb">
				<p class="uniom-mb-hint">
					<?php esc_html_e( 'Connect your Uniom account to publish posts and products to your messenger channels.', 'uniom-connect' ); ?>
				</p>
				<p class="uniom-mb-actions">
					<a class="button button-primary uniom-mb-send-btn" href="<?php echo esc_url( $wizard_url ); ?>">
						<?php esc_html_e( 'Open Setup Wizard', 'uniom-connect' ); ?>
					</a>
				</p>
			</div>
			<?php
			return;
		}

		$event          = self::event_for_post_type( $post->post_type );
		$config         = Uniom_Connect_Settings::get_event( $event );
		$auto_enabled   = ! empty( $config['enabled'] ) && 'off' !== $config['mode'];
		$skip           = '1' === (string) get_post_meta( $post->ID, self::META_SKIP, true );
		$force          = '1' === (string) get_post_meta( $post->ID, self::META_FORCE, true );
		$auto_checked   = $auto_enabled ? ! $skip : $force;
		$is_published   = ( 'publish' === $post->post_status );
		$sent_items     = self::format_map_for_ui( $post->ID );
		$custom_caption = (string) get_post_meta( $post->ID, self::META_CUSTOM, true );
		$accounts       = Uniom_Connect_Settings::get_accounts();
		$event_cid      = isset( $config['credential_id'] ) ? (int) $config['credential_id'] : 0;
		$target_chats   = Uniom_Connect_Events::target_chats( $event );
		$img            = self::post_image_info( $post );
		$has_thumb      = $img['attachment_id'] > 0;
		$attach_checked = ! empty( $config['send_image'] ) && $has_thumb;
		$notif_url      = admin_url( 'admin.php?page=uniom-connect-notifications' );
		$sent_count_str = Uniom_Connect_Jalali::localize_digits( (string) count( $sent_items ) );

		wp_nonce_field( 'uniom_content_meta', 'uniom_content_meta_nonce' );
		?>
		<input type="hidden" name="uniom_channel_meta_present" value="1" />
		<div class="uniom-mb" id="uniom-channel-metabox" data-post-id="<?php echo esc_attr( $post->ID ); ?>" data-is-published="<?php echo $is_published ? '1' : '0'; ?>">

			<div class="uniom-mb-sent" data-role="sent-wrap" <?php echo empty( $sent_items ) ? 'hidden' : ''; ?>>
				<div class="uniom-mb-sent-head">
					<span class="uniom-mb-badge">
						<span aria-hidden="true">&#10003;</span>
						<span><?php esc_html_e( 'Published', 'uniom-connect' ); ?></span>
						<span class="uniom-mb-badge-count" data-role="sent-count"><?php echo esc_html( $sent_count_str ); ?></span>
					</span>
					<button type="button" class="button button-small" data-action="update-all">
						<?php esc_html_e( 'Update in channel', 'uniom-connect' ); ?>
					</button>
				</div>
				<ul class="uniom-mb-sent-list" data-role="sent-list">
					<?php foreach ( $sent_items as $item ) : ?>
						<li class="uniom-mb-sent-item" data-entry-key="<?php echo esc_attr( $item['key'] ); ?>">
							<div class="uniom-mb-sent-info">
								<strong class="uniom-mb-sent-chat" dir="auto" title="<?php echo esc_attr( $item['chat_id'] ); ?>">
									<?php echo esc_html( $item['chat_label'] ); ?>
								</strong>
								<span class="uniom-mb-sent-meta">
									<?php echo esc_html( $item['account_label'] ); ?>
									<?php if ( '' !== $item['sent_at_fmt'] ) : ?>
										&middot; <?php echo esc_html( $item['sent_at_fmt'] ); ?>
									<?php endif; ?>
								</span>
							</div>
							<div class="uniom-mb-sent-item-actions">
								<button type="button" class="button-link button-link-delete uniom-mb-remove-btn" data-action="delete-entry" data-entry-key="<?php echo esc_attr( $item['key'] ); ?>">
									<?php esc_html_e( 'Remove', 'uniom-connect' ); ?>
								</button>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>

			<?php if ( ! $is_published ) : ?>
				<div class="uniom-mb-section uniom-mb-auto">
					<input type="hidden" name="uniom_auto_field_present" value="1" />
					<label class="uniom-mb-check" for="uniom-mb-auto-channel">
						<input type="checkbox" id="uniom-mb-auto-channel" name="uniom_auto_channel" value="1" <?php checked( $auto_checked ); ?> />
						<span><?php esc_html_e( 'Auto-send to channel when published', 'uniom-connect' ); ?></span>
					</label>
					<?php if ( ! empty( $target_chats ) ) : ?>
						<?php
						$dest_labels = array();
						foreach ( $target_chats as $tc ) {
							$dest_labels[] = Uniom_Connect_Events::chat_label( $tc );
						}
						?>
						<p class="uniom-mb-note">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: comma-separated list of default channel names */
									__( 'Default channels: %s', 'uniom-connect' ),
									implode( ', ', $dest_labels )
								)
							);
							?>
						</p>
					<?php else : ?>
						<p class="uniom-mb-note">
							<?php esc_html_e( 'No default channels configured.', 'uniom-connect' ); ?>
							<a href="<?php echo esc_url( $notif_url ); ?>"><?php esc_html_e( 'Configure in Notifications', 'uniom-connect' ); ?></a>
						</p>
					<?php endif; ?>
				</div>
			<?php else : ?>
				<div class="uniom-mb-section uniom-mb-update-send">
					<label class="uniom-mb-check" for="uniom-mb-send-on-update">
						<input type="checkbox" id="uniom-mb-send-on-update" name="uniom_send_on_update" value="1" />
						<span>
							<?php
							if ( empty( $sent_items ) ) {
								esc_html_e( 'Send to channel when updating', 'uniom-connect' );
							} else {
								esc_html_e( 'Resend to channel when updating', 'uniom-connect' );
							}
							?>
						</span>
					</label>
					<p class="uniom-mb-note">
						<?php
						if ( empty( $sent_items ) ) {
							esc_html_e( 'Check and click Update to publish this item to your channels.', 'uniom-connect' );
						} elseif ( ! empty( $config['sync_edits'] ) ) {
							esc_html_e( 'Edits sync automatically to published channel posts. Check to send a new message on Update.', 'uniom-connect' );
						} else {
							esc_html_e( 'Check and click Update to publish a new message to your channels.', 'uniom-connect' );
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="uniom-mb-section uniom-mb-manual">
				<?php if ( ! $is_published ) : ?>
					<p class="uniom-mb-hint" data-role="draft-hint">
						<?php esc_html_e( 'Publish first to send to channel.', 'uniom-connect' ); ?>
					</p>
				<?php endif; ?>

				<?php if ( ! empty( $accounts ) ) : ?>
					<div class="uniom-mb-field">
						<label class="uniom-mb-label" for="uniom-mb-account">
							<?php esc_html_e( 'Sending account', 'uniom-connect' ); ?>
						</label>
						<select id="uniom-mb-account" class="uniom-mb-select" data-role="account-select">
							<option value="0" <?php selected( $event_cid, 0 ); ?>>
								<?php esc_html_e( 'Default account', 'uniom-connect' ); ?>
							</option>
							<?php foreach ( $accounts as $a ) : ?>
								<?php
								$acid  = isset( $a['credential_id'] ) ? (int) $a['credential_id'] : 0;
								$aplat = isset( $a['platform'] ) ? (string) $a['platform'] : '';
								$aname = ! empty( $a['display_name'] ) ? (string) $a['display_name'] : ( ! empty( $a['bot_identity'] ) ? (string) $a['bot_identity'] : '#' . $acid );
								if ( $acid <= 0 ) {
									continue;
								}
								?>
								<option value="<?php echo esc_attr( $acid ); ?>" <?php selected( $event_cid, $acid ); ?>>
									<?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $aplat ) . ' — ' . $aname ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endif; ?>

				<div class="uniom-mb-field">
					<label class="uniom-mb-label" for="uniom-mb-chat-input">
						<?php esc_html_e( 'Target channels', 'uniom-connect' ); ?>
					</label>
					<div class="uniom-mb-picker" data-role="picker">
						<div class="uniom-mb-chips" data-role="chips"></div>
						<div class="uniom-mb-picker-row">
							<input type="text" id="uniom-mb-chat-input" class="uniom-mb-input" data-role="manual-input" dir="auto" placeholder="<?php esc_attr_e( '@channel / ID', 'uniom-connect' ); ?>" />
							<button type="button" class="button button-small" data-action="add-chat"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
							<button type="button" class="button button-small" data-action="browse-dialogs" aria-expanded="false"><?php esc_html_e( 'Browse', 'uniom-connect' ); ?></button>
						</div>
						<div class="uniom-mb-dropdown" data-role="dropdown" hidden></div>
					</div>
				</div>

				<div class="uniom-mb-field">
					<label class="uniom-mb-check" for="uniom-mb-attach-img">
						<input type="checkbox" id="uniom-mb-attach-img" data-role="attach-image" value="1" <?php checked( $attach_checked ); ?> />
						<span><?php esc_html_e( 'Attach featured image', 'uniom-connect' ); ?></span>
					</label>
					<?php if ( ! $has_thumb ) : ?>
						<p class="uniom-mb-note">
							<?php esc_html_e( 'No featured image set on this item.', 'uniom-connect' ); ?>
						</p>
					<?php endif; ?>
				</div>

				<details class="uniom-mb-details" <?php echo '' !== $custom_caption ? 'open' : ''; ?>>
					<summary><?php esc_html_e( 'Custom message (optional)', 'uniom-connect' ); ?></summary>
					<div class="uniom-mb-details-body">
						<label for="uniom-mb-custom-text" class="screen-reader-text">
							<?php esc_html_e( 'Custom message', 'uniom-connect' ); ?>
						</label>
						<textarea id="uniom-mb-custom-text" name="uniom_custom_caption" class="uniom-mb-textarea" data-role="custom-text" rows="4" dir="auto" placeholder="<?php esc_attr_e( 'Leave blank to use the default notification template.', 'uniom-connect' ); ?>"><?php echo esc_textarea( $custom_caption ); ?></textarea>
					</div>
				</details>

				<div class="uniom-mb-actions">
					<button type="button" class="button button-primary uniom-mb-send-btn" data-action="send-now" <?php disabled( ! $is_published ); ?>>
						<?php echo ! empty( $sent_items ) ? esc_html__( 'Resend to channel', 'uniom-connect' ) : esc_html__( 'Send to channel', 'uniom-connect' ); ?>
					</button>
					<button type="button" class="button uniom-mb-preview-btn" data-action="preview-msg" aria-expanded="false" <?php disabled( (int) $post->ID <= 0 ); ?>>
						<?php esc_html_e( 'Preview', 'uniom-connect' ); ?>
					</button>
				</div>

				<div class="uniom-mb-preview" data-role="preview-box" hidden>
					<div class="uniom-mb-preview-head">
						<span class="uniom-mb-preview-badge" data-role="preview-img-badge"></span>
						<span class="uniom-mb-preview-chars" data-role="preview-chars"></span>
					</div>
					<div class="uniom-mb-preview-bubble" data-role="preview-text" dir="auto"></div>
				</div>

				<div class="uniom-mb-status" data-role="status" role="status" aria-live="polite" hidden></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Save metabox preferences (auto-send skip/force flag & optional custom caption).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public static function save_metabox_meta( $post_id, $post ) {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified immediately below.
		if ( empty( $_POST['uniom_channel_meta_present'] ) ) {
			return;
		}
		if ( ! isset( $_POST['uniom_content_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uniom_content_meta_nonce'] ) ), 'uniom_content_meta' ) ) {
			return;
		}
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return;
		}
		if ( ! self::can_publish_to_channel( $post_id ) ) {
			return;
		}

		if ( isset( $_POST['uniom_custom_caption'] ) ) {
			$raw_custom = wp_check_invalid_utf8( (string) wp_unslash( $_POST['uniom_custom_caption'] ) );
			$custom     = self::sanitize_caption_html( $raw_custom );
			if ( '' !== $custom ) {
				update_post_meta( $post_id, self::META_CUSTOM, $custom );
			} else {
				delete_post_meta( $post_id, self::META_CUSTOM );
			}
		}

		if ( 'publish' === $post->post_status && ! empty( $_POST['uniom_send_on_update'] ) ) {
			delete_post_meta( $post_id, self::META_SKIP );
			update_post_meta( $post_id, self::META_FORCE, '1' );
			self::$pending_publish[ (int) $post_id ] = true;
		}

		if ( ! empty( $_POST['uniom_auto_field_present'] ) ) {
			$event        = self::event_for_post_type( $post->post_type );
			$config       = Uniom_Connect_Settings::get_event( $event );
			$auto_enabled = ! empty( $config['enabled'] ) && 'off' !== $config['mode'];
			$checked      = ! empty( $_POST['uniom_auto_channel'] );

			if ( $auto_enabled ) {
				delete_post_meta( $post_id, self::META_FORCE );
				if ( $checked ) {
					delete_post_meta( $post_id, self::META_SKIP );
				} else {
					update_post_meta( $post_id, self::META_SKIP, '1' );
				}
			} else {
				delete_post_meta( $post_id, self::META_SKIP );
				if ( $checked ) {
					update_post_meta( $post_id, self::META_FORCE, '1' );
				} else {
					delete_post_meta( $post_id, self::META_FORCE );
				}
			}
		}
	}

	/**
	 * Enqueue metabox & status-column assets strictly on allowed post edit/list screens.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php', 'edit.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, self::allowed_post_types(), true ) ) {
			return;
		}

		wp_enqueue_style(
			'uniom-connect-metabox',
			UNIOM_CONNECT_URL . 'admin/css/uniom-metabox.css',
			array(),
			UNIOM_CONNECT_VERSION
		);

		if ( 'edit.php' === $hook ) {
			return;
		}

		$post_id = 0;
		if ( isset( $GLOBALS['post'] ) && is_a( $GLOBALS['post'], 'WP_Post' ) ) {
			$post_id = (int) $GLOBALS['post']->ID;
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		}

		if ( ! self::can_publish_to_channel( $post_id ) || ! Uniom_Connect_Settings::is_connected() ) {
			return;
		}

		wp_enqueue_script(
			'uniom-connect-metabox',
			UNIOM_CONNECT_URL . 'admin/js/uniom-metabox.js',
			array( 'jquery' ),
			UNIOM_CONNECT_VERSION,
			true
		);

		$event        = self::event_for_post_type( $screen->post_type );
		$config       = Uniom_Connect_Settings::get_event( $event );
		$event_cid    = isset( $config['credential_id'] ) ? (int) $config['credential_id'] : 0;
		$default_cid  = $event_cid > 0 ? $event_cid : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$target_chats = Uniom_Connect_Events::target_chats( $event );

		$initial_chats = array();
		foreach ( $target_chats as $cid ) {
			$initial_chats[] = array(
				'id'    => (string) $cid,
				'label' => Uniom_Connect_Events::chat_label( (string) $cid ),
			);
		}

		wp_localize_script(
			'uniom-connect-metabox',
			'UniomMetabox',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'uniom_admin' ),
				'postId'       => $post_id,
				'defaultCid'   => $default_cid,
				'initialChats' => $initial_chats,
				'initialSent'  => $post_id > 0 ? self::format_map_for_ui( $post_id ) : array(),
				'isFa'         => Uniom_Connect_Jalali::is_persian(),
				'i18n'         => array(
					'send'          => __( 'Send to channel', 'uniom-connect' ),
					'resend'        => __( 'Resend to channel', 'uniom-connect' ),
					'sending'       => __( 'Sending…', 'uniom-connect' ),
					'updating'      => __( 'Updating…', 'uniom-connect' ),
					'removing'      => __( 'Removing…', 'uniom-connect' ),
					'loading'       => __( 'Loading chats…', 'uniom-connect' ),
					'failed'        => __( 'Request failed. Please try again.', 'uniom-connect' ),
					'remove'        => __( 'Remove', 'uniom-connect' ),
					'confirmRemove' => __( 'Confirm remove', 'uniom-connect' ),
					'cancel'        => __( 'Cancel', 'uniom-connect' ),
					'filterChats'   => __( 'Filter channels & chats…', 'uniom-connect' ),
					'noDialogs'     => __( 'No chats found. Enter a @channel or chat ID manually.', 'uniom-connect' ),
					'noMatches'     => __( 'No matching chats.', 'uniom-connect' ),
					'noChatsError'  => __( 'Add at least one target channel first.', 'uniom-connect' ),
					'removeChip'    => __( 'Remove', 'uniom-connect' ),
					'emptyChips'    => __( 'No target channels selected.', 'uniom-connect' ),
					'preview'       => __( 'Preview', 'uniom-connect' ),
					'hidePreview'   => __( 'Hide preview', 'uniom-connect' ),
					'previewLoading'=> __( 'Loading preview…', 'uniom-connect' ),
					'withImage'     => __( 'With featured image', 'uniom-connect' ),
					'textOnly'      => __( 'Text only', 'uniom-connect' ),
					'charsLabel'    => __( 'chars', 'uniom-connect' ),
				),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Editor Metabox AJAX Handlers.
	 * ------------------------------------------------------------------- */

	/**
	 * Immediately send a published post/product to selected channels.
	 */
	public static function ajax_send() {
		check_ajax_referer( 'uniom_admin', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! self::can_publish_to_channel( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
		if ( ! Uniom_Connect_Settings::is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'Connect your Uniom account first.', 'uniom-connect' ) ) );
		}

		$post = get_post( $post_id );
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'uniom-connect' ) ) );
		}
		if ( 'publish' !== $post->post_status ) {
			wp_send_json_error( array( 'message' => __( 'Publish this item before sending it to a channel.', 'uniom-connect' ) ) );
		}

		self::maybe_cache_posted_labels();

		$event  = self::event_for_post_type( $post->post_type );
		$config = Uniom_Connect_Settings::get_event( $event );

		$raw_chats = array();
		if ( isset( $_POST['chats'] ) ) {
			if ( is_array( $_POST['chats'] ) ) {
				$raw_chats = wp_unslash( $_POST['chats'] );
			} else {
				$raw_chats = preg_split( '/[\r\n,]+/', (string) wp_unslash( $_POST['chats'] ) );
			}
		}

		$chats = array();
		foreach ( (array) $raw_chats as $rc ) {
			$canon = Uniom_Connect_Api::canonicalize_chat_id( (string) $rc );
			if ( '' !== $canon ) {
				$chats[] = $canon;
			}
		}
		$chats = array_values( array_unique( $chats ) );

		if ( empty( $chats ) ) {
			$chats = Uniom_Connect_Events::target_chats( $event );
		}
		if ( empty( $chats ) ) {
			wp_send_json_error( array( 'message' => __( 'Add at least one target channel first.', 'uniom-connect' ) ) );
		}

		$cred_id = isset( $_POST['credential_id'] ) ? max( 0, (int) $_POST['credential_id'] ) : 0;
		if ( $cred_id <= 0 && ! empty( $config['credential_id'] ) ) {
			$cred_id = (int) $config['credential_id'];
		}

		$attach_image = ! empty( $_POST['attach_image'] );
		$custom_raw   = isset( $_POST['custom_text'] ) ? wp_check_invalid_utf8( (string) wp_unslash( $_POST['custom_text'] ) ) : '';
		$custom       = self::sanitize_caption_html( $custom_raw );

		$data = self::post_payload_data( $post );
		$tpl  = '' !== $custom ? $custom : (string) $config['template_team'];
		$text = Uniom_Connect_Templates::render( $tpl, $data );
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'Message text is empty.', 'uniom-connect' ) ) );
		}

		$extra     = Uniom_Connect_Events::send_extras( $config, $data );
		$method    = 'sendMessage';
		$media_url = '';
		$meta      = array( 'post_id' => $post_id );

		if ( $attach_image ) {
			$img = self::post_image_info( $post );
			if ( $img['attachment_id'] > 0 || '' !== $img['photo_url'] ) {
				$method                = 'sendPhoto';
				$media_url             = $img['photo_url'];
				$meta['attachment_id'] = $img['attachment_id'];
			}
		}

		$sent_count      = 0;
		$failed_count    = 0;
		$uncertain_count = 0;
		$errors          = array();

		foreach ( $chats as $chat_id ) {
			$label = Uniom_Connect_Events::chat_label( $chat_id );
			$res   = Uniom_Connect_Queue::send_now( $event, $chat_id, $text, $extra, $label, $cred_id, $method, $media_url, $meta );
			if ( ! empty( $res['ok'] ) ) {
				$sent_count++;
			} else {
				$failed_count++;
				if ( ! empty( $res['uncertain'] ) ) {
					$uncertain_count++;
				}
				$err_text = ! empty( $res['error'] ) ? (string) $res['error'] : __( 'Send failed.', 'uniom-connect' );
				$errors[] = ( $label !== $chat_id ? $label : $chat_id ) . ': ' . $err_text;
			}
		}

		$items = self::format_map_for_ui( $post_id );

		if ( $sent_count > 0 && 0 === $failed_count ) {
			wp_send_json_success(
				array(
					'message'      => sprintf(
						/* translators: %s: localized number of channels */
						_n( 'Sent to %s channel.', 'Sent to %s channels.', $sent_count, 'uniom-connect' ),
						Uniom_Connect_Jalali::localize_digits( (string) $sent_count )
					),
					'sent_count'   => $sent_count,
					'failed_count' => 0,
					'errors'       => array(),
					'items'        => $items,
				)
			);
		}

		if ( $sent_count > 0 ) {
			wp_send_json_success(
				array(
					'message'      => sprintf(
						/* translators: 1: sent count, 2: failed count */
						__( 'Sent to %1$s channel(s); %2$s failed.', 'uniom-connect' ),
						Uniom_Connect_Jalali::localize_digits( (string) $sent_count ),
						Uniom_Connect_Jalali::localize_digits( (string) $failed_count )
					),
					'sent_count'   => $sent_count,
					'failed_count' => $failed_count,
					'errors'       => $errors,
					'items'        => $items,
				)
			);
		}

		$fail_msg = ! empty( $errors[0] )
			? $errors[0]
			: ( $uncertain_count > 0
				? __( 'Delivery outcome unknown (gateway timeout). Check channel before retrying.', 'uniom-connect' )
				: __( 'Failed to send to channel.', 'uniom-connect' ) );

		wp_send_json_error(
			array(
				'message'      => $fail_msg,
				'sent_count'   => 0,
				'failed_count' => $failed_count,
				'errors'       => $errors,
				'items'        => $items,
			)
		);
	}

	/**
	 * Update already-sent channel messages in place (editMessageCaption / editMessageText).
	 */
	public static function ajax_update() {
		check_ajax_referer( 'uniom_admin', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! self::can_publish_to_channel( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$post = get_post( $post_id );
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'uniom-connect' ) ) );
		}

		$entry_key = isset( $_POST['entry_key'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_key'] ) ) : '';
		$map       = self::get_channel_map( $post_id );
		$targets   = array();

		if ( '' !== $entry_key ) {
			if ( isset( $map[ $entry_key ] ) ) {
				$targets[] = $map[ $entry_key ];
			}
		} else {
			$targets = array_values( $map );
		}

		if ( empty( $targets ) ) {
			wp_send_json_error( array( 'message' => __( 'No published channel messages found to update.', 'uniom-connect' ) ) );
		}

		$event  = self::event_for_post_type( $post->post_type );
		$config = Uniom_Connect_Settings::get_event( $event );
		$data   = self::post_payload_data( $post );

		if ( isset( $_POST['custom_text'] ) ) {
			$custom = self::sanitize_caption_html( wp_check_invalid_utf8( (string) wp_unslash( $_POST['custom_text'] ) ) );
		} else {
			$custom = trim( (string) get_post_meta( $post_id, self::META_CUSTOM, true ) );
		}

		$tpl  = '' !== $custom ? $custom : (string) $config['template_team'];
		$text = Uniom_Connect_Templates::render( $tpl, $data );
		if ( '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'Message text is empty.', 'uniom-connect' ) ) );
		}

		$extra         = Uniom_Connect_Events::send_extras( $config, $data );
		$updated_count = 0;
		$errors        = array();

		foreach ( $targets as $entry ) {
			$method                  = ( 'media' === $entry['type'] ) ? 'editMessageCaption' : 'editMessageText';
			$job_extra               = $extra;
			$job_extra['message_id'] = $entry['message_id'];
			$label                   = Uniom_Connect_Events::chat_label( $entry['chat_id'] );
			$cred_id                 = $entry['credential_id'] > 0 ? $entry['credential_id'] : (int) ( $config['credential_id'] ?? 0 );

			$res = Uniom_Connect_Queue::send_now( $event . '_edit', $entry['chat_id'], $text, $job_extra, $label, $cred_id, $method, '', array() );
			if ( ! empty( $res['ok'] ) || ( ! empty( $res['error'] ) && false !== stripos( (string) $res['error'], 'not modified' ) ) ) {
				$updated_count++;
			} else {
				$errors[] = ( $label !== $entry['chat_id'] ? $label : $entry['chat_id'] ) . ': ' . ( ! empty( $res['error'] ) ? (string) $res['error'] : __( 'Update failed.', 'uniom-connect' ) );
			}
		}

		$items = self::format_map_for_ui( $post_id );

		if ( $updated_count > 0 ) {
			$msg = empty( $errors )
				? sprintf(
					/* translators: %s: localized count of updated channel messages */
					_n( 'Updated %s channel message.', 'Updated %s channel messages.', $updated_count, 'uniom-connect' ),
					Uniom_Connect_Jalali::localize_digits( (string) $updated_count )
				)
				: sprintf(
					/* translators: 1: updated count, 2: failed count */
					__( 'Updated %1$s message(s); %2$s failed.', 'uniom-connect' ),
					Uniom_Connect_Jalali::localize_digits( (string) $updated_count ),
					Uniom_Connect_Jalali::localize_digits( (string) count( $errors ) )
				);

			wp_send_json_success(
				array(
					'message'       => $msg,
					'updated_count' => $updated_count,
					'errors'        => $errors,
					'items'         => $items,
				)
			);
		}

		wp_send_json_error(
			array(
				'message'       => ! empty( $errors[0] ) ? $errors[0] : __( 'Failed to update channel messages.', 'uniom-connect' ),
				'updated_count' => 0,
				'errors'        => $errors,
				'items'         => $items,
			)
		);
	}

	/**
	 * Delete one or all channel messages for a post/product and remove them from META_MAP.
	 */
	public static function ajax_delete() {
		check_ajax_referer( 'uniom_admin', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! self::can_publish_to_channel( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$post = get_post( $post_id );
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'uniom-connect' ) ) );
		}

		$entry_key = isset( $_POST['entry_key'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_key'] ) ) : '';
		$raw_map   = get_post_meta( $post_id, self::META_MAP, true );
		if ( ! is_array( $raw_map ) ) {
			$raw_map = array();
		}
		$norm_map = self::normalize_channel_map( $raw_map );
		$targets  = array();

		if ( '' !== $entry_key ) {
			if ( isset( $norm_map[ $entry_key ] ) ) {
				$targets[] = $norm_map[ $entry_key ];
			}
		} else {
			$targets = array_values( $norm_map );
		}

		if ( empty( $targets ) ) {
			wp_send_json_success(
				array(
					'message'       => __( 'Channel entry removed.', 'uniom-connect' ),
					'deleted_count' => 0,
					'items'         => self::format_map_for_ui( $post_id ),
				)
			);
		}

		$deleted_count = 0;
		$errors        = array();

		foreach ( $targets as $entry ) {
			$label = Uniom_Connect_Events::chat_label( $entry['chat_id'] );
			$res   = Uniom_Connect_Queue::send_now(
				'content_deleted',
				$entry['chat_id'],
				'',
				array( 'message_id' => $entry['message_id'] ),
				$label,
				$entry['credential_id'],
				'deleteMessage',
				'',
				array()
			);

			$err_low   = strtolower( (string) ( $res['error'] ?? '' ) );
			$not_found = ( '' !== $err_low ) && (
				false !== strpos( $err_low, 'not found' )
				|| false !== strpos( $err_low, 'already deleted' )
				|| false !== strpos( $err_low, 'message to delete' )
				|| false !== strpos( $err_low, 'message_id_invalid' )
			);

			if ( ! empty( $res['ok'] ) || $not_found ) {
				unset( $raw_map[ $entry['key'] ] );
				$deleted_count++;
			} else {
				$errors[] = ( $label !== $entry['chat_id'] ? $label : $entry['chat_id'] ) . ': ' . ( ! empty( $res['error'] ) ? (string) $res['error'] : __( 'Delete failed.', 'uniom-connect' ) );
			}
		}

		if ( empty( $raw_map ) ) {
			delete_post_meta( $post_id, self::META_MAP );
		} else {
			update_post_meta( $post_id, self::META_MAP, $raw_map );
		}

		$items = self::format_map_for_ui( $post_id );

		if ( $deleted_count > 0 ) {
			wp_send_json_success(
				array(
					'message'       => sprintf(
						/* translators: %s: localized deleted count */
						_n( 'Removed %s channel message.', 'Removed %s channel messages.', $deleted_count, 'uniom-connect' ),
						Uniom_Connect_Jalali::localize_digits( (string) $deleted_count )
					),
					'deleted_count' => $deleted_count,
					'errors'        => $errors,
					'items'         => $items,
				)
			);
		}

		wp_send_json_error(
			array(
				'message'       => ! empty( $errors[0] ) ? $errors[0] : __( 'Failed to remove channel message.', 'uniom-connect' ),
				'deleted_count' => 0,
				'errors'        => $errors,
				'items'         => $items,
			)
		);
	}

	/**
	 * Fetch dialogs for the metabox target channel picker (channels sorted first).
	 */
	public static function ajax_dialogs() {
		check_ajax_referer( 'uniom_admin', 'nonce' );

		if ( ! self::can_publish_to_channel( 0 ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$cred_id = isset( $_POST['credential_id'] ) ? max( 0, (int) $_POST['credential_id'] ) : 0;
		if ( $cred_id <= 0 ) {
			$cred_id = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		}
		$query = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';

		$dialogs = Uniom_Connect_Api::for_credential( $cred_id )->get_dialogs( 100, $query );
		if ( is_wp_error( $dialogs ) ) {
			wp_send_json_error( array( 'message' => $dialogs->get_error_message() ) );
		}

		Uniom_Connect_Events::cache_chat_index( $dialogs );

		$items = array();
		$idx   = 0;
		foreach ( (array) $dialogs as $d ) {
			if ( ! is_array( $d ) || ! isset( $d['id'] ) ) {
				continue;
			}
			$id       = (string) $d['id'];
			$username = isset( $d['username'] ) ? ltrim( trim( (string) $d['username'] ), '@' ) : '';
			$label    = '';
			if ( ! empty( $d['title'] ) ) {
				$label = (string) $d['title'];
			} elseif ( ! empty( $d['first_name'] ) ) {
				$label = trim( $d['first_name'] . ' ' . ( isset( $d['last_name'] ) ? $d['last_name'] : '' ) );
			} elseif ( '' !== $username ) {
				$label = '@' . $username;
			} else {
				$label = $id;
			}

			$type = isset( $d['type'] ) ? sanitize_key( strtolower( (string) $d['type'] ) ) : 'private';
			if ( 'channel' === $type ) {
				$rank       = 0;
				$type_label = __( 'Channel', 'uniom-connect' );
			} elseif ( 'supergroup' === $type || 'group' === $type ) {
				$rank       = 1;
				$type_label = __( 'Group', 'uniom-connect' );
			} else {
				$rank       = 2;
				$type_label = __( 'Private', 'uniom-connect' );
			}

			$items[] = array(
				'id'         => $id,
				'label'      => $label,
				'type'       => $type,
				'type_label' => $type_label,
				'username'   => $username,
				'_rank'      => $rank,
				'_idx'       => $idx++,
			);
		}

		usort(
			$items,
			static function ( $a, $b ) {
				if ( $a['_rank'] !== $b['_rank'] ) {
					return $a['_rank'] - $b['_rank'];
				}
				return $a['_idx'] - $b['_idx'];
			}
		);

		$clean = array();
		foreach ( $items as $it ) {
			unset( $it['_rank'], $it['_idx'] );
			$clean[] = $it;
		}

		wp_send_json_success( array( 'dialogs' => $clean ) );
	}

	/**
	 * Render a live preview of the channel message for this post/product without sending.
	 */
	public static function ajax_preview() {
		check_ajax_referer( 'uniom_admin', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? (int) $_POST['post_id'] : 0;
		if ( ! self::can_publish_to_channel( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$post = get_post( $post_id );
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Item not found.', 'uniom-connect' ) ) );
		}

		$event  = self::event_for_post_type( $post->post_type );
		$config = Uniom_Connect_Settings::get_event( $event );
		$data   = self::post_payload_data( $post );

		if ( isset( $_POST['custom_text'] ) ) {
			$custom = self::sanitize_caption_html( wp_check_invalid_utf8( (string) wp_unslash( $_POST['custom_text'] ) ) );
		} else {
			$custom = trim( (string) get_post_meta( $post_id, self::META_CUSTOM, true ) );
		}

		$tpl     = '' !== $custom ? $custom : (string) $config['template_team'];
		$preview = Uniom_Connect_Templates::render( $tpl, $data, '' );
		$preview = wp_strip_all_tags( $preview );

		$attach_image = array_key_exists( 'attach_image', $_POST )
			? ! empty( $_POST['attach_image'] )
			: ! empty( $config['send_image'] );
		$img          = self::post_image_info( $post );
		$has_image    = $attach_image && ( $img['attachment_id'] > 0 || '' !== $img['photo_url'] );

		if ( $has_image ) {
			$preview = Uniom_Connect_Api::safe_caption( $preview, '', 1024 );
		}

		$char_count = function_exists( 'mb_strlen' ) ? (int) mb_strlen( $preview, 'UTF-8' ) : strlen( $preview );

		wp_send_json_success(
			array(
				'preview'    => $preview,
				'has_image'  => $has_image,
				'char_count' => $char_count,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Quick Row Action, Bulk Actions & List Table Status Column.
	 * ------------------------------------------------------------------- */

	/**
	 * Add quick "Send to channel" row action on published posts & products.
	 *
	 * @param array   $actions Existing row actions.
	 * @param WP_Post $post    Current row post.
	 * @return array
	 */
	public static function add_row_action( $actions, $post ) {
		if ( ! $post || ! is_a( $post, 'WP_Post' ) || 'publish' !== $post->post_status ) {
			return $actions;
		}
		if ( ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
			return $actions;
		}
		if ( ! Uniom_Connect_Settings::is_connected() || ! self::can_publish_to_channel( $post->ID ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=uniom_send_single_post&post_id=' . (int) $post->ID ),
			'uniom_send_single_' . (int) $post->ID
		);

		$actions['uniom_send'] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Send to channel', 'uniom-connect' ) . '</a>';
		return $actions;
	}

	/**
	 * Handle single-post "Send to channel" row action via admin-post.php.
	 */
	public static function handle_single_row_send() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified on next line via check_admin_referer.
		$post_id = isset( $_GET['post_id'] ) ? (int) $_GET['post_id'] : 0;
		check_admin_referer( 'uniom_send_single_' . $post_id );

		if ( ! self::can_publish_to_channel( $post_id ) || ! Uniom_Connect_Settings::is_connected() ) {
			wp_die( esc_html__( 'Permission denied.', 'uniom-connect' ), 403 );
		}

		$post         = get_post( $post_id );
		$pt           = ( $post && is_a( $post, 'WP_Post' ) ) ? $post->post_type : 'post';
		$fallback_url = admin_url( 'edit.php' . ( 'post' !== $pt ? '?post_type=' . rawurlencode( $pt ) : '' ) );
		$referer      = wp_get_referer();
		$redirect     = $referer ? $referer : $fallback_url;
		$redirect     = remove_query_arg( array( 'uniom_bulk_sent', 'uniom_bulk_skipped', 'uniom_bulk_err' ), $redirect );

		if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) || 'publish' !== $post->post_status ) {
			wp_safe_redirect( add_query_arg( 'uniom_bulk_skipped', 1, $redirect ) );
			exit;
		}

		$event = self::event_for_post_type( $post->post_type );
		if ( empty( Uniom_Connect_Events::target_chats( $event ) ) ) {
			wp_safe_redirect( add_query_arg( 'uniom_bulk_err', 'no_channels', $redirect ) );
			exit;
		}

		$data   = self::post_payload_data( $post );
		$img    = self::post_image_info( $post );
		$custom = trim( (string) get_post_meta( $post_id, self::META_CUSTOM, true ) );

		$opts = array(
			'force_enabled' => true,
			'override_mode' => 'channel',
			'dedupe'        => '',
			'photo_url'     => $img['photo_url'],
			'attachment_id' => $img['attachment_id'],
			'post_id'       => $post_id,
		);
		if ( '' !== $custom ) {
			$opts['override_team_template'] = $custom;
		}

		$res = Uniom_Connect_Events::dispatch( $event, $data, $opts );
		if ( ! empty( $res['queued'] ) ) {
			if ( Uniom_Connect_Settings::get( 'queue_enabled', true ) ) {
				Uniom_Connect_Queue::process( max( 5, (int) $res['queued'] ) );
			}
			wp_safe_redirect( add_query_arg( 'uniom_bulk_sent', 1, $redirect ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'uniom_bulk_skipped', 1, $redirect ) );
		exit;
	}

	/**
	 * Register "Send to Uniom channel" bulk action.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array
	 */
	public static function register_bulk_action( $actions ) {
		if ( self::can_publish_to_channel() && Uniom_Connect_Settings::is_connected() ) {
			$actions['uniom_send_to_channel'] = __( 'Send to Uniom channel', 'uniom-connect' );
		}
		return $actions;
	}

	/**
	 * Handle "Send to Uniom channel" bulk action.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $doaction    Bulk action name.
	 * @param array  $post_ids    Selected post IDs.
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $doaction, $post_ids ) {
		if ( 'uniom_send_to_channel' !== $doaction ) {
			return $redirect_to;
		}

		$redirect_to = remove_query_arg( array( 'uniom_bulk_sent', 'uniom_bulk_skipped', 'uniom_bulk_err' ), $redirect_to );

		if ( ! self::can_publish_to_channel() || ! Uniom_Connect_Settings::is_connected() ) {
			return $redirect_to;
		}

		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $post_ids ) ) ) );
		if ( empty( $ids ) ) {
			return $redirect_to;
		}

		$screen    = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$screen_pt = ( $screen && ! empty( $screen->post_type ) ) ? sanitize_key( (string) $screen->post_type ) : '';
		if ( '' === $screen_pt ) {
			$first     = get_post( $ids[0] );
			$screen_pt = ( $first && is_a( $first, 'WP_Post' ) ) ? $first->post_type : 'post';
		}

		$default_event = self::event_for_post_type( $screen_pt );
		if ( empty( Uniom_Connect_Events::target_chats( $default_event ) ) ) {
			return add_query_arg( 'uniom_bulk_err', 'no_channels', $redirect_to );
		}

		$sent    = 0;
		$skipped = 0;

		foreach ( $ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post || ! is_a( $post, 'WP_Post' ) || ! in_array( $post->post_type, self::allowed_post_types(), true ) ) {
				$skipped++;
				continue;
			}
			if ( ! self::can_publish_to_channel( $pid ) || 'publish' !== $post->post_status ) {
				$skipped++;
				continue;
			}

			$event = self::event_for_post_type( $post->post_type );
			if ( empty( Uniom_Connect_Events::target_chats( $event ) ) ) {
				return add_query_arg( 'uniom_bulk_err', 'no_channels', $redirect_to );
			}

			$data   = self::post_payload_data( $post );
			$img    = self::post_image_info( $post );
			$custom = trim( (string) get_post_meta( $pid, self::META_CUSTOM, true ) );

			$opts = array(
				'force_enabled' => true,
				'override_mode' => 'channel',
				'dedupe'        => '',
				'photo_url'     => $img['photo_url'],
				'attachment_id' => $img['attachment_id'],
				'post_id'       => $pid,
			);
			if ( '' !== $custom ) {
				$opts['override_team_template'] = $custom;
			}

			$res = Uniom_Connect_Events::dispatch( $event, $data, $opts );
			if ( ! empty( $res['queued'] ) ) {
				$sent++;
			} else {
				$skipped++;
			}
		}

		return add_query_arg(
			array(
				'uniom_bulk_sent'    => $sent,
				'uniom_bulk_skipped' => $skipped,
			),
			$redirect_to
		);
	}

	/**
	 * Display dismissible admin notice after bulk channel dispatch.
	 */
	public static function render_bulk_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'edit' !== $screen->base || empty( $screen->post_type ) || ! in_array( $screen->post_type, self::allowed_post_types(), true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$err = isset( $_GET['uniom_bulk_err'] ) ? sanitize_key( wp_unslash( $_GET['uniom_bulk_err'] ) ) : '';
		if ( 'no_channels' === $err ) {
			$notif_url = admin_url( 'admin.php?page=uniom-connect-notifications' );
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__( 'Uniom Connect: No target channels are configured for broadcasting.', 'uniom-connect' ),
				esc_url( $notif_url ),
				esc_html__( 'Configure default channels in Notifications', 'uniom-connect' )
			);
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['uniom_bulk_sent'] ) && ! isset( $_GET['uniom_bulk_skipped'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$sent = isset( $_GET['uniom_bulk_sent'] ) ? max( 0, (int) $_GET['uniom_bulk_sent'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$skipped = isset( $_GET['uniom_bulk_skipped'] ) ? max( 0, (int) $_GET['uniom_bulk_skipped'] ) : 0;

		$sent_str    = Uniom_Connect_Jalali::localize_digits( (string) $sent );
		$skipped_str = Uniom_Connect_Jalali::localize_digits( (string) $skipped );

		if ( $sent > 0 && $skipped > 0 ) {
			$msg = sprintf(
				/* translators: 1: queued items count, 2: skipped items count */
				__( 'Uniom Connect: Queued %1$s item(s) for channel publishing (%2$s draft or unpublished item(s) skipped).', 'uniom-connect' ),
				$sent_str,
				$skipped_str
			);
			$cls = 'notice-success';
		} elseif ( $sent > 0 ) {
			$msg = sprintf(
				/* translators: %s: queued items count */
				_n(
					'Uniom Connect: Queued %s item for channel publishing.',
					'Uniom Connect: Queued %s items for channel publishing.',
					$sent,
					'uniom-connect'
				),
				$sent_str
			);
			$cls = 'notice-success';
		} else {
			$msg = sprintf(
				/* translators: %s: skipped items count */
				__( 'Uniom Connect: No published items were queued (%s unpublished item(s) skipped).', 'uniom-connect' ),
				$skipped_str
			);
			$cls = 'notice-warning';
		}

		printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $cls ), esc_html( $msg ) );
	}

	/**
	 * Add "Channel" status column to post/product list tables.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public static function add_status_column( $columns ) {
		$out      = array();
		$inserted = false;
		foreach ( (array) $columns as $key => $label ) {
			if ( 'date' === $key && ! $inserted ) {
				$out['uniom_channel'] = __( 'Channel', 'uniom-connect' );
				$inserted             = true;
			}
			$out[ $key ] = $label;
		}
		if ( ! $inserted ) {
			$out['uniom_channel'] = __( 'Channel', 'uniom-connect' );
		}
		return $out;
	}

	/**
	 * Render "Channel" status column cell.
	 *
	 * @param string $column  Column slug.
	 * @param int    $post_id Post ID.
	 */
	public static function render_status_column( $column, $post_id ) {
		if ( 'uniom_channel' !== $column ) {
			return;
		}
		$map = self::get_channel_map( $post_id );
		if ( empty( $map ) ) {
			echo '<span class="uniom-col-none" aria-label="' . esc_attr__( 'Not sent to channel', 'uniom-connect' ) . '">&mdash;</span>';
			return;
		}
		$labels = array();
		foreach ( $map as $entry ) {
			$labels[] = Uniom_Connect_Events::chat_label( $entry['chat_id'] );
		}
		$labels  = array_values( array_unique( $labels ) );
		$count   = count( $map );
		$num_str = Uniom_Connect_Jalali::localize_digits( (string) $count );
		$tooltip = implode( ', ', $labels );

		printf(
			'<span class="uniom-col-badge" title="%s">&#10003; %s</span>',
			esc_attr( $tooltip ),
			esc_html( $num_str )
		);
	}

	/* ---------------------------------------------------------------------
	 * Internal Helpers.
	 * ------------------------------------------------------------------- */

	/**
	 * Map post type to its Uniom event key.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	private static function event_for_post_type( $post_type ) {
		return ( 'product' === $post_type ) ? 'product_published' : 'post_published';
	}

	/**
	 * Build template placeholder data for a post or WooCommerce product.
	 *
	 * @param WP_Post $post Post object.
	 * @return array
	 */
	private static function post_payload_data( $post ) {
		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product && is_a( $product, 'WC_Product' ) ) {
				return Uniom_Connect_Templates::product_data( $product );
			}
		}
		return Uniom_Connect_Templates::post_data( $post );
	}

	/**
	 * Resolve attachment_id and large image URL for a post or WooCommerce product.
	 *
	 * @param WP_Post $post Post object.
	 * @return array{attachment_id:int,photo_url:string}
	 */
	private static function post_image_info( $post ) {
		$attachment_id = 0;
		if ( 'product' === $post->post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product && is_a( $product, 'WC_Product' ) ) {
				$attachment_id = (int) $product->get_image_id();
			}
		}
		if ( $attachment_id <= 0 ) {
			$attachment_id = (int) get_post_thumbnail_id( $post->ID );
		}

		$photo_url = '';
		if ( $attachment_id > 0 ) {
			$url = wp_get_attachment_image_url( $attachment_id, 'large' );
			if ( $url ) {
				$photo_url = (string) $url;
			}
		}

		return array(
			'attachment_id' => $attachment_id,
			'photo_url'     => $photo_url,
		);
	}

	/**
	 * Sanitize optional custom caption allowing only safe Telegram/Uniom HTML tags.
	 *
	 * @param string $raw Raw input text.
	 * @return string
	 */
	private static function sanitize_caption_html( $raw ) {
		$allowed = array(
			'b'          => array(),
			'strong'     => array(),
			'i'          => array(),
			'em'         => array(),
			'u'          => array(),
			'ins'        => array(),
			's'          => array(),
			'strike'     => array(),
			'del'        => array(),
			'code'       => array(),
			'pre'        => array(),
			'blockquote' => array(),
			'tg-spoiler' => array(),
			'a'          => array(
				'href' => true,
			),
		);
		return trim( wp_kses( (string) $raw, $allowed ) );
	}

	/**
	 * Persist optional dialog label mappings submitted alongside manual sends.
	 */
	private static function maybe_cache_posted_labels() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called inside nonce-verified AJAX handler.
		$raw = isset( $_POST['chat_labels_json'] ) ? (string) wp_unslash( $_POST['chat_labels_json'] ) : '';
		if ( '' === $raw ) {
			return;
		}
		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) || empty( $decoded ) ) {
			return;
		}
		$index = get_transient( 'uniom_connect_chat_index' );
		if ( ! is_array( $index ) ) {
			$index = array();
		}
		$changed = false;
		foreach ( $decoded as $cid => $lbl ) {
			$c = Uniom_Connect_Api::canonicalize_chat_id( (string) $cid );
			$l = sanitize_text_field( (string) $lbl );
			if ( '' !== $c && '' !== $l && $l !== $c ) {
				$index[ $c ] = $l;
				$changed     = true;
			}
		}
		if ( $changed ) {
			set_transient( 'uniom_connect_chat_index', $index, 12 * HOUR_IN_SECONDS );
		}
	}
}
