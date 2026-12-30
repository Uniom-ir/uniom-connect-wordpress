<?php
/**
 * Odoo-grade Inbox / Conversations backend:
 *  - Persistent {prefix}uniom_connect_chats + upgraded {prefix}uniom_connect_inbox
 *  - Webhook (X-Telegram-Bot-Api-Secret-Token + X-Uniom-Credential-Id) & isolated 1-min Polling
 *  - Authenticated REST media proxy (Range/206) & raster-only avatar proxy (blocks SVG XSS)
 *  - Full chat AJAX API: snapshot, sync dialogs, paginated messages, history backfill,
 *    multipart media upload, reply/edit/delete/forward/copy/pin/reactions/polls,
 *    global 5-tab search, WooCommerce customer lookup, contacts, quick replies, read states
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Inbox {

	const TABLE_SUFFIX       = 'uniom_connect_inbox';
	const CHATS_TABLE_SUFFIX = 'uniom_connect_chats';
	const REST_NAMESPACE     = 'uniom-connect/v1';

	/** @var int|null In-request cache for unread_count(). */
	private static $unread_cache = null;

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	public static function chats_table() {
		global $wpdb;
		return $wpdb->prefix . self::CHATS_TABLE_SUFFIX;
	}

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_action( 'uniom_connect_inbox_poll', array( __CLASS__, 'poll_all' ) );
		add_action( 'uniom_connect_daily_maintenance', array( __CLASS__, 'prune' ) );

		$ajax = array(
			'uniom_chat_snapshot'     => 'ajax_snapshot',
			'uniom_chat_sync_dialogs' => 'ajax_sync_dialogs',
			'uniom_chat_messages'     => 'ajax_messages',
			'uniom_chat_load_history' => 'ajax_load_history',
			'uniom_chat_send'         => 'ajax_send',
			'uniom_chat_edit'         => 'ajax_edit',
			'uniom_chat_delete'       => 'ajax_delete',
			'uniom_chat_forward'      => 'ajax_forward',
			'uniom_chat_pin'          => 'ajax_pin',
			'uniom_chat_react'        => 'ajax_react',
			'uniom_chat_poll_action'  => 'ajax_poll_action',
			'uniom_chat_meta_action'  => 'ajax_meta_action',
			'uniom_chat_search'       => 'ajax_search',
			'uniom_chat_profile'      => 'ajax_profile',
			'uniom_chat_contacts'     => 'ajax_contacts',
			'uniom_chat_resolve'      => 'ajax_resolve',
			'uniom_chat_sync_states'  => 'ajax_sync_states',
			'uniom_chat_quick_replies' => 'ajax_quick_replies',
			'uniom_webhook_set'       => 'ajax_webhook_set',
		);
		foreach ( $ajax as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Install/upgrade inbox and chats tables via dbDelta.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$inbox   = self::table();
		$chats   = self::chats_table();

		dbDelta(
			"CREATE TABLE {$inbox} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
update_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
chat_id VARCHAR(64) NOT NULL DEFAULT '',
chat_type VARCHAR(24) NOT NULL DEFAULT '',
chat_title VARCHAR(190) NOT NULL DEFAULT '',
sender_id VARCHAR(64) NOT NULL DEFAULT '',
sender_name VARCHAR(190) NOT NULL DEFAULT '',
sender_username VARCHAR(120) NOT NULL DEFAULT '',
direction VARCHAR(8) NOT NULL DEFAULT 'in',
text LONGTEXT NULL,
reply_to_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
forwarded_from VARCHAR(190) NOT NULL DEFAULT '',
media_type VARCHAR(24) NOT NULL DEFAULT '',
media_file_id VARCHAR(255) NOT NULL DEFAULT '',
media_mime VARCHAR(120) NOT NULL DEFAULT '',
media_name VARCHAR(190) NOT NULL DEFAULT '',
media_size BIGINT UNSIGNED NOT NULL DEFAULT 0,
media_duration INT UNSIGNED NOT NULL DEFAULT 0,
reactions_json TEXT NULL,
poll_json LONGTEXT NULL,
delivery_state VARCHAR(24) NOT NULL DEFAULT '',
views_count INT UNSIGNED NOT NULL DEFAULT 0,
is_edited TINYINT(1) NOT NULL DEFAULT 0,
is_deleted TINYINT(1) NOT NULL DEFAULT 0,
is_pinned TINYINT(1) NOT NULL DEFAULT 0,
created DATETIME NOT NULL,
is_read TINYINT(1) NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
KEY cred_chat_msg (credential_id, chat_id, message_id),
KEY cred_update (credential_id, update_id),
KEY chat_created (chat_id, created),
KEY cred_chat_created (credential_id, chat_id, is_deleted, created),
KEY read_dir (is_read, direction)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$chats} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
platform VARCHAR(32) NOT NULL DEFAULT '',
chat_id VARCHAR(64) NOT NULL DEFAULT '',
chat_type VARCHAR(24) NOT NULL DEFAULT 'private',
title VARCHAR(190) NOT NULL DEFAULT '',
username VARCHAR(120) NOT NULL DEFAULT '',
phone VARCHAR(32) NOT NULL DEFAULT '',
bio TEXT NULL,
unread_count INT UNSIGNED NOT NULL DEFAULT 0,
is_pinned TINYINT(1) NOT NULL DEFAULT 0,
is_muted TINYINT(1) NOT NULL DEFAULT 0,
is_archived TINYINT(1) NOT NULL DEFAULT 0,
can_post TINYINT(1) NOT NULL DEFAULT 1,
pinned_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
last_message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
last_message_text VARCHAR(255) NOT NULL DEFAULT '',
last_message_dir VARCHAR(8) NOT NULL DEFAULT 'in',
last_message_at DATETIME NULL,
last_message_state VARCHAR(24) NOT NULL DEFAULT '',
history_exhausted TINYINT(1) NOT NULL DEFAULT 0,
avatar_checked_at INT UNSIGNED NOT NULL DEFAULT 0,
PRIMARY KEY  (id),
UNIQUE KEY cred_chat (credential_id, chat_id),
KEY archived_pin (is_archived, is_pinned, last_message_at)
) {$charset};"
		);
	}

	/* ---------------------------------------------------------------------
	 * REST routes: Webhook receiver, Media proxy, Avatar proxy.
	 * ------------------------------------------------------------------- */

	public static function webhook_url() {
		$secret = (string) Uniom_Connect_Settings::get( 'webhook_secret', '' );
		if ( '' === $secret ) {
			$secret = strtolower( wp_generate_password( 32, false, false ) );
			Uniom_Connect_Settings::set( array( 'webhook_secret' => $secret ) );
		}
		return rest_url( self::REST_NAMESPACE . '/webhook/' . $secret );
	}

	public static function register_rest_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/webhook/(?P<secret>[a-zA-Z0-9]{16,64})',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( __CLASS__, 'handle_webhook' ),
					'permission_callback' => array( __CLASS__, 'verify_webhook' ),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => static function () {
						return rest_ensure_response( array( 'ok' => true ) );
					},
					'permission_callback' => array( __CLASS__, 'verify_webhook_path_only' ),
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/media/(?P<id>\d+)',
			array(
				'methods'             => array( 'GET', 'HEAD' ),
				'callback'            => array( __CLASS__, 'proxy_media' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/avatar/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'proxy_avatar' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	public static function verify_webhook_path_only( WP_REST_Request $request ) {
		$expected = (string) Uniom_Connect_Settings::get( 'webhook_secret', '' );
		$given    = (string) $request->get_param( 'secret' );
		return '' !== $expected && '' !== $given && hash_equals( $expected, $given );
	}

	public static function verify_webhook( WP_REST_Request $request ) {
		if ( ! self::verify_webhook_path_only( $request ) ) {
			return new WP_Error( 'uniom_forbidden', __( 'Invalid webhook secret.', 'uniom-connect' ), array( 'status' => 403 ) );
		}
		$header = (string) $request->get_header( 'x-telegram-bot-api-secret-token' );
		$expect = (string) Uniom_Connect_Settings::get( 'webhook_secret', '' );
		if ( '' !== $expect && '' !== $header && ! hash_equals( $expect, $header ) ) {
			return new WP_Error( 'uniom_forbidden', __( 'Invalid webhook token header.', 'uniom-connect' ), array( 'status' => 403 ) );
		}
		return true;
	}

	public static function handle_webhook( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		$cred_hdr = (string) $request->get_header( 'x-uniom-credential-id' );
		$cred_id  = is_numeric( $cred_hdr ) ? (int) $cred_hdr : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );

		self::ingest_update( $body, $cred_id );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Authenticated streaming media proxy with Range/206 support.
	 * Never leaks Uniom API key or remote CDN URLs to the browser.
	 */
	public static function proxy_media( WP_REST_Request $request ) {
		global $wpdb;
		$row_id = (int) $request->get_param( 'id' );
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT credential_id, media_file_id, media_mime, media_name FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row || empty( $row['media_file_id'] ) ) {
			return new WP_Error( 'uniom_not_found', __( 'Media not found.', 'uniom-connect' ), array( 'status' => 404 ) );
		}

		$api       = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$cache_key = 'uniom_fp_' . md5( $row['credential_id'] . '|' . $row['media_file_id'] );
		$file_path = (string) get_transient( $cache_key );
		if ( '' === $file_path ) {
			$info = $api->get_file( $row['media_file_id'] );
			if ( is_wp_error( $info ) || empty( $info['file_path'] ) ) {
				return new WP_Error( 'uniom_media_err', __( 'File unavailable.', 'uniom-connect' ), array( 'status' => 404 ) );
			}
			$file_path = (string) $info['file_path'];
			set_transient( $cache_key, $file_path, 15 * MINUTE_IN_SECONDS );
		}

		$url = $api->get_file_url( $file_path );
		if ( '' === $url || ! Uniom_Connect_Settings::is_safe_api_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return new WP_Error( 'uniom_unsafe', __( 'Unsafe media URL.', 'uniom-connect' ), array( 'status' => 403 ) );
		}

		$req_headers = array();
		$range       = (string) $request->get_header( 'range' );
		if ( '' !== $range ) {
			$req_headers['Range'] = $range;
		}
		$res = wp_remote_request(
			$url,
			array(
				'method'      => $request->get_method(),
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => $req_headers,
			)
		);
		if ( is_wp_error( $res ) ) {
			return new WP_Error( 'uniom_upstream', __( 'Could not fetch media.', 'uniom-connect' ), array( 'status' => 502 ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $status && 206 !== $status ) {
			return new WP_Error( 'uniom_upstream', __( 'Media request failed.', 'uniom-connect' ), array( 'status' => 404 ) );
		}

		$ct = (string) wp_remote_retrieve_header( $res, 'content-type' );
		if ( '' === $ct ) {
			$ct = ! empty( $row['media_mime'] ) ? $row['media_mime'] : 'application/octet-stream';
		}
		// Never serve executable HTML/SVG inline from media proxy.
		if ( preg_match( '/(html|svg|javascript|xml)/i', $ct ) ) {
			$ct = 'application/octet-stream';
		}

		$download = '1' === (string) $request->get_param( 'download' );
		$fname    = ! empty( $row['media_name'] ) ? sanitize_file_name( $row['media_name'] ) : ( 'file-' . $row_id );

		status_header( $status );
		header( 'Content-Type: ' . $ct );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Accept-Ranges: bytes' );
		$cr = wp_remote_retrieve_header( $res, 'content-range' );
		if ( $cr ) {
			header( 'Content-Range: ' . $cr );
		}
		header( 'Content-Disposition: ' . ( $download ? 'attachment' : 'inline' ) . '; filename="' . $fname . '"' );
		if ( 'HEAD' !== $request->get_method() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary media stream with safe Content-Type & nosniff.
			echo wp_remote_retrieve_body( $res );
		}
		exit;
	}

	/**
	 * Raster-only avatar proxy (JPEG/PNG/WebP/GIF, max 2 MiB, cached 24h in uploads).
	 */
	public static function proxy_avatar( WP_REST_Request $request ) {
		global $wpdb;
		$chat_row_id = (int) $request->get_param( 'id' );
		$chats_tbl   = self::chats_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$chat = $wpdb->get_row( $wpdb->prepare( "SELECT id, credential_id, chat_id, avatar_checked_at FROM `{$chats_tbl}` WHERE id = %d LIMIT 1", $chat_row_id ), ARRAY_A );
		if ( ! $chat ) {
			return new WP_Error( 'uniom_not_found', 'Not found', array( 'status' => 404 ) );
		}

		$upload_dir = wp_upload_dir();
		$dir        = trailingslashit( $upload_dir['basedir'] ) . 'uniom-avatars';
		$cache_file = $dir . '/' . $chat_row_id . '.bin';
		$meta_file  = $dir . '/' . $chat_row_id . '.mime';

		if ( file_exists( $cache_file ) && file_exists( $meta_file ) && ( time() - filemtime( $cache_file ) ) < DAY_IN_SECONDS ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$mime = trim( (string) file_get_contents( $meta_file ) );
			if ( in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
				status_header( 200 );
				header( 'Content-Type: ' . $mime );
				header( 'X-Content-Type-Options: nosniff' );
				header( 'Cache-Control: private, max-age=86400' );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
				readfile( $cache_file );
				exit;
			}
		}

		// Rate-limit negative lookups for 6 hours.
		if ( ! empty( $chat['avatar_checked_at'] ) && ( time() - (int) $chat['avatar_checked_at'] ) < 6 * HOUR_IN_SECONDS ) {
			return new WP_Error( 'uniom_no_avatar', 'No avatar', array( 'status' => 404 ) );
		}

		$wpdb->update( $chats_tbl, array( 'avatar_checked_at' => time() ), array( 'id' => $chat_row_id ) );

		$api     = Uniom_Connect_Api::for_credential( (int) $chat['credential_id'] );
		$avatars = $api->get_chat_avatars( $chat['chat_id'], 1 );
		$file_id = '';
		if ( ! is_wp_error( $avatars ) ) {
			if ( ! empty( $avatars['avatars'][0]['file_id'] ) ) {
				$file_id = (string) $avatars['avatars'][0]['file_id'];
			} elseif ( ! empty( $avatars[0]['file_id'] ) ) {
				$file_id = (string) $avatars[0]['file_id'];
			}
		}
		if ( '' === $file_id ) {
			return new WP_Error( 'uniom_no_avatar', 'No avatar', array( 'status' => 404 ) );
		}

		$info = $api->get_file( $file_id );
		if ( is_wp_error( $info ) || empty( $info['file_path'] ) ) {
			return new WP_Error( 'uniom_no_avatar', 'No avatar', array( 'status' => 404 ) );
		}
		$url = $api->get_file_url( $info['file_path'] );
		if ( '' === $url || ! Uniom_Connect_Settings::is_safe_api_host( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			return new WP_Error( 'uniom_unsafe', 'Blocked', array( 'status' => 403 ) );
		}
		$res = wp_remote_get( $url, array( 'timeout' => 15, 'redirection' => 0 ) );
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'uniom_no_avatar', 'No avatar', array( 'status' => 404 ) );
		}
		$bytes = (string) wp_remote_retrieve_body( $res );
		$mime  = strtolower( strtok( (string) wp_remote_retrieve_header( $res, 'content-type' ), ';' ) );
		if ( strlen( $bytes ) > 2 * 1024 * 1024 || ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ), true ) ) {
			return new WP_Error( 'uniom_bad_avatar', 'Invalid avatar', array( 'status' => 404 ) );
		}

		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $dir . '/index.php', '<?php // Silence.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $cache_file, $bytes );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		@file_put_contents( $meta_file, $mime );

		status_header( 200 );
		header( 'Content-Type: ' . $mime );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, max-age=86400' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated raster image bytes.
		echo $bytes;
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Polling (1-min WP-Cron, 409 backoff, poison-update isolation).
	 * ------------------------------------------------------------------- */

	public static function poll_all() {
		if ( ! Uniom_Connect_Settings::get( 'inbox_enabled', true ) || ! Uniom_Connect_Settings::is_connected() ) {
			return;
		}
		if ( 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
			return;
		}

		$backoff = (int) get_transient( 'uniom_connect_poll_backoff' );
		if ( $backoff > time() ) {
			return;
		}

		$cred_id = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$offset  = (int) get_option( 'uniom_connect_updates_offset', 0 );
		$api     = Uniom_Connect_Api::for_credential( $cred_id );
		$updates = $api->get_updates( $offset, 50, 0, array( 'message', 'edited_message', 'channel_post', 'edited_channel_post', 'deleted_messages', 'message_reaction' ) );

		if ( is_wp_error( $updates ) ) {
			$err_data = $updates->get_error_data();
			if ( is_array( $err_data ) && 409 === (int) ( $err_data['status'] ?? 0 ) ) {
				set_transient( 'uniom_connect_poll_backoff', time() + 10 * MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS );
			}
			return;
		}

		$next_offset = $offset;
		foreach ( (array) $updates as $upd ) {
			if ( ! is_array( $upd ) || ! isset( $upd['update_id'] ) ) {
				continue;
			}
			$uid = (int) $upd['update_id'];
			try {
				self::ingest_update( $upd, $cred_id );
				delete_transient( 'uniom_poll_fail_' . $uid );
				$next_offset = max( $next_offset, $uid + 1 );
			} catch ( Exception $e ) {
				$fails = (int) get_transient( 'uniom_poll_fail_' . $uid ) + 1;
				set_transient( 'uniom_poll_fail_' . $uid, $fails, DAY_IN_SECONDS );
				if ( $fails >= 5 ) {
					// Skip poison update so queue never stalls permanently.
					$next_offset = max( $next_offset, $uid + 1 );
				} else {
					break;
				}
			}
		}

		if ( $next_offset > $offset ) {
			update_option( 'uniom_connect_updates_offset', $next_offset, false );
		}
	}

	/* ---------------------------------------------------------------------
	 * Update Ingestion (message, edited, channel_post, deleted, reaction).
	 * ------------------------------------------------------------------- */

	public static function ingest_update( $update, $credential_id = 0 ) {
		global $wpdb;
		if ( ! is_array( $update ) ) {
			return false;
		}

		$table         = self::table();
		$chats_tbl     = self::chats_table();
		$credential_id = $credential_id > 0 ? (int) $credential_id : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$update_id     = isset( $update['update_id'] ) ? (int) $update['update_id'] : 0;

		// Deleted messages update.
		if ( ! empty( $update['deleted_messages'] ) && is_array( $update['deleted_messages'] ) ) {
			$del     = $update['deleted_messages'];
			$chat_id = isset( $del['chat_id'] ) ? (string) $del['chat_id'] : '';
			$ids     = isset( $del['message_ids'] ) && is_array( $del['message_ids'] ) ? array_map( 'intval', $del['message_ids'] ) : array();
			if ( '' !== $chat_id && ! empty( $ids ) ) {
				$ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET is_deleted = 1 WHERE credential_id = %d AND chat_id = %s AND message_id IN ({$ph})", array_merge( array( $credential_id, $chat_id ), $ids ) ) );
			}
			return true;
		}

		// Message reaction update.
		if ( ! empty( $update['message_reaction'] ) && is_array( $update['message_reaction'] ) ) {
			$mr      = $update['message_reaction'];
			$chat_id = isset( $mr['chat']['id'] ) ? (string) $mr['chat']['id'] : '';
			$msg_id  = isset( $mr['message_id'] ) ? (int) $mr['message_id'] : 0;
			if ( '' !== $chat_id && $msg_id > 0 ) {
				$reactions = array();
				foreach ( (array) ( $mr['new_reaction'] ?? array() ) as $r ) {
					if ( ! empty( $r['emoji'] ) ) {
						$e               = (string) $r['emoji'];
						$reactions[ $e ] = isset( $reactions[ $e ] ) ? $reactions[ $e ] + 1 : 1;
					}
				}
				$wpdb->update(
					$table,
					array( 'reactions_json' => wp_json_encode( $reactions ) ),
					array(
						'credential_id' => $credential_id,
						'chat_id'       => $chat_id,
						'message_id'    => $msg_id,
					)
				);
			}
			return true;
		}

		$is_edit = false;
		$msg     = null;
		foreach ( array( 'message', 'channel_post', 'edited_message', 'edited_channel_post' ) as $k ) {
			if ( isset( $update[ $k ] ) && is_array( $update[ $k ] ) ) {
				$msg     = $update[ $k ];
				$is_edit = ( 0 === strpos( $k, 'edited_' ) );
				break;
			}
		}
		if ( ! $msg || empty( $msg['chat']['id'] ) ) {
			return false;
		}

		$chat       = $msg['chat'];
		$chat_id    = (string) $chat['id'];
		$chat_type  = isset( $chat['type'] ) ? sanitize_key( (string) $chat['type'] ) : 'private';
		$message_id = isset( $msg['message_id'] ) ? (int) $msg['message_id'] : 0;
		$from       = isset( $msg['from'] ) && is_array( $msg['from'] ) ? $msg['from'] : array();
		$me_id      = (string) Uniom_Connect_Settings::get( 'bot_identity_id', '' );

		$is_out = ! empty( $msg['out'] ) || ( '' !== $me_id && isset( $from['id'] ) && (string) $from['id'] === $me_id );
		$dir    = $is_out ? 'out' : 'in';

		// Compute chat title strictly from chat/peer info (never from own name on replies).
		$chat_title = self::extract_chat_title( $chat, $from, $is_out );
		$text       = isset( $msg['text'] ) ? (string) $msg['text'] : ( isset( $msg['caption'] ) ? (string) $msg['caption'] : '' );
		$media      = self::extract_media( $msg );
		$poll_json  = ! empty( $msg['poll'] ) ? wp_json_encode( $msg['poll'] ) : '';
		$reply_to   = isset( $msg['reply_to_message']['message_id'] ) ? (int) $msg['reply_to_message']['message_id'] : 0;
		$fwd_from   = '';
		if ( ! empty( $msg['forward_from_chat']['title'] ) ) {
			$fwd_from = (string) $msg['forward_from_chat']['title'];
		} elseif ( ! empty( $msg['forward_from']['first_name'] ) ) {
			$fwd_from = trim( $msg['forward_from']['first_name'] . ' ' . ( $msg['forward_from']['last_name'] ?? '' ) );
		} elseif ( ! empty( $msg['forward_sender_name'] ) ) {
			$fwd_from = (string) $msg['forward_sender_name'];
		}

		$ts      = ! empty( $msg['date'] ) ? (int) $msg['date'] : time();
		$created = gmdate( 'Y-m-d H:i:s', $ts );

		// Handle edit of existing row.
		if ( $is_edit && $message_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$existing_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND message_id = %d LIMIT 1", $credential_id, $chat_id, $message_id ) );
			if ( $existing_id > 0 ) {
				$wpdb->update(
					$table,
					array(
						'text'      => wp_check_invalid_utf8( $text ),
						'is_edited' => 1,
					),
					array( 'id' => $existing_id )
				);
				return true;
			}
		}

		// Dedupe on (credential_id, update_id) or (credential_id, chat_id, message_id).
		if ( $update_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dup = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE credential_id = %d AND update_id = %d LIMIT 1", $credential_id, $update_id ) );
			if ( $dup > 0 ) {
				return true;
			}
		}
		if ( $message_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dup2 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND message_id = %d LIMIT 1", $credential_id, $chat_id, $message_id ) );
			if ( $dup2 > 0 ) {
				return true;
			}
		}

		$sender_name = trim( ( $from['first_name'] ?? '' ) . ' ' . ( $from['last_name'] ?? '' ) );
		if ( '' === $sender_name && ! empty( $msg['sender_chat']['title'] ) ) {
			$sender_name = (string) $msg['sender_chat']['title'];
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'credential_id'       => $credential_id,
				'update_id'           => $update_id,
				'message_id'          => $message_id,
				'chat_id'             => $chat_id,
				'chat_type'           => $chat_type,
				'chat_title'          => Uniom_Connect_Logger::substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'           => isset( $from['id'] ) ? (string) $from['id'] : '',
				'sender_name'         => Uniom_Connect_Logger::substr( sanitize_text_field( $sender_name ), 0, 190 ),
				'sender_username'     => Uniom_Connect_Logger::substr( sanitize_text_field( (string) ( $from['username'] ?? '' ) ), 0, 120 ),
				'direction'           => $dir,
				'text'                => wp_check_invalid_utf8( $text ),
				'reply_to_message_id' => $reply_to,
				'forwarded_from'      => Uniom_Connect_Logger::substr( sanitize_text_field( $fwd_from ), 0, 190 ),
				'media_type'          => $media['type'],
				'media_file_id'       => $media['file_id'],
				'media_mime'          => $media['mime'],
				'media_name'          => Uniom_Connect_Logger::substr( sanitize_text_field( $media['name'] ), 0, 190 ),
				'media_size'          => (int) $media['size'],
				'media_duration'      => (int) $media['duration'],
				'reactions_json'      => '',
				'poll_json'           => $poll_json,
				'delivery_state'      => 'out' === $dir ? 'sent' : '',
				'views_count'         => isset( $msg['views'] ) ? (int) $msg['views'] : 0,
				'is_edited'           => $is_edit ? 1 : 0,
				'is_deleted'          => 0,
				'is_pinned'           => 0,
				'created'             => $created,
				'is_read'             => 'out' === $dir ? 1 : 0,
			)
		);

		if ( $inserted ) {
			$insert_id = (int) $wpdb->insert_id;
			$preview   = '' !== $text ? $text : self::media_preview_label( $media['type'] );
			self::upsert_chat(
				$credential_id,
				$chat_id,
				array(
					'chat_type'          => $chat_type,
					'title'              => $chat_title,
					'username'           => isset( $chat['username'] ) ? (string) $chat['username'] : '',
					'phone'              => isset( $chat['phone_number'] ) ? (string) $chat['phone_number'] : '',
					'last_message_id'    => $message_id,
					'last_message_text'  => Uniom_Connect_Logger::substr( $preview, 0, 220 ),
					'last_message_dir'   => $dir,
					'last_message_at'    => $created,
					'last_message_state' => 'out' === $dir ? 'sent' : '',
					'increment_unread'   => ( 'in' === $dir && ! $is_edit ),
				)
			);

			do_action( 'uniom_connect_inbound_message', $insert_id, $update );
			if ( has_action( 'unium_connect_inbound_message' ) ) {
				do_action( 'unium_connect_inbound_message', $insert_id, $update );
			}
			return true;
		}
		return false;
	}

	private static function extract_chat_title( $chat, $from, $is_out ) {
		if ( ! empty( $chat['title'] ) ) {
			return (string) $chat['title'];
		}
		$first = trim( ( $chat['first_name'] ?? '' ) . ' ' . ( $chat['last_name'] ?? '' ) );
		if ( '' !== $first ) {
			return $first;
		}
		if ( ! $is_out ) {
			$from_name = trim( ( $from['first_name'] ?? '' ) . ' ' . ( $from['last_name'] ?? '' ) );
			if ( '' !== $from_name ) {
				return $from_name;
			}
		}
		if ( ! empty( $chat['username'] ) ) {
			return '@' . $chat['username'];
		}
		return (string) ( $chat['id'] ?? '' );
	}

	private static function extract_media( $msg ) {
		$empty = array( 'type' => '', 'file_id' => '', 'mime' => '', 'name' => '', 'size' => 0, 'duration' => 0 );
		if ( ! empty( $msg['photo'] ) && is_array( $msg['photo'] ) ) {
			$best = end( $msg['photo'] );
			return array( 'type' => 'photo', 'file_id' => (string) ( $best['file_id'] ?? '' ), 'mime' => 'image/jpeg', 'name' => 'photo.jpg', 'size' => (int) ( $best['file_size'] ?? 0 ), 'duration' => 0 );
		}
		foreach ( array( 'video', 'audio', 'voice', 'document', 'animation', 'sticker', 'video_note' ) as $kind ) {
			if ( ! empty( $msg[ $kind ] ) && is_array( $msg[ $kind ] ) ) {
				$m = $msg[ $kind ];
				return array(
					'type'     => $kind,
					'file_id'  => (string) ( $m['file_id'] ?? '' ),
					'mime'     => (string) ( $m['mime_type'] ?? '' ),
					'name'     => (string) ( $m['file_name'] ?? ( $kind ) ),
					'size'     => (int) ( $m['file_size'] ?? 0 ),
					'duration' => (int) ( $m['duration'] ?? 0 ),
				);
			}
		}
		if ( ! empty( $msg['location'] ) && is_array( $msg['location'] ) ) {
			return array( 'type' => 'location', 'file_id' => '', 'mime' => '', 'name' => ( $msg['location']['latitude'] ?? '' ) . ',' . ( $msg['location']['longitude'] ?? '' ), 'size' => 0, 'duration' => 0 );
		}
		if ( ! empty( $msg['contact'] ) && is_array( $msg['contact'] ) ) {
			return array( 'type' => 'contact', 'file_id' => '', 'mime' => '', 'name' => trim( ( $msg['contact']['first_name'] ?? '' ) . ' ' . ( $msg['contact']['phone_number'] ?? '' ) ), 'size' => 0, 'duration' => 0 );
		}
		if ( ! empty( $msg['poll'] ) ) {
			return array( 'type' => 'poll', 'file_id' => '', 'mime' => '', 'name' => (string) ( $msg['poll']['question'] ?? '' ), 'size' => 0, 'duration' => 0 );
		}
		return $empty;
	}

	private static function media_preview_label( $type ) {
		$map = array(
			'photo'      => __( 'Photo', 'uniom-connect' ),
			'video'      => __( 'Video', 'uniom-connect' ),
			'audio'      => __( 'Audio', 'uniom-connect' ),
			'voice'      => __( 'Voice message', 'uniom-connect' ),
			'document'   => __( 'File', 'uniom-connect' ),
			'animation'  => __( 'GIF', 'uniom-connect' ),
			'sticker'    => __( 'Sticker', 'uniom-connect' ),
			'video_note' => __( 'Video note', 'uniom-connect' ),
			'location'   => __( 'Location', 'uniom-connect' ),
			'contact'    => __( 'Contact', 'uniom-connect' ),
			'poll'       => __( 'Poll', 'uniom-connect' ),
		);
		return isset( $map[ $type ] ) ? '[' . $map[ $type ] . ']' : '';
	}

	private static function upsert_chat( $credential_id, $chat_id, $data ) {
		global $wpdb;
		$table = self::chats_table();
		$accts = Uniom_Connect_Settings::get_accounts();
		$plat  = isset( $accts[ (string) $credential_id ]['platform'] )
			? (string) $accts[ (string) $credential_id ]['platform']
			: (string) Uniom_Connect_Settings::get( 'credential_platform', '' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE credential_id = %d AND chat_id = %s LIMIT 1", $credential_id, $chat_id ), ARRAY_A );

		if ( $existing ) {
			$upd = array();
			if ( ! empty( $data['title'] ) && $data['title'] !== $chat_id ) {
				$upd['title'] = Uniom_Connect_Logger::substr( sanitize_text_field( $data['title'] ), 0, 190 );
			}
			foreach ( array( 'chat_type', 'username', 'phone', 'platform' ) as $f ) {
				if ( ! empty( $data[ $f ] ) ) {
					$upd[ $f ] = sanitize_text_field( (string) $data[ $f ] );
				}
			}
			if ( isset( $data['last_message_at'] ) && ( empty( $existing['last_message_at'] ) || $data['last_message_at'] >= $existing['last_message_at'] ) ) {
				$upd['last_message_at']    = $data['last_message_at'];
				$upd['last_message_text']  = Uniom_Connect_Logger::substr( (string) ( $data['last_message_text'] ?? '' ), 0, 220 );
				$upd['last_message_dir']   = (string) ( $data['last_message_dir'] ?? 'in' );
				$upd['last_message_id']    = (int) ( $data['last_message_id'] ?? 0 );
				$upd['last_message_state'] = (string) ( $data['last_message_state'] ?? '' );
			}
			if ( isset( $data['unread_count'] ) ) {
				$upd['unread_count'] = max( 0, (int) $data['unread_count'] );
			} elseif ( ! empty( $data['increment_unread'] ) ) {
				$upd['unread_count'] = (int) $existing['unread_count'] + 1;
			}
			if ( $upd ) {
				$wpdb->update( $table, $upd, array( 'id' => (int) $existing['id'] ) );
				if ( isset( $upd['unread_count'] ) ) {
					self::flush_unread_cache();
				}
			}
			return (int) $existing['id'];
		}

		$initial_unread = isset( $data['unread_count'] ) ? (int) $data['unread_count'] : ( ! empty( $data['increment_unread'] ) ? 1 : 0 );
		$wpdb->insert(
			$table,
			array(
				'credential_id'      => (int) $credential_id,
				'platform'           => ! empty( $data['platform'] ) ? sanitize_key( $data['platform'] ) : $plat,
				'chat_id'            => (string) $chat_id,
				'chat_type'          => sanitize_key( (string) ( $data['chat_type'] ?? 'private' ) ),
				'title'              => Uniom_Connect_Logger::substr( sanitize_text_field( (string) ( $data['title'] ?? $chat_id ) ), 0, 190 ),
				'username'           => sanitize_text_field( (string) ( $data['username'] ?? '' ) ),
				'phone'              => sanitize_text_field( (string) ( $data['phone'] ?? '' ) ),
				'unread_count'       => $initial_unread,
				'last_message_id'    => (int) ( $data['last_message_id'] ?? 0 ),
				'last_message_text'  => Uniom_Connect_Logger::substr( (string) ( $data['last_message_text'] ?? '' ), 0, 220 ),
				'last_message_dir'   => (string) ( $data['last_message_dir'] ?? 'in' ),
				'last_message_at'    => ! empty( $data['last_message_at'] ) ? $data['last_message_at'] : null,
				'last_message_state' => (string) ( $data['last_message_state'] ?? '' ),
			)
		);
		if ( $initial_unread > 0 ) {
			self::flush_unread_cache();
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Flush cached unread count (static + transient).
	 */
	public static function flush_unread_cache() {
		self::$unread_cache = null;
		delete_transient( 'uniom_connect_unread_count' );
	}

	/**
	 * Unread badge count for WP menu and tab badges.
	 *
	 * @return int
	 */
	public static function unread_count() {
		if ( ! Uniom_Connect_Settings::get( 'inbox_enabled', true ) || ! Uniom_Connect_Settings::is_connected() ) {
			return 0;
		}
		if ( null !== self::$unread_cache ) {
			return self::$unread_cache;
		}
		$cached = get_transient( 'uniom_connect_unread_count' );
		if ( false !== $cached ) {
			self::$unread_cache = (int) $cached;
			return self::$unread_cache;
		}
		global $wpdb;
		$chats              = self::chats_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sum                = (int) $wpdb->get_var( "SELECT COALESCE(SUM(unread_count), 0) FROM `{$chats}` WHERE is_archived = 0" );
		self::$unread_cache = $sum;
		set_transient( 'uniom_connect_unread_count', $sum, 60 );
		return $sum;
	}

	/**
	 * Record an outbound reply sent from Inbox WITHOUT overwriting chat_title!
	 */
	public static function record_outbound( $credential_id, $chat_id, $text, $message_id = 0, $media = array(), $reply_to = 0 ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert(
			self::table(),
			array(
				'credential_id'       => (int) $credential_id,
				'update_id'           => 0,
				'message_id'          => (int) $message_id,
				'chat_id'             => (string) $chat_id,
				'chat_type'           => '',
				'chat_title'          => '', // Never overwrite peer chat_title with own name!
				'sender_id'           => (string) Uniom_Connect_Settings::get( 'bot_identity_id', '' ),
				'sender_name'         => (string) Uniom_Connect_Settings::get( 'bot_identity', __( 'You', 'uniom-connect' ) ),
				'sender_username'     => '',
				'direction'           => 'out',
				'text'                => wp_check_invalid_utf8( (string) $text ),
				'reply_to_message_id' => (int) $reply_to,
				'media_type'          => (string) ( $media['type'] ?? '' ),
				'media_file_id'       => (string) ( $media['file_id'] ?? '' ),
				'media_mime'          => (string) ( $media['mime'] ?? '' ),
				'media_name'          => (string) ( $media['name'] ?? '' ),
				'media_size'          => (int) ( $media['size'] ?? 0 ),
				'media_duration'      => (int) ( $media['duration'] ?? 0 ),
				'delivery_state'      => 'sent',
				'created'             => $now,
				'is_read'             => 1,
			)
		);
		$row_id  = (int) $wpdb->insert_id;
		$preview = '' !== $text ? $text : self::media_preview_label( (string) ( $media['type'] ?? '' ) );
		self::upsert_chat(
			$credential_id,
			$chat_id,
			array(
				'last_message_id'    => (int) $message_id,
				'last_message_text'  => Uniom_Connect_Logger::substr( $preview, 0, 220 ),
				'last_message_dir'   => 'out',
				'last_message_at'    => $now,
				'last_message_state' => 'sent',
			)
		);
		return $row_id;
	}

	/* ---------------------------------------------------------------------
	 * AJAX guard & handlers.
	 * ------------------------------------------------------------------- */

	private static function guard() {
		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
	}

	public static function ajax_snapshot() {
		self::guard();
		global $wpdb;
		$chats_tbl = self::chats_table();
		$cred_id   = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;

		$where = $cred_id > 0 ? $wpdb->prepare( 'WHERE credential_id = %d', $cred_id ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM `{$chats_tbl}` {$where} ORDER BY is_archived ASC, is_pinned DESC, last_message_at DESC, id DESC LIMIT 300", ARRAY_A );

		$active   = array();
		$archived = array();
		$counts   = array( 'all' => 0, 'private' => 0, 'group' => 0, 'channel' => 0, 'unread' => 0, 'archived' => 0 );

		foreach ( (array) $rows as $r ) {
			$r['id']            = (int) $r['id'];
			$r['credential_id'] = (int) $r['credential_id'];
			$r['unread_count']  = (int) $r['unread_count'];
			$r['is_pinned']     = (bool) $r['is_pinned'];
			$r['is_muted']      = (bool) $r['is_muted'];
			$r['is_archived']   = (bool) $r['is_archived'];
			$r['can_post']      = (bool) $r['can_post'];
			$r['avatar_url']    = rest_url( self::REST_NAMESPACE . '/avatar/' . $r['id'] );
			$r['platform_icon'] = Uniom_Connect_Admin::platform_icon_url( (string) $r['platform'] );
			$r['platform_name'] = Uniom_Connect_Woo::platform_display_name( (string) $r['platform'] );
			$r['last_at_fmt']   = ! empty( $r['last_message_at'] ) ? Uniom_Connect_Jalali::format_datetime( $r['last_message_at'], true ) : '';

			if ( $r['is_archived'] ) {
				$archived[] = $r;
				$counts['archived']++;
				continue;
			}
			$active[] = $r;
			$counts['all']++;
			if ( 'private' === $r['chat_type'] ) {
				$counts['private']++;
			} elseif ( in_array( $r['chat_type'], array( 'group', 'supergroup' ), true ) ) {
				$counts['group']++;
			} elseif ( 'channel' === $r['chat_type'] ) {
				$counts['channel']++;
			}
			if ( $r['unread_count'] > 0 ) {
				$counts['unread']++;
			}
		}

		$accounts = array();
		foreach ( Uniom_Connect_Settings::get_accounts() as $a ) {
			$accounts[] = array(
				'credential_id' => (int) ( $a['credential_id'] ?? 0 ),
				'platform'      => (string) ( $a['platform'] ?? '' ),
				'platform_name' => Uniom_Connect_Woo::platform_display_name( (string) ( $a['platform'] ?? '' ) ),
				'icon_url'      => Uniom_Connect_Admin::platform_icon_url( (string) ( $a['platform'] ?? '' ) ),
				'display_name'  => (string) ( $a['display_name'] ?? $a['bot_identity'] ?? '' ),
				'phone'         => Uniom_Connect_Api::mask_phone( (string) ( $a['phone'] ?? '' ) ),
				'is_default'    => ! empty( $a['is_default'] ),
			);
		}

		$caps = Uniom_Connect_Api::instance()->discover_capabilities();
		wp_send_json_success(
			array(
				'chats'         => $active,
				'archived'      => $archived,
				'counts'        => $counts,
				'unread_total'  => self::unread_count(),
				'accounts'      => $accounts,
				'capabilities'  => $caps,
				'inbox_mode'    => (string) Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ),
				'webhook_url'   => self::webhook_url(),
				'quick_replies' => self::get_quick_replies(),
			)
		);
	}

	public static function ajax_sync_dialogs() {
		self::guard();
		$accounts = Uniom_Connect_Settings::get_accounts();
		if ( empty( $accounts ) ) {
			$accounts = array(
				array(
					'credential_id' => (int) Uniom_Connect_Settings::get( 'credential_id', 0 ),
					'platform'      => (string) Uniom_Connect_Settings::get( 'credential_platform', '' ),
				),
			);
		}

		$synced = 0;
		foreach ( $accounts as $a ) {
			$cid     = (int) ( $a['credential_id'] ?? 0 );
			$api     = Uniom_Connect_Api::for_credential( $cid );
			$dialogs = $api->get_dialogs( 100 );
			if ( is_wp_error( $dialogs ) ) {
				continue;
			}
			Uniom_Connect_Events::cache_chat_index( $dialogs );
			foreach ( $dialogs as $d ) {
				if ( ! is_array( $d ) || ! isset( $d['id'] ) ) {
					continue;
				}
				$last_msg  = isset( $d['last_message'] ) && is_array( $d['last_message'] ) ? $d['last_message'] : array();
				$last_text = isset( $last_msg['text'] ) ? (string) $last_msg['text'] : ( isset( $d['last_message_text'] ) ? (string) $d['last_message_text'] : '' );
				$last_ts   = ! empty( $last_msg['date'] ) ? gmdate( 'Y-m-d H:i:s', (int) $last_msg['date'] ) : null;
				$title     = ! empty( $d['title'] ) ? (string) $d['title'] : trim( ( $d['first_name'] ?? '' ) . ' ' . ( $d['last_name'] ?? '' ) );
				if ( '' === $title && ! empty( $d['username'] ) ) {
					$title = '@' . $d['username'];
				}
				self::upsert_chat(
					$cid,
					(string) $d['id'],
					array(
						'platform'          => (string) ( $a['platform'] ?? '' ),
						'chat_type'         => sanitize_key( (string) ( $d['type'] ?? 'private' ) ),
						'title'             => $title ? $title : (string) $d['id'],
						'username'          => (string) ( $d['username'] ?? '' ),
						'phone'             => (string) ( $d['phone'] ?? $d['phone_number'] ?? '' ),
						'unread_count'      => isset( $d['unread_count'] ) ? (int) $d['unread_count'] : 0,
						'last_message_id'   => (int) ( $last_msg['message_id'] ?? $d['top_message_id'] ?? 0 ),
						'last_message_text' => $last_text,
						'last_message_dir'  => ! empty( $last_msg['out'] ) ? 'out' : 'in',
						'last_message_at'   => $last_ts,
					)
				);
				$synced++;
			}
		}

		self::flush_unread_cache();
		wp_send_json_success( array( 'synced' => $synced ) );
	}

	private static function format_message_row( $row ) {
		$row['id']                  = (int) $row['id'];
		$row['credential_id']       = (int) $row['credential_id'];
		$row['message_id']          = (int) $row['message_id'];
		$row['reply_to_message_id'] = (int) $row['reply_to_message_id'];
		$row['media_size']          = (int) $row['media_size'];
		$row['media_duration']      = (int) $row['media_duration'];
		$row['views_count']         = (int) $row['views_count'];
		$row['is_edited']           = (bool) $row['is_edited'];
		$row['is_deleted']          = (bool) $row['is_deleted'];
		$row['is_pinned']           = (bool) $row['is_pinned'];
		$row['is_read']             = (bool) $row['is_read'];
		$row['media_url']           = ! empty( $row['media_file_id'] ) ? rest_url( self::REST_NAMESPACE . '/media/' . $row['id'] ) : '';
		$row['reactions']           = ! empty( $row['reactions_json'] ) ? json_decode( (string) $row['reactions_json'], true ) : array();
		$row['poll']                = ! empty( $row['poll_json'] ) ? json_decode( (string) $row['poll_json'], true ) : null;
		$row['created_iso']         = (string) $row['created'];
		return $row;
	}

	public static function ajax_messages() {
		self::guard();
		global $wpdb;
		$table     = self::table();
		$chats_tbl = self::chats_table();
		$chat_id   = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id   = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$before_id = isset( $_POST['before_id'] ) ? (int) $_POST['before_id'] : 0;
		$limit     = isset( $_POST['limit'] ) ? max( 1, min( 100, (int) $_POST['limit'] ) ) : 50;

		if ( '' === $chat_id ) {
			wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
		}

		// Mark read locally + on gateway when opening the latest page.
		if ( 0 === $before_id ) {
			$wpdb->update(
				$table,
				array( 'is_read' => 1 ),
				array(
					'credential_id' => $cred_id,
					'chat_id'       => $chat_id,
				)
			);
			$wpdb->update(
				$chats_tbl,
				array( 'unread_count' => 0 ),
				array(
					'credential_id' => $cred_id,
					'chat_id'       => $chat_id,
				)
			);
			self::flush_unread_cache();
			// Best-effort gateway read receipt (only on user accounts).
			Uniom_Connect_Api::for_credential( $cred_id )->mark_chat_read( $chat_id );
		}

		$where_extra = $before_id > 0 ? $wpdb->prepare( 'AND id < %d', $before_id ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND is_deleted = 0 {$where_extra} ORDER BY created DESC, id DESC LIMIT %d", $cred_id, $chat_id, $limit ), ARRAY_A );
		$rows = array_reverse( is_array( $rows ) ? $rows : array() );

		// Auto-backfill once if thread is empty locally.
		if ( empty( $rows ) && 0 === $before_id ) {
			self::backfill_history( $cred_id, $chat_id, 40, 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND is_deleted = 0 ORDER BY created DESC, id DESC LIMIT %d", $cred_id, $chat_id, $limit ), ARRAY_A );
			$rows = array_reverse( is_array( $rows ) ? $rows : array() );
		}

		$messages = array_map( array( __CLASS__, 'format_message_row' ), $rows );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$pinned = $wpdb->get_results( $wpdb->prepare( "SELECT id, message_id, text, media_type FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND is_pinned = 1 AND is_deleted = 0 ORDER BY id DESC LIMIT 10", $cred_id, $chat_id ), ARRAY_A );

		wp_send_json_success(
			array(
				'messages'     => $messages,
				'pinned'       => is_array( $pinned ) ? $pinned : array(),
				'has_more'     => count( $rows ) >= $limit,
				'unread_total' => self::unread_count(),
			)
		);
	}

	private static function backfill_history( $cred_id, $chat_id, $limit = 40, $offset_id = 0 ) {
		$api = Uniom_Connect_Api::for_credential( $cred_id );
		$res = $api->get_chat_history( $chat_id, $limit, $offset_id );
		if ( is_wp_error( $res ) ) {
			return 0;
		}
		$msgs = isset( $res['messages'] ) && is_array( $res['messages'] ) ? $res['messages'] : ( isset( $res[0] ) ? $res : array() );
		$n    = 0;
		foreach ( $msgs as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			if ( empty( $m['chat'] ) ) {
				$m['chat'] = array( 'id' => $chat_id );
			}
			if ( self::ingest_update( array( 'message' => $m ), $cred_id ) ) {
				$n++;
			}
		}
		return $n;
	}

	public static function ajax_load_history() {
		self::guard();
		$chat_id   = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id   = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$offset_id = isset( $_POST['offset_id'] ) ? (int) $_POST['offset_id'] : 0;
		$added     = self::backfill_history( $cred_id, $chat_id, 50, $offset_id );
		wp_send_json_success( array( 'added' => $added ) );
	}

	public static function ajax_send() {
		self::guard();
		$chat_id  = isset( $_POST['chat_id'] ) ? Uniom_Connect_Api::canonicalize_chat_id( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$text     = isset( $_POST['text'] ) ? wp_unslash( (string) $_POST['text'] ) : '';
		$reply_to = isset( $_POST['reply_to_message_id'] ) ? (int) $_POST['reply_to_message_id'] : 0;
		$silent   = ! empty( $_POST['silent'] );

		if ( '' === $chat_id ) {
			wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
		}

		$api   = Uniom_Connect_Api::for_credential( $cred_id );
		$extra = array();
		if ( $reply_to > 0 ) {
			$extra['reply_to_message_id'] = $reply_to;
		}
		if ( $silent ) {
			$extra['disable_notification'] = true;
		}
		if ( 'HTML' === Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ) ) {
			$extra['parse_mode'] = 'HTML';
		}

		$idem_key = 'wp-chat-' . get_current_user_id() . '-' . md5( $chat_id . '|' . $text . '|' . microtime( true ) );
		$media    = array();

		// File upload path (multipart).
		if ( ! empty( $_FILES['file']['tmp_name'] ) && is_uploaded_file( $_FILES['file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$file      = $_FILES['file']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			$fname     = sanitize_file_name( (string) ( $file['name'] ?? 'upload' ) );
			$ft        = wp_check_filetype( $fname );
			$mime      = ! empty( $ft['type'] ) ? $ft['type'] : 'application/octet-stream';
			$as_doc    = ! empty( $_POST['as_document'] );
			$method    = 'sendDocument';
			$field_key = 'document';
			$mtype     = 'document';
			if ( ! $as_doc ) {
				if ( 0 === strpos( $mime, 'image/' ) ) {
					$method    = 'sendPhoto';
					$field_key = 'photo';
					$mtype     = 'photo';
				} elseif ( 0 === strpos( $mime, 'video/' ) ) {
					$method    = 'sendVideo';
					$field_key = 'video';
					$mtype     = 'video';
				} elseif ( 0 === strpos( $mime, 'audio/' ) ) {
					$method    = 'sendAudio';
					$field_key = 'audio';
					$mtype     = 'audio';
				}
			}
			$fields = array_merge( array( 'chat_id' => $chat_id, 'caption' => $text ), $extra );
			$res    = $api->call_multipart(
				$method,
				$fields,
				array(
					'field' => $field_key,
					'path'  => $file['tmp_name'],
					'name'  => $fname,
					'mime'  => $mime,
				),
				array( 'idempotency_key' => $idem_key )
			);
			$media = array(
				'type' => $mtype,
				'name' => $fname,
				'mime' => $mime,
				'size' => (int) ( $file['size'] ?? 0 ),
			);
		} else {
			if ( '' === trim( $text ) ) {
				wp_send_json_error( array( 'message' => __( 'Write a message first.', 'uniom-connect' ) ) );
			}
			$res = $api->send_message( $chat_id, $text, $extra, array( 'idempotency_key' => $idem_key ) );
			// Automatic plain-text fallback on HTML parse error.
			if ( is_wp_error( $res ) && false !== stripos( $res->get_error_message(), 'parse' ) && isset( $extra['parse_mode'] ) ) {
				unset( $extra['parse_mode'] );
				$res = $api->send_message( $chat_id, $text, $extra, array( 'idempotency_key' => $idem_key . '-plain' ) );
			}
		}

		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		$msg_id = isset( $res['message_id'] ) ? (int) $res['message_id'] : 0;
		$row_id = self::record_outbound( $cred_id, $chat_id, $text, $msg_id, $media, $reply_to );

		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		wp_send_json_success(
			array(
				'message' => $row ? self::format_message_row( $row ) : array( 'id' => $row_id, 'message_id' => $msg_id, 'text' => $text ),
			)
		);
	}

	public static function ajax_edit() {
		self::guard();
		global $wpdb;
		$row_id = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
		$text   = isset( $_POST['text'] ) ? trim( wp_unslash( (string) $_POST['text'] ) ) : '';
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row || '' === $text ) {
			wp_send_json_error( array( 'message' => __( 'Invalid message.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$res = ! empty( $row['media_type'] )
			? $api->edit_message_caption( $row['chat_id'], (int) $row['message_id'], $text )
			: $api->edit_message_text( $row['chat_id'], (int) $row['message_id'], $text );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$wpdb->update( $table, array( 'text' => $text, 'is_edited' => 1 ), array( 'id' => $row_id ) );
		wp_send_json_success( array( 'text' => $text ) );
	}

	public static function ajax_delete() {
		self::guard();
		global $wpdb;
		$row_ids = isset( $_POST['row_ids'] ) ? array_map( 'intval', (array) $_POST['row_ids'] ) : array();
		if ( isset( $_POST['row_id'] ) ) {
			$row_ids[] = (int) $_POST['row_id'];
		}
		$row_ids = array_values( array_unique( array_filter( $row_ids ) ) );
		if ( empty( $row_ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid message.', 'uniom-connect' ) ) );
		}
		$table = self::table();
		$ph    = implode( ',', array_fill( 0, count( $row_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, credential_id, chat_id, message_id, direction FROM `{$table}` WHERE id IN ({$ph})", $row_ids ), ARRAY_A );
		$by_chat = array();
		foreach ( (array) $rows as $r ) {
			if ( 'out' === $r['direction'] && (int) $r['message_id'] > 0 ) {
				$key             = $r['credential_id'] . '|' . $r['chat_id'];
				$by_chat[ $key ] = $by_chat[ $key ] ?? array( 'cred' => (int) $r['credential_id'], 'chat' => $r['chat_id'], 'ids' => array() );
				$by_chat[ $key ]['ids'][] = (int) $r['message_id'];
			}
			$wpdb->update( $table, array( 'is_deleted' => 1 ), array( 'id' => (int) $r['id'] ) );
		}
		foreach ( $by_chat as $group ) {
			$api = Uniom_Connect_Api::for_credential( $group['cred'] );
			if ( count( $group['ids'] ) > 1 ) {
				$api->delete_messages( $group['chat'], $group['ids'] );
			} else {
				$api->delete_message( $group['chat'], $group['ids'][0] );
			}
		}
		wp_send_json_success( array( 'deleted' => count( $row_ids ) ) );
	}

	public static function ajax_forward() {
		self::guard();
		global $wpdb;
		$row_id         = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
		$target_chat_id = isset( $_POST['target_chat_id'] ) ? Uniom_Connect_Api::canonicalize_chat_id( wp_unslash( $_POST['target_chat_id'] ) ) : '';
		$hide_sender    = ! empty( $_POST['hide_sender'] );
		$table          = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row || '' === $target_chat_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid forward request.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$res = $hide_sender
			? $api->copy_message( $target_chat_id, $row['chat_id'], (int) $row['message_id'] )
			: $api->forward_message( $target_chat_id, $row['chat_id'], (int) $row['message_id'] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		wp_send_json_success( array( 'forwarded' => true ) );
	}

	public static function ajax_pin() {
		self::guard();
		global $wpdb;
		$row_id = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
		$pin    = ! empty( $_POST['pin'] );
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Invalid message.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$res = $pin ? $api->pin_chat_message( $row['chat_id'], (int) $row['message_id'] ) : $api->unpin_chat_message( $row['chat_id'], (int) $row['message_id'] );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$wpdb->update( $table, array( 'is_pinned' => $pin ? 1 : 0 ), array( 'id' => $row_id ) );
		wp_send_json_success( array( 'pinned' => $pin ) );
	}

	public static function ajax_react() {
		self::guard();
		global $wpdb;
		$row_id = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
		$emoji  = isset( $_POST['emoji'] ) ? sanitize_text_field( wp_unslash( $_POST['emoji'] ) ) : '';
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Invalid message.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$res = $api->set_message_reaction( $row['chat_id'], (int) $row['message_id'], $emoji );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$reactions = ! empty( $row['reactions_json'] ) ? json_decode( (string) $row['reactions_json'], true ) : array();
		if ( ! is_array( $reactions ) ) {
			$reactions = array();
		}
		if ( '' !== $emoji ) {
			$reactions[ $emoji ] = isset( $reactions[ $emoji ] ) ? $reactions[ $emoji ] + 1 : 1;
		}
		$wpdb->update( $table, array( 'reactions_json' => wp_json_encode( $reactions ) ), array( 'id' => $row_id ) );
		wp_send_json_success( array( 'reactions' => $reactions ) );
	}

	public static function ajax_poll_action() {
		self::guard();
		global $wpdb;
		$row_id = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'vote';
		$opts   = isset( $_POST['options'] ) ? array_map( 'intval', (array) $_POST['options'] ) : array();
		$table  = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d LIMIT 1", $row_id ), ARRAY_A );
		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Poll not found.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( (int) $row['credential_id'] );
		$res = 'stop' === $op
			? $api->stop_poll( $row['chat_id'], (int) $row['message_id'] )
			: $api->vote_poll( $row['chat_id'], (int) $row['message_id'], $opts );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		if ( is_array( $res ) && isset( $res['options'] ) ) {
			$wpdb->update( $table, array( 'poll_json' => wp_json_encode( $res ) ), array( 'id' => $row_id ) );
		}
		wp_send_json_success( array( 'poll' => $res ) );
	}

	public static function ajax_meta_action() {
		self::guard();
		global $wpdb;
		$chat_id = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$op      = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$table   = self::chats_table();
		$where   = array( 'credential_id' => $cred_id, 'chat_id' => $chat_id );

		switch ( $op ) {
			case 'pin':
				$wpdb->update( $table, array( 'is_pinned' => 1 ), $where );
				break;
			case 'unpin':
				$wpdb->update( $table, array( 'is_pinned' => 0 ), $where );
				break;
			case 'mute':
				$wpdb->update( $table, array( 'is_muted' => 1 ), $where );
				break;
			case 'unmute':
				$wpdb->update( $table, array( 'is_muted' => 0 ), $where );
				break;
			case 'archive':
				$wpdb->update( $table, array( 'is_archived' => 1 ), $where );
				break;
			case 'unarchive':
				$wpdb->update( $table, array( 'is_archived' => 0 ), $where );
				break;
			case 'unread':
				$wpdb->update( $table, array( 'unread_count' => 1 ), $where );
				Uniom_Connect_Api::for_credential( $cred_id )->mark_chat_unread( $chat_id );
				break;
			case 'read':
				$wpdb->update( $table, array( 'unread_count' => 0 ), $where );
				Uniom_Connect_Api::for_credential( $cred_id )->mark_chat_read( $chat_id );
				break;
		}
		self::flush_unread_cache();
		wp_send_json_success( array( 'unread_total' => self::unread_count() ) );
	}

	public static function ajax_search() {
		self::guard();
		global $wpdb;
		$q   = isset( $_POST['q'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['q'] ) ) ) : '';
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'messages';

		$chats_tbl = self::chats_table();
		$inbox_tbl = self::table();
		$like      = '%' . $wpdb->esc_like( $q ) . '%';

		if ( 'chats' === $tab ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, credential_id, chat_id, title, username, phone, chat_type, platform FROM `{$chats_tbl}` WHERE title LIKE %s OR username LIKE %s OR phone LIKE %s ORDER BY last_message_at DESC LIMIT 30", $like, $like, $like ), ARRAY_A );
			wp_send_json_success( array( 'results' => is_array( $rows ) ? $rows : array() ) );
		}

		$type_sql = '';
		if ( 'media' === $tab ) {
			$type_sql = "AND m.media_type IN ('photo','video','animation')";
		} elseif ( 'files' === $tab ) {
			$type_sql = "AND m.media_type IN ('document','audio','voice')";
		} elseif ( 'links' === $tab ) {
			$type_sql = "AND (m.text LIKE '%http://%' OR m.text LIKE '%https://%')";
		}

		$q_sql  = '' !== $q ? $wpdb->prepare( 'AND (m.text LIKE %s OR m.media_name LIKE %s OR c.title LIKE %s)', $like, $like, $like ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT m.id, m.credential_id, m.chat_id, m.message_id, m.text, m.media_type, m.media_name, m.created, c.title AS chat_title FROM `{$inbox_tbl}` m LEFT JOIN `{$chats_tbl}` c ON c.credential_id = m.credential_id AND c.chat_id = m.chat_id WHERE m.is_deleted = 0 {$type_sql} {$q_sql} ORDER BY m.created DESC, m.id DESC LIMIT 40", ARRAY_A );

		foreach ( (array) $rows as &$r ) {
			$r['media_url']   = ! empty( $r['media_type'] ) ? rest_url( self::REST_NAMESPACE . '/media/' . (int) $r['id'] ) : '';
			$r['created_fmt'] = Uniom_Connect_Jalali::format_datetime( $r['created'], true );
		}
		wp_send_json_success( array( 'results' => is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Profile Drawer: chat info + shared Media/Files/Links/Voice + WooCommerce Customer Lookup!
	 */
	public static function ajax_profile() {
		self::guard();
		global $wpdb;
		$chat_id     = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id     = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$tab         = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'media';
		$include_woo = isset( $_POST['include_woo'] ) ? sanitize_text_field( wp_unslash( $_POST['include_woo'] ) ) : '1';

		$chats_tbl = self::chats_table();
		$inbox_tbl = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$chat = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$chats_tbl}` WHERE credential_id = %d AND chat_id = %s LIMIT 1", $cred_id, $chat_id ), ARRAY_A );

		$items = array();
		if ( 'members' === $tab && $chat && in_array( $chat['chat_type'], array( 'group', 'supergroup', 'channel' ), true ) ) {
			$res = Uniom_Connect_Api::for_credential( $cred_id )->get_chat_members( $chat_id, 50 );
			if ( ! is_wp_error( $res ) && ! empty( $res['members'] ) ) {
				$items = $res['members'];
			}
		} else {
			$where_tab = "AND media_type IN ('photo','video','animation')";
			if ( 'files' === $tab ) {
				$where_tab = "AND media_type = 'document'";
			} elseif ( 'links' === $tab ) {
				$where_tab = "AND (text LIKE '%http://%' OR text LIKE '%https://%')";
			} elseif ( 'voice' === $tab ) {
				$where_tab = "AND media_type IN ('voice','audio')";
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, message_id, text, media_type, media_name, media_size, created FROM `{$inbox_tbl}` WHERE credential_id = %d AND chat_id = %s AND is_deleted = 0 {$where_tab} ORDER BY id DESC LIMIT 30", $cred_id, $chat_id ), ARRAY_A );
			foreach ( (array) $rows as $r ) {
				$r['media_url']   = ! empty( $r['media_type'] ) ? rest_url( self::REST_NAMESPACE . '/media/' . (int) $r['id'] ) : '';
				$r['created_fmt'] = Uniom_Connect_Jalali::format_datetime( $r['created'], false );
				$items[]          = $r;
			}
		}

		// WooCommerce customer order lookup by phone number (optional & 30s cached).
		$woo_customer = null;
		if ( '0' !== $include_woo && class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' ) ) {
			$woo_cache_key = 'uniom_wc_prof_' . md5( $cred_id . ':' . $chat_id );
			$woo_cached    = get_transient( $woo_cache_key );
			if ( is_array( $woo_cached ) ) {
				$woo_customer = ! empty( $woo_cached['_empty'] ) ? null : $woo_cached;
			} else {
				$phone = (string) ( $chat['phone'] ?? '' );
				if ( '' === $phone && 0 === strpos( $chat_id, '+' ) ) {
					$phone = $chat_id;
				}
				$norm = Uniom_Connect_Api::normalize_phone( $phone );
				if ( '' !== $norm ) {
					$local  = ( 0 === strpos( $norm, '+98' ) ) ? '0' . substr( $norm, 3 ) : $norm;
					$orders = wc_get_orders(
						array(
							'billing_phone' => $norm,
							'limit'         => 5,
							'orderby'       => 'date',
							'order'         => 'DESC',
						)
					);
					if ( empty( $orders ) && $local !== $norm ) {
						$orders = wc_get_orders(
							array(
								'billing_phone' => $local,
								'limit'         => 5,
								'orderby'       => 'date',
								'order'         => 'DESC',
							)
						);
					}
					if ( ! empty( $orders ) ) {
						$order_list  = array();
						$total_spent = 0.0;
						$statuses    = wc_get_order_statuses();
						foreach ( $orders as $o ) {
							$st           = $o->get_status();
							$tracking     = Uniom_Connect_Templates::order_tracking( $o );
							$total_spent += (float) $o->get_total();
							$order_list[] = array(
								'id'            => $o->get_id(),
								'number'        => $o->get_order_number(),
								'status'        => isset( $statuses[ 'wc-' . $st ] ) ? $statuses[ 'wc-' . $st ] : $st,
								'total'         => wp_strip_all_tags( html_entity_decode( $o->get_formatted_order_total(), ENT_QUOTES, 'UTF-8' ) ),
								'date'          => $o->get_date_created() ? Uniom_Connect_Jalali::format_datetime( $o->get_date_created()->getTimestamp(), false ) : '',
								'tracking_code' => $tracking['code'],
								'edit_url'      => $o->get_edit_order_url(),
							);
						}
						$woo_customer = array(
							'name'        => trim( $orders[0]->get_formatted_billing_full_name() ),
							'email'       => $orders[0]->get_billing_email(),
							'phone'       => $orders[0]->get_billing_phone(),
							'order_count' => count( $orders ),
							'total_spent' => wp_strip_all_tags( html_entity_decode( wc_price( $total_spent ), ENT_QUOTES, 'UTF-8' ) ),
							'orders'      => $order_list,
						);
					}
				}
				set_transient( $woo_cache_key, $woo_customer ? $woo_customer : array( '_empty' => true ), 30 );
			}
		}

		wp_send_json_success(
			array(
				'chat'         => $chat,
				'items'        => $items,
				'woo_customer' => $woo_customer,
			)
		);
	}

	public static function ajax_contacts() {
		self::guard();
		$cred_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$res     = Uniom_Connect_Api::for_credential( $cred_id )->get_contacts();
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		$contacts = isset( $res['contacts'] ) && is_array( $res['contacts'] ) ? $res['contacts'] : ( isset( $res[0] ) ? $res : array() );
		wp_send_json_success( array( 'contacts' => $contacts ) );
	}

	public static function ajax_resolve() {
		self::guard();
		$cred_id  = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$target   = isset( $_POST['target'] ) ? Uniom_Connect_Api::canonicalize_chat_id( wp_unslash( $_POST['target'] ) ) : '';
		if ( '' === $target ) {
			wp_send_json_error( array( 'message' => __( 'Enter a phone number, @username, or chat ID.', 'uniom-connect' ) ) );
		}
		$api = Uniom_Connect_Api::for_credential( $cred_id );
		if ( '@' === $target[0] ) {
			$res = $api->resolve_username( $target );
			if ( ! is_wp_error( $res ) && ! empty( $res['id'] ) ) {
				$title = ! empty( $res['title'] ) ? $res['title'] : trim( ( $res['first_name'] ?? '' ) . ' ' . ( $res['last_name'] ?? '' ) );
				self::upsert_chat(
					$cred_id,
					(string) $res['id'],
					array(
						'chat_type' => sanitize_key( (string) ( $res['type'] ?? 'private' ) ),
						'title'     => $title ? $title : $target,
						'username'  => ltrim( $target, '@' ),
					)
				);
				wp_send_json_success( array( 'chat_id' => (string) $res['id'], 'title' => $title ? $title : $target ) );
			}
		}
		self::upsert_chat(
			$cred_id,
			$target,
			array(
				'chat_type' => 'private',
				'title'     => $target,
				'phone'     => 0 === strpos( $target, '+' ) ? $target : '',
			)
		);
		wp_send_json_success( array( 'chat_id' => $target, 'title' => $target ) );
	}

	public static function ajax_sync_states() {
		self::guard();
		global $wpdb;
		$chat_id = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$cred_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$table   = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, message_id FROM `{$table}` WHERE credential_id = %d AND chat_id = %s AND direction = 'out' AND message_id > 0 ORDER BY id DESC LIMIT 30", $cred_id, $chat_id ), ARRAY_A );
		if ( empty( $rows ) ) {
			wp_send_json_success( array( 'states' => array() ) );
		}
		$batch = array();
		foreach ( $rows as $r ) {
			$batch[] = array( 'chat_id' => $chat_id, 'message_id' => (int) $r['message_id'] );
		}
		$res    = Uniom_Connect_Api::for_credential( $cred_id )->get_message_states( $batch );
		$states = array();
		if ( ! is_wp_error( $res ) && ! empty( $res['items'] ) ) {
			foreach ( $res['items'] as $idx => $it ) {
				if ( isset( $rows[ $idx ] ) && ! empty( $it['seen_state'] ) && 'unknown' !== $it['seen_state'] ) {
					$st = sanitize_key( (string) $it['seen_state'] );
					$wpdb->update( $table, array( 'delivery_state' => $st ), array( 'id' => (int) $rows[ $idx ]['id'] ) );
					$states[ (int) $rows[ $idx ]['id'] ] = $st;
				}
			}
		}
		wp_send_json_success( array( 'states' => $states ) );
	}

	public static function get_quick_replies() {
		$saved = get_option( 'uniom_connect_quick_replies', null );
		if ( is_array( $saved ) ) {
			return $saved;
		}
		if ( Uniom_Connect_Jalali::is_persian() ) {
			return array(
				array( 'title' => 'سلام و خوشامدگویی', 'text' => 'سلام، وقت بخیر. چطور می‌توانم کمکتان کنم؟' ),
				array( 'title' => 'در حال پیگیری سفارش', 'text' => 'سفارش شما در حال بررسی و آماده‌سازی است. به محض ارسال، کد رهگیری برایتان فرستاده می‌شود.' ),
				array( 'title' => 'تشکر از خرید', 'text' => 'ممنون از خرید و همراهی شما. اگر سؤال دیگری داشتید در خدمتیم.' ),
			);
		}
		return array(
			array( 'title' => 'Greeting', 'text' => 'Hello! How can we help you today?' ),
			array( 'title' => 'Order in progress', 'text' => 'Your order is being prepared. We will send your tracking code as soon as it ships.' ),
			array( 'title' => 'Thank you', 'text' => 'Thank you for shopping with us! Let us know if you need anything else.' ),
		);
	}

	public static function ajax_quick_replies() {
		self::guard();
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : 'list';
		if ( 'save' === $op ) {
			$raw   = isset( $_POST['items'] ) ? json_decode( wp_unslash( (string) $_POST['items'] ), true ) : array();
			$clean = array();
			if ( is_array( $raw ) ) {
				foreach ( array_slice( $raw, 0, 30 ) as $it ) {
					if ( ! is_array( $it ) ) {
						continue;
					}
					$title = sanitize_text_field( (string) ( $it['title'] ?? '' ) );
					$text  = sanitize_textarea_field( (string) ( $it['text'] ?? '' ) );
					if ( '' !== $title && '' !== $text ) {
						$clean[] = array( 'title' => $title, 'text' => $text );
					}
				}
			}
			update_option( 'uniom_connect_quick_replies', $clean, false );
			wp_send_json_success( array( 'items' => $clean ) );
		}
		wp_send_json_success( array( 'items' => self::get_quick_replies() ) );
	}

	/**
	 * Switch between webhook (instant) and polling (1-min cron).
	 * Uses canonical deleteWebhook(drop_pending_updates=false) when turning off.
	 */
	public static function ajax_webhook_set() {
		self::guard();
		$enable = ! empty( $_POST['enable'] );
		$api    = Uniom_Connect_Api::instance();

		if ( $enable ) {
			$url    = self::webhook_url();
			$secret = (string) Uniom_Connect_Settings::get( 'webhook_secret', '' );
			$res    = $api->set_webhook( $url, $secret );
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => $res->get_error_message() ) );
			}
			Uniom_Connect_Settings::set( array( 'inbox_mode' => 'webhook' ) );
			delete_transient( 'uniom_connect_poll_backoff' );
			wp_send_json_success(
				array(
					'mode'    => 'webhook',
					'url'     => $url,
					'message' => __( 'Webhook activated. Replies now arrive immediately.', 'uniom-connect' ),
				)
			);
		}

		$res = $api->delete_webhook( false );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		Uniom_Connect_Settings::set( array( 'inbox_mode' => 'poll' ) );
		delete_transient( 'uniom_connect_poll_backoff' );
		wp_send_json_success(
			array(
				'mode'    => 'poll',
				'message' => __( 'Webhook removed. Polling every minute is now active.', 'uniom-connect' ),
			)
		);
	}

	public static function prune() {
		global $wpdb;
		$default = (int) Uniom_Connect_Settings::get( 'inbox_retention_days', 60 );
		$days    = (int) apply_filters( 'uniom_connect_inbox_retention_days', $default );
		if ( $days > 0 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$table  = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE created < %s", $cutoff ) );
			self::flush_unread_cache();
		}
	}
}
