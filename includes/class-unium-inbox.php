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
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 platform VARCHAR(24) NOT NULL DEFAULT '',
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
 KEY is_read (is_read),
 KEY account_chat (credential_id, chat_id),
 KEY account_created (credential_id, created)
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

		$update_id  = isset( $update['update_id'] ) ? (int) $update['update_id'] : 0;
		$message_id = isset( $message['message_id'] ) ? (int) $message['message_id'] : 0;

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

		// Idempotency: same account + update + message already stored.
		if ( $is_self && $message_id > 0 ) {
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

		$sender_name = '';
		if ( isset( $from['first_name'] ) ) {
			$sender_name = trim( (string) $from['first_name'] . ' ' . ( isset( $from['last_name'] ) ? (string) $from['last_name'] : '' ) );
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'update_id'      => $update_id,
				'message_id'     => $message_id,
				'credential_id'  => $credential_id,
				'platform'       => $platform,
				'chat_id'        => $chat_id,
				'chat_type'      => isset( $chat['type'] ) ? (string) $chat['type'] : '',
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => isset( $from['id'] ) ? (string) $from['id'] : '',
				'sender_name'    => mb_substr( sanitize_text_field( $sender_name ), 0, 190 ),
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
	 * Store an outbound reply (sent from the Inbox UI) so the thread reads correctly.
	 *
	 * @param string $chat_id       Target chat.
	 * @param string $text          Reply text.
	 * @param int    $message_id    Remote message id (used to dedupe the echo).
	 * @param array  $chat          Optional chat object from the API response.
	 * @param int    $credential_id Account that sent it (0 = default).
	 * @return bool
	 */
	public static function record_outbound( $chat_id, $text, $message_id = 0, $chat = array(), $credential_id = 0 ) {
		global $wpdb;

		$credential_id = (int) $credential_id;
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}
		$account = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : null;

		$me        = $account && ! empty( $account['identity_name'] ) ? (string) $account['identity_name'] : (string) Uniom_Connect_Settings::get( 'bot_identity' );
		$sender_id = $account && ! empty( $account['identity_id'] ) ? (int) $account['identity_id'] : (int) Uniom_Connect_Settings::get( 'bot_identity_id' );
		$platform  = $account && isset( $account['platform'] ) ? (string) $account['platform'] : '';

		// Keep the thread's real title/type (customer or group), not the bot name.
		$thread = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT chat_type, chat_title FROM ' . self::table() . ' WHERE credential_id = %d AND chat_id = %s ORDER BY id DESC LIMIT 1',
				$credential_id,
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
				'credential_id'  => $credential_id,
				'platform'       => $platform,
				'chat_id'        => (string) $chat_id,
				'chat_type'      => $chat_type,
				'chat_title'     => mb_substr( sanitize_text_field( $chat_title ), 0, 190 ),
				'sender_id'      => (string) $sender_id,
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
	 * Thread list (latest message per account + chat) with filters.
	 *
	 * @param array $args { credential_id, platform, unread, channels, search, limit }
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
				'unread'        => false,
				'channels'      => true,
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
		if ( empty( $args['channels'] ) ) {
			$where[] = "t.chat_type <> 'channel'";
		}
		if ( '' !== (string) $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = "EXISTS (SELECT 1 FROM {$table} s WHERE s.credential_id = t.credential_id AND s.chat_id = t.chat_id AND (s.text LIKE %s OR s.chat_title LIKE %s OR s.chat_id LIKE %s))";
			array_push( $params, $like, $like, $like );
		}
		if ( ! empty( $args['unread'] ) ) {
			$where[] = "(SELECT COUNT(*) FROM {$table} u2 WHERE u2.credential_id = t.credential_id AND u2.chat_id = t.chat_id AND u2.is_read = 0 AND u2.direction = 'in') > 0";
		}

		$where_sql = implode( ' AND ', $where );
		$limit     = max( 1, min( 200, (int) $args['limit'] ) );

		$sql = "SELECT t.credential_id, t.platform, t.chat_id, t.chat_title, t.chat_type,
				       t.text AS last_text, t.created AS last_at, t.direction AS last_dir,
				       (SELECT COUNT(*) FROM {$table} u WHERE u.credential_id = t.credential_id AND u.chat_id = t.chat_id AND u.is_read = 0 AND u.direction = 'in') AS unread
				FROM {$table} t
				JOIN (SELECT credential_id, chat_id, MAX(id) AS max_id FROM {$table} GROUP BY credential_id, chat_id) m
				  ON m.credential_id = t.credential_id AND m.chat_id = t.chat_id AND m.max_id = t.id
				WHERE {$where_sql}
				ORDER BY t.id DESC
				LIMIT %d";

		$params[] = $limit;
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$accounts = Uniom_Connect_Accounts::views();
		$legacy_ok = Uniom_Connect_Settings::is_connected();
		foreach ( $rows as &$row ) {
			$id   = (int) $row['credential_id'];
			$view = isset( $accounts[ $id ] ) ? $accounts[ $id ] : null;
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
	 * Per-account / per-platform unread counters for the filter bar.
	 *
	 * @return array{total_unread:int,platforms:array,accounts:array}
	 */
	public static function facets() {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			"SELECT credential_id, platform,
			        SUM(CASE WHEN is_read = 0 AND direction = 'in' THEN 1 ELSE 0 END) AS unread
			 FROM {$table}
			 GROUP BY credential_id, platform",
			ARRAY_A
		);

		$accounts  = Uniom_Connect_Accounts::views();
		$platforms = array();
		$by_acc    = array();
		$total     = 0;

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$count = (int) $row['unread'];
			$id    = (int) $row['credential_id'];
			$slug  = (string) $row['platform'];
			if ( ! $slug && isset( $accounts[ $id ] ) ) {
				$slug = $accounts[ $id ]['platform'];
			}
			if ( $slug ) {
				$platforms[ $slug ] = isset( $platforms[ $slug ] ) ? $platforms[ $slug ] + $count : $count;
			}
			$by_acc[ $id ] = isset( $by_acc[ $id ] ) ? $by_acc[ $id ] + $count : $count;
			$total        += $count;
		}

		return array(
			'total_unread' => $total,
			'platforms'    => $platforms,
			'accounts'     => $by_acc,
		);
	}

	/**
	 * One account's chat messages.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 * @param int    $limit         Max messages.
	 * @return array[]
	 */
	public static function messages( $credential_id, $chat_id, $limit = 50 ) {
		global $wpdb;
		$table = self::table();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE credential_id = %d AND chat_id = %s ORDER BY id DESC LIMIT %d",
				(int) $credential_id,
				(string) $chat_id,
				(int) $limit
			),
			ARRAY_A
		);
		return array_reverse( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Mark one account's chat read.
	 *
	 * @param int    $credential_id Account.
	 * @param string $chat_id       Chat id.
	 */
	public static function mark_read( $credential_id, $chat_id ) {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array( 'is_read' => 1 ),
			array(
				'credential_id' => (int) $credential_id,
				'chat_id'       => (string) $chat_id,
			)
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
		$where  = array( "is_read = 0", "direction = 'in'" );
		$params = array();
		if ( $credential_id ) {
			$where[]  = 'credential_id = %d';
			$params[] = (int) $credential_id;
		}
		if ( '' !== (string) $platform ) {
			$where[]  = 'platform = %s';
			$params[] = sanitize_key( (string) $platform );
		}
		$sql = 'SELECT COUNT(*) FROM ' . self::table() . ' WHERE ' . implode( ' AND ', $where );
		if ( $params ) {
			$sql = $wpdb->prepare( $sql, $params );
		}
		return (int) $wpdb->get_var( $sql );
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
