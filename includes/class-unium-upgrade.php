<?php
/**
 * Schema upgrades for existing installs.
 *
 * dbDelta runs on every upgrade so the inbox/queue/log tables gain the
 * per-account columns, the legacy single key moves into the registry, and
 * old rows are attributed to the account they actually used.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Upgrade {

	const DB_VERSION = 10;
	const OPTION     = 'unium_connect_db_version';

	/**
	 * Run pending upgrades once per DB version.
	 */
	public static function maybe_upgrade() {
		$installed = (int) get_option( self::OPTION, 0 );
		if ( $installed >= self::DB_VERSION ) {
			return;
		}

		Uniom_Connect_Logger::install();
		Uniom_Connect_Queue::install();
		Uniom_Connect_Inbox::install();
		Uniom_Connect_Directory::install();
		Uniom_Connect_Inbox_State::install();
		Uniom_Connect_Settings::migrate_legacy_account();
		self::backfill_credential_columns();
		self::upgrade_inbox_message_state();
		if ( $installed < 10 ) {
			self::backfill_inbox_origin();
		}

		// Directory sync runs daily; the manual button covers the first run.
		if ( ! wp_next_scheduled( 'unium_connect_directory_sync' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'unium_connect_directory_sync' );
		}

		update_option( self::OPTION, self::DB_VERSION, false );
	}

	/**
	 * Rows written before the registry existed used credential 0. That was
	 * the one legacy account, which is the default account after migration.
	 */
	private static function backfill_credential_columns() {
		global $wpdb;

		$default = (int) Uniom_Connect_Settings::get_default_credential_id();
		if ( ! $default ) {
			// Bare-key install: 0 is a real routing value, leave it alone.
			return;
		}

		$account  = Uniom_Connect_Settings::get_account( $default );
		$platform = is_array( $account ) && ! empty( $account['platform'] ) ? (string) $account['platform'] : '';

		$queue = Uniom_Connect_Queue::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$queue} SET credential_id = %d WHERE credential_id = 0", $default ) );

		$logs = Uniom_Connect_Logger::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$logs} SET credential_id = %d WHERE credential_id = 0", $default ) );
		if ( $platform ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE {$logs} SET platform = %s WHERE credential_id = %d AND platform = ''", $platform, $default ) );
		}

		$inbox = Uniom_Connect_Inbox::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$inbox} SET credential_id = %d WHERE credential_id = 0", $default ) );
		if ( $platform ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( "UPDATE {$inbox} SET platform = %s WHERE credential_id = %d AND platform = ''", $platform, $default ) );
		}
	}

	/**
	 * Tag outbound inbox rows that are copies of a log row, so the Reports tab
	 * can show each notification once. Matches on account + chat + message id
	 * (message ids are per-chat, so all three are needed).
	 *
	 * Rows without a matching log row stay empty — they are manual sends.
	 */
	private static function backfill_inbox_origin() {
		global $wpdb;

		$inbox = Uniom_Connect_Inbox::table();
		$log   = Uniom_Connect_Logger::table();
		if ( ! self::column_exists( $inbox, 'origin' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			"UPDATE {$inbox} i
			 SET i.origin = 'notification'
			 WHERE i.direction = 'out' AND i.origin = '' AND i.message_id > 0
			   AND EXISTS ( SELECT 1 FROM {$log} l
			                WHERE l.credential_id = i.credential_id
			                  AND l.message_id = i.message_id
			                  AND l.chat_id = i.chat_id )"
		);
	}

	/**
	 * Rows written before the message state existed are, by definition, sent.
	 * The column default already says so; this also repairs rows left empty by
	 * an interrupted earlier upgrade. Purely additive: nothing is dropped.
	 */
	private static function upgrade_inbox_message_state() {
		global $wpdb;

		$inbox = Uniom_Connect_Inbox::table();
		if ( ! self::column_exists( $inbox, 'state' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "UPDATE {$inbox} SET state = 'sent' WHERE state = '' OR state IS NULL" );

		// dbDelta is unreliable about adding a KEY to a just-added column on
		// old MySQL builds, so make the idempotency lookup cheap explicitly.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$has_index = $wpdb->get_var( "SHOW INDEX FROM {$inbox} WHERE Key_name = 'account_client_msg'" );
		if ( ! $has_index && self::column_exists( $inbox, 'client_msg_id' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			$wpdb->query( "ALTER TABLE {$inbox} ADD KEY account_client_msg (credential_id, client_msg_id)" );
		}
	}

	/**
	 * Whether a table already has a column (cheap, cached per request).
	 *
	 * @param string $table Full table name.
	 * @param string $column Column to look for.
	 * @return bool
	 */
	private static function column_exists( $table, $column ) {
		global $wpdb;

		static $cache = array();
		$key          = $table . '.' . $column;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$found          = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", $column ) );
		$cache[ $key ]  = ! empty( $found );
		return $cache[ $key ];
	}
}