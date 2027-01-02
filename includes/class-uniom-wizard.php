<?php
/**
 * 3-step Setup Wizard & dynamic messenger linking backend.
 *
 * Flows:
 *  - Step 1: Gateway preset (Iran / International / Custom HTTPS) saved before OTP,
 *            Phone + OTP login (cookie + CSRF) -> collision-safe PAT creation,
 *            or direct PAT paste.
 *  - Step 2: Dynamic GET /platforms discovery (auth_types filtered visible !== false
 *            and !deprecated), supporting phone OTP + resend + 2FA password (without
 *            resending consumed OTP), allow_duplicate, bot/personal token, QR/pair_code
 *            polling, redirect/OAuth flows, and selecting already-connected credentials.
 *  - Step 3: Default account summary, optional admin destination via ChatPicker,
 *            and enabled Finish action.
 *
 * Note: wp_ajax_uniom_webhook_set is registered by Uniom_Connect_Inbox::init().
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Wizard {

	/** User-scoped transient TTL (seconds). */
	const SESSION_TTL = 900;

	/**
	 * Register wizard AJAX handlers.
	 */
	public static function init() {
		$actions = array(
			'uniom_wizard_save_gateway'      => 'ajax_save_gateway',
			'uniom_wizard_send_otp'          => 'ajax_send_otp',
			'uniom_wizard_verify_otp'        => 'ajax_verify_otp',
			'uniom_wizard_save_pat'          => 'ajax_save_pat',
			'uniom_wizard_platforms'         => 'ajax_platforms',
			'uniom_wizard_link_start'        => 'ajax_link_start',
			'uniom_wizard_link_verify'       => 'ajax_link_verify',
			'uniom_wizard_link_resend'       => 'ajax_link_resend',
			'uniom_wizard_link_bot'          => 'ajax_link_bot',
			'uniom_wizard_link_cancel'       => 'ajax_link_cancel',
			'uniom_wizard_select_credential' => 'ajax_select_credential',
			'uniom_wizard_finish'            => 'ajax_finish',
		);
		foreach ( $actions as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Shared AJAX nonce and capability guard.
	 */
	private static function guard() {
		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
	}

	/**
	 * Transient key for OTP login session (user-scoped).
	 *
	 * @return string
	 */
	private static function otp_key() {
		return 'uniom_wiz_otp_' . get_current_user_id();
	}

	/**
	 * Transient key for active messenger link session (user-scoped).
	 *
	 * @return string
	 */
	private static function link_key() {
		return 'uniom_wiz_link_' . get_current_user_id();
	}

	/**
	 * Validate and persist gateway preset before auth/linking calls.
	 * Enforces HTTPS and Uniom_Connect_Settings::is_safe_api_host().
	 *
	 * @param string $gateway    iran|intl|custom.
	 * @param string $custom_url Custom HTTPS URL when gateway is custom.
	 * @return string|WP_Error Effective base URL.
	 */
	public static function validate_and_save_gateway( $gateway, $custom_url = '' ) {
		$gateway = in_array( $gateway, array( 'iran', 'intl', 'custom' ), true ) ? $gateway : 'iran';

		if ( 'iran' === $gateway ) {
			$base = Uniom_Connect_Settings::GATEWAY_IRAN;
		} elseif ( 'intl' === $gateway ) {
			$base = Uniom_Connect_Settings::GATEWAY_INTL;
		} else {
			$base = untrailingslashit( trim( (string) $custom_url ) );
			if ( '' === $base ) {
				return new WP_Error( 'uniom_bad_gateway', __( 'Enter a custom HTTPS gateway URL.', 'uniom-connect' ) );
			}
			$parts = wp_parse_url( $base );
			if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) ) {
				return new WP_Error( 'uniom_bad_gateway', __( 'Custom gateway URL must start with https://.', 'uniom-connect' ) );
			}
			if ( ! Uniom_Connect_Settings::is_safe_api_host( $parts['host'] ) ) {
				return new WP_Error( 'uniom_unsafe_gateway', __( 'That gateway host is not allowed for security reasons.', 'uniom-connect' ) );
			}
		}

		$prev = Uniom_Connect_Settings::api_base();
		Uniom_Connect_Settings::set(
			array(
				'api_gateway' => $gateway,
				'api_base'    => $base,
			)
		);
		if ( $prev !== $base ) {
			delete_transient( 'uniom_connect_capabilities' );
			delete_transient( 'uniom_connect_usage_cache' );
			delete_transient( 'uniom_connect_circuit' );
		}

		return $base;
	}

	/**
	 * Safely check if an endpoint returned by /platforms is a valid relative path.
	 *
	 * @param string $path Raw endpoint string.
	 * @return string Safe relative path starting with '/' or ''.
	 */
	private static function sanitize_api_path( $path ) {
		$path = trim( (string) $path );
		if ( '' === $path ) {
			return '';
		}
		if ( 0 !== strpos( $path, '/' ) || 0 === strpos( $path, '//' ) ) {
			return '';
		}
		if ( false !== strpos( $path, '://' ) || false !== strpos( $path, '..' ) || false !== strpos( $path, "\n" ) || false !== strpos( $path, "\r" ) ) {
			return '';
		}
		if ( ! preg_match( '#^/[a-zA-Z0-9_\-/\.]+$#', $path ) ) {
			return '';
		}
		return $path;
	}

	/**
	 * Build a friendly error message from a WP_Error returned by Uniom_Connect_Account.
	 *
	 * @param WP_Error $err Error instance.
	 * @return string
	 */
	private static function format_account_error( $err ) {
		$msg  = $err->get_error_message();
		$data = $err->get_error_data();
		$code = is_array( $data ) && isset( $data['error_code'] ) ? (string) $data['error_code'] : '';
		$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 'pat.max_per_user' === $code || false !== stripos( $msg, 'max_per_user' ) || false !== stripos( $msg, 'maximum' ) && false !== stripos( $msg, 'token' ) ) {
			return __( 'You reached the maximum number of Personal Access Tokens on your Uniom account. Revoke an unused token in your Uniom dashboard or paste an existing token below.', 'uniom-connect' );
		}
		if ( false !== stripos( $code, 'csrf' ) || false !== stripos( $msg, 'csrf' ) ) {
			return __( 'Security token (CSRF) expired or did not match. Request a new login code and try again.', 'uniom-connect' );
		}
		if ( 401 === $http && '' !== $msg ) {
			return $msg;
		}
		if ( 429 === $http ) {
			$wait = is_array( $data ) && ! empty( $data['retry_after'] ) ? (int) $data['retry_after'] : 0;
			if ( $wait > 0 ) {
				/* translators: %d: seconds */
				return sprintf( __( 'Too many requests. Please wait %d seconds and try again.', 'uniom-connect' ), $wait );
			}
			return __( 'Too many requests. Please wait a moment and try again.', 'uniom-connect' );
		}
		return $msg ? $msg : __( 'Request failed.', 'uniom-connect' );
	}

	/**
	 * Check whether an error indicates a name collision when creating a PAT/API key.
	 *
	 * @param WP_Error $err Error instance.
	 * @return bool
	 */
	private static function is_name_collision_error( $err ) {
		$data = $err->get_error_data();
		$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$code = is_array( $data ) && isset( $data['error_code'] ) ? (string) $data['error_code'] : '';
		$msg  = strtolower( $err->get_error_message() );

		if ( 'pat.max_per_user' === $code ) {
			return false;
		}
		if ( 409 === $http ) {
			return true;
		}
		if ( false !== strpos( $msg, 'already exists' ) || false !== strpos( $msg, 'duplicate' ) || false !== strpos( $msg, 'name' ) && false !== strpos( $msg, 'taken' ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Create a site Personal Access Token with collision-safe naming.
	 *
	 * @param array  $auth  Session auth array (jwt, csrf, cookies).
	 * @param string $phone Account phone for fallback label.
	 * @return array|WP_Error
	 */
	private static function mint_site_pat( $auth, $phone = '' ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? sanitize_text_field( (string) $host ) : 'site';
		$base = substr( 'WordPress - ' . $host, 0, 52 );

		$scopes     = Uniom_Connect_Account::wizard_scopes();
		$candidates = array(
			$base,
			$base . ' (' . wp_date( 'Y-m-d' ) . ')',
			$base . ' (' . strtolower( wp_generate_password( 5, false, false ) ) . ')',
		);

		$last_err = null;
		foreach ( $candidates as $name ) {
			$res = Uniom_Connect_Account::instance()->create_pat( $auth, $name, $scopes, 365 );
			if ( ! is_wp_error( $res ) ) {
				$token = isset( $res['token'] ) ? (string) $res['token'] : ( isset( $res['pat'] ) ? (string) $res['pat'] : ( isset( $res['access_token'] ) ? (string) $res['access_token'] : '' ) );
				if ( '' === $token ) {
					return new WP_Error( 'uniom_empty_pat', __( 'Uniom created a token entry but did not return the secret token value.', 'uniom-connect' ) );
				}
				return array(
					'token'      => $token,
					'id'         => isset( $res['id'] ) ? (int) $res['id'] : 0,
					'expires_at' => isset( $res['expires_at'] ) ? (string) $res['expires_at'] : '',
					'phone'      => $phone,
				);
			}
			$last_err = $res;
			if ( ! self::is_name_collision_error( $res ) ) {
				return $res;
			}
		}

		return $last_err ? $last_err : new WP_Error( 'uniom_pat_failed', __( 'Could not create a Personal Access Token.', 'uniom-connect' ) );
	}

	/**
	 * Fetch and normalize existing credentials for the wizard selection UI.
	 * Never returns secrets.
	 *
	 * @param string $pat PAT string.
	 * @return array[]
	 */
	public static function fetch_credentials_summary( $pat ) {
		if ( '' === $pat ) {
			return array();
		}
		$res = Uniom_Connect_Account::instance()->list_credentials( $pat, array( 'limit' => 50 ) );
		if ( is_wp_error( $res ) ) {
			return array();
		}
		$rows = isset( $res['credentials'] ) && is_array( $res['credentials'] )
			? $res['credentials']
			: ( isset( $res['items'] ) && is_array( $res['items'] ) ? $res['items'] : ( isset( $res[0] ) ? $res : array() ) );

		$default_cid = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$out         = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['id'] ) ) {
				continue;
			}
			$cid      = (int) $row['id'];
			$platform = isset( $row['platform'] ) ? (string) $row['platform'] : '';
			$phone    = isset( $row['phone'] ) ? (string) $row['phone'] : ( isset( $row['phone_number'] ) ? (string) $row['phone_number'] : '' );
			$name     = '';
			foreach ( array( 'display_name', 'username', 'name', 'title', 'bot_username', 'identity' ) as $nk ) {
				if ( ! empty( $row[ $nk ] ) ) {
					$name = (string) $row[ $nk ];
					break;
				}
			}
			if ( '' === $name && '' !== $phone ) {
				$name = Uniom_Connect_Api::mask_phone( $phone );
			}
			if ( '' === $name ) {
				$name = '#' . $cid;
			}

			$status  = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : 'unknown';
			$enabled = isset( $row['enabled'] ) ? (bool) $row['enabled'] : ( isset( $row['is_enabled'] ) ? (bool) $row['is_enabled'] : ( 'paused' !== $status ) );

			$out[] = array(
				'id'            => $cid,
				'platform'      => $platform,
				'platform_name' => Uniom_Connect_Woo::platform_display_name( $platform ),
				'icon_url'      => Uniom_Connect_Admin::platform_icon_url( $platform ),
				'display_name'  => $name,
				'phone_masked'  => Uniom_Connect_Api::mask_phone( $phone ),
				'status'        => $status,
				'enabled'       => $enabled,
				'is_default'    => ( $cid === $default_cid ),
				'has_key'       => Uniom_Connect_Settings::has_credential_key( $cid ),
			);
		}
		return $out;
	}

	/**
	 * Ensure a linked credential has a local Bot API key encrypted in WP options.
	 *
	 * @param string $pat           PAT string.
	 * @param int    $credential_id Credential ID.
	 * @param array  $meta          Credential metadata override.
	 * @param bool   $make_default  Make default sending account.
	 * @return array|WP_Error Saved summary or error.
	 */
	public static function bind_credential( $pat, $credential_id, $meta = array(), $make_default = true ) {
		$credential_id = (int) $credential_id;
		if ( $credential_id <= 0 ) {
			return new WP_Error( 'uniom_bad_cred', __( 'Invalid credential ID.', 'uniom-connect' ) );
		}

		$acct = Uniom_Connect_Account::instance();
		if ( empty( $meta['platform'] ) ) {
			$info = $acct->get_credential( $pat, $credential_id );
			if ( ! is_wp_error( $info ) && is_array( $info ) ) {
				$meta = array_merge(
					array(
						'platform'     => isset( $info['platform'] ) ? (string) $info['platform'] : '',
						'phone'        => isset( $info['phone'] ) ? (string) $info['phone'] : ( isset( $info['phone_number'] ) ? (string) $info['phone_number'] : '' ),
						'display_name' => isset( $info['display_name'] ) ? (string) $info['display_name'] : ( isset( $info['username'] ) ? (string) $info['username'] : '' ),
					),
					$meta
				);
			}
		}

		$existing_key = Uniom_Connect_Settings::get_credential_api_key( $credential_id, false );
		$api_key      = '';
		$api_key_id   = isset( $meta['api_key_id'] ) ? (int) $meta['api_key_id'] : 0;

		if ( '' === $existing_key ) {
			$host       = wp_parse_url( home_url(), PHP_URL_HOST );
			$host       = $host ? sanitize_text_field( (string) $host ) : 'site';
			$key_base   = substr( 'WP ' . $host . ' #' . $credential_id, 0, 50 );
			$candidates = array(
				$key_base,
				$key_base . ' ' . strtolower( wp_generate_password( 4, false, false ) ),
			);

			$last_err = null;
			foreach ( $candidates as $kname ) {
				$created = $acct->create_api_key( $pat, $kname, $credential_id, array( 'read', 'write' ), 0 );
				if ( ! is_wp_error( $created ) ) {
					$api_key    = isset( $created['key'] ) ? (string) $created['key'] : ( isset( $created['api_key'] ) ? (string) $created['api_key'] : ( isset( $created['token'] ) ? (string) $created['token'] : '' ) );
					$api_key_id = isset( $created['id'] ) ? (int) $created['id'] : 0;
					break;
				}
				$last_err = $created;
				if ( ! self::is_name_collision_error( $created ) ) {
					return $created;
				}
			}

			if ( '' === $api_key ) {
				return $last_err ? $last_err : new WP_Error( 'uniom_apikey_failed', __( 'Could not create a Bot API key for this account.', 'uniom-connect' ) );
			}
		}

		$save_meta = array(
			'platform'     => isset( $meta['platform'] ) ? sanitize_key( (string) $meta['platform'] ) : '',
			'phone'        => isset( $meta['phone'] ) ? sanitize_text_field( (string) $meta['phone'] ) : '',
			'display_name' => isset( $meta['display_name'] ) ? sanitize_text_field( (string) $meta['display_name'] ) : '',
		);
		if ( $api_key_id > 0 ) {
			$save_meta['api_key_id'] = $api_key_id;
		}

		Uniom_Connect_Settings::save_account( $credential_id, $save_meta, $api_key, $make_default );

		// Fetch bot identity best-effort for inbox self-detection.
		$me = Uniom_Connect_Api::for_credential( $credential_id )->get_me( true );
		if ( ! is_wp_error( $me ) && is_array( $me ) ) {
			$identity = '';
			if ( ! empty( $me['username'] ) ) {
				$identity = '@' . ltrim( (string) $me['username'], '@' );
			} elseif ( ! empty( $me['first_name'] ) ) {
				$identity = trim( $me['first_name'] . ' ' . ( isset( $me['last_name'] ) ? $me['last_name'] : '' ) );
			}
			$identity_id = isset( $me['id'] ) ? (string) $me['id'] : '';
			$update_meta = array();
			if ( '' !== $identity ) {
				$update_meta['bot_identity'] = $identity;
				if ( '' === $save_meta['display_name'] ) {
					$update_meta['display_name'] = $identity;
				}
			}
			if ( '' !== $identity_id ) {
				$update_meta['bot_identity_id'] = $identity_id;
			}
			if ( $update_meta ) {
				Uniom_Connect_Settings::save_account( $credential_id, $update_meta, '', $make_default );
			}
			$save_meta = array_merge( $save_meta, $update_meta );
		}

		return array(
			'credential_id' => $credential_id,
			'platform'      => $save_meta['platform'],
			'platform_name' => Uniom_Connect_Woo::platform_display_name( $save_meta['platform'] ),
			'icon_url'      => Uniom_Connect_Admin::platform_icon_url( $save_meta['platform'] ),
			'display_name'  => ! empty( $save_meta['display_name'] ) ? $save_meta['display_name'] : ( ! empty( $save_meta['bot_identity'] ) ? $save_meta['bot_identity'] : '#' . $credential_id ),
			'phone_masked'  => Uniom_Connect_Api::mask_phone( $save_meta['phone'] ),
			'is_default'    => (bool) $make_default,
		);
	}

	/**
	 * Normalize GET /platforms response into clean dynamic definitions.
	 * Filters auth_types[] strictly to visible !== false && !deprecated.
	 *
	 * @param mixed $raw API payload.
	 * @return array[]
	 */
	private static function normalize_platforms( $raw ) {
		$items = array();
		if ( is_array( $raw ) ) {
			if ( isset( $raw['platforms'] ) && is_array( $raw['platforms'] ) ) {
				$items = $raw['platforms'];
			} elseif ( isset( $raw['items'] ) && is_array( $raw['items'] ) ) {
				$items = $raw['items'];
			} elseif ( Uniom_Connect_Settings::is_list_array( $raw ) ) {
				$items = $raw;
			}
		}

		$out = array();
		foreach ( $items as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$slug = '';
			foreach ( array( 'slug', 'id', 'platform', 'name', 'key' ) as $sk ) {
				if ( ! empty( $p[ $sk ] ) && is_string( $p[ $sk ] ) ) {
					$slug = sanitize_key( $p[ $sk ] );
					break;
				}
			}
			if ( '' === $slug ) {
				continue;
			}
			if ( isset( $p['enabled'] ) && false === $p['enabled'] ) {
				continue;
			}
			if ( isset( $p['visible'] ) && false === $p['visible'] ) {
				continue;
			}
			if ( ! empty( $p['deprecated'] ) ) {
				continue;
			}

			$auth_types = array();
			if ( ! empty( $p['auth_types'] ) && is_array( $p['auth_types'] ) ) {
				foreach ( $p['auth_types'] as $at ) {
					if ( ! is_array( $at ) ) {
						continue;
					}
					if ( isset( $at['visible'] ) && false === $at['visible'] ) {
						continue;
					}
					if ( ! empty( $at['deprecated'] ) ) {
						continue;
					}
					$type = '';
					foreach ( array( 'type', 'id', 'method', 'auth_type', 'key' ) as $tk ) {
						if ( ! empty( $at[ $tk ] ) && is_string( $at[ $tk ] ) ) {
							$type = sanitize_key( $at[ $tk ] );
							break;
						}
					}
					if ( '' === $type ) {
						continue;
					}
					$endpoint = isset( $at['api_endpoint'] ) ? self::sanitize_api_path( $at['api_endpoint'] ) : '';
					$resend   = isset( $at['resend_endpoint'] ) ? self::sanitize_api_path( $at['resend_endpoint'] ) : '';
					$body_fld = isset( $at['api_body_field'] ) ? sanitize_key( (string) $at['api_body_field'] ) : '';
					$start_m  = isset( $at['start_method'] ) ? sanitize_key( (string) $at['start_method'] ) : '';
					$label    = ! empty( $at['label'] ) ? sanitize_text_field( (string) $at['label'] ) : ( ! empty( $at['name'] ) ? sanitize_text_field( (string) $at['name'] ) : self::auth_type_label( $type ) );
					$desc     = ! empty( $at['description'] ) ? sanitize_text_field( (string) $at['description'] ) : '';
					$kind     = self::classify_auth_kind( $type, $start_m, $endpoint );

					$auth_types[] = array(
						'type'            => $type,
						'kind'            => $kind,
						'label'           => $label,
						'description'     => $desc,
						'api_endpoint'    => $endpoint,
						'api_body_field'  => $body_fld ? $body_fld : ( 'token' === $kind ? 'bot_token' : '' ),
						'start_method'    => $start_m,
						'resend_endpoint' => $resend,
						'requires_phone'  => isset( $at['requires_phone'] ) ? (bool) $at['requires_phone'] : ( 'otp' === $kind || 'pair_code' === $kind ),
					);
				}
			}

			// Fallback when a gateway omits auth_types metadata.
			if ( empty( $auth_types ) ) {
				$is_bot = ( false !== strpos( $slug, '_bot' ) );
				if ( $is_bot ) {
					$base_slug    = preg_replace( '/_bot$/', '', $slug );
					$auth_types[] = array(
						'type'            => 'bot_token',
						'kind'            => 'token',
						'label'           => __( 'Bot token', 'uniom-connect' ),
						'description'     => '',
						'api_endpoint'    => '/platforms/' . rawurlencode( $base_slug ) . '/link/bot',
						'api_body_field'  => 'bot_token',
						'start_method'    => '',
						'resend_endpoint' => '',
						'requires_phone'  => false,
					);
				} else {
					$auth_types[] = array(
						'type'            => 'phone_otp',
						'kind'            => 'otp',
						'label'           => __( 'Phone & OTP code', 'uniom-connect' ),
						'description'     => '',
						'api_endpoint'    => '/platforms/' . rawurlencode( $slug ) . '/link/start',
						'api_body_field'  => 'phone',
						'start_method'    => '',
						'resend_endpoint' => '/platforms/' . rawurlencode( $slug ) . '/link/otp/resend',
						'requires_phone'  => true,
					);
				}
			}

			$out[] = array(
				'slug'        => $slug,
				'label'       => ! empty( $p['display_name'] ) ? sanitize_text_field( (string) $p['display_name'] ) : Uniom_Connect_Woo::platform_display_name( $slug ),
				'icon_url'    => Uniom_Connect_Admin::platform_icon_url( $slug ),
				'description' => ! empty( $p['description'] ) ? sanitize_text_field( (string) $p['description'] ) : '',
				'auth_types'  => $auth_types,
			);
		}

		return $out;
	}

	/**
	 * Classify an auth_type entry into a UI flow kind.
	 *
	 * @param string $type     Raw auth type.
	 * @param string $start_m  Start method hint.
	 * @param string $endpoint Endpoint path.
	 * @return string otp|token|qr|pair_code|redirect
	 */
	private static function classify_auth_kind( $type, $start_m, $endpoint ) {
		$hay = strtolower( $type . ' ' . $start_m . ' ' . $endpoint );
		if ( false !== strpos( $hay, 'qr' ) ) {
			return 'qr';
		}
		if ( false !== strpos( $hay, 'pair' ) ) {
			return 'pair_code';
		}
		if ( false !== strpos( $hay, 'oauth' ) || false !== strpos( $hay, 'redirect' ) ) {
			return 'redirect';
		}
		if ( false !== strpos( $hay, 'bot' ) || false !== strpos( $hay, 'token' ) || false !== strpos( $hay, 'apikey' ) ) {
			return 'token';
		}
		return 'otp';
	}

	/**
	 * Fallback localized label for auth type slugs.
	 *
	 * @param string $type Type slug.
	 * @return string
	 */
	private static function auth_type_label( $type ) {
		switch ( $type ) {
			case 'bot_token':
			case 'token':
				return __( 'Token', 'uniom-connect' );
			case 'qr':
			case 'qr_code':
				return __( 'QR code', 'uniom-connect' );
			case 'pair_code':
				return __( 'Pairing code', 'uniom-connect' );
			case 'oauth':
			case 'redirect':
				return __( 'Browser login', 'uniom-connect' );
			default:
				return __( 'Phone & OTP', 'uniom-connect' );
		}
	}

	/* ---------------------------------------------------------------------
	 * AJAX Handlers.
	 * ------------------------------------------------------------------- */

	public static function ajax_save_gateway() {
		self::guard();
		$gw     = isset( $_POST['api_gateway'] ) ? sanitize_key( wp_unslash( $_POST['api_gateway'] ) ) : 'iran';
		$custom = isset( $_POST['api_base'] ) ? wp_unslash( (string) $_POST['api_base'] ) : '';
		$saved  = self::validate_and_save_gateway( $gw, $custom );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error( array( 'message' => $saved->get_error_message() ) );
		}
		wp_send_json_success(
			array(
				'api_gateway' => Uniom_Connect_Settings::get( 'api_gateway', 'iran' ),
				'api_base'    => $saved,
				'message'     => __( 'Gateway saved.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_send_otp() {
		self::guard();
		$gw     = isset( $_POST['api_gateway'] ) ? sanitize_key( wp_unslash( $_POST['api_gateway'] ) ) : (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
		$custom = isset( $_POST['api_base'] ) ? wp_unslash( (string) $_POST['api_base'] ) : (string) Uniom_Connect_Settings::get( 'api_base', '' );

		// Save gateway preset BEFORE requesting OTP.
		$base = self::validate_and_save_gateway( $gw, $custom );
		if ( is_wp_error( $base ) ) {
			wp_send_json_error( array( 'message' => $base->get_error_message() ) );
		}

		$raw_phone = isset( $_POST['phone'] ) ? wp_unslash( (string) $_POST['phone'] ) : '';
		$phone     = Uniom_Connect_Api::normalize_phone( $raw_phone );
		if ( '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid mobile number (e.g. 09123456789 or +989123456789).', 'uniom-connect' ) ) );
		}

		$res = Uniom_Connect_Account::instance()->send_otp( $phone );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $res ) ) );
		}

		$session = array(
			'phone'     => $phone,
			'client_id' => isset( $res['client_id'] ) ? (string) $res['client_id'] : '',
			'cookies'   => isset( $res['_cookies'] ) && is_array( $res['_cookies'] ) ? $res['_cookies'] : array(),
			'api_base'  => $base,
		);
		set_transient( self::otp_key(), $session, self::SESSION_TTL );

		wp_send_json_success(
			array(
				'phone_masked' => Uniom_Connect_Api::mask_phone( $phone ),
				'expires_in'   => isset( $res['expires_in'] ) ? (int) $res['expires_in'] : 120,
				'message'      => __( 'Verification code sent to your phone.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_verify_otp() {
		self::guard();
		$session = get_transient( self::otp_key() );
		if ( ! is_array( $session ) || empty( $session['phone'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Your verification session expired. Request a new code.', 'uniom-connect' ) ) );
		}

		$otp = isset( $_POST['otp'] ) ? Uniom_Connect_Jalali::to_latin_digits( trim( wp_unslash( (string) $_POST['otp'] ) ) ) : '';
		$otp = preg_replace( '/\D/', '', $otp );
		if ( '' === $otp ) {
			wp_send_json_error( array( 'message' => __( 'Enter the verification code.', 'uniom-connect' ) ) );
		}

		$acct  = Uniom_Connect_Account::instance();
		$login = $acct->login(
			(string) $session['phone'],
			$otp,
			isset( $session['client_id'] ) ? (string) $session['client_id'] : '',
			isset( $session['cookies'] ) && is_array( $session['cookies'] ) ? $session['cookies'] : array()
		);
		if ( is_wp_error( $login ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $login ) ) );
		}

		$auth = array(
			'jwt'     => isset( $login['access_token'] ) ? (string) $login['access_token'] : '',
			'csrf'    => isset( $login['csrf_token'] ) ? (string) $login['csrf_token'] : '',
			'cookies' => isset( $login['_cookies'] ) && is_array( $login['_cookies'] ) ? $login['_cookies'] : array(),
		);

		$pat_res = self::mint_site_pat( $auth, (string) $session['phone'] );
		if ( is_wp_error( $pat_res ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $pat_res ) ) );
		}

		delete_transient( self::otp_key() );

		Uniom_Connect_Settings::set_pat(
			$pat_res['token'],
			array(
				'id'         => $pat_res['id'],
				'expires_at' => $pat_res['expires_at'],
				'phone'      => (string) $session['phone'],
				'user_id'    => isset( $login['user_id'] ) ? (int) $login['user_id'] : 0,
			)
		);

		wp_send_json_success(
			array(
				'phone_masked' => Uniom_Connect_Api::mask_phone( (string) $session['phone'] ),
				'pat_masked'   => Uniom_Connect_Api::mask_secret( $pat_res['token'] ),
				'credentials'  => self::fetch_credentials_summary( $pat_res['token'] ),
				'message'      => __( 'Signed in successfully.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_save_pat() {
		self::guard();
		$gw     = isset( $_POST['api_gateway'] ) ? sanitize_key( wp_unslash( $_POST['api_gateway'] ) ) : (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
		$custom = isset( $_POST['api_base'] ) ? wp_unslash( (string) $_POST['api_base'] ) : (string) Uniom_Connect_Settings::get( 'api_base', '' );

		$base = self::validate_and_save_gateway( $gw, $custom );
		if ( is_wp_error( $base ) ) {
			wp_send_json_error( array( 'message' => $base->get_error_message() ) );
		}

		$pat = isset( $_POST['pat'] ) ? trim( wp_unslash( (string) $_POST['pat'] ) ) : '';
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Paste your Personal Access Token first.', 'uniom-connect' ) ) );
		}

		$me = Uniom_Connect_Account::instance()->get_me( $pat );
		if ( is_wp_error( $me ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $me ) ) );
		}

		$phone   = isset( $me['phone'] ) ? (string) $me['phone'] : ( isset( $me['phone_number'] ) ? (string) $me['phone_number'] : '' );
		$user_id = isset( $me['id'] ) ? (int) $me['id'] : ( isset( $me['user_id'] ) ? (int) $me['user_id'] : 0 );

		Uniom_Connect_Settings::set_pat(
			$pat,
			array(
				'phone'   => $phone,
				'user_id' => $user_id,
			)
		);

		wp_send_json_success(
			array(
				'phone_masked' => Uniom_Connect_Api::mask_phone( $phone ),
				'pat_masked'   => Uniom_Connect_Api::mask_secret( $pat ),
				'credentials'  => self::fetch_credentials_summary( $pat ),
				'message'      => __( 'Token verified and saved.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_platforms() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$res = Uniom_Connect_Account::instance()->get_platforms( $pat );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $res ) ) );
		}

		wp_send_json_success(
			array(
				'platforms'   => self::normalize_platforms( $res ),
				'credentials' => self::fetch_credentials_summary( $pat ),
			)
		);
	}

	public static function ajax_link_start() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$platform        = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$kind            = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'otp';
		$start_method    = isset( $_POST['start_method'] ) ? sanitize_key( wp_unslash( $_POST['start_method'] ) ) : '';
		$endpoint        = isset( $_POST['api_endpoint'] ) ? self::sanitize_api_path( wp_unslash( (string) $_POST['api_endpoint'] ) ) : '';
		$resend_endpoint = isset( $_POST['resend_endpoint'] ) ? self::sanitize_api_path( wp_unslash( (string) $_POST['resend_endpoint'] ) ) : '';
		$allow_duplicate = ! empty( $_POST['allow_duplicate'] );
		$requires_phone  = ! empty( $_POST['requires_phone'] );
		$raw_phone       = isset( $_POST['phone'] ) ? wp_unslash( (string) $_POST['phone'] ) : '';
		$phone           = '' !== trim( $raw_phone ) ? Uniom_Connect_Api::normalize_phone( $raw_phone ) : '';

		if ( '' === $platform ) {
			wp_send_json_error( array( 'message' => __( 'Select a messenger platform.', 'uniom-connect' ) ) );
		}
		if ( ( 'otp' === $kind || $requires_phone ) && '' === $phone ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid mobile number for this messenger.', 'uniom-connect' ) ) );
		}

		$base_platform = preg_replace( '/_bot$/', '', $platform );
		$method        = $start_method;
		if ( '' === $method && 'pair_code' === $kind ) {
			$method = 'pair_code';
		} elseif ( '' === $method && 'qr' === $kind ) {
			$method = 'qr';
		}

		$extra = array();
		if ( '' !== $endpoint ) {
			$extra['endpoint'] = $endpoint;
		}

		$res = Uniom_Connect_Account::instance()->link_start( $pat, $base_platform, $phone, $method, $allow_duplicate, $extra );
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$code = is_array( $data ) && isset( $data['error_code'] ) ? (string) $data['error_code'] : '';
			$msg  = self::format_account_error( $res );

			$is_dup = ( 409 === $http || false !== stripos( $code, 'duplicate' ) || false !== stripos( $msg, 'already linked' ) || false !== stripos( $msg, 'already exists' ) );
			if ( 504 === $http ) {
				wp_send_json_error(
					array(
						'message'      => __( 'The server timed out while starting the link session. Check your connected accounts or try again.', 'uniom-connect' ),
						'can_dup'      => true,
						'status'       => 504,
						'is_duplicate' => false,
					)
				);
			}
			wp_send_json_error(
				array(
					'message'      => $msg,
					'is_duplicate' => $is_dup,
					'can_dup'      => $is_dup,
					'status'       => $http,
				)
			);
		}

		$session_id = isset( $res['session_id'] ) ? (string) $res['session_id'] : '';

		// Direct credential returned immediately.
		$immediate_cid = isset( $res['credential_id'] ) ? (int) $res['credential_id'] : ( isset( $res['id'] ) && empty( $session_id ) && empty( $res['redirect_url'] ) && empty( $res['auth_url'] ) ? (int) $res['id'] : 0 );
		if ( $immediate_cid > 0 && '' === $session_id ) {
			$make_default = empty( Uniom_Connect_Settings::get( 'credential_id' ) ) || ! empty( $_POST['make_default'] );
			$bound        = self::bind_credential( $pat, $immediate_cid, array( 'platform' => $platform, 'phone' => $phone ), $make_default );
			if ( is_wp_error( $bound ) ) {
				wp_send_json_error( array( 'message' => self::format_account_error( $bound ) ) );
			}
			delete_transient( self::link_key() );
			wp_send_json_success(
				array(
					'flow'       => 'connected',
					'credential' => $bound,
					'message'    => __( 'Account connected.', 'uniom-connect' ),
				)
			);
		}

		// Redirect / OAuth flow.
		$redirect_url = '';
		foreach ( array( 'redirect_url', 'auth_url', 'oauth_url', 'login_url', 'url' ) as $uk ) {
			if ( ! empty( $res[ $uk ] ) && is_string( $res[ $uk ] ) && preg_match( '#^https?://#i', $res[ $uk ] ) ) {
				$redirect_url = esc_url_raw( $res[ $uk ] );
				break;
			}
		}

		$qr_data   = '';
		$qr_image  = '';
		if ( ! empty( $res['qr_code'] ) && is_string( $res['qr_code'] ) ) {
			if ( 0 === strpos( $res['qr_code'], 'data:image/' ) ) {
				$qr_image = $res['qr_code'];
			} else {
				$qr_data = $res['qr_code'];
			}
		} elseif ( ! empty( $res['qr_image'] ) && is_string( $res['qr_image'] ) ) {
			$qr_image = $res['qr_image'];
		} elseif ( ! empty( $res['qr'] ) && is_string( $res['qr'] ) ) {
			if ( 0 === strpos( $res['qr'], 'data:image/' ) ) {
				$qr_image = $res['qr'];
			} else {
				$qr_data = $res['qr'];
			}
		}
		if ( '' !== $qr_image && ! preg_match( '#^(data:image/(png|jpeg|webp|gif);base64,|https://)#i', $qr_image ) ) {
			$qr_image = '';
		}

		$pair_code = isset( $res['pair_code'] ) ? (string) $res['pair_code'] : ( isset( $res['pairing_code'] ) ? (string) $res['pairing_code'] : '' );
		$flow      = $kind;
		if ( '' !== $redirect_url ) {
			$flow = 'redirect';
		} elseif ( '' !== $pair_code ) {
			$flow = 'pair_code';
		} elseif ( '' !== $qr_image || '' !== $qr_data ) {
			$flow = 'qr';
		} elseif ( ! empty( $res['password_required'] ) ) {
			$flow = 'password';
		} elseif ( '' !== $session_id && 'otp' === $kind ) {
			$flow = 'otp';
		}

		set_transient(
			self::link_key(),
			array(
				'platform'        => $base_platform,
				'raw_platform'    => $platform,
				'phone'           => $phone,
				'session_id'      => $session_id,
				'allow_duplicate' => $allow_duplicate,
				'resend_endpoint' => $resend_endpoint,
				'make_default'    => ! empty( $_POST['make_default'] ) || empty( Uniom_Connect_Settings::get( 'credential_id' ) ),
				'flow'            => $flow,
			),
			self::SESSION_TTL
		);

		wp_send_json_success(
			array(
				'flow'         => $flow,
				'session_id'   => $session_id,
				'qr_data'      => $qr_data,
				'qr_image'     => $qr_image,
				'pair_code'    => $pair_code,
				'redirect_url' => $redirect_url,
				'instructions' => isset( $res['message'] ) ? sanitize_text_field( (string) $res['message'] ) : ( isset( $res['instructions'] ) ? sanitize_text_field( (string) $res['instructions'] ) : '' ),
				'expires_in'   => isset( $res['expires_in'] ) ? (int) $res['expires_in'] : 180,
				'can_resend'   => ( 'otp' === $flow || '' !== $resend_endpoint ),
			)
		);
	}

	public static function ajax_link_verify() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$session = get_transient( self::link_key() );
		if ( ! is_array( $session ) || empty( $session['session_id'] ) || empty( $session['platform'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Link session expired. Start linking again.', 'uniom-connect' ), 'expired' => true ) );
		}

		$is_password_step = ! empty( $_POST['password_step'] );
		$password         = isset( $_POST['password'] ) ? wp_unslash( (string) $_POST['password'] ) : '';
		$otp              = '';
		// NEVER resend a consumed OTP during the 2FA password step.
		if ( ! $is_password_step && '' === $password ) {
			$raw_otp = isset( $_POST['otp'] ) ? Uniom_Connect_Jalali::to_latin_digits( trim( wp_unslash( (string) $_POST['otp'] ) ) ) : '';
			$otp     = preg_replace( '/\s+/', '', $raw_otp );
		}

		$allow_dup = ! empty( $session['allow_duplicate'] ) || ! empty( $_POST['allow_duplicate'] );

		$res = Uniom_Connect_Account::instance()->link_verify(
			$pat,
			(string) $session['platform'],
			(string) $session['session_id'],
			$otp,
			$password,
			$allow_dup
		);

		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			$http = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$body = is_array( $data ) && isset( $data['body'] ) && is_array( $data['body'] ) ? $data['body'] : array();
			if ( ! empty( $body['password_required'] ) || 'password_required' === ( $data['error_code'] ?? '' ) ) {
				wp_send_json_success(
					array(
						'status'  => 'password_required',
						'message' => __( 'Two-step verification is enabled on this account. Enter your 2FA password.', 'uniom-connect' ),
					)
				);
			}
			if ( 504 === $http ) {
				wp_send_json_error(
					array(
						'message' => __( 'The server timed out while verifying. Check Connected Accounts before retrying.', 'uniom-connect' ),
						'status'  => 504,
					)
				);
			}
			wp_send_json_error( array( 'message' => self::format_account_error( $res ), 'status' => $http ) );
		}

		$status = isset( $res['status'] ) ? sanitize_key( (string) $res['status'] ) : '';
		if ( ! empty( $res['password_required'] ) || 'password_required' === $status ) {
			$session['flow'] = 'password';
			set_transient( self::link_key(), $session, self::SESSION_TTL );
			wp_send_json_success(
				array(
					'status'  => 'password_required',
					'message' => __( 'Two-step verification is enabled on this account. Enter your 2FA password.', 'uniom-connect' ),
				)
			);
		}

		// Still waiting on QR / pair_code scan.
		if ( in_array( $status, array( 'pending', 'waiting', 'scanning', 'created', 'in_progress' ), true ) ) {
			wp_send_json_success(
				array(
					'status'  => 'pending',
					'message' => __( 'Waiting for confirmation in the messenger app…', 'uniom-connect' ),
				)
			);
		}

		$cid = isset( $res['credential_id'] ) ? (int) $res['credential_id'] : ( isset( $res['credential']['id'] ) ? (int) $res['credential']['id'] : ( isset( $res['id'] ) ? (int) $res['id'] : 0 ) );
		if ( $cid <= 0 ) {
			// Treat unexpected response without credential ID as still pending during QR/pair polls.
			if ( in_array( (string) $session['flow'], array( 'qr', 'pair_code', 'redirect' ), true ) ) {
				wp_send_json_success(
					array(
						'status'  => 'pending',
						'message' => __( 'Waiting for confirmation…', 'uniom-connect' ),
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Verification finished without returning an account ID.', 'uniom-connect' ) ) );
		}

		$make_default = ! empty( $session['make_default'] );
		$bound        = self::bind_credential(
			$pat,
			$cid,
			array(
				'platform' => (string) $session['raw_platform'],
				'phone'    => (string) $session['phone'],
			),
			$make_default
		);
		if ( is_wp_error( $bound ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $bound ) ) );
		}

		delete_transient( self::link_key() );

		wp_send_json_success(
			array(
				'status'     => 'connected',
				'credential' => $bound,
				'message'    => __( 'Messenger account connected.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_link_resend() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$session = get_transient( self::link_key() );
		if ( ! is_array( $session ) || empty( $session['session_id'] ) || empty( $session['platform'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Link session expired. Start again.', 'uniom-connect' ) ) );
		}

		$method   = isset( $_POST['method'] ) ? sanitize_key( wp_unslash( $_POST['method'] ) ) : '';
		$endpoint = ! empty( $session['resend_endpoint'] ) ? self::sanitize_api_path( $session['resend_endpoint'] ) : '';

		if ( '' !== $endpoint ) {
			$body = array( 'session_id' => (string) $session['session_id'] );
			if ( '' !== $method ) {
				$body['method'] = $method;
			}
			$res = Uniom_Connect_Account::instance()->request(
				'POST',
				$endpoint,
				array(
					'pat'  => $pat,
					'body' => $body,
				)
			);
		} else {
			$res = Uniom_Connect_Account::instance()->link_otp_resend(
				$pat,
				(string) $session['platform'],
				(string) $session['session_id'],
				$method
			);
		}

		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $res ) ) );
		}

		wp_send_json_success( array( 'message' => __( 'A new verification code was sent.', 'uniom-connect' ) ) );
	}

	public static function ajax_link_bot() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$platform   = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$token      = isset( $_POST['token'] ) ? trim( wp_unslash( (string) $_POST['token'] ) ) : '';
		$endpoint   = isset( $_POST['api_endpoint'] ) ? self::sanitize_api_path( wp_unslash( (string) $_POST['api_endpoint'] ) ) : '';
		$body_field = isset( $_POST['api_body_field'] ) ? sanitize_key( wp_unslash( (string) $_POST['api_body_field'] ) ) : 'bot_token';

		if ( '' === $platform || '' === $token ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid token.', 'uniom-connect' ) ) );
		}

		$res = Uniom_Connect_Account::instance()->link_bot( $pat, $platform, $token, $endpoint, $body_field ? $body_field : 'bot_token' );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $res ) ) );
		}

		$cid = isset( $res['credential_id'] ) ? (int) $res['credential_id'] : ( isset( $res['credential']['id'] ) ? (int) $res['credential']['id'] : ( isset( $res['id'] ) ? (int) $res['id'] : 0 ) );
		if ( $cid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Token was accepted but no account ID was returned.', 'uniom-connect' ) ) );
		}

		$make_default = ! empty( $_POST['make_default'] ) || empty( Uniom_Connect_Settings::get( 'credential_id' ) );
		$bound        = self::bind_credential( $pat, $cid, array( 'platform' => $platform ), $make_default );
		if ( is_wp_error( $bound ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $bound ) ) );
		}

		wp_send_json_success(
			array(
				'status'     => 'connected',
				'credential' => $bound,
				'message'    => __( 'Bot account connected.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_link_cancel() {
		self::guard();
		delete_transient( self::link_key() );
		wp_send_json_success( array( 'cleared' => true ) );
	}

	public static function ajax_select_credential() {
		self::guard();
		$pat = Uniom_Connect_Settings::get_pat();
		if ( '' === $pat ) {
			wp_send_json_error( array( 'message' => __( 'Sign in with your Uniom account first.', 'uniom-connect' ) ) );
		}

		$cid = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		if ( $cid <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Select a connected account.', 'uniom-connect' ) ) );
		}

		$bound = self::bind_credential( $pat, $cid, array(), true );
		if ( is_wp_error( $bound ) ) {
			wp_send_json_error( array( 'message' => self::format_account_error( $bound ) ) );
		}

		delete_transient( self::link_key() );

		wp_send_json_success(
			array(
				'credential' => $bound,
				'message'    => __( 'Account selected as default.', 'uniom-connect' ),
			)
		);
	}

	public static function ajax_finish() {
		self::guard();

		$to_save     = array();
		$index       = get_transient( 'uniom_connect_chat_index' );
		$index       = is_array( $index ) ? $index : array();
		$index_dirty = false;

		$save_dests = ! empty( $_POST['save_destinations'] );

		if ( isset( $_POST['admin_chats'] ) || $save_dests ) {
			$raw   = isset( $_POST['admin_chats'] ) && is_array( $_POST['admin_chats'] ) ? wp_unslash( $_POST['admin_chats'] ) : array();
			$chats = array();
			foreach ( $raw as $item ) {
				if ( is_array( $item ) ) {
					$id    = Uniom_Connect_Api::canonicalize_chat_id( isset( $item['id'] ) ? (string) $item['id'] : '' );
					$label = sanitize_text_field( isset( $item['label'] ) ? (string) $item['label'] : '' );
				} else {
					$id    = Uniom_Connect_Api::canonicalize_chat_id( (string) $item );
					$label = '';
				}
				if ( '' !== $id ) {
					$chats[] = $id;
					if ( '' !== $label ) {
						$index[ $id ] = $label;
						$index_dirty  = true;
					}
				}
			}
			$to_save['admin_chats'] = array_values( array_unique( $chats ) );
		}

		if ( isset( $_POST['default_channels'] ) || $save_dests ) {
			$raw_ch   = isset( $_POST['default_channels'] ) && is_array( $_POST['default_channels'] ) ? wp_unslash( $_POST['default_channels'] ) : array();
			$channels = array();
			foreach ( $raw_ch as $item ) {
				if ( is_array( $item ) ) {
					$id    = Uniom_Connect_Api::canonicalize_chat_id( isset( $item['id'] ) ? (string) $item['id'] : '' );
					$label = sanitize_text_field( isset( $item['label'] ) ? (string) $item['label'] : '' );
				} else {
					$id    = Uniom_Connect_Api::canonicalize_chat_id( (string) $item );
					$label = '';
				}
				if ( '' !== $id ) {
					$channels[] = $id;
					if ( '' !== $label ) {
						$index[ $id ] = $label;
						$index_dirty  = true;
					}
				}
			}
			$channels                    = array_values( array_unique( $channels ) );
			$to_save['default_channels'] = $channels;
			$to_save['default_channel']  = isset( $channels[0] ) ? $channels[0] : '';
		}

		if ( ! empty( $to_save ) ) {
			Uniom_Connect_Settings::set( $to_save );
		}
		if ( $index_dirty ) {
			set_transient( 'uniom_connect_chat_index', $index, 12 * HOUR_IN_SECONDS );
		}

		update_option( 'uniom_connect_wizard_done', 1, false );

		$target = isset( $_POST['next'] ) && 'notifications' === $_POST['next']
			? admin_url( 'admin.php?page=uniom-connect-notifications' )
			: admin_url( 'admin.php?page=uniom-connect&tab=dashboard' );

		wp_send_json_success(
			array(
				'redirect' => $target,
				'message'  => __( 'Setup complete.', 'uniom-connect' ),
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Reusable Link Flow HTML & 3-Step Setup Wizard Renderer.
	 * ------------------------------------------------------------------- */

	/**
	 * Render the dynamic platform picker + OTP/2FA/QR/Pair/Token/Redirect flow UI.
	 * Shared by Wizard Step 2 and Connected Accounts "Add Account" modal.
	 *
	 * @param string $context 'wizard' or 'modal'.
	 */
	public static function render_link_flow( $context = 'wizard' ) {
		$prefix = 'uniom-link-' . sanitize_key( $context );
		?>
		<div class="uniom-link-flow" data-link-flow="<?php echo esc_attr( $context ); ?>">
			<div class="uniom-link-existing" hidden>
				<h3 class="uniom-subheading"><?php esc_html_e( 'Already connected on your Uniom account', 'uniom-connect' ); ?></h3>
				<div class="uniom-cred-grid" data-role="existing-creds"></div>
				<div class="uniom-divider"><span><?php esc_html_e( 'Or link a new account', 'uniom-connect' ); ?></span></div>
			</div>

			<div class="uniom-link-stage" data-stage="pick">
				<div class="uniom-platform-loading" data-role="platforms-loading">
					<span class="spinner is-active" aria-hidden="true"></span>
					<span><?php esc_html_e( 'Loading available messengers…', 'uniom-connect' ); ?></span>
				</div>
				<div class="uniom-platform-grid" data-role="platform-grid" hidden></div>
				<div class="uniom-inline-msg" data-role="platform-error" role="alert" hidden></div>
				<button type="button" class="button" data-action="reload-platforms" hidden><?php esc_html_e( 'Retry loading platforms', 'uniom-connect' ); ?></button>
			</div>

			<div class="uniom-link-stage" data-stage="configure" hidden>
				<button type="button" class="button-link uniom-back-link" data-action="link-back">
					<?php echo is_rtl() ? '&rarr;' : '&larr;'; ?> <?php esc_html_e( 'Choose another messenger', 'uniom-connect' ); ?>
				</button>

				<div class="uniom-selected-platform" data-role="selected-platform"></div>

				<div class="uniom-auth-type-picker" data-role="auth-types" hidden>
					<label for="<?php echo esc_attr( $prefix ); ?>-auth-type"><?php esc_html_e( 'Connection method', 'uniom-connect' ); ?></label>
					<select id="<?php echo esc_attr( $prefix ); ?>-auth-type" data-role="auth-type-select"></select>
					<p class="description" data-role="auth-type-desc"></p>
				</div>

				<div class="uniom-link-panel" data-panel="otp" hidden>
					<div class="uniom-field">
						<label for="<?php echo esc_attr( $prefix ); ?>-phone"><?php esc_html_e( 'Mobile number', 'uniom-connect' ); ?></label>
						<input type="tel" id="<?php echo esc_attr( $prefix ); ?>-phone" data-role="link-phone" dir="ltr" class="regular-text" placeholder="+989123456789" autocomplete="tel" />
						<p class="description"><?php esc_html_e( 'Enter the phone number registered on this messenger.', 'uniom-connect' ); ?></p>
					</div>
					<div class="uniom-field uniom-allow-dup-wrap" data-role="dup-wrap" hidden>
						<label for="<?php echo esc_attr( $prefix ); ?>-dup">
							<input type="checkbox" id="<?php echo esc_attr( $prefix ); ?>-dup" data-role="allow-duplicate" value="1" />
							<?php esc_html_e( 'Allow linking a separate session for this same phone number', 'uniom-connect' ); ?>
						</label>
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" data-action="link-start"><?php esc_html_e( 'Send code', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="otp-verify" hidden>
					<div class="uniom-field">
						<label for="<?php echo esc_attr( $prefix ); ?>-otp"><?php esc_html_e( 'Verification code', 'uniom-connect' ); ?></label>
						<input type="text" id="<?php echo esc_attr( $prefix ); ?>-otp" data-role="link-otp" dir="ltr" inputmode="numeric" autocomplete="one-time-code" class="regular-text" placeholder="12345" />
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" data-action="link-verify-otp"><?php esc_html_e( 'Verify & connect', 'uniom-connect' ); ?></button>
						<button type="button" class="button" data-action="link-resend"><?php esc_html_e( 'Resend code', 'uniom-connect' ); ?></button>
						<button type="button" class="button-link" data-action="link-cancel"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="password" hidden>
					<p class="uniom-note"><?php esc_html_e( 'Your login code was accepted. Enter your two-step verification (2FA) password to finish connecting.', 'uniom-connect' ); ?></p>
					<div class="uniom-field">
						<label for="<?php echo esc_attr( $prefix ); ?>-2fa"><?php esc_html_e( 'Two-step verification password', 'uniom-connect' ); ?></label>
						<input type="password" id="<?php echo esc_attr( $prefix ); ?>-2fa" data-role="link-password" dir="ltr" autocomplete="current-password" class="regular-text" />
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" data-action="link-verify-password"><?php esc_html_e( 'Submit password', 'uniom-connect' ); ?></button>
						<button type="button" class="button-link" data-action="link-cancel"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="token" hidden>
					<div class="uniom-field">
						<label for="<?php echo esc_attr( $prefix ); ?>-token"><?php esc_html_e( 'Bot or access token', 'uniom-connect' ); ?></label>
						<input type="password" id="<?php echo esc_attr( $prefix ); ?>-token" data-role="link-token" dir="ltr" autocomplete="off" class="regular-text" placeholder="123456:ABC..." />
						<p class="description"><?php esc_html_e( 'Stored encrypted using your WordPress security keys.', 'uniom-connect' ); ?></p>
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" data-action="link-submit-bot"><?php esc_html_e( 'Connect bot', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="qr" hidden>
					<div class="uniom-qr-box">
						<img src="" alt="<?php esc_attr_e( 'QR code for messenger login', 'uniom-connect' ); ?>" class="uniom-qr-img" data-role="qr-img" hidden />
						<code class="uniom-qr-text" data-role="qr-data" dir="ltr" hidden></code>
						<div class="uniom-pair-code" data-role="pair-code" dir="ltr" hidden></div>
					</div>
					<p class="description" data-role="qr-instructions"></p>
					<p class="uniom-poll-status" data-role="poll-status">
						<span class="spinner is-active" aria-hidden="true"></span>
						<span><?php esc_html_e( 'Waiting for confirmation…', 'uniom-connect' ); ?></span>
					</p>
					<div class="uniom-actions-row">
						<button type="button" class="button" data-action="link-poll-now"><?php esc_html_e( 'Check status now', 'uniom-connect' ); ?></button>
						<button type="button" class="button-link" data-action="link-cancel"><?php esc_html_e( 'Stop & cancel', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="redirect" hidden>
					<p class="description" data-role="redirect-instructions"></p>
					<div class="uniom-actions-row">
						<a href="#" target="_blank" rel="noopener noreferrer" class="button button-primary" data-role="redirect-btn"><?php esc_html_e( 'Continue in browser', 'uniom-connect' ); ?></a>
						<button type="button" class="button" data-action="link-poll-now"><?php esc_html_e( 'I finished authorization', 'uniom-connect' ); ?></button>
						<button type="button" class="button-link" data-action="link-cancel"><?php esc_html_e( 'Cancel', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-link-panel" data-panel="start-non-otp" hidden>
					<div class="uniom-field" data-role="optional-phone-wrap" hidden>
						<label for="<?php echo esc_attr( $prefix ); ?>-opt-phone"><?php esc_html_e( 'Mobile number', 'uniom-connect' ); ?></label>
						<input type="tel" id="<?php echo esc_attr( $prefix ); ?>-opt-phone" data-role="link-opt-phone" dir="ltr" class="regular-text" placeholder="+989123456789" />
					</div>
					<p class="description" data-role="start-non-otp-desc"></p>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" data-action="link-start-alt"><?php esc_html_e( 'Start connection', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-inline-msg" data-role="link-feedback" role="alert" hidden></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the 3-step Setup Wizard inside the admin shell.
	 */
	public static function render() {
		$has_pat   = Uniom_Connect_Account::has_pat();
		$cred_id   = (int) Uniom_Connect_Settings::get( 'credential_id', 0 );
		$gw        = (string) Uniom_Connect_Settings::get( 'api_gateway', 'iran' );
		$api_base  = (string) Uniom_Connect_Settings::get( 'api_base', Uniom_Connect_Settings::GATEWAY_IRAN );
		$init_step = 1;
		if ( $has_pat && $cred_id > 0 ) {
			$init_step = 3;
		} elseif ( $has_pat ) {
			$init_step = 2;
		}

		$s1 = Uniom_Connect_Jalali::localize_digits( '1' );
		$s2 = Uniom_Connect_Jalali::localize_digits( '2' );
		$s3 = Uniom_Connect_Jalali::localize_digits( '3' );

		$admin_chats = (array) Uniom_Connect_Settings::get( 'admin_chats', array() );
		$chat_items  = array();
		foreach ( $admin_chats as $cid ) {
			$chat_items[] = array(
				'id'    => (string) $cid,
				'label' => Uniom_Connect_Events::chat_label( (string) $cid ),
			);
		}

		$default_channels = method_exists( 'Uniom_Connect_Settings', 'default_channels' )
			? (array) Uniom_Connect_Settings::default_channels()
			: array_filter( array( (string) Uniom_Connect_Settings::get( 'default_channel', '' ) ) );
		$channel_items    = array();
		foreach ( $default_channels as $ch_id ) {
			$ch_id = (string) $ch_id;
			if ( '' === $ch_id ) {
				continue;
			}
			$channel_items[] = array(
				'id'    => $ch_id,
				'label' => Uniom_Connect_Events::chat_label( $ch_id ),
			);
		}
		?>
		<div class="uniom-wizard" id="uniom-wizard" data-initial-step="<?php echo esc_attr( $init_step ); ?>">
			<ol class="uniom-steps" aria-label="<?php esc_attr_e( 'Setup steps', 'uniom-connect' ); ?>">
				<li data-step="1" class="<?php echo 1 === $init_step ? 'is-active' : ( $init_step > 1 ? 'is-done' : '' ); ?>">
					<span class="uniom-step-num"><?php echo esc_html( $s1 ); ?></span>
					<span class="uniom-step-title"><?php esc_html_e( 'Sign in', 'uniom-connect' ); ?></span>
				</li>
				<li data-step="2" class="<?php echo 2 === $init_step ? 'is-active' : ( $init_step > 2 ? 'is-done' : '' ); ?>">
					<span class="uniom-step-num"><?php echo esc_html( $s2 ); ?></span>
					<span class="uniom-step-title"><?php esc_html_e( 'Connect messenger', 'uniom-connect' ); ?></span>
				</li>
				<li data-step="3" class="<?php echo 3 === $init_step ? 'is-active' : ''; ?>">
					<span class="uniom-step-num"><?php echo esc_html( $s3 ); ?></span>
					<span class="uniom-step-title"><?php esc_html_e( 'Ready', 'uniom-connect' ); ?></span>
				</li>
			</ol>

			<!-- Step 1: Sign In -->
			<section class="uniom-card uniom-wizard-panel" data-step-panel="1" <?php echo 1 !== $init_step ? 'hidden' : ''; ?>>
				<h2><?php esc_html_e( 'Connect your Uniom account', 'uniom-connect' ); ?></h2>
				<p class="uniom-muted-text"><?php esc_html_e( 'Select your gateway region, then sign in with your phone number or paste an existing Personal Access Token.', 'uniom-connect' ); ?></p>

				<fieldset class="uniom-fieldset">
					<legend><?php esc_html_e( 'Gateway server', 'uniom-connect' ); ?></legend>
					<div class="uniom-gateway-grid">
						<label class="uniom-gw-option" for="uniom-wiz-gw-iran">
							<input type="radio" id="uniom-wiz-gw-iran" name="uniom_wiz_gateway" value="iran" <?php checked( $gw, 'iran' ); ?> />
							<span>
								<strong><?php esc_html_e( 'Iran', 'uniom-connect' ); ?></strong>
								<code dir="ltr">api.uniom.ir</code>
							</span>
						</label>
						<label class="uniom-gw-option" for="uniom-wiz-gw-intl">
							<input type="radio" id="uniom-wiz-gw-intl" name="uniom_wiz_gateway" value="intl" <?php checked( $gw, 'intl' ); ?> />
							<span>
								<strong><?php esc_html_e( 'International', 'uniom-connect' ); ?></strong>
								<code dir="ltr">api.uniomi.ir</code>
							</span>
						</label>
						<label class="uniom-gw-option" for="uniom-wiz-gw-custom">
							<input type="radio" id="uniom-wiz-gw-custom" name="uniom_wiz_gateway" value="custom" <?php checked( $gw, 'custom' ); ?> />
							<span>
								<strong><?php esc_html_e( 'Custom', 'uniom-connect' ); ?></strong>
								<small><?php esc_html_e( 'Self-hosted HTTPS', 'uniom-connect' ); ?></small>
							</span>
						</label>
					</div>
					<div class="uniom-field" id="uniom-wiz-custom-url-wrap" <?php echo 'custom' !== $gw ? 'hidden' : ''; ?>>
						<label for="uniom-wiz-api-base"><?php esc_html_e( 'Custom HTTPS gateway URL', 'uniom-connect' ); ?></label>
						<input type="url" id="uniom-wiz-api-base" class="regular-text" dir="ltr" value="<?php echo esc_attr( 'custom' === $gw ? $api_base : '' ); ?>" placeholder="https://api.example.com" />
					</div>
				</fieldset>

				<div class="uniom-segmented" role="tablist" aria-label="<?php esc_attr_e( 'Sign-in method', 'uniom-connect' ); ?>">
					<button type="button" role="tab" aria-selected="true" aria-controls="uniom-wiz-auth-otp" class="uniom-seg-btn is-active" data-auth-mode="otp"><?php esc_html_e( 'Phone & OTP', 'uniom-connect' ); ?></button>
					<button type="button" role="tab" aria-selected="false" aria-controls="uniom-wiz-auth-pat" class="uniom-seg-btn" data-auth-mode="pat"><?php esc_html_e( 'Use existing token (PAT)', 'uniom-connect' ); ?></button>
				</div>

				<div id="uniom-wiz-auth-otp" role="tabpanel" class="uniom-auth-pane">
					<div class="uniom-field">
						<label for="uniom-wiz-phone"><?php esc_html_e( 'Uniom phone number', 'uniom-connect' ); ?></label>
						<input type="tel" id="uniom-wiz-phone" class="regular-text" dir="ltr" placeholder="09123456789" autocomplete="tel" />
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" id="uniom-wiz-send-otp"><?php esc_html_e( 'Send login code', 'uniom-connect' ); ?></button>
					</div>

					<div id="uniom-wiz-otp-row" class="uniom-otp-verify-row" hidden>
						<div class="uniom-field">
							<label for="uniom-wiz-otp"><?php esc_html_e( 'Login code', 'uniom-connect' ); ?></label>
							<input type="text" id="uniom-wiz-otp" class="regular-text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" placeholder="123456" />
						</div>
						<div class="uniom-actions-row">
							<button type="button" class="button button-primary" id="uniom-wiz-verify-otp"><?php esc_html_e( 'Sign in & continue', 'uniom-connect' ); ?></button>
							<button type="button" class="button" id="uniom-wiz-resend-otp"><?php esc_html_e( 'Send another code', 'uniom-connect' ); ?></button>
						</div>
					</div>
				</div>

				<div id="uniom-wiz-auth-pat" role="tabpanel" class="uniom-auth-pane" hidden>
					<div class="uniom-field">
						<label for="uniom-wiz-pat"><?php esc_html_e( 'Personal Access Token (PAT)', 'uniom-connect' ); ?></label>
						<input type="password" id="uniom-wiz-pat" class="regular-text" dir="ltr" autocomplete="off" placeholder="pat_..." />
						<p class="description"><?php esc_html_e( 'Create a token with credentials, api_keys, bot, webhooks, and billing read scopes in your Uniom dashboard.', 'uniom-connect' ); ?></p>
					</div>
					<div class="uniom-actions-row">
						<button type="button" class="button button-primary" id="uniom-wiz-save-pat"><?php esc_html_e( 'Verify token & continue', 'uniom-connect' ); ?></button>
					</div>
				</div>

				<div class="uniom-inline-msg" id="uniom-wiz-step1-msg" role="alert" hidden></div>
				<p class="uniom-skip-row">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=uniom-connect&tab=dashboard&skip_wizard=1' ) ); ?>"><?php esc_html_e( 'Skip setup for now', 'uniom-connect' ); ?></a>
				</p>
			</section>

			<!-- Step 2: Connect Messenger -->
			<section class="uniom-card uniom-wizard-panel" data-step-panel="2" <?php echo 2 !== $init_step ? 'hidden' : ''; ?>>
				<h2><?php esc_html_e( 'Connect a messenger account', 'uniom-connect' ); ?></h2>
				<p class="uniom-muted-text"><?php esc_html_e( 'Pick an already linked account or connect a new messenger (Eitaa, Bale, Soroush+, Rubika, Telegram, WhatsApp, and more).', 'uniom-connect' ); ?></p>

				<?php self::render_link_flow( 'wizard' ); ?>

				<div class="uniom-wizard-footer">
					<button type="button" class="button" data-wiz-goto="1"><?php echo is_rtl() ? '&rarr;' : '&larr;'; ?> <?php esc_html_e( 'Back', 'uniom-connect' ); ?></button>
					<?php if ( $cred_id > 0 ) : ?>
						<button type="button" class="button button-primary" data-wiz-goto="3"><?php esc_html_e( 'Continue', 'uniom-connect' ); ?> <?php echo is_rtl() ? '&larr;' : '&rarr;'; ?></button>
					<?php endif; ?>
				</div>
			</section>

			<!-- Step 3: Ready -->
			<section class="uniom-card uniom-wizard-panel" data-step-panel="3" <?php echo 3 !== $init_step ? 'hidden' : ''; ?>>
				<div class="uniom-ready-head">
					<span class="uniom-ready-check" aria-hidden="true">&#10003;</span>
					<div>
						<h2><?php esc_html_e( 'Your store is connected', 'uniom-connect' ); ?></h2>
						<p class="uniom-muted-text"><?php esc_html_e( 'Choose where team notifications and post/product broadcasts should go (optional), then open your dashboard or fine-tune events.', 'uniom-connect' ); ?></p>
					</div>
				</div>

				<div class="uniom-default-summary" id="uniom-wiz-summary">
					<?php
					$def_plat = (string) Uniom_Connect_Settings::get( 'credential_platform', '' );
					$def_name = (string) Uniom_Connect_Settings::get( 'bot_identity', '' );
					$def_ph   = (string) Uniom_Connect_Settings::get( 'credential_phone', '' );
					$def_icon = Uniom_Connect_Admin::platform_icon_url( $def_plat );
					?>
					<?php if ( $cred_id > 0 ) : ?>
						<div class="uniom-account-pill">
							<?php if ( $def_icon ) : ?>
								<img src="<?php echo esc_url( $def_icon ); ?>" alt="" width="24" height="24" />
							<?php endif; ?>
							<strong><?php echo esc_html( Uniom_Connect_Woo::platform_display_name( $def_plat ) ); ?></strong>
							<span dir="ltr" class="uniom-bidi-ltr"><?php echo esc_html( $def_name ? $def_name : Uniom_Connect_Api::mask_phone( $def_ph ) ); ?></span>
							<span class="uniom-badge is-ok"><?php esc_html_e( 'Default', 'uniom-connect' ); ?></span>
						</div>
					<?php endif; ?>
				</div>

				<div class="uniom-field uniom-field-spaced">
					<label for="uniom-wiz-admin-picker-input"><?php esc_html_e( 'Default team chat destination (optional)', 'uniom-connect' ); ?></label>
					<p class="description"><?php esc_html_e( 'Order alerts and store updates will be sent here. You can change or override this per event later.', 'uniom-connect' ); ?></p>
					<div class="uniom-chat-picker" data-picker-id="wizard-admin" data-credential-id="<?php echo esc_attr( $cred_id ); ?>" data-initial="<?php echo esc_attr( wp_json_encode( $chat_items ) ); ?>" data-input-name="wizard_admin_chats[]">
						<div class="uniom-chip-list" data-role="chips"></div>
						<div class="uniom-picker-controls">
							<input type="text" id="uniom-wiz-admin-picker-input" data-role="manual-input" dir="auto" class="regular-text" placeholder="<?php esc_attr_e( '@channel, +989123456789, or chat ID', 'uniom-connect' ); ?>" />
							<button type="button" class="button" data-action="add-manual"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
							<button type="button" class="button" data-action="browse-dialogs"><?php esc_html_e( 'Browse chats', 'uniom-connect' ); ?></button>
						</div>
						<div class="uniom-picker-dropdown" data-role="dropdown" hidden></div>
					</div>
				</div>

				<div class="uniom-field uniom-field-spaced">
					<label for="uniom-wiz-channel-picker-input"><?php esc_html_e( 'Default broadcast channels for posts & products (optional)', 'uniom-connect' ); ?></label>
					<p class="description"><?php esc_html_e( 'New WordPress posts and WooCommerce products can be published here automatically or with one click from the editor.', 'uniom-connect' ); ?></p>
					<div class="uniom-chat-picker" data-picker-id="wizard-channels" data-prefer-channels="1" data-credential-id="<?php echo esc_attr( $cred_id ); ?>" data-initial="<?php echo esc_attr( wp_json_encode( $channel_items ) ); ?>" data-input-name="wizard_default_channels[]">
						<div class="uniom-chip-list" data-role="chips"></div>
						<div class="uniom-picker-controls">
							<input type="text" id="uniom-wiz-channel-picker-input" data-role="manual-input" dir="auto" class="regular-text" placeholder="<?php esc_attr_e( '@yourchannel or channel ID', 'uniom-connect' ); ?>" />
							<button type="button" class="button" data-action="add-manual"><?php esc_html_e( 'Add', 'uniom-connect' ); ?></button>
							<button type="button" class="button" data-action="browse-dialogs"><?php esc_html_e( 'Browse channels', 'uniom-connect' ); ?></button>
						</div>
						<div class="uniom-picker-dropdown" data-role="dropdown" hidden></div>
					</div>
				</div>

				<div class="uniom-inline-msg" id="uniom-wiz-step3-msg" role="alert" hidden></div>

				<div class="uniom-wizard-footer">
					<button type="button" class="button" data-wiz-goto="2"><?php echo is_rtl() ? '&rarr;' : '&larr;'; ?> <?php esc_html_e( 'Connect another account', 'uniom-connect' ); ?></button>
					<div class="uniom-actions-row">
						<button type="button" class="button" id="uniom-wiz-finish-notifs"><?php esc_html_e( 'Configure notifications', 'uniom-connect' ); ?></button>
						<button type="button" class="button button-primary" id="uniom-wiz-finish"><?php esc_html_e( 'Finish setup', 'uniom-connect' ); ?></button>
					</div>
				</div>
			</section>
		</div>
		<?php
	}
}
