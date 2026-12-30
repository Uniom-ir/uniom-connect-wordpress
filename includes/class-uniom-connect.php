<?php
/**
 * Main plugin container: boots modules, user/security hooks, DB upgrades,
 * and daily failure health check.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

final class Uniom_Connect {

	/** @var Uniom_Connect|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Auto-run migrations & schema updates when plugin version changes.
		if ( UNIOM_CONNECT_DB_VERSION !== get_option( 'uniom_connect_db_version' ) ) {
			Uniom_Connect_Settings::maybe_migrate_legacy();
			Uniom_Connect_Queue::install();
			Uniom_Connect_Logger::install();
			Uniom_Connect_Inbox::install();
			update_option( 'uniom_connect_db_version', UNIOM_CONNECT_DB_VERSION, false );
		}

		// Admin & Setup.
		Uniom_Connect_Admin::init();
		Uniom_Connect_Wizard::init();
		Uniom_Connect_Inbox::init();

		// Integrations.
		Uniom_Connect_Woo::init();
		Uniom_Connect_Content::init();
		Uniom_Connect_Forms::init();
		Uniom_Connect_Widget::init();

		add_action( 'user_register', array( __CLASS__, 'user_registered' ), 10, 1 );
		add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ), 10, 2 );
		add_action( 'uniom_connect_daily_maintenance', array( __CLASS__, 'daily_health_check' ) );
	}

	/**
	 * New user registration event.
	 *
	 * @param int $user_id User ID.
	 */
	public static function user_registered( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$skip = apply_filters( 'uniom_connect_skip_user_event', false, $user );
		if ( has_filter( 'unium_connect_skip_user_event' ) ) {
			$skip = apply_filters( 'unium_connect_skip_user_event', $skip, $user );
		}
		if ( $skip ) {
			return;
		}

		Uniom_Connect_Events::dispatch(
			'user_register',
			Uniom_Connect_Templates::user_data( $user ),
			array( 'dedupe' => 'user_' . $user_id )
		);
	}

	/**
	 * Failed login alert (triggers at 3rd failure within 15 minutes per username).
	 * Includes validated client IP ({user_ip}).
	 *
	 * @param string        $username Attempted username.
	 * @param WP_Error|null $error    Error object.
	 */
	public static function login_failed( $username, $error = null ) {
		$config = Uniom_Connect_Settings::get_event( 'failed_login' );
		if ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) {
			return;
		}

		$key   = 'uniom_fl_' . md5( (string) $username );
		$count = (int) get_transient( $key );
		$count++;
		set_transient( $key, $count, 15 * MINUTE_IN_SECONDS );

		if ( 3 !== $count ) {
			return;
		}

		Uniom_Connect_Events::dispatch(
			'failed_login',
			array(
				'user_name' => sanitize_text_field( (string) $username ),
				'user_ip'   => Uniom_Connect_Templates::client_ip(),
			),
			array( 'dedupe' => 'fl_' . md5( (string) $username ) . '_' . floor( time() / 900 ) )
		);
	}

	/**
	 * Daily health check: sets uniom_connect_health_notice transient if >30% failed.
	 */
	public static function daily_health_check() {
		$stats = Uniom_Connect_Logger::stats_24h();
		$total = $stats['sent'] + $stats['failed'];

		if ( $total >= 5 && ( $stats['failed'] / max( 1, $total ) ) > 0.3 ) {
			set_transient(
				'uniom_connect_health_notice',
				sprintf(
					/* translators: 1: failed count, 2: total count */
					__( 'Uniom Connect: %1$d of %2$d messages failed in the last 24 hours. Check Message Logs for details.', 'uniom-connect' ),
					$stats['failed'],
					$total
				),
				DAY_IN_SECONDS
			);
		} else {
			delete_transient( 'uniom_connect_health_notice' );
		}
	}
}
