<?php
/**
 * Optional ultra-lightweight storefront floating messenger button.
 * Disabled by default; zero CSS/JS loaded when off.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Widget {

	public static function init() {
		if ( is_admin() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_footer', array( __CLASS__, 'render' ) );
	}

	public static function enqueue() {
		if ( ! Uniom_Connect_Settings::get( 'widget_enabled', false ) ) {
			return;
		}
		$channels = (array) Uniom_Connect_Settings::get( 'widget_channels', array() );
		if ( empty( $channels ) ) {
			return;
		}
		wp_enqueue_style( 'uniom-connect-widget', UNIOM_CONNECT_URL . 'public/css/uniom-widget.css', array(), UNIOM_CONNECT_VERSION );
		wp_enqueue_script( 'uniom-connect-widget', UNIOM_CONNECT_URL . 'public/js/uniom-widget.js', array(), UNIOM_CONNECT_VERSION, true );
	}

	public static function render() {
		if ( ! Uniom_Connect_Settings::get( 'widget_enabled', false ) ) {
			return;
		}
		$channels = (array) Uniom_Connect_Settings::get( 'widget_channels', array() );
		if ( empty( $channels ) ) {
			return;
		}
		$pos      = 'start' === Uniom_Connect_Settings::get( 'widget_position', 'end' ) ? 'is-start' : 'is-end';
		$color    = sanitize_hex_color( (string) Uniom_Connect_Settings::get( 'widget_color', '#297AFC' ) );
		$color    = $color ? $color : '#297AFC';
		$greeting = (string) Uniom_Connect_Settings::get( 'widget_greeting', __( 'Need help? Message us on:', 'uniom-connect' ) );
		?>
		<div class="uniom-float <?php echo esc_attr( $pos ); ?>" style="--uniom-w-color:<?php echo esc_attr( $color ); ?>">
			<div class="uniom-float-panel" id="uniom-float-panel" role="dialog" aria-label="<?php esc_attr_e( 'Support messengers', 'uniom-connect' ); ?>" hidden>
				<?php if ( '' !== $greeting ) : ?>
					<p class="uniom-float-greeting"><?php echo esc_html( $greeting ); ?></p>
				<?php endif; ?>
				<div class="uniom-float-list">
					<?php foreach ( $channels as $ch ) : ?>
						<?php
						if ( empty( $ch['url'] ) ) {
							continue;
						}
						$platform = isset( $ch['platform'] ) ? sanitize_key( $ch['platform'] ) : 'eitaa';
						$icon_url = Uniom_Connect_Admin::platform_icon_url( $platform );
						$label    = ! empty( $ch['label'] ) ? (string) $ch['label'] : Uniom_Connect_Woo::platform_display_name( $platform );
						?>
						<a class="uniom-float-item" href="<?php echo esc_url( $ch['url'] ); ?>" target="_blank" rel="noopener noreferrer">
							<?php if ( $icon_url ) : ?>
								<img src="<?php echo esc_url( $icon_url ); ?>" alt="" width="24" height="24" loading="lazy" />
							<?php endif; ?>
							<span><?php echo esc_html( $label ); ?></span>
						</a>
					<?php endforeach; ?>
				</div>
			</div>
			<button type="button" class="uniom-float-btn" aria-expanded="false" aria-controls="uniom-float-panel" aria-label="<?php esc_attr_e( 'Message us', 'uniom-connect' ); ?>">
				<svg viewBox="0 0 24 24" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"/>
				</svg>
			</button>
		</div>
		<?php
	}
}
