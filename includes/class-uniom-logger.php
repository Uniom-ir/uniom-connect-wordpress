<?php
/**
 * Local message log with UTC timestamps, delivery states (getMessageStates),
 * secret scrubbing, safe phone masking, and retry linkage.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Logger {

	const TABLE_SUFFIX = 'uniom_connect_log';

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
	 * Install / upgrade table via dbDelta.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$table   = self::table();

		$sql = "CREATE TABLE {$table} (
id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
queue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
event VARCHAR(64) NOT NULL DEFAULT '',
chat_id VARCHAR(64) NOT NULL DEFAULT '',
chat_label VARCHAR(190) NOT NULL DEFAULT '',
message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
text LONGTEXT NULL,
status VARCHAR(24) NOT NULL DEFAULT 'queued',
delivery_state VARCHAR(24) NOT NULL DEFAULT '',
attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
error TEXT NULL,
created DATETIME NOT NULL,
updated DATETIME NOT NULL,
PRIMARY KEY  (id),
KEY status_created (status, created),
KEY event_created (event, created),
KEY queue_id (queue_id),
KEY chat_msg (chat_id, message_id)
) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Insert a new log entry.
	 *
	 * @param string $event         Event key.
	 * @param string $chat_id       Destination chat ID / phone.
	 * @param string $text          Message text.
	 * @param string $status        Initial status (queued|sent|failed|retrying|uncertain).
	 * @param string $chat_label    Friendly label.
	 * @param int    $credential_id Credential ID.
	 * @param int    $queue_id      Linked queue row ID.
	 * @return int Insert ID.
	 */
	public static function log( $event, $chat_id, $text, $status = 'queued', $chat_label = '', $credential_id = 0, $queue_id = 0 ) {
		global $wpdb;
		$now = current_time( 'mysql', true );

		$wpdb->insert(
			self::table(),
			array(
				'credential_id' => (int) $credential_id,
				'queue_id'      => (int) $queue_id,
				'event'         => sanitize_key( (string) $event ),
				'chat_id'       => self::substr( (string) $chat_id, 0, 64 ),
				'chat_label'    => self::substr( sanitize_text_field( (string) $chat_label ), 0, 190 ),
				'message_id'    => 0,
				'text'          => wp_check_invalid_utf8( (string) $text ),
				'status'        => sanitize_key( (string) $status ),
				'delivery_state' => '',
				'attempts'      => 0,
				'error'         => '',
				'created'       => $now,
				'updated'       => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Mark row sent.
	 *
	 * @param int $log_id     Log row ID.
	 * @param int $message_id Gateway message ID.
	 * @param int $attempts   Attempt count.
	 */
	public static function mark_sent( $log_id, $message_id = 0, $attempts = 1 ) {
		global $wpdb;
		if ( ! $log_id ) {
			return;
		}
		$wpdb->update(
			self::table(),
			array(
				'status'         => 'sent',
				'delivery_state' => 'sent',
				'message_id'     => (int) $message_id,
				'attempts'       => (int) $attempts,
				'error'          => '',
				'updated'        => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $log_id )
		);
	}

	/**
	 * Mark row uncertain (504 / send timeout — outcome unknown, NOT auto-retried).
	 *
	 * @param int    $log_id   Log row ID.
	 * @param string $error    Warning text.
	 * @param int    $attempts Attempt count.
	 */
	public static function mark_uncertain( $log_id, $error, $attempts = 1 ) {
		global $wpdb;
		if ( ! $log_id ) {
			return;
		}
		$wpdb->update(
			self::table(),
			array(
				'status'         => 'uncertain',
				'delivery_state' => 'unknown',
				'attempts'       => (int) $attempts,
				'error'          => self::substr( Uniom_Connect_Api::scrub_secrets( (string) $error ), 0, 500 ),
				'updated'        => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $log_id )
		);
	}

	/**
	 * Mark row retrying.
	 *
	 * @param int    $log_id   Log row ID.
	 * @param int    $attempts Attempts so far.
	 * @param string $error    Last error message.
	 */
	public static function mark_retrying( $log_id, $attempts, $error ) {
		global $wpdb;
		if ( ! $log_id ) {
			return;
		}
		$wpdb->update(
			self::table(),
			array(
				'status'   => 'retrying',
				'attempts' => (int) $attempts,
				'error'    => self::substr( Uniom_Connect_Api::scrub_secrets( (string) $error ), 0, 500 ),
				'updated'  => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $log_id )
		);
	}

	/**
	 * Mark row failed permanently.
	 *
	 * @param int    $log_id   Log row ID.
	 * @param string $error    Error text.
	 * @param int    $attempts Attempt count.
	 */
	public static function mark_failed( $log_id, $error, $attempts = 1 ) {
		global $wpdb;
		if ( ! $log_id ) {
			return;
		}
		$wpdb->update(
			self::table(),
			array(
				'status'   => 'failed',
				'attempts' => max( 1, (int) $attempts ),
				'error'    => self::substr( Uniom_Connect_Api::scrub_secrets( (string) $error ), 0, 500 ),
				'updated'  => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $log_id )
		);
	}

	/**
	 * Query paginated log entries with filters.
	 *
	 * @param array $args status, event, search, page, per_page.
	 * @return array{items:array[],total:int}
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'event'    => '',
				'search'   => '',
				'page'     => 1,
				'per_page' => 25,
			)
		);

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = sanitize_key( (string) $args['status'] );
		}
		if ( '' !== $args['event'] ) {
			$where[]  = 'event = %s';
			$params[] = sanitize_key( (string) $args['event'] );
		}
		if ( '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(text LIKE %s OR chat_id LIKE %s OR chat_label LIKE %s OR error LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );
		$table     = self::table();

		$count_sql = "SELECT COUNT(*) FROM `{$table}` WHERE {$where_sql}";
		if ( $params ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$total = (int) $wpdb->get_var( $count_sql );

		$per_page    = max( 1, min( 100, (int) $args['per_page'] ) );
		$page        = max( 1, (int) $args['page'] );
		$offset      = ( $page - 1 ) * $per_page;
		$list_params = array_merge( $params, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d", $list_params ), ARRAY_A );

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Batch-refresh delivery/read status via Uniom getMessageStates for recent sent rows.
	 *
	 * @param int $limit Max rows to check.
	 * @return int Updated row count.
	 */
	public static function refresh_states( $limit = 40 ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, credential_id, chat_id, message_id FROM `{$table}` WHERE status = 'sent' AND message_id > 0 ORDER BY id DESC LIMIT %d", max( 1, min( 100, (int) $limit ) ) ), ARRAY_A );
		if ( empty( $rows ) ) {
			return 0;
		}

		$by_cred = array();
		foreach ( $rows as $r ) {
			$cid               = (int) $r['credential_id'];
			$by_cred[ $cid ][] = $r;
		}

		$updated = 0;
		foreach ( $by_cred as $cid => $group ) {
			$batch = array();
			foreach ( $group as $r ) {
				$batch[] = array(
					'chat_id'    => $r['chat_id'],
					'message_id' => (int) $r['message_id'],
				);
			}
			$res = Uniom_Connect_Api::for_credential( $cid )->get_message_states( $batch );
			if ( is_wp_error( $res ) || empty( $res['items'] ) || ! is_array( $res['items'] ) ) {
				continue;
			}
			foreach ( $res['items'] as $idx => $state ) {
				if ( ! isset( $group[ $idx ] ) ) {
					continue;
				}
				$row_id = (int) $group[ $idx ]['id'];
				$seen   = '';
				if ( isset( $state['status'] ) && 'deleted' === $state['status'] ) {
					$seen = 'deleted';
				} elseif ( ! empty( $state['seen_state'] ) && 'unknown' !== $state['seen_state'] ) {
					$seen = sanitize_key( (string) $state['seen_state'] );
				} elseif ( ! empty( $state['views'] ) && (int) $state['views'] > 0 ) {
					$seen = 'seen';
				}
				if ( '' !== $seen ) {
					$wpdb->update(
						$table,
						array(
							'delivery_state' => $seen,
							'updated'        => current_time( 'mysql', true ),
						),
						array( 'id' => $row_id )
					);
					$updated++;
				}
			}
		}

		return $updated;
	}

	/**
	 * 24-hour delivery statistics (UTC consistent).
	 *
	 * @return array{sent:int,failed:int,queued:int,uncertain:int}
	 */
	public static function stats_24h() {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT status, COUNT(*) AS cnt FROM `{$table}` WHERE created >= %s GROUP BY status", $since ),
			ARRAY_A
		);
		// phpcs:enable

		$stats = array(
			'sent'      => 0,
			'failed'    => 0,
			'queued'    => 0,
			'uncertain' => 0,
		);

		foreach ( (array) $rows as $row ) {
			$status = isset( $row['status'] ) ? (string) $row['status'] : '';
			$cnt    = isset( $row['cnt'] ) ? (int) $row['cnt'] : 0;
			if ( 'sent' === $status ) {
				$stats['sent'] += $cnt;
			} elseif ( 'failed' === $status || 'retrying' === $status ) {
				$stats['failed'] += $cnt;
			} elseif ( 'queued' === $status ) {
				$stats['queued'] += $cnt;
			} elseif ( 'uncertain' === $status ) {
				$stats['uncertain'] += $cnt;
			}
		}

		return $stats;
	}

	/**
	 * Clear logs older than $days (0 = clear all).
	 *
	 * @param int $days Retention days.
	 * @return int Deleted rows.
	 */
	public static function clear_old( $days = 0 ) {
		global $wpdb;
		$table = self::table();
		if ( $days > 0 ) {
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE created < %s", $cutoff ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query( "DELETE FROM `{$table}`" );
	}

	/**
	 * Daily cron pruning.
	 */
	public static function prune() {
		$default = (int) Uniom_Connect_Settings::get( 'log_retention_days', 30 );
		$days    = (int) apply_filters( 'uniom_connect_log_retention_days', $default );
		if ( $days > 0 ) {
			self::clear_old( $days );
		}
	}

	/**
	 * Safe phone masking inside log snippets.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function mask_phones( $text ) {
		return preg_replace_callback(
			'/(\+?\d[\d\s\-]{8,}\d)/',
			static function ( $m ) {
				return Uniom_Connect_Api::mask_phone( preg_replace( '/[\s\-]/', '', $m[1] ) );
			},
			(string) $text
		);
	}

	/**
	 * Multibyte-safe substring with mbstring fallback.
	 *
	 * @param string $str    String.
	 * @param int    $start  Offset.
	 * @param int    $length Max length.
	 * @return string
	 */
	public static function substr( $str, $start, $length ) {
		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( (string) $str, $start, $length );
		}
		return substr( (string) $str, $start, $length );
	}
}

add_action( 'uniom_connect_daily_maintenance', array( 'Uniom_Connect_Logger', 'prune' ) );
