<?php
/**
 * Uninstall: remove plugin data only where the store owner explicitly opted
 * in ("Delete data on uninstall" — Advanced tab). Each site on a multisite
 * network decides for itself.
 *
 * HPOS-aware: order flags live in wc_orders_meta under HPOS, postmeta
 * under classic storage. Both are cleaned.
 *
 * @package UniomConnect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Purge one site's Uniom Connect data.
 */
function unium_connect_purge_site() {
	global $wpdb;

	delete_option( 'unium_connect_settings' );
	delete_option( 'unium_connect_secrets' );
	delete_option( 'unium_connect_updates_offset' );
	delete_option( 'unium_connect_webhook_path' );
	delete_option( 'unium_connect_db_version' );
	delete_option( 'unium_connect_topic_titles' );
	delete_option( 'unium_connect_directory_state' );
	// One offset per linked account.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'unium_connect_updates_offset_%'" );
	delete_transient( 'unium_connect_usage_cache' );
	delete_transient( 'unium_connect_circuit' );
	delete_transient( 'unium_connect_chat_index' );
	delete_transient( 'unium_connect_health_notice' );
	delete_transient( 'unium_connect_just_activated' );

	// Dynamic transient keys (OTP sessions, link sessions, self-updates …).
	foreach ( array( 'unium_connect_self_updates_', 'uniom_ann_', 'uniom_link_', 'uniom_wizard_otp_' ) as $unium_connect_prefix ) {
		$unium_connect_like = $wpdb->esc_like( $unium_connect_prefix ) . '%';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				'_transient_' . $unium_connect_like,
				'_transient_timeout_' . $unium_connect_like
			)
		);
	}

	// Custom tables (queue, locks, log, inbox) — prefix-safe.
	$suffixes = array(
		'uniom_connect_queue',
		'uniom_connect_queue_locks',
		'uniom_connect_log',
		'uniom_connect_inbox',
		'uniom_connect_directory',
		'unium_connect_log',
		'unium_connect_logs',
	);
	foreach ( $suffixes as $suffix ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$suffix}" );
	}

	// Order flags: classic postmeta + HPOS order meta.
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	$keys = "'_unium_new_order_sent', '_unium_optin', '_uniom_connect_channel_messages', '_wc_other/uniom/optin'";
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$keys})" );
	$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_orders_meta WHERE meta_key IN ({$keys})" );
	// phpcs:enable
}

// Network-activated: every site decides for itself. Site-activated: only the
// site being uninstalled is touched, never its neighbours on the network.
$unium_connect_network = is_multisite()
	&& function_exists( 'is_plugin_active_for_network' )
	&& is_plugin_active_for_network( WP_UNINSTALL_PLUGIN );

$unium_connect_sites = $unium_connect_network
	? get_sites( array( 'fields' => 'ids', 'number' => 0 ) )
	: array( get_current_blog_id() );

foreach ( $unium_connect_sites as $unium_connect_site_id ) {
	if ( is_multisite() ) {
		switch_to_blog( $unium_connect_site_id );
	}

	$unium_connect_settings = get_option( 'unium_connect_settings', array() );
	if ( is_array( $unium_connect_settings ) && ! empty( $unium_connect_settings['delete_data_on_uninstall'] ) ) {
		unium_connect_purge_site();
	}

	if ( is_multisite() ) {
		restore_current_blog();
	}
}

unset( $unium_connect_sites, $unium_connect_site_id, $unium_connect_settings );
