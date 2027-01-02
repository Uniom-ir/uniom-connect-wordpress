<?php
/**
 * CLI smoke test for Uniom Connect inside a booted WordPress + SQLite (or MySQL) install.
 *
 * Usage:
 *   php scripts/wp_smoke_test.php /path/to/wp-load.php
 *
 * Falls back to WP_LOAD_PATH env var or /var/www/html/wp-load.php.
 *
 * @package UniomConnect
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	fwrite( STDERR, "This smoke test must be run from CLI.\n" );
	exit( 1 );
}

$wp_load = '';
if ( isset( $argv[1] ) && '' !== trim( (string) $argv[1] ) ) {
	$wp_load = (string) $argv[1];
} elseif ( false !== getenv( 'WP_LOAD_PATH' ) && '' !== trim( (string) getenv( 'WP_LOAD_PATH' ) ) ) {
	$wp_load = (string) getenv( 'WP_LOAD_PATH' );
} else {
	$wp_load = '/var/www/html/wp-load.php';
}

if ( ! is_file( $wp_load ) ) {
	fwrite( STDERR, sprintf( "[FAIL] wp-load.php not found at: %s\n", $wp_load ) );
	exit( 1 );
}

if ( ! isset( $_SERVER['HTTP_HOST'] ) ) {
	$_SERVER['HTTP_HOST'] = 'example.org';
}
if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
	$_SERVER['REQUEST_URI'] = '/';
}

require_once $wp_load;
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$passed = 0;
$failed = 0;

$assert_ok = static function ( $condition, $label, $detail = '' ) use ( &$passed, &$failed ) {
	if ( $condition ) {
		++$passed;
		echo '[PASS] ' . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
	} else {
		++$failed;
		echo '[FAIL] ' . $label . ( '' !== $detail ? ' (' . $detail . ')' : '' ) . "\n";
	}
};

$tables = array(
	'uniom_connect_queue',
	'uniom_connect_queue_locks',
	'uniom_connect_log',
	'uniom_connect_inbox',
	'uniom_connect_chats',
);

try {
	global $wpdb;

	$plugin = 'uniom-connect/uniom-connect.php';

	// 1. Activate plugin cleanly.
	$activation = activate_plugin( $plugin );
	$assert_ok( ! is_wp_error( $activation ), 'Plugin activation returns no WP_Error', is_wp_error( $activation ) ? $activation->get_error_message() : 'ok' );
	$assert_ok( is_plugin_active( $plugin ), 'Plugin reported active by WordPress' );
	$assert_ok( defined( 'UNIOM_CONNECT_VERSION' ), 'UNIOM_CONNECT_VERSION defined', defined( 'UNIOM_CONNECT_VERSION' ) ? UNIOM_CONNECT_VERSION : 'missing' );
	if ( function_exists( 'uniom_connect' ) ) {
		uniom_connect();
	}

	// 2. Verify all 5 custom database tables exist (works on SQLite drop-in and MySQL).
	foreach ( $tables as $suffix ) {
		$full_name = $wpdb->prefix . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full_name ) );
		$assert_ok( $found === $full_name, 'Table exists: ' . $full_name );
	}

	// 3. SSRF guard verification.
	$allowed_hosts = array( 'api.uniom.ir', 'api.uniomi.ir' );
	foreach ( $allowed_hosts as $host ) {
		$resolved = gethostbyname( $host );
		$dns_ok   = ( $resolved !== $host );
		$safe     = Uniom_Connect_Settings::is_safe_api_host( $host );
		if ( $safe ) {
			$assert_ok( true, 'SSRF guard allows official host: ' . $host, $dns_ok ? 'dns:' . $resolved : 'offline-allowlist' );
		} elseif ( ! $dns_ok ) {
			$assert_ok( true, 'SSRF guard skipped offline DNS host: ' . $host, 'no DNS' );
		} else {
			$assert_ok( false, 'SSRF guard allows official host: ' . $host, 'rejected with dns:' . $resolved );
		}
	}

	$blocked_hosts = array( '127.0.0.1', 'localhost', '169.254.169.254', '10.0.0.1', '192.168.1.1', '0.0.0.0', '::1', '[::1]', 'printer.local', 'db.internal' );
	foreach ( $blocked_hosts as $host ) {
		$assert_ok( false === Uniom_Connect_Settings::is_safe_api_host( $host ), 'SSRF guard rejects host: ' . $host );
	}

	if ( method_exists( 'Uniom_Connect_Settings', 'is_safe_url' ) ) {
		$assert_ok( false === Uniom_Connect_Settings::is_safe_url( 'http://api.uniom.ir' ), 'SSRF URL guard rejects plain HTTP' );
		$assert_ok( true === Uniom_Connect_Settings::is_safe_url( 'https://api.uniom.ir' ), 'SSRF URL guard accepts HTTPS official host' );
	}

	// 4. Phone normalization (Persian & Arabic-Indic digits).
	$phone_cases = array(
		'۰۹۱۲۳۴۵۶۷۸۹' => '+989123456789',
		'٠٩١٢٣٤٥٦٧٨٩' => '+989123456789',
		'09123456789' => '+989123456789',
		'+98 912-345-6789' => '+989123456789',
	);
	foreach ( $phone_cases as $input => $expected ) {
		$actual = Uniom_Connect_Api::normalize_phone( $input );
		$assert_ok( $expected === $actual, 'normalize_phone(' . $input . ')', 'got ' . $actual );
	}

	// 5. Jalali period formatting (default, en_US, fa_IR).
	$period_default = Uniom_Connect_Jalali::format_period( '1405-10' );
	$assert_ok( is_string( $period_default ) && '' !== trim( $period_default ), 'Jalali format_period(1405-10) non-empty', $period_default );

	$en_filter = static function () {
		return 'en_US';
	};
	$fa_filter = static function () {
		return 'fa_IR';
	};

	add_filter( 'pre_determine_locale', $en_filter, 999 );
	try {
		$period_en = Uniom_Connect_Jalali::format_period( '1405-10' );
		$assert_ok( 'Dey 1405' === $period_en, 'Jalali format_period(1405-10) in en_US', 'got ' . $period_en );
	} finally {
		remove_filter( 'pre_determine_locale', $en_filter, 999 );
	}

	add_filter( 'pre_determine_locale', $fa_filter, 999 );
	try {
		$period_fa = Uniom_Connect_Jalali::format_period( '1405-10' );
		$assert_ok( 'دی ۱۴۰۵' === $period_fa, 'Jalali format_period(1405-10) in fa_IR', 'got ' . $period_fa );
	} finally {
		remove_filter( 'pre_determine_locale', $fa_filter, 999 );
	}

	// 6. Template escaping in HTML mode vs plain text mode.
	$rendered_html = Uniom_Connect_Templates::render(
		'Hello {name}',
		array( 'name' => '<script>alert(1)</script>' ),
		'HTML'
	);
	$assert_ok(
		false === strpos( $rendered_html, '<script>' ) && false !== strpos( $rendered_html, '&lt;script&gt;' ),
		'Templates::render escapes <script> in HTML mode',
		$rendered_html
	);

	$rendered_plain = Uniom_Connect_Templates::render(
		'Pair {val}',
		array( 'val' => 'A & B' ),
		''
	);
	$assert_ok( 'Pair A & B' === $rendered_plain, 'Templates::render preserves raw chars in plain-text mode', $rendered_plain );

	// 7. Queue counts, logger 24h stats, and inbox unread count.
	$q_counts = Uniom_Connect_Queue::counts();
	foreach ( array( 'pending', 'failed', 'done_today' ) as $k ) {
		$assert_ok( is_array( $q_counts ) && isset( $q_counts[ $k ] ) && is_int( $q_counts[ $k ] ) && $q_counts[ $k ] >= 0, 'Queue::counts()[' . $k . '] is non-negative int' );
	}

	$l_stats = Uniom_Connect_Logger::stats_24h();
	foreach ( array( 'sent', 'failed', 'queued', 'uncertain' ) as $k ) {
		$assert_ok( is_array( $l_stats ) && isset( $l_stats[ $k ] ) && is_int( $l_stats[ $k ] ) && $l_stats[ $k ] >= 0, 'Logger::stats_24h()[' . $k . '] is non-negative int' );
	}

	if ( method_exists( 'Uniom_Connect_Inbox', 'flush_unread_cache' ) ) {
		Uniom_Connect_Inbox::flush_unread_cache();
		$assert_ok( true, 'Inbox::flush_unread_cache() callable without error' );
	}
	$unread = Uniom_Connect_Inbox::unread_count();
	$assert_ok( is_int( $unread ) && $unread >= 0, 'Inbox::unread_count() is non-negative int', (string) $unread );

	// 8. Safe caption truncation (plain text, HTML mid-tag, and Persian UTF-8).
	$utf8_len = static function ( $str ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( (string) $str, 'UTF-8' );
		}
		return strlen( (string) preg_replace( '/[\x80-\xBF]/', '', (string) $str ) );
	};
	$ellipsis = "\xE2\x80\xA6"; // UTF-8 horizontal ellipsis.

	$plain_in  = str_repeat( 'Hello world ', 120 );
	$plain_out = Uniom_Connect_Api::safe_caption( $plain_in, '', 1024 );
	$plain_len = $utf8_len( $plain_out );
	$assert_ok(
		$plain_len > 0 && $plain_len <= 1024 && substr( $plain_out, -strlen( $ellipsis ) ) === $ellipsis,
		'Api::safe_caption() truncates plain text > 1024 chars to <= 1024 ending with ellipsis',
		'len=' . $plain_len
	);

	$html_in        = '<b>' . str_repeat( 'A', 1010 ) . '<a href="https://example.com">Read more</a></b>';
	$html_out       = Uniom_Connect_Api::safe_caption( $html_in, 'HTML', 1024 );
	$html_len       = $utf8_len( $html_out );
	$html_lower     = strtolower( $html_out );
	$no_unclosed_lt = ( 0 === preg_match( '/<[^>]*$/', $html_out ) );
	$balanced_b     = ( substr_count( $html_lower, '<b>' ) === substr_count( $html_lower, '</b>' ) && substr_count( $html_lower, '<b>' ) >= 1 );
	$balanced_a     = ( substr_count( $html_lower, '<a ' ) === substr_count( $html_lower, '</a>' ) );
	$assert_ok(
		$html_len > 0 && $html_len <= 1024 && $no_unclosed_lt && $balanced_b && $balanced_a,
		'Api::safe_caption() keeps balanced HTML tags and drops mid-tag cut <= 1024 chars',
		'len=' . $html_len
	);

	$fa_in  = str_repeat( 'سلام فروشگاه یونیوم ', 80 );
	$fa_out = Uniom_Connect_Api::safe_caption( $fa_in, '', 1024 );
	$fa_len = $utf8_len( $fa_out );
	$assert_ok(
		$fa_len > 0 && $fa_len <= 1024 && 1 === preg_match( '//u', $fa_out ) && substr( $fa_out, -strlen( $ellipsis ) ) === $ellipsis,
		'Api::safe_caption() truncates Persian UTF-8 text cleanly to <= 1024 chars',
		'len=' . $fa_len
	);

	// 9. Multi-channel default_channels persistence & Events::target_chats().
	$sanitized_channels = Uniom_Connect_Settings::sanitize(
		array(
			'default_channels' => array( '@ch_one', '-100123456' ),
		)
	);
	Uniom_Connect_Settings::set( $sanitized_channels );
	$persisted_channels = Uniom_Connect_Settings::default_channels();
	$synced_legacy      = (string) Uniom_Connect_Settings::get( 'default_channel', '' );
	$assert_ok(
		array( '@ch_one', '-100123456' ) === $persisted_channels,
		'Settings::sanitize() & default_channels() persist multiple channels',
		implode( ', ', $persisted_channels )
	);
	$assert_ok(
		'@ch_one' === $synced_legacy,
		'Settings::sanitize() syncs legacy default_channel to first default channel',
		'got ' . $synced_legacy
	);

	$product_targets = Uniom_Connect_Events::target_chats( 'product_published' );
	$assert_ok(
		array( '@ch_one', '-100123456' ) === $product_targets,
		'Events::target_chats(product_published) returns all default channels',
		implode( ', ', $product_targets )
	);

	$post_targets = Uniom_Connect_Events::target_chats( 'post_published' );
	$assert_ok(
		array( '@ch_one', '-100123456' ) === $post_targets,
		'Events::target_chats(post_published) returns all default channels',
		implode( ', ', $post_targets )
	);

	// 10. Uniom_Connect_Content hooks & channel message map normalization.
	$assert_ok(
		false !== has_action( 'add_meta_boxes', array( 'Uniom_Connect_Content', 'add_meta_boxes' ) ),
		'Uniom_Connect_Content registers add_meta_boxes hook'
	);
	$assert_ok(
		false !== has_action( 'wp_ajax_uniom_content_send', array( 'Uniom_Connect_Content', 'ajax_send' ) ),
		'Uniom_Connect_Content registers wp_ajax_uniom_content_send hook'
	);
	$assert_ok(
		false !== has_action( 'shutdown', array( 'Uniom_Connect_Content', 'flush_pending_publishes' ) ),
		'Uniom_Connect_Content registers shutdown flush_pending_publishes hook'
	);

	$smoke_post_id = wp_insert_post(
		array(
			'post_title'  => 'Uniom Smoke Channel Map Test',
			'post_status' => 'draft',
			'post_type'   => 'post',
		),
		true
	);
	$assert_ok( ! is_wp_error( $smoke_post_id ) && $smoke_post_id > 0, 'Temporary post created for channel map test' );
	if ( ! is_wp_error( $smoke_post_id ) && $smoke_post_id > 0 ) {
		try {
			update_post_meta(
				$smoke_post_id,
				'_uniom_connect_channel_messages',
				array(
					'-100999'   => 42,
					'7:@ch_one' => array(
						'chat_id'       => '@ch_one',
						'message_id'    => 99,
						'type'          => 'media',
						'credential_id' => 7,
					),
				)
			);

			$channel_map = Uniom_Connect_Content::get_channel_map( $smoke_post_id );
			$assert_ok(
				is_array( $channel_map ) && 2 === count( $channel_map ),
				'Content::get_channel_map() returns 2 normalized entries',
				'count=' . ( is_array( $channel_map ) ? count( $channel_map ) : -1 )
			);

			$found_legacy = false;
			$found_multi  = false;
			if ( is_array( $channel_map ) ) {
				foreach ( $channel_map as $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$entry_chat = isset( $entry['chat_id'] ) ? (string) $entry['chat_id'] : '';
					$entry_msg  = isset( $entry['message_id'] ) ? (int) $entry['message_id'] : 0;
					$entry_cred = isset( $entry['credential_id'] ) ? (int) $entry['credential_id'] : 0;
					$entry_type = isset( $entry['type'] ) ? (string) $entry['type'] : '';
					if ( '-100999' === $entry_chat && 42 === $entry_msg ) {
						$found_legacy = true;
					}
					if ( '@ch_one' === $entry_chat && 99 === $entry_msg && 7 === $entry_cred && 'media' === $entry_type ) {
						$found_multi = true;
					}
				}
			}
			$assert_ok( $found_legacy, 'Content::get_channel_map() normalizes legacy int entry (-100999 => 42)' );
			$assert_ok( $found_multi, 'Content::get_channel_map() preserves multi-account entry (7:@ch_one => 99)' );
		} finally {
			delete_post_meta( $smoke_post_id, '_uniom_connect_channel_messages' );
			wp_delete_post( $smoke_post_id, true );
		}
	}

	// 11. Uninstall cleanup test.
	update_option( 'uniom_connect_settings', array( 'delete_data_on_uninstall' => true ), false );
	if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
		define( 'WP_UNINSTALL_PLUGIN', $plugin );
	}
	$uninstall_path = WP_PLUGIN_DIR . '/uniom-connect/uninstall.php';
	$assert_ok( is_file( $uninstall_path ), 'uninstall.php exists', $uninstall_path );
	if ( is_file( $uninstall_path ) ) {
		require $uninstall_path;
	}

	foreach ( $tables as $suffix ) {
		$full_name = $wpdb->prefix . $suffix;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full_name ) );
		$assert_ok( $found !== $full_name, 'Table dropped on uninstall: ' . $full_name );
	}
	$assert_ok( false === get_option( 'uniom_connect_settings', false ), 'uniom_connect_settings option deleted on uninstall' );
	$assert_ok( false === get_option( 'uniom_connect_db_version', false ), 'uniom_connect_db_version option deleted on uninstall' );
} catch ( Throwable $e ) {
	$assert_ok( false, 'Unhandled exception during smoke test', $e->getMessage() . ' @ ' . basename( $e->getFile() ) . ':' . $e->getLine() );
}

printf( "\nSmoke test complete: %d passed, %d failed\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
