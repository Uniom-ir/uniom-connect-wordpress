<?php
/**
 * Local message log (custom table) with status transitions and retry hooks.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Logger {

	const TABLE_SUFFIX = 'uniom_connect_log';

	/** @var Uniom_Connect_Logger */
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
 event VARCHAR(64) NOT NULL DEFAULT '',
 credential_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 platform VARCHAR(24) NOT NULL DEFAULT '',
 chat_id VARCHAR(64) NOT NULL DEFAULT '',
 chat_label VARCHAR(190) NOT NULL DEFAULT '',
 text LONGTEXT NULL,
 status VARCHAR(16) NOT NULL DEFAULT 'queued',
 message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
 attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
 error TEXT NULL,
 created DATETIME NOT NULL,
 PRIMARY KEY  (id),
 KEY created (created),
 KEY status (status),
 KEY event (event),
 KEY credential_id (credential_id)
			) {$charset};";

		dbDelta( $sql );
	}

	/**
	 * Insert a log row.
	 *
	 * @param string $event     Event key.
	 * @param string $chat_id   Target chat.
	 * @param string $text      Message text.
	 * @param string $status    queued|sent|failed|retrying.
	 * @param string $chat_label Optional pretty label.
	 * @param int    $credential_id Account that sent the message.
	 * @param string $platform  Platform slug.
	 * @return int Row id.
	 */
	public static function log( $event, $chat_id, $text, $status = 'queued', $chat_label = '', $credential_id = 0, $platform = '' ) {
		global $wpdb;

		$wpdb->insert(
			self::table(),
			array(
				'event'         => substr( sanitize_key( (string) $event ), 0, 64 ),
				'credential_id' => (int) $credential_id,
				'platform'      => substr( sanitize_key( (string) $platform ), 0, 24 ),
				'chat_id'       => substr( (string) $chat_id, 0, 64 ),
				'chat_label'    => mb_substr( sanitize_text_field( (string) $chat_label ), 0, 190 ),
				'text'          => wp_check_invalid_utf8( (string) $text ),
				'status'        => substr( sanitize_key( (string) $status ), 0, 16 ),
				'created'       => current_time( 'mysql' ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * @param int $log_id Row.
	 * @param int $message_id Remote message id.
	 */
	public static function mark_sent( $log_id, $message_id = 0 ) {
		global $wpdb;
		if ( $log_id ) {
			$wpdb->update( self::table(), array( 'status' => 'sent', 'message_id' => (int) $message_id ), array( 'id' => (int) $log_id ) );
		}
	}

	/**
	 * @param int    $log_id Row.
	 * @param int    $attempts Attempt number.
	 * @param string $error Error text.
	 */
	public static function mark_retrying( $log_id, $attempts, $error ) {
		global $wpdb;
		if ( $log_id ) {
			$wpdb->update(
				self::table(),
				array(
					'status'   => 'retrying',
					'attempts' => (int) $attempts,
					'error'    => mb_substr( (string) $error, 0, 500 ),
				),
				array( 'id' => (int) $log_id )
			);
		}
	}

	/**
	 * @param int    $log_id Row.
	 * @param string $error Error text.
	 */
	public static function mark_failed( $log_id, $error ) {
		global $wpdb;
		if ( $log_id ) {
			$wpdb->update(
				self::table(),
				array(
					'status' => 'failed',
					'error'  => mb_substr( (string) $error, 0, 500 ),
				),
				array( 'id' => (int) $log_id )
			);
		}
	}

	/**
	 * Paginated log query.
	 *
	 * @param array $args { status, event, search, per_page, page }
	 * @return array{ items: array[], total: int }
	 */
	public static function query( $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'status'   => '',
				'event'    => '',
				'search'   => '',
				'per_page' => 25,
				'page'     => 1,
			)
		);

		$where  = array( '1=1' );
		$params = array();

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$params[] = sanitize_key( $args['status'] );
		}
		if ( $args['event'] ) {
			$where[]  = 'event = %s';
			$params[] = sanitize_key( $args['event'] );
		}
		if ( $args['search'] ) {
			$where[]  = '(text LIKE %s OR chat_label LIKE %s OR chat_id LIKE %s)';
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			array_push( $params, $like, $like, $like );
		}

		$where_sql = implode( ' AND ', $where );
		$table     = self::table();

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		if ( $params ) {
			$count_sql = $wpdb->prepare( $count_sql, $params );
		}
		$total = (int) $wpdb->get_var( $count_sql );

		$per_page = max( 1, min( 100, (int) $args['per_page'] ) );
		$page     = max( 1, (int) $args['page'] );
		$offset   = ( $page - 1 ) * $per_page;

		$list_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$list_params = array_merge( $params, array( $per_page, $offset ) );
		$items  = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ), ARRAY_A );

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Quick counters for the dashboard (last 24h).
	 *
	 * @return array{sent:int, failed:int, queued:int}
	 */
	public static function stats_24h() {
		global $wpdb;
		$table = self::table();
		$since = wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		return array(
			'sent'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status='sent' AND created >= %s", $since ) ),
			'failed' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status IN ('failed','retrying') AND created >= %s", $since ) ),
			'queued' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status='queued' AND created >= %s", $since ) ),
		);
	}

	/**
	 * Privacy: strip phone numbers from log text before display/export.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function mask_phones( $text ) {
		return preg_replace( '/(\+?\d[\d\s\-]{8,}\d)/', '•••', (string) $text );
	}

	/**
	 * Prune (daily cron).
	 */
	public static function prune() {
		global $wpdb;
		$days = (int) apply_filters( 'uniom_connect_log_retention_days', 30 );
		if ( $days > 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE created < %s', wp_date( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
		}
	}
}

add_action( 'unium_connect_daily_maintenance', array( 'Uniom_Connect_Logger', 'prune' ) );
