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
 * Remove the media cache tree this plugin wrote.
 *
 * The cache is a directory with two sub-directories (thumbnails, posters), so
 * a flat scandir left them behind and the final rmdir() failed. This walks the
 * tree, unlinks only files whose names match the plugin's own pattern (plus the
 * index.php / .htaccess guards it writes) and removes a directory only when
 * nothing foreign is left inside it.
 *
 * @param string $dir Absolute cache directory.
 * @param bool   $dry List what would be removed without touching the disk.
 * @return array{files:int, dirs:int, skipped:int, removed:string[]}
 */
function unium_connect_purge_media( $dir, $dry = false ) {
	$out   = array(
		'files'   => 0,
		'dirs'    => 0,
		'skipped' => 0,
		'removed' => array(),
	);
	$dir   = rtrim( (string) $dir, '/\\' );
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return $out;
	}

	$guards = array( 'index.php', '.htaccess' );
	$roots  = array( $dir );
	foreach ( array( 'thumbs', 'posters' ) as $sub ) {
		if ( is_dir( $dir . '/' . $sub ) ) {
			$roots[] = $dir . '/' . $sub;
		}
	}

	foreach ( $roots as $root ) {
		$entries = @scandir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_array( $entries ) ) {
			continue;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $root . '/' . $entry;
			if ( is_dir( $path ) ) {
				$out['skipped']++; // handled through its own root, or left alone
				continue;
			}
			$ours = (bool) preg_match( '/^[a-f0-9]{40}\.[a-z0-9]{2,5}$/', $entry ) || in_array( $entry, $guards, true );
			if ( ! $ours ) {
				$out['skipped']++;
				continue;
			}
			$out['removed'][] = $path;
			$out['files']++;
			if ( ! $dry ) {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
				@unlink( $path );
			}
		}
	}

	if ( $dry ) {
		return $out;
	}

	// Deepest directory first, and only when it is empty.
	foreach ( array_reverse( $roots ) as $root ) {
		$left = @scandir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		$left = is_array( $left ) ? array_diff( $left, array( '.', '..' ) ) : array();
		if ( empty( $left ) && @rmdir( $root ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			$out['dirs']++;
		}
	}
	return $out;
}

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

	// Custom tables (queue, locks, log, inbox, per-user chat state) — prefix-safe.
	$suffixes = array(
		'uniom_connect_queue',
		'uniom_connect_queue_locks',
		'uniom_connect_log',
		'uniom_connect_inbox',
		// Per-user chat state (folder, drafts, media preferences).
		'uniom_inbox_user_state',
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

	// Cached messenger media: the flat files, the thumbnail and poster
	// directories, and the directory itself.
	$unium_connect_uploads = wp_upload_dir( null, false );
	if ( empty( $unium_connect_uploads['error'] ) ) {
		unium_connect_purge_media( trailingslashit( $unium_connect_uploads['basedir'] ) . 'uniom-connect-media' );
	}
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
