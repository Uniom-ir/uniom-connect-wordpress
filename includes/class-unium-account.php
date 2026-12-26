<?php
/**
 * Uniom account-level API client.
 *
 * Talks to the Uniom platform API (https://api.uniom.ir) — NOT the bot API.
 * Covers: phone/OTP login, Personal Access Tokens (PAT), linked platform
 * accounts (Eitaa, Bale, Soroush Plus, Telegram, Rubika, WhatsApp …),
 * API keys, usage/billing/wallet data and platform logs.
 *
 * Auth models, in the order the setup wizard uses them:
 *  1. JWT access token (from phone+OTP login) — short-lived, cookie or bearer.
 *  2. PAT (`pat_…`) — long-lived, `Authorization: apikey <PAT>` header.
 *
 * All state (JWT/PAT/keys) is persisted by Uniom_Connect_Settings; this
 * class is stateless and receives credentials per call.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Account {

        /** @var string|null */
        private $last_error = null;

        /** @var int|null */
        private $last_response_code = null;

        /** @var array */
        private $extra_headers = array();

        /**
         * Singleton.
         *
         * @var Uniom_Connect_Account
         */
        private static $instance = null;

        public static function instance() {
                if ( null === self::$instance ) {
                        self::$instance = new self();
                }
                return self::$instance;
        }

        /**
         * Default API base. Filterable for self-hosted/proxy setups.
         *
         * Re-validates the host on every request (SSRF guard — see
         * Uniom_Connect_Api::base_url()).
         *
         * @return string
         */
        public function base_url() {
                $base = Uniom_Connect_Settings::get( 'api_base' );
                if ( ! $base ) {
                        $base = 'https://api.uniom.ir';
                }
                $base   = untrailingslashit( apply_filters( 'uniom_connect_api_base', $base ) );
                $scheme = strtolower( (string) wp_parse_url( $base, PHP_URL_SCHEME ) );
                $host   = (string) wp_parse_url( $base, PHP_URL_HOST );
                $scheme_ok = ( 'https' === $scheme ) || ( 'http' === $scheme && Uniom_Connect_Settings::is_loopback_api_host( $host ) );
                if ( ! $scheme_ok || ! Uniom_Connect_Settings::is_safe_api_host( $host ) ) {
                        $base = 'https://api.uniom.ir';
                }
                return $base;
        }

        /**
         * Last error message (already safe for display).
         *
         * @return string|null
         */
        public function last_error() {
                return $this->last_error;
        }

        /* ---------------------------------------------------------------------
         * Low-level request helper.
         * ------------------------------------------------------------------- */

        /**
         * Perform a request against the account API.
         *
         * @param string $method HTTP method.
         * @param string $path   Path beginning with /.
         * @param array  $args   {
         *     @type string $jwt   Bearer JWT (login session).
         *     @type string $pat   PAT token (apikey auth).
         *     @type array  $body  JSON body.
         *     @type array  $query Query params.
         *     @type string $csrf  CSRF token (required for mutations with JWT cookie auth).
         *     @type int    $timeout Seconds. Default 20.
         * }
         * @return array|WP_Error Decoded JSON body or WP_Error.
         */
        public function request( $method, $path, $args = array() ) {
                $this->last_error       = null;
                $this->last_response_code = null;

                $defaults = array(
                        'jwt'     => '',
                        'pat'     => '',
                        'body'    => null,
                        'query'   => array(),
                        'headers' => array(),
                        'timeout' => 20,
                );
                $args = wp_parse_args( $args, $defaults );

                $url = $this->base_url() . $path;
                if ( ! empty( $args['query'] ) ) {
                        $url = add_query_arg( rawurlencode_deep( $args['query'] ), $url );
                }

                $headers = array( 'Accept' => 'application/json' );
                if ( ! empty( $args['pat'] ) ) {
                        $headers['Authorization'] = 'apikey ' . $args['pat'];
                } elseif ( ! empty( $args['jwt'] ) ) {
                        $headers['Authorization'] = 'Bearer ' . $args['jwt'];
                }
                if ( null !== $args['body'] ) {
                        $headers['Content-Type'] = 'application/json';
                }
                foreach ( (array) $args['headers'] as $h_name => $h_value ) {
                        if ( '' !== (string) $h_value ) {
                                $headers[ $h_name ] = (string) $h_value;
                        }
                }

                $response = wp_remote_request(
                        $url,
                        array(
                                'method'  => strtoupper( $method ),
                                'headers' => $headers,
                                'body'    => null !== $args['body'] ? wp_json_encode( $args['body'] ) : null,
                                'timeout' => (int) $args['timeout'],
                                // Never follow redirects — they could carry the
                                // Authorization header to an internal host (SSRF).
                                'redirection' => 0,
                        )
                );

                if ( is_wp_error( $response ) ) {
                        $this->last_error = $response->get_error_message();
                        return $response;
                }

                $code = (int) wp_remote_retrieve_response_code( $response );
                $this->last_response_code = $code;
                $raw  = wp_remote_retrieve_body( $response );
                $data = json_decode( $raw, true );

                if ( $code >= 400 ) {
                        $msg = '';
                        if ( is_array( $data ) ) {
                                $msg = isset( $data['detail'] )
                                        ? ( is_string( $data['detail'] ) ? $data['detail'] : wp_json_encode( $data['detail'] ) )
                                        : ( isset( $data['message'] ) ? $data['message'] : '' );
                        }
                        $this->last_error = sprintf(
                                /* translators: 1: HTTP status code, 2: API error message */
                                __( 'Uniom API error %1$d: %2$s', 'uniom-connect' ),
                                $code,
                                $msg ? $msg : __( 'Unknown error', 'uniom-connect' )
                        );
                        return new WP_Error( 'uniom_http_' . $code, $this->last_error, array( 'status' => $code, 'body' => $data ) );
                }

                return is_array( $data ) ? $data : array();
        }

        /* ---------------------------------------------------------------------
         * Authentication (phone + OTP) — the wizard's login step.
         * ------------------------------------------------------------------- */

        /**
         * Send an OTP to a phone number.
         *
         * @param string $phone E.164 or local Iranian format.
         * @return array|WP_Error { success, message, expires_in, client_id }
         */
        public function send_otp( $phone ) {
                return $this->request(
                        'POST',
                        '/auth/sendOtp',
                        array( 'body' => array( 'phone' => $phone ) )
                );
        }

        /**
         * Log in with phone + OTP. Returns the JWT session.
         *
         * Non-browser clients bind the OTP to a device marker: send_otp returns
         * a client_id that must be echoed back via the X-Uniom-Otp-Client-Id
         * header (the cookie equivalent). Bearer-header mutations then need no CSRF.
         *
         * @param string $phone     Phone number used for send_otp.
         * @param string $otp       OTP code the user received.
         * @param string $client_id Device marker from send_otp().
         * @return array|WP_Error { access_token, token_type, user_id, phone, expires_in, csrf_token }
         */
        public function login( $phone, $otp, $client_id = '' ) {
                $args = array( 'body' => array( 'phone' => $phone, 'otp' => $otp ) );
                if ( '' !== $client_id ) {
                        $args['headers'] = array( 'X-Uniom-Otp-Client-Id' => $client_id );
                }
                return $this->request( 'POST', '/auth/login', $args );
        }

        /* ---------------------------------------------------------------------
         * Personal Access Tokens (PAT).
         * ------------------------------------------------------------------- */

        /**
         * Create a PAT. The raw token is returned ONCE — persist it immediately.
         *
         * Bearer-header auth needs no CSRF (verified against the live API), so
         * $csrf is accepted for signature compatibility but unused.
         *
         * @param string $jwt    Login session JWT.
         * @param string $csrf   Optional CSRF token (unused with Bearer auth).
         * @param string $name   Label, e.g. "WordPress — My Shop".
         * @param array  $scopes Scope list (see wizard_scopes(); defaults are fine).
         * @param int    $days   Lifetime in days (365 typical, 0 = never).
         * @return array|WP_Error { id, name, token, token_preview, scopes, expires_at, … }
         */
        public function create_pat( $jwt, $csrf = '', $name = '', $scopes = array(), $days = 365 ) {
                $body = array( 'name' => $name );
                if ( ! empty( $scopes ) ) {
                        $body['scopes'] = $scopes;
                }
                if ( null !== $days ) {
                        $body['expires_in_days'] = (int) $days;
                }
                return $this->request(
                        'POST',
                        '/settings/tokens',
                        array(
                                'jwt'  => $jwt,
                                'body' => $body,
                        )
                );
        }

        /**
         * List the user's PATs (no raw tokens — previews only).
         *
         * @param string $pat PAT to authenticate with.
         * @return array|WP_Error List of PATListItem.
         */
        public function list_pats( $pat ) {
                return $this->request( 'GET', '/settings/tokens', array( 'pat' => $pat ) );
        }

        /**
         * Revoke a PAT by id.
         *
         * @param string $pat   PAT to authenticate with (needs user:write scope or same-user JWT).
         * @param int    $token_id PAT id.
         * @return array|WP_Error
         */
        public function delete_pat( $pat, $token_id ) {
                return $this->request( 'DELETE', '/settings/tokens/' . (int) $token_id, array( 'pat' => $pat ) );
        }

        /**
         * Fetch a fresh CSRF token (needed for mutations while on JWT auth).
         *
         * @param string $jwt Login session JWT.
         * @return string|WP_Error
         */
        public function get_csrf( $jwt = '' ) {
                $result = $this->request( 'GET', '/auth/csrf', array( 'jwt' => $jwt ) );
                if ( is_wp_error( $result ) ) {
                        return $result;
                }
                return isset( $result['csrf_token'] ) ? $result['csrf_token'] : '';
        }

        /* ---------------------------------------------------------------------
         * Linked platform accounts (Eitaa, Bale, …) — add / list / manage.
         * ------------------------------------------------------------------- */

        /**
         * The canonical platform list (name, display_name, auth_types, features).
         *
         * @param string $pat PAT (or empty for anonymous public info).
         * @return array|WP_Error { platforms: [...] }
         */
        public function get_platforms( $pat = '' ) {
                return $this->request( 'GET', '/platforms', array( 'pat' => $pat ) );
        }

        /**
         * List the user's linked accounts (credentials).
         *
         * @param string $pat PAT.
         * @return array|WP_Error { credentials: [...] }
         */
        public function list_credentials( $pat ) {
                return $this->request( 'GET', '/platforms/credentials', array( 'pat' => $pat ) );
        }

        /**
         * One credential's detail.
         *
         * @param string $pat            PAT.
         * @param int    $credential_id  Account id.
         * @return array|WP_Error
         */
        public function get_credential( $pat, $credential_id ) {
                return $this->request( 'GET', '/platforms/credentials/' . (int) $credential_id, array( 'pat' => $pat ) );
        }

        /**
         * Start linking a new account (phone-based platforms).
         *
         * @param string $pat      PAT.
         * @param string $platform Platform name from get_platforms() (eitaa, bale, soroushplus, whatsapp, …).
         * @param string $phone    Phone for the account being linked.
         * @param string $method   Optional method override ('pair_code' or 'qr' for WhatsApp).
         * @return array|WP_Error { session_id, message, verification_mode, pair_code?, qr_link?, dialog? }
         */
        public function link_start( $pat, $platform, $phone, $method = '' ) {
                $body = array( 'phone' => $phone );
                if ( '' !== $method ) {
                        $body['method'] = $method;
                }
                return $this->request(
                        'POST',
                        '/platforms/' . rawurlencode( $platform ) . '/link/start',
                        array( 'pat' => $pat, 'body' => $body )
                );
        }

        /**
         * Verify a linking session (OTP / 2FA password step).
         *
         * @param string $pat        PAT.
         * @param string $platform   Platform name.
         * @param string $session_id From link_start().
         * @param string $otp        OTP code received on the platform.
         * @param string $password   2FA password (Telegram accounts with 2FA).
         * @return array|WP_Error { success, credential_id?, password_required?, verification_mode?, dialog?, message }
         */
        public function link_verify( $pat, $platform, $session_id, $otp = '', $password = '' ) {
                $body = array( 'session_id' => $session_id );
                if ( '' !== $otp ) {
                        $body['otp'] = $otp;
                }
                if ( '' !== $password ) {
                        $body['password'] = $password;
                }
                return $this->request(
                        'POST',
                        '/platforms/' . rawurlencode( $platform ) . '/link/verify',
                        array( 'pat' => $pat, 'body' => $body )
                );
        }

        /**
         * Link a bot-token platform account (Telegram / Bale / Rubika / Soroush Plus bots).
         *
         * @param string $pat      PAT.
         * @param string $platform telegram|bale|rubika|soroushplus.
         * @param string $token    The bot token issued by the platform.
         * @return array|WP_Error
         */
        public function link_bot( $pat, $platform, $token ) {
                return $this->request(
                        'POST',
                        '/platforms/' . rawurlencode( $platform ) . '/link/bot',
                        array( 'pat' => $pat, 'body' => array( 'token' => $token ) )
                );
        }

        /**
         * Update advanced settings for a credential (which updates it forwards).
         *
         * @param string $pat            PAT.
         * @param int    $credential_id  Account id.
         * @param array  $settings       One or more of: include_self_updates,
         *                               include_channel_updates, include_channel_update_recovery,
         *                               include_deleted_updates.
         * @return array|WP_Error
         */
        public function update_credential_settings( $pat, $credential_id, $settings ) {
                return $this->request(
                        'PATCH',
                        '/platforms/credentials/' . (int) $credential_id . '/settings',
                        array( 'pat' => $pat, 'body' => $settings )
                );
        }

        /**
         * Trigger a connectivity test for a credential.
         *
         * @param string $pat           PAT.
         * @param int    $credential_id Account id.
         * @return array|WP_Error
         */
        public function test_credential( $pat, $credential_id ) {
                return $this->request(
                        'POST',
                        '/platforms/credentials/' . (int) $credential_id . '/test',
                        array( 'pat' => $pat )
                );
        }

        /**
         * Unlink (remove) a platform account.
         *
         * @param string $pat           PAT.
         * @param int    $credential_id Account id.
         * @return array|WP_Error
         */
        public function delete_credential( $pat, $credential_id ) {
                return $this->request(
                        'DELETE',
                        '/platforms/credentials/' . (int) $credential_id,
                        array( 'pat' => $pat )
                );
        }

        /* ---------------------------------------------------------------------
         * API keys for the bot API (uniom_…).
         * ------------------------------------------------------------------- */

        /**
         * Create an API key bound to one credential. The raw key is returned ONCE.
         *
         * NOTE: scopes must be sent explicitly (the API rejects omitted scopes).
         *
         * @param string $pat           PAT.
         * @param string $name          Friendly name.
         * @param int    $credential_id Account to bind the key to.
         * @param array  $scopes        read/write list.
         * @param int    $days          Expiry in days (null = never).
         * @return array|WP_Error { id, api_key, name, scopes, created_at }
         */
        public function create_api_key( $pat, $name, $credential_id, $scopes = array( 'read', 'write' ), $days = null ) {
                $body = array(
                        'name'          => $name,
                        'credential_id' => (int) $credential_id,
                        'scopes'        => $scopes,
                );
                if ( null !== $days ) {
                        $body['expires_in_days'] = (int) $days;
                }
                return $this->request( 'POST', '/api_keys', array( 'pat' => $pat, 'body' => $body ) );
        }

        /**
         * List API keys (previews only).
         *
         * @param string $pat PAT.
         * @return array|WP_Error
         */
        public function list_api_keys( $pat ) {
                return $this->request( 'GET', '/api_keys', array( 'pat' => $pat ) );
        }

        /**
         * Delete an API key.
         *
         * @param string $pat     PAT.
         * @param int    $key_id  API key id.
         * @return array|WP_Error
         */
        public function delete_api_key( $pat, $key_id ) {
                return $this->request( 'DELETE', '/api_keys/' . (int) $key_id, array( 'pat' => $pat ) );
        }

        /* ---------------------------------------------------------------------
         * Usage, billing, wallet — dashboard widgets.
         * ------------------------------------------------------------------- */

        /**
         * Plan + limits snapshot.
         *
         * @param string $pat PAT.
         * @return array|WP_Error { plan_name, max_api_keys, monthly_message_limit, … }
         */
        public function get_me( $pat ) {
                return $this->request( 'GET', '/user/me', array( 'pat' => $pat ) );
        }

        /**
         * Current month usage.
         *
         * @param string $pat PAT.
         * @return array|WP_Error { messages_sent, messages_received, limit, remaining, percentage_used, … }
         */
        public function get_usage( $pat ) {
                return $this->request( 'GET', '/user/usage', array( 'pat' => $pat ) );
        }

        /**
         * Per-account usage breakdown.
         *
         * @param string $pat PAT.
         * @return array|WP_Error { month, accounts: [ { id, platform, api_calls, message_ops, … } ] }
         */
        public function get_usage_accounts( $pat ) {
                return $this->request( 'GET', '/user/usage/accounts', array( 'pat' => $pat ) );
        }

        /**
         * Wallet balance & pending payments.
         *
         * @param string $pat PAT.
         * @return array|WP_Error { balance_toman, currency, transactions, pending_payment, … }
         */
        public function get_wallet( $pat ) {
                return $this->request( 'GET', '/user/wallet', array( 'pat' => $pat ) );
        }

        /**
         * Message logs from the Uniom side (richer audit than local logs).
         *
         * @param string $pat    PAT.
         * @param array  $query  e.g. limit, offset.
         * @return array|WP_Error { items: [...] }
         */
        public function get_message_logs( $pat, $query = array() ) {
                return $this->request(
                        'GET',
                        '/user/logs/message-logs',
                        array(
                                'pat'   => $pat,
                                'query' => array_merge( array( 'limit' => 20 ), $query ),
                        )
                );
        }

        /* ---------------------------------------------------------------------
         * Convenience: the plugin's stored PAT / connection state helpers.
         * ------------------------------------------------------------------- */

        /**
         * Whether the plugin holds a usable PAT.
         *
         * @return bool
         */
        public static function has_pat() {
                return (bool) Uniom_Connect_Settings::get_pat();
        }

        /**
         * Quick health probe using the stored PAT.
         *
         * @return true|WP_Error
         */
        public function ping() {
                $pat = Uniom_Connect_Settings::get_pat();
                if ( ! $pat ) {
                        return new WP_Error( 'uniom_no_pat', __( 'No Uniom PAT is connected.', 'uniom-connect' ) );
                }
                $result = $this->get_me( $pat );
                if ( is_wp_error( $result ) ) {
                        return $result;
                }
                return true;
        }

        /**
         * The scopes the wizard requests when it creates the plugin's PAT.
         *
         * @return string[]
         */
        public static function wizard_scopes() {
                return array(
                        'user:read',
                        'credentials:read',
                        'credentials:write',
                        'api_keys:read',
                        'api_keys:write',
                        'bot:read',
                        'bot:write',
                        'webhooks:read',
                        'webhooks:write',
                        'billing:read',
                );
        }
}
