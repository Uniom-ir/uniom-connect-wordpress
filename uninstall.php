<?php
/**
 * Uninstall: remove all plugin data when the store owner enabled
 * "Delete all plugin data on uninstall" in Settings.
 *
 * @package UniomConnect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'uniom_connect_settings', array() );
if ( empty( $settings ) ) {
	$settings = get_option( 'unium_connect_settings', array() );
}
if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

if ( ! function_exists( 'uniom_connect_uninstall_site' ) ) {
	/**
	 * Purge all options, transients, tables, and meta for the current site.
	 */
	function uniom_connect_uninstall_site() {
		global $wpdb;

		$options = array(
			'uniom_connect_settings',
			'uniom_connect_secrets',
			'uniom_connect_db_version',
			'uniom_connect_updates_offset',
			'uniom_connect_webhook_path',
			'uniom_connect_quick_replies',
			'uniom_connect_migrated_v3',
			'unium_connect_settings',
			'unium_connect_secrets',
			'unium_connect_updates_offset',
			'unium_connect_webhook_path',
		);
		foreach ( $options as $opt ) {
			delete_option( $opt );
		}

		$transients = array(
			'uniom_connect_usage_cache',
			'uniom_connect_circuit',
			'uniom_connect_chat_index',
			'uniom_connect_health_notice',
			'uniom_connect_just_activated',
			'uniom_connect_capabilities',
			'uniom_connect_salt_warning',
			'unium_connect_usage_cache',
			'unium_connect_circuit',
			'unium_connect_chat_index',
			'unium_connect_health_notice',
			'unium_connect_just_activated',
		);
		foreach ( $transients as $t ) {
			delete_transient( $t );
		}

		// Delete prefixed dynamic transients safely.
		$like_patterns = array(
			$wpdb->esc_like( '_transient_uniom_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_uniom_' ) . '%',
			$wpdb->esc_like( '_transient_unium_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_unium_' ) . '%',
		);
		foreach ( $like_patterns as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) );
		}

		// Drop custom tables (canonical + locks + legacy).
		$tables = array(
			'uniom_connect_queue',
			'uniom_connect_queue_locks',
			'uniom_connect_log',
			'uniom_connect_inbox',
			'uniom_connect_chats',
			'unium_connect_log',
			'unium_connect_logs',
		);
		foreach ( $tables as $suffix ) {
			$table = $wpdb->prefix . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}

		$meta_keys = array(
			'_uniom_new_order_sent',
			'_uniom_optin',
			'_uniom_tracking_code',
			'_uniom_tracking_provider',
			'_uniom_connect_channel_messages',
			'_unium_new_order_sent',
			'_unium_optin',
		);
		$placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$placeholders})", $meta_keys ) );

		$wc_meta = $wpdb->prefix . 'wc_orders_meta';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wc_meta ) );
		if ( $exists === $wc_meta ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wc_meta}` WHERE meta_key IN ({$placeholders})", $meta_keys ) );
		}

		// Clear user opt-out meta.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $wpdb->usermeta, array( 'meta_key' => '_uniom_user_opt_out' ) );
	}
}

if ( is_multisite() ) {
	$site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( (int) $site_id );
		uniom_connect_uninstall_site();
		restore_current_blog();
	}
} else {
	uniom_connect_uninstall_site();
}
