<?php
/**
 * Uninstall: remove plugin data when the store owner explicitly opted in
 * ("Delete data on uninstall" — Advanced tab). Otherwise everything is kept
 * so reactivating restores the previous state.
 *
 * HPOS-aware: order flags live in wc_orders_meta under HPOS, postmeta
 * under classic storage. Both are cleaned.
 *
 * @package UniomConnect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'unium_connect_settings', array() );
$purge    = is_array( $settings ) && ! empty( $settings['delete_data_on_uninstall'] );

if ( ! $purge ) {
	return;
}

global $wpdb;

// Options.
delete_option( 'unium_connect_settings' );
delete_option( 'unium_connect_secrets' );
delete_option( 'unium_connect_updates_offset' );
delete_option( 'unium_connect_webhook_path' );
delete_transient( 'unium_connect_usage_cache' );
delete_transient( 'unium_connect_circuit' );
delete_transient( 'unium_connect_chat_index' );
delete_transient( 'unium_connect_health_notice' );

// Custom tables (queue, log, inbox) — prefix-safe.
foreach ( array( 'uniom_connect_queue', 'uniom_connect_log', 'uniom_connect_inbox', 'unium_connect_log', 'unium_connect_logs' ) as $suffix ) {
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$suffix}" );
}

// Order flags: classic postmeta + HPOS order meta.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_unium_new_order_sent', '_unium_optin', '_uniom_connect_channel_messages')" );
$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key IN ('_unium_new_order_sent', '_unium_optin')" );
// phpcs:enable

// Multisite: repeat for every site when network-deactivated.
if ( is_multisite() ) {
	$site_ids = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $site_ids as $site_id ) {
		switch_to_blog( $site_id );
		delete_option( 'unium_connect_settings' );
		delete_option( 'unium_connect_secrets' );
		delete_option( 'unium_connect_updates_offset' );
		delete_option( 'unium_connect_webhook_path' );
		foreach ( array( 'uniom_connect_queue', 'uniom_connect_log', 'uniom_connect_inbox', 'unium_connect_log', 'unium_connect_logs' ) as $suffix ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$suffix}" );
		}
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_unium_new_order_sent', '_unium_optin', '_uniom_connect_channel_messages')" );
		restore_current_blog();
	}
}
