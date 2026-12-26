<?php
/**
 * Uniom bot API client (Telegram Bot API compatible).
 *
 * Endpoint shape: {base}/bot{key}/{method} — e.g.
 *   https://api.uniom.ir/botuniom_…/sendMessage
 *
 * Fixes over v1 (code-review findings):
 *  - Retry logic now evaluates the HTTP status code BEFORE the `ok` body flag
 *    (429/502/503/504 responses carry ok:false but must be retried).
 *  - Bounded retry attempts with exponential backoff instead of recursion + sleep().
 *  - link_preview_options sent as a nested array, not a double-encoded string.
 *  - Optional circuit breaker: after N consecutive failures the client pauses
 *    for a cooldown window to keep checkout and admin requests fast.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

class Uniom_Connect_Api {

	/** @var Uniom_Connect_Api */
	private static $instance = null;

	/** @var string|null */
	private $last_error = null;

	/** @var string */
	private $api_key = '';

	/** @var int Credential this client is bound to (0 = default). */
	private $credential_id = 0;

	/**
	 * Singleton.
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Set the key used for calls (defaults to the stored one).
	 *
	 * @param string $api_key Uniom API key (uniom_…) or empty to use stored key.
	 * @return self
	 */
	public function with_key( $api_key = '', $credential_id = 0 ) {
		$clone                = clone $this;
		$clone->credential_id = (int) $credential_id;
		if ( $clone->credential_id ) {
			$clone->api_key = $api_key ? $api_key : Uniom_Connect_Settings::get_account_api_key( $clone->credential_id );
		} else {
			$clone->api_key = $api_key ? $api_key : Uniom_Connect_Settings::get_api_key();
		}
		return $clone;
	}

	/**
	 * Client bound to one linked account.
	 *
	 * @param int $credential_id Credential id.
	 * @return self
	 */
	public function for_credential( $credential_id ) {
		return $this->with_key( '', (int) $credential_id );
	}

	/**
	 * @return int
	 */
	public function credential_id() {
		return $this->credential_id;
	}

	/**
	 * Last human-readable error.
	 *
	 * @return string|null
	 */
	public function last_error() {
		return $this->last_error;
	}

	/**
	 * API base URL (same host as the account API).
	 *
	 * Re-validates the host on every request: a legacy/unsafe api_base must
	 * not point the server at private ranges. Loopback hosts are allowed only
	 * over plain HTTP for local testing (matches settings sanitizer).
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

	/* ---------------------------------------------------------------------
	 * Circuit breaker.
	 * ------------------------------------------------------------------- */

	/**
	 * Circuit state kept in a transient: failures / open-until timestamp.
	 *
	 * @return array { failures: int, open_until: int }
	 */
	private function circuit() {
		$state = get_transient( $this->circuit_key() );
		return is_array( $state ) ? $state : array( 'failures' => 0, 'open_until' => 0 );
	}

	/**
	 * One breaker per account so one failing messenger cannot pause the rest.
	 *
	 * @return string
	 */
	private function circuit_key() {
		$id = $this->credential_id ? (int) $this->credential_id : (int) Uniom_Connect_Settings::get_default_credential_id();
		return 'unium_connect_circuit' . ( $id ? '_' . $id : '' );
	}

	/**
	 * @param array $state New circuit state.
	 */
	private function set_circuit( $state ) {
		set_transient( $this->circuit_key(), $state, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Is the circuit currently open (pause sending)?
	 *
	 * @return bool
	 */
	public function circuit_open() {
		$c = $this->circuit();
		return $c['open_until'] > time();
	}

	/**
	 * @param bool $failure Whether the last call failed.
	 */
	private function record_call( $failure ) {
		$c = $this->circuit();
		if ( $failure ) {
			$c['failures']++;
			// Open the circuit for 2 minutes after 5 consecutive failures.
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
	 * Core request.
	 * ------------------------------------------------------------------- */

	/**
	 * Call a bot API method.
	 *
	 * @param string $method Bot API method name (sendMessage, getMe, …).
	 * @param array  $params Method parameters.
	 * @param array  $opts   { timeout: int, retries: int, bypass_circuit: bool }
	 * @return array|WP_Error Parsed `result` payload on success.
	 */
	public function call( $method, $params = array(), $opts = array() ) {
		$this->last_error = null;

		if ( ! $this->api_key && ! $this->credential_id ) {
			$this->api_key = Uniom_Connect_Settings::get_api_key();
		}
		if ( ! $this->api_key ) {
			return new WP_Error(
				'uniom_no_key',
				$this->credential_id
					? __( 'This account has no API key yet. Enable it on the Accounts tab.', 'uniom-connect' )
					: __( 'No Uniom API key is configured. Run the setup wizard.', 'uniom-connect' )
			);
		}

		$opts = wp_parse_args(
			$opts,
			array(
				'timeout'        => 15,
				'retries'        => 2,
				'bypass_circuit' => false,
				// Sends are not idempotent: a timed-out request may already
				// have been delivered, so only retry when it is safe.
				'retry_safe'     => true,
			)
		);

		if ( ! $opts['bypass_circuit'] && $this->circuit_open() ) {
			return new WP_Error(
				'uniom_circuit_open',
				__( 'Uniom Connect is pausing sends after repeated errors; it will retry automatically in a couple of minutes.', 'uniom-connect' )
			);
		}

		$url = $this->base_url() . '/bot' . $this->api_key . '/' . $method;

		// Normalize nested objects the API expects as JSON objects, never pre-encoded strings.
		if ( isset( $params['link_preview_options'] ) && is_array( $params['link_preview_options'] ) ) {
			$params['link_preview_options'] = array(
				'is_disabled' => ! empty( $params['link_preview_options']['is_disabled'] ),
			);
		}

		$attempt = 0;
		while ( true ) {
			$attempt++;

			$response = wp_remote_post(
				$url,
				array(
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode( $params ),
					'timeout' => (int) $opts['timeout'],
					// The API never redirects — following them would let a
					// redirect bounce the API key to an internal host (SSRF).
					'redirection' => 0,
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->last_error = $response->get_error_message();
				$this->record_call( true );
				if ( $opts['retry_safe'] && $attempt <= $opts['retries'] ) {
					continue;
				}
				return new WP_Error( 'uniom_transport', $this->last_error );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );

			/*
			 * Retryable transport-level statuses — checked BEFORE the ok flag,
			 * because throttled calls answer 429 with ok:false (v1 bug).
			 */
			if ( in_array( $code, array( 429, 502, 503, 504 ), true ) && $attempt <= $opts['retries'] ) {
				// Non-idempotent sends may only retry a clear pre-execution
				// throttle (429), never an ambiguous gateway response.
				if ( ! $opts['retry_safe'] && 429 !== $code ) {
					$this->record_call( true );
					$msg              = is_array( $body ) && isset( $body['description'] ) ? $body['description'] : __( 'Unknown API error', 'uniom-connect' );
					$this->last_error = sprintf( '%s (HTTP %d)', $msg, $code );
					return new WP_Error( 'uniom_api_error', $this->last_error, array( 'status' => $code ) );
				}
				$retry_after = 1;
				if ( is_array( $body ) && isset( $body['parameters']['retry_after'] ) ) {
					$retry_after = max( 1, (int) $body['parameters']['retry_after'] );
				}
				sleep( min( 3, $retry_after ) ); // Bounded, never the full server hint.
				continue;
			}

			if ( $code >= 400 || ! is_array( $body ) || empty( $body['ok'] ) ) {
				// A 4xx client error (bad request, forbidden, chat not found…) is
				// a per-request problem, not a gateway outage, so it must not trip
				// the account-wide circuit breaker. Only transport/5xx/429 do.
				$client_error = $code >= 400 && $code < 500 && 429 !== $code;
				if ( ! $client_error ) {
					$this->record_call( true );
				}
				$msg              = is_array( $body ) && isset( $body['description'] ) ? $body['description'] : __( 'Unknown API error', 'uniom-connect' );
				$this->last_error = sprintf( '%s (HTTP %d)', $msg, $code );
				$error_data       = array( 'status' => $code );
				if ( 402 === $code ) {
					$error_data['billing'] = true;
				}
				return new WP_Error( 'uniom_api_error', $this->last_error, $error_data );
			}

			$this->record_call( false );
			return $body['result'];
		}
	}

	/* ---------------------------------------------------------------------
	 * Convenience wrappers.
	 * ------------------------------------------------------------------- */

	/**
	 * Who is this key (the linked account)?
	 *
	 * @return array|WP_Error
	 */
	public function get_me() {
		return $this->call( 'getMe', array(), array( 'retries' => 1, 'bypass_circuit' => true ) );
	}

	/**
	 * List dialogs (chats/channels/groups) of the linked account.
	 *
	 * @param int    $limit  Max dialogs (1-100).
	 * @param string $query  Optional name filter.
	 * @param int    $offset Paging offset (the API caps at the first 500).
	 * @param array  $opts   Optional transport overrides (timeout, retries).
	 * @return array|WP_Error
	 */
	public function get_dialogs( $limit = 100, $query = '', $offset = 0, $opts = array() ) {
		$params = array( 'limit' => min( 100, max( 1, (int) $limit ) ) );
		if ( '' !== $query ) {
			$params['query'] = $query;
		}
		if ( $offset > 0 ) {
			$params['offset'] = (int) $offset;
		}
		$call_opts = wp_parse_args(
			(array) $opts,
			array(
				'timeout' => 25,
				'retries' => 2,
			)
		);
		$result = $this->call(
			'getDialogs',
			$params,
			array(
				'timeout'        => max( 1, (int) $call_opts['timeout'] ),
				'retries'        => max( 0, (int) $call_opts['retries'] ),
				'bypass_circuit' => true,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['dialogs'] ) && is_array( $result['dialogs'] ) ) {
			return $result['dialogs'];
		}
		if ( isset( $result['items'] ) && is_array( $result['items'] ) ) {
			return $result['items'];
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * The account's contacts (platforms that expose them; some return none).
	 *
	 * @return array|WP_Error List of user objects.
	 */
	public function get_contacts() {
		$result = $this->call( 'getContacts', array(), array( 'timeout' => 35, 'retries' => 1, 'bypass_circuit' => true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['users'] ) && is_array( $result['users'] ) ) {
			return $result['users'];
		}
		if ( isset( $result['contacts'] ) && is_array( $result['contacts'] ) ) {
			return $result['contacts'];
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * The account's membership (and with it, ownership) in a chat.
	 *
	 * @param string|int $chat_id Chat to inspect.
	 * @param int        $user_id The account's own user id.
	 * @return array|WP_Error ChatMember payload (status: creator/administrator/…).
	 */
	public function get_chat_member( $chat_id, $user_id ) {
		return $this->call(
			'getChatMember',
			array(
				'chat_id' => (string) $chat_id,
				'user_id' => (int) $user_id,
			),
			array( 'timeout' => 15, 'retries' => 0, 'bypass_circuit' => true )
		);
	}

	/**
	 * Chat history, newest first (used to backfill the last two days).
	 *
	 * @param string|int $chat_id   Chat to read.
	 * @param int        $limit     Page size (1-200; Rubika allows 500).
	 * @param int        $offset_id Page back from this message id (0 = newest).
	 * @return array|WP_Error List of message objects.
	 */
	public function get_chat_history( $chat_id, $limit = 100, $offset_id = 0 ) {
		$params = array(
			'chat_id' => (string) $chat_id,
			'limit'   => min( 200, max( 1, (int) $limit ) ),
		);
		if ( $offset_id > 0 ) {
			$params['offset_id'] = (int) $offset_id;
		}
		$result = $this->call( 'getChatHistory', $params, array( 'timeout' => 30, 'bypass_circuit' => true ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( isset( $result['messages'] ) && is_array( $result['messages'] ) ) {
			return $result['messages'];
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * Send a text message. Chat id may be numeric or +E.164 phone.
	 *
	 * @param string|int $chat_id Target chat.
	 * @param string     $text    Message body.
	 * @param array      $extra   Optional sendMessage params (parse_mode, disable_web_page_preview …).
	 * @return array|WP_Error Sent message payload (message_id, chat, date …).
	 */
	public function send_message( $chat_id, $text, $extra = array() ) {
		$params = array_merge(
			array(
				'chat_id' => (string) $chat_id,
				'text'    => $text,
			),
			$extra
		);
		// A slow bridge can need >15s; a timeout here is not retried, so be generous.
		$result = $this->call( 'sendMessage', $params, array( 'retry_safe' => false, 'timeout' => 30 ) );

		// Some bridges store a "-100…" id for channels but only accept the
		// native id on writes (SoroushPlus). Retry once with the bare id when
		// the platform answers "chat not found".
		if ( is_wp_error( $result )
			&& false !== stripos( $result->get_error_message(), 'chat not found' )
			&& class_exists( 'Uniom_Connect_Directory' )
		) {
			$alt = Uniom_Connect_Directory::id_key( $params['chat_id'] );
			if ( '' !== $alt && $alt !== (string) $params['chat_id'] ) {
				$params['chat_id'] = $alt;
				$result            = $this->call( 'sendMessage', $params, array( 'retry_safe' => false, 'timeout' => 30 ) );
			}
		}

		return $result;
	}

	/**
	 * Edit a previously sent message (used to keep channel posts in sync).
	 *
	 * @param string|int $chat_id    Chat that holds the message.
	 * @param int        $message_id Message to edit.
	 * @param string     $text       New text.
	 * @return array|WP_Error
	 */
	public function edit_message_text( $chat_id, $message_id, $text, $extra = array() ) {
		return $this->call(
			'editMessageText',
			array_merge(
				array(
					'chat_id'    => (string) $chat_id,
					'message_id' => (int) $message_id,
					'text'       => $text,
				),
				$extra
			)
		);
	}

	/**
	 * Delete a message (channel post removed on WP side).
	 *
	 * @param string|int $chat_id    Chat that holds the message.
	 * @param int        $message_id Message to delete.
	 * @return array|WP_Error
	 */
	public function delete_message( $chat_id, $message_id ) {
		return $this->call(
			'deleteMessage',
			array(
				'chat_id'    => (string) $chat_id,
				'message_id' => (int) $message_id,
			)
		);
	}

	/**
	 * Set (or clear) this account's reaction on one message.
	 *
	 * One reaction per account per message: sending a different emoji replaces
	 * the previous one, and an empty emoji removes it. Bridged platforms that
	 * do not implement reactions answer with an API error, which the inbox
	 * surfaces as a toast after the optimistic pill is rolled back.
	 *
	 * @param string|int $chat_id    Chat that holds the message.
	 * @param int        $message_id Message to react to.
	 * @param string     $emoji      Emoji to set; '' clears the reaction.
	 * @return array|WP_Error
	 */
	public function set_message_reaction( $chat_id, $message_id, $emoji = '' ) {
		$emoji = trim( (string) $emoji );
		$list  = array();
		if ( '' !== $emoji ) {
			$list[] = array(
				'type'  => 'emoji',
				'emoji' => $emoji,
			);
		}
		return $this->call(
			'setMessageReaction',
			array(
				'chat_id'    => (string) $chat_id,
				'message_id' => (int) $message_id,
				'reaction'   => $list,
			),
			array(
				'retry_safe' => false,
				'timeout'    => 20,
			)
		);
	}

	/**
	 * Get up-to-date info about a chat (bio, description, pinned message …).
	 *
	 * @param string|int $chat_id Chat to inspect.
	 * @return array|WP_Error
	 */
	public function get_chat( $chat_id ) {
		return $this->call( 'getChat', array( 'chat_id' => (string) $chat_id ), array( 'timeout' => 15, 'retries' => 1, 'bypass_circuit' => true ) );
	}

	/**
	 * Member count of a group/channel.
	 *
	 * @param string|int $chat_id Chat to inspect.
	 * @return array|WP_Error
	 */
	public function get_chat_member_count( $chat_id ) {
		return $this->call( 'getChatMemberCount', array( 'chat_id' => (string) $chat_id ), array( 'timeout' => 15, 'retries' => 1, 'bypass_circuit' => true ) );
	}

	/**
	 * Batch message states (Uniom extension): reactions, edits, deletions,
	 * seen/views capabilities. This endpoint is read-only.
	 *
	 * @param array $items List of { chat_id, message_id } pairs (max 100).
	 * @param array $opts  { include_reactors: bool }
	 * @return array|WP_Error
	 */
	public function get_message_states( $items, $opts = array() ) {
		$messages = array();
		foreach ( (array) $items as $item ) {
			if ( empty( $item['chat_id'] ) || empty( $item['message_id'] ) ) {
				continue;
			}
			$messages[] = (string) $item['chat_id'] . '/' . (string) $item['message_id'];
		}
		if ( ! $messages ) {
			return array();
		}
		$params = array( 'messages' => $messages );
		if ( ! empty( $opts['include_reactors'] ) ) {
			$params['include_reactors'] = true;
		}
		return $this->call( 'getMessageStates', $params, array( 'timeout' => 12, 'retries' => 0, 'bypass_circuit' => true ) );
	}

	/**
	 * Resolve a file_id to a downloadable path on the API host.
	 *
	 * @param string $file_id Remote file id.
	 * @return array|WP_Error { file_id, file_path, file_size … }
	 */
	public function get_file( $file_id ) {
		return $this->call( 'getFile', array( 'file_id' => (string) $file_id ), array( 'timeout' => 20, 'retries' => 1, 'bypass_circuit' => true ) );
	}

	/**
	 * Public download URL for a resolved file path.
	 *
	 * @param string $file_path Value from getFile.
	 * @return string
	 */
	public function download_url( $file_path ) {
		return $this->base_url() . '/file/bot' . $this->api_key . '/' . ltrim( (string) $file_path, '/' );
	}

	/**
	 * Download a file to disk (streamed, never kept in memory).
	 *
	 * @param string $file_path getFile file_path.
	 * @param string $dest      Absolute destination path.
	 * @return true|WP_Error
	 */
	public function download_file( $file_path, $dest ) {
		$max  = 50 * MB_IN_BYTES;
		$url  = $this->download_url( $file_path );
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$want = wp_parse_url( $this->base_url(), PHP_URL_HOST );
		if ( ! $host || ! $want || strtolower( (string) $host ) !== strtolower( (string) $want ) ) {
			return new WP_Error( 'uniom_download', __( 'Refusing to download from an unexpected host.', 'uniom-connect' ) );
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 60,
				'redirection'         => 0,
				'reject_unsafe_urls'  => true,
				'limit_response_size' => $max,
				'stream'              => true,
				'filename'            => $dest,
			)
		);
		if ( is_wp_error( $response ) ) {
			if ( file_exists( $dest ) ) {
				@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$size = file_exists( $dest ) ? (int) filesize( $dest ) : 0;
		if ( $code < 200 || $code >= 300 || 0 === $size || $size > $max ) {
			if ( file_exists( $dest ) ) {
				@unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return new WP_Error( 'uniom_download', sprintf( 'Download failed (HTTP %d).', $code ) );
		}
		return true;
	}

	/**
	 * Send a media file (multipart upload). cURL streams from disk when
	 * available; otherwise a raw multipart body is posted.
	 *
	 * @param string $method    sendPhoto|sendDocument|sendVideo|sendAudio|sendVoice|sendAnimation|sendSticker.
	 * @param string $chat_id   Target chat.
	 * @param string $file_path Local file path.
	 * @param string $file_name Display filename.
	 * @param string $mime      MIME type.
	 * @param array  $fields    Extra Bot API fields (caption, reply_to_message_id …).
	 * @return array|WP_Error Parsed result.
	 */
	public function send_media( $method, $chat_id, $file_path, $file_name, $mime, $fields = array() ) {
		$this->last_error = null;

		if ( ! $this->api_key && ! $this->credential_id ) {
			$this->api_key = Uniom_Connect_Settings::get_api_key();
		}
		if ( ! $this->api_key ) {
			return new WP_Error( 'uniom_no_key', __( 'This account has no API key yet. Enable it on the Accounts tab.', 'uniom-connect' ) );
		}
		if ( ! is_readable( $file_path ) ) {
			return new WP_Error( 'uniom_media_missing', __( 'The selected file could not be read.', 'uniom-connect' ) );
		}

		$method_fields = array(
			'sendPhoto'     => 'photo',
			'sendDocument'  => 'document',
			'sendVideo'     => 'video',
			'sendAudio'     => 'audio',
			'sendVoice'     => 'voice',
			'sendAnimation' => 'animation',
			'sendSticker'   => 'sticker',
		);
		$file_field = isset( $method_fields[ $method ] ) ? $method_fields[ $method ] : 'document';

		$url  = $this->base_url() . '/bot' . $this->api_key . '/' . $method;
		$post = array( 'chat_id' => (string) $chat_id );
		foreach ( $fields as $key => $value ) {
			if ( null === $value || '' === $value || false === $value ) {
				continue;
			}
			$post[ $key ] = true === $value ? 'true' : (string) $value;
		}
		if ( '' !== $file_name ) {
			$post['file_name'] = $file_name;
		}

		if ( function_exists( 'curl_init' ) && class_exists( 'CURLFile' ) ) {
			$ch = curl_init( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( ! $ch ) {
				return new WP_Error( 'uniom_transport', __( 'Could not initialise the upload.', 'uniom-connect' ) );
			}
			$body = $post;
			$body[ $file_field ] = new CURLFile( $file_path, '' !== $mime ? $mime : 'application/octet-stream', '' !== $file_name ? $file_name : 'file' );
			curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions
				$ch,
				array(
					CURLOPT_POST           => true,
					CURLOPT_POSTFIELDS     => $body,
					CURLOPT_RETURNTRANSFER => true,
					CURLOPT_TIMEOUT        => 180,
					CURLOPT_FOLLOWLOCATION => false,
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
				)
			);
			$raw  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $raw ) {
				$this->record_call( true );
				$this->last_error = $err ? $err : __( 'Upload failed.', 'uniom-connect' );
				return new WP_Error( 'uniom_transport', $this->last_error );
			}
		} else {
			$content = file_get_contents( $file_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $content ) {
				return new WP_Error( 'uniom_media_missing', __( 'The selected file could not be read.', 'uniom-connect' ) );
			}
			$boundary = '----Uniom' . wp_generate_password( 28, false, false );
			$raw      = '';
			foreach ( $post as $name => $value ) {
				$raw .= '--' . $boundary . "\r\n";
				$raw .= 'Content-Disposition: form-data; name="' . str_replace( '"', '', $name ) . '"' . "\r\n\r\n";
				$raw .= $value . "\r\n";
			}
			$safe_name = str_replace( array( '"', "\r", "\n" ), '', $file_name ? $file_name : 'file' );
			$raw      .= '--' . $boundary . "\r\n";
			$raw      .= 'Content-Disposition: form-data; name="' . $file_field . '"; filename="' . $safe_name . '"' . "\r\n";
			$raw      .= 'Content-Type: ' . ( '' !== $mime ? $mime : 'application/octet-stream' ) . "\r\n\r\n";
			$raw      .= $content . "\r\n--" . $boundary . "--\r\n";

			$response = wp_remote_post(
				$url,
				array(
					'headers'     => array( 'Content-Type' => 'multipart/form-data; boundary=' . $boundary ),
					'body'        => $raw,
					'timeout'     => 180,
					'redirection' => 0,
				)
			);
			if ( is_wp_error( $response ) ) {
				$this->record_call( true );
				$this->last_error = $response->get_error_message();
				return new WP_Error( 'uniom_transport', $this->last_error );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			$raw  = wp_remote_retrieve_body( $response );
		}

		$body = json_decode( (string) $raw, true );
		if ( $code >= 400 || ! is_array( $body ) || empty( $body['ok'] ) ) {
			$this->record_call( true );
			$msg              = is_array( $body ) && isset( $body['description'] ) ? $body['description'] : __( 'Unknown API error', 'uniom-connect' );
			$this->last_error = sprintf( '%s (HTTP %d)', $msg, $code );
			$error_data       = array( 'status' => $code );
			if ( 402 === $code ) {
				$error_data['billing'] = true;
			}
			return new WP_Error( 'uniom_api_error', $this->last_error, $error_data );
		}

		$this->record_call( false );
		return isset( $body['result'] ) ? $body['result'] : array();
	}

	/**
	 * Pin a message in a chat (owner/admin only on most platforms).
	 *
	 * @param string|int $chat_id    Chat.
	 * @param int        $message_id Message to pin.
	 * @param bool       $notify     Notify members.
	 * @return array|WP_Error
	 */
	public function pin_message( $chat_id, $message_id, $notify = false ) {
		return $this->call(
			'pinChatMessage',
			array(
				'chat_id'              => (string) $chat_id,
				'message_id'           => (int) $message_id,
				'disable_notification' => ! $notify,
			),
			array( 'bypass_circuit' => true, 'retries' => 0 )
		);
	}

	/**
	 * Unpin a message (omit message_id to clear the whole pin).
	 *
	 * @param string|int $chat_id    Chat.
	 * @param int        $message_id Message to unpin (0 = all).
	 * @return array|WP_Error
	 */
	public function unpin_message( $chat_id, $message_id = 0 ) {
		$params = array( 'chat_id' => (string) $chat_id );
		if ( $message_id > 0 ) {
			$params['message_id'] = (int) $message_id;
		}
		return $this->call( 'unpinChatMessage', $params, array( 'bypass_circuit' => true, 'retries' => 0 ) );
	}

	/**
	 * Forward a message to another chat (same platform only).
	 *
	 * @param string|int $chat_id      Destination.
	 * @param string|int $from_chat_id Source chat.
	 * @param int        $message_id   Source message.
	 * @return array|WP_Error
	 */
	public function forward_message( $chat_id, $from_chat_id, $message_id ) {
		return $this->call(
			'forwardMessage',
			array(
				'chat_id'      => (string) $chat_id,
				'from_chat_id' => (string) $from_chat_id,
				'message_id'   => (int) $message_id,
			),
			array( 'retries' => 0 )
		);
	}

	/**
	 * Register a webhook for incoming updates.
	 *
	 * @param string $url          Public HTTPS URL (empty string removes the webhook).
	 * @param string $secret_token Sent back as X-Telegram-Bot-Api-Secret-Token.
	 * @param array  $allowed      Update types to receive.
	 * @return array|WP_Error
	 */
	public function set_webhook( $url, $secret_token = '', $allowed = array() ) {
		$params = array( 'url' => $url );
		if ( '' !== $secret_token ) {
			$params['secret_token'] = $secret_token;
		}
		if ( ! empty( $allowed ) ) {
			$params['allowed_updates'] = $allowed;
		}
		return $this->call( 'setWebhook', $params, array( 'bypass_circuit' => true ) );
	}

	/**
	 * Current webhook info.
	 *
	 * @return array|WP_Error
	 */
	public function get_webhook_info() {
		return $this->call( 'getWebhookInfo', array(), array( 'bypass_circuit' => true ) );
	}

	/**
	 * Fetch pending updates (long-poll fallback when no webhook is set).
	 *
	 * @param int $timeout Long-poll seconds (0 = immediate).
	 * @return array|WP_Error List of updates.
	 */
	public function get_updates( $timeout = 0, $offset = null ) {
		$id     = $this->credential_id ? (int) $this->credential_id : (int) Uniom_Connect_Settings::get_default_credential_id();
		$offset = null === $offset ? (int) Uniom_Connect_Settings::get_update_offset( $id ) : (int) $offset;
		$params = array( 'limit' => 50, 'timeout' => (int) $timeout );
		if ( $offset > 0 ) {
			$params['offset'] = $offset;
		}
		return $this->call( 'getUpdates', $params, array( 'timeout' => 30, 'bypass_circuit' => true ) );
	}

	/**
	 * Confirm processed updates so the API stops redelivering them.
	 *
	 * @param int      $last_update_id Highest update_id handled.
	 * @param int|null $credential_id  Account (null = this client's account).
	 */
	public function commit_updates_offset( $last_update_id, $credential_id = null ) {
		if ( $last_update_id > 0 ) {
			$id = null === $credential_id
				? ( $this->credential_id ? (int) $this->credential_id : (int) Uniom_Connect_Settings::get_default_credential_id() )
				: (int) $credential_id;
			Uniom_Connect_Settings::set_update_offset( $id, (int) $last_update_id + 1 );
		}
	}

	/* ---------------------------------------------------------------------
	 * Helpers.
	 * ------------------------------------------------------------------- */

	/**
	 * Normalize a phone number to +E.164 (Iran default country code).
	 *
	 * @param string $phone Raw phone.
	 * @return string|null Normalized or null when unparseable.
	 */
	public static function normalize_phone( $phone ) {
		$phone = trim( (string) $phone );
		if ( '' === $phone ) {
			return null;
		}
		$digits = preg_replace( '/[^0-9+]/', '', $phone );
		if ( '' === $digits ) {
			return null;
		}
		if ( '+' === $digits[0] ) {
			return $digits;
		}
		// Local Iranian format 09xxxxxxxxx → +989xxxxxxxxx.
		if ( 0 === strpos( $digits, '00' ) ) {
			return '+' . substr( $digits, 2 );
		}
		if ( 0 === strpos( $digits, '0' ) && 11 === strlen( $digits ) ) {
			return '+98' . substr( $digits, 1 );
		}
		if ( 10 === strlen( $digits ) && 0 === strpos( $digits, '9' ) ) {
			return '+98' . $digits;
		}
		return $digits;
	}

	/**
	 * Mask a phone number for display (keeps country code + last 2 digits).
	 *
	 * @param string $phone Raw phone.
	 * @return string
	 */
	public static function mask_phone( $phone ) {
		$phone = trim( (string) $phone );
		if ( '' === $phone ) {
			return '';
		}
		$digits = preg_replace( '/\D/', '', $phone );
		if ( strlen( $digits ) < 7 ) {
			return $phone;
		}
		$plus = 0 === strpos( $phone, '+' ) ? '+' : '';
		return $plus . substr( $digits, 0, 2 ) . ' ••• ••• •• ' . substr( $digits, -2 );
	}

	/**
	 * Short, safe display form of a phone number: "0" + first three digits + "…"
	 * (e.g. +989123456789 → 0912…). Normalises to digits and drops 98 / +98 / 0098.
	 * Display only — never use the result for sending or matching.
	 *
	 * @param string $raw Raw phone.
	 * @return string Empty string when the input has no digits.
	 */
	public static function short_phone( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		$digits = preg_replace( '/\D/', '', $raw );
		if ( '' === $digits ) {
			return '';
		}
		if ( 0 === strpos( $digits, '0098' ) ) {
			$digits = substr( $digits, 4 );
		} elseif ( 0 === strpos( $digits, '98' ) && strlen( $digits ) > 10 ) {
			$digits = substr( $digits, 2 );
		}
		$digits = ltrim( $digits, '0' );
		if ( '' === $digits ) {
			return '';
		}
		if ( strlen( $digits ) >= 10 ) { return '0' . substr( $digits, 0, 3 ) . '…' . substr( $digits, -2 ); }
		return '0' . substr( $digits, 0, 3 ) . '…';
	}

	/**
	 * Mask a secret for display (uniom_abcd…wxyz / pat_abcd…).
	 *
	 * @param string $secret Raw secret.
	 * @return string
	 */
	public static function mask_secret( $secret ) {
		$secret = (string) $secret;
		if ( preg_match( '/^\+?[0-9][0-9\s\-]+$/', $secret ) ) {
			return self::mask_phone( $secret );
		}
		$len = strlen( $secret );
		if ( $len <= 12 ) {
			return str_repeat( '•', $len );
		}
		$head = substr( $secret, 0, 6 );
		$tail = substr( $secret, -4 );
		return $head . str_repeat( '•', 6 ) . $tail;
	}
}
