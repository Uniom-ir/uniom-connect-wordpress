<?php
/**
 * Plugin Name:       Uniom Connect
 * Plugin URI:        https://uniom.ir/integrations/wordpress
 * Description:       Connect WordPress and WooCommerce to Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, and more through Uniom. Order alerts, tracking codes, channel sync, form notifications, and a built-in customer inbox.
 * Version:           3.1.0
 * Author:            Uniom
 * Author URI:        https://uniom.ir
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       uniom-connect
 * Domain Path:       /languages
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   9.9
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'UNIOM_CONNECT_VERSION', '3.1.0' );
define( 'UNIOM_CONNECT_DB_VERSION', '3.0.0' );
define( 'UNIOM_CONNECT_FILE', __FILE__ );
define( 'UNIOM_CONNECT_DIR', plugin_dir_path( __FILE__ ) );
define( 'UNIOM_CONNECT_URL', plugin_dir_url( __FILE__ ) );
define( 'UNIOM_CONNECT_BASENAME', plugin_basename( __FILE__ ) );

if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Uniom Connect requires PHP 7.4 or later. Please upgrade your PHP version.', 'uniom-connect' )
			);
		}
	);
	return;
}

/**
 * Load translations.
 */
function uniom_connect_init_textdomain() {
	load_plugin_textdomain( 'uniom-connect', false, dirname( UNIOM_CONNECT_BASENAME ) . '/languages' );
}
add_action( 'init', 'uniom_connect_init_textdomain' );

/**
 * Declare WooCommerce HPOS and block checkout compatibility.
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', UNIOM_CONNECT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', UNIOM_CONNECT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', UNIOM_CONNECT_FILE, true );
		}
	}
);

require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-jalali.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-settings.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-logger.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-api.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-account.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-templates.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-queue.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-events.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-inbox.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-woo.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-content.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-forms.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-widget.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-admin.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-wizard.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-uniom-connect.php';

/**
 * Main plugin accessor.
 *
 * @return Uniom_Connect
 */
function uniom_connect() {
	return Uniom_Connect::instance();
}

/**
 * Legacy global accessor shim for integrations written for v2.x.
 *
 * @return Uniom_Connect
 */
if ( ! function_exists( 'unium_connect' ) ) {
	function unium_connect() {
		return uniom_connect();
	}
}

add_action( 'plugins_loaded', 'uniom_connect', 5 );

/**
 * Register custom 1-minute cron schedule.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		if ( ! isset( $schedules['uniom_connect_minute'] ) ) {
			$schedules['uniom_connect_minute'] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => __( 'Every minute (Uniom Connect)', 'uniom-connect' ),
			);
		}
		return $schedules;
	}
);

/**
 * Install/upgrade tables and schedules on activation.
 */
register_activation_hook(
	UNIOM_CONNECT_FILE,
	static function () {
		Uniom_Connect_Settings::maybe_migrate_legacy();
		Uniom_Connect_Queue::install();
		Uniom_Connect_Logger::install();
		Uniom_Connect_Inbox::install();
		update_option( 'uniom_connect_db_version', UNIOM_CONNECT_DB_VERSION, false );

		// Remove legacy cron hooks if present.
		foreach ( array( 'unium_connect_daily_maintenance', 'unium_connect_process_queue', 'unium_connect_queue_tick', 'unium_connect_inbox_poll' ) as $legacy_hook ) {
			$ts = wp_next_scheduled( $legacy_hook );
			if ( $ts ) {
				wp_unschedule_event( $ts, $legacy_hook );
			}
			wp_clear_scheduled_hook( $legacy_hook );
		}

		if ( ! wp_next_scheduled( 'uniom_connect_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'uniom_connect_daily_maintenance' );
		}
		if ( ! wp_next_scheduled( 'uniom_connect_queue_tick' ) ) {
			wp_schedule_event( time() + 60, 'uniom_connect_minute', 'uniom_connect_queue_tick' );
		}
		if ( ! wp_next_scheduled( 'uniom_connect_inbox_poll' ) ) {
			wp_schedule_event( time() + 90, 'uniom_connect_minute', 'uniom_connect_inbox_poll' );
		}

		if ( ! Uniom_Connect_Settings::is_connected() ) {
			set_transient( 'uniom_connect_just_activated', 1, 60 );
		}
		flush_rewrite_rules();
	}
);

/**
 * Clear scheduled hooks on deactivation.
 */
register_deactivation_hook(
	UNIOM_CONNECT_FILE,
	static function () {
		foreach (
			array(
				'uniom_connect_daily_maintenance',
				'uniom_connect_queue_tick',
				'uniom_connect_inbox_poll',
				'unium_connect_daily_maintenance',
				'unium_connect_process_queue',
				'unium_connect_queue_tick',
				'unium_connect_inbox_poll',
			) as $hook
		) {
			wp_clear_scheduled_hook( $hook );
		}
	}
);
