<?php
/**
 * WooCommerce hooks → events.
 *
 * v2 fixes (from the code review):
 *  - All sends go through the async queue (checkout never blocks on HTTP).
 *  - The idempotency flag is only written AFTER the event is accepted,
 *    so a failed dispatch can be retried on the next order action.
 *  - Checkout-completion transitions no longer double-message the customer
 *    (new-order DM suppresses the invoice DM within the same flow).
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Woo {

        /**
         * Wire hooks.
         */
        public static function init() {
                if ( ! class_exists( 'WooCommerce' ) ) {
                        return;
                }

                // New order — creation paths (classic, blocks, admin, REST).
                add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'order_created' ), 10, 3 );
                add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'order_created_blocks' ) );
                // REST/API orders (e.g. a mobile app) fire none of the checkout/admin
                // hooks above; this one runs after the order is fully built.
                add_action( 'woocommerce_rest_insert_shop_order_object', array( __CLASS__, 'order_created_rest' ), 10, 3 );
                // Creation marker: lets the admin-save hook tell a brand-new order
                // apart from an edit of an existing one (no fake "new order" on edit).
                add_action( 'woocommerce_new_order', array( __CLASS__, 'mark_new_order' ), 10, 1 );
                add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'order_created_admin' ), 10, 2 );

                // Status transitions.
                add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'order_status_changed' ), 10, 4 );

                // Stock.
                add_action( 'woocommerce_low_stock', array( __CLASS__, 'low_stock' ) );
                add_action( 'woocommerce_no_stock', array( __CLASS__, 'out_of_stock' ) );

                // Order notes (staff visibility).
                add_action( 'woocommerce_order_note_added', array( __CLASS__, 'order_note_added' ), 10, 2 );

                // Checkout opt-in field.
                add_action( 'woocommerce_after_order_notes', array( __CLASS__, 'checkout_field' ), 10, 1 );
                add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'store_optin' ), 10, 2 );
                // Block checkout has its own fields API (and stores meta itself).
                add_action( 'woocommerce_init', array( __CLASS__, 'register_block_optin_field' ) );

                // Admin order metabox: quick "send now" for support.
                add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
                add_action( 'woocommerce_process_shop_order_meta', array( __CLASS__, 'save_meta_box' ), 45, 2 );
        }

        /* ---------------------------------------------------------------------
         * New order.
         * ------------------------------------------------------------------- */

        /**
         * @param int   $order_id Order id.
         * @param array $posted   Posted data.
         * @param object $order   Order (WC 3.7+).
         */
        public static function order_created( $order_id, $posted = array(), $order = null ) {
                self::fire_new_order( $order_id );
        }

        /**
         * WooCommerce Blocks checkout.
         *
         * @param WC_Order $order Order.
         */
        public static function order_created_blocks( $order ) {
                if ( $order && $order->get_id() ) {
                        self::fire_new_order( $order->get_id() );
                }
        }

        /**
         * Mark a freshly created order so the admin-save hook can distinguish
         * creation from a later edit. Short-lived; consumed on first admin save.
         *
         * @param int $order_id Order id.
         */
        public static function mark_new_order( $order_id ) {
                if ( $order_id ) {
                        set_transient( 'uniom_new_order_' . (int) $order_id, 1, 5 * MINUTE_IN_SECONDS );
                }
        }

        /**
         * Admin-created orders (manual / phone orders).
         *
         * Only fires when the order was just created (creation marker present);
         * editing an existing order never sends a fake "new order" alert.
         *
         * @param int $order_id Order id (post id in classic, order id in HPOS).
         */
        public static function order_created_admin( $order_id ) {
                $key = 'uniom_new_order_' . (int) $order_id;
                if ( false === get_transient( $key ) ) {
                        return; // Existing order being edited — not a new order.
                }
                delete_transient( $key );
                self::fire_new_order( $order_id );
        }

        /**
         * REST/API-created orders (mobile app, external integration). Runs after
         * the order is fully saved, so totals/items/status are present. Idempotent
         * via fire_new_order's flag + dedupe; checkout/admin paths never hit this.
         *
         * @param WC_Order $order    Order.
         * @param array    $request  REST request.
         * @param bool     $creating True on create, false on update.
         */
        public static function order_created_rest( $order, $request, $creating ) {
                if ( ! $creating || ! ( $order instanceof WC_Order ) ) {
                        return;
                }
                self::fire_new_order( $order->get_id() );
        }

        /**
         * Fire the order_new event once per order.
         *
         * @param int $order_id Order id.
         */
        private static function fire_new_order( $order_id ) {
                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                        return;
                }

                // Idempotency: only proceed when not already sent. The flag is set
                // AFTER dispatch acceptance so failures can retry on later actions.
                if ( $order->get_meta( '_unium_new_order_sent' ) ) {
                        return;
                }

                /**
                 * Allow shops to skip specific order origins (e.g. imports).
                 *
                 * @param bool     $send  Default true.
                 * @param WC_Order $order Order.
                 */
                if ( ! apply_filters( 'unium_connect_send_new_order', true, $order ) ) {
                        return;
                }

                $created_via = $order->get_created_via();
                if ( in_array( $created_via, array( 'import' ), true ) ) {
                        return;
                }

                $optin = self::customer_optin_value( $order );
                $data  = array_merge(
                        Uniom_Connect_Templates::order_data( $order ),
                        Uniom_Connect_Templates::site_data()
                );

                $result = Uniom_Connect_Events::dispatch(
                        'order_new',
                        $data,
                        array(
                                'customer_phone' => $order->get_billing_phone(),
                                'customer_optin' => $optin,
                                'dedupe'         => 'new_' . $order->get_id(),
                        )
                );

                // Only latch when something was actually accepted by the queue.
                // A rejected dispatch (not connected / no targets) stays retryable
                // and is logged as a failure, so it never silently disappears.
                if ( ! empty( $result['queued'] ) ) {
                        $order->update_meta_data( '_unium_new_order_sent', current_time( 'mysql' ) );
                        if ( ! empty( $result['customer_queued'] ) ) {
                                $order->update_meta_data( '_unium_customer_dm_at', time() );
                        }
                        $order->save_meta_data();
                }
        }

        /* ---------------------------------------------------------------------
         * Status changes.
         * ------------------------------------------------------------------- */

        /**
         * @param int      $order_id Order id.
         * @param string   $from     Old status.
         * @param string   $to       New status.
         * @param WC_Order $order    Order.
         */
        public static function order_status_changed( $order_id, $from, $to, $order = null ) {
                if ( ! $order ) {
                        $order = wc_get_order( $order_id );
                }
                if ( ! $order || $from === $to ) {
                        return;
                }

                $data = array_merge(
                        Uniom_Connect_Templates::order_data( $order ),
                        Uniom_Connect_Templates::site_data()
                );

                $config = Uniom_Connect_Settings::get_event( 'order_status' );
                $optin  = self::customer_optin_value( $order );
                $phone  = $order->get_billing_phone();
                $dm_at  = (int) $order->get_meta( '_unium_customer_dm_at' );
                $recent_dm = $dm_at && ( time() - $dm_at ) < 10 * MINUTE_IN_SECONDS;

                /*
                 * Payment receipt on the transition that actually completes payment
                 * (pending/on-hold/failed → processing/completed), not on a later
                 * processing → completed shipping step. Suppressed when the customer
                 * was already DM'd recently; the window lives on the order (not the
                 * request), so redirect-gateway callbacks — a separate request — no
                 * longer double-message the customer.
                 */
                $invoice_sent       = false;
                $payment_completing = in_array( $to, array( 'processing', 'completed' ), true )
                        && ! in_array( $from, array( 'processing', 'completed' ), true );
                if ( $payment_completing && ! $recent_dm ) {
                        $res = Uniom_Connect_Events::dispatch(
                                'customer_invoice',
                                $data,
                                array(
                                        'customer_phone' => $phone,
                                        'customer_optin' => $optin,
                                        'dedupe'         => 'invoice_' . $order->get_id() . '_' . $to,
                                )
                        );
                        if ( ! empty( $res['customer_queued'] ) ) {
                                $invoice_sent = true;
                                $recent_dm    = true;
                                $order->update_meta_data( '_unium_customer_dm_at', time() );
                                $order->save_meta_data();
                        }
                }

                /*
                 * Status event: team leg always; customer leg only for the statuses
                 * the shop selected, and never duplicating the receipt just sent for
                 * this same payment-completing transition.
                 */
                $cust_statuses = isset( $config['customer_statuses'] )
                        ? (array) $config['customer_statuses']
                        : array( 'completed', 'cancelled', 'refunded' );
                $allow_customer = in_array( $to, $cust_statuses, true )
                        && ! ( $invoice_sent && in_array( $to, array( 'processing', 'completed' ), true ) );

                $res = Uniom_Connect_Events::dispatch(
                        'order_status',
                        $data,
                        array(
                                'customer_phone' => $allow_customer ? $phone : '',
                                'customer_optin' => $optin,
                                'dedupe'         => 'status_' . $order->get_id() . '_' . $to,
                        )
                );
                if ( ! empty( $res['customer_queued'] ) ) {
                        $order->update_meta_data( '_unium_customer_dm_at', time() );
                        $order->save_meta_data();
                }
        }

        /* ---------------------------------------------------------------------
         * Stock events.
         * ------------------------------------------------------------------- */

        /**
         * @param WC_Product $product Product.
         */
        public static function low_stock( $product ) {
                if ( ! $product ) {
                        return;
                }
                Uniom_Connect_Events::dispatch(
                        'low_stock',
                        array_merge( Uniom_Connect_Templates::product_data( $product ), Uniom_Connect_Templates::site_data() ),
                        array( 'dedupe' => 'low_' . $product->get_id() . '_' . date_i18n( 'YmdH' ) )
                );
        }

        /**
         * @param WC_Product $product Product.
         */
        public static function out_of_stock( $product ) {
                if ( ! $product ) {
                        return;
                }
                Uniom_Connect_Events::dispatch(
                        'out_of_stock',
                        array_merge( Uniom_Connect_Templates::product_data( $product ), Uniom_Connect_Templates::site_data() ),
                        array( 'dedupe' => 'oos_' . $product->get_id() . '_' . date_i18n( 'YmdH' ) )
                );
        }

        /* ---------------------------------------------------------------------
         * Order notes.
         * ------------------------------------------------------------------- */

        /**
         * @param int      $note_id Note id (WC 4.4+ passes the comment id).
         * @param WC_Order $order   Order object (second arg since WC 4.4).
         */
        public static function order_note_added( $note_id, $order = null ) {
                if ( ! ( $order instanceof WC_Order ) ) {
                        return;
                }

                $comment = get_comment( (int) $note_id );
                if ( ! $comment ) {
                        return;
                }

                // Skip WooCommerce system notes (status changes, emails …) —
                // they duplicate the order_status event. Staff notes always
                // carry the author's account email.
                $author_email = (string) $comment->comment_author_email;
                if ( '' === $author_email || 0 === strpos( $author_email, 'woocommerce@' ) ) {
                        return;
                }

                Uniom_Connect_Events::dispatch(
                        'order_note',
                        array_merge(
                                Uniom_Connect_Templates::order_data( $order ),
                                array(
                                        'note_text'   => (string) $comment->comment_content,
                                        'note_author' => (string) $comment->comment_author,
                                        // The triggering note itself is the real source for {note} on this event.
                                        'note'        => (string) $comment->comment_content,
                                )
                        ),
                        array( 'dedupe' => 'note_' . (int) $note_id )
                );
        }

        /* ---------------------------------------------------------------------
         * Checkout opt-in field.
         * ------------------------------------------------------------------- */

        /**
         * Render the messenger opt-in checkbox at checkout.
         *
         * @param object $checkout Checkout object.
         */
        public static function checkout_field( $checkout ) {
                if ( ! Uniom_Connect_Settings::get( 'checkout_field', true ) ) {
                        return;
                }
                $mode = Uniom_Connect_Settings::get( 'customer_mode', 'optin' );
                if ( 'direct' === $mode || 'off' === $mode ) {
                        return; // No consent needed when the store sends directly, or never.
                }

                $platform = Uniom_Connect_Settings::get( 'checkout_platform' );
                if ( ! $platform ) {
                        $platform = Uniom_Connect_Settings::get( 'credential_platform' );
                }
                $platform_name = $platform ? self::platform_display_name( $platform ) : __( 'messenger', 'uniom-connect' );

                woocommerce_form_field(
                        'uniom_optin',
                        array(
                                'type'     => 'checkbox',
                                'class'    => array( 'form-row-wide' ),
                                /* translators: %s: messenger platform name (e.g. Eitaa). */
                                'label'    => sprintf( __( 'Send my order updates to my %s (via my billing phone number)', 'uniom-connect' ), esc_html( $platform_name ) ),
                                'default'  => apply_filters( 'uniom_connect_checkout_optin_default', false ),
                                'priority' => 120,
                        ),
                        $checkout->get_value( 'uniom_optin' )
                );
        }

        /**
         * Register the same opt-in checkbox for block checkout (Store API).
         */
        public static function register_block_optin_field() {
                static $registered = false;
                if ( $registered || ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
                        return;
                }
                if ( ! Uniom_Connect_Settings::get( 'checkout_field', true ) ) {
                        return;
                }
                if ( 'optin' !== Uniom_Connect_Settings::get( 'customer_mode', 'optin' ) ) {
                        return;
                }

                $registered = true;
                $platform   = Uniom_Connect_Settings::get( 'checkout_platform' );
                if ( ! $platform ) {
                        $platform = Uniom_Connect_Settings::get( 'credential_platform' );
                }
                $platform_name = $platform ? self::platform_display_name( $platform ) : __( 'messenger', 'uniom-connect' );

                try {
                        woocommerce_register_additional_checkout_field(
                                array(
                                        'id'       => 'uniom/optin',
                                        'label'    => sprintf(
                                                /* translators: %s: messenger platform name (e.g. Eitaa). */
                                                __( 'Send my order updates to my %s (via my billing phone number)', 'uniom-connect' ),
                                                $platform_name
                                        ),
                                        'location' => 'contact',
                                        'type'     => 'checkbox',
                                        'required' => false,
                                )
                        );
                } catch ( \Exception $e ) {
                        // Older WooCommerce without the fields API — classic checkout still works.
                        unset( $e );
                }
        }

        /**
         * Persist the opt-in choice on the order.
         *
         * @param WC_Order $order  Order.
         * @param array    $data   Posted data.
         */
        public static function store_optin( $order, $data ) {
                $optin = ! empty( $_POST['uniom_optin'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WC verifies checkout nonce upstream.
                $order->update_meta_data( '_unium_optin', $optin ? 'yes' : 'no' );
        }

        /**
         * Get an order's opt-in value.
         *
         * @param WC_Order $order Order.
         * @return bool
         */
        private static function customer_optin_value( $order ) {
                if ( ! Uniom_Connect_Settings::get( 'checkout_field', true ) ) {
                        return true; // Field hidden → treat all as opted-in (store policy).
                }
                $meta = $order->get_meta( '_unium_optin' );
                if ( '' !== $meta ) {
                        return 'yes' === $meta;
                }
                // Block checkout stores the additional field as '1'/'0'.
                $block = $order->get_meta( '_wc_other/uniom/optin' );
                if ( '' !== $block ) {
                        return '1' === (string) $block;
                }
                // Field shown but no consent recorded: never message.
                return false;
        }

        /**
         * Friendly platform name.
         *
         * @param string $platform Platform slug.
         * @return string
         */
        public static function platform_display_name( $platform ) {
                static $names = array(
                        'eitaa'       => 'ایتا (Eitaa)',
                        'bale'        => 'بله (Bale)',
                        'soroushplus' => 'سروش‌پلاس (Soroush Plus)',
                        'telegram'    => 'تلگرام (Telegram)',
                        'rubika'      => 'روبیکا (Rubika)',
                        'whatsapp'    => 'واتساپ (WhatsApp)',
                        'instagram'   => 'اینستاگرام (Instagram)',
                        'basalam'     => 'باسلام (Basalam)',
                );
                return isset( $names[ $platform ] ) ? $names[ $platform ] : ucfirst( (string) $platform );
        }

        /**
         * Do we carry a curated, localized name for this platform slug?
         *
         * Used to decide whether the API's raw platform_display_name
         * (e.g. "بله-حساب") should be shown or our own localized label.
         *
         * @param string $platform Platform slug.
         * @return bool
         */
        public static function platform_known( $platform ) {
                static $names = array(
                        'eitaa', 'bale', 'soroushplus', 'telegram', 'rubika',
                        'whatsapp', 'instagram', 'basalam',
                );
                return in_array( (string) $platform, $names, true );
        }

        /* ---------------------------------------------------------------------
         * Order metabox (admin manual send).
         * ------------------------------------------------------------------- */

        /**
         * Register the "Resend via Uniom" metabox.
         */
        public static function add_meta_box() {
                if ( ! Uniom_Connect_Settings::is_connected() ) {
                        return;
                }
                add_meta_box(
                        'uniom-connect-order',
                        __( 'Uniom Connect', 'uniom-connect' ),
                        array( __CLASS__, 'render_meta_box' ),
                        'shop_order',
                        'side',
                        'high'
                );
                // HPOS screen.
                if ( class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' )
                        && wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled() ) {
                        add_meta_box(
                                'uniom-connect-order',
                                __( 'Uniom Connect', 'uniom-connect' ),
                                array( __CLASS__, 'render_meta_box' ),
                                wc_get_page_screen_id( 'shop-order' ),
                                'side',
                                'high'
                        );
                }
        }

        /**
         * Metabox markup.
         *
         * @param WP_Post|WC_Order $post_or_order Post or order.
         */
        public static function render_meta_box( $post_or_order ) {
                $order = ( $post_or_order instanceof WP_Post ) ? wc_get_order( $post_or_order->ID ) : $post_or_order;
                if ( ! $order ) {
                        return;
                }

                $phone = Uniom_Connect_Api::normalize_phone( $order->get_billing_phone() );
                wp_nonce_field( 'uniom_connect_resend', 'uniom_connect_resend_nonce' );
                ?>
                <p>
                        <label>
                                <input type="checkbox" name="uniom_resend_channel" checked="checked">
                                <?php esc_html_e( 'Send order summary to team chats', 'uniom-connect' ); ?>
                        </label>
                </p>
                <?php if ( $phone ) : ?>
                <p>
                        <label>
                                <input type="checkbox" name="uniom_resend_customer" checked="checked">
                                <?php esc_html_e( 'Send receipt to customer', 'uniom-connect' ); ?> <code><?php echo esc_html( Uniom_Connect_Api::short_phone( $phone ) ); ?></code>
                        </label>
                </p>
                <?php endif; ?>
                <p>
                        <button type="submit" class="button button-secondary" name="uniom_resend_submit" value="1">
                                <?php esc_html_e( 'Send now via Uniom', 'uniom-connect' ); ?>
                        </button>
                </p>
                <?php
        }

        /**
         * Handle the metabox submit.
         *
         * @param int $order_id Order id.
         */
        public static function save_meta_box( $order_id ) {
                if ( empty( $_POST['uniom_resend_submit'] ) ) {
                        return;
                }
                if ( ! isset( $_POST['uniom_connect_resend_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['uniom_connect_resend_nonce'] ) ), 'uniom_connect_resend' ) ) {
                        return;
                }
                if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
                        return;
                }

                $order = wc_get_order( $order_id );
                if ( ! $order ) {
                        return;
                }

                $data = array_merge(
                        Uniom_Connect_Templates::order_data( $order ),
                        Uniom_Connect_Templates::site_data()
                );

                if ( ! empty( $_POST['uniom_resend_channel'] ) ) {
                        Uniom_Connect_Events::dispatch(
                                'order_status',
                                $data,
                                array(
                                        'chats'    => (array) Uniom_Connect_Settings::get( 'admin_chats', array() ),
                                        'dedupe'   => 'manual_' . $order->get_id() . '_' . time(),
                                )
                        );
                }
                if ( ! empty( $_POST['uniom_resend_customer'] ) ) {
                        Uniom_Connect_Events::dispatch(
                                'customer_invoice',
                                $data,
                                array(
                                        'customer_phone' => $order->get_billing_phone(),
                                        'customer_optin' => true,
                                        'dedupe'         => 'manual_pv_' . $order->get_id() . '_' . time(),
                                )
                        );
                }
        }
}
