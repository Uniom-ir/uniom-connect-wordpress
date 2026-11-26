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
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 chat_type VARCHAR(24) NOT NULL DEFAULT '',
 chat_title VARCHAR(190) NOT NULL DEFAULT '',
 sender_id VARCHAR(64) NOT NULL DEFAULT '',
 sender_name VARCHAR(190) NOT NULL DEFAULT '',
 sender_username VARCHAR(120) NOT NULL DEFAULT '',
 direction VARCHAR(8) NOT NULL DEFAULT 'in',
 text LONGTEXT NULL,
 created DATETIME NOT NULL,
 is_read TINYINT(1) NOT NULL DEFAULT 0,
 PRIMARY KEY  (id),
 KEY chat_id (chat_id),
 KEY created (created),
 KEY is_read (is_read)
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
			'/webhook/(?P<secret>[a-zA-Z0-9]{16,64})',
			array(
				'methods'             => array( 'POST', 'GET' ),
				'callback'            => array( __CLASS__, 'handle_webhook' ),
				'permission_callback' => '__return_true', // Secret in path + header token guard below.
			)
		);
	}

	/**
	 * The webhook URL (secret-token derived).
	 *
	 * @return string
	 */
	public static function webhook_url() {
		$secret = self::webhook_path_secret();
		return rest_url( 'uniom-connect/v1/webhook/' . $secret );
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
	public static function webhook_secret_token() {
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

		// GET = connectivity probe.
		if ( 'GET' === $request->get_method() ) {
			return new WP_REST_Response( array( 'ok' => true, 'plugin' => 'uniom-connect' ) );
		}

		// Header token must match when configured (Telegram-style secret_token).
		$expected = self::webhook_secret_token();
		$provided = (string) $request->get_header( 'X-Telegram-Bot-Api-Secret-Token' );
		if ( ! hash_equals( $expected, $provided ) ) {
			return new WP_REST_Response( array( 'ok' => false ),  403 );
		}

		$update = $request->get_json_params();
		if ( empty( $update ) || ! is_array( $update ) ) {
			return new WP_REST_Response( array( 'ok' => true ) );
		}

		self::ensure_self_updates();
		self::ingest_update( $update );

		// Answer quickly; Uniom retries on timeouts.
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Ask Uniom to also deliver messages sent by the account itself (other
	 * devices) so the Inbox can show them as outgoing. Credential-level
	 * setting, applied at most once a day.
	 */
	public static function ensure_self_updates() {
		if ( ! Uniom_Connect_Settings::get( 'inbox_self_updates', true ) ) {
			return;
		}
		if ( ! Uniom_Connect_Settings::has_account_access() ) {
			return;
		}
		$credential_id = (int) Uniom_Connect_Settings::get( 'credential_id' );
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
	 * Cron poller.
	 */
	public static function poll() {
		if ( ! Uniom_Connect_Settings::get( 'inbox_enabled', true ) ) {
			return;
		}
		if ( 'webhook' === Uniom_Connect_Settings::get( 'inbox_mode', 'poll' ) ) {
			return; // Webhook mode handles delivery.
		}

		self::ensure_self_updates();

		$api    = Uniom_Connect_Api::instance();
		$result = $api->get_updates( 0 );
		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			return;
		}

		$max_id = 0;
		foreach ( $result as $update ) {
			self::ingest_update( $update );
			if ( isset( $update['update_id'] ) && (int) $update['update_id'] > $max_id ) {
				$max_id = (int) $update['update_id'];
			}
		}
		$api->commit_updates_offset( $max_id );
	}

	/* ---------------------------------------------------------------------
	 * Storage.
	 * ------------------------------------------------------------------- */

	/**
	 * Turn one Telegram-style update into inbox rows.
	 *
	 * @param array $update Raw update.
	 * @return bool Stored?
	 */
	public static function ingest_update( $update ) {
		global $wpdb;

		$message = null;
		if ( isset( $update['message'] ) && is_array( $update['message'] ) ) {
			$message = $update['message'];
		} elseif ( isset( $update['edited_message'] ) && is_array( $update['edited_message'] ) ) {
			$message = $update['edited_message'];
		} elseif ( isset( $update['channel_post'] ) && is_array( $update['channel_post'] ) ) {
			$message = $update['channel_post'];
		}

		if ( ! $message ) {
			return false;
		}

		$chat    = isset( $message['chat'] ) && is_array( $message['chat'] ) ? $message['chat'] : array();
		$from    = isset( $message['from'] ) && is_array( $message['from'] ) ? $message['from'] : array();
		$chat_id = isset( $chat['id'] ) ? (string) $chat['id'] : '';
		if ( '' === $chat_id ) {
			return false;
		}

		// The account's own messages (sent from another device) arrive too
		// when include_self_updates is on — store them as outgoing.
		$me_id   = (int) Uniom_Connect_Settings::get( 'bot_identity_id' );
		$is_self = $me_id && isset( $from['id'] ) && (int) $from['id'] === $me_id;

		$text = '';
		if ( isset( $message['text'] ) ) {
			$text = (string) $message['text'];
		} elseif ( isset( $message['caption'] ) ) {
			$text = (string) $message['caption'];
		} else {
			// Non-text (photo, voice …): keep a readable marker.
			$kinds = array( 'photo', 'voice', 'video', 'document', 'sticker', 'location', 'contact' );
			foreach ( $kinds as $kind ) {
				if ( isset( $message[ $kind ] ) ) {
					/* translators: %s: message content kind (photo, voice, …) */
					$text = '[' . sprintf( __( '%s attachment', 'uniom-connect' ), $kind ) . ']';
					break;
				}
			}
		}

		$update_id  = isset( $update['update_id'] ) ? (int) $update['update_id'] : 0;
		$message_id = isset( $message['message_id'] ) ? (int) $message['message_id'] : 0;

		// Idempotency: same update+message already stored. Outgoing echoes are
		// matched by message id alone, so a plugin-sent reply (record_outbound,
		// update_id 0) is not duplicated when its echo arrives.
		if ( $is_self && $message_id > 0 ) {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE message_id = %d AND chat_id = %s LIMIT 1',
					$message_id,
					$chat_id
				)
			);
		} else {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE update_id = %d AND message_id = %d AND chat_id = %s LIMIT 1',
					$update_id,
					$message_id,
					$chat_id
				)
			);
		}
		if ( $exists ) {
			return false;
		}

		$chat_title = '';
		if ( isset( $chat['title'] ) ) {
			$chat_title = (string) $chat['title'];
		} elseif ( isset( $chat['first_name'] ) ) {
			$chat_title = trim( (string) $chat['first_name'] . ' ' . ( isset( $chat['last_name'] ) ? $chat['last_name'] : '' ) );
		} elseif ( isset( $chat['username'] ) ) {
			$chat_title = '@' . $chat['username'];
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'update_id'      => $update_id,
				'message_id'     => $message_id,
				'chat_id'        => $chat_id,
				'chat_type'      => isset( $chat['type'] ) ? (string) $chat['type'] : '',
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => isset( $from['id'] ) ? (string) $from['id'] : '',
				'sender_name'    => mb_substr( sanitize_text_field( isset( $from['first_name'] ) ? (string) $from['first_name'] : '' ), 0, 190 ),
				'sender_username' => mb_substr( sanitize_text_field( isset( $from['username'] ) ? (string) $from['username'] : '' ), 0, 120 ),
				'direction'      => $is_self ? 'out' : 'in',
				'text'           => wp_check_invalid_utf8( $text ),
				'created'        => current_time( 'mysql' ),
				'is_read'        => $is_self ? 1 : 0,
			)
		);

		/**
		 * Fires after an inbound message is stored — handy for custom
		 * automations (auto-reply, ticket creation, …).
		 *
		 * @param int   $row_id  Inbox row id.
		 * @param array $update  Raw update payload.
		 */
		if ( $inserted && ! $is_self ) {
			do_action( 'uniom_connect_inbound_message', (int) $wpdb->insert_id, $update );
		}

		return (bool) $inserted;
	}

	/**
	 * Store an outbound reply (sent from the Inbox UI) so the thread reads correctly.
	 *
	 * @param string $chat_id    Target chat.
	 * @param string $text       Reply text.
	 * @param int    $message_id Remote message id (used to dedupe the echo).
	 * @param array  $chat       Optional chat object from the API response.
	 * @return bool
	 */
	public static function record_outbound( $chat_id, $text, $message_id = 0, $chat = array() ) {
		global $wpdb;

		$me = Uniom_Connect_Settings::get( 'bot_identity' );

		// Keep the thread's real title/type (customer or group), not the bot name.
		$thread = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT chat_type, chat_title FROM ' . self::table() . ' WHERE chat_id = %s ORDER BY id DESC LIMIT 1',
				(string) $chat_id
			),
			ARRAY_A
		);

		$chat_title = '';
		if ( isset( $chat['title'] ) ) {
			$chat_title = (string) $chat['title'];
		} elseif ( isset( $chat['first_name'] ) ) {
			$chat_title = trim( (string) $chat['first_name'] . ' ' . ( isset( $chat['last_name'] ) ? $chat['last_name'] : '' ) );
		}

		$chat_type  = ! empty( $thread['chat_type'] ) ? (string) $thread['chat_type'] : ( isset( $chat['type'] ) ? (string) $chat['type'] : 'private' );
		$chat_title = ! empty( $thread['chat_title'] ) ? (string) $thread['chat_title'] : ( '' !== $chat_title ? $chat_title : (string) $me );

		return (bool) $wpdb->insert(
			self::table(),
			array(
				'update_id'      => 0,
				'message_id'     => (int) $message_id,
				'chat_id'        => (string) $chat_id,
				'chat_type'      => $chat_type,
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => (string) Uniom_Connect_Settings::get( 'bot_identity_id' ),
				'sender_name'    => mb_substr( sanitize_text_field( (string) $me ), 0, 190 ),
				'sender_username' => '',
				'direction'      => 'out',
				'text'           => wp_check_invalid_utf8( $text ),
				'created'        => current_time( 'mysql' ),
				'is_read'        => 1,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Queries for the UI.
	 * ------------------------------------------------------------------- */

	/**
	 * Thread list (latest message per chat) + unread counts.
	 *
	 * @return array[] Each: chat_id, chat_title, chat_type, last_text, last_at, unread.
	 */
	public static function threads() {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			"SELECT t.chat_id, t.chat_title, t.chat_type,
			        t.text AS last_text, t.created AS last_at, t.direction AS last_dir,
			        (SELECT COUNT(*) FROM {$table} u WHERE u.chat_id = t.chat_id AND u.is_read = 0 AND u.direction = 'in') AS unread
			 FROM {$table} t
			 JOIN (SELECT chat_id, MAX(id) AS max_id FROM {$table} GROUP BY chat_id) m
			   ON m.chat_id = t.chat_id AND m.max_id = t.id
			 ORDER BY t.id DESC
			 LIMIT 100",
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One chat's messages.
	 *
	 * @param string $chat_id Chat id.
	 * @param int    $limit   Max messages.
	 * @return array[]
	 */
	public static function messages( $chat_id, $limit = 50 ) {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE chat_id = %s ORDER BY id DESC LIMIT %d",
				(string) $chat_id,
				(int) $limit
			),
			ARRAY_A
		);
		return array_reverse( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Mark a chat read.
	 *
	 * @param string $chat_id Chat id.
	 */
	public static function mark_read( $chat_id ) {
		global $wpdb;
		$wpdb->update( self::table(), array( 'is_read' => 1 ), array( 'chat_id' => (string) $chat_id ) );
	}

	/**
	 * Unread count (dashboard badge).
	 *
	 * @return int
	 */
	public static function unread_count() {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . self::table() . " WHERE is_read = 0 AND direction = 'in'" );
	}

	/**
	 * Prune old inbox rows (daily).
	 */
	public static function prune() {
		global $wpdb;
		$days = (int) apply_filters( 'uniom_connect_inbox_retention_days', 30 );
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
