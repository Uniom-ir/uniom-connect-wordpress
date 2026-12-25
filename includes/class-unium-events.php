<?php
/**
 * Event dispatch pipeline — the bridge between WP/Woo hooks and the queue.
 *
 * Delivery modes (per event):
 *   off     → nothing.
 *   channel → selected chats (channel/group) only.
 *   private → customer's own messenger only (order context).
 *   both    → channel + private.
 *
 * Customer private delivery uses the billing phone (Uniom resolves +E.164
 * chat ids to the right messenger on the linked account), or the checkout
 * opt-in value when the store requires explicit consent.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Events {

        /**
         * Dispatch one event.
         *
         * @param string $event Event key.
         * @param array  $data  Placeholder data (order_data / post_data / …).
         * @param array  $opts  {
         *   @type string $customer_phone Phone for private delivery (E.164 or local).
         *   @type string $dedupe         Dedupe seed (e.g. order id) to avoid duplicates.
         *   @type array  $chats          Override target chats.
         *   @type string $customer_text  Private template override (rendered separately).
         *   @type string $channel_text   Channel template override.
         * }
         * @return array{queued:int, skipped:bool, customer_queued:int}
         */
        public static function dispatch( $event, $data, $opts = array() ) {
                $config = Uniom_Connect_Settings::get_event( $event );

                if ( empty( $config['enabled'] ) || 'off' === $config['mode'] ) {
                        return array( 'queued' => 0, 'skipped' => true );
                }

                // HPOS/orders API can fire hooks multiple times per request — suppress duplicates.
                if ( isset( $opts['dedupe'] ) && self::recently_dispatched( $event, $opts['dedupe'] ) ) {
                        return array( 'queued' => 0, 'skipped' => true );
                }

                $queued          = 0;
                $customer_queued = 0;
                $extra           = self::send_extras();
                $credential_id   = self::credential_for( $config );
                $dedupe          = isset( $opts['dedupe'] ) ? $opts['dedupe'] : '';

                // Channel / group / private-admin chats.
                if ( in_array( $config['mode'], array( 'channel', 'both' ), true ) ) {
                        $chats = isset( $opts['chats'] ) ? (array) $opts['chats'] : self::target_chats( $event );
                        $text  = isset( $opts['channel_text'] )
                                ? $opts['channel_text']
                                : Uniom_Connect_Templates::render( $config['template'], $data );

                        foreach ( $chats as $chat_id ) {
                                $label = self::chat_label( $chat_id );
                                $row   = Uniom_Connect_Queue::push( $event, $chat_id, $text, $extra, $dedupe, $label, $credential_id );
                                if ( false !== $row ) {
                                        $queued++;
                                } elseif ( '' !== Uniom_Connect_Queue::last_error() ) {
                                        // Producer refused (no key / not connected): surface it in the log
                                        // instead of silently dropping the alert. Dedupe skips leave no error.
                                        self::log_producer_failure( $event, $chat_id, $text, $label, $credential_id );
                                }
                        }
                }

                // Customer private message.
                if ( in_array( $config['mode'], array( 'private', 'both' ), true ) && ! empty( $opts['customer_phone'] ) ) {
                        $phone = Uniom_Connect_Api::normalize_phone( $opts['customer_phone'] );
                        if ( $phone && self::customer_allows_dm( $opts ) ) {
                                // Customer-facing copy: explicit override, else the dedicated customer
                                // template, else the shared template. Never leak the team template
                                // (which carries the admin link) when a customer template exists.
                                $customer_template = isset( $config['customer_template'] ) && '' !== $config['customer_template']
                                        ? $config['customer_template']
                                        : $config['template'];
                                $text = isset( $opts['customer_text'] )
                                        ? $opts['customer_text']
                                        : Uniom_Connect_Templates::render( $customer_template, $data );
                                $label = __( 'Customer private chat', 'uniom-connect' );
                                $row   = Uniom_Connect_Queue::push( $event, $phone, $text, $extra, $dedupe ? $dedupe . ':pv' : '', $label, $credential_id );
                                if ( false !== $row ) {
                                        $queued++;
                                        $customer_queued++;
                                } elseif ( '' !== Uniom_Connect_Queue::last_error() ) {
                                        self::log_producer_failure( $event, $phone, $text, $label, $credential_id );
                                }
                        }
                }

                // Only latch the dedupe window when something was actually queued, so a
                // producer refusal can be retried on the next hook instead of being lost.
                if ( $dedupe && $queued > 0 ) {
                        self::mark_dispatched( $event, $dedupe );
                }

                /**
                 * Fires after an event was dispatched (or suppressed) — useful for
                 * debugging or side effects.
                 *
                 * @param string $event  Event key.
                 * @param int    $queued Messages queued.
                 * @param array  $data   Placeholder data.
                 */
                do_action( 'unium_connect_dispatched', $event, $queued, $data );

                return array(
                        'queued'          => $queued,
                        'skipped'         => 0 === $queued,
                        'customer_queued' => $customer_queued,
                );
        }

        /**
         * Record a producer refusal (account not ready / no key) as a failed log row
         * so the shop owner sees the dropped alert instead of it vanishing silently.
         *
         * @param string $event         Event key.
         * @param string $chat_id       Target chat id or phone.
         * @param string $text          Rendered message.
         * @param string $label         Pretty chat label.
         * @param int    $credential_id Account id.
         */
        private static function log_producer_failure( $event, $chat_id, $text, $label, $credential_id ) {
                $account  = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : array();
                $platform = is_array( $account ) && ! empty( $account['platform'] ) ? (string) $account['platform'] : '';
                $log_id   = Uniom_Connect_Logger::log( $event, $chat_id, $text, 'failed', $label, $credential_id, $platform );
                Uniom_Connect_Logger::mark_failed( $log_id, Uniom_Connect_Queue::last_error() );
        }

        /**
         * Immediate send (queue disabled / test button). Bypasses the queue.
         *
         * @param string $event   Event key (for logging).
         * @param string $chat_id Target.
         * @param string $text    Rendered text.
         * @param array  $extra   sendMessage extras.
         * @param int    $credential_id Account to send from (0 = default).
         * @return int|false Row id (queue-table compatible) or false.
         */
        public static function deliver_now( $event, $chat_id, $text, $extra = array(), $credential_id = 0 ) {
                $credential_id = (int) $credential_id;
                if ( ! $credential_id ) {
                        $credential_id = self::credential_for( $event );
                }
                $account  = $credential_id ? Uniom_Connect_Settings::get_account( $credential_id ) : array();
                $platform = is_array( $account ) && ! empty( $account['platform'] ) ? (string) $account['platform'] : '';
                $api      = $credential_id
                        ? Uniom_Connect_Api::instance()->for_credential( $credential_id )
                        : Uniom_Connect_Api::instance();
                $log_id   = Uniom_Connect_Logger::log( $event, $chat_id, $text, 'queued', self::chat_label( $chat_id ), $credential_id, $platform );
                $result   = $api->send_message( $chat_id, $text, $extra );

                if ( is_wp_error( $result ) ) {
                        Uniom_Connect_Logger::mark_failed( $log_id, $result->get_error_message() );
                        return false;
                }
                $message_id = isset( $result['message_id'] ) ? (int) $result['message_id'] : 0;
                Uniom_Connect_Logger::mark_sent( $log_id, $message_id );

                $sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
                $sent_type = isset( $sent_chat['type'] ) ? (string) $sent_chat['type'] : '';
                if ( Uniom_Connect_Settings::get( 'inbox_enabled', true ) && in_array( $sent_type, array( 'private', 'group', 'supergroup' ), true ) ) {
                        $sent_to = isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $chat_id;
                        Uniom_Connect_Inbox::record_outbound( $sent_to, $text, $message_id, $sent_chat, $credential_id, 0, '', null, 0, null, null, 'notification' );
                }

                return $log_id;
        }

        /**
         * Account that sends one event: the event's own sender when set,
         * otherwise the site's default credential.
         *
         * @param string|array $event Event key or its config array.
         * @return int Credential id (0 only when nothing is connected).
         */
        public static function credential_for( $event ) {
                $config  = is_array( $event ) ? $event : Uniom_Connect_Settings::get_event( (string) $event );
                $account = isset( $config['account'] ) ? (int) $config['account'] : 0;
                if ( $account > 0 ) {
                        return $account;
                }
                return (int) Uniom_Connect_Settings::get_default_credential_id();
        }

        /**
         * Default sendMessage extras from settings.
         *
         * @return array
         */
        public static function send_extras() {
                $extra = array();
                $mode  = Uniom_Connect_Settings::get( 'parse_mode', 'HTML' );
                if ( $mode ) {
                        $extra['parse_mode'] = $mode;
                }
                if ( Uniom_Connect_Settings::get( 'disable_preview', true ) ) {
                        $extra['link_preview_options'] = array( 'is_disabled' => true );
                }
                return $extra;
        }

        /**
         * Target chats for an event: event-specific chats or the global list.
         *
         * @param string $event Event key.
         * @return string[]
         */
        public static function target_chats( $event ) {
                $config = Uniom_Connect_Settings::get_event( $event );
                $chats  = ! empty( $config['chats'] ) ? $config['chats'] : (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
                return array_values( array_unique( array_filter( array_map( 'strval', $chats ) ) ) );
        }

        /**
         * Does the customer allow a DM? (direct = always via phone; optin = consent stored)
         *
         * @param array $opts Dispatch options.
         * @return bool
         */
        public static function customer_allows_dm( $opts ) {
                $mode = Uniom_Connect_Settings::get( 'customer_mode', 'optin' );

                if ( 'off' === $mode ) {
                        return false;
                }
                if ( 'direct' === $mode ) {
                        return true;
                }
                // optin: the checkout checkbox must have been ticked.
                return ! empty( $opts['customer_optin'] );
        }

        /* ---------------------------------------------------------------------
         * Dedupe registry (transient-based, 5-minute window).
         * ------------------------------------------------------------------- */

        /**
         * @param string $event  Event key.
         * @param string $seed   Dedupe seed.
         * @return bool Seen in the last 5 minutes?
         */
        private static function recently_dispatched( $event, $seed ) {
                $key = 'uniom_dedupe_' . md5( $event . '|' . $seed );
                return false !== get_transient( $key );
        }

        /**
         * @param string $event Event key.
         * @param string $seed  Dedupe seed.
         */
        private static function mark_dispatched( $event, $seed ) {
                $key = 'uniom_dedupe_' . md5( $event . '|' . $seed );
                set_transient( $key, 1, 5 * MINUTE_IN_SECONDS );
        }

        /**
         * Pretty label for a chat id (from the cached dialogs index).
         *
         * @param string $chat_id Chat id.
         * @return string
         */
        public static function chat_label( $chat_id ) {
                $index = get_transient( 'unium_connect_chat_index' );
                if ( is_array( $index ) && isset( $index[ (string) $chat_id ] ) ) {
                        return $index[ (string) $chat_id ];
                }
                // Phone-shaped chat ids get a friendly label.
                if ( 0 === strpos( (string) $chat_id, '+' ) ) {
                        return __( 'Customer private chat', 'uniom-connect' );
                }
                return (string) $chat_id;
        }

        /**
         * Cache the dialogs index (id => label) after a wizard/browse call.
         *
         * @param array $dialogs getDialogs result.
         */
        public static function cache_chat_index( $dialogs ) {
                $index = get_transient( 'unium_connect_chat_index' );
                $index = is_array( $index ) ? $index : array();
                foreach ( (array) $dialogs as $d ) {
                        $label = '';
                        if ( ! empty( $d['title'] ) ) {
                                $label = $d['title'];
                        } elseif ( ! empty( $d['first_name'] ) ) {
                                $label = trim( $d['first_name'] . ' ' . ( isset( $d['last_name'] ) ? $d['last_name'] : '' ) );
                        } elseif ( ! empty( $d['username'] ) ) {
                                $label = '@' . $d['username'];
                        }
                        if ( isset( $d['id'] ) && '' !== $label ) {
                                $index[ (string) $d['id'] ] = $label . ' (' . ( isset( $d['type'] ) ? $d['type'] : 'chat' ) . ')';
                        }
                }
                set_transient( 'unium_connect_chat_index', $index, 12 * HOUR_IN_SECONDS );
        }
}
