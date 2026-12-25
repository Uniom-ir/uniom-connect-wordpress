<?php
/**
 * Main container: boots every module once all plugins are loaded.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

final class Uniom_Connect {

        /**
         * @var Uniom_Connect
         */
        private static $instance = null;

        /**
         * Boot.
         */
        public static function instance() {
                if ( null === self::$instance ) {
                        self::$instance = new self();
                }
                return self::$instance;
        }

        private function __construct() {
                // Admin UI (menus, wizard, AJAX) — needs to run for admin requests.
                Uniom_Connect_Admin::init();
                Uniom_Connect_Wizard::init();

                // Inbox media pipeline (read tickets + daily cache pruning).
                if ( class_exists( 'Uniom_Connect_Media' ) ) {
                        Uniom_Connect_Media::init();
                }

                // Per-user inbox state: chat flags, hidden messages, settings.
                if ( class_exists( 'Uniom_Connect_Inbox_State' ) ) {
                        Uniom_Connect_Inbox_State::init();
                }

                // Storefront / event integrations.
                Uniom_Connect_Woo::init();
                Uniom_Connect_Content::init();

                add_action( 'user_register', array( __CLASS__, 'user_registered' ), 10, 1 );

                // Failed login tracking (after 3 failures in 15 min for the same user).
                add_action( 'wp_login_failed', array( __CLASS__, 'login_failed' ), 10, 2 );

                // Health: warn admins if sends started failing persistently.
                add_action( 'unium_connect_daily_maintenance', array( __CLASS__, 'daily_health_check' ) );
        }

        /**
         * New user.
         *
         * @param int $user_id User id.
         */
        public static function user_registered( $user_id ) {
                $user = get_userdata( $user_id );
                if ( ! $user ) {
                        return;
                }
                // Skip programmatically created users unless opted in via filter.
                if ( apply_filters( 'unium_connect_skip_user_event', false, $user ) ) {
                        return;
                }

                Uniom_Connect_Events::dispatch(
                        'user_register',
                        array_merge( Uniom_Connect_Templates::user_data( $user ), Uniom_Connect_Templates::site_data() ),
                        array( 'dedupe' => 'user_' . $user_id )
                );
        }

        /**
         * Failed-login alert (rate limited: one alert per user per 15 minutes).
         *
         * @param string   $username Username attempted.
         * @param WP_Error $error    Error object.
         */
        public static function login_failed( $username, $error = null ) {
                $config = Uniom_Connect_Settings::get_event( 'failed_login' );
                if ( empty( $config['enabled'] ) ) {
                        return;
                }

                $key   = 'uniom_fl_' . md5( (string) $username );
                $count = (int) get_transient( $key );
                $count++;
                set_transient( $key, $count, 15 * MINUTE_IN_SECONDS );

                if ( 3 !== $count ) { // Alert exactly at the 3rd failure in the window.
                        return;
                }

                Uniom_Connect_Events::dispatch(
                        'failed_login',
                        array_merge(
                                array( 'user_name' => $username ),
                                Uniom_Connect_Templates::site_data()
                        ),
                        array( 'dedupe' => 'fl_' . md5( (string) $username ) . '_' . time() )
                );
        }

        /**
         * Daily health check: surface persistent failures as an admin notice +
         * notify the team chats when configured.
         */
        public static function daily_health_check() {
                $stats = Uniom_Connect_Logger::stats_24h();
                $total = $stats['sent'] + $stats['failed'];

                if ( $total >= 5 && $stats['failed'] / max( 1, $total ) > 0.3 ) {
                        set_transient(
                                'uniom_connect_health_notice',
                                sprintf(
                                        /* translators: 1: failed count, 2: total count */
                                        __( 'Uniom Connect: %1$d of %2$d messages failed in the last 24 hours. Check the Reports tab.', 'uniom-connect' ),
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
