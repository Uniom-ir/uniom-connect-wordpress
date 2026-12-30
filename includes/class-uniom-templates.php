<?php
/**
 * Placeholder engine with mode-aware escaping (HTML only when parse_mode is HTML),
 * WooCommerce tracking code integration, Jalali dates, and realistic sample data
 * for live bubble previews.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Templates {

	/**
	 * Render a template string with data map.
	 * Values are HTML-escaped ONLY when HTML parse mode is active, so plain-text
	 * messages never show "&amp;" or "&#039;".
	 *
	 * @param string      $template   Template text.
	 * @param array       $data       Placeholder values.
	 * @param string|null $parse_mode Optional parse mode override ('HTML' or '').
	 * @return string
	 */
	public static function render( $template, $data, $parse_mode = null ) {
		if ( null === $parse_mode ) {
			$parse_mode = (string) Uniom_Connect_Settings::get( 'parse_mode', 'HTML' );
		}
		$escape_values = ( 'HTML' === $parse_mode );

		$merged       = array_merge( self::site_data(), (array) $data );
		$replacements = array();

		foreach ( $merged as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$clean = (string) $value;
				if ( $escape_values ) {
					$clean = esc_html( $clean );
				}
				$replacements[ '{' . $key . '}' ] = $clean;
			}
		}

		$result = strtr( (string) $template, $replacements );
		$result = preg_replace( '/\{[a-z0-9_]+\}/i', '', $result );
		// Collapse excessive blank lines left by optional empty placeholders like {tracking_line}.
		$result = preg_replace( "/\n{3,}/", "\n\n", $result );

		return trim( (string) $result );
	}

	/**
	 * Site-wide placeholders.
	 *
	 * @return array
	 */
	public static function site_data() {
		$now_utc = current_time( 'mysql', true );
		return array(
			'site_name' => (string) get_bloginfo( 'name' ),
			'site_url'  => (string) home_url( '/' ),
			'admin_url' => (string) admin_url( 'admin.php?page=uniom-connect' ),
			'date'      => Uniom_Connect_Jalali::format_datetime( $now_utc, false ),
			'time'      => wp_date( 'H:i', time(), function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' ) ),
		);
	}

	/**
	 * Read tracking code / provider from our own meta or common WooCommerce shipping plugins.
	 *
	 * @param WC_Order $order Order.
	 * @return array{code:string,provider:string,url:string}
	 */
	public static function order_tracking( $order ) {
		$code     = (string) $order->get_meta( '_uniom_tracking_code' );
		$provider = (string) $order->get_meta( '_uniom_tracking_provider' );
		$url      = '';

		if ( '' === $code ) {
			foreach ( array( '_persian_woocommerce_shipping_tracking_code', '_post_tracking_code', 'tracking_code', '_tracking_number' ) as $meta_key ) {
				$val = (string) $order->get_meta( $meta_key );
				if ( '' !== $val ) {
					$code = $val;
					break;
				}
			}
		}

		// WooCommerce Shipment Tracking plugin support.
		if ( '' === $code ) {
			$items = $order->get_meta( '_wc_shipment_tracking_items' );
			if ( is_array( $items ) && ! empty( $items[0] ) && is_array( $items[0] ) ) {
				$code     = isset( $items[0]['tracking_number'] ) ? (string) $items[0]['tracking_number'] : '';
				$provider = isset( $items[0]['tracking_provider'] ) ? (string) $items[0]['tracking_provider'] : $provider;
				$url      = isset( $items[0]['custom_tracking_link'] ) ? (string) $items[0]['custom_tracking_link'] : '';
			}
		}

		$provider_label = self::carrier_label( $provider );
		if ( '' === $url && '' !== $code ) {
			if ( 'post' === $provider || '' === $provider ) {
				$url = 'https://tracking.post.ir/search.aspx?id=' . rawurlencode( $code );
			} elseif ( 'tipax' === $provider ) {
				$url = 'https://tipaxco.com/tracking?id=' . rawurlencode( $code );
			}
		}

		return array(
			'code'     => $code,
			'provider' => $provider_label,
			'url'      => $url,
		);
	}

	/**
	 * Human label for carrier slug.
	 *
	 * @param string $slug Carrier slug.
	 * @return string
	 */
	public static function carrier_label( $slug ) {
		$map = array(
			'post'    => __( 'Iran Post', 'uniom-connect' ),
			'tipax'   => __( 'Tipax', 'uniom-connect' ),
			'chapar'  => __( 'Chapar', 'uniom-connect' ),
			'mahex'   => __( 'Mahex', 'uniom-connect' ),
			'courier' => __( 'Courier', 'uniom-connect' ),
		);
		$slug = sanitize_key( (string) $slug );
		return isset( $map[ $slug ] ) ? $map[ $slug ] : (string) $slug;
	}

	/**
	 * WooCommerce order placeholders (HPOS-safe).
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
			$items_text[] = sprintf( '%s × %d', $item->get_name(), $item->get_quantity() );
		}

		$statuses   = wc_get_order_statuses();
		$raw_status = $order->get_status();
		$status_lbl = isset( $statuses[ 'wc-' . $raw_status ] ) ? $statuses[ 'wc-' . $raw_status ] : $raw_status;
		$tracking   = self::order_tracking( $order );
		$track_line = '';
		if ( '' !== $tracking['code'] ) {
			/* translators: 1: carrier, 2: tracking code */
			$track_line = sprintf( __( 'Tracking code (%1$s): %2$s', 'uniom-connect' ), $tracking['provider'] ? $tracking['provider'] : __( 'Shipping', 'uniom-connect' ), $tracking['code'] );
			if ( '' !== $tracking['url'] ) {
				$track_line .= "\n" . $tracking['url'];
			}
		}

		$created_obj = $order->get_date_created();
		$order_date  = $created_obj ? Uniom_Connect_Jalali::format_datetime( $created_obj->getTimestamp(), true ) : '';

		return array(
			'order_id'          => $order->get_id(),
			'order_number'      => $order->get_order_number(),
			'order_status'      => $status_lbl,
			'order_status_raw'  => $raw_status,
			'order_date'        => $order_date,
			'order_subtotal'    => self::plain_money( $order->get_subtotal_to_display() ),
			'shipping_total'    => self::plain_money( wc_price( $order->get_shipping_total(), array( 'currency' => $order->get_currency() ) ) ),
			'discount_total'    => self::plain_money( wc_price( $order->get_discount_total(), array( 'currency' => $order->get_currency() ) ) ),
			'order_total'       => self::plain_money( $order->get_formatted_order_total() ),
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
			'tracking_code'     => $tracking['code'],
			'tracking_provider' => $tracking['provider'],
			'tracking_url'      => $tracking['url'],
			'tracking_line'     => $track_line,
			'note'              => $order->get_customer_note(),
		);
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

		$img_id    = $product->get_image_id();
		$img_url   = $img_id ? (string) wp_get_attachment_image_url( $img_id, 'large' ) : '';
		$cat_terms = wp_strip_all_tags( wc_get_product_category_list( $product->get_id(), ', ' ) );

		return array(
			'product_id'            => $product->get_id(),
			'product_name'          => $product->get_name(),
			'product_price'         => self::plain_money( $product->get_price_html() ),
			'product_regular_price' => '' !== $product->get_regular_price() ? self::plain_money( wc_price( $product->get_regular_price() ) ) : '',
			'product_sale_price'    => '' !== $product->get_sale_price() ? self::plain_money( wc_price( $product->get_sale_price() ) ) : '',
			'product_url'           => $product->get_permalink(),
			'product_image_url'     => $img_url,
			'product_categories'    => $cat_terms,
			'sku'                   => $product->get_sku(),
			'stock_quantity'        => (string) $product->get_stock_quantity(),
			'stock_status'          => 'instock' === $product->get_stock_status() ? __( 'In stock', 'uniom-connect' ) : __( 'Out of stock', 'uniom-connect' ),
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

		$excerpt = has_excerpt( $post )
			? wp_strip_all_tags( $post->post_excerpt )
			: wp_trim_words( wp_strip_all_tags( strip_shortcodes( $post->post_content ) ), 30 );

		return array(
			'post_id'      => $post->ID,
			'post_title'   => get_the_title( $post ),
			'post_excerpt' => $excerpt,
			'post_url'     => get_permalink( $post ),
			'post_type'    => get_post_type( $post ),
			'author'       => get_the_author_meta( 'display_name', (int) $post->post_author ),
			'post_date'    => Uniom_Connect_Jalali::format_datetime( $post->post_date_gmt, false ),
		);
	}

	/**
	 * User placeholders.
	 *
	 * @param WP_User|int $user User object or ID.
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
			'user_ip'    => self::client_ip(),
		);
	}

	/**
	 * Validated client IP for security notifications.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Convert HTML price string to clean plain text.
	 *
	 * @param string $html Formatted HTML price.
	 * @return string
	 */
	private static function plain_money( $html ) {
		return trim( wp_strip_all_tags( html_entity_decode( (string) $html, ENT_QUOTES, 'UTF-8' ) ) );
	}

	/**
	 * Placeholders catalog per context (powers clickable picker chips).
	 *
	 * @return array<string,string[]>
	 */
	public static function placeholder_catalog() {
		return array(
			'site'    => array( 'site_name', 'site_url', 'date', 'time' ),
			'order'   => array(
				'order_id',
				'order_number',
				'order_status',
				'order_date',
				'order_total',
				'order_subtotal',
				'shipping_total',
				'discount_total',
				'customer_name',
				'first_name',
				'customer_phone',
				'customer_email',
				'customer_city',
				'customer_address',
				'payment_method',
				'shipping_method',
				'order_items',
				'order_items_count',
				'currency',
				'tracking_code',
				'tracking_provider',
				'tracking_line',
				'order_url',
				'order_admin_url',
				'note',
			),
			'note'    => array( 'order_number', 'customer_name', 'note_text', 'note_author', 'order_url', 'tracking_code' ),
			'product' => array( 'product_id', 'product_name', 'product_price', 'product_regular_price', 'product_sale_price', 'product_categories', 'product_url', 'sku', 'stock_quantity', 'stock_status' ),
			'post'    => array( 'post_id', 'post_title', 'post_excerpt', 'post_url', 'post_type', 'author', 'post_date' ),
			'user'    => array( 'user_id', 'user_name', 'user_login', 'user_email', 'user_role', 'user_ip' ),
			'form'    => array( 'form_name', 'form_fields', 'sender_name', 'sender_email', 'sender_phone' ),
		);
	}

	/**
	 * Localized sample values for live preview bubbles.
	 *
	 * @return array<string,string>
	 */
	public static function sample_data() {
		$fa = Uniom_Connect_Jalali::is_persian();
		return array_merge(
			self::site_data(),
			array(
				'order_id'              => '1042',
				'order_number'          => $fa ? '۱۰۴۲' : '1042',
				'order_status'          => $fa ? 'تکمیل‌شده' : 'Completed',
				'order_date'            => $fa ? '۹ دی ۱۴۰۵ - ۱۴:۳۰' : '2026-12-30 14:30',
				'order_subtotal'        => $fa ? '۱٬۴۵۰٬۰۰۰ تومان' : '$45.00',
				'shipping_total'        => $fa ? '۶۰٬۰۰۰ تومان' : '$5.00',
				'discount_total'        => $fa ? '۰ تومان' : '$0.00',
				'order_total'           => $fa ? '۱٬۵۱۰٬۰۰۰ تومان' : '$50.00',
				'customer_name'         => $fa ? 'سارا محمدی' : 'Sara Mohammadi',
				'first_name'            => $fa ? 'سارا' : 'Sara',
				'last_name'             => $fa ? 'محمدی' : 'Mohammadi',
				'customer_phone'        => "\xE2\x80\x8E+989123456789",
				'customer_email'        => 'sara@example.com',
				'customer_city'         => $fa ? 'تهران' : 'Tehran',
				'customer_address'      => $fa ? 'خیابان ولیعصر، پلاک ۱۲' : '12 Valiasr St',
				'payment_method'        => $fa ? 'درگاه زرین‌پال' : 'Online Payment',
				'shipping_method'       => $fa ? 'پست پیشتاز' : 'Express Post',
				'order_items'           => $fa ? "کیف چرمی × ۱\nدفتر یادداشت × ۲" : "Leather Bag × 1\nNotebook × 2",
				'order_items_count'     => $fa ? '۳' : '3',
				'currency'              => $fa ? 'تومان' : 'IRT',
				'tracking_code'         => '24891042000187456',
				'tracking_provider'     => $fa ? 'پست پیشتاز' : 'Iran Post',
				'tracking_line'         => $fa ? "کد رهگیری (پست پیشتاز): 24891042000187456\nhttps://tracking.post.ir/search.aspx?id=24891042000187456" : 'Tracking code (Iran Post): 24891042000187456',
				'order_url'             => home_url( '/my-account/view-order/1042/' ),
				'order_admin_url'       => admin_url( 'admin.php?page=wc-orders&action=edit&id=1042' ),
				'note'                  => $fa ? 'لطفاً قبل از ارسال تماس بگیرید.' : 'Please call before delivery.',
				'note_text'             => $fa ? 'مرسوله به اداره پست تحویل داده شد.' : 'Package handed over to courier.',
				'note_author'           => $fa ? 'پشتیبانی فروشگاه' : 'Store Support',
				'product_id'            => '512',
				'product_name'          => $fa ? 'کوله پشتی ضدآب مدل آریا' : 'Aria Waterproof Backpack',
				'product_price'         => $fa ? '۲٬۳۵۰٬۰۰۰ تومان' : '$69.00',
				'product_regular_price' => $fa ? '۲٬۶۰۰٬۰۰۰ تومان' : '$79.00',
				'product_sale_price'    => $fa ? '۲٬۳۵۰٬۰۰۰ تومان' : '$69.00',
				'product_categories'    => $fa ? 'کیف و کوله' : 'Bags',
				'product_url'           => home_url( '/product/aria-backpack/' ),
				'sku'                   => 'AR-2026',
				'stock_quantity'        => $fa ? '۲' : '2',
				'stock_status'          => $fa ? 'موجود' : 'In stock',
				'post_id'               => '88',
				'post_title'            => $fa ? 'راهنمای انتخاب بهترین کوله سفر' : 'How to Choose the Best Travel Pack',
				'post_excerpt'          => $fa ? 'در این مقاله مهم‌ترین معیارهای انتخاب کوله سبک و بادوام را بررسی می‌کنیم.' : 'Key factors for choosing a durable lightweight travel backpack.',
				'post_url'              => home_url( '/blog/travel-pack-guide/' ),
				'post_type'             => 'post',
				'author'                => $fa ? 'رضا کریمی' : 'Reza Karimi',
				'post_date'             => $fa ? '۹ دی ۱۴۰۵' : '2026-12-30',
				'user_id'               => '44',
				'user_name'             => $fa ? 'نگار رضایی' : 'Negar Rezaei',
				'user_login'            => 'negar_r',
				'user_email'            => 'negar@example.com',
				'user_role'             => $fa ? 'مشتری' : 'Customer',
				'user_ip'               => '185.120.14.9',
				'form_name'             => $fa ? 'فرم تماس با ما' : 'Contact Us Form',
				'form_fields'           => $fa ? "نام: علی نوری\nموبایل: 09123456789\nپیام: درباره سفارش عمده سؤال داشتم." : "Name: Ali Nouri\nPhone: 09123456789\nMessage: Question about wholesale pricing.",
				'sender_name'           => $fa ? 'علی نوری' : 'Ali Nouri',
				'sender_email'          => 'ali@example.com',
				'sender_phone'          => '09123456789',
			)
		);
	}
}
