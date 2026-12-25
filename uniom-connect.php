<?php
/**
 * Plugin Name:       Uniom Connect — یونیوم کانکت
 * Plugin URI:        https://uniom.ir
 * Description:       Connect WordPress & WooCommerce to Uniom (یونیوم) — the unified messaging platform. Send order, stock, content and user notifications to channels, groups and customers' private chats on Eitaa (ایتا), Bale (بله), Soroush Plus, Telegram, Rubika and more — from one connection. Includes guided setup, account management, usage & billing preview, and an inbox for customer replies.
 * Version:           2.4.0
 * Author:            Uniom
 * Author URI:        https://uniom.ir
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       uniom-connect
 * Domain Path:       /languages
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

define( 'UNIOM_CONNECT_VERSION', '2.4.0' );
define( 'UNIOM_CONNECT_FILE', __FILE__ );
define( 'UNIOM_CONNECT_DIR', plugin_dir_path( __FILE__ ) );
define( 'UNIOM_CONNECT_URL', plugin_dir_url( __FILE__ ) );
define( 'UNIOM_CONNECT_BASENAME', plugin_basename( __FILE__ ) );

/*
 * Minimum requirements guard.
 */
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html__( 'Uniom Connect requires PHP 7.4 or later. Please upgrade your PHP installation.', 'uniom-connect' )
			);
		}
	);
	return;
}

/*
 * Load translations early.
 */
function unium_connect_init_textdomain() {
	load_plugin_textdomain( 'uniom-connect', false, dirname( UNIOM_CONNECT_BASENAME ) . '/languages' );
}
add_action( 'init', 'unium_connect_init_textdomain' );

/*
 * Declare WooCommerce feature compatibility (HPOS — High-Performance Order Storage).
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', UNIOM_CONNECT_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', UNIOM_CONNECT_FILE, true );
		}
	}
);

/*
 * Bootstrap — order matters: logger/queue are used by the rest.
 */
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-logger.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-account.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-api.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-settings.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-accounts.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-templates.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-queue.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-inbox.php';
// Inbox media pipeline (transport, cache, upload). Optional by file: the
// wizard's AJAX handlers still exist and answer cleanly without it.
if ( file_exists( UNIOM_CONNECT_DIR . 'includes/class-unium-media.php' ) ) {
	require_once UNIOM_CONNECT_DIR . 'includes/class-unium-media.php';
}
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-directory.php';
// Per-user inbox state (flags, hidden messages, settings panel).
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-inbox-state.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-upgrade.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-events.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-woo.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-content.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-reports.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-admin.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-wizard.php';
require_once UNIOM_CONNECT_DIR . 'includes/class-unium-connect.php';

/**
 * Global accessor for the plugin instance.
 *
 * @return Uniom_Connect
 */
function unium_connect() {
	return Uniom_Connect::instance();
}

/*
 * Upgrade tables/registry for installs that updated the plugin in place.
 * Runs before the main boot so AJAX/cron handlers never see old schemas.
 */
add_action( 'plugins_loaded', array( 'Uniom_Connect_Upgrade', 'maybe_upgrade' ), 1 );

/*
 * Boot on plugins_loaded, NOT at file-include time: WordPress loads plugins
 * in option order, so WooCommerce (or any other integration) may not be
 * loaded yet when this file runs. By plugins_loaded every active plugin's
 * main file has been included and class_exists() checks are reliable.
 */
add_action( 'plugins_loaded', 'unium_connect', 5 );

register_activation_hook(
	__FILE__,
	static function () {
		Uniom_Connect_Upgrade::maybe_upgrade();
		if ( ! wp_next_scheduled( 'unium_connect_daily_maintenance' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'unium_connect_daily_maintenance' );
		}
		if ( ! wp_next_scheduled( 'unium_connect_process_queue' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', 'unium_connect_process_queue' );
		}
		// Every-minute queue pump (custom interval added below).
		if ( ! wp_next_scheduled( 'unium_connect_queue_tick' ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'unium_connect_minute', 'unium_connect_queue_tick' );
		}
		// Inbox polling fallback (works without a public webhook URL).
		if ( ! wp_next_scheduled( 'unium_connect_inbox_poll' ) ) {
			wp_schedule_event( time() + 2 * MINUTE_IN_SECONDS, 'unium_connect_minute', 'unium_connect_inbox_poll' );
		}
		// Daily contacts/chats directory refresh + two-day history backfill.
		if ( ! wp_next_scheduled( 'unium_connect_directory_sync' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'unium_connect_directory_sync' );
		}
		set_transient( 'unium_connect_just_activated', 1, 5 * MINUTE_IN_SECONDS );
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		wp_clear_scheduled_hook( 'unium_connect_daily_maintenance' );
		wp_clear_scheduled_hook( 'unium_connect_process_queue' );
		wp_clear_scheduled_hook( 'unium_connect_queue_tick' );
		wp_clear_scheduled_hook( 'unium_connect_inbox_poll' );
		wp_clear_scheduled_hook( 'unium_connect_directory_sync' );
		wp_clear_scheduled_hook( 'unium_connect_directory_continue' );
	}
);

/*
 * Custom one-minute cron interval for the queue pump and inbox polling.
 */
add_filter(
	'cron_schedules',
	static function ( $schedules ) {
		$schedules['unium_connect_minute'] = array(
			'interval' => 60,
			'display'  => __( 'Every minute (Uniom Connect)', 'uniom-connect' ),
		);
		return $schedules;
	}
);
