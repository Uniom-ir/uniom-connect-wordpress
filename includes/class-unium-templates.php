<?php
/**
 * Placeholder engine: renders {placeholders} in event templates using order,
 * product, post, user and site context. Also powers the placeholder picker
 * in the admin UI.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Templates {

	/**
	 * Render a template with a data map.
	 *
	 * Placeholder VALUES are HTML-escaped by default: templates are admin-
	 * authored (may deliberately contain markup) but the values interpolate
	 * customer input (names, cities, notes) which must never inject markup
	 * into messenger messages.
	 *
	 * @param string $template Template text.
	 * @param array  $data     key => value.
	 * @param bool   $escape_values HTML-escape interpolated values (default true).
	 * @return string
	 */
	public static function render( $template, $data, $escape_values = true ) {
		$data = array_merge( self::site_data(), (array) $data );

		$replacements = array();
		foreach ( $data as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$clean = (string) $value;
				if ( $escape_values ) {
					$clean = esc_html( $clean );
				}
				$replacements[ '{' . $key . '}' ] = $clean;
			}
		}

		// Unknown placeholders are removed rather than leaked as {text}.
		$result = strtr( (string) $template, $replacements );
		$result = preg_replace( '/\{[a-z0-9_]+\}/i', '', $result );

		return trim( $result );
	}

	/**
	 * Site-wide placeholders.
	 *
	 * @return array
	 */
	public static function site_data() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$cache = array(
			'site_name' => get_bloginfo( 'name' ),
			'site_url'  => home_url( '/' ),
			'admin_url' => admin_url( 'admin.php?page=uniom-connect' ),
			'date'      => date_i18n( get_option( 'date_format' ) ),
			'time'      => date_i18n( get_option( 'time_format' ) ),
		);
		return $cache;
	}

	/**
	 * Order placeholders (HPOS-safe: works with both order objects).
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function order_data( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return array();
		}

		$items_text = array();
		foreach ( $order->get_items() as $item ) {
			$qty        = $item->get_quantity();
			$name       = $item->get_name();
			$items_text[] = sprintf( '%s × %d', $name, $qty );
		}

		$statuses   = wc_get_order_statuses();
		$raw_status = $order->get_status();
		$status_lbl = isset( $statuses[ 'wc-' . $raw_status ] ) ? $statuses[ 'wc-' . $raw_status ] : $raw_status;

		return array(
			'order_id'          => $order->get_id(),
			'order_number'      => $order->get_order_number(),
			'order_status'      => $status_lbl,
			'order_status_raw'  => $raw_status,
			'order_total'       => wp_strip_all_tags( html_entity_decode( $order->get_formatted_order_total() ) ),
			'customer_name'     => trim( $order->get_formatted_billing_full_name() ),
			'first_name'        => $order->get_billing_first_name(),
			'last_name'         => $order->get_billing_last_name(),
			'customer_phone'    => $order->get_billing_phone(),
			'customer_email'    => $order->get_billing_email(),
			'customer_city'     => $order->get_billing_city(),
			'customer_address'  => $order->get_billing_address_1(),
			'payment_method'    => $order->get_payment_method_title(),
			'shipping_method'   => $order->get_shipping_method(),
			'order_items'       => implode( "\n", $items_text ),
			'order_items_count' => $order->get_item_count(),
			'currency'          => $order->get_currency(),
			'order_url'         => $order->get_view_order_url(),
			'order_admin_url'   => $order->get_edit_order_url(),
			'status_message'    => self::status_message( $raw_status ),
			'note'              => $order->get_customer_note(),
		);
	}

	/**
	 * Customer-facing phrase for an order status (used by the status template).
	 *
	 * @param string $raw_status WooCommerce status slug (without the wc- prefix).
	 * @return string
	 */
	public static function status_message( $raw_status ) {
		$map = array(
			'completed'  => __( 'تکمیل و ارسال شد', 'uniom-connect' ),
			'cancelled'  => __( 'لغو شد', 'uniom-connect' ),
			'refunded'   => __( 'عودت داده شد', 'uniom-connect' ),
			'processing' => __( 'در حال انجام است', 'uniom-connect' ),
			'pending'    => __( 'در انتظار پرداخت است', 'uniom-connect' ),
			'on-hold'    => __( 'در انتظار تأیید است', 'uniom-connect' ),
			'failed'     => __( 'ناموفق بود', 'uniom-connect' ),
		);
		return isset( $map[ $raw_status ] ) ? $map[ $raw_status ] : (string) $raw_status;
	}

	/**
	 * Product placeholders.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public static function product_data( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return array();
		}

		return array(
			'product_id'    => $product->get_id(),
			'product_name'  => $product->get_name(),
			'product_price' => wp_strip_all_tags( html_entity_decode( $product->get_price_html() ) ),
			'product_url'   => $product->get_permalink(),
			'sku'           => $product->get_sku(),
			'stock_quantity' => $product->get_stock_quantity(),
			'stock_status'  => 'instock' === $product->get_stock_status() ? __( 'In stock', 'uniom-connect' ) : __( 'Out of stock', 'uniom-connect' ),
		);
	}

	/**
	 * Post placeholders.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public static function post_data( $post ) {
		if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
			return array();
		}

		$excerpt = has_excerpt( $post ) ? $post->post_excerpt : wp_trim_words( wp_strip_all_tags( $post->post_content ), 30 );

		return array(
			'post_id'      => $post->ID,
			'post_title'   => get_the_title( $post ),
			'post_excerpt' => $excerpt,
			'post_url'     => get_permalink( $post ),
			'post_type'    => get_post_type( $post ),
			'author'       => get_the_author_meta( 'display_name', (int) $post->post_author ),
			'post_date'    => get_the_date( '', $post ),
		);
	}

	/**
	 * User placeholders.
	 *
	 * @param WP_User|int $user User object or id.
	 * @return array
	 */
	public static function user_data( $user ) {
		if ( is_numeric( $user ) ) {
			$user = get_userdata( (int) $user );
		}
		if ( ! $user || ! is_a( $user, 'WP_User' ) ) {
			return array();
		}

		$role_names = wp_roles()->get_names();
		$roles      = array_values( $user->roles );
		$role_label = ( isset( $roles[0] ) && isset( $role_names[ $roles[0] ] ) ) ? translate_user_role( $role_names[ $roles[0] ] ) : '';

		return array(
			'user_id'    => $user->ID,
			'user_name'  => $user->display_name,
			'user_login' => $user->user_login,
			'user_email' => $user->user_email,
			'user_role'  => $role_label,
			'user_ip'    => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
		);
	}

	/**
	 * Placeholders available per context — feeds the admin picker chips.
	 *
	 * @return array context => placeholder[].
	 */
	public static function placeholder_catalog() {
		return array(
			'site'   => array( 'site_name', 'site_url', 'admin_url', 'date', 'time' ),
			'order'  => array(
				'order_id', 'order_number', 'order_status', 'order_total', 'customer_name', 'first_name',
				'customer_phone', 'customer_email', 'customer_city', 'payment_method', 'shipping_method',
				'order_items', 'order_items_count', 'currency', 'order_url', 'order_admin_url', 'status_message', 'note',
			),
			'product' => array( 'product_id', 'product_name', 'product_price', 'product_url', 'sku', 'stock_quantity', 'stock_status' ),
			'post'   => array( 'post_id', 'post_title', 'post_excerpt', 'post_url', 'post_type', 'author', 'post_date' ),
			'user'   => array( 'user_id', 'user_name', 'user_login', 'user_email', 'user_role', 'user_ip' ),
			'note'   => array( 'note_text', 'note_author' ),
		);
	}

}
