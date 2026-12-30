<?php
/**
 * Uniom Management / Account API client (aligned with Uniom API 1.0.42).
 *
 * Handles:
 *  - Phone + OTP login (HttpOnly cookie session + X-CSRF-Token)
 *  - PAT creation/listing/revocation
 *  - Platforms discovery (with auth_types)
 *  - Credentials lifecycle: list, get, link (OTP/2FA/QR/pair_code/bot_token/redirect),
 *    OTP resend, allow_duplicate, power on/off, reauth (OTP/token), test, settings, delete
 *  - API keys creation/listing/deletion
 *  - Account, usage, Jalali periods, per-account costs, money estimate, wallet, invoices
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Account {

	/** @var Uniom_Connect_Account|null */
	private static $instance = null;

	/** @var int Last HTTP status code. */
	private $last_status = 0;

	/** @var string|null Last error message. */
	private $last_error = null;

	/**
	 * Singleton.
	 *
	 * @return self
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Effective base URL (re-validated by SSRF guard on every request).
	 *
	 * @return string
	 */
	public function base_url() {
		$base = Uniom_Connect_Settings::api_base();
		$base = untrailingslashit( (string) apply_filters( 'uniom_connect_api_base', $base ) );
		if ( ! Uniom_Connect_Settings::is_safe_api_host( (string) wp_parse_url( $base, PHP_URL_HOST ) ) ) {
			$base = Uniom_Connect_Settings::GATEWAY_IRAN;
		}
		return $base;
	}

	/**
	 * Last HTTP status code.
	 *
	 * @return int
	 */
	public function last_status() {
		return $this->last_status;
	}

	/**
	 * Last error message.
	 *
	 * @return string|null
	 */
	public function last_error() {
		return $this->last_error;
	}

	/**
	 * Core HTTP request wrapper.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   API path starting with '/'.
	 * @param array  $opts   Options: pat, jwt, csrf, cookies, body, query, headers, timeout, return_meta.
	 * @return array|WP_Error
	 */
	public function request( $method, $path, $opts = array() ) {
		$this->last_status = 0;
		$this->last_error  = null;

		$url = $this->base_url() . $path;
		if ( ! empty( $opts['query'] ) && is_array( $opts['query'] ) ) {
			$url = add_query_arg( $opts['query'], $url );
		}

		$headers = array(
			'Accept'          => 'application/json',
			'Accept-Language' => Uniom_Connect_Jalali::locale_code(),
		);

		if ( ! empty( $opts['pat'] ) ) {
			$headers['Authorization'] = 'apikey ' . $opts['pat'];
		} elseif ( ! empty( $opts['jwt'] ) ) {
			$headers['Authorization'] = 'Bearer ' . $opts['jwt'];
		}
		if ( ! empty( $opts['csrf'] ) ) {
			$headers['X-CSRF-Token'] = (string) $opts['csrf'];
		}
		if ( ! empty( $opts['headers'] ) && is_array( $opts['headers'] ) ) {
			$headers = array_merge( $headers, $opts['headers'] );
		}

		$args = array(
			'method'      => strtoupper( $method ),
			'timeout'     => isset( $opts['timeout'] ) ? (int) $opts['timeout'] : 20,
			'redirection' => 0,
			'headers'     => $headers,
		);

		if ( ! empty( $opts['cookies'] ) && is_array( $opts['cookies'] ) ) {
			$args['cookies'] = $opts['cookies'];
		}

		if ( isset( $opts['body'] ) ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $opts['body'] );
		}

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$this->last_error = $response->get_error_message();
			return new WP_Error(
				'uniom_transport',
				__( 'Could not reach the Uniom server.', 'uniom-connect' ),
				array( 'detail' => $this->last_error )
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = '' !== $raw ? json_decode( $raw, true ) : array();
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		$this->last_status = $code;

		if ( $code < 200 || $code >= 300 ) {
			$err_code = wp_remote_retrieve_header( $response, 'x-uniom-error-code' );
			$retry_af = wp_remote_retrieve_header( $response, 'retry-after' );
			$msg      = '';
			if ( isset( $data['detail'] ) && is_string( $data['detail'] ) ) {
				$msg = $data['detail'];
			} elseif ( isset( $data['detail'] ) && is_array( $data['detail'] ) && isset( $data['detail'][0]['msg'] ) ) {
				$msg = (string) $data['detail'][0]['msg'];
			} elseif ( isset( $data['message'] ) && is_string( $data['message'] ) ) {
				$msg = $data['message'];
			} elseif ( isset( $data['description'] ) && is_string( $data['description'] ) ) {
				$msg = $data['description'];
			} else {
				/* translators: %d: HTTP status code */
				$msg = sprintf( __( 'Uniom server returned HTTP %d.', 'uniom-connect' ), $code );
			}
			$this->last_error = $msg;
			return new WP_Error(
				'uniom_account_error',
				Uniom_Connect_Api::scrub_secrets( $msg ),
				array(
					'status'      => $code,
					'error_code'  => is_string( $err_code ) ? $err_code : '',
					'retry_after' => is_numeric( $retry_af ) ? (int) $retry_af : 0,
					'body'        => $data,
				)
			);
		}

		if ( ! empty( $opts['return_meta'] ) ) {
			return array(
				'status'  => $code,
				'body'    => $data,
				'cookies' => wp_remote_retrieve_cookies( $response ),
				'headers' => wp_remote_retrieve_headers( $response ),
			);
		}

		return $data;
	}

	/**
	 * Serialize WP_Http_Cookie objects into plain arrays safe for transient storage.
	 *
	 * @param array $cookies Cookies from wp_remote_retrieve_cookies().
	 * @return array[]
	 */
	public static function serialize_cookies( $cookies ) {
		$out = array();
		foreach ( (array) $cookies as $c ) {
			if ( is_object( $c ) && isset( $c->name, $c->value ) ) {
				$out[] = array(
					'name'   => (string) $c->name,
					'value'  => (string) $c->value,
					'path'   => isset( $c->path ) ? (string) $c->path : '/',
					'domain' => isset( $c->domain ) ? (string) $c->domain : '',
				);
			} elseif ( is_array( $c ) && isset( $c['name'], $c['value'] ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/**
	 * Build a Cookie header string from serialized cookies (preserves __Host- cookies too).
	 *
	 * @param array $cookies Serialized cookies.
	 * @return string
	 */
	public static function cookie_header( $cookies ) {
		$pairs = array();
		foreach ( (array) $cookies as $c ) {
			if ( is_array( $c ) && isset( $c['name'], $c['value'] ) && '' !== $c['name'] ) {
				$pairs[] = $c['name'] . '=' . $c['value'];
			}
		}
		return implode( '; ', $pairs );
	}

	/* ---------------------------------------------------------------------
	 * Auth: Phone + OTP login -> cookie session + CSRF -> PAT creation.
	 * ------------------------------------------------------------------- */

	/**
	 * Send login OTP to a Uniom account phone number.
	 *
	 * @param string $phone E.164 phone number (+989...).
	 * @return array|WP_Error { client_id, message, expires_in, cookies }
	 */
	public function send_otp( $phone ) {
		$res = $this->request(
			'POST',
			'/auth/sendOtp',
			array(
				'body'        => array( 'phone' => $phone ),
				'return_meta' => true,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$body             = is_array( $res['body'] ) ? $res['body'] : array();
		$body['_cookies'] = self::serialize_cookies( $res['cookies'] );
		return $body;
	}

	/**
	 * Verify login OTP.
	 * NOTE: Uniom returns access_token="" in JSON and sets HttpOnly device cookies
	 * plus csrf_token in JSON body. We capture both!
	 *
	 * @param string $phone     E.164 phone.
	 * @param string $otp       OTP code.
	 * @param string $client_id Client ID from sendOtp.
	 * @param array  $cookies   Optional cookies returned by sendOtp.
	 * @return array|WP_Error { user_id, phone, csrf_token, access_token, cookies }
	 */
	public function login( $phone, $otp, $client_id = '', $cookies = array() ) {
		$headers = array();
		if ( '' !== $client_id ) {
			$headers['X-Uniom-Otp-Client-Id'] = $client_id;
		}
		$cookie_str = self::cookie_header( $cookies );
		if ( '' !== $cookie_str ) {
			$headers['Cookie'] = $cookie_str;
		}

		$res = $this->request(
			'POST',
			'/auth/login',
			array(
				'body'        => array(
					'phone' => $phone,
					'otp'   => $otp,
				),
				'headers'     => $headers,
				'return_meta' => true,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$body               = is_array( $res['body'] ) ? $res['body'] : array();
		$returned_cookies   = self::serialize_cookies( $res['cookies'] );
		$merged_cookies     = array_merge( self::serialize_cookies( $cookies ), $returned_cookies );
		$body['_cookies']   = $merged_cookies;
		$body['csrf_token'] = isset( $body['csrf_token'] ) ? (string) $body['csrf_token'] : '';

		// Ensure we have either a cookie session or a JWT token.
		if ( empty( $body['access_token'] ) && empty( $returned_cookies ) ) {
			return new WP_Error( 'uniom_login_no_session', __( 'Login succeeded but no session cookie was returned by Uniom.', 'uniom-connect' ) );
		}

		return $body;
	}

	/**
	 * Create a Personal Access Token using either cookie+CSRF session or JWT.
	 *
	 * @param array  $auth   { jwt?: string, csrf?: string, cookies?: array, pat?: string }
	 * @param string $name   Token name.
	 * @param array  $scopes Scopes list.
	 * @param int    $days   Expiry in days.
	 * @return array|WP_Error
	 */
	public function create_pat( $auth, $name, $scopes, $days = 365 ) {
		$opts = array(
			'body' => array(
				'name'            => $name,
				'scopes'          => array_values( $scopes ),
				'expires_in_days' => (int) $days,
			),
		);
		if ( ! empty( $auth['jwt'] ) ) {
			$opts['jwt'] = (string) $auth['jwt'];
		}
		if ( ! empty( $auth['csrf'] ) ) {
			$opts['csrf'] = (string) $auth['csrf'];
		}
		if ( ! empty( $auth['cookies'] ) ) {
			$cookie_str = self::cookie_header( $auth['cookies'] );
			if ( '' !== $cookie_str ) {
				$opts['headers']['Cookie'] = $cookie_str;
			}
		}

		return $this->request( 'POST', '/settings/tokens', $opts );
	}

	/**
	 * List Personal Access Tokens.
	 *
	 * @param string $pat PAT.
	 * @return array|WP_Error
	 */
	public function list_pats( $pat ) {
		return $this->request( 'GET', '/settings/tokens', array( 'pat' => $pat ) );
	}

	/**
	 * Delete / revoke a Personal Access Token.
	 *
	 * @param string $pat      PAT.
	 * @param int    $token_id Token ID.
	 * @return array|WP_Error
	 */
	public function delete_pat( $pat, $token_id ) {
		return $this->request( 'DELETE', '/settings/tokens/' . (int) $token_id, array( 'pat' => $pat ) );
	}

	/* ---------------------------------------------------------------------
	 * Platforms & Credentials (Uniom 1.0.42).
	 * ------------------------------------------------------------------- */

	/**
	 * List available platforms and their dynamic auth_types.
	 *
	 * @param string $pat Optional PAT.
	 * @return array|WP_Error
	 */
	public function get_platforms( $pat = '' ) {
		$opts = $pat ? array( 'pat' => $pat ) : array();
		return $this->request( 'GET', '/platforms', $opts );
	}

	/**
	 * List linked credentials.
	 *
	 * @param string $pat   PAT.
	 * @param array  $query Optional filters (limit, offset, search, platform).
	 * @return array|WP_Error
	 */
	public function list_credentials( $pat, $query = array() ) {
		$opts = array( 'pat' => $pat );
		if ( $query ) {
			$opts['query'] = $query;
		}
		return $this->request( 'GET', '/platforms/credentials', $opts );
	}

	/**
	 * Get details for one credential.
	 *
	 * @param string $pat           PAT.
	 * @param int    $credential_id Credential ID.
	 * @return array|WP_Error
	 */
	public function get_credential( $pat, $credential_id ) {
		return $this->request( 'GET', '/platforms/credentials/' . (int) $credential_id, array( 'pat' => $pat ) );
	}

	/**
	 * Toggle power (pause/resume) on a credential without deleting its session or keys.
	 * Pausing stops daily connection charges immediately.
	 *
	 * @param string $pat           PAT.
	 * @param int    $credential_id Credential ID.
	 * @param bool   $enabled       True to turn on, false to pause.
	 * @return array|WP_Error
	 */
	public function set_credential_power( $pat, $credential_id, $enabled ) {
		return $this->request(
			'PUT',
			'/platforms/credentials/' . (int) $credential_id . '/power',
			array(
				'pat'  => $pat,
				'body' => array( 'enabled' => (bool) $enabled ),
			)
		);
	}

	/**
	 * Test a credential's live health.
	 *
	 * @param string $pat           PAT.
	 * @param int    $credential_id Credential ID.
	 * @return array|WP_Error
	 */
	public function test_credential( $pat, $credential_id ) {
		return $this->request( 'POST', '/platforms/credentials/' . (int) $credential_id . '/test', array( 'pat' => $pat ) );
	}

	/**
	 * Update credential receive settings.
	 *
	 * @param string $pat           PAT.
	 * @param int    $credential_id Credential ID.
	 * @param array  $settings      Settings patch.
	 * @return array|WP_Error
	 */
	public function update_credential_settings( $pat, $credential_id, $settings ) {
		return $this->request(
			'PATCH',
			'/platforms/credentials/' . (int) $credential_id . '/settings',
			array(
				'pat'  => $pat,
				'body' => $settings,
			)
		);
	}

	/**
	 * Delete / unlink a credential.
	 *
	 * @param string $pat           PAT.
	 * @param int    $credential_id Credential ID.
	 * @return array|WP_Error
	 */
	public function delete_credential( $pat, $credential_id ) {
		return $this->request( 'DELETE', '/platforms/credentials/' . (int) $credential_id, array( 'pat' => $pat ) );
	}

	/**
	 * Start linking a new messenger account (phone OTP, QR, pair_code, redirect).
	 *
	 * @param string $pat             PAT.
	 * @param string $platform        Platform slug (e.g. eitaa, bale, telegram, whatsapp, instagram).
	 * @param string $phone           Optional E.164 phone (not needed for QR/redirect platforms).
	 * @param string $method          Optional method (pair_code, qr, etc.).
	 * @param bool   $allow_duplicate Allow linking a separate credential for the same phone.
	 * @param array  $extra           Optional extra fields (e.g. endpoint override).
	 * @return array|WP_Error
	 */
	public function link_start( $pat, $platform, $phone = '', $method = '', $allow_duplicate = false, $extra = array() ) {
		$body = array();
		if ( '' !== $phone ) {
			$body['phone'] = $phone;
		}
		if ( '' !== $method ) {
			$body['method'] = $method;
		}
		if ( $allow_duplicate ) {
			$body['allow_duplicate'] = true;
		}
		$endpoint = ! empty( $extra['endpoint'] ) ? (string) $extra['endpoint'] : '/platforms/' . rawurlencode( $platform ) . '/link/start';
		return $this->request(
			'POST',
			$endpoint,
			array(
				'pat'     => $pat,
				'body'    => $body,
				'timeout' => 30,
			)
		);
	}

	/**
	 * Verify a linking session (OTP, 2FA password, or QR/pair_code status poll).
	 * Note: When password_required is returned, caller sends empty $otp and non-empty $password
	 * so the already-consumed OTP is never resent.
	 *
	 * @param string $pat             PAT.
	 * @param string $platform        Platform slug.
	 * @param string $session_id      Session ID.
	 * @param string $otp             OTP code (empty during 2FA password step or QR poll).
	 * @param string $password        2FA password (empty during OTP step).
	 * @param bool   $allow_duplicate Match link_start allow_duplicate flag.
	 * @return array|WP_Error
	 */
	public function link_verify( $pat, $platform, $session_id, $otp = '', $password = '', $allow_duplicate = false ) {
		$body = array( 'session_id' => $session_id );
		if ( '' !== $otp ) {
			$body['otp'] = $otp;
		}
		if ( '' !== $password ) {
			$body['password'] = $password;
		}
		if ( $allow_duplicate ) {
			$body['allow_duplicate'] = true;
		}
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $platform ) . '/link/verify',
			array(
				'pat'     => $pat,
				'body'    => $body,
				'timeout' => 30,
			)
		);
	}

	/**
	 * Resend OTP during an active link session.
	 *
	 * @param string $pat        PAT.
	 * @param string $platform   Platform slug.
	 * @param string $session_id Session ID.
	 * @param string $method     Optional delivery method.
	 * @return array|WP_Error
	 */
	public function link_otp_resend( $pat, $platform, $session_id, $method = '' ) {
		$body = array( 'session_id' => $session_id );
		if ( '' !== $method ) {
			$body['method'] = $method;
		}
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $platform ) . '/link/otp/resend',
			array(
				'pat'  => $pat,
				'body' => $body,
			)
		);
	}

	/**
	 * Link a bot-token (or token-based) platform.
	 * Strips trailing `_bot` suffix so telegram_bot -> /platforms/telegram/link/bot.
	 * Sends `bot_token` (or custom $body_field from GET /platforms auth_types).
	 *
	 * @param string $pat        PAT.
	 * @param string $platform   Platform slug.
	 * @param string $token      Bot or personal token.
	 * @param string $endpoint   Optional dynamic endpoint path.
	 * @param string $body_field Optional JSON body key (default 'bot_token').
	 * @return array|WP_Error
	 */
	public function link_bot( $pat, $platform, $token, $endpoint = '', $body_field = 'bot_token' ) {
		$base_platform = preg_replace( '/_bot$/', '', (string) $platform );
		if ( '' === $endpoint ) {
			$endpoint = '/platforms/' . rawurlencode( $base_platform ) . '/link/bot';
		}
		if ( '' === $body_field ) {
			$body_field = 'bot_token';
		}
		return $this->request(
			'POST',
			$endpoint,
			array(
				'pat'     => $pat,
				'body'    => array( $body_field => $token ),
				'timeout' => 30,
			)
		);
	}

	/**
	 * Start re-authenticating an expired credential without losing its ID or API keys.
	 *
	 * @param string $pat           PAT.
	 * @param string $platform      Platform slug.
	 * @param int    $credential_id Credential ID.
	 * @param array  $body          Optional { phone, method }.
	 * @return array|WP_Error
	 */
	public function reauth_start( $pat, $platform, $credential_id, $body = array() ) {
		$base_platform = preg_replace( '/_bot$/', '', (string) $platform );
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $base_platform ) . '/credentials/' . (int) $credential_id . '/reauth/start',
			array(
				'pat'     => $pat,
				'body'    => (object) $body,
				'timeout' => 30,
			)
		);
	}

	/**
	 * Verify a reauth session (OTP or 2FA password).
	 *
	 * @param string $pat           PAT.
	 * @param string $platform      Platform slug.
	 * @param int    $credential_id Credential ID.
	 * @param string $session_id    Session ID.
	 * @param string $otp           OTP code.
	 * @param string $password      2FA password.
	 * @return array|WP_Error
	 */
	public function reauth_verify( $pat, $platform, $credential_id, $session_id, $otp = '', $password = '' ) {
		$base_platform = preg_replace( '/_bot$/', '', (string) $platform );
		$body          = array( 'session_id' => $session_id );
		if ( '' !== $otp ) {
			$body['otp'] = $otp;
		}
		if ( '' !== $password ) {
			$body['password'] = $password;
		}
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $base_platform ) . '/credentials/' . (int) $credential_id . '/reauth/verify',
			array(
				'pat'     => $pat,
				'body'    => $body,
				'timeout' => 30,
			)
		);
	}

	/**
	 * Resend OTP during an active reauth session.
	 *
	 * @param string $pat           PAT.
	 * @param string $platform      Platform slug.
	 * @param int    $credential_id Credential ID.
	 * @param string $session_id    Session ID.
	 * @return array|WP_Error
	 */
	public function reauth_otp_resend( $pat, $platform, $credential_id, $session_id ) {
		$base_platform = preg_replace( '/_bot$/', '', (string) $platform );
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $base_platform ) . '/credentials/' . (int) $credential_id . '/reauth/otp/resend',
			array(
				'pat'  => $pat,
				'body' => array( 'session_id' => $session_id ),
			)
		);
	}

	/**
	 * Rotate/replace the bot token of an existing bot credential.
	 *
	 * @param string $pat           PAT.
	 * @param string $platform      Platform slug.
	 * @param int    $credential_id Credential ID.
	 * @param string $bot_token     New bot token.
	 * @return array|WP_Error
	 */
	public function reauth_token( $pat, $platform, $credential_id, $bot_token ) {
		$base_platform = preg_replace( '/_bot$/', '', (string) $platform );
		return $this->request(
			'POST',
			'/platforms/' . rawurlencode( $base_platform ) . '/credentials/' . (int) $credential_id . '/reauth/token',
			array(
				'pat'     => $pat,
				'body'    => array( 'bot_token' => $bot_token ),
				'timeout' => 30,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * API Keys.
	 * ------------------------------------------------------------------- */

	/**
	 * Create a Bot API key bound to a credential.
	 *
	 * @param string $pat           PAT.
	 * @param string $name          Display name.
	 * @param int    $credential_id Credential ID.
	 * @param array  $scopes        Scopes (default ['read','write']).
	 * @param int    $days          Optional expiry in days.
	 * @return array|WP_Error
	 */
	public function create_api_key( $pat, $name, $credential_id, $scopes = array( 'read', 'write' ), $days = 0 ) {
		$body = array(
			'name'          => $name,
			'credential_id' => (int) $credential_id,
			'scopes'        => array_values( $scopes ),
		);
		if ( $days > 0 ) {
			$body['expires_in_days'] = (int) $days;
		}
		return $this->request(
			'POST',
			'/api_keys',
			array(
				'pat'  => $pat,
				'body' => $body,
			)
		);
	}

	/**
	 * List API keys.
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
	 * @param string $pat    PAT.
	 * @param int    $key_id Key ID.
	 * @return array|WP_Error
	 */
	public function delete_api_key( $pat, $key_id ) {
		return $this->request( 'DELETE', '/api_keys/' . (int) $key_id, array( 'pat' => $pat ) );
	}

	/* ---------------------------------------------------------------------
	 * Usage, Billing, Invoices & Wallet (Uniom 1.0.42).
	 * ------------------------------------------------------------------- */

	/**
	 * User account + plan limits snapshot.
	 *
	 * @param string $pat PAT.
	 * @return array|WP_Error
	 */
	public function get_me( $pat ) {
		return $this->request( 'GET', '/user/me', array( 'pat' => $pat ) );
	}

	/**
	 * Current or selected period billing plan state.
	 * Returns ['billing_disabled' => true] when environment answers 404.
	 *
	 * @param string $pat PAT.
	 * @return array|WP_Error
	 */
	public function get_billing_plan( $pat ) {
		$res = $this->request( 'GET', '/billing/plan', array( 'pat' => $pat ) );
		if ( is_wp_error( $res ) && 404 === (int) ( $res->get_error_data()['status'] ?? 0 ) ) {
			return array( 'billing_disabled' => true );
		}
		return $res;
	}

	/**
	 * Current month or selected Jalali period usage.
	 *
	 * @param string $pat    PAT.
	 * @param string $period Optional Jalali period (e.g. '1405-09').
	 * @return array|WP_Error
	 */
	public function get_usage( $pat, $period = '' ) {
		$opts = array( 'pat' => $pat );
		if ( '' !== $period ) {
			$opts['query'] = array( 'period' => $period );
		}
		return $this->request( 'GET', '/user/usage', $opts );
	}

	/**
	 * Available Jalali billing periods.
	 *
	 * @param string $pat PAT.
	 * @return array|WP_Error
	 */
	public function get_usage_periods( $pat ) {
		return $this->request( 'GET', '/user/usage/periods', array( 'pat' => $pat ) );
	}

	/**
	 * Per-account usage & optional connection costs.
	 *
	 * @param string $pat              PAT.
	 * @param bool   $connection_costs Include daily connection costs.
	 * @param string $period           Optional Jalali period.
	 * @return array|WP_Error
	 */
	public function get_usage_accounts( $pat, $connection_costs = true, $period = '' ) {
		$query = array();
		if ( $connection_costs ) {
			$query['connection_costs'] = 'true';
		}
		if ( '' !== $period ) {
			$query['period'] = $period;
		}
		return $this->request(
			'GET',
			'/user/usage/accounts',
			array(
				'pat'   => $pat,
				'query' => $query,
			)
		);
	}

	/**
	 * Monetary cost breakdown (messages, voice minutes, API ops, traffic).
	 *
	 * @param string $pat    PAT.
	 * @param string $period Optional Jalali period.
	 * @return array|WP_Error
	 */
	public function get_usage_money( $pat, $period = '' ) {
		$query = '' !== $period ? array( 'period' => $period ) : array();
		$res   = $this->request(
			'GET',
			'/user/usage/money',
			array(
				'pat'   => $pat,
				'query' => $query,
			)
		);
		if ( is_wp_error( $res ) && 404 === (int) ( $res->get_error_data()['status'] ?? 0 ) ) {
			return array( 'billing_disabled' => true );
		}
		return $res;
	}

	/**
	 * Wallet balance & recent transactions.
	 *
	 * @param string $pat PAT.
	 * @return array|WP_Error
	 */
	public function get_wallet( $pat ) {
		$res = $this->request(
			'GET',
			'/user/wallet',
			array(
				'pat'   => $pat,
				'query' => array( 'limit' => 5 ),
			)
		);
		if ( is_wp_error( $res ) && 404 === (int) ( $res->get_error_data()['status'] ?? 0 ) ) {
			return array( 'billing_disabled' => true );
		}
		return $res;
	}

	/**
	 * Recent monthly invoices.
	 *
	 * @param string $pat   PAT.
	 * @param int    $limit Max rows.
	 * @return array|WP_Error
	 */
	public function get_invoices( $pat, $limit = 5 ) {
		$res = $this->request(
			'GET',
			'/user/invoices',
			array(
				'pat'   => $pat,
				'query' => array( 'limit' => (int) $limit ),
			)
		);
		if ( is_wp_error( $res ) && 404 === (int) ( $res->get_error_data()['status'] ?? 0 ) ) {
			return array( 'billing_disabled' => true );
		}
		return $res;
	}

	/**
	 * Whether a PAT is stored on this site.
	 *
	 * @return bool
	 */
	public static function has_pat() {
		return (bool) Uniom_Connect_Settings::get_pat();
	}

	/**
	 * Scopes requested when minting the site PAT during setup.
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
