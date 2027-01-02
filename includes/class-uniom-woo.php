<?php
/**
 * WooCommerce integration: HPOS-safe orders, per-status template overrides,
 * classic & Block Checkout opt-in, separate customer/staff notes, tracking
 * codes + carrier metabox with instant AJAX send, product price/stock edit
 * sync, back-in-stock alerts, and all 14 localized platform names.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Woo {

	/**
	 * Wire WooCommerce hooks.
	 */
	public static function init() {
		// Platform helper works even when WooCommerce is inactive.
		add_action( 'show_user_profile', array( __CLASS__, 'user_optout_field' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'user_optout_field' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_user_optout_field' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_user_optout_field' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// New order paths (classic, block checkout, REST, admin creation).
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_created' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_created_blocks' ) );
		add_action( 'woocommerce_new_order', array( __CLASS__, 'order_created_new' ), 10, 2 );

		// Status transitions (with per-status overrides).
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 10, 4 );

		// Customer notes vs private staff notes.
		add_action( 'woocommerce_new_customer_note', array( __CLASS__, 'customer_note_added' ), 10, 1 );
		add_action( 'woocommerce_order_note_added', array( __CLASS__, 'order_note_added' ), 10, 2 );

		// Stock & product price updates.
		add_action( 'woocommerce_low_stock', array( __CLASS__, 'low_stock' ) );
		add_action( 'woocommerce_no_stock', array( __CLASS__, 'out_of_stock' ) );
		add_action( 'woocommerce_product_set_stock_status', array( __CLASS__, 'stock_status_changed' ), 10, 3 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'product_updated' ), 10, 2 );

		// Classic checkout opt-in checkbox.
		add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'checkout_field' ), 10, 1 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'store_optin' ), 10, 2 );

		// Block Checkout opt-in field (WooCommerce 8.9+).
		add_action( 'woocommerce_init', array( __CLASS__, 'register_block_checkout_field' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'store_block_optin' ), 10, 2 );

		// Admin order metabox (tracking code + instant manual send via AJAX).
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_tracking_meta' ), 45, 2 );
		add_action( 'wp_ajax_uniom_order_send', array( __CLASS__, 'ajax_order_send' ) );
	}

	/* ---------------------------------------------------------------------
	 * New order.
	 * ------------------------------------------------------------------- */

	public static function order_created( $order_id, $posted = array(), $order = null ) {
		self::fire_new_order( $order_id );
	}

	public static function order_created_blocks( $order ) {
		if ( $order && $order->get_id() ) {
			self::fire_new_order( $order->get_id() );
		}
	}

	public static function order_created_new( $order_id, $order = null ) {
		// Defer slightly when created via checkout (store_optin runs after create_order).
		if ( did_action( 'woocommerce_checkout_order_processed' ) || did_action( 'woocommerce_store_api_checkout_order_processed' ) ) {
			return;
		}
		// Only trigger for orders that already have a billing phone or line items (admin/REST).
		$o = $order ? $order : wc_get_order( $order_id );
		if ( $o && ( $o->get_item_count() > 0 || '' !== (string) $o->get_billing_phone() ) ) {
			self::fire_new_order( $order_id );
		}
	}

	private static function fire_new_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( $order->get_meta( '_uniom_new_order_sent' ) || $order->get_meta( '_unium_new_order_sent' ) ) {
			return;
		}
		if ( 'import' === $order->get_created_via() ) {
			return;
		}

		$send = apply_filters( 'uniom_connect_send_new_order', true, $order );
		if ( has_filter( 'unium_connect_send_new_order' ) ) {
			$send = apply_filters( 'unium_connect_send_new_order', $send, $order );
		}
		if ( ! $send ) {
			return;
		}

		$res = Uniom_Connect_Events::dispatch(
			'order_new',
			Uniom_Connect_Templates::order_data( $order ),
			array(
				'customer_phone'   => $order->get_billing_phone(),
				'customer_optin'   => self::customer_optin_value( $order ),
				'customer_user_id' => $order->get_user_id(),
				'dedupe'           => 'order_new_' . $order->get_id(),
			)
		);

		if ( ! empty( $res['queued'] ) ) {
			$order->update_meta_data( '_uniom_new_order_sent', 1 );
			$order->save_meta_data();
		}
	}

	/* ---------------------------------------------------------------------
	 * Order status transitions & payment receipt.
	 * ------------------------------------------------------------------- */

	public static function order_status_changed( $order_id, $old_status, $new_status, $order = null ) {
		$order = $order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$data      = Uniom_Connect_Templates::order_data( $order );
		$overrides = (array) Uniom_Connect_Settings::get( 'order_status_overrides', array() );
		$ov        = isset( $overrides[ $new_status ] ) && is_array( $overrides[ $new_status ] ) ? $overrides[ $new_status ] : array();

		$opts = array(
			'customer_phone'   => $order->get_billing_phone(),
			'customer_optin'   => self::customer_optin_value( $order ),
			'customer_user_id' => $order->get_user_id(),
			'dedupe'           => 'order_st_' . $order->get_id() . '_' . $new_status,
		);

		if ( ! empty( $ov ) ) {
			if ( empty( $ov['enabled'] ) && 'off' === ( $ov['mode'] ?? '' ) ) {
				return;
			}
			if ( ! empty( $ov['mode'] ) && 'default' !== $ov['mode'] ) {
				$opts['override_mode'] = (string) $ov['mode'];
			}
			if ( ! empty( $ov['template_team'] ) ) {
				$opts['override_team_template'] = (string) $ov['template_team'];
			}
			if ( ! empty( $ov['template_customer'] ) ) {
				$opts['override_customer_template'] = (string) $ov['template_customer'];
			}
		}

		Uniom_Connect_Events::dispatch( 'order_status', $data, $opts );

		// Send payment receipt when moving to processing/completed (unless order_new just sent DM this request).
		if ( in_array( $new_status, array( 'processing', 'completed' ), true ) && in_array( $old_status, array( 'pending', 'on-hold', 'failed' ), true ) ) {
			$just_ordered = (bool) get_transient( 'uniom_dedupe_' . md5( 'order_new|order_new_' . $order->get_id() ) );
			if ( ! $just_ordered ) {
				Uniom_Connect_Events::dispatch(
					'customer_invoice',
					$data,
					array(
						'customer_phone'   => $order->get_billing_phone(),
						'customer_optin'   => self::customer_optin_value( $order ),
						'customer_user_id' => $order->get_user_id(),
						'dedupe'           => 'order_inv_' . $order->get_id(),
					)
				);
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Order notes (separate customer note vs private staff note).
	 * ------------------------------------------------------------------- */

	public static function customer_note_added( $args ) {
		if ( ! is_array( $args ) || empty( $args['order_id'] ) ) {
			return;
		}
		$order = wc_get_order( (int) $args['order_id'] );
		if ( ! $order ) {
			return;
		}
		$note_text = isset( $args['customer_note'] ) ? wp_strip_all_tags( (string) $args['customer_note'] ) : '';
		if ( '' === $note_text ) {
			return;
		}
		$data = array_merge(
			Uniom_Connect_Templates::order_data( $order ),
			array(
				'note_text'   => $note_text,
				'note_author' => wp_get_current_user()->display_name ? wp_get_current_user()->display_name : __( 'Store team', 'uniom-connect' ),
			)
		);
		Uniom_Connect_Events::dispatch(
			'order_note_customer',
			$data,
			array(
				'customer_phone'   => $order->get_billing_phone(),
				'customer_optin'   => self::customer_optin_value( $order ),
				'customer_user_id' => $order->get_user_id(),
				'dedupe'           => 'note_c_' . $order->get_id() . '_' . md5( $note_text ),
			)
		);
	}

	public static function order_note_added( $comment_id, $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$is_customer_note = (bool) get_comment_meta( $comment_id, 'is_customer_note', true );
		if ( $is_customer_note ) {
			return; // Handled by customer_note_added().
		}
		$comment = get_comment( $comment_id );
		if ( ! $comment || '' === trim( $comment->comment_content ) ) {
			return;
		}
		$data = array_merge(
			Uniom_Connect_Templates::order_data( $order ),
			array(
				'note_text'   => wp_strip_all_tags( $comment->comment_content ),
				'note_author' => $comment->comment_author ? $comment->comment_author : __( 'System', 'uniom-connect' ),
			)
		);
		Uniom_Connect_Events::dispatch(
			'order_note_admin',
			$data,
			array( 'dedupe' => 'note_a_' . $comment_id )
		);
	}

	/* ---------------------------------------------------------------------
	 * Stock & Product price edit sync.
	 * ------------------------------------------------------------------- */

	public static function low_stock( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		Uniom_Connect_Events::dispatch(
			'low_stock',
			Uniom_Connect_Templates::product_data( $product ),
			array( 'dedupe' => 'low_' . $product->get_id() . '_' . $product->get_stock_quantity() )
		);
	}

	public static function out_of_stock( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
			return;
		}
		Uniom_Connect_Events::dispatch(
			'out_of_stock',
			Uniom_Connect_Templates::product_data( $product ),
			array( 'dedupe' => 'oos_' . $product->get_id() )
		);
	}

	public static function stock_status_changed( $product_id, $stock_status, $product = null ) {
		if ( 'instock' !== $stock_status ) {
			return;
		}
		$prev = get_post_meta( $product_id, '_uniom_last_stock_status', true );
		update_post_meta( $product_id, '_uniom_last_stock_status', $stock_status );
		if ( 'outofstock' !== $prev ) {
			return;
		}
		$prod = $product ? $product : wc_get_product( $product_id );
		if ( ! $prod ) {
			return;
		}
		$img_id  = $prod->get_image_id();
		$img_url = $img_id ? (string) wp_get_attachment_image_url( $img_id, 'large' ) : '';
		Uniom_Connect_Events::dispatch(
			'product_back_in_stock',
			Uniom_Connect_Templates::product_data( $prod ),
			array(
				'dedupe'        => 'bis_' . $product_id . '_' . gmdate( 'Ymd' ),
				'photo_url'     => $img_url,
				'attachment_id' => (int) $img_id,
				'post_id'       => $product_id,
			)
		);
	}

	/**
	 * Sync channel post when a product's price or stock changes (WooCommerce stores
	 * price in postmeta, which WP's post_updated hook does not detect!).
	 *
	 * @param int        $product_id Product ID.
	 * @param WC_Product $product    Product object.
	 */
	public static function product_updated( $product_id, $product = null ) {
		$product = $product ? $product : wc_get_product( $product_id );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return;
		}
		update_post_meta( $product_id, '_uniom_last_stock_status', $product->get_stock_status() );

		$config = Uniom_Connect_Settings::get_event( 'product_published' );
		if ( empty( $config['enabled'] ) || empty( $config['sync_edits'] ) || 'off' === $config['mode'] ) {
			return;
		}

		$map = get_post_meta( $product_id, '_uniom_connect_channel_messages', true );
		if ( ! is_array( $map ) || empty( $map ) ) {
			return;
		}

		$data      = Uniom_Connect_Templates::product_data( $product );
		$signature = md5( $data['product_name'] . '|' . $data['product_price'] . '|' . $data['stock_status'] );
		$last_sig  = (string) get_post_meta( $product_id, '_uniom_last_sync_sig', true );
		if ( $last_sig === $signature ) {
			return;
		}
		update_post_meta( $product_id, '_uniom_last_sync_sig', $signature );

		Uniom_Connect_Content::queue_sync_edit( $product_id, 'product_published', $data, $map, $config );
	}

	/* ---------------------------------------------------------------------
	 * Checkout Opt-in (Classic + WooCommerce Block Checkout) & User Opt-out.
	 * ------------------------------------------------------------------- */

	public static function checkout_field( $checkout ) {
		if ( 'optin' !== Uniom_Connect_Settings::get( 'customer_mode', 'optin' ) || ! Uniom_Connect_Settings::get( 'checkout_field', true ) ) {
			return;
		}
		$default = (bool) apply_filters( 'uniom_connect_checkout_optin_default', true );
		$label   = (string) Uniom_Connect_Settings::get( 'checkout_field_label', '' );
		if ( '' === $label ) {
			$platform = self::platform_display_name( (string) Uniom_Connect_Settings::get( 'credential_platform', '' ) );
			/* translators: %s: messenger platform name */
			$label = sprintf( __( 'Send order updates to my %s', 'uniom-connect' ), $platform ? $platform : __( 'messenger', 'uniom-connect' ) );
		}
		woocommerce_form_field(
			'uniom_optin',
			array(
				'type'  => 'checkbox',
				'class' => array( 'form-row-wide', 'uniom-checkout-optin' ),
				'label' => $label,
			),
			$default ? 1 : 0
		);
	}

	public static function store_optin( $order, $data ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce validates checkout nonce before firing this hook.
		$val = ! empty( $_POST['uniom_optin'] ) ? '1' : '0';
		$order->update_meta_data( '_uniom_optin', $val );
	}

	public static function register_block_checkout_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		if ( 'optin' !== Uniom_Connect_Settings::get( 'customer_mode', 'optin' ) || ! Uniom_Connect_Settings::get( 'checkout_field', true ) ) {
			return;
		}
		$label = (string) Uniom_Connect_Settings::get( 'checkout_field_label', __( 'Send order updates to my messenger', 'uniom-connect' ) );
		woocommerce_register_additional_checkout_field(
			array(
				'id'            => 'uniom-connect/optin',
				'label'         => $label,
				'location'      => 'contact',
				'type'          => 'checkbox',
				'required'      => false,
				'show_in_order' => true,
			)
		);
	}

	public static function store_block_optin( $order, $request ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) || ! $request ) {
			return;
		}
		$val = null;
		if ( method_exists( $request, 'get_param' ) ) {
			$ext = $request->get_param( 'additional_fields' );
			if ( is_array( $ext ) && array_key_exists( 'uniom-connect/optin', $ext ) ) {
				$val = ! empty( $ext['uniom-connect/optin'] ) ? '1' : '0';
			}
		}
		if ( null !== $val ) {
			$order->update_meta_data( '_uniom_optin', $val );
		}
	}

	/**
	 * Explicit opt-in check: only '1' is true in opt-in mode.
	 * (Empty / unchecked NEVER silently messages customers without consent.)
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function customer_optin_value( $order ) {
		$val = (string) $order->get_meta( '_uniom_optin' );
		if ( '' === $val ) {
			$val = (string) $order->get_meta( '_unium_optin' );
		}
		return '1' === $val;
	}

	public static function user_optout_field( $user ) {
		$opt_out = (bool) get_user_meta( $user->ID, '_uniom_user_opt_out', true );
		?>
		<h2><?php esc_html_e( 'Uniom Connect Notifications', 'uniom-connect' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Messenger notifications', 'uniom-connect' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="uniom_user_opt_out" value="1" <?php checked( $opt_out ); ?> />
						<?php esc_html_e( 'Do not send automated order or status messages to this user', 'uniom-connect' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php
	}

	public static function save_user_optout_field( $user_id ) {
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress verifies profile nonce before calling this hook.
		if ( ! empty( $_POST['uniom_user_opt_out'] ) ) {
			update_user_meta( $user_id, '_uniom_user_opt_out', '1' );
		} else {
			delete_user_meta( $user_id, '_uniom_user_opt_out' );
		}
	}

	/* ---------------------------------------------------------------------
	 * Order Edit Metabox (HPOS + Classic): Tracking Code & Instant Send.
	 * ------------------------------------------------------------------- */

	public static function add_meta_box() {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box(
				'uniom-connect-order-box',
				__( 'Uniom Connect', 'uniom-connect' ),
				array( __CLASS__, 'render_meta_box' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	public static function render_meta_box( $post_or_order ) {
		$order = is_a( $post_or_order, 'WC_Order' ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$tracking  = Uniom_Connect_Templates::order_tracking( $order );
		$raw_prov  = (string) $order->get_meta( '_uniom_tracking_provider' );
		$carriers  = array(
			''        => __( 'Select carrier', 'uniom-connect' ),
			'post'    => __( 'Iran Post', 'uniom-connect' ),
			'tipax'   => __( 'Tipax', 'uniom-connect' ),
			'chapar'  => __( 'Chapar', 'uniom-connect' ),
			'mahex'   => __( 'Mahex', 'uniom-connect' ),
			'courier' => __( 'Courier', 'uniom-connect' ),
		);
		wp_nonce_field( 'uniom_order_meta', 'uniom_order_meta_nonce' );
		?>
		<div class="uniom-order-box">
			<p style="margin:0 0 8px;">
				<label for="uniom-tracking-provider"><strong><?php esc_html_e( 'Shipping carrier', 'uniom-connect' ); ?></strong></label>
				<select id="uniom-tracking-provider" name="uniom_tracking_provider" style="width:100%;margin-top:4px;">
					<?php foreach ( $carriers as $slug => $lbl ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $raw_prov, $slug ); ?>><?php echo esc_html( $lbl ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p style="margin:0 0 10px;">
				<label for="uniom-tracking-code"><strong><?php esc_html_e( 'Tracking code', 'uniom-connect' ); ?></strong></label>
				<input type="text" id="uniom-tracking-code" name="uniom_tracking_code" dir="ltr" value="<?php echo esc_attr( $tracking['code'] ); ?>" placeholder="24891042000187456" style="width:100%;margin-top:4px;" />
			</p>
			<hr style="margin:10px 0;" />
			<p style="margin:0 0 6px;">
				<label for="uniom-order-tpl"><strong><?php esc_html_e( 'Quick send', 'uniom-connect' ); ?></strong></label>
				<select id="uniom-order-tpl" style="width:100%;margin-top:4px;">
					<option value="status"><?php esc_html_e( 'Order status & tracking code', 'uniom-connect' ); ?></option>
					<option value="receipt"><?php esc_html_e( 'Payment receipt', 'uniom-connect' ); ?></option>
					<option value="summary"><?php esc_html_e( 'Order summary (team)', 'uniom-connect' ); ?></option>
					<option value="custom"><?php esc_html_e( 'Custom message', 'uniom-connect' ); ?></option>
				</select>
			</p>
			<p style="margin:0 0 8px;">
				<select id="uniom-order-target" style="width:100%;">
					<option value="customer"><?php esc_html_e( 'Customer private chat', 'uniom-connect' ); ?></option>
					<option value="team"><?php esc_html_e( 'Team chats', 'uniom-connect' ); ?></option>
					<option value="both"><?php esc_html_e( 'Both', 'uniom-connect' ); ?></option>
				</select>
			</p>
			<p id="uniom-order-custom-wrap" style="margin:0 0 8px;display:none;">
				<textarea id="uniom-order-custom-text" rows="3" style="width:100%;" placeholder="<?php esc_attr_e( 'Write a message…', 'uniom-connect' ); ?>"></textarea>
			</p>
			<p style="margin:0;">
				<button type="button" class="button button-primary" id="uniom-order-send-btn" style="width:100%;" data-order-id="<?php echo esc_attr( $order->get_id() ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'uniom_admin' ) ); ?>">
					<?php esc_html_e( 'Send via Uniom', 'uniom-connect' ); ?>
				</button>
			</p>
			<div id="uniom-order-send-result" style="margin-top:8px;font-size:12px;"></div>
		</div>
		<script>
		(function(){
			var tpl = document.getElementById('uniom-order-tpl');
			var wrap = document.getElementById('uniom-order-custom-wrap');
			var btn = document.getElementById('uniom-order-send-btn');
			var out = document.getElementById('uniom-order-send-result');
			if (!tpl || !btn) return;
			tpl.addEventListener('change', function(){ wrap.style.display = tpl.value === 'custom' ? 'block' : 'none'; });
			btn.addEventListener('click', function(){
				btn.disabled = true;
				out.textContent = <?php echo wp_json_encode( __( 'Sending…', 'uniom-connect' ) ); ?>;
				out.style.color = '#646970';
				var body = new URLSearchParams();
				body.append('action', 'uniom_order_send');
				body.append('nonce', btn.dataset.nonce);
				body.append('order_id', btn.dataset.orderId);
				body.append('template', tpl.value);
				body.append('target', document.getElementById('uniom-order-target').value);
				body.append('tracking_code', document.getElementById('uniom-tracking-code').value);
				body.append('tracking_provider', document.getElementById('uniom-tracking-provider').value);
				body.append('custom_text', document.getElementById('uniom-order-custom-text').value);
				fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
					.then(function(r){ return r.json(); })
					.then(function(res){
						if (res && res.success) {
							out.textContent = res.data.message;
							out.style.color = '#00a32a';
						} else {
							out.textContent = (res && res.data && res.data.message) ? res.data.message : <?php echo wp_json_encode( __( 'Send failed.', 'uniom-connect' ) ); ?>;
							out.style.color = '#d63638';
						}
					})
					.catch(function(){
						out.textContent = <?php echo wp_json_encode( __( 'Request failed.', 'uniom-connect' ) ); ?>;
						out.style.color = '#d63638';
					})
					.finally(function(){ btn.disabled = false; });
			});
		})();
		</script>
		<?php
	}

	public static function save_tracking_meta( $order_id, $post_or_order = null ) {
		if ( ! isset( $_POST['uniom_order_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['uniom_order_meta_nonce'] ) ), 'uniom_order_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( isset( $_POST['uniom_tracking_code'] ) ) {
			$order->update_meta_data( '_uniom_tracking_code', sanitize_text_field( wp_unslash( $_POST['uniom_tracking_code'] ) ) );
		}
		if ( isset( $_POST['uniom_tracking_provider'] ) ) {
			$order->update_meta_data( '_uniom_tracking_provider', sanitize_key( wp_unslash( $_POST['uniom_tracking_provider'] ) ) );
		}
		$order->save_meta_data();
	}

	public static function ajax_order_send() {
		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$order_id = isset( $_POST['order_id'] ) ? (int) $_POST['order_id'] : 0;
		$order    = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'uniom-connect' ) ) );
		}

		// Save latest tracking inputs immediately before rendering.
		if ( isset( $_POST['tracking_code'] ) ) {
			$order->update_meta_data( '_uniom_tracking_code', sanitize_text_field( wp_unslash( $_POST['tracking_code'] ) ) );
		}
		if ( isset( $_POST['tracking_provider'] ) ) {
			$order->update_meta_data( '_uniom_tracking_provider', sanitize_key( wp_unslash( $_POST['tracking_provider'] ) ) );
		}
		$order->save_meta_data();

		$tpl_key = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : 'status';
		$target  = isset( $_POST['target'] ) ? sanitize_key( wp_unslash( $_POST['target'] ) ) : 'customer';
		$custom  = isset( $_POST['custom_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['custom_text'] ) ) : '';

		$data = Uniom_Connect_Templates::order_data( $order );
		$mode = ( 'team' === $target ) ? 'channel' : ( 'both' === $target ? 'both' : 'private' );

		$event_map = array(
			'status'  => 'order_status',
			'receipt' => 'customer_invoice',
			'summary' => 'order_new',
			'custom'  => 'order_status',
		);
		$event = isset( $event_map[ $tpl_key ] ) ? $event_map[ $tpl_key ] : 'order_status';

		$opts = array(
			'force_enabled'    => true,
			'override_mode'    => $mode,
			'customer_phone'   => $order->get_billing_phone(),
			'customer_optin'   => true, // Explicit admin action.
			'customer_user_id' => 0,
		);
		if ( 'custom' === $tpl_key ) {
			if ( '' === $custom ) {
				wp_send_json_error( array( 'message' => __( 'Enter a message first.', 'uniom-connect' ) ) );
			}
			$opts['override_team_template']     = $custom;
			$opts['override_customer_template'] = $custom;
		}

		$res = Uniom_Connect_Events::dispatch( $event, $data, $opts );
		if ( $res['queued'] > 0 ) {
			/* translators: %d: message count */
			wp_send_json_success( array( 'message' => sprintf( __( 'Queued %d message(s) for delivery.', 'uniom-connect' ), $res['queued'] ) ) );
		}
		wp_send_json_error( array( 'message' => __( 'No target chat or valid billing phone number found.', 'uniom-connect' ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Platform registry & localized names (all 14 Uniom platforms).
	 * ------------------------------------------------------------------- */

	/**
	 * Canonical localized platform name (no hardcoded bilingual labels!).
	 *
	 * @param string $platform Platform slug.
	 * @return string
	 */
	public static function platform_display_name( $platform ) {
		$key = self::canonical_platform( $platform );
		$map = array(
			'eitaa'           => __( 'Eitaa', 'uniom-connect' ),
			'bale'            => __( 'Bale', 'uniom-connect' ),
			'soroushplus'     => __( 'Soroush+', 'uniom-connect' ),
			'rubika'          => __( 'Rubika', 'uniom-connect' ),
			'telegram'        => __( 'Telegram', 'uniom-connect' ),
			'whatsapp'        => __( 'WhatsApp', 'uniom-connect' ),
			'instagram'       => __( 'Instagram', 'uniom-connect' ),
			'basalam'         => __( 'Basalam', 'uniom-connect' ),
			'virasty'         => __( 'Virasty', 'uniom-connect' ),
			'telegram_bot'    => __( 'Telegram Bot', 'uniom-connect' ),
			'bale_bot'        => __( 'Bale Bot', 'uniom-connect' ),
			'rubika_bot'      => __( 'Rubika Bot', 'uniom-connect' ),
			'soroushplus_bot' => __( 'Soroush+ Bot', 'uniom-connect' ),
			'basalam_bot'     => __( 'Basalam Bot', 'uniom-connect' ),
		);
		return isset( $map[ $key ] ) ? $map[ $key ] : ucfirst( str_replace( '_', ' ', (string) $platform ) );
	}

	/**
	 * Normalize alternate platform spellings used by Uniom backend/dashboard.
	 *
	 * @param string $raw Raw platform string.
	 * @return string
	 */
	public static function canonical_platform( $raw ) {
		$s = strtolower( trim( (string) $raw ) );
		$s = str_replace( array( '-', ' ', '+' ), array( '_', '', 'plus' ), $s );
		$aliases = array(
			'splus'            => 'soroushplus',
			'soroush_plus'     => 'soroushplus',
			'soroush'          => 'soroushplus',
			'splus_bot'        => 'soroushplus_bot',
			'soroush_plus_bot' => 'soroushplus_bot',
			'tg'               => 'telegram',
			'wa'               => 'whatsapp',
			'ig'               => 'instagram',
			'eita'             => 'eitaa',
		);
		return isset( $aliases[ $s ] ) ? $aliases[ $s ] : $s;
	}

	/**
	 * Known platform icon file basename (for assets/icons/).
	 *
	 * @param string $platform Platform slug.
	 * @return string Base slug or ''.
	 */
	public static function platform_icon_slug( $platform ) {
		$key  = self::canonical_platform( $platform );
		$base = preg_replace( '/_bot$/', '', $key );
		$known = array( 'eitaa', 'bale', 'soroushplus', 'rubika', 'telegram', 'whatsapp', 'instagram', 'basalam', 'virasty' );
		return in_array( $base, $known, true ) ? $base : '';
	}
}
