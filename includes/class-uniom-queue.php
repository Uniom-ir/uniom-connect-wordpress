<?php
/**
 * Durable async queue with atomic cross-engine claim locks, multi-method
 * support (sendMessage, sendPhoto, sendDocument, editMessageText,
 * editMessageCaption, deleteMessage), Idempotency-Key headers, 504/timeout
 * anti-duplicate handling, single log-row updates on retry, and UTC timestamps.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Queue {

	const TABLE_SUFFIX = 'uniom_connect_queue';

	/** Exponential backoff delays in seconds (attempts 1..4). */
	private static $backoff_seconds = array( 60, 180, 600, 1800, 3600 );

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	public static function locks_table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX . '_locks';
	}

	/**
	 * Create/upgrade queue and lock tables via dbDelta.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();
		$locks   = self::locks_table();

		dbDelta(
			"CREATE TABLE {$table} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
method VARCHAR(32) NOT NULL DEFAULT 'sendMessage',
event VARCHAR(64) NOT NULL DEFAULT '',
chat_id VARCHAR(64) NOT NULL DEFAULT '',
text LONGTEXT NULL,
media_url TEXT NULL,
extra LONGTEXT NULL,
attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
next_attempt DATETIME NOT NULL,
created DATETIME NOT NULL,
status VARCHAR(16) NOT NULL DEFAULT 'pending',
log_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
chat_label VARCHAR(190) NOT NULL DEFAULT '',
outcome_warning VARCHAR(255) NOT NULL DEFAULT '',
dedupe CHAR(32) NOT NULL DEFAULT '',
PRIMARY KEY  (id),
UNIQUE KEY dedupe (dedupe),
KEY status_next (status, next_attempt)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$locks} (
row_id BIGINT UNSIGNED NOT NULL,
claimed_at DATETIME NOT NULL,
PRIMARY KEY  (row_id)
) {$charset};"
		);
	}

	/**
	 * Enqueue a job (or execute immediately if queue is disabled).
	 *
	 * @param string $event         Event key.
	 * @param string $chat_id       Destination chat ID / phone.
	 * @param string $text          Message text or caption.
	 * @param array  $extra         Bot API extra params (parse_mode, message_id, reply_markup, ...).
	 * @param string $dedupe        Optional dedupe seed.
	 * @param string $chat_label    Friendly chat label.
	 * @param int    $credential_id Credential ID (0 = default).
	 * @param string $method        Bot API method (sendMessage|sendPhoto|sendDocument|editMessageText|editMessageCaption|deleteMessage).
	 * @param string $media_url     Optional photo/document URL.
	 * @param array  $meta          Optional callback meta (e.g. post_id for storing channel message_id).
	 * @return int|false Queue ID on enqueue, log ID on direct send, false if deduped.
	 */
	public static function push( $event, $chat_id, $text, $extra = array(), $dedupe = '', $chat_label = '', $credential_id = 0, $method = 'sendMessage', $media_url = '', $meta = array() ) {
		global $wpdb;

		if ( ! Uniom_Connect_Settings::get( 'queue_enabled', true ) ) {
			return self::execute_direct( $event, $chat_id, $text, $extra, $chat_label, $credential_id, $method, $media_url, $meta );
		}

		$hash = $dedupe
			? md5( $method . '|' . $event . '|' . $credential_id . '|' . $chat_id . '|' . $dedupe )
			: md5( $method . '|' . $event . '|' . $chat_id . '|' . wp_generate_password( 24, false, false ) );

		if ( '' !== $dedupe ) {
			$table = self::table();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM `{$table}` WHERE dedupe = %s LIMIT 1", $hash ) );
			if ( $exists > 0 ) {
				return false;
			}
		}

		$payload_extra = (array) $extra;
		if ( ! empty( $meta ) ) {
			$payload_extra['_uniom_meta'] = $meta;
		}

		$now      = current_time( 'mysql', true );
		$inserted = $wpdb->insert(
			self::table(),
			array(
				'credential_id'   => (int) $credential_id,
				'method'          => sanitize_text_field( (string) $method ),
				'event'           => sanitize_key( (string) $event ),
				'chat_id'         => Uniom_Connect_Logger::substr( (string) $chat_id, 0, 64 ),
				'text'            => (string) $text,
				'media_url'       => (string) $media_url,
				'extra'           => empty( $payload_extra ) ? '' : wp_json_encode( $payload_extra ),
				'attempts'        => 0,
				'next_attempt'    => $now,
				'created'         => $now,
				'status'          => 'pending',
				'log_id'          => 0,
				'chat_label'      => Uniom_Connect_Logger::substr( sanitize_text_field( (string) $chat_label ), 0, 190 ),
				'outcome_warning' => '',
				'dedupe'          => $hash,
			)
		);

		if ( $inserted ) {
			self::spawn_async_worker();
			return (int) $wpdb->insert_id;
		}
		return false;
	}

	/**
	 * Execute a single operation immediately without queuing.
	 */
	private static function execute_direct( $event, $chat_id, $text, $extra, $chat_label, $credential_id, $method, $media_url, $meta ) {
		$log_id = 0;
		if ( 'deleteMessage' !== $method ) {
			$log_id = Uniom_Connect_Logger::log( $event, $chat_id, $text, 'queued', $chat_label, $credential_id, 0 );
		}
		$idem_key = 'wp-uniom-dir-' . md5( $method . '|' . $event . '|' . $chat_id . '|' . microtime( true ) );
		$result   = self::dispatch_api( $credential_id, $method, $chat_id, $text, $media_url, $extra, $idem_key );

		if ( ! is_wp_error( $result ) ) {
			$msg_id = isset( $result['message_id'] ) ? (int) $result['message_id'] : 0;
			if ( $log_id ) {
				Uniom_Connect_Logger::mark_sent( $log_id, $msg_id, 1 );
			}
			self::after_success( $meta, $chat_id, $msg_id, $method, $credential_id );
			return $log_id ? $log_id : true;
		}

		$data = $result->get_error_data();
		if ( is_array( $data ) && ! empty( $data['outcome_unknown'] ) ) {
			if ( $log_id ) {
				Uniom_Connect_Logger::mark_uncertain( $log_id, $result->get_error_message(), 1 );
			}
			return $log_id ? $log_id : false;
		}

		if ( $log_id ) {
			Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message(), 1 );
		}
		return false;
	}

	/**
	 * Route a queued job to the matching Uniom Bot API method.
	 *
	 * @param int    $credential_id Credential ID.
	 * @param string $method        Method name.
	 * @param string $chat_id       Target chat ID / phone.
	 * @param string $text          Message text or caption.
	 * @param string $media_url     Optional media URL.
	 * @param array  $extra         Extra params.
	 * @param string $idem_key      Idempotency-Key.
	 * @return array|WP_Error
	 */
	private static function dispatch_api( $credential_id, $method, $chat_id, $text, $media_url, $extra, $idem_key ) {
		$api  = Uniom_Connect_Api::for_credential( $credential_id );
		$opts = array( 'idempotency_key' => $idem_key );

		$params = (array) $extra;
		unset( $params['_uniom_meta'] );

		switch ( $method ) {
			case 'sendPhoto':
				if ( '' !== $media_url ) {
					return $api->send_photo( $chat_id, $media_url, $text, $params, $opts );
				}
				return $api->send_message( $chat_id, $text, $params, $opts );

			case 'sendDocument':
				if ( '' !== $media_url ) {
					return $api->send_document( $chat_id, $media_url, $text, $params, $opts );
				}
				return $api->send_message( $chat_id, $text, $params, $opts );

			case 'editMessageText':
				$msg_id = isset( $params['message_id'] ) ? (int) $params['message_id'] : 0;
				unset( $params['message_id'] );
				return $api->edit_message_text( $chat_id, $msg_id, $text, $params, $opts );

			case 'editMessageCaption':
				$msg_id = isset( $params['message_id'] ) ? (int) $params['message_id'] : 0;
				unset( $params['message_id'] );
				return $api->edit_message_caption( $chat_id, $msg_id, $text, $params, $opts );

			case 'deleteMessage':
				$msg_id = isset( $params['message_id'] ) ? (int) $params['message_id'] : 0;
				return $api->delete_message( $chat_id, $msg_id, $opts );

			default:
				return $api->send_message( $chat_id, $text, $params, $opts );
		}
	}

	/**
	 * Post-success side effects (store channel message mapping for edit/delete sync).
	 */
	private static function after_success( $meta, $chat_id, $msg_id, $method, $credential_id ) {
		if ( ! is_array( $meta ) || empty( $meta['post_id'] ) || $msg_id <= 0 ) {
			return;
		}
		if ( ! in_array( $method, array( 'sendMessage', 'sendPhoto', 'sendDocument' ), true ) ) {
			return;
		}
		$post_id = (int) $meta['post_id'];
		$map     = get_post_meta( $post_id, '_uniom_connect_channel_messages', true );
		if ( ! is_array( $map ) ) {
			$map = array();
		}
		$map[ (string) $chat_id ] = array(
			'message_id'    => $msg_id,
			'type'          => ( 'sendMessage' === $method ) ? 'text' : 'media',
			'credential_id' => (int) $credential_id,
		);
		update_post_meta( $post_id, '_uniom_connect_channel_messages', $map );
	}

	/**
	 * Kick a non-blocking loopback cron trigger.
	 */
	private static function spawn_async_worker() {
		if ( defined( 'UNIOM_CONNECT_NO_ASYNC' ) && UNIOM_CONNECT_NO_ASYNC ) {
			return;
		}
		$cron_url = add_query_arg( array( 'uniom_connect_worker' => wp_rand() ), site_url( 'wp-cron.php' ) );
		wp_remote_post(
			$cron_url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/**
	 * Recover rows stuck in 'processing' or locks older than 5 minutes.
	 */
	public static function recover_stale_locks() {
		global $wpdb;
		$table        = self::table();
		$locks        = self::locks_table();
		$stale_before = gmdate( 'Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS );
		$now          = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$stale_ids = $wpdb->get_col( $wpdb->prepare( "SELECT row_id FROM `{$locks}` WHERE claimed_at < %s", $stale_before ) );
		if ( ! empty( $stale_ids ) ) {
			$ids          = array_map( 'intval', $stale_ids );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = 'pending', next_attempt = %s WHERE status = 'processing' AND id IN ({$placeholders})", array_merge( array( $now ), $ids ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$locks}` WHERE row_id IN ({$placeholders})", $ids ) );
		}

		// Also catch orphaned 'processing' rows without a lock entry.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = 'pending', next_attempt = %s WHERE status = 'processing' AND next_attempt < %s", $now, $stale_before ) );
	}

	/**
	 * Process up to N due queue jobs.
	 *
	 * @param int $batch Max jobs per run.
	 * @return array{sent:int,failed:int,retried:int,postponed:int,uncertain:int}
	 */
	public static function process( $batch = 20 ) {
		global $wpdb;

		self::recover_stale_locks();

		$stats = array(
			'sent'      => 0,
			'failed'    => 0,
			'retried'   => 0,
			'postponed' => 0,
			'uncertain' => 0,
		);

		$table = self::table();
		$locks = self::locks_table();
		$now   = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE status = 'pending' AND next_attempt <= %s ORDER BY next_attempt ASC LIMIT %d", $now, max( 1, (int) $batch ) ) );
		if ( empty( $rows ) ) {
			return $stats;
		}

		$default_api = Uniom_Connect_Api::instance();
		if ( $default_api->circuit_open() ) {
			$delay = gmdate( 'Y-m-d H:i:s', time() + 2 * MINUTE_IN_SECONDS );
			foreach ( $rows as $row ) {
				$wpdb->update( $table, array( 'next_attempt' => $delay ), array( 'id' => (int) $row->id ) );
				$stats['postponed']++;
			}
			return $stats;
		}

		foreach ( $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$locks}` (row_id, claimed_at) VALUES (%d, %s)", (int) $row->id, current_time( 'mysql', true ) ) );
			if ( ! $claimed ) {
				continue;
			}
			$wpdb->update( $table, array( 'status' => 'processing' ), array( 'id' => (int) $row->id ) );

			$extra = $row->extra ? json_decode( (string) $row->extra, true ) : array();
			if ( ! is_array( $extra ) ) {
				$extra = array();
			}
			$meta = isset( $extra['_uniom_meta'] ) && is_array( $extra['_uniom_meta'] ) ? $extra['_uniom_meta'] : array();

			$cred_id = isset( $row->credential_id ) ? (int) $row->credential_id : 0;
			$method  = ! empty( $row->method ) ? (string) $row->method : 'sendMessage';

			// Reuse existing log row on retries instead of inserting duplicates.
			$log_id = (int) $row->log_id;
			if ( $log_id <= 0 && 'deleteMessage' !== $method ) {
				$log_id = Uniom_Connect_Logger::log( $row->event, $row->chat_id, $row->text, 'queued', (string) $row->chat_label, $cred_id, (int) $row->id );
				$wpdb->update( $table, array( 'log_id' => $log_id ), array( 'id' => (int) $row->id ) );
			}

			$idem_key = 'wp-uniom-q-' . (int) $row->id;
			$result   = self::dispatch_api( $cred_id, $method, $row->chat_id, $row->text, (string) $row->media_url, $extra, $idem_key );
			$attempts = (int) $row->attempts + 1;

			if ( ! is_wp_error( $result ) ) {
				$msg_id = isset( $result['message_id'] ) ? (int) $result['message_id'] : 0;
				$wpdb->update(
					$table,
					array(
						'status'   => 'done',
						'attempts' => $attempts,
					),
					array( 'id' => (int) $row->id )
				);
				$wpdb->delete( $locks, array( 'row_id' => (int) $row->id ) );
				if ( $log_id ) {
					Uniom_Connect_Logger::mark_sent( $log_id, $msg_id, $attempts );
				}
				self::after_success( $meta, $row->chat_id, $msg_id, $method, $cred_id );
				$stats['sent']++;
				continue;
			}

			$err_data        = $result->get_error_data();
			$err_data        = is_array( $err_data ) ? $err_data : array();
			$status          = isset( $err_data['status'] ) ? (int) $err_data['status'] : 0;
			$retry_after     = isset( $err_data['retry_after'] ) ? (int) $err_data['retry_after'] : 0;
			$outcome_unknown = ! empty( $err_data['outcome_unknown'] );
			$is_retryable    = ! $outcome_unknown && ( ! empty( $err_data['retryable'] ) || in_array( $status, array( 429, 500, 502, 503 ), true ) );

			if ( $outcome_unknown ) {
				$warning = __( 'Delivery outcome unknown (gateway timeout). Not retried automatically to avoid duplicate messages.', 'uniom-connect' );
				$wpdb->update(
					$table,
					array(
						'status'          => 'done',
						'attempts'        => $attempts,
						'outcome_warning' => Uniom_Connect_Logger::substr( $warning, 0, 250 ),
					),
					array( 'id' => (int) $row->id )
				);
				$wpdb->delete( $locks, array( 'row_id' => (int) $row->id ) );
				if ( $log_id ) {
					Uniom_Connect_Logger::mark_uncertain( $log_id, $warning, $attempts );
				}
				$stats['uncertain']++;
				continue;
			}

			if ( $is_retryable && $attempts < 5 ) {
				$base_delay = self::$backoff_seconds[ min( $attempts - 1, count( self::$backoff_seconds ) - 1 ) ];
				$delay      = $retry_after > 0 ? max( 60, min( 3600, $retry_after ) ) : $base_delay;
				$wpdb->update(
					$table,
					array(
						'attempts'     => $attempts,
						'next_attempt' => gmdate( 'Y-m-d H:i:s', time() + $delay ),
						'status'       => 'pending',
					),
					array( 'id' => (int) $row->id )
				);
				$wpdb->delete( $locks, array( 'row_id' => (int) $row->id ) );
				if ( $log_id ) {
					Uniom_Connect_Logger::mark_retrying( $log_id, $attempts, $result->get_error_message() );
				}
				$stats['retried']++;
			} else {
				$wpdb->update(
					$table,
					array(
						'status'   => 'failed',
						'attempts' => $attempts,
					),
					array( 'id' => (int) $row->id )
				);
				$wpdb->delete( $locks, array( 'row_id' => (int) $row->id ) );
				if ( $log_id ) {
					Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message(), $attempts );
				}
				$stats['failed']++;
			}

			if ( $default_api->circuit_open() ) {
				break;
			}
		}

		return $stats;
	}

	/**
	 * Dashboard queue counters (UTC consistent).
	 *
	 * @return array{pending:int,failed:int,done_today:int}
	 */
	public static function counts() {
		global $wpdb;
		$table = self::table();
		$tz    = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$start = ( new DateTimeImmutable( 'today', $tz ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(CASE WHEN status IN ('pending','processing') THEN 1 ELSE 0 END), 0) AS pending_cnt, COALESCE(SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END), 0) AS failed_cnt, COALESCE(SUM(CASE WHEN status = 'done' AND created >= %s THEN 1 ELSE 0 END), 0) AS done_today_cnt FROM `{$table}`",
				$start
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'pending'    => isset( $row['pending_cnt'] ) ? (int) $row['pending_cnt'] : 0,
			'failed'     => isset( $row['failed_cnt'] ) ? (int) $row['failed_cnt'] : 0,
			'done_today' => isset( $row['done_today_cnt'] ) ? (int) $row['done_today_cnt'] : 0,
		);
	}

	/**
	 * Retry a failed queue row (Logs -> Retry).
	 *
	 * @param int $id Queue row ID.
	 * @return bool
	 */
	public static function retry( $id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id <= 0 ) {
			return false;
		}
		$wpdb->delete( self::locks_table(), array( 'row_id' => $id ) );
		$updated = $wpdb->update(
			self::table(),
			array(
				'status'          => 'pending',
				'attempts'        => 0,
				'next_attempt'    => current_time( 'mysql', true ),
				'outcome_warning' => '',
			),
			array( 'id' => $id )
		);
		if ( $updated ) {
			self::spawn_async_worker();
		}
		return (bool) $updated;
	}

	/**
	 * Daily pruning.
	 */
	public static function prune() {
		global $wpdb;
		$table      = self::table();
		$done_cut   = gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS );
		$failed_cut = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE status = 'done' AND created < %s", $done_cut ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE status = 'failed' AND created < %s", $failed_cut ) );
		// phpcs:enable
		self::recover_stale_locks();
	}
}

add_action( 'uniom_connect_queue_tick', array( 'Uniom_Connect_Queue', 'process' ) );
add_action( 'uniom_connect_daily_maintenance', array( 'Uniom_Connect_Queue', 'prune' ) );
