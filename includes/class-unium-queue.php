<?php
/**
 * Async send queue.
 *
 * Why: synchronous API calls inside the WooCommerce checkout request could add
 * seconds of latency (or stall the order entirely during an outage). Every
 * notification now goes through a durable queue table processed by WP-Cron
 * (every minute) with exponential-backoff retries and duplicate suppression.
 *
 * Table: {prefix}uniom_connect_queue
 *  id, event, chat_id, text, extra(json), attempts, next_attempt, created,
 *  status (pending|done|failed), log_id, dedupe(hash UNIQUE)
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Queue {

	const TABLE_SUFFIX = 'uniom_connect_queue';

	/** @var Uniom_Connect_Queue */
	private static $instance = null;

	/** @var string */
	private static $last_error = '';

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
 event VARCHAR(64) NOT NULL DEFAULT '',
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 text LONGTEXT NULL,
 extra LONGTEXT NULL,
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt DATETIME NOT NULL,
 created DATETIME NOT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'pending',
 log_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 chat_label VARCHAR(190) NOT NULL DEFAULT '',
 claimed_by VARCHAR(32) NOT NULL DEFAULT '',
 dedupe CHAR(32) NOT NULL DEFAULT '',
 PRIMARY KEY  (id),
 UNIQUE KEY dedupe (dedupe),
 KEY status_next (status, next_attempt),
 KEY credential_id (credential_id)
			) {$charset};";

		dbDelta( $sql );

		// Cross-engine atomic claim locks (INSERT IGNORE is atomic on MySQL AND SQLite).
		$locks = $wpdb->prefix . self::TABLE_SUFFIX . '_locks';
		dbDelta( "CREATE TABLE {$locks} (
 row_id BIGINT UNSIGNED NOT NULL,
 claimed_at DATETIME NOT NULL,
 PRIMARY KEY  (row_id)
) {$charset};" );
	}

	/**
	 * Locks table name.
	 *
	 * @return string
	 */
	public static function locks_table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX . '_locks';
	}

	/* ---------------------------------------------------------------------
	 * Producers.
	 * ------------------------------------------------------------------- */

	/**
	 * Last producer error (e.g. an account without a key).
	 *
	 * @return string
	 */
	public static function last_error() {
		return self::$last_error;
	}

	/**
	 * Enqueue one message.
	 *
	 * @param string $event  Event key (order_new, …).
	 * @param string $chat_id Target chat id or phone.
	 * @param string $text   Rendered message.
	 * @param array  $extra  Optional sendMessage extras (parse_mode, link to edit later…).
	 * @param string $dedupe Optional dedupe hash (same hash is never queued twice).
	 * @param string $chat_label Optional pretty label for the log.
	 * @param int    $credential_id Account to send from (0 = default).
	 * @return int|false Row id, or false when suppressed/failed.
	 */
	public static function push( $event, $chat_id, $text, $extra = array(), $dedupe = '', $chat_label = '', $credential_id = 0 ) {
		global $wpdb;

		self::$last_error = '';

		$credential_id = (int) $credential_id;
		if ( ! $credential_id ) {
			$credential_id = (int) Uniom_Connect_Settings::get_default_credential_id();
		}
		if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
			self::$last_error = __( 'The selected account has no API key. Enable it on the Accounts tab.', 'uniom-connect' );
			return false;
		}
		if ( ! $credential_id && ! Uniom_Connect_Settings::is_connected() ) {
			self::$last_error = __( 'No Uniom account is ready to send.', 'uniom-connect' );
			return false;
		}

		if ( ! Uniom_Connect_Settings::get( 'queue_enabled', true ) ) {
			// Direct mode (testing only): send immediately.
			return Uniom_Connect_Events::deliver_now( $event, $chat_id, $text, $extra, $credential_id );
		}

		$hash = $dedupe
			? md5( $event . '|' . $credential_id . '|' . $chat_id . '|' . $dedupe )
			: md5( $event . '|' . $credential_id . '|' . $chat_id . '|' . wp_generate_password( 24, false, false ) ); // Unique per row — never collide on the UNIQUE key.

		// Duplicate suppression: same event+chat+dedupe never re-queued.
		if ( $hash ) {
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM ' . self::table() . ' WHERE dedupe = %s LIMIT 1',
					$hash
				)
			);
			if ( $exists ) {
				return false;
			}
		}

		$inserted = $wpdb->insert(
			self::table(),
			array(
				'event'         => $event,
				'credential_id' => $credential_id,
				'chat_id'       => (string) $chat_id,
				'text'         => $text,
				'extra'        => empty( $extra ) ? '' : wp_json_encode( $extra ),
				'attempts'     => 0,
				'next_attempt' => current_time( 'mysql' ),
				'created'      => current_time( 'mysql' ),
				'status'       => 'pending',
				'log_id'       => 0,
				'chat_label'   => (string) $chat_label,
				'dedupe'       => $hash,
			)
		);

		if ( $inserted ) {
			// Kick a background processing trip right away when possible.
			self::spawn_async_worker();
			return (int) $wpdb->insert_id;
		}
		return false;
	}

	/**
	 * Try to trigger an immediate (non-blocking) worker trip via loopback.
	 */
	private static function spawn_async_worker() {
		if ( defined( 'UNIOM_CONNECT_NO_ASYNC' ) && UNIOM_CONNECT_NO_ASYNC ) {
			return;
		}
		$cron_url = add_query_arg( array( 'unium_connect_worker' => wp_rand() ), site_url( 'wp-cron.php' ) );
		wp_remote_post(
			$cron_url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Consumer (cron).
	 * ------------------------------------------------------------------- */

	/**
	 * Process up to N due queue rows.
	 *
	 * @param int $batch Max rows per trip.
	 * @return array{sent:int, failed:int, retried:int, postponed:int}
	 */
	public static function process( $batch = 15 ) {
		global $wpdb;

		$stats = array( 'sent' => 0, 'failed' => 0, 'retried' => 0, 'postponed' => 0 );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::table() . "
				 WHERE status = 'pending' AND next_attempt <= %s
				 ORDER BY next_attempt ASC LIMIT %d",
				current_time( 'mysql' ),
				$batch
			)
		);

		if ( empty( $rows ) ) {
			return $stats;
		}

		$default_id = (int) Uniom_Connect_Settings::get_default_credential_id();

		/** @var Uniom_Connect_Api[] $apis One client per account, reused across rows. */
		$apis = array();

		foreach ( $rows as $row ) {
			/*
			 * Atomic claim via the locks table: INSERT IGNORE is atomic on
			 * every storage engine (InnoDB row locks AND SQLite unique
			 * constraints), unlike conditional UPDATEs under SQLite's
			 * snapshot isolation. Workers that lose the insert see 0 rows.
			 * The status flip to 'processing' lets prune() recover rows
			 * whose worker died mid-send.
			 */
			$claimed = $wpdb->query(
				$wpdb->prepare(
					'INSERT IGNORE INTO ' . self::locks_table() . ' (row_id, claimed_at) VALUES (%d, %s)',
					$row->id,
					current_time( 'mysql' )
				)
			);
			if ( ! $claimed ) {
				continue; // Another worker owns this row.
			}
			$wpdb->update(
				self::table(),
				array( 'status' => 'processing' ),
				array( 'id' => $row->id )
			);

			$credential_id = isset( $row->credential_id ) ? (int) $row->credential_id : 0;
			if ( ! $credential_id ) {
				$credential_id = $default_id;
			}
			$account  = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : array();
			$platform = is_array( $account ) && ! empty( $account['platform'] ) ? (string) $account['platform'] : '';

			/*
			 * An account that lost its key cannot send: fail the row with a
			 * clear message instead of retrying a hopeless request.
			 */
			if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
				$log_id = Uniom_Connect_Logger::log( $row->event, $row->chat_id, $row->text, 'failed', isset( $row->chat_label ) ? $row->chat_label : '', $credential_id, $platform );
				Uniom_Connect_Logger::mark_failed( $log_id, __( 'This account has no API key yet. Enable it on the Accounts tab.', 'uniom-connect' ) );
				$wpdb->update(
					self::table(),
					array( 'status' => 'failed', 'log_id' => $log_id, 'claimed_by' => '' ),
					array( 'id' => $row->id )
				);
				$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $row->id ) );
				$stats['failed']++;
				continue;
			}

			// One client and one circuit per account: a paused messenger only
			// postpones its own rows, never the whole queue.
			if ( $credential_id ) {
				if ( ! isset( $apis[ $credential_id ] ) ) {
					$apis[ $credential_id ] = Uniom_Connect_Api::instance()->for_credential( $credential_id );
				}
				$api = $apis[ $credential_id ];
			} else {
				$api = Uniom_Connect_Api::instance();
			}

			if ( $api->circuit_open() ) {
				$delay = gmdate( 'Y-m-d H:i:s', time() + 2 * MINUTE_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
				$wpdb->update(
					self::table(),
					array( 'next_attempt' => $delay, 'status' => 'pending', 'claimed_by' => '' ),
					array( 'id' => $row->id )
				);
				$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $row->id ) );
				$stats['postponed']++;
				continue;
			}

			$extra = $row->extra ? json_decode( $row->extra, true ) : array();
			if ( ! is_array( $extra ) ) {
				$extra = array();
			}

			/*
			 * The sending worker owns the log row — created after the atomic
			 * claim, so concurrent workers can never double-log.
			 */
			$log_id = Uniom_Connect_Logger::log( $row->event, $row->chat_id, $row->text, 'queued', isset( $row->chat_label ) ? $row->chat_label : '', $credential_id, $platform );
			$wpdb->update( self::table(), array( 'log_id' => $log_id ), array( 'id' => $row->id ) );

			$result = $api->send_message( $row->chat_id, $row->text, $extra );
			$attempts = (int) $row->attempts + 1;

			if ( ! is_wp_error( $result ) ) {
				$wpdb->update(
					self::table(),
					array(
						'status'     => 'done',
						'attempts'   => $attempts,
						'claimed_by' => '',
					),
					array( 'id' => $row->id )
				);
				$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $row->id ) );
				$message_id = isset( $result['message_id'] ) ? (int) $result['message_id'] : 0;
				Uniom_Connect_Logger::mark_sent( $log_id, $message_id );

				// Show plugin-sent messages in the Inbox right away (chat
				// threads only, not channel posts).
				$sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
				$sent_type = isset( $sent_chat['type'] ) ? (string) $sent_chat['type'] : '';
				if ( Uniom_Connect_Settings::get( 'inbox_enabled', true ) && in_array( $sent_type, array( 'private', 'group', 'supergroup' ), true ) ) {
					// Phone targets resolve to a real chat — file the row under it.
					$sent_to = isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $row->chat_id;
					Uniom_Connect_Inbox::record_outbound( $sent_to, $row->text, $message_id, $sent_chat, $credential_id, 0, '', null, 0, null, null, 'notification' );
				}

				$stats['sent']++;
				continue;
			}

			// Failure path: retry with backoff, drop after 5 attempts.
			// A send is not idempotent: transport timeouts and gateway 5xx
			// may mean "delivered, answer lost", so never blind-resend them.
			// Only clear pre-execution errors (throttle / unavailable) retry;
			// anything else is left as a failed row for a manual retry.
			$error_data   = $result->get_error_data();
			$error_status = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;
			$is_retryable = ( 'uniom_api_error' === $result->get_error_code() && in_array( $error_status, array( 429, 503 ), true ) )
				|| 'uniom_circuit_open' === $result->get_error_code();

			if ( $is_retryable && $attempts < 5 ) {
				$delay = min( 3600, 60 * pow( 2, $attempts - 1 ) ); // 1m, 2m, 4m, 8m…
				$wpdb->update(
					self::table(),
					array(
						'attempts'     => $attempts,
						'next_attempt' => gmdate( 'Y-m-d H:i:s', time() + $delay + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ),
						'status'       => 'pending',
						'claimed_by'   => '',
					),
					array( 'id' => $row->id )
				);
				$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $row->id ) );
				Uniom_Connect_Logger::mark_retrying( $log_id, $attempts, $result->get_error_message() );
				$stats['retried']++;
			} else {
				$wpdb->update(
					self::table(),
					array(
						'status'     => 'failed',
						'attempts'   => $attempts,
						'claimed_by' => '',
					),
					array( 'id' => $row->id )
				);
				$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $row->id ) );
				Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message() );
				$stats['failed']++;
			}
		}

		return $stats;
	}

	/**
	 * Queue counters for the dashboard.
	 *
	 * @return array{pending:int,failed:int,done_today:int}
	 */
	public static function counts() {
		global $wpdb;
		$table = self::table();

		$pending = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" );
		$failed  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'failed'" );
		$today   = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'done' AND created >= %s", current_time( 'Y-m-d 00:00:00' ) )
		);

		return array(
			'pending'    => $pending,
			'failed'     => $failed,
			'done_today' => $today,
		);
	}

	/**
	 * Retry a failed row (Logs screen → Retry button).
	 *
	 * Only rows that are not mid-send may be re-queued: a 'done' row was
	 * already delivered (and sends are not idempotent), a 'processing' row is
	 * owned by a worker right now.
	 *
	 * @param int $id Queue row id.
	 * @return bool
	 */
	public static function retry( $id ) {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT status FROM ' . self::table() . ' WHERE id = %d', (int) $id ),
			ARRAY_A
		);
		if ( ! $row || ! in_array( $row['status'], array( 'failed', 'canceled', 'pending' ), true ) ) {
			return false;
		}
		$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $id ) );
		$updated = $wpdb->update(
			self::table(),
			array(
				'status'       => 'pending',
				'attempts'     => 0,
				'next_attempt' => current_time( 'mysql' ),
				'claimed_by'   => '',
			),
			array( 'id' => (int) $id )
		);
		return (bool) $updated;
	}

	/**
	 * Cancel a pending row so no worker sends it.
	 *
	 * Only rows that have not been claimed yet can be canceled: a row already
	 * 'processing' may be mid-send, and a 'done' row is history. The log row
	 * that points at this queue item is flipped to 'canceled' too.
	 *
	 * @param int $id Queue row id.
	 * @return bool
	 */
	public static function cancel( $id ) {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, log_id, status FROM ' . self::table() . ' WHERE id = %d', (int) $id ),
			ARRAY_A
		);
		if ( ! $row || 'pending' !== $row['status'] ) {
			return false;
		}

		$updated = $wpdb->update(
			self::table(),
			array( 'status' => 'canceled', 'claimed_by' => '' ),
			array( 'id' => (int) $id, 'status' => 'pending' )
		);
		if ( ! $updated ) {
			return false;
		}
		$wpdb->delete( self::locks_table(), array( 'row_id' => (int) $id ) );

		if ( ! empty( $row['log_id'] ) ) {
			$wpdb->update(
				Uniom_Connect_Logger::table(),
				array( 'status' => 'canceled' ),
				array( 'id' => (int) $row['log_id'] )
			);
		}
		return true;
	}

	/**
	 * Daily maintenance: prune done rows older than 14 days, failed older than 30.
	 */
	public static function prune() {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status='done' AND created < %s", gmdate( 'Y-m-d H:i:s', time() - 14 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status='failed' AND created < %s", gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ) ) );
		/*
		 * Recover rows stuck in 'processing' by a crashed worker (>10 min old)
		 * and sweep stale locks — both the row-status and the lock-age paths,
		 * covering a worker that died before the status flip.
		 */
		$stale_before = gmdate( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		$stale_ids    = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'processing' AND next_attempt < %s", $stale_before ) );
		if ( $stale_ids ) {
			$ids = implode( ',', array_map( 'intval', $stale_ids ) );
			$wpdb->query( "UPDATE {$table} SET status = 'pending', next_attempt = '" . current_time( 'mysql' ) . "', claimed_by = '' WHERE id IN ({$ids})" );
			$wpdb->query( "DELETE FROM " . self::locks_table() . " WHERE row_id IN ({$ids})" );
		}
		// Any lock older than 10 minutes belongs to a dead worker — sweep it.
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM ' . self::locks_table() . ' WHERE claimed_at < %s',
			$stale_before
		) );
	}
}

/*
 * Cron wiring.
 */
add_action( 'unium_connect_queue_tick', array( 'Uniom_Connect_Queue', 'process' ) );
add_action( 'unium_connect_process_queue', array( 'Uniom_Connect_Queue', 'process' ) );
add_action( 'unium_connect_daily_maintenance', array( 'Uniom_Connect_Queue', 'prune' ) );
