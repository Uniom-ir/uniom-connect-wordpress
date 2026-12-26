<?php
/**
 * Inbox: incoming messages (customer replies) inside wp-admin.
 *
 * Two receive modes:
 *  - webhook (instant): Uniom pushes updates to a REST route on this site.
 *  - poll (works everywhere): a 1-minute cron calls getUpdates.
 *
 * Messages are stored in {prefix}uniom_connect_inbox and rendered in the
 * plugin's Inbox tab, where admins can reply (sendMessage back to the chat).
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Inbox {

	const TABLE_SUFFIX = 'uniom_connect_inbox';
	const TOPIC_OPTION = 'unium_connect_topic_titles';

	/** @var Uniom_Connect_Inbox */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	/**
	 * Create the table on activation.
	 *
	 * `client_msg_id` + `state` exist for the send pipeline: the client sends
	 * one idempotency key per attempt and the row records what happened to it.
	 * Only 'sent' is written today (a failed send lives in the browser bubble
	 * until the reader retries or cancels); 'queued' / 'failed' / 'canceled'
	 * are reserved for a server-side outbox so a failure survives a reload.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		$sql = "CREATE TABLE {$table} (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 update_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 platform VARCHAR(24) NOT NULL DEFAULT '',
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 chat_type VARCHAR(24) NOT NULL DEFAULT '',
 is_forum TINYINT(1) NOT NULL DEFAULT 0,
 thread_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 topic_title VARCHAR(190) NOT NULL DEFAULT '',
 chat_title VARCHAR(190) NOT NULL DEFAULT '',
 sender_id VARCHAR(64) NOT NULL DEFAULT '',
 sender_name VARCHAR(190) NOT NULL DEFAULT '',
 sender_username VARCHAR(120) NOT NULL DEFAULT '',
 direction VARCHAR(8) NOT NULL DEFAULT 'in',
 text LONGTEXT NULL,
 media LONGTEXT NULL,
 reply_mid BIGINT UNSIGNED NOT NULL DEFAULT 0,
 reactions LONGTEXT NULL,
 format LONGTEXT NULL,
 format_text LONGTEXT NULL,
 created DATETIME NOT NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 client_msg_id VARCHAR(64) NULL,
 state VARCHAR(16) NOT NULL DEFAULT 'sent',
 error_text VARCHAR(255) NULL,
 edit_count SMALLINT NOT NULL DEFAULT 0,
 origin VARCHAR(16) NOT NULL DEFAULT '',
 PRIMARY KEY  (id),
 KEY chat_id (chat_id),
 KEY created (created),
 KEY is_read (is_read),
 KEY account_chat (credential_id, chat_id),
 KEY account_thread (credential_id, chat_id, thread_id),
 KEY account_created (credential_id, created),
 KEY account_client_msg (credential_id, client_msg_id)
			) {$charset};";

		dbDelta( $sql );
	}

	/* ---------------------------------------------------------------------
	 * REST webhook (instant mode).
	 * ------------------------------------------------------------------- */

	/**
	 * Register the REST route. URL contains a per-site secret so the endpoint
	 * cannot be enumerated.
	 */
	public static function register_rest_routes() {
		register_rest_route(
			'uniom-connect/v1',
			'/webhook/(?P<secret>[a-zA-Z0-9]{16,64})(?:/(?P<credential>\d+))?',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'callback'            => array( __CLASS__, 'handle_webhook' ),
				'permission_callback' => '__return_true', // Secret in path + header token guard below.
			)
		);
	}

	/**
	 * The webhook URL (secret-token derived). One URL per linked account.
	 *
	 * @param int $credential_id Account (0 = legacy/default route).
	 * @return string
	 */
	public static function webhook_url( $credential_id = 0 ) {
		$url = rest_url( 'uniom-connect/v1/webhook/' . self::webhook_path_secret() );
		if ( $credential_id ) {
			$url .= '/' . (int) $credential_id;
		}
		return $url;
	}

	/**
	 * Secret path segment (constant per site, derived from salts).
	 *
	 * @return string
	 */
	public static function webhook_path_secret() {
		$cached = get_option( 'unium_connect_webhook_path' );
		if ( is_string( $cached ) && 16 <= strlen( $cached ) ) {
			return $cached;
		}
		$secret = substr( hash( 'sha256', wp_salt( 'auth' ) . '|uniom-webhook' ), 0, 32 );
		update_option( 'unium_connect_webhook_path', $secret, false );
		return $secret;
	}

	/**
	 * Shared secret Uniom echoes back in a header (setWebhook secret_token).
	 *
	 * @return string
	 */
	public static function webhook_secret_token( $credential_id = 0 ) {
		if ( $credential_id ) {
			return substr( hash( 'sha256', wp_salt( 'nonce' ) . '|uniom-hook-token|' . (int) $credential_id ), 0, 32 );
		}
		$token = Uniom_Connect_Settings::get( 'webhook_secret' );
		if ( ! is_string( $token ) || strlen( $token ) < 16 ) {
			$token = substr( hash( 'sha256', wp_salt( 'nonce' ) . '|uniom-hook-token' ), 0, 32 );
			Uniom_Connect_Settings::set( 'webhook_secret', $token );
		}
		return $token;
	}

	/**
	 * Webhook handler.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle_webhook( $request ) {
		// Path secret must match.
		if ( ! hash_equals( self::webhook_path_secret(), (string) $request->get_param( 'secret' ) ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		$credential_id = (int) $request->get_param( 'credential' );
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}
		$account = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;
		if ( ! $account && ( $credential_id || ! Uniom_Connect_Settings::is_connected() ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		// GET = connectivity probe.
		if ( 'GET' === $request->get_method() ) {
			return new WP_REST_Response( array( 'ok' => true, 'plugin' => 'uniom-connect', 'credential_id' => $credential_id ) );
		}

		// Header token must match when configured (Telegram-style secret_token).
		// The legacy global token stays accepted on the default route so a
		// webhook configured before the multi-account upgrade keeps working.
		$provided = (string) $request->get_header( 'X-Telegram-Bot-Api-Secret-Token' );
		$token_ok = hash_equals( self::webhook_secret_token( $credential_id ), $provided )
			|| ( ! $request->get_param( 'credential' ) && hash_equals( self::webhook_secret_token( 0 ), $provided ) );
		if ( ! $token_ok ) {
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}

		$update = $request->get_json_params();
		if ( empty( $update ) || ! is_array( $update ) ) {
			return new WP_REST_Response( array( 'ok' => true ) );
		}

		self::ensure_self_updates( $credential_id );
		self::ingest_update( $update, $credential_id );

		// Answer quickly; Uniom retries on timeouts.
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Ask Uniom to also deliver messages sent by the account itself (other
	 * devices) so the Inbox can show them as outgoing. Credential-level
	 * setting, applied at most once a day per account.
	 *
	 * @param int $credential_id Account (0 = every account).
	 */
	public static function ensure_self_updates( $credential_id = 0 ) {
		if ( ! Uniom_Connect_Settings::get( 'inbox_self_updates', true ) ) {
			return;
		}
		if ( ! Uniom_Connect_Settings::has_account_access() ) {
			return;
		}

		if ( $credential_id ) {
			self::apply_self_updates( (int) $credential_id );
			return;
		}
		foreach ( Uniom_Connect_Settings::get_accounts() as $id => $account ) {
			if ( Uniom_Connect_Settings::has_account_key( $id ) ) {
				self::apply_self_updates( (int) $id );
			}
		}
	}

	/**
	 * @param int $credential_id Account.
	 */
	private static function apply_self_updates( $credential_id ) {
		if ( ! $credential_id ) {
			return;
		}
		$key = 'unium_connect_self_updates_' . $credential_id;
		if ( get_transient( $key ) ) {
			return;
		}
		$result = Uniom_Connect_Account::instance()->update_credential_settings(
			Uniom_Connect_Settings::get_pat(),
			$credential_id,
			array( 'include_self_updates' => true )
		);
		if ( ! is_wp_error( $result ) ) {
			set_transient( $key, 1, DAY_IN_SECONDS );
		}
	}

	/* ---------------------------------------------------------------------
	 * Polling (fallback mode).
	 * ------------------------------------------------------------------- */

	/**
	 * Cron poller: one getUpdates cursor per linked account.
	 *
	 * @param int $only_credential Optional account to poll (0 = all).
	 * @return array{accounts:int,updates:int,errors:array}
	 */
	public static function poll( $only_credential = 0 ) {
		$stats = array(
			'accounts' => 0,
			'updates'  => 0,
			'errors'   => array(),
		);

		if ( ! Uniom_Connect_Settings::get( 'inbox_enabled', true ) ) {
			return $stats;
		}
		if ( 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
			return $stats; // Webhook mode handles delivery.
		}

		$accounts = Uniom_Connect_Settings::get_accounts();
		if ( $only_credential ) {
			$accounts = isset( $accounts[ (int) $only_credential ] ) ? array( (int) $only_credential => $accounts[ (int) $only_credential ] ) : array();
		}

		if ( ! $accounts ) {
			// Pre-registry install with only a raw key: keep polling so the
			// inbox works before the account migration has run.
			if ( $only_credential || ! Uniom_Connect_Settings::is_connected() ) {
				return $stats;
			}
			$accounts = array( 0 => array( 'id' => 0, 'platform' => '' ) );
		}

		foreach ( $accounts as $id => $account ) {
			$id = (int) $id;
			if ( $id ? ! Uniom_Connect_Settings::has_account_key( $id ) : ! Uniom_Connect_Settings::is_connected() ) {
				continue;
			}

			$lock = 'unium_connect_poll_lock_' . $id;
			if ( get_transient( $lock ) ) {
				continue; // Another worker is polling this account.
			}
			set_transient( $lock, 1, 25 );

			try {
				self::apply_self_updates( $id );

				$api    = $id ? Uniom_Connect_Api::instance()->for_credential( $id ) : Uniom_Connect_Api::instance();
				$result = $api->get_updates( 0 );
				if ( is_wp_error( $result ) ) {
					$stats['errors'][ $id ] = $result->get_error_message();
					continue;
				}
				if ( ! is_array( $result ) ) {
					continue;
				}

				$max_id = 0;
				foreach ( $result as $update ) {
					self::ingest_update( $update, $id );
					$stats['updates']++;
					if ( isset( $update['update_id'] ) && (int) $update['update_id'] > $max_id ) {
						$max_id = (int) $update['update_id'];
					}
				}
				$api->commit_updates_offset( $max_id, $id );
				$stats['accounts']++;
				if ( $id ) {
					Uniom_Connect_Settings::save_account(
						$id,
						array(
							'last_sync'  => current_time( 'mysql' ),
							'last_error' => '',
						)
					);
				}
			} finally {
				delete_transient( $lock );
			}
		}

		return $stats;
	}

	/* ---------------------------------------------------------------------
	 * Storage.
	 * ------------------------------------------------------------------- */

	/**
	 * Turn one Telegram-style update into inbox rows.
	 *
	 * @param array $update        Raw update.
	 * @param int   $credential_id Account that received it (0 = default).
	 * @return bool Stored?
	 */
	public static function ingest_update( $update, $credential_id = 0 ) {
		global $wpdb;

		$is_edit = isset( $update['edited_message'] ) || isset( $update['edited_channel_post'] );
		$message = null;
		if ( isset( $update['message'] ) && is_array( $update['message'] ) ) {
			$message = $update['message'];
		} elseif ( isset( $update['edited_message'] ) && is_array( $update['edited_message'] ) ) {
			$message = $update['edited_message'];
		} elseif ( isset( $update['channel_post'] ) && is_array( $update['channel_post'] ) ) {
			$message = $update['channel_post'];
		} elseif ( isset( $update['edited_channel_post'] ) && is_array( $update['edited_channel_post'] ) ) {
			$message = $update['edited_channel_post'];
		}

		if ( ! $message ) {
			return false;
		}

		$credential_id = (int) $credential_id;
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}
		$account  = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;
		$platform = $account && isset( $account['platform'] ) ? (string) $account['platform'] : '';

		$chat    = isset( $message['chat'] ) && is_array( $message['chat'] ) ? $message['chat'] : array();
		$from    = isset( $message['from'] ) && is_array( $message['from'] ) ? $message['from'] : array();
		$chat_id = isset( $chat['id'] ) ? (string) $chat['id'] : '';
		if ( '' === $chat_id ) {
			return false;
		}
		// One stored id form per chat so a live update and the same chat read
		// back from the directory (history) share a single thread.
		$chat_id = Uniom_Connect_Directory::canonical_chat_id( $credential_id, $chat_id );

		// Forum supergroup topic (Telegram "subgroup"): messages carry a thread id.
		$thread_id = isset( $message['message_thread_id'] ) ? max( 0, (int) $message['message_thread_id'] ) : 0;
		$is_forum  = ( ! empty( $chat['is_forum'] ) || $thread_id > 0 ) ? 1 : 0;

		$topic_title = '';
		if ( isset( $message['forum_topic_created']['name'] ) ) {
			$topic_title = (string) $message['forum_topic_created']['name'];
		} elseif ( isset( $message['forum_topic_edited']['name'] ) ) {
			$topic_title = (string) $message['forum_topic_edited']['name'];
		}

		// The account's own messages (sent from another device) arrive too
		// when include_self_updates is on — store them as outgoing.
		$me_id = $account && ! empty( $account['identity_id'] ) ? (int) $account['identity_id'] : 0;
		if ( ! $me_id && $credential_id === (int) Uniom_Connect_Settings::get( 'credential_id' ) ) {
			$me_id = (int) Uniom_Connect_Settings::get( 'bot_identity_id' );
		}
		$is_self = $me_id && isset( $from['id'] ) && (int) $from['id'] === $me_id;

		$text = '';
		if ( isset( $message['text'] ) ) {
			$text = (string) $message['text'];
		} elseif ( isset( $message['caption'] ) ) {
			$text = (string) $message['caption'];
		} else {
			// Non-text (photo, voice …): keep a readable marker.
			$kinds = array( 'photo', 'voice', 'video', 'video_note', 'document', 'sticker', 'animation', 'audio', 'location', 'contact' );
			foreach ( $kinds as $kind ) {
				if ( isset( $message[ $kind ] ) ) {
					/* translators: %s: message content kind (photo, voice, …) */
					$text = '[' . sprintf( __( '%s attachment', 'uniom-connect' ), $kind ) . ']';
					break;
				}
			}
		}

		$media     = self::extract_media( $message );
		$reply_mid = isset( $message['reply_to_message']['message_id'] ) ? (int) $message['reply_to_message']['message_id'] : 0;

		$update_id  = isset( $update['update_id'] ) ? (int) $update['update_id'] : 0;
		$message_id = isset( $message['message_id'] ) ? (int) $message['message_id'] : 0;

		/*
		 * A topic created/renamed service message carries the display name.
		 * Rename every stored row of that topic and skip the empty bubble.
		 */
		if ( '' !== $topic_title && $thread_id > 0 ) {
			self::topic_title_remember( $credential_id, $chat_id, $thread_id, $topic_title );
			$wpdb->update(
				self::table(),
				array( 'topic_title' => mb_substr( sanitize_text_field( $topic_title ), 0, 190 ) ),
				array(
					'credential_id' => $credential_id,
					'chat_id'       => $chat_id,
					'thread_id'     => $thread_id,
				)
			);
			if ( '' === $text ) {
				return true;
			}
		}

		/*
		 * An edit reuses the original message id. Update the stored text in
		 * place instead of creating a duplicate thread row.
		 */
		if ( $is_edit && $message_id > 0 ) {
			$existing_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE credential_id = %d AND message_id = %d AND chat_id = %s LIMIT 1',
					$credential_id,
					$message_id,
					$chat_id
				)
			);
			if ( $existing_id ) {
				$wpdb->update(
					self::table(),
					array( 'text' => wp_check_invalid_utf8( $text ) ),
					array( 'id' => $existing_id )
				);
				return true;
			}
		}

		// Idempotency: the same message is stored once per chat. History
		// backfill wraps messages that have no update id, so the update id
		// must not be part of the identity check.
		if ( $message_id > 0 ) {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE credential_id = %d AND message_id = %d AND chat_id = %s LIMIT 1',
					$credential_id,
					$message_id,
					$chat_id
				)
			);
		} else {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE credential_id = %d AND update_id = %d AND message_id = %d AND chat_id = %s LIMIT 1',
					$credential_id,
					$update_id,
					$message_id,
					$chat_id
				)
			);
		}
		if ( $exists ) {
			// The outbound row written at send time may lack the server file
			// ids; the echo update carries them, so enrich instead of ignoring.
			if ( $media ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query(
					$wpdb->prepare(
						'UPDATE ' . self::table() . " SET media = %s WHERE id = %d AND ( media IS NULL OR media = '' )",
						wp_json_encode( $media ),
						(int) $exists
					)
				);
			}
			return false;
		}

		// Keep the topic name learned earlier for every new message in it.
		if ( $thread_id > 0 && '' === $topic_title ) {
			$topic_title = self::topic_title_for( $credential_id, $chat_id, $thread_id );
		}

		$chat_title = '';
		if ( isset( $chat['title'] ) ) {
			$chat_title = (string) $chat['title'];
		} elseif ( isset( $chat['first_name'] ) ) {
			$chat_title = trim( (string) $chat['first_name'] . ' ' . ( isset( $chat['last_name'] ) ? $chat['last_name'] : '' ) );
		} elseif ( isset( $chat['username'] ) ) {
			$chat_title = '@' . $chat['username'];
		}

		$sender_name = '';
		if ( isset( $from['first_name'] ) ) {
			$sender_name = trim( (string) $from['first_name'] . ' ' . ( isset( $from['last_name'] ) ? (string) $from['last_name'] : '' ) );
		}

		$chat_type = isset( $chat['type'] ) ? (string) $chat['type'] : '';
		if ( 'private' === $chat_type && ! $is_self && ! empty( $from['is_bot'] ) ) {
			// A DM with another bot is not a customer chat.
			$chat_type = 'bot';
		}

		/*
		 * Store only chats the site actually works with: private chats, and
		 * groups/channels this account owns (creator or administrator). Bot
		 * DMs are noise. Ownership comes from the directory, which the daily
		 * sync keeps current.
		 */
		$type_group = self::type_group( $chat_type );
		if ( 'bot' === $type_group ) {
			return false;
		}
		if ( '' !== $type_group && 'private' !== $type_group && ! Uniom_Connect_Directory::is_admin_chat( $credential_id, $chat_id ) ) {
			return false;
		}

		// The messenger timestamp, not the poll time: messages fetched late
		// (quiet site, sleeping laptop) keep their true order and date.
		$posted_at = isset( $message['date'] ) ? (int) $message['date'] : 0;
		$created   = $posted_at > 0 ? wp_date( 'Y-m-d H:i:s', $posted_at ) : current_time( 'mysql' );

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'update_id'      => $update_id,
				'message_id'     => $message_id,
				'credential_id'  => $credential_id,
				'platform'       => $platform,
				'chat_id'        => $chat_id,
				'chat_type'      => $chat_type,
				'is_forum'       => $is_forum,
				'thread_id'      => $thread_id,
				'topic_title'    => mb_substr( sanitize_text_field( $topic_title ), 0, 190 ),
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => isset( $from['id'] ) ? (string) $from['id'] : '',
				'sender_name'    => mb_substr( sanitize_text_field( $sender_name ), 0, 190 ),
				'sender_username' => mb_substr( sanitize_text_field( isset( $from['username'] ) ? (string) $from['username'] : '' ), 0, 120 ),
				'direction'      => $is_self ? 'out' : 'in',
				'text'           => wp_check_invalid_utf8( $text ),
				'media'          => $media ? wp_json_encode( $media ) : null,
				'reply_mid'      => $reply_mid,
				'created'        => $created,
				'is_read'        => $is_self ? 1 : 0,
			)
		);

		// Webhook and polling can deliver the same message at the same moment:
		// both pass the existence check above and both insert. Keep only the
		// newest row for this identity.
		if ( $inserted && $message_id > 0 ) {
			$wpdb->query(
				$wpdb->prepare(
					'DELETE FROM ' . self::table() . ' WHERE credential_id = %d AND chat_id = %s AND message_id = %d AND id < %d',
					$credential_id,
					$chat_id,
					$message_id,
					(int) $wpdb->insert_id
				)
			);
		}

		/**
		 * Fires after an inbound message is stored — handy for custom
		 * automations (auto-reply, ticket creation, …).
		 *
		 * @param int   $row_id        Inbox row id.
		 * @param array $update        Raw update payload.
		 * @param int   $credential_id Account that received it.
		 */
		if ( $inserted && ! $is_self ) {
			do_action( 'uniom_connect_inbound_message', (int) $wpdb->insert_id, $update, $credential_id );
		}

		return (bool) $inserted;
	}

	/**
	 * Normalize the media part of a Telegram-shaped message into a small
	 * JSON-safe array (file ids, sizes, names) the inbox UI can render.
	 *
	 * @param array $message Raw message object.
	 * @return array|null
	 */
	public static function extract_media( $message ) {
		if ( ! is_array( $message ) ) {
			return null;
		}

		$s = function ( $v ) {
			return wp_check_invalid_utf8( (string) $v );
		};
		$i = function ( $v ) {
			return (int) $v;
		};

		if ( ! empty( $message['photo'] ) && is_array( $message['photo'] ) ) {
			$sizes = array();
			foreach ( $message['photo'] as $p ) {
				if ( ! is_array( $p ) || empty( $p['file_id'] ) ) {
					continue;
				}
				$sizes[] = array(
					'file_id'        => $s( $p['file_id'] ),
					'file_unique_id' => isset( $p['file_unique_id'] ) ? $s( $p['file_unique_id'] ) : '',
					'width'          => isset( $p['width'] ) ? $i( $p['width'] ) : 0,
					'height'         => isset( $p['height'] ) ? $i( $p['height'] ) : 0,
					'file_size'      => isset( $p['file_size'] ) ? $i( $p['file_size'] ) : 0,
				);
			}
			if ( $sizes ) {
				$big = end( $sizes );
				return array(
					'kind'      => 'photo',
					'file_id'   => $big['file_id'],
					'width'     => $big['width'],
					'height'    => $big['height'],
					'file_size' => $big['file_size'],
					'sizes'     => $sizes,
				);
			}
		}

		$single = array(
			'voice'      => array( 'duration', 'mime_type', 'file_size' ),
			'video'      => array( 'duration', 'mime_type', 'file_size', 'width', 'height', 'file_name' ),
			'video_note' => array( 'duration', 'file_size', 'length' ),
			'audio'      => array( 'duration', 'mime_type', 'file_size', 'title', 'performer', 'file_name' ),
			'animation'  => array( 'duration', 'mime_type', 'file_size', 'width', 'height', 'file_name' ),
			'document'   => array( 'mime_type', 'file_size', 'file_name' ),
			'sticker'    => array( 'emoji', 'file_size', 'width', 'height' ),
		);
		foreach ( $single as $kind => $keys ) {
			if ( empty( $message[ $kind ] ) || ! is_array( $message[ $kind ] ) || empty( $message[ $kind ]['file_id'] ) ) {
				continue;
			}
			$src   = $message[ $kind ];
			$media = array(
				'kind'           => $kind,
				'file_id'        => $s( $src['file_id'] ),
				'file_unique_id' => isset( $src['file_unique_id'] ) ? $s( $src['file_unique_id'] ) : '',
			);
			foreach ( $keys as $key ) {
				if ( ! isset( $src[ $key ] ) ) {
					continue;
				}
				$media[ $key ] = in_array( $key, array( 'duration', 'file_size', 'width', 'height', 'length' ), true )
					? $i( $src[ $key ] )
					: $s( $src[ $key ] );
			}
			if ( 'sticker' === $kind ) {
				$media['is_animated'] = ! empty( $src['is_animated'] ) ? 1 : 0;
				$media['is_video']    = ! empty( $src['is_video'] ) ? 1 : 0;
			}
			if ( ! empty( $src['thumb']['file_id'] ) ) {
				$media['thumb'] = $s( $src['thumb']['file_id'] );
			}
			return $media;
		}

		if ( ! empty( $message['location'] ) && is_array( $message['location'] ) ) {
			return array(
				'kind'      => 'location',
				'latitude'  => isset( $message['location']['latitude'] ) ? (float) $message['location']['latitude'] : 0,
				'longitude' => isset( $message['location']['longitude'] ) ? (float) $message['location']['longitude'] : 0,
			);
		}

		if ( ! empty( $message['contact'] ) && is_array( $message['contact'] ) ) {
			return array(
				'kind'         => 'contact',
				'phone_number' => isset( $message['contact']['phone_number'] ) ? $s( $message['contact']['phone_number'] ) : '',
				'first_name'   => isset( $message['contact']['first_name'] ) ? $s( $message['contact']['first_name'] ) : '',
				'last_name'    => isset( $message['contact']['last_name'] ) ? $s( $message['contact']['last_name'] ) : '',
			);
		}

		return null;
	}

	/**
	 * Store an outbound reply (sent from the Inbox UI) so the thread reads correctly.
	 *
	 * @param string $chat_id       Target chat.
	 * @param string $text          Reply text.
	 * @param int    $message_id    Remote message id (used to dedupe the echo).
	 * @param array  $chat          Optional chat object from the API response.
	 * @param int    $credential_id Account that sent it (0 = default).
	 * @param int    $thread_id     Forum topic id (0 = main chat / General).
	 * @param string $topic_title   Topic name when known.
	 * @param array|null $media     Normalized media (see extract_media).
	 * @param int        $reply_mid Remote message id this reply quotes.
	 * @param array|null $format      Validated composer spans.
	 * @param string|null $format_text Exact text the spans index into. Stored
	 *                                 separately from $text (which stays tag-free
	 *                                 for previews) and only ever rendered as
	 *                                 text nodes through the span whitelist.
	 * @param string     $origin       '' for a human send, 'notification' when
	 *                                 the queue worker mirrors a log row (the
	 *                                 Reports tab uses it to avoid duplicates).
	 * @return int Stored row id (0 when the insert failed).
	 */
	public static function record_outbound( $chat_id, $text, $message_id = 0, $chat = array(), $credential_id = 0, $thread_id = 0, $topic_title = '', $media = null, $reply_mid = 0, $format = null, $format_text = null, $origin = '' ) {
		global $wpdb;

		$credential_id = (int) $credential_id;
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}
		$chat_id = Uniom_Connect_Directory::canonical_chat_id( $credential_id, (string) $chat_id );
		$account = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;

		$me        = $account && ! empty( $account['identity_name'] ) ? (string) $account['identity_name'] : (string) Uniom_Connect_Settings::get( 'bot_identity' );
		$sender_id = $account && ! empty( $account['identity_id'] ) ? (int) $account['identity_id'] : (int) Uniom_Connect_Settings::get( 'bot_identity_id' );
		$platform  = $account && isset( $account['platform'] ) ? (string) $account['platform'] : '';

		// Keep the thread's real title/type (customer or group), not the bot name.
		$thread = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT chat_type, chat_title, is_forum FROM ' . self::table() . ' WHERE credential_id = %d AND chat_id = %s ORDER BY id DESC LIMIT 1',
				$credential_id,
				(string) $chat_id
			),
			ARRAY_A
		);

		$thread_id = max( 0, (int) $thread_id );
		$is_forum  = ( ! empty( $thread['is_forum'] ) || ! empty( $chat['is_forum'] ) || $thread_id > 0 ) ? 1 : 0;
		if ( $thread_id > 0 && '' === $topic_title ) {
			$topic_title = self::topic_title_for( $credential_id, (string) $chat_id, $thread_id );
		} elseif ( $thread_id > 0 ) {
			self::topic_title_remember( $credential_id, (string) $chat_id, $thread_id, $topic_title );
		}

		$chat_title = '';
		if ( isset( $chat['title'] ) ) {
			$chat_title = (string) $chat['title'];
		} elseif ( isset( $chat['first_name'] ) ) {
			$chat_title = trim( (string) $chat['first_name'] . ' ' . ( isset( $chat['last_name'] ) ? $chat['last_name'] : '' ) );
		}

		// Bridges sometimes echo a channel/group send back as the bot's own
		// private chat ("DM", type private). The synced directory knows better.
		$dir_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT chat_type, title FROM ' . Uniom_Connect_Directory::table() . ' WHERE credential_id = %d AND chat_id = %s LIMIT 1',
				$credential_id,
				(string) $chat_id
			),
			ARRAY_A
		);

		$chat_type = ! empty( $thread['chat_type'] ) ? (string) $thread['chat_type'] : '';
		if ( '' === $chat_type && $dir_row && ! empty( $dir_row['chat_type'] ) ) {
			$chat_type = (string) $dir_row['chat_type'];
		}
		if ( '' === $chat_type ) {
			$chat_type = isset( $chat['type'] ) ? (string) $chat['type'] : 'private';
		}

		$title_from_chat = $chat_title;
		$chat_title      = ! empty( $thread['chat_title'] ) ? (string) $thread['chat_title'] : '';
		if ( '' === $chat_title ) {
			$chat_title = '' !== $title_from_chat ? $title_from_chat : '';
		}
		if ( '' === $chat_title && $dir_row && ! empty( $dir_row['title'] ) ) {
			$chat_title = (string) $dir_row['title'];
		}
		if ( '' === $chat_title ) {
			$chat_title = (string) $me;
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'update_id'      => 0,
				'message_id'     => (int) $message_id,
				'credential_id'  => $credential_id,
				'platform'       => $platform,
				'chat_id'        => (string) $chat_id,
				'chat_type'      => $chat_type,
				'is_forum'       => $is_forum,
				'thread_id'      => $thread_id,
				'topic_title'    => mb_substr( sanitize_text_field( $topic_title ), 0, 190 ),
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => (string) $sender_id,
				'sender_name'    => mb_substr( sanitize_text_field( (string) $me ), 0, 190 ),
				'sender_username' => '',
				'direction'      => 'out',
				'text'           => wp_check_invalid_utf8( $text ),
				'media'          => $media ? wp_json_encode( $media ) : null,
				'reply_mid'      => (int) $reply_mid,
				'format'         => is_array( $format ) && $format ? wp_json_encode( array_values( $format ) ) : null,
				'format_text'    => ( is_string( $format_text ) && '' !== $format_text ) ? wp_check_invalid_utf8( $format_text ) : null,
				'created'        => current_time( 'mysql' ),
				'is_read'        => 1,
				'origin'         => 'notification' === $origin ? 'notification' : '',
			)
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Normalize an idempotency key supplied by the browser.
	 *
	 * @param string $value Raw value.
	 * @return string 64 chars max, [A-Za-z0-9_.:-] only.
	 */
	public static function sanitize_client_msg_id( $value ) {
		$value = preg_replace( '/[^A-Za-z0-9_.:\-]/', '', (string) $value );
		return substr( (string) $value, 0, 64 );
	}

	/**
	 * The stored row for one idempotency key, so a retried send is never sent
	 * (or stored) twice.
	 *
	 * @param int    $credential_id Account the message belongs to.
	 * @param string $client_msg_id Idempotency key.
	 * @return array|null
	 */
	public static function find_by_client_msg_id( $credential_id, $client_msg_id ) {
		global $wpdb;

		$client_msg_id = self::sanitize_client_msg_id( $client_msg_id );
		if ( '' === $client_msg_id ) {
			return null;
		}
		$credential_id = (int) $credential_id;
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . ' WHERE credential_id = %d AND client_msg_id = %s ORDER BY id DESC LIMIT 1',
				$credential_id,
				$client_msg_id
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Remember which browser send a stored row belongs to.
	 *
	 * @param int    $row_id        Stored row id.
	 * @param string $client_msg_id Idempotency key.
	 * @return bool
	 */
	public static function stamp_client_msg_id( $row_id, $client_msg_id ) {
		global $wpdb;

		$row_id        = (int) $row_id;
		$client_msg_id = self::sanitize_client_msg_id( $client_msg_id );
		if ( $row_id <= 0 || '' === $client_msg_id ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return false !== $wpdb->update(
			self::table(),
			array( 'client_msg_id' => $client_msg_id ),
			array( 'id' => $row_id )
		);
	}

	/**
	 * One row in the shape the Inbox UI consumes: the columns the renderer
	 * needs plus the stable names the client contract uses.
	 *
	 * @param array $row Raw row from the inbox table.
	 * @return array|null Null when there is no row to describe.
	 */
	public static function ui_row( $row ) {
		if ( ! is_array( $row ) || ! $row ) {
			return null;
		}

		$get = static function ( $key, $default = '' ) use ( $row ) {
			return isset( $row[ $key ] ) ? $row[ $key ] : $default;
		};
		$mid = (int) $get( 'message_id', 0 );
		$tid = (int) $get( 'thread_id', 0 );
		$st  = (string) $get( 'state' );

		return array(
			'id'              => (int) $get( 'id', 0 ),
			'chat_id'         => (string) $get( 'chat_id' ),
			'credential_id'   => (int) $get( 'credential_id', 0 ),
			'mid'             => $mid,
			'message_id'      => $mid,
			'direction'       => (string) $get( 'direction', 'in' ),
			'text'            => (string) $get( 'text' ),
			'date'            => (string) $get( 'created' ),
			'created'         => (string) $get( 'created' ),
			'state'           => '' !== $st ? $st : 'sent',
			'reply_mid'       => (int) $get( 'reply_mid', 0 ),
			'topic_id'        => $tid,
			'thread_id'       => $tid,
			'topic_title'     => (string) $get( 'topic_title' ),
			'chat_type'       => (string) $get( 'chat_type' ),
			'chat_title'      => (string) $get( 'chat_title' ),
			'sender_id'       => (string) $get( 'sender_id' ),
			'sender_name'     => (string) $get( 'sender_name' ),
			'sender_username' => (string) $get( 'sender_username' ),
			'update_id'       => (int) $get( 'update_id', 0 ),
			'is_read'         => (int) $get( 'is_read', 0 ),
			'reactions'       => $get( 'reactions', null ),
			'media'           => $get( 'media', null ),
			'format'          => self::decode_format( $get( 'format', null ) ),
			'format_text'     => (string) $get( 'format_text', '' ),
			'client_msg_id'   => (string) $get( 'client_msg_id' ),
			'edit_count'      => (int) $get( 'edit_count', 0 ),
			'error_text'      => (string) $get( 'error_text' ),
		);
	}

	/* ---------------------------------------------------------------------
	 * Queries for the UI.
	 * ------------------------------------------------------------------- */

	/**
	 * Remember a topic name separately from the message table: Telegram sends
	 * the topic-created service message before the first real chat message, so
	 * there is often no row yet to carry the title.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @param int    $thread_id     Topic id.
	 * @param string $title         Topic name.
	 */
	private static function topic_title_remember( $credential_id, $chat_id, $thread_id, $title ) {
		$thread_id = (int) $thread_id;
		$title     = mb_substr( sanitize_text_field( (string) $title ), 0, 190 );
		if ( $thread_id <= 0 || '' === $title ) {
			return;
		}
		$map = get_option( self::TOPIC_OPTION, array() );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$map[ (int) $credential_id . '|' . (string) $chat_id . '|' . $thread_id ] = $title;
		if ( count( $map ) > 500 ) {
			$map = array_slice( $map, -500, null, true );
		}
		update_option( self::TOPIC_OPTION, $map, false );
	}

	/**
	 * Latest known name of a forum topic.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @param int    $thread_id     Topic id.
	 * @return string
	 */
	private static function topic_title_for( $credential_id, $chat_id, $thread_id ) {
		global $wpdb;
		$thread_id = (int) $thread_id;
		if ( $thread_id <= 0 ) {
			return '';
		}

		$map = get_option( self::TOPIC_OPTION, array() );
		$key = (int) $credential_id . '|' . (string) $chat_id . '|' . $thread_id;
		if ( is_array( $map ) && ! empty( $map[ $key ] ) ) {
			return (string) $map[ $key ];
		}

		return (string) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT topic_title FROM ' . self::table() . " WHERE credential_id = %d AND chat_id = %s AND thread_id = %d AND topic_title <> '' ORDER BY id DESC LIMIT 1",
				(int) $credential_id,
				(string) $chat_id,
				(int) $thread_id
			)
		);
	}

	/**
	 * Classify a raw chat_type into the UI groups.
	 *
	 * @param string $chat_type Raw Telegram chat type.
	 * @return string private|group|channel|bot|''
	 */
	public static function type_group( $chat_type ) {
		$chat_type = (string) $chat_type;
		if ( in_array( $chat_type, array( 'private', 'user' ), true ) ) {
			return 'private';
		}
		if ( in_array( $chat_type, array( 'group', 'supergroup' ), true ) ) {
			return 'group';
		}
		if ( 'channel' === $chat_type ) {
			return 'channel';
		}
		if ( 'bot' === $chat_type ) {
			return 'bot';
		}
		return '';
	}

	/**
	 * Chat types the inbox shows. Private chats are always included; groups
	 * and channels the account owns join in when the store enables them
	 * (Settings → Inbox display), because a shop may answer customers in
	 * private chats only. Bots stay out. A developer can still override the
	 * whole set through this filter.
	 *
	 * @return string[] private|group|channel|bot
	 */
	public static function visible_types() {
		$types = array( 'private' );
		if ( Uniom_Connect_Settings::get( 'inbox_show_admin_chats', false ) ) {
			$types[] = 'group';
			$types[] = 'channel';
		}
		$types = apply_filters( 'unium_inbox_visible_types', $types );
		$types = array_values( array_intersect( array( 'private', 'group', 'channel', 'bot' ), (array) $types ) );
		return $types ? $types : array( 'private' );
	}

	/**
	 * SQL condition matching rows of the given type groups.
	 *
	 * @param string[] $groups private|group|channel|bot
	 * @return string
	 */
	private static function type_sql( $groups ) {
		$map   = array(
			'private' => "t.chat_type IN ('private','user')",
			'group'   => "t.chat_type IN ('group','supergroup')",
			'channel' => "t.chat_type = 'channel'",
			'bot'     => "t.chat_type = 'bot'",
		);
		$parts = array();
		foreach ( (array) $groups as $group ) {
			if ( isset( $map[ $group ] ) ) {
				$parts[] = $map[ $group ];
			}
		}
		return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '1=0';
	}

	/**
	 * Thread list (latest message per account + chat) with filters.
	 *
	 * @param array $args { credential_id, platform, type, unread, search, limit }
	 * @return array[]
	 */
	public static function threads( $args = array() ) {
		global $wpdb;
		$table = self::table();

		$args = wp_parse_args(
			$args,
			array(
				'credential_id' => 0,
				'platform'      => '',
				'type'          => '',
				'unread'        => false,
				'search'        => '',
				'limit'         => 100,
			)
		);

		$where  = array( '1=1' );
		$params = array();

		if ( (int) $args['credential_id'] > 0 ) {
			$where[]  = 't.credential_id = %d';
			$params[] = (int) $args['credential_id'];
		}
		if ( '' !== (string) $args['platform'] ) {
			$where[]  = 't.platform = %s';
			$params[] = sanitize_key( (string) $args['platform'] );
		}
		$visible = self::visible_types();
		$type    = (string) $args['type'];
		if ( ! in_array( $type, $visible, true ) ) {
			$type = ''; // Hidden or unknown type → stay on the visible set.
		}
		$where[] = self::type_sql( $type ? array( $type ) : $visible );
		if ( '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = "EXISTS (SELECT 1 FROM {$table} s WHERE s.credential_id = t.credential_id AND s.chat_id = t.chat_id AND (s.text LIKE %s OR s.chat_title LIKE %s OR s.chat_id LIKE %s))";
			array_push( $params, $like, $like, $like );
		}
		if ( ! empty( $args['unread'] ) ) {
			$where[] = "(SELECT COUNT(*) FROM {$table} u2 WHERE u2.credential_id = t.credential_id AND u2.chat_id = t.chat_id AND u2.is_read = 0 AND u2.direction = 'in') > 0";
		}
		if ( array_intersect( array( 'group', 'channel' ), $visible ) ) {
			// Only chats this account owns; hides rows stored before the gate existed.
			$dir     = Uniom_Connect_Directory::table();
			$where[] = "( t.chat_type IN ('private','user') OR EXISTS ( SELECT 1 FROM {$dir} d WHERE d.credential_id = t.credential_id AND d.chat_id = t.chat_id AND d.is_admin = 1 ) )";
		}

		$where_sql = implode( ' AND ', $where );
		$limit     = max( 1, min( 200, (int) $args['limit'] ) );

		// Portable query (MySQL + WP SQLite): avoid LPAD/SUBSTRING_INDEX/GROUP_CONCAT
		// ordering tricks. Fetch recent matching rows and collapse to one per chat in PHP.
		$scan_limit = max( $limit * 20, 400 );
		$sql = "SELECT t.credential_id, t.platform, t.chat_id, t.chat_type, t.is_forum, t.chat_title,
				       t.text AS last_text, t.created AS last_at, t.direction AS last_dir, t.id AS _id
				FROM {$table} t
				WHERE {$where_sql}
				ORDER BY t.created DESC, t.id DESC
				LIMIT %d";

		$params[] = $scan_limit;
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		// Collapse to the latest row per (credential_id, chat_id), preserving order.
		$picked = array();
		$seen   = array();
		foreach ( $rows as $row ) {
			$key = (int) $row['credential_id'] . '|' . (string) $row['chat_id'];
			if ( isset( $seen[ $key ] ) ) {
				// Keep a better title if the latest row had none.
				if ( '' === trim( (string) $picked[ $seen[ $key ] ]['chat_title'] ) && '' !== trim( (string) $row['chat_title'] ) ) {
					$picked[ $seen[ $key ] ]['chat_title'] = $row['chat_title'];
				}
				continue;
			}
			$seen[ $key ] = count( $picked );
			$picked[]     = $row;
			if ( count( $picked ) >= $limit ) {
				break;
			}
		}
		$rows = $picked;

		// Unread counts + topic counts per chat (small N, portable).
		foreach ( $rows as &$row ) {
			$row['unread'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE credential_id = %d AND chat_id = %s AND is_read = 0 AND direction = 'in'",
					(int) $row['credential_id'],
					(string) $row['chat_id']
				)
			);
			$row['topic_count'] = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT thread_id) FROM {$table} WHERE credential_id = %d AND chat_id = %s AND thread_id > 0",
					(int) $row['credential_id'],
					(string) $row['chat_id']
				)
			);
		}
		unset( $row );

		// Sparse private updates carry no chat object, so chat_title can be
		// empty on every row. Fall back to the synced directory name, then to
		// the latest inbound sender (e.g. a Bale bot that sends no title).
		$untitled = array();
		foreach ( $rows as $i => $row ) {
			if ( '' === trim( (string) $row['chat_title'] ) ) {
				$untitled[ $i ] = true;
			}
		}
		if ( $untitled ) {
			$dir = Uniom_Connect_Directory::table();

			$pair_sql = array();
			$pair_par = array();
			foreach ( array_keys( $untitled ) as $i ) {
				$pair_sql[] = '( credential_id = %d AND chat_id = %s )';
				$pair_par[] = (int) $rows[ $i ]['credential_id'];
				$pair_par[] = (string) $rows[ $i ]['chat_id'];
			}

			$dir_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT credential_id, chat_id, title FROM {$dir} WHERE title <> '' AND ( " . implode( ' OR ', $pair_sql ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$pair_par
				),
				ARRAY_A
			);
			$dir_titles = array();
			foreach ( is_array( $dir_rows ) ? $dir_rows : array() as $dr ) {
				$dir_titles[ (int) $dr['credential_id'] . '|' . (string) $dr['chat_id'] ] = (string) $dr['title'];
			}
			foreach ( array_keys( $untitled ) as $i ) {
				$key = (int) $rows[ $i ]['credential_id'] . '|' . (string) $rows[ $i ]['chat_id'];
				if ( isset( $dir_titles[ $key ] ) && '' !== $dir_titles[ $key ] ) {
					$rows[ $i ]['chat_title'] = $dir_titles[ $key ];
					unset( $untitled[ $i ] );
				}
			}

			$pair_sql = array();
			$pair_par = array();
			foreach ( array_keys( $untitled ) as $i ) {
				if ( ! in_array( (string) $rows[ $i ]['chat_type'], array( 'private', 'user' ), true ) ) {
					continue;
				}
				$pair_sql[] = '( i.credential_id = %d AND i.chat_id = %s )';
				$pair_par[] = (int) $rows[ $i ]['credential_id'];
				$pair_par[] = (string) $rows[ $i ]['chat_id'];
			}
			if ( $pair_sql ) {
				$sender_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT i.credential_id, i.chat_id, i.sender_name, i.sender_username
						 FROM {$table} i
						 JOIN ( SELECT credential_id, chat_id, MAX( CONCAT( created, '|', LPAD( id, 20, '0' ) ) ) AS last_key
						        FROM {$table} WHERE direction = 'in' GROUP BY credential_id, chat_id ) li
						   ON li.credential_id = i.credential_id AND li.chat_id = i.chat_id AND li.last_key = CONCAT( i.created, '|', LPAD( i.id, 20, '0' ) )
						 WHERE ( " . implode( ' OR ', $pair_sql ) . ' )', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						$pair_par
					),
					ARRAY_A
				);
				foreach ( is_array( $sender_rows ) ? $sender_rows : array() as $sr ) {
					$name = trim( (string) $sr['sender_name'] );
					if ( '' === $name && '' !== (string) $sr['sender_username'] ) {
						$name = '@' . $sr['sender_username'];
					}
					if ( '' === $name ) {
						continue;
					}
					foreach ( array_keys( $untitled ) as $i ) {
						if ( (int) $rows[ $i ]['credential_id'] === (int) $sr['credential_id'] && (string) $rows[ $i ]['chat_id'] === (string) $sr['chat_id'] ) {
							$rows[ $i ]['chat_title'] = $name;
							unset( $untitled[ $i ] );
						}
					}
				}
			}
		}

		$accounts = Uniom_Connect_Accounts::views();
		$legacy_ok = Uniom_Connect_Settings::is_connected();
		foreach ( $rows as &$row ) {
			$id   = (int) $row['credential_id'];
			$view = isset( $accounts[ $id ] ) ? $accounts[ $id ] : null;
			$row['topic_count'] = (int) $row['topic_count'];
			$row['is_forum']    = (int) $row['is_forum'];
			$row['type_group']  = self::type_group( (string) $row['chat_type'] );
			if ( ! $row['platform'] && $view ) {
				$row['platform'] = $view['platform'];
			}
			$row['platform_label']   = $view ? $view['platform_label'] : Uniom_Connect_Accounts::platform_label( (string) $row['platform'] );
			$row['account_label']    = $view ? Uniom_Connect_Accounts::filter_label( $view ) : '';
			$row['account_online']   = $view ? ( $view['is_on'] && $view['has_key'] ) : ( ! $id && $legacy_ok );
			$row['account_needs_reauth'] = $view ? $view['needs_reauth'] : false;
			// A bare-key install (no registry) routes through credential 0.
			$row['account_missing']  = $view ? ! $view['has_key'] : ( $id ? true : ! $legacy_ok );
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Filter-bar counters: unread totals plus conversation counts per
	 * platform and chat type (the numbers shown on the filter chips).
	 *
	 * @return array{total_unread:int,platforms:array,accounts:array,types:array,chat_platforms:array,chat_types:array}
	 */
	public static function facets() {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			"SELECT credential_id, platform, chat_type,
			        SUM(CASE WHEN is_read = 0 AND direction = 'in' THEN 1 ELSE 0 END) AS unread
			 FROM {$table} t
			 WHERE ( t.chat_type IN ('private','user') OR EXISTS ( SELECT 1 FROM " . Uniom_Connect_Directory::table() . " d WHERE d.credential_id = t.credential_id AND d.chat_id = t.chat_id AND d.is_admin = 1 ) )
			 GROUP BY credential_id, platform, chat_type",
			ARRAY_A
		);

		$accounts  = Uniom_Connect_Accounts::views();
		$visible   = self::visible_types();
		$platforms = array();
		$by_acc    = array();
		$types     = array_fill_keys( $visible, 0 );
		$total     = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$type = self::type_group( (string) $row['chat_type'] );
			if ( ! in_array( $type, $visible, true ) ) {
				continue; // Hidden type → keep it out of every counter.
			}
			$count = (int) $row['unread'];
			$id    = (int) $row['credential_id'];
			$slug  = (string) $row['platform'];
			if ( ! $slug && isset( $accounts[ $id ] ) ) {
				$slug = $accounts[ $id ]['platform'];
			}
			if ( $slug ) {
				$platforms[ $slug ] = isset( $platforms[ $slug ] ) ? $platforms[ $slug ] + $count : $count;
			}
			$types[ $type ] += $count;
			$by_acc[ $id ] = isset( $by_acc[ $id ] ) ? $by_acc[ $id ] + $count : $count;
			$total        += $count;
		}

		// Conversation counts per platform/type for the chip numbers.
		$chat_rows = $wpdb->get_results(
			"SELECT t.credential_id, t.platform, t.chat_type, COUNT(*) AS chats
			 FROM {$table} t
			 JOIN ( SELECT credential_id, chat_id, MAX(id) AS max_id FROM {$table} GROUP BY credential_id, chat_id ) m
			   ON m.credential_id = t.credential_id AND m.chat_id = t.chat_id AND m.max_id = t.id
			 GROUP BY t.credential_id, t.platform, t.chat_type",
			ARRAY_A
		);

		$chat_platforms = array();
		$chat_types     = array_fill_keys( $visible, 0 );
		foreach ( is_array( $chat_rows ) ? $chat_rows : array() as $row ) {
			$type = self::type_group( (string) $row['chat_type'] );
			if ( ! in_array( $type, $visible, true ) ) {
				continue;
			}
			$chats = (int) $row['chats'];
			$id    = (int) $row['credential_id'];
			$slug  = (string) $row['platform'];
			if ( ! $slug && isset( $accounts[ $id ] ) ) {
				$slug = $accounts[ $id ]['platform'];
			}
			if ( $slug ) {
				$chat_platforms[ $slug ] = isset( $chat_platforms[ $slug ] ) ? $chat_platforms[ $slug ] + $chats : $chats;
			}
			$chat_types[ $type ] += $chats;
		}

		return array(
			'total_unread'   => $total,
			'platforms'      => $platforms,
			'accounts'       => $by_acc,
			'types'          => $types,
			'chat_platforms' => $chat_platforms,
			'chat_types'     => $chat_types,
		);
	}

	/**
	 * Forum topics for one chat (thread_id 0 = General / non-topic messages).
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @return array[]
	 */
	public static function topics( $credential_id, $chat_id ) {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.thread_id, t.text AS last_text, t.created AS last_at, t.direction AS last_dir,
				        (SELECT MAX(NULLIF(x.topic_title, '')) FROM {$table} x WHERE x.credential_id = t.credential_id AND x.chat_id = t.chat_id AND x.thread_id = t.thread_id) AS topic_title,
				        (SELECT COUNT(*) FROM {$table} u WHERE u.credential_id = t.credential_id AND u.chat_id = t.chat_id AND u.thread_id = t.thread_id AND u.is_read = 0 AND u.direction = 'in') AS unread,
				        (SELECT COUNT(*) FROM {$table} c WHERE c.credential_id = t.credential_id AND c.chat_id = t.chat_id AND c.thread_id = t.thread_id) AS total
				 FROM {$table} t
				 JOIN ( SELECT thread_id, MAX( CONCAT( created, '|', LPAD( id, 20, '0' ) ) ) AS last_key
				        FROM {$table} WHERE credential_id = %d AND chat_id = %s GROUP BY thread_id ) m
				   ON m.thread_id = t.thread_id AND m.last_key = CONCAT( t.created, '|', LPAD( t.id, 20, '0' ) )
				 WHERE t.credential_id = %d AND t.chat_id = %s
				 ORDER BY CASE WHEN t.thread_id = 0 THEN 0 ELSE 1 END, t.created DESC, t.id DESC",
				(int) $credential_id,
				(string) $chat_id,
				(int) $credential_id,
				(string) $chat_id
			),
			ARRAY_A
		);

		$topics = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$topics[] = array(
				'thread_id'  => (int) $row['thread_id'],
				'title'      => (string) $row['topic_title'],
				'unread'     => (int) $row['unread'],
				'total'      => (int) $row['total'],
				'last_text'  => (string) $row['last_text'],
				'last_at'    => (string) $row['last_at'],
				'last_dir'   => (string) $row['last_dir'],
			);
		}
		return $topics;
	}

	/**
	 * Latest known metadata for one chat.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @return array{chat_type:string,chat_title:string,is_forum:int}
	 */
	public static function chat_meta( $credential_id, $chat_id ) {
		global $wpdb;
		$table = self::table();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT chat_type, is_forum FROM {$table} WHERE credential_id = %d AND chat_id = %s ORDER BY created DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $credential_id,
				(string) $chat_id
			),
			ARRAY_A
		);

		$title = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT chat_title FROM {$table} WHERE credential_id = %d AND chat_id = %s AND chat_title <> '' ORDER BY created DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $credential_id,
				(string) $chat_id
			)
		);

		// Heal rows saved before the mislabelled bridge echo was ignored.
		$dir_row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT chat_type, title FROM ' . Uniom_Connect_Directory::table() . ' WHERE credential_id = %d AND chat_id = %s LIMIT 1',
				(int) $credential_id,
				(string) $chat_id
			),
			ARRAY_A
		);
		$dir_type = $dir_row ? (string) $dir_row['chat_type'] : '';
		$row_type = $row ? (string) $row['chat_type'] : '';
		if ( in_array( $dir_type, array( 'group', 'supergroup', 'channel' ), true ) ) {
			if ( ! in_array( $row_type, array( 'group', 'supergroup', 'channel' ), true ) ) {
				$row = array(
					'chat_type' => $dir_type,
					'is_forum'  => $row ? (int) $row['is_forum'] : 0,
				);
			}
			if ( ! empty( $dir_row['title'] ) ) {
				$title = (string) $dir_row['title'];
			}
		}

		if ( '' === $title ) {
			$title = (string) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT title FROM ' . Uniom_Connect_Directory::table() . ' WHERE credential_id = %d AND chat_id = %s LIMIT 1',
					(int) $credential_id,
					(string) $chat_id
				)
			);
		}
		if ( '' === $title ) {
			$title = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE( NULLIF( sender_name, '' ), sender_username ) FROM {$table} WHERE credential_id = %d AND chat_id = %s AND direction = 'in' ORDER BY created DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					(int) $credential_id,
					(string) $chat_id
				)
			);
		}

		return array(
			'chat_type'  => $row ? (string) $row['chat_type'] : '',
			'chat_title' => $title,
			'is_forum'   => $row ? (int) $row['is_forum'] : 0,
		);
	}

	/**
	 * One account's chat messages, optionally inside one forum topic.
	 *
	 * @param int      $credential_id Account.
	 * @param string   $chat_id       Chat id.
	 * @param int      $limit         Max messages.
	 * @param int|null $thread_id     Topic id, or null for the whole chat.
	 * @return array[]
	 */
	public static function messages( $credential_id, $chat_id, $limit = 50, $thread_id = null ) {
		$page = self::messages_page( $credential_id, $chat_id, $thread_id, 0, $limit );
		return $page['messages'];
	}

	/**
	 * One page of messages, newest page first in the UI but returned oldest-first.
	 * Paging walks backwards with the auto-increment row id as cursor.
	 *
	 * @param int      $credential_id Account.
	 * @param string   $chat_id       Chat id.
	 * @param int|null $thread_id     Topic id, or null for the whole chat.
	 * @param int      $before_id     Return rows older than this inbox row id (0 = newest).
	 * @param int      $limit         Page size (max 100).
	 * @return array { messages: array[], has_more: bool }
	 */
	public static function messages_page( $credential_id, $chat_id, $thread_id = null, $before_id = 0, $limit = 50 ) {
		global $wpdb;
		$table = self::table();
		$limit = min( 100, max( 1, (int) $limit ) );

		$where  = 'credential_id = %d AND chat_id = %s';
		$params = array( (int) $credential_id, (string) $chat_id );
		if ( null !== $thread_id ) {
			$where   .= ' AND thread_id = %d';
			$params[] = (int) $thread_id;
		}
		if ( $before_id > 0 ) {
			$where   .= ' AND id < %d';
			$params[] = (int) $before_id;
		}
		$params[] = $limit + 1;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			),
			ARRAY_A
		);
		$rows     = is_array( $rows ) ? $rows : array();
		$has_more = count( $rows ) > $limit;
		if ( $has_more ) {
			$rows = array_slice( $rows, 0, $limit );
		}

		return array(
			'messages' => array_reverse( $rows ),
			'has_more' => $has_more,
		);
	}

	/**
	 * Messages around one row id (used to jump to a search hit).
	 *
	 * @param int      $credential_id Account.
	 * @param string   $chat_id       Chat id.
	 * @param int      $row_id        Inbox row id to center on.
	 * @param int|null $thread_id     Topic id, or null.
	 * @param int      $span          Rows to take on each side.
	 * @return array { messages: array[], has_more: bool, has_newer: bool, focus: int }
	 */
	public static function around( $credential_id, $chat_id, $row_id, $thread_id = null, $span = 25 ) {
		global $wpdb;
		$table = self::table();
		$span  = min( 100, max( 1, (int) $span ) );

		$base = 'credential_id = %d AND chat_id = %s';
		$args = array( (int) $credential_id, (string) $chat_id );
		if ( null !== $thread_id ) {
			$base  .= ' AND thread_id = %d';
			$args[] = (int) $thread_id;
		}

		$older = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$base} AND id <= %d ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $args, array( (int) $row_id, $span + 1 ) )
			),
			ARRAY_A
		);
		$older = is_array( $older ) ? $older : array();

		$newer = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE {$base} AND id > %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( $args, array( (int) $row_id, $span + 1 ) )
			),
			ARRAY_A
		);
		$newer = is_array( $newer ) ? $newer : array();

		$has_more  = count( $older ) > $span;
		$has_newer = count( $newer ) > $span;
		if ( $has_more ) {
			$older = array_slice( $older, 0, $span );
		}
		if ( $has_newer ) {
			$newer = array_slice( $newer, 0, $span );
		}

		$rows = array_merge( array_reverse( $older ), $newer );
		return array(
			'messages'  => $rows,
			'has_more'  => $has_more,
			'has_newer' => $has_newer,
			'focus'     => (int) $row_id,
		);
	}

	/**
	 * Full-text-ish search inside one chat (local table only).
	 *
	 * @param int      $credential_id Account.
	 * @param string   $chat_id       Chat id.
	 * @param string   $term          Search term.
	 * @param int|null $thread_id     Topic id, or null.
	 * @param int      $limit         Max hits.
	 * @return array[]
	 */
	public static function search( $credential_id, $chat_id, $term, $thread_id = null, $limit = 50 ) {
		global $wpdb;
		$term = trim( (string) $term );
		if ( '' === $term ) {
			return array();
		}
		$table  = self::table();
		$where  = 'credential_id = %d AND chat_id = %s AND text LIKE %s';
		$params = array( (int) $credential_id, (string) $chat_id, '%' . $wpdb->esc_like( $term ) . '%' );
		if ( null !== $thread_id ) {
			$where   .= ' AND thread_id = %d';
			$params[] = (int) $thread_id;
		}
		$params[] = min( 100, max( 1, (int) $limit ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, message_id, direction, sender_name, text, created FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$params
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Cache the reaction list fetched via getMessageStates.
	 *
	 * @param array $map inbox row id => reactions array.
	 */
	public static function set_reactions( $map ) {
		global $wpdb;
		foreach ( $map as $row_id => $reactions ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				self::table(),
				array( 'reactions' => wp_json_encode( array_values( (array) $reactions ) ) ),
				array( 'id' => (int) $row_id )
			);
		}
	}

	/* ---------------------------------------------------------------------
	 * Composer: message formatting.
	 *
	 * The browser never sends HTML. It sends the plain text plus offset
	 * spans (UTF-16 units, matching textarea selectionStart/End). The server
	 * validates the spans, re-builds messenger HTML with every text run
	 * escaped, sends that, and stores the plain text (plus the validated
	 * spans, so this site can render the bubble back).
	 * ------------------------------------------------------------------- */

	/**
	 * Maximum characters one composer message may carry.
	 *
	 * @return int
	 */
	public static function text_limit() {
		/**
		 * Filter the inbox composer character limit.
		 *
		 * @param int $limit Default 4096 (Telegram-compatible platforms).
		 */
		$limit = (int) apply_filters( 'uniom_connect_inbox_text_limit', 4096 );
		return $limit > 0 ? $limit : 4096;
	}

	/**
	 * Length of a body in UTF-16 code units — the unit the messenger limits
	 * (and the browser's string length) actually count. An emoji is two.
	 *
	 * @param string $text Body.
	 * @return int
	 */
	public static function text_length( $text ) {
		$u16 = mb_convert_encoding( (string) $text, 'UTF-16LE', 'UTF-8' );
		return (int) ( strlen( $u16 ) / 2 );
	}

	/**
	 * Platforms whose bridge accepts parse_mode=HTML.
	 *
	 * Only these get formatted bodies; every other platform still sends the
	 * plain text, so a message never turns into visible tags.
	 *
	 * @return string[]
	 */
	public static function format_platforms() {
		$list = apply_filters(
			'uniom_connect_inbox_format_platforms',
			array( 'telegram', 'eitaa', 'bale', 'rubika', 'soroushplus' )
		);
		return array_values( array_filter( array_map( 'strtolower', array_map( 'strval', (array) $list ) ) ) );
	}

	/**
	 * Platform slug of one account ('' when unknown).
	 *
	 * @param int $credential_id Account id (0 = legacy bare key).
	 * @return string
	 */
	public static function platform_of( $credential_id ) {
		$credential_id = (int) $credential_id;
		if ( $credential_id ) {
			$account = Uniom_Connect_Settings::get_account( $credential_id );
			if ( is_array( $account ) && ! empty( $account['platform'] ) ) {
				return strtolower( (string) $account['platform'] );
			}
		}
		return strtolower( (string) Uniom_Connect_Settings::get( 'credential_platform', '' ) );
	}

	/**
	 * Whether formatting may be applied to this account's messages.
	 *
	 * @param int $credential_id Account id.
	 * @return bool
	 */
	public static function format_supported( $credential_id ) {
		if ( 'HTML' !== (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' ) ) {
			return false;
		}
		$platform = self::platform_of( $credential_id );
		if ( '' === $platform ) {
			return true; // Legacy bare-key install: the site setting is all we know.
		}
		return in_array( $platform, self::format_platforms(), true );
	}

	/**
	 * Decode the stored format column into spans (never a raw string).
	 *
	 * @param mixed $raw Column value.
	 * @return array
	 */
	public static function decode_format( $raw ) {
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $span ) {
			if ( ! is_array( $span ) || ! isset( $span['t'], $span['s'], $span['e'] ) ) {
				continue;
			}
			$item = array(
				't' => (string) $span['t'],
				's' => (int) $span['s'],
				'e' => (int) $span['e'],
			);
			if ( isset( $span['u'] ) && '' !== (string) $span['u'] ) {
				$item['u'] = (string) $span['u'];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Keep the text exactly as typed (offset-safe) while making it storable.
	 *
	 * @param string $text Raw composer text.
	 * @return string
	 */
	public static function plain_body( $text ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", (string) $text );
		$text = wp_check_invalid_utf8( $text );
		// Control characters break offset maths and are not message content.
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
		return (string) $text;
	}

	/**
	 * Canonical span type, or '' for anything outside the whitelist.
	 *
	 * @param string $type Incoming type token.
	 * @return string
	 */
	private static function format_type( $type ) {
		$map = array(
			'b'        => 'b',
			'strong'   => 'b',
			'bold'     => 'b',
			'i'        => 'i',
			'em'       => 'i',
			'italic'   => 'i',
			'u'        => 'u',
			'underline' => 'u',
			's'        => 's',
			'strike'   => 's',
			'del'      => 's',
			'code'     => 'code',
			'mono'     => 'code',
			'spoiler'  => 'spoiler',
			'a'        => 'a',
			'link'     => 'a',
		);
		$type = strtolower( trim( (string) $type ) );
		return isset( $map[ $type ] ) ? $map[ $type ] : '';
	}

	/**
	 * Valid link target or '' — only http(s), mailto and tel survive.
	 *
	 * @param string $raw Raw href from the browser.
	 * @return string
	 */
	private static function format_url( $raw ) {
		$url = trim( preg_replace( '/[\x00-\x20\x7F]/', '', (string) $raw ) );
		if ( '' === $url || strlen( $url ) > 2048 ) {
			return '';
		}
		if ( preg_match( '#^(?:https?|mailto|tel):#i', $url ) ) {
			return $url;
		}
		// "example.com/path" — safe to complete, never a javascript: payload.
		if ( preg_match( '~^[A-Za-z0-9][A-Za-z0-9.-]*\.[A-Za-z]{2,}(?:[/?\#].*)?$~', $url ) ) {
			return 'https://' . $url;
		}
		return '';
	}

	/**
	 * Validate browser spans against the plain text.
	 *
	 * @param string|array $raw  JSON string or decoded array.
	 * @param string       $text Plain body the offsets refer to.
	 * @return array{ t:string, s:int, e:int, u?:string }[]
	 */
	public static function normalise_format( $raw, $text ) {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || ! $raw ) {
			return array();
		}
		// Offsets come from textarea selectionStart/End: UTF-16 code units.
		$len = (int) ( strlen( mb_convert_encoding( (string) $text, 'UTF-16LE', 'UTF-8' ) ) / 2 );
		if ( $len < 1 ) {
			return array();
		}

		$out = array();
		foreach ( array_slice( $raw, 0, 64 ) as $span ) {
			if ( ! is_array( $span ) ) {
				continue;
			}
			$type = self::format_type( isset( $span['t'] ) ? $span['t'] : '' );
			if ( '' === $type ) {
				continue;
			}
			$start = isset( $span['s'] ) ? (int) $span['s'] : -1;
			$end   = isset( $span['e'] ) ? (int) $span['e'] : -1;
			if ( $start < 0 || $end <= $start || $start >= $len ) {
				continue;
			}
			$end   = min( $end, $len );
			$item  = array(
				't' => $type,
				's' => $start,
				'e' => $end,
			);
			if ( 'a' === $type ) {
				$href = self::format_url( isset( $span['u'] ) ? $span['u'] : '' );
				if ( '' === $href ) {
					continue;
				}
				$item['u'] = $href;
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * One UTF-16 unit at a unit offset.
	 *
	 * @param string $u16  UTF-16LE bytes.
	 * @param int    $unit Unit index.
	 * @return int
	 */
	private static function u16_unit( $u16, $unit ) {
		$bytes = substr( $u16, $unit * 2, 2 );
		if ( 2 !== strlen( $bytes ) ) {
			return 0;
		}
		$pair = unpack( 'v', $bytes );
		return isset( $pair[1] ) ? (int) $pair[1] : 0;
	}

	/**
	 * Keep a boundary from splitting a surrogate pair.
	 *
	 * @param string $u16   UTF-16LE bytes.
	 * @param int    $off   Unit offset.
	 * @param int    $units Total units.
	 * @param bool   $start True for a span start (move back), false for an end.
	 * @return int
	 */
	private static function u16_align( $u16, $off, $units, $start ) {
		if ( $off <= 0 || $off >= $units ) {
			return max( 0, min( $off, $units ) );
		}
		if ( $start ) {
			$unit = self::u16_unit( $u16, $off );
			return ( $unit >= 0xDC00 && $unit <= 0xDFFF ) ? $off - 1 : $off;
		}
		$prev = self::u16_unit( $u16, $off - 1 );
		return ( $prev >= 0xD800 && $prev <= 0xDBFF ) ? $off + 1 : $off;
	}

	/**
	 * UTF-16 slice back to UTF-8.
	 *
	 * @param string $u16   UTF-16LE bytes.
	 * @param int    $start First unit.
	 * @param int    $len   Unit count.
	 * @return string
	 */
	private static function u16_slice( $u16, $start, $len ) {
		$bytes = substr( $u16, $start * 2, $len * 2 );
		return (string) mb_convert_encoding( $bytes, 'UTF-8', 'UTF-16LE' );
	}

	/**
	 * Escape a URL for an HTML attribute (Telegram reads & " < >).
	 *
	 * @param string $url Validated URL.
	 * @return string
	 */
	private static function esc_href( $url ) {
		return str_replace(
			array( '&', '"', '<', '>' ),
			array( '&amp;', '&quot;', '&lt;', '&gt;' ),
			(string) $url
		);
	}

	/**
	 * Render plain text + spans into parse_mode=HTML markup.
	 *
	 * Every text run is escaped with esc_html() before it touches the
	 * string, so no character the admin typed can become markup. Only the
	 * tags below are ever produced.
	 *
	 * @param string $text  Plain body.
	 * @param array  $spans Normalised spans.
	 * @return string
	 */
	public static function format_html( $text, $spans ) {
		$text = (string) $text;
		if ( '' === $text || ! $spans ) {
			return esc_html( $text );
		}

		$u16   = mb_convert_encoding( $text, 'UTF-16LE', 'UTF-8' );
		$units = (int) ( strlen( $u16 ) / 2 );
		if ( $units < 1 ) {
			return esc_html( $text );
		}

		$clean = array();
		$bounds = array( 0, $units );
		foreach ( $spans as $span ) {
			$start = self::u16_align( $u16, (int) $span['s'], $units, true );
			$end   = self::u16_align( $u16, (int) $span['e'], $units, false );
			if ( $end <= $start ) {
				continue;
			}
			$span['s'] = $start;
			$span['e'] = $end;
			$clean[]   = $span;
			$bounds[]  = $start;
			$bounds[]  = $end;
		}
		if ( ! $clean ) {
			return esc_html( $text );
		}

		sort( $bounds, SORT_NUMERIC );
		$bounds = array_values( array_unique( $bounds ) );
		$html   = '';

		for ( $i = 0; $i + 1 < count( $bounds ); $i++ ) {
			$from = (int) $bounds[ $i ];
			$to   = (int) $bounds[ $i + 1 ];
			if ( $to <= $from ) {
				continue;
			}
			$active = array();
			$href   = '';
			foreach ( $clean as $span ) {
				if ( $span['s'] <= $from && $span['e'] >= $to ) {
					$active[ $span['t'] ] = true;
					if ( 'a' === $span['t'] ) {
						$href = (string) $span['u'];
					}
				}
			}

			$chunk = esc_html( self::u16_slice( $u16, $from, $to - $from ) );
			if ( isset( $active['code'] ) ) {
				// <code> cannot carry a line break on the messengers; a
				// multi-line run becomes a preformatted block instead.
				$chunk = ( false !== strpos( $chunk, "\n" ) ? '<pre>' : '<code>' ) . $chunk . ( false !== strpos( $chunk, "\n" ) ? '</pre>' : '</code>' );
			}
			if ( '' !== $href ) {
				$chunk = '<a href="' . self::esc_href( $href ) . '">' . $chunk . '</a>';
			}
			if ( isset( $active['spoiler'] ) ) {
				$chunk = '<span class="tg-spoiler">' . $chunk . '</span>';
			}
			if ( isset( $active['s'] ) ) {
				$chunk = '<s>' . $chunk . '</s>';
			}
			if ( isset( $active['u'] ) ) {
				$chunk = '<u>' . $chunk . '</u>';
			}
			if ( isset( $active['i'] ) ) {
				$chunk = '<i>' . $chunk . '</i>';
			}
			if ( isset( $active['b'] ) ) {
				$chunk = '<b>' . $chunk . '</b>';
			}
			$html .= $chunk;
		}

		return $html;
	}

	/**
	 * Media cache directory under uploads (served through an AJAX proxy only).
	 *
	 * @return string Absolute path with trailing slash.
	 */
	public static function media_cache_dir() {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . 'uniom-connect-media';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		self::protect_media_dir( $dir );
		self::sweep_media_cache( $dir );
		return trailingslashit( $dir );
	}

	/**
	 * Extension → MIME map for inbox media.
	 *
	 * Single source of truth: the cache extension allowlist, the upload
	 * validator (`Uniom_Connect_Media::validate_upload()`) and the composer's
	 * `accept` list are all derived from this table, so a type cannot be
	 * advertised in one place and refused in another.
	 *
	 * @return array<string,string>
	 */
	public static function media_mime_map() {
		return array(
			'jpg'  => 'image/jpeg',
			'jpeg' => 'image/jpeg',
			'png'  => 'image/png',
			'gif'  => 'image/gif',
			'webp' => 'image/webp',
			'bmp'  => 'image/bmp',
			'mp4'  => 'video/mp4',
			'm4v'  => 'video/mp4',
			'mov'  => 'video/quicktime',
			'webm' => 'video/webm',
			'ogg'  => 'audio/ogg',
			'opus' => 'audio/ogg',
			'mp3'  => 'audio/mpeg',
			'm4a'  => 'audio/mp4',
			'aac'  => 'audio/aac',
			'wav'  => 'audio/wav',
			'flac' => 'audio/flac',
			'pdf'  => 'application/pdf',
			'zip'  => 'application/zip',
			'tgs'  => 'application/x-tgsticker',
			'txt'  => 'text/plain',
			'csv'  => 'text/csv',
			'rtf'  => 'application/rtf',
			'doc'  => 'application/msword',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'  => 'application/vnd.ms-excel',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'  => 'application/vnd.ms-powerpoint',
			'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			// Archives and containers the composer accepted before the media
			// module existed (bare extension check + 50 MB cap). They travel as
			// documents: never inline, never previewed.
			'rar'  => 'application/vnd.rar',
			'7z'   => 'application/x-7z-compressed',
			'gz'   => 'application/gzip',
			'tar'  => 'application/x-tar',
			'mkv'  => 'video/x-matroska',
		);
	}

	/**
	 * Extensions the media cache may store. Anything else is stored as
	 * .bin, so a cached file can never be executed or rendered as markup.
	 *
	 * @return string[]
	 */
	public static function media_ext_allowlist() {
		$ext = array_keys( self::media_mime_map() );
		$ext[] = 'bin';
		return $ext;
	}

	/**
	 * Whether a cache file name is one this plugin wrote.
	 *
	 * @param string $name File name without path.
	 * @return bool
	 */
	public static function is_safe_cache_name( $name ) {
		$name = (string) $name;
		$list = implode( '|', array_map( 'preg_quote', self::media_ext_allowlist() ) );
		return (bool) preg_match( '/^[a-f0-9]{40}\.(' . $list . ')$/', $name );
	}

	/**
	 * Write the cache guard files: no directory listing, no script
	 * execution and no direct web access to cached customer media.
	 *
	 * @param string $dir Absolute directory path.
	 */
	private static function protect_media_dir( $dir ) {
		if ( ! file_exists( $dir . '/index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
		$htaccess = $dir . '/.htaccess';
		if ( file_exists( $htaccess ) ) {
			return;
		}
		$rules = "# Uniom Connect media cache.\n"
			. "# Cached messenger media is streamed through admin-ajax only.\n"
			. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n"
			. "<IfModule mod_php.c>\n\tphp_flag engine off\n</IfModule>\n"
			. "<IfModule mod_php7.c>\n\tphp_flag engine off\n</IfModule>\n"
			. "<IfModule mod_mime.c>\n"
			. "\tRemoveHandler .php .phtml .php3 .php4 .php5 .php7 .php8 .phar .cgi .pl\n"
			. "\tRemoveType .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n"
			. "\tAddType text/plain .php .phtml .php3 .php4 .php5 .php7 .php8 .phar\n"
			. "</IfModule>\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		@file_put_contents( $htaccess, $rules );
	}

	/**
	 * Remove cache files this plugin did not write (for example a planted
	 * .php file). Runs at most once every ten minutes.
	 *
	 * @param string $dir Absolute directory path.
	 */
	private static function sweep_media_cache( $dir ) {
		if ( get_transient( 'unium_media_cache_sweep' ) ) {
			return;
		}
		set_transient( 'unium_media_cache_sweep', 1, 10 * MINUTE_IN_SECONDS );
		$files = glob( $dir . '/*' );
		if ( ! is_array( $files ) ) {
			return;
		}
		foreach ( $files as $file ) {
			if ( is_dir( $file ) ) {
				continue;
			}
			$base = basename( $file );
			if ( 'index.php' === $base || '.htaccess' === $base || '.part' === substr( $base, -5 ) ) {
				continue;
			}
			if ( self::is_safe_cache_name( $base ) ) {
				continue;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@unlink( $file );
		}
	}

	/**
	 * Mark one account's chat (or one topic) read.
	 *
	 * @param int      $credential_id Account.
	 * @param string   $chat_id       Chat id.
	 * @param int|null $thread_id     Topic id, or null for the whole chat.
	 */
	public static function mark_read( $credential_id, $chat_id, $thread_id = null ) {
		global $wpdb;
		$where = array(
			'credential_id' => (int) $credential_id,
			'chat_id'       => (string) $chat_id,
		);
		if ( null !== $thread_id ) {
			$where['thread_id'] = (int) $thread_id;
		}
		$wpdb->update(
			self::table(),
			array( 'is_read' => 1 ),
			$where
		);
	}

	/**
	 * Unread count (dashboard badge), optionally scoped.
	 *
	 * @param int    $credential_id Account (0 = all).
	 * @param string $platform      Platform slug ('' = all).
	 * @return int
	 */
	public static function unread_count( $credential_id = 0, $platform = '' ) {
		global $wpdb;
		$where  = array( 't.is_read = 0', "t.direction = 'in'" );
		$params = array();
		if ( $credential_id ) {
			$where[]  = 't.credential_id = %d';
			$params[] = (int) $credential_id;
		}
		if ( '' !== (string) $platform ) {
			$where[]  = 't.platform = %s';
			$params[] = sanitize_key( (string) $platform );
		}
		$where[] = self::type_sql( self::visible_types() );
		$sql     = 'SELECT COUNT(*) FROM ' . self::table() . ' t WHERE ' . implode( ' AND ', $where );
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params );
		}
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Prune old inbox rows (daily).
	 *
	 * Text rows are small, so they are kept forever by default. Hosts that
	 * need a limit can set uniom_connect_inbox_retention_days to a day count.
	 */
	public static function prune() {
		global $wpdb;
		$days = (int) apply_filters( 'uniom_connect_inbox_retention_days', 0 );
		if ( $days > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created < %s', wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}
}

/*
 * Cron + REST wiring.
 */
add_action( 'rest_api_init', array( 'Uniom_Connect_Inbox', 'register_rest_routes' ) );
add_action( 'unium_connect_inbox_poll', array( 'Uniom_Connect_Inbox', 'poll' ) );
add_action( 'unium_connect_daily_maintenance', array( 'Uniom_Connect_Inbox', 'prune' ) );
