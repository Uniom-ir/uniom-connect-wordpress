<?php
/**
 * Uniom Bot API client (aligned with Uniom API 1.0.42 — 98 methods + RFC 9110 files).
 *
 * Key upgrades in 3.0.0:
 *  - Per-credential key routing via for_credential($id)
 *  - Idempotency-Key header on eligible write methods (no duplicate sends/double billing)
 *  - No blocking sleep() retries inside interactive PHP requests
 *  - HTTP 504 & ReadTimeout classified as outcome_unknown on send* calls
 *  - Strict +E.164 phone normalization with Persian/Arabic digit conversion
 *  - Proper phone & secret masking / scrubbing
 *  - Gateway capability discovery via /openapi.json (cached 6h)
 *  - Full media upload (multipart/form-data), reactions, polls, history, states, read receipts
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Api {

	/** @var Uniom_Connect_Api|null */
	private static $instance = null;

	/** @var string */
	private $api_key = '';

	/** @var int */
	private $credential_id = 0;

	/** @var string|null */
	private $last_error = null;

	/** Write methods excluded from Idempotency-Key per Uniom 1.0.42 spec. */
	private static $non_idempotent_methods = array(
		'createCall',
		'joinCall',
		'leaveCall',
		'editMessageReplyMarkup',
		'sendChatAction',
	);

	/** Read-only methods where Idempotency-Key is never attached. */
	private static $write_prefixes = array(
		'send',
		'edit',
		'delete',
		'forward',
		'copy',
		'pin',
		'unpin',
		'set',
		'vote',
		'stop',
		'mark',
		'join',
		'leave',
		'create',
		'update',
		'add',
		'remove',
		'ban',
		'unban',
		'restrict',
		'promote',
		'approve',
		'decline',
		'block',
		'unblock',
		'import',
		'revoke',
		'export',
	);

	/**
	 * Singleton using default account key.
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
	 * Clone bound to a specific API key string.
	 *
	 * @param string $api_key Key string.
	 * @return self
	 */
	public function with_key( $api_key = '' ) {
		$clone          = clone $this;
		$clone->api_key = (string) $api_key;
		return $clone;
	}

	/**
	 * Clone bound to a specific linked credential ID (falls back to default key).
	 *
	 * @param int $credential_id Credential ID.
	 * @return self
	 */
	public static function for_credential( $credential_id = 0 ) {
		$clone                = new self();
		$clone->credential_id = (int) $credential_id;
		$clone->api_key       = Uniom_Connect_Settings::get_credential_api_key( $credential_id, true );
		return $clone;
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
	 * Resolve effective API key without mutating the singleton.
	 *
	 * @return string
	 */
	private function resolve_key() {
		if ( '' !== $this->api_key ) {
			return $this->api_key;
		}
		return Uniom_Connect_Settings::get_credential_api_key( $this->credential_id, true );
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

	/* ---------------------------------------------------------------------
	 * Circuit breaker.
	 * ------------------------------------------------------------------- */

	private function circuit() {
		$state = get_transient( 'uniom_connect_circuit' );
		return is_array( $state ) ? $state : array( 'failures' => 0, 'open_until' => 0 );
	}

	private function set_circuit( $state ) {
		set_transient( 'uniom_connect_circuit', $state, 10 * MINUTE_IN_SECONDS );
	}

	public function circuit_open() {
		$c = $this->circuit();
		return ! empty( $c['open_until'] ) && (int) $c['open_until'] > time();
	}

	private function record_call( $failure ) {
		$c = $this->circuit();
		if ( $failure ) {
			$c['failures'] = (int) $c['failures'] + 1;
			if ( $c['failures'] >= 5 ) {
				$c['open_until'] = time() + 2 * MINUTE_IN_SECONDS;
				$c['failures']   = 0;
			}
		} else {
			$c = array( 'failures' => 0, 'open_until' => 0 );
		}
		$this->set_circuit( $c );
	}

	/* ---------------------------------------------------------------------
	 * Core request & multipart upload helpers.
	 * ------------------------------------------------------------------- */

	private function is_idempotent_eligible( $method ) {
		if ( in_array( $method, self::$non_idempotent_methods, true ) ) {
			return false;
		}
		foreach ( self::$write_prefixes as $prefix ) {
			if ( 0 === strpos( $method, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	private function is_send_method( $method ) {
		return 0 === strpos( (string) $method, 'send' ) && 'sendChatAction' !== $method;
	}

	/**
	 * Call a Bot API method via JSON POST.
	 *
	 * @param string $method Method name (e.g. sendMessage).
	 * @param array  $params JSON payload.
	 * @param array  $opts   timeout, bypass_circuit, idempotency_key.
	 * @return array|WP_Error Decoded `result` field (array/bool/scalar wrapped cleanly).
	 */
	public function call( $method, $params = array(), $opts = array() ) {
		$this->last_error = null;

		$key = $this->resolve_key();
		if ( '' === $key ) {
			return new WP_Error( 'uniom_no_key', __( 'No Uniom API key is configured. Finish setup first.', 'uniom-connect' ) );
		}

		$opts = wp_parse_args(
			$opts,
			array(
				'timeout'         => 20,
				'bypass_circuit'  => false,
				'idempotency_key' => '',
			)
		);

		if ( ! $opts['bypass_circuit'] && $this->circuit_open() ) {
			return new WP_Error(
				'uniom_circuit_open',
				__( 'Sending is temporarily paused after repeated server errors. It will resume automatically shortly.', 'uniom-connect' ),
				array( 'retryable' => true )
			);
		}

		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);

		if ( '' !== $opts['idempotency_key'] && $this->is_idempotent_eligible( $method ) ) {
			$idem = preg_replace( '/[^\x21-\x7E]/', '', (string) $opts['idempotency_key'] );
			if ( strlen( $idem ) >= 1 ) {
				$headers['Idempotency-Key'] = substr( $idem, 0, 128 );
			}
		}

		$url      = $this->base_url() . '/bot' . rawurlencode( $key ) . '/' . rawurlencode( $method );
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => (int) $opts['timeout'],
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( $params ? $params : new stdClass() ),
			)
		);

		return $this->parse_response( $method, $response );
	}

	/**
	 * Call a Bot API method via multipart/form-data (file uploads).
	 *
	 * @param string $method     Bot API method (sendPhoto, sendDocument, sendVoice, ...).
	 * @param array  $fields     Scalar form fields.
	 * @param array  $file_field [ 'field' => 'photo', 'path' => '/tmp/...', 'name' => 'img.jpg', 'mime' => 'image/jpeg' ].
	 * @param array  $opts       timeout, idempotency_key.
	 * @return array|WP_Error
	 */
	public function call_multipart( $method, $fields, $file_field, $opts = array() ) {
		$this->last_error = null;

		$key = $this->resolve_key();
		if ( '' === $key ) {
			return new WP_Error( 'uniom_no_key', __( 'No Uniom API key is configured. Finish setup first.', 'uniom-connect' ) );
		}

		if ( empty( $file_field['path'] ) || ! is_readable( $file_field['path'] ) ) {
			return new WP_Error( 'uniom_file_missing', __( 'Uploaded file could not be read.', 'uniom-connect' ) );
		}

		$boundary = '----UniomBoundary' . wp_generate_password( 20, false, false );
		$body     = '';

		foreach ( $fields as $k => $v ) {
			if ( null === $v || '' === $v ) {
				continue;
			}
			$val   = is_array( $v ) ? wp_json_encode( $v ) : (string) $v;
			$body .= "--{$boundary}\r\n";
			$body .= 'Content-Disposition: form-data; name="' . str_replace( '"', '', (string) $k ) . "\"\r\n\r\n";
			$body .= $val . "\r\n";
		}

		$fname = sanitize_file_name( ! empty( $file_field['name'] ) ? $file_field['name'] : basename( $file_field['path'] ) );
		$mime  = ! empty( $file_field['mime'] ) ? preg_replace( '/[^a-z0-9\/\.\+\-]/i', '', $file_field['mime'] ) : 'application/octet-stream';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$bytes = file_get_contents( $file_field['path'] );
		if ( false === $bytes ) {
			return new WP_Error( 'uniom_file_read', __( 'Failed to read upload bytes.', 'uniom-connect' ) );
		}

		$body .= "--{$boundary}\r\n";
		$body .= 'Content-Disposition: form-data; name="' . str_replace( '"', '', $file_field['field'] ) . '"; filename="' . $fname . "\"\r\n";
		$body .= "Content-Type: {$mime}\r\n\r\n";
		$body .= $bytes . "\r\n";
		$body .= "--{$boundary}--\r\n";

		$headers = array(
			'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
			'Accept'       => 'application/json',
		);

		if ( ! empty( $opts['idempotency_key'] ) && $this->is_idempotent_eligible( $method ) ) {
			$idem = preg_replace( '/[^\x21-\x7E]/', '', (string) $opts['idempotency_key'] );
			if ( strlen( $idem ) >= 1 ) {
				$headers['Idempotency-Key'] = substr( $idem, 0, 128 );
			}
		}

		$url      = $this->base_url() . '/bot' . rawurlencode( $key ) . '/' . rawurlencode( $method );
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => isset( $opts['timeout'] ) ? (int) $opts['timeout'] : 50,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => $body,
			)
		);

		return $this->parse_response( $method, $response );
	}

	/**
	 * Parse Bot API response and classify transient vs permanent vs 504/timeout errors.
	 *
	 * @param string         $method   Method called.
	 * @param array|WP_Error $response wp_remote_post return value.
	 * @return array|WP_Error
	 */
	private function parse_response( $method, $response ) {
		if ( is_wp_error( $response ) ) {
			$msg        = self::scrub_secrets( $response->get_error_message() );
			$is_timeout = ( false !== stripos( $msg, 'timed out' ) || false !== stripos( $msg, 'curl error 28' ) );
			$unknown    = $is_timeout && $this->is_send_method( $method );
			$this->record_call( true );
			$this->last_error = $msg;
			return new WP_Error(
				'uniom_transport',
				$msg,
				array(
					'status'          => 0,
					'retryable'       => ! $unknown,
					'outcome_unknown' => $unknown,
				)
			);
		}

		$code        = (int) wp_remote_retrieve_response_code( $response );
		$raw         = (string) wp_remote_retrieve_body( $response );
		$data        = '' !== $raw ? json_decode( $raw, true ) : array();
		$retry_hdr   = wp_remote_retrieve_header( $response, 'retry-after' );
		$retry_after = is_numeric( $retry_hdr ) ? (int) $retry_hdr : (int) ( $data['parameters']['retry_after'] ?? 0 );

		// HTTP 504 on send* = gateway timeout, outcome unknown: do NOT auto-retry.
		if ( 504 === $code && $this->is_send_method( $method ) ) {
			$this->record_call( true );
			$desc             = __( 'Delivery outcome unknown (gateway timeout). Not retried automatically to avoid duplicate messages.', 'uniom-connect' );
			$this->last_error = $desc;
			return new WP_Error(
				'uniom_timeout_unknown',
				$desc,
				array(
					'status'          => 504,
					'retryable'       => false,
					'outcome_unknown' => true,
				)
			);
		}

		// Rate limit or transient 5xx.
		if ( in_array( $code, array( 429, 500, 502, 503, 504 ), true ) ) {
			$this->record_call( 429 !== $code );
			$desc = is_array( $data ) && ! empty( $data['description'] )
				? self::scrub_secrets( (string) $data['description'] )
				/* translators: %d: HTTP status code */
				: sprintf( __( 'Temporary Uniom server error (HTTP %d).', 'uniom-connect' ), $code );
			$this->last_error = $desc;
			return new WP_Error(
				'uniom_api_error',
				$desc,
				array(
					'status'      => $code,
					'retryable'   => true,
					'retry_after' => max( 0, $retry_after ),
				)
			);
		}

		if ( ! is_array( $data ) || empty( $data['ok'] ) ) {
			$this->record_call( $code >= 500 );
			$err_code = isset( $data['error_code'] ) ? (int) $data['error_code'] : $code;
			$desc     = isset( $data['description'] )
				? self::scrub_secrets( (string) $data['description'] )
				/* translators: %d: error code */
				: sprintf( __( 'Uniom API error (HTTP %d).', 'uniom-connect' ), $code );
			$this->last_error = $desc;
			return new WP_Error(
				'uniom_api_error',
				$desc,
				array(
					'status'      => $err_code,
					'retryable'   => false,
					'retry_after' => max( 0, $retry_after ),
					'body'        => is_array( $data ) ? $data : array(),
				)
			);
		}

		$this->record_call( false );
		if ( array_key_exists( 'result', $data ) ) {
			return is_array( $data['result'] ) ? $data['result'] : array( 'value' => $data['result'] );
		}
		return $data;
	}

	/* ---------------------------------------------------------------------
	 * Gateway capability discovery (Uniom 1.0.42 OpenAPI).
	 * ------------------------------------------------------------------- */

	/**
	 * Probe {base}/openapi.json (cached 6h) to detect supported methods dynamically.
	 *
	 * @param bool $force Refresh cache.
	 * @return array
	 */
	public function discover_capabilities( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( 'uniom_connect_capabilities' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$caps = array(
			'version'          => '',
			'reactions'        => true,
			'polls_vote'       => true,
			'polls_stop'       => true,
			'resolve_username' => true,
			'chat_avatars'     => true,
			'copy_message'     => true,
			'delete_messages'  => true,
			'search_messages'  => true,
			'message_states'   => true,
		);

		$res = wp_remote_get(
			$this->base_url() . '/openapi.json',
			array(
				'timeout'     => 10,
				'redirection' => 0,
			)
		);
		if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
			$spec = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( is_array( $spec ) && isset( $spec['paths'] ) && is_array( $spec['paths'] ) ) {
				$paths                    = implode( "\n", array_keys( $spec['paths'] ) );
				$caps['version']          = isset( $spec['info']['version'] ) ? (string) $spec['info']['version'] : '';
				$caps['reactions']        = false !== strpos( $paths, '/setMessageReaction' );
				$caps['polls_vote']       = false !== strpos( $paths, '/votePoll' );
				$caps['polls_stop']       = false !== strpos( $paths, '/stopPoll' );
				$caps['resolve_username'] = false !== strpos( $paths, '/resolveUsername' );
				$caps['chat_avatars']     = false !== strpos( $paths, '/getChatAvatars' );
				$caps['copy_message']     = false !== strpos( $paths, '/copyMessage' );
				$caps['delete_messages']  = false !== strpos( $paths, '/deleteMessages' );
				$caps['search_messages']  = false !== strpos( $paths, '/searchMessages' );
				$caps['message_states']   = false !== strpos( $paths, '/getMessageStates' );
			}
		}

		set_transient( 'uniom_connect_capabilities', $caps, 6 * HOUR_IN_SECONDS );
		return $caps;
	}

	/* ---------------------------------------------------------------------
	 * Bot API methods.
	 * ------------------------------------------------------------------- */

	public function get_me( $bypass_circuit = false ) {
		return $this->call( 'getMe', array(), array( 'bypass_circuit' => $bypass_circuit, 'timeout' => 12 ) );
	}

	public function get_dialogs( $limit = 100, $query = '', $offset = 0 ) {
		$params = array( 'limit' => max( 1, min( 100, (int) $limit ) ) );
		if ( '' !== $query ) {
			$params['query'] = (string) $query;
		}
		if ( $offset > 0 ) {
			$params['offset'] = (int) $offset;
		}
		$res = $this->call( 'getDialogs', $params, array( 'timeout' => 25 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( isset( $res['dialogs'] ) && is_array( $res['dialogs'] ) ) {
			return $res['dialogs'];
		}
		return isset( $res[0] ) ? $res : array();
	}

	public function get_contacts() {
		return $this->call( 'getContacts', array(), array( 'timeout' => 20 ) );
	}

	public function get_chat( $chat_id ) {
		return $this->call( 'getChat', array( 'chat_id' => $chat_id ), array( 'timeout' => 15 ) );
	}

	public function get_chat_history( $chat_id, $limit = 50, $offset_id = 0 ) {
		$params = array(
			'chat_id' => $chat_id,
			'limit'   => max( 1, min( 200, (int) $limit ) ),
		);
		if ( $offset_id > 0 ) {
			$params['offset_id'] = (int) $offset_id;
		}
		return $this->call( 'getChatHistory', $params, array( 'timeout' => 25 ) );
	}

	public function get_chat_avatars( $chat_id, $limit = 1 ) {
		return $this->call(
			'getChatAvatars',
			array(
				'chat_id' => $chat_id,
				'limit'   => max( 1, min( 10, (int) $limit ) ),
			),
			array( 'timeout' => 15 )
		);
	}

	public function get_chat_members( $chat_id, $limit = 50, $cursor = '', $search = '' ) {
		$params = array(
			'chat_id' => $chat_id,
			'limit'   => max( 1, min( 100, (int) $limit ) ),
		);
		if ( '' !== $cursor ) {
			$params['cursor'] = (string) $cursor;
		}
		if ( '' !== $search ) {
			$params['search'] = (string) $search;
		}
		return $this->call( 'getChatMembers', $params, array( 'timeout' => 20 ) );
	}

	public function resolve_username( $username ) {
		$clean = ltrim( trim( (string) $username ), '@' );
		return $this->call( 'resolveUsername', array( 'username' => $clean ), array( 'timeout' => 15 ) );
	}

	public function search_messages( $query, $chat_id = '', $limit = 30 ) {
		$params = array(
			'query' => (string) $query,
			'limit' => max( 1, min( 100, (int) $limit ) ),
		);
		if ( '' !== $chat_id ) {
			$params['chat_id'] = $chat_id;
		}
		return $this->call( 'searchMessages', $params, array( 'timeout' => 20 ) );
	}

	public function send_message( $chat_id, $text, $extra = array(), $opts = array() ) {
		$params = array_merge(
			array(
				'chat_id' => $chat_id,
				'text'    => (string) $text,
			),
			(array) $extra
		);
		return $this->call( 'sendMessage', $params, $opts );
	}

	/**
	 * Safely truncate a caption to <= $limit characters without breaking UTF-8,
	 * HTML tags, or HTML entities (preserving balanced closing tags for HTML mode).
	 *
	 * @param string $caption    Raw caption text.
	 * @param string $parse_mode Optional parse mode ('HTML' or '').
	 * @param int    $limit      Character limit (default 1024).
	 * @return string
	 */
	public static function safe_caption( $caption, $parse_mode = '', $limit = 1024 ) {
		$caption = (string) $caption;
		$limit   = max( 1, (int) $limit );

		$char_len = static function ( $s ) {
			if ( function_exists( 'mb_strlen' ) ) {
				return (int) mb_strlen( (string) $s, 'UTF-8' );
			}
			return strlen( (string) $s );
		};

		if ( $char_len( $caption ) <= $limit ) {
			return $caption;
		}

		$ellipsis     = '…';
		$ellipsis_len = $char_len( $ellipsis );

		if ( 'HTML' !== strtoupper( (string) $parse_mode ) ) {
			$budget = max( 0, $limit - $ellipsis_len );
			$cut    = $budget > 0 ? Uniom_Connect_Logger::substr( $caption, 0, $budget ) : '';

			if ( $budget > 0 && preg_match( '/^([\s\S]*)\s+([^\s]{0,39})$/u', $cut, $m ) && '' !== trim( $m[1] ) ) {
				$cut = rtrim( $m[1] );
			} else {
				$cut = rtrim( $cut );
			}

			if ( ( $char_len( $cut ) + $ellipsis_len ) > $limit ) {
				$cut = Uniom_Connect_Logger::substr( $cut, 0, max( 0, $limit - $ellipsis_len ) );
			}
			return $cut . ( ( $char_len( $cut ) + $ellipsis_len ) <= $limit ? $ellipsis : '' );
		}

		$allowed_tags = array( 'b', 'strong', 'i', 'em', 'u', 'ins', 's', 'strike', 'del', 'code', 'pre', 'a', 'blockquote', 'tg-spoiler' );

		$clean_tail = static function ( $s ) {
			$prev = null;
			while ( $prev !== $s ) {
				$prev = $s;
				$s    = (string) preg_replace( '/<[^>]*$/', '', $s );
				$s    = (string) preg_replace( '/&[a-zA-Z0-9#]*$/', '', $s );
			}
			return $s;
		};

		$closing_for = static function ( $html ) use ( $allowed_tags ) {
			$stack = array();
			if ( preg_match_all( '/<(\/?)([a-z][a-z0-9\-]*)(?:\s[^>]*)?>/i', $html, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $m ) {
					$is_close = ( '/' === $m[1] );
					$tag      = strtolower( $m[2] );
					if ( ! in_array( $tag, $allowed_tags, true ) ) {
						continue;
					}
					if ( ! $is_close ) {
						$stack[] = $tag;
					} else {
						for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
							if ( $stack[ $i ] === $tag ) {
								array_splice( $stack, $i, 1 );
								break;
							}
						}
					}
				}
			}
			$close = '';
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				$close .= '</' . $stack[ $i ] . '>';
			}
			return $close;
		};

		$budget = max( 0, $limit - $ellipsis_len );
		$cut    = '';
		$close  = '';

		for ( $iter = 0; $iter < 12; $iter++ ) {
			$cut   = $budget > 0 ? Uniom_Connect_Logger::substr( $caption, 0, $budget ) : '';
			$cut   = $clean_tail( $cut );
			$close = $closing_for( $cut );
			$total = $char_len( $cut ) + $ellipsis_len + $char_len( $close );
			if ( $total <= $limit ) {
				break;
			}
			$excess = $total - $limit;
			$budget = max( 0, min( $budget - 1, $char_len( $cut ) - $excess ) );
		}

		// Prefer breaking on a whitespace boundary within the trailing text (last 40 chars).
		$last_gt = strrpos( $cut, '>' );
		$prefix  = ( false === $last_gt ) ? '' : substr( $cut, 0, $last_gt + 1 );
		$tail    = ( false === $last_gt ) ? $cut : substr( $cut, $last_gt + 1 );
		if ( '' !== $tail && preg_match( '/^([\s\S]*)\s+([^\s]{1,39})$/u', $tail, $m ) ) {
			if ( '' !== $prefix || '' !== trim( $m[1] ) ) {
				$candidate  = $clean_tail( rtrim( $prefix . $m[1] ) );
				$cand_close = $closing_for( $candidate );
				if ( '' !== $candidate && ( $char_len( $candidate ) + $ellipsis_len + $char_len( $cand_close ) ) <= $limit ) {
					$cut   = $candidate;
					$close = $cand_close;
				}
			}
		}

		$cut   = $clean_tail( rtrim( $cut ) );
		$close = $closing_for( $cut );

		while ( '' !== $cut && ( $char_len( $cut ) + $ellipsis_len + $char_len( $close ) ) > $limit ) {
			$cut   = Uniom_Connect_Logger::substr( $cut, 0, max( 0, $char_len( $cut ) - 1 ) );
			$cut   = $clean_tail( $cut );
			$close = $closing_for( $cut );
		}

		if ( ( $char_len( $cut ) + $ellipsis_len + $char_len( $close ) ) > $limit ) {
			return Uniom_Connect_Logger::substr( $ellipsis, 0, $limit );
		}

		return $cut . $ellipsis . $close;
	}

	/**
	 * Send a local photo file via multipart/form-data.
	 *
	 * @param string $chat_id    Destination chat ID / username.
	 * @param string $local_path Absolute path to readable local image file.
	 * @param string $caption    Optional caption.
	 * @param array  $extra      Extra Bot API parameters.
	 * @param array  $opts       Request options (timeout, idempotency_key).
	 * @return array|WP_Error
	 */
	public function send_photo_file( $chat_id, $local_path, $caption = '', $extra = array(), $opts = array() ) {
		$fields = array_merge(
			array(
				'chat_id' => $chat_id,
			),
			(array) $extra
		);
		unset( $fields['link_preview_options'] );

		if ( '' !== $caption ) {
			$parse_mode        = isset( $fields['parse_mode'] ) ? (string) $fields['parse_mode'] : '';
			$fields['caption'] = self::safe_caption( (string) $caption, $parse_mode, 1024 );
		}

		$mime = '';
		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $local_path );
			if ( is_array( $ft ) && ! empty( $ft['type'] ) ) {
				$mime = (string) $ft['type'];
			}
		}
		if ( '' === $mime && function_exists( 'mime_content_type' ) && is_readable( $local_path ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$detected = @mime_content_type( $local_path );
			if ( is_string( $detected ) && '' !== $detected ) {
				$mime = $detected;
			}
		}
		if ( '' === $mime ) {
			$mime = 'image/jpeg';
		}

		return $this->call_multipart(
			'sendPhoto',
			$fields,
			array(
				'field' => 'photo',
				'path'  => $local_path,
				'name'  => basename( $local_path ),
				'mime'  => $mime,
			),
			array_merge( array( 'timeout' => 45 ), (array) $opts )
		);
	}

	public function send_photo( $chat_id, $photo_url_or_id, $caption = '', $extra = array(), $opts = array() ) {
		$params = array_merge(
			array(
				'chat_id' => $chat_id,
				'photo'   => (string) $photo_url_or_id,
			),
			(array) $extra
		);
		unset( $params['link_preview_options'] );
		if ( '' !== $caption ) {
			$parse_mode        = isset( $params['parse_mode'] ) ? (string) $params['parse_mode'] : '';
			$params['caption'] = self::safe_caption( (string) $caption, $parse_mode, 1024 );
		}
		return $this->call( 'sendPhoto', $params, array_merge( array( 'timeout' => 30 ), (array) $opts ) );
	}

	public function send_document( $chat_id, $doc_url_or_id, $caption = '', $extra = array(), $opts = array() ) {
		$params = array_merge(
			array(
				'chat_id'  => $chat_id,
				'document' => (string) $doc_url_or_id,
			),
			(array) $extra
		);
		unset( $params['link_preview_options'] );
		if ( '' !== $caption ) {
			$parse_mode        = isset( $params['parse_mode'] ) ? (string) $params['parse_mode'] : '';
			$params['caption'] = self::safe_caption( (string) $caption, $parse_mode, 1024 );
		}
		return $this->call( 'sendDocument', $params, array_merge( array( 'timeout' => 35 ), (array) $opts ) );
	}

	public function edit_message_text( $chat_id, $message_id, $text, $extra = array(), $opts = array() ) {
		$params = array_merge(
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
				'text'       => (string) $text,
			),
			(array) $extra
		);
		return $this->call( 'editMessageText', $params, $opts );
	}

	public function edit_message_caption( $chat_id, $message_id, $caption, $extra = array(), $opts = array() ) {
		$params = array_merge(
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
			),
			(array) $extra
		);
		unset( $params['link_preview_options'] );
		$parse_mode        = isset( $params['parse_mode'] ) ? (string) $params['parse_mode'] : '';
		$params['caption'] = self::safe_caption( (string) $caption, $parse_mode, 1024 );
		return $this->call( 'editMessageCaption', $params, $opts );
	}

	public function delete_message( $chat_id, $message_id, $opts = array() ) {
		return $this->call(
			'deleteMessage',
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
			),
			$opts
		);
	}

	public function delete_messages( $chat_id, $message_ids, $opts = array() ) {
		return $this->call(
			'deleteMessages',
			array(
				'chat_id'     => $chat_id,
				'message_ids' => array_map( 'intval', (array) $message_ids ),
			),
			$opts
		);
	}

	public function forward_message( $chat_id, $from_chat_id, $message_id, $opts = array() ) {
		return $this->call(
			'forwardMessage',
			array(
				'chat_id'      => $chat_id,
				'from_chat_id' => $from_chat_id,
				'message_id'   => (int) $message_id,
			),
			$opts
		);
	}

	public function copy_message( $chat_id, $from_chat_id, $message_id, $opts = array() ) {
		return $this->call(
			'copyMessage',
			array(
				'chat_id'      => $chat_id,
				'from_chat_id' => $from_chat_id,
				'message_id'   => (int) $message_id,
			),
			$opts
		);
	}

	public function pin_chat_message( $chat_id, $message_id, $disable_notification = true ) {
		return $this->call(
			'pinChatMessage',
			array(
				'chat_id'              => $chat_id,
				'message_id'           => (int) $message_id,
				'disable_notification' => (bool) $disable_notification,
			)
		);
	}

	public function unpin_chat_message( $chat_id, $message_id = 0 ) {
		$params = array( 'chat_id' => $chat_id );
		if ( $message_id > 0 ) {
			$params['message_id'] = (int) $message_id;
		}
		return $this->call( 'unpinChatMessage', $params );
	}

	public function set_message_reaction( $chat_id, $message_id, $emoji ) {
		$reaction = '' !== $emoji ? array( array( 'type' => 'emoji', 'emoji' => (string) $emoji ) ) : array();
		return $this->call(
			'setMessageReaction',
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
				'reaction'   => $reaction,
			)
		);
	}

	public function vote_poll( $chat_id, $message_id, $option_ids ) {
		return $this->call(
			'votePoll',
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
				'options'    => array_map( 'intval', (array) $option_ids ),
			)
		);
	}

	public function stop_poll( $chat_id, $message_id ) {
		return $this->call(
			'stopPoll',
			array(
				'chat_id'    => $chat_id,
				'message_id' => (int) $message_id,
			)
		);
	}

	public function get_message_states( $items ) {
		return $this->call(
			'getMessageStates',
			array(
				'messages' => array_slice( array_values( (array) $items ), 0, 100 ),
			),
			array( 'timeout' => 20 )
		);
	}

	public function mark_chat_read( $chat_id, $message_id = 0 ) {
		$params = array( 'chat_id' => $chat_id );
		if ( $message_id > 0 ) {
			$params['message_id'] = (int) $message_id;
		}
		return $this->call( 'markChatRead', $params, array( 'timeout' => 10 ) );
	}

	public function mark_chat_unread( $chat_id ) {
		return $this->call( 'markChatUnread', array( 'chat_id' => $chat_id ), array( 'timeout' => 10 ) );
	}

	public function get_file( $file_id ) {
		return $this->call( 'getFile', array( 'file_id' => (string) $file_id ), array( 'timeout' => 15 ) );
	}

	/**
	 * Build internal server-side file download URL (never expose directly to browser!).
	 *
	 * @param string $file_path file_path from getFile.
	 * @return string
	 */
	public function get_file_url( $file_path ) {
		$key = $this->resolve_key();
		if ( '' === $key || '' === $file_path ) {
			return '';
		}
		$clean = ltrim( (string) $file_path, '/' );
		return $this->base_url() . '/file/bot' . rawurlencode( $key ) . '/' . $clean;
	}

	public function set_webhook( $url, $secret_token = '', $allowed_updates = array(), $drop_pending = false ) {
		if ( empty( $allowed_updates ) ) {
			$allowed_updates = array( 'message', 'edited_message', 'channel_post', 'edited_channel_post', 'deleted_messages', 'message_reaction' );
		}
		$params = array(
			'url'                  => (string) $url,
			'allowed_updates'      => array_values( $allowed_updates ),
			'drop_pending_updates' => (bool) $drop_pending,
		);
		if ( '' !== $secret_token ) {
			$params['secret_token'] = (string) $secret_token;
		}
		return $this->call( 'setWebhook', $params, array( 'timeout' => 20 ) );
	}

	public function delete_webhook( $drop_pending = false ) {
		return $this->call( 'deleteWebhook', array( 'drop_pending_updates' => (bool) $drop_pending ), array( 'timeout' => 15 ) );
	}

	public function get_webhook_info() {
		return $this->call( 'getWebhookInfo', array(), array( 'timeout' => 12 ) );
	}

	public function get_updates( $offset = 0, $limit = 50, $timeout = 0, $allowed_updates = array() ) {
		$params = array(
			'limit'   => max( 1, min( 100, (int) $limit ) ),
			'timeout' => max( 0, min( 50, (int) $timeout ) ),
		);
		if ( $offset > 0 ) {
			$params['offset'] = (int) $offset;
		}
		if ( ! empty( $allowed_updates ) ) {
			$params['allowed_updates'] = array_values( $allowed_updates );
		}
		return $this->call( 'getUpdates', $params, array( 'timeout' => max( 15, (int) $timeout + 10 ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Phone & Chat ID normalization + secret masking/scrubbing.
	 * ------------------------------------------------------------------- */

	/**
	 * Strictly normalize a phone number to +E.164 format.
	 * Converts Persian/Arabic-Indic digits first. Returns '' for ambiguous bare
	 * numbers without '+' so Uniom never confuses a phone with a numeric chat ID.
	 *
	 * @param string $phone Raw phone string.
	 * @return string Normalized +E.164 string or ''.
	 */
	public static function normalize_phone( $phone ) {
		$raw = Uniom_Connect_Jalali::to_latin_digits( trim( (string) $phone ) );
		$raw = preg_replace( '/[\s\-\(\)\.]/', '', $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( 0 === strpos( $raw, '00' ) ) {
			$raw = '+' . substr( $raw, 2 );
		}
		if ( preg_match( '/^\+[1-9]\d{6,14}$/', $raw ) ) {
			return $raw;
		}
		if ( preg_match( '/^09\d{9}$/', $raw ) ) {
			return '+98' . substr( $raw, 1 );
		}
		if ( preg_match( '/^989\d{9}$/', $raw ) ) {
			return '+' . $raw;
		}
		if ( preg_match( '/^9\d{9}$/', $raw ) ) {
			return '+98' . $raw;
		}
		return '';
	}

	/**
	 * Canonicalize any user-entered chat destination (@username, -100..., numeric ID,
	 * #userid, platform GUID, or phone number normalized strictly to +E.164).
	 *
	 * @param string $input Raw target input.
	 * @return string
	 */
	public static function canonicalize_chat_id( $input ) {
		$clean = Uniom_Connect_Jalali::to_latin_digits( trim( (string) $input ) );
		if ( '' === $clean ) {
			return '';
		}
		if ( '@' === $clean[0] || '#' === $clean[0] ) {
			return $clean;
		}
		// Platform GUIDs (Rubika, etc.).
		if ( preg_match( '/^(?:u|g|c|b|r)0[a-z0-9]+$/i', $clean ) ) {
			return $clean;
		}
		// Negative group/channel IDs.
		if ( preg_match( '/^-\d+$/', $clean ) ) {
			return $clean;
		}
		// Try phone normalization first for phone-shaped strings.
		$phone = self::normalize_phone( $clean );
		if ( '' !== $phone ) {
			return $phone;
		}
		// Numeric chat ID fallback.
		if ( preg_match( '/^\d+$/', $clean ) ) {
			return $clean;
		}
		return sanitize_text_field( $clean );
	}

	/**
	 * Mask a phone number safely without exposing the middle digits.
	 * e.g. +989123456789 -> +98912••••789
	 *
	 * @param string $phone Phone string.
	 * @return string
	 */
	public static function mask_phone( $phone ) {
		$p = trim( (string) $phone );
		$n = strlen( $p );
		if ( $n < 6 ) {
			return $p;
		}
		if ( $n <= 9 ) {
			return substr( $p, 0, 2 ) . '••••' . substr( $p, -2 );
		}
		return substr( $p, 0, 6 ) . '••••' . substr( $p, -3 );
	}

	/**
	 * Mask a secret token (PAT / API key) or phone number cleanly.
	 *
	 * @param string $secret Raw secret or phone.
	 * @return string
	 */
	public static function mask_secret( $secret ) {
		$s = trim( (string) $secret );
		if ( '' === $s ) {
			return '';
		}
		if ( preg_match( '/^\+?\d{7,15}$/', $s ) ) {
			return self::mask_phone( $s );
		}
		if ( strlen( $s ) <= 12 ) {
			return str_repeat( '•', strlen( $s ) );
		}
		return substr( $s, 0, 8 ) . '••••••' . substr( $s, -4 );
	}

	/**
	 * Scrub any leaked API keys, PATs, or bot tokens from error/log messages.
	 *
	 * @param string $text Raw message.
	 * @return string
	 */
	public static function scrub_secrets( $text ) {
		$s = (string) $text;
		$s = preg_replace( '/\/bot[^\/\s]+/', '/bot***', $s );
		$s = preg_replace( '/\b(uniom|pat)_[A-Za-z0-9_\-]{6,}/', '$1_***', $s );
		return $s;
	}
}
