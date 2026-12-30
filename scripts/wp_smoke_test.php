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

	// 8. Uninstall cleanup test.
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
