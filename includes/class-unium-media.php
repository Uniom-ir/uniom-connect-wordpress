<?php
/**
 * Inbox media pipeline: transport, cache and upload.
 *
 * Task 3 of the inbox parity program. Everything media-specific that runs on
 * the server lives here so the feature can be removed by deleting this file
 * and the two client files (admin/js/uniom-inbox-media.js,
 * admin/css/uniom-inbox-media.css) plus their enqueue block.
 *
 * The AJAX action names are unchanged (`unium_inbox_media`,
 * `unium_inbox_send_media`): Uniom_Connect_Wizard still registers them and
 * delegates here, because the queue, the webhook and third-party code call
 * those actions by name.
 *
 * Transport correctness (the reason this class exists):
 *   - HTTP Range: 206 + Content-Range, 416 for an unsatisfiable range,
 *     304 for a matching If-None-Match, HEAD answered with headers only;
 *   - Content-Type always sniffed from the bytes, never taken from the client;
 *   - a media id is served only for a message this site stored, and only to a
 *     session holding a read ticket bound to that (account, file) pair;
 *   - the cache has an age + size budget and is pruned on write and daily.
 *
 * @package UniomConnect
 */

defined( 'ABSPATH' ) || exit;

/**
 * Media transport, cache and upload handling.
 */
class Uniom_Connect_Media {

	/** Read ticket nonce action (never authorises a write). */
	const TOKEN_ACTION = 'unium_media_read';

	/** Bytes per streamed chunk. */
	const CHUNK = 65536;

	/** Cache budget: total size and age. Filterable per site. */
	const CACHE_MB  = 200;
	const CACHE_DAYS = 30;

	/** Longest edge of a generated thumbnail. */
	const THUMB_EDGE = 360;

	/**
	 * Hook registration.
	 */
	public static function init() {
		// The plugin already schedules unium_connect_daily_maintenance.
		add_action( 'unium_connect_daily_maintenance', array( __CLASS__, 'prune_daily' ) );
		add_action( 'wp_ajax_unium_inbox_media_ticket', array( __CLASS__, 'tickets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'web_server_notice' ) );
	}

	/**
	 * Cache location and why it matters.
	 *
	 * The cache lives under uploads, so the web server — not WordPress — is
	 * what has to refuse direct requests. Apache is covered by the .htaccess
	 * guard the inbox writes. nginx and LiteSpeed ignore .htaccess unless the
	 * host configures AllowOverride, so the requirement is printed on the
	 * plugin page whenever the cache holds files:
	 *
	 *     location ~* /uniom-connect-media/ { deny all; }
	 *
	 * No loopback request is made here: a page load must never wait on the
	 * network, and on nginx, LiteSpeed, basic-auth or a single-worker PHP-FPM
	 * a loopback cannot be answered at all, which used to hide the warning on
	 * exactly the hosts that need it. The optional background probe runs from
	 * the daily maintenance cron and only ever *adds* certainty.
	 *
	 * Files are named with a keyed hash (see cache_key()) so a leaked name
	 * cannot be derived from a file id, and every read still goes through the
	 * ticketed PHP route.
	 *
	 * @return void
	 */
	public static function web_server_notice() {
		if ( ! self::enabled() || ! current_user_can( self::capability() ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'uniom-connect' !== $page ) {
			return;
		}

		// Dismissal is a POST: no nonce ever rides in a URL.
		if ( isset( $_POST['unium_media_notice'] ) && 'off' === $_POST['unium_media_notice'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			check_admin_referer( 'unium_media_notice' );
			update_user_meta( get_current_user_id(), 'unium_media_notice_off', 1 );
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'unium_media_notice_off', true ) ) {
			return;
		}
		if ( ! self::cache_has_files() ) {
			return;
		}

		$confirmed = 'yes' === get_transient( 'unium_media_web_exposed' );
		$headline  = $confirmed
			? __( 'Uniom Connect: the media cache is reachable over HTTP.', 'uniom-connect' )
			: __( 'Uniom Connect: make sure the web server refuses direct access to the media cache.', 'uniom-connect' );
		$explain = $confirmed
			? __( 'This site answered a request for a file inside uploads/uniom-connect-media, so .htaccess is not being applied. Add this to the server block:', 'uniom-connect' )
			: __( 'Cached files live under uploads/uniom-connect-media and are meant to be read only through WordPress. Apache is covered by the .htaccess file in that directory; on nginx and LiteSpeed (which ignore .htaccess without AllowOverride) add this to the server block:', 'uniom-connect' );

		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p><p><code>location ~* /uniom-connect-media/ { deny all; }</code></p><form method="post" style="margin:0 0 10px">%s<input type="hidden" name="unium_media_notice" value="off"><button type="submit" class="button button-small">%s</button></form></div>',
			esc_html( $headline ),
			esc_html( $explain ),
			wp_nonce_field( 'unium_media_notice', '_wpnonce', true, false ),
			esc_html__( 'Hide this notice', 'uniom-connect' )
		);
	}

	/**
	 * Does the cache hold at least one media file?
	 *
	 * @return bool
	 */
	public static function cache_has_files() {
		foreach ( (array) glob( self::cache_dir() . '*' ) as $candidate ) {
			if ( is_file( $candidate ) && ! in_array( basename( $candidate ), array( 'index.php', '.htaccess' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Probe whether the cache directory answers over HTTP. Cron only.
	 *
	 * Writes one deterministically named file, asks the site for it, deletes it
	 * in the same request. A failed request (no loopback, basic auth, a
	 * single-worker FPM pool) is reported as "unknown", not "safe": the admin
	 * notice does not depend on this answer.
	 *
	 * @return bool
	 */
	public static function cache_is_web_exposed() {
		if ( ! self::cache_has_files() ) {
			set_transient( 'unium_media_web_exposed', 'no', DAY_IN_SECONDS );
			return false;
		}

		$dir   = self::cache_dir();
		$token = 'health-probe.txt';
		$probe = $dir . $token;
		$body  = 'uniom-connect-media-probe';
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! @file_put_contents( $probe, $body ) ) {
			set_transient( 'unium_media_web_exposed', 'unknown', DAY_IN_SECONDS );
			return false;
		}
		$uploads = wp_upload_dir( null, false );
		$url     = trailingslashit( $uploads['baseurl'] ) . 'uniom-connect-media/' . $token;
		$res     = wp_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		@unlink( $probe );

		$state = 'unknown';
		if ( ! is_wp_error( $res ) ) {
			$code    = (int) wp_remote_retrieve_response_code( $res );
			$state   = ( 200 === $code && $body === trim( (string) wp_remote_retrieve_body( $res ) ) ) ? 'yes' : 'no';
		}
		set_transient( 'unium_media_web_exposed', $state, DAY_IN_SECONDS );
		return 'yes' === $state;
	}

	/**
	 * Media UI enabled? One setting + one filter, as the module contract says.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$on = (bool) Uniom_Connect_Settings::get( 'inbox_media_enabled', true );
		return (bool) apply_filters( 'uniom_connect_inbox_media_enabled', $on );
	}

	/**
	 * Limits and capabilities handed to the browser.
	 *
	 * @return array
	 */
	public static function config() {
		$post_max   = self::bytes_from_ini( ini_get( 'post_max_size' ) );
		$upload     = self::bytes_from_ini( ini_get( 'upload_max_filesize' ) );
		// A file is refused by whichever limit is lower, so the browser must
		// know that number, not just post_max_size.
		$limits = array();
		if ( $post_max > 0 ) { $limits[] = $post_max; }
		if ( $upload > 0 ) { $limits[] = $upload; }
		$server_cap = $limits ? min( $limits ) : 0;
		$cap_file   = (int) apply_filters( 'uniom_connect_media_max_file', 50 * MB_IN_BYTES );
		if ( $server_cap > 0 ) {
			// Leave room for the multipart envelope and the other fields.
			$cap_file = min( $cap_file, max( MB_IN_BYTES, $server_cap - 65536 ) );
		}

		// Task 5 owns the settings UI; the gate and its defaults live here.
		// The panel stores one preference per user, so the gate is per user
		// too — with the site-wide option still able to lock it off.
		$gate     = class_exists( 'Uniom_Connect_Inbox_State' )
			? Uniom_Connect_Inbox_State::media_gate()
			: array(
				'policy' => (string) Uniom_Connect_Settings::get( 'inbox_media_autodownload', 'images' ),
				'max'    => 0,
			);
		$autoload = isset( $gate['policy'] ) ? (string) $gate['policy'] : 'images';

		return array(
			'enabled'      => self::enabled(),
			'maxPhoto'     => min( (int) apply_filters( 'uniom_connect_media_max_photo', 10 * MB_IN_BYTES ), $cap_file ),
			'maxFile'      => $cap_file,
			'serverCap'    => (int) $server_cap,
			'maxBatch'     => 10,
			'maxVoice'     => 300,
			'album'        => self::albums_supported(),
			'autodownload' => $autoload,
			// Byte ceiling for the automatic fetch (0 = no extra cap).
			'autodownloadMax' => isset( $gate['max'] ) ? (int) $gate['max'] : 0,
			// Same table the server validates against: the picker cannot offer
			// a type the uploader would refuse.
			'accept'       => '.' . implode( ',.', array_keys( self::mime_map() ) ),
			'endpoint'     => admin_url( 'admin-ajax.php' ),
		);
	}

	/**
	 * Does the gateway expose album (media group) sending?
	 *
	 * The Uniom bridge used by the WordPress plugin does not document
	 * sendMediaGroup for any account, so this is false unless a site opts in
	 * through the filter — which is why files go out as separate messages.
	 *
	 * @return bool
	 */
	public static function albums_supported() {
		return (bool) apply_filters( 'uniom_connect_inbox_media_albums', false );
	}

	/* ---------------------------------------------------------------------
	 * Read side: stream a cached file with Range support.
	 * ------------------------------------------------------------------- */

	/**
	 * `unium_inbox_media`: serve one media file through PHP.
	 *
	 * Accepted parameters (all optional but one of f / l):
	 *   c  account (credential) id     f  remote file id
	 *   l  local cache file name       n  download name
	 *   m  mime hint (only a hint)     k  variant: '' | t (thumb) | p (poster)
	 *   dl 1 = attachment              r  read ticket
	 *   nonce legacy write nonce (kept for the pre-module renderer only)
	 */
	public static function serve() {
		if ( ! is_user_logged_in() || ! current_user_can( self::capability() ) ) {
			self::fail( 403 );
		}

		$credential_id = isset( $_GET['c'] ) ? (int) $_GET['c'] : 0;
		$file_id       = isset( $_GET['f'] ) ? sanitize_text_field( wp_unslash( $_GET['f'] ) ) : '';
		$local         = isset( $_GET['l'] ) ? sanitize_file_name( wp_unslash( $_GET['l'] ) ) : '';
		$name          = isset( $_GET['n'] ) ? sanitize_file_name( wp_unslash( $_GET['n'] ) ) : '';
		$mime_hint     = isset( $_GET['m'] ) ? sanitize_text_field( wp_unslash( $_GET['m'] ) ) : '';
		$download      = ! empty( $_GET['dl'] );
		$variant       = isset( $_GET['k'] ) ? sanitize_key( wp_unslash( $_GET['k'] ) ) : '';

		if ( '' === $file_id && '' === $local ) {
			self::fail( 400 );
		}

		// A read ticket is bound to this account and this exact file, so
		// changing c= / f= / l= in the URL cannot reach another file. The
		// legacy write nonce stays accepted for renderers that predate the
		// module; the ownership check below still runs for both.
		if ( ! self::check_ticket( $credential_id, $file_id, $local, $variant ) ) {
			self::fail( 403 );
		}

		$dir = self::cache_dir();

		if ( '' !== $local ) {
			if ( ! Uniom_Connect_Inbox::is_safe_cache_name( $local ) ) {
				self::fail( 400 );
			}
			$path = $dir . $local;
			if ( ! self::owned( $credential_id, '', $local ) ) {
				self::fail( 403 );
			}
			if ( ! is_readable( $path ) ) {
				self::fail( 404 );
			}
			self::serve_variant( $path, $variant, $name, $download );
			return;
		}

		// Remote file id: only ever for a message this site stored.
		if ( ! self::owned( $credential_id, $file_id, '' ) ) {
			self::fail( 403 );
		}

		$path = self::cached_path( $file_id );
		if ( '' === $path ) {
			$path = self::fetch_remote( $credential_id, $file_id, $name, $mime_hint );
			if ( '' === $path ) {
				self::fail( 404 );
			}
		}

		self::serve_variant( $path, $variant, $name, $download );
	}

	/**
	 * Send the thumbnail/poster variant when asked (and possible).
	 *
	 * @param string $path      Cached source file.
	 * @param string $variant   '' | 't' | 'p'.
	 * @param string $name      Download name.
	 * @param bool   $download  Attachment when true.
	 * @param string $mime_hint Client hint.
	 */
	private static function serve_variant( $path, $variant, $name, $download ) {
		if ( 't' === $variant ) {
			$thumb = self::ensure_thumb( $path );
			if ( '' === $thumb ) {
				self::fail( 404 );
			}
			self::stream_file( $thumb, array( 'mime' => 'image/jpeg', 'inline' => true, 'name' => '' ) );
			return;
		}
		if ( 'p' === $variant ) {
			$poster = self::poster_path( $path );
			if ( '' === $poster ) {
				self::fail( 404 );
			}
			self::stream_file( $poster, array( 'mime' => 'image/jpeg', 'inline' => true, 'name' => '' ) );
			return;
		}
		self::stream_file(
			$path,
			array(
				'name'     => $name,
				'force_dl' => $download,
			)
		);
	}

	/**
	 * Read tickets for the browser, one call per batch of media it renders.
	 *
	 * POST items = JSON [{c,f,l,k}] -> { "c|f|l|k": {t, x} }.
	 */
	public static function tickets() {
		if ( ! is_user_logged_in() || ! current_user_can( self::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}
		check_ajax_referer( 'uniom_admin', 'nonce' );

		$raw = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '';
		$items = json_decode( (string) $raw, true );
		if ( ! is_array( $items ) ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to sign.', 'uniom-connect' ) ), 400 );
		}

		$out = array();
		$count = 0;
		foreach ( $items as $item ) {
			if ( ++$count > 100 ) {
				break;
			}
			if ( ! is_array( $item ) ) {
				continue;
			}
			$cred  = isset( $item['c'] ) ? (int) $item['c'] : 0;
			$fid   = isset( $item['f'] ) ? sanitize_text_field( (string) $item['f'] ) : '';
			$loc   = isset( $item['l'] ) ? sanitize_file_name( (string) $item['l'] ) : '';
			$kind  = isset( $item['k'] ) ? sanitize_key( (string) $item['k'] ) : '';
			if ( '' === $fid && '' === $loc ) {
				continue;
			}
			// Never sign a file this site did not store for this account.
			if ( ! self::owned( $cred, $fid, $loc ) ) {
				continue;
			}
			$out[ self::ticket_key( $cred, $fid, $loc, $kind ) ] = self::make_ticket( $cred, $fid, $loc, $kind );
		}

		wp_send_json_success( array( 'tickets' => $out ) );
	}

	/**
	 * Capability used by every media handler.
	 *
	 * @return string
	 */
	public static function capability() {
		return class_exists( 'Uniom_Connect_Admin' ) ? Uniom_Connect_Admin::CAPABILITY : 'manage_options';
	}

	/* ---------------------------------------------------------------------
	 * Tokens
	 * ------------------------------------------------------------------- */

	/**
	 * Cache key for one ticket (also the JSON key the browser uses).
	 *
	 * @param int    $cred Credential.
	 * @param string $fid  File id.
	 * @param string $loc  Local name.
	 * @param string $kind Variant.
	 * @return string
	 */
	public static function ticket_key( $cred, $fid, $loc, $kind ) {
		return (int) $cred . '|' . (string) $fid . '|' . (string) $loc . '|' . (string) $kind;
	}

	/**
	 * Sign (account, file, variant) into a short-lived read ticket.
	 *
	 * @param int    $cred Credential.
	 * @param string $fid  File id.
	 * @param string $loc  Local name.
	 * @param string $kind Variant.
	 * @return array {t, x}
	 */
	public static function make_ticket( $cred, $fid, $loc, $kind ) {
		$expiry = time() + (int) apply_filters( 'uniom_connect_media_ticket_ttl', 12 * HOUR_IN_SECONDS );
		$action = self::TOKEN_ACTION . '|' . self::ticket_key( $cred, $fid, $loc, $kind ) . '|' . $expiry;
		return array(
			't' => wp_create_nonce( $action ),
			'x' => $expiry,
		);
	}

	/**
	 * Validate the ticket on a media request (or the legacy write nonce).
	 *
	 * @param int    $cred Credential.
	 * @param string $fid  File id.
	 * @param string $loc  Local name.
	 * @param string $kind Variant.
	 * @return bool
	 */
	private static function check_ticket( $cred, $fid, $loc, $kind ) {
		$ticket = isset( $_GET['t'] ) ? sanitize_text_field( wp_unslash( $_GET['t'] ) ) : '';
		$expiry = isset( $_GET['x'] ) ? (int) $_GET['x'] : 0;

		if ( '' !== $ticket && $expiry > 0 ) {
			if ( $expiry < time() ) {
				return false;
			}
			$action = self::TOKEN_ACTION . '|' . self::ticket_key( $cred, $fid, $loc, $kind ) . '|' . $expiry;
			return (bool) wp_verify_nonce( $ticket, $action );
		}

		// Legacy renderer (pre-module): its URL carried the admin nonce, which
		// is also a write capability for every admin-ajax action. It stays
		// behind an opt-in filter that is off by default; a site that still
		// needs it is telling us its other renderer was not updated.
		if ( ! apply_filters( 'uniom_connect_media_allow_legacy_nonce', false ) ) {
			return false;
		}
		$legacy = isset( $_GET['nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['nonce'] ) ) : '';
		if ( '' !== $legacy && wp_verify_nonce( $legacy, 'uniom_admin' ) ) {
			return true;
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Ownership
	 * ------------------------------------------------------------------- */

	/**
	 * Is this file part of a message stored for this account?
	 *
	 * This is the ownership gate: an arbitrary file id from another account
	 * (or another site) has no row here and is refused. Cached for a few
	 * minutes because one thread hits it once per rendered file.
	 *
	 * @param int    $cred Credential.
	 * @param string $fid  File id.
	 * @param string $loc  Local cache name.
	 * @return bool
	 */
	public static function owned( $cred, $fid, $loc ) {
		global $wpdb;

		$cred = (int) $cred;
		$fid  = (string) $fid;
		$loc  = (string) $loc;

		if ( '' === $fid && '' === $loc ) {
			return false;
		}
		if ( '' !== $loc ) {
			// Only names this plugin generated are ever considered.
			if ( ! Uniom_Connect_Inbox::is_safe_cache_name( $loc ) ) {
				return false;
			}
		}

		$key = 'unium_media_own_' . md5( $cred . '|' . $fid . '|' . $loc );
		$hit = get_transient( $key );
		if ( 'yes' === $hit ) {
			return true;
		}

		$table  = Uniom_Connect_Inbox::table();
		$where  = 'credential_id = %d';
		$params = array( $cred );

		if ( '' !== $loc ) {
			$where   .= ' AND media LIKE %s';
			$params[] = '%' . $wpdb->esc_like( '"local":"' . $loc . '"' ) . '%';
		}
		if ( '' !== $fid ) {
			// A file id may be the message's own file or its thumbnail.
			$where   .= ' AND ( media LIKE %s OR media LIKE %s )';
			$params[] = '%' . $wpdb->esc_like( '"file_id":"' . $fid . '"' ) . '%';
			$params[] = '%' . $wpdb->esc_like( '"thumb":"' . $fid . '"' ) . '%';
		}
		$params[] = 1;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL
				$params
			)
		);

		if ( $found ) {
			set_transient( $key, 'yes', 5 * MINUTE_IN_SECONDS );
			return true;
		}
		// Not seen: remember the refusal only briefly — the row may still be
		// landing from a poll that just fetched the message.
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Cache
	 * ------------------------------------------------------------------- */

	/**
	 * Cache directory (optionally a protected sub-directory).
	 *
	 * @param string $sub '' | 'thumbs' | 'posters'.
	 * @return string Absolute path with trailing slash.
	 */
	public static function cache_dir( $sub = '' ) {
		$dir = Uniom_Connect_Inbox::media_cache_dir();
		if ( '' === (string) $sub ) {
			return $dir;
		}
		$path = $dir . $sub . '/';
		if ( ! is_dir( $path ) ) {
			wp_mkdir_p( $path );
		}
		if ( ! file_exists( $path . 'index.php' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@file_put_contents( $path . 'index.php', "<?php\n// Silence is golden.\n" );
		}
		return $path;
	}

	/**
	 * Cache file stem for one remote file id.
	 *
	 * Keyed with the site's auth salt, not a bare SHA-1: the cache lives in
	 * the public uploads tree, and a web server without AllowOverride serves
	 * those names directly. With a keyed hash the URL cannot be derived from
	 * the file id (which every inbox reader sees in the message JSON).
	 *
	 * @param string $seed File id (or a random token for uploads).
	 * @return string 40 hex chars, the shape the cache guard accepts.
	 */
	public static function cache_key( $seed ) {
		$secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'uniom-media';
		return substr( hash_hmac( 'sha256', (string) $seed, (string) $secret ), 0, 40 );
	}

	/**
	 * The cached file for one remote file id, if present.
	 *
	 * MIGRATION SHIM (remove one release after 2.4.1): files cached before the
	 * keyed naming are named sha1( file_id ). When the keyed name is missing we
	 * adopt such a file in place — rename it to the keyed name and repoint any
	 * stored `local` reference — instead of downloading it again (which the
	 * bridge often no longer serves) and leaving a publicly named leftover on
	 * disk.
	 *
	 * @param string $file_id Remote file id.
	 * @return string Absolute path, or ''.
	 */
	public static function cached_path( $file_id ) {
		$key = self::cache_key( $file_id );
		$dir = self::cache_dir();

		$hit = self::cache_file( $dir . $key );
		if ( '' !== $hit ) {
			return $hit;
		}

		$legacy = self::cache_file( $dir . sha1( (string) $file_id ) );
		if ( '' === $legacy ) {
			return '';
		}
		$ext  = strtolower( (string) pathinfo( $legacy, PATHINFO_EXTENSION ) );
		$dest = $dir . $key . '.' . $ext;
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		if ( ! @rename( $legacy, $dest ) || ! is_readable( $dest ) ) {
			// Could not rename (permissions): serve it where it is, it is still
			// inside our own cache directory and passes the name guard.
			return $legacy;
		}
		self::adopt_local_name( basename( $legacy ), basename( $dest ) );
		return $dest;
	}

	/**
	 * Absolute path of the first readable file matching one cache stem.
	 *
	 * @param string $stem Absolute path without extension.
	 * @return string
	 */
	private static function cache_file( $stem ) {
		foreach ( (array) glob( $stem . '.*' ) as $candidate ) {
			$base = basename( $candidate );
			if ( '.part' === substr( $base, -5 ) ) {
				continue;
			}
			if ( Uniom_Connect_Inbox::is_safe_cache_name( $base ) && is_readable( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Point stored `local` references at a renamed cache file.
	 *
	 * @param string $old Previous file name.
	 * @param string $new New file name.
	 */
	private static function adopt_local_name( $old, $new ) {
		global $wpdb;
		if ( '' === (string) $old || '' === (string) $new || $old === $new ) {
			return;
		}
		$needle = '%' . $wpdb->esc_like( '"local":"' . $old . '"' ) . '%';
		$from   = '"local":"' . $old . '"';
		$to     = '"local":"' . $new . '"';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . Uniom_Connect_Inbox::table() . ' SET media = REPLACE( media, %s, %s ) WHERE media LIKE %s', // phpcs:ignore WordPress.DB.PreparedSQL
				$from,
				$to,
				$needle
			)
		);
	}

	/**
	 * Cache extension for a downloaded file.
	 *
	 * Preference: the name the message carries (real document name), then the
	 * remote path, then the MIME type. The old code only looked at the remote
	 * path, so office documents were stored as .bin and downloaded as
	 * "uniom-media.bin".
	 *
	 * @param string $remote Remote file path.
	 * @param string $name   Local/display name.
	 * @param string $mime   MIME type.
	 * @return string Allowlisted extension, default bin.
	 */
	public static function cache_ext( $remote, $name = '', $mime = '' ) {
		$allow = Uniom_Connect_Inbox::media_ext_allowlist();
		$cands = array(
			strtolower( (string) pathinfo( (string) $name, PATHINFO_EXTENSION ) ),
			strtolower( (string) pathinfo( parse_url( (string) $remote, PHP_URL_PATH ), PATHINFO_EXTENSION ) ),
		);
		foreach ( $cands as $ext ) {
			$ext = (string) preg_replace( '/[^a-z0-9]/', '', $ext );
			if ( '' !== $ext && in_array( $ext, $allow, true ) ) {
				return $ext;
			}
		}

		$by_mime = array(
			'image/jpeg'              => 'jpg',
			'image/png'               => 'png',
			'image/gif'               => 'gif',
			'image/webp'              => 'webp',
			'image/bmp'               => 'bmp',
			'video/mp4'               => 'mp4',
			'video/webm'              => 'webm',
			'video/quicktime'         => 'mov',
			'audio/ogg'               => 'ogg',
			'audio/mpeg'              => 'mp3',
			'audio/mp4'               => 'm4a',
			'audio/wav'               => 'wav',
			'audio/x-wav'             => 'wav',
			'audio/flac'              => 'flac',
			'application/pdf'         => 'pdf',
			'application/zip'         => 'zip',
			'application/x-tgsticker' => 'tgs',
			'application/vnd.rar'     => 'rar',
			'application/x-rar'       => 'rar',
			'application/x-7z-compressed' => '7z',
			'application/gzip'        => 'gz',
			'application/x-tar'       => 'tar',
			'video/x-matroska'        => 'mkv',
		);
		$mime = strtolower( trim( explode( ';', (string) $mime )[0] ) );
		if ( isset( $by_mime[ $mime ] ) ) {
			return $by_mime[ $mime ];
		}
		return 'bin';
	}

	/**
	 * Resolve a remote file id to a cached local file, downloading once.
	 *
	 * @param int    $cred    Credential.
	 * @param string $file_id Remote file id.
	 * @param string $name    Display name (for the extension).
	 * @param string $mime    MIME hint (for the extension).
	 * @return string Absolute path, or '' on failure.
	 */
	private static function fetch_remote( $cred, $file_id, $name, $mime ) {
		if ( $cred && ! Uniom_Connect_Settings::has_account_key( $cred ) ) {
			return '';
		}
		$api = $cred ? Uniom_Connect_Api::instance()->for_credential( $cred ) : Uniom_Connect_Api::instance();

		$file = $api->get_file( $file_id );
		if ( is_wp_error( $file ) || empty( $file['file_path'] ) ) {
			return '';
		}

		$remote = (string) $file['file_path'];
		$ext    = self::cache_ext( $remote, $name, $mime );
		$dir    = self::cache_dir();
		$key    = self::cache_key( $file_id );
		$dest   = $dir . $key . '.' . $ext;
		$tmp    = $dest . '.part';

		$ok = $api->download_file( $remote, $tmp );
		if ( is_wp_error( $ok ) || ! file_exists( $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@unlink( $tmp );
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$moved = @rename( $tmp, $dest );
		if ( ! $moved || ! file_exists( $dest ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@unlink( $tmp );
			return '';
		}

		self::prune();
		return $dest;
	}

	/**
	 * Store one uploaded file in the cache.
	 *
	 * `move_uploaded_file()` failing used to be silenced while the row was
	 * still stamped with the local name, leaving a permanently broken bubble.
	 *
	 * @param string $tmp  Uploaded temp path.
	 * @param string $ext  Allowlisted extension.
	 * @return string|WP_Error Cache file name (not path).
	 */
	public static function store_upload( $tmp, $ext ) {
		$allow = Uniom_Connect_Inbox::media_ext_allowlist();
		$ext   = strtolower( (string) preg_replace( '/[^a-z0-9]/', '', (string) $ext ) );
		if ( ! in_array( $ext, $allow, true ) ) {
			$ext = 'bin';
		}
		$name = self::cache_key( uniqid( '', true ) . '|' . wp_rand() ) . '.' . $ext;
		$dest = self::cache_dir() . $name;

		$moved = false;
		if ( is_uploaded_file( $tmp ) ) {
			$moved = move_uploaded_file( $tmp, $dest );
		}
		if ( ! $moved && is_readable( $tmp ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			$moved = @copy( $tmp, $dest );
			if ( $moved ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
				@unlink( $tmp );
			}
		}
		if ( ! $moved || ! file_exists( $dest ) || filesize( $dest ) < 1 ) {
			return new WP_Error( 'uniom_media_store', __( 'The file could not be stored on the server.', 'uniom-connect' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		@chmod( $dest, 0640 );
		self::prune();
		return $name;
	}

	/**
	 * Thumbnail for an image, generated once with the WP image editor.
	 *
	 * @param string $path Source image.
	 * @return string Absolute thumb path, or '' when this file has no thumb.
	 */
	public static function ensure_thumb( $path ) {
		$size = is_readable( $path ) ? (int) filesize( $path ) : 0;
		if ( $size < 1 ) {
			return '';
		}

		$mime = self::sniff( $path, '' );
		if ( 'image/gif' === $mime || 'image/bmp' === $mime || 0 !== strpos( (string) $mime, 'image/' ) ) {
			// GIFs keep their animation and BMP has no editor support here: the
			// browser shows the file itself, and the client asks for it directly
			// instead of provoking a 404 on the thumbnail route.
			return '';
		}

		$dir  = self::cache_dir( 'thumbs' );
		$key  = self::cache_key( $path . '|' . $size . '|' . (int) filemtime( $path ) );
		$dest = $dir . $key . '.jpg';
		if ( is_readable( $dest ) ) {
			return $dest;
		}
		// A failed decode is not retried on every render: this image will not
		// start working, and the editor is the expensive part of the request.
		if ( get_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ) ) ) {
			return '';
		}

		// Pixel guard before the editor: a decompression bomb (a few KB that
		// decodes to gigabytes) must not be handed to GD at all.
		$dims = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! is_array( $dims ) || empty( $dims[0] ) || empty( $dims[1] ) ) {
			set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
			return '';
		}
		$max_pixels = (int) apply_filters( 'uniom_connect_media_max_pixels', 40 * 1000 * 1000 );
		if ( ( (int) $dims[0] * (int) $dims[1] ) > $max_pixels ) {
			set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
			return '';
		}

		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return '';
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
			return '';
		}
		$size_of = $editor->get_size();
		if ( ! is_array( $size_of ) || empty( $size_of['width'] ) || empty( $size_of['height'] ) ) {
			set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
			return '';
		}
		if ( $size_of['width'] > self::THUMB_EDGE || $size_of['height'] > self::THUMB_EDGE ) {
			$resized = $editor->resize( self::THUMB_EDGE, self::THUMB_EDGE, false );
			if ( is_wp_error( $resized ) ) {
				set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
				return '';
			}
		}
		$editor->set_quality( 78 );
		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
			set_transient( 'unium_thumb_fail_' . substr( $key, 0, 20 ), 1, HOUR_IN_SECONDS );
			return '';
		}
		if ( $saved['path'] !== $dest ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@rename( $saved['path'], $dest );
		}
		return is_readable( $dest ) ? $dest : '';
	}

	/**
	 * Poster frame stored next to a video, when one was supplied.
	 *
	 * There is no ffmpeg on this platform, so a poster exists only when the
	 * sender produced one in the browser. Callers degrade gracefully.
	 *
	 * @param string $path Video path.
	 * @return string Absolute poster path, or ''.
	 */
	public static function poster_path( $path ) {
		$dir = self::cache_dir( 'posters' );
		$key = self::cache_key( basename( $path ) );
		$p   = $dir . $key . '.jpg';
		return is_readable( $p ) ? $p : '';
	}

	/**
	 * Save a client-supplied poster frame for a cached video.
	 *
	 * The browser may hand over whatever canvas.toBlob() produced (PNG by
	 * default), so the bytes decide the name used for the check — naming it
	 * "poster.jpg" up front used to reject every poster that was not JPEG.
	 * The stored file is always our own JPEG re-encode.
	 *
	 * @param string $video_name Cached video file name.
	 * @param string $tmp        Uploaded image temp path.
	 * @return bool
	 */
	public static function store_poster( $video_name, $tmp ) {
		if ( ! Uniom_Connect_Inbox::is_safe_cache_name( (string) $video_name ) ) {
			return false;
		}
		$size = is_readable( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( $size < 1 || $size > 2 * MB_IN_BYTES ) {
			return false;
		}
		if ( ! is_uploaded_file( $tmp ) ) {
			return false;
		}

		// The poster must decode as a real image. It is never stored as the
		// bytes the client sent: it is re-encoded to JPEG here, so whatever
		// arrives the browser later gets is a file this code produced.
		$dims = @getimagesize( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		if ( ! is_array( $dims ) || empty( $dims[0] ) || empty( $dims[1] ) ) {
			return false;
		}
		$probe_ext = (string) image_type_to_extension( (int) $dims[2], false );
		$probe_ext = (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $probe_ext ) );
		if ( '' === $probe_ext ) {
			return false;
		}
		$checked = wp_check_filetype_and_ext(
			$tmp,
			'poster.' . $probe_ext,
			array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'webp'         => 'image/webp',
				'gif'          => 'image/gif',
				'bmp'          => 'image/bmp',
			)
		);
		if ( empty( $checked['type'] ) || 0 !== strpos( (string) $checked['type'], 'image/' ) ) {
			return false;
		}
		if ( ( (int) $dims[0] * (int) $dims[1] ) > 40 * 1000 * 1000 ) {
			return false;
		}
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			return false;
		}
		$editor = wp_get_image_editor( $tmp );
		if ( is_wp_error( $editor ) ) {
			return false;
		}
		$editor->set_quality( 80 );
		$dest = self::cache_dir( 'posters' ) . self::cache_key( (string) $video_name ) . '.jpg';
		$saved = $editor->save( $dest, 'image/jpeg' );
		if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
			return false;
		}
		if ( $saved['path'] !== $dest ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
			@rename( $saved['path'], $dest );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		@unlink( $tmp );
		// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		@chmod( $dest, 0640 );
		return is_readable( $dest );
	}

	/**
	 * Daily hook: prune with the age and size budget enforced, then probe (in
	 * the background, where a loopback is allowed to fail).
	 */
	public static function prune_daily() {
		self::prune( true );
		self::cache_is_web_exposed();
	}

	/**
	 * Bounded cache: drop files older than the age limit, then the oldest
	 * files until the directory is back under its size budget.
	 *
	 * Only ever touches files inside the plugin's own cache directories, and
	 * only files whose names look like ones this plugin wrote.
	 *
	 * @param bool $force Ignore the once-per-five-minutes guard.
	 */
	public static function prune( $force = false ) {
		if ( ! $force && get_transient( 'unium_media_prune' ) ) {
			return;
		}
		set_transient( 'unium_media_prune', 1, 5 * MINUTE_IN_SECONDS );

		$max_mb   = (int) apply_filters( 'uniom_connect_media_cache_mb', self::CACHE_MB );
		$max_age  = (int) apply_filters( 'uniom_connect_media_cache_days', self::CACHE_DAYS ) * DAY_IN_SECONDS;
		$max      = max( 1, $max_mb ) * MB_IN_BYTES;
		$now      = time();

		$files = array();
		$total = 0;
		$scan  = array( self::cache_dir(), self::cache_dir( 'thumbs' ), self::cache_dir( 'posters' ) );
		foreach ( $scan as $dir ) {
			foreach ( (array) glob( $dir . '*' ) as $path ) {
				if ( ! is_file( $path ) ) {
					continue;
				}
				$base = basename( $path );
				if ( 'index.php' === $base || '.htaccess' === $base ) {
					continue;
				}
				$size = (int) filesize( $path );
				$mtime = (int) filemtime( $path );
				$files[] = array( 'path' => $path, 'size' => $size, 'mtime' => $mtime );
				$total  += $size;
			}
		}

		if ( ! $files ) {
			return;
		}

		usort(
			$files,
			static function ( $a, $b ) {
				return $a['mtime'] - $b['mtime'];
			}
		);

		// 1. Age.
		foreach ( $files as $i => $f ) {
			if ( $max_age > 0 && ( $now - $f['mtime'] ) > $max_age ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
				if ( @unlink( $f['path'] ) ) {
					$total -= $f['size'];
					unset( $files[ $i ] );
				}
			}
		}

		// 2. Size (oldest first).
		if ( $total > $max ) {
			foreach ( $files as $f ) {
				if ( $total <= $max ) {
					break;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
				if ( @unlink( $f['path'] ) ) {
					$total -= $f['size'];
				}
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Streaming
	 * ------------------------------------------------------------------- */

	/**
	 * Emit one file with correct caching, Range and HEAD semantics.
	 *
	 * @param string $path Absolute path.
	 * @param array  $opts name, force_dl, hint, mime, inline.
	 */
	public static function stream_file( $path, $opts = array() ) {
		$opts = wp_parse_args(
			$opts,
			array(
				'name'     => '',
				'force_dl' => false,
				'hint'     => '',
				'mime'     => '',
				'inline'   => false,
			)
		);

		if ( ! is_readable( $path ) ) {
			self::fail( 404 );
		}

		$size = (int) filesize( $path );
		$ext  = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		$mime = '' !== $opts['mime'] ? $opts['mime'] : self::sniff( $path, $ext );
		if ( '' === $mime ) {
			$mime = 'application/octet-stream';
		}

		// Never render a type the browser could execute or that we cannot
		// vouch for; animated Telegram stickers are a download, not an image.
		$inline = $opts['inline'] || self::is_inline_type( $mime );
		if ( ! $inline ) {
			$opts['force_dl'] = true;
		}

		$name = (string) $opts['name'];
		if ( '' === $name ) {
			$name = 'uniom-media.' . ( '' !== $ext ? $ext : 'bin' );
		}
		$name = str_replace( array( '"', "\r", "\n", '\\' ), '', $name );
		if ( strlen( $name ) > 120 ) {
			$name = 'uniom-media.' . ( '' !== $ext ? $ext : 'bin' );
		}

		$etag = '"' . substr( sha1( $size . '|' . (int) filemtime( $path ) . '|' . basename( $path ) ), 0, 24 ) . '"';
		$mtime = (int) filemtime( $path );

		// Flush anything WordPress may have buffered before the body.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		nocache_headers(); // Removes WP's no-cache family first.
		// A browser copy must never outlive the ticket that authorised it: the
		// cache lifetime is the ticket lifetime, one minute short.
		$ttl     = (int) apply_filters( 'uniom_connect_media_ticket_ttl', 12 * HOUR_IN_SECONDS );
		$max_age = max( 60, min( $ttl, DAY_IN_SECONDS ) - 60 );
		header( 'Expires: ' . gmdate( 'D, d M Y H:i:s', time() + $max_age ) . ' GMT' );
		header( 'Cache-Control: private, max-age=' . (int) $max_age );
		header( 'Accept-Ranges: bytes' );
		header( 'ETag: ' . $etag );
		header( 'Last-Modified: ' . gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Type: ' . $mime );
		header(
			'Content-Disposition: ' . ( $opts['force_dl'] ? 'attachment' : 'inline' ) . '; filename="'
				. preg_replace( '/[^\x20-\x7e]/', '_', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name )
		);

		// Conditional GET: a 304 carries no body, so it must not advertise a length.
		$if_none = isset( $_SERVER['HTTP_IF_NONE_MATCH'] ) ? (string) wp_unslash( $_SERVER['HTTP_IF_NONE_MATCH'] ) : '';
		if ( '' !== $if_none && self::etag_matches( $if_none, $etag ) ) {
			status_header( 304 );
			header_remove( 'Content-Type' );
			header_remove( 'Content-Length' );
			header_remove( 'Content-Disposition' );
			exit;
		}

		$range   = isset( $_SERVER['HTTP_RANGE'] ) ? (string) wp_unslash( $_SERVER['HTTP_RANGE'] ) : '';
		$if_range = isset( $_SERVER['HTTP_IF_RANGE'] ) ? trim( (string) wp_unslash( $_SERVER['HTTP_IF_RANGE'] ) ) : '';
		// If-Range: the client asks for a range only while its copy is current.
		// Anything other than our current validator means "send the whole file".
		if ( '' !== $if_range && ! self::if_range_matches( $if_range, $etag, $mtime ) ) {
			$range = '';
		}
		$parsed  = '' !== $range ? self::parse_range( $range, $size ) : null;
		$is_head = isset( $_SERVER['REQUEST_METHOD'] ) && 'HEAD' === strtoupper( (string) $_SERVER['REQUEST_METHOD'] );

		if ( 'invalid' === $parsed ) {
			status_header( 416 );
			header( 'Content-Range: bytes */' . $size );
			header( 'Content-Length: 0' );
			exit;
		}

		$start = 0;
		$end   = $size - 1;
		if ( is_array( $parsed ) ) {
			status_header( 206 );
			$start = $parsed[0];
			$end   = $parsed[1];
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		} else {
			status_header( 200 );
		}

		$length = ( $size > 0 ) ? ( $end - $start + 1 ) : 0;
		header( 'Content-Length: ' . $length );

		if ( $is_head || $size < 1 ) {
			exit;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions
		$fh = fopen( $path, 'rb' );
		if ( ! $fh ) {
			exit;
		}
		if ( $start > 0 ) {
			fseek( $fh, $start ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$remaining = $length;
		while ( $remaining > 0 && ! feof( $fh ) ) {
			$read = fread( $fh, (int) min( self::CHUNK, $remaining ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false === $read || '' === $read ) {
				break;
			}
			echo $read; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			$remaining -= strlen( $read );
			flush();
			if ( connection_aborted() ) {
				break;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * Parse one Range header value.
	 *
	 * @param string $header Raw header.
	 * @param int    $size   File size.
	 * @return array|string|null [start, end] | 'invalid' | null (ignore).
	 */
	private static function parse_range( $header, $size ) {
		$header = trim( (string) $header );
		if ( ! preg_match( '/^bytes\s*=\s*(\d*)\s*-\s*(\d*)$/i', $header, $m ) ) {
			// Multi-range or a unit we do not serve: answer with the whole file.
			return null;
		}
		$start = '' === $m[1] ? null : (int) $m[1];
		$end   = '' === $m[2] ? null : (int) $m[2];

		if ( null === $start && null === $end ) {
			return 'invalid';
		}
		if ( $size < 1 ) {
			return 'invalid';
		}
		if ( null === $start ) {
			// Suffix range: the last N bytes.
			$len = (int) $end;
			if ( $len < 1 ) {
				return 'invalid';
			}
			$start = max( 0, $size - $len );
			$end   = $size - 1;
		} else {
			if ( $start >= $size ) {
				return 'invalid';
			}
			if ( null === $end || $end >= $size ) {
				$end = $size - 1;
			}
		}
		if ( $start > $end ) {
			return 'invalid';
		}
		return array( $start, $end );
	}

	/**
	 * Does an If-None-Match header match this ETag?
	 *
	 * @param string $header Raw header.
	 * @param string $etag   Our ETag (quoted).
	 * @return bool
	 */
	private static function etag_matches( $header, $etag ) {
		$header = trim( $header );
		if ( '*' === $header ) {
			return true;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( 0 === strpos( $candidate, 'W/' ) ) {
				$candidate = substr( $candidate, 2 );
			}
			if ( $candidate === $etag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does an If-Range validator still describe this representation?
	 *
	 * @param string $value Raw header (ETag or HTTP-date).
	 * @param string $etag  Our ETag (quoted).
	 * @param int    $mtime File mtime.
	 * @return bool
	 */
	private static function if_range_matches( $value, $etag, $mtime ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return true;
		}
		if ( '"' === substr( $value, 0, 1 ) || 0 === strpos( $value, 'W/' ) ) {
			return self::etag_matches( $value, $etag );
		}
		$when = strtotime( $value );
		// A date validator is exact: a changed file is newer than the date.
		return false !== $when && $when >= $mtime;
	}

	/**
	 * Types a browser may render inline.
	 *
	 * @param string $mime Sniffed MIME.
	 * @return bool
	 */
	private static function is_inline_type( $mime ) {
		$mime = strtolower( (string) $mime );
		if ( 0 === strpos( $mime, 'image/' ) && 'image/svg+xml' !== $mime ) {
			return true;
		}
		// Only the containers a browser actually plays inline. Everything else
		// that happens to be labelled audio/video (Matroska, for one) is served
		// as an attachment.
		$playable = array(
			'video/mp4', 'video/webm', 'video/quicktime',
			'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/x-wav', 'audio/flac', 'audio/aac',
			'application/pdf', 'text/plain', 'text/csv',
		);
		return in_array( $mime, $playable, true );
	}

	/**
	 * Extension → MIME map for everything the composer accepts.
	 *
	 * Derived from the inbox table so the cache allowlist, the validator and
	 * the browser's accept list cannot drift apart.
	 *
	 * @return array
	 */
	public static function mime_map() {
		return Uniom_Connect_Inbox::media_mime_map();
	}

	/**
	/**
	 * Raw finfo MIME of a file ('' when the extension is unavailable).
	 *
	 * @param string $path Absolute path.
	 * @return string Lowercase type without parameters.
	 */
	private static function finfo_mime( $path ) {
		if ( ! function_exists( 'finfo_open' ) ) {
			return '';
		}
		$finfo = finfo_open( FILEINFO_MIME_TYPE );
		if ( ! $finfo ) {
			return '';
		}
		$mime = strtolower( (string) finfo_file( $finfo, $path ) );
		finfo_close( $finfo );
		return trim( explode( ';', $mime )[0] );
	}

	/**
	 * Coarse family of a MIME type, for the upload agreement check.
	 *
	 * @param string $mime MIME type.
	 * @return string image|audio|video|text|pdf|zip|gzip|sticker|office|other
	 */
	private static function mime_family( $mime ) {
		$mime = strtolower( (string) $mime );
		if ( 0 === strpos( $mime, 'image/' ) ) { return 'image'; }
		if ( 0 === strpos( $mime, 'audio/' ) ) { return 'audio'; }
		if ( 0 === strpos( $mime, 'video/' ) ) { return 'video'; }
		if ( 0 === strpos( $mime, 'text/' ) ) { return 'text'; }
		if ( 'application/pdf' === $mime ) { return 'pdf'; }
		$archives = array(
			'application/zip', 'application/x-zip-compressed',
			'application/gzip', 'application/x-gzip', 'application/x-compressed-tar',
			'application/x-tar', 'application/x-7z-compressed',
			'application/vnd.rar', 'application/x-rar', 'application/rar-compressed', 'application/rar',
		);
		if ( in_array( $mime, $archives, true ) ) { return 'archive'; }
		if ( 'application/x-tgsticker' === $mime ) { return 'sticker'; }
		if ( in_array(
			$mime,
			array(
				'application/msword',
				'application/vnd.ms-excel',
				'application/vnd.ms-powerpoint',
				'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'application/vnd.openxmlformats-officedocument.presentationml.presentation',
				'application/rtf',
				'application/x-ole-storage',
				'application/x-cdfv2',
				'application/vnd.ms-office',
			),
			true
		) ) {
			return 'office';
		}
		return 'other';
	}

	/**
	 * Do the declared type and the bytes agree?
	 *
	 * Container formats legitimately disagree at the family level (an OOXML
	 * document is a zip, an audio-only WebM reports video/webm, a .tgs is
	 * gzip), so those pairs are spelled out instead of being waved through.
	 *
	 * @param string $declared Type from the extension whitelist.
	 * @param string $sniffed  finfo result.
	 * @param string $ext      Extension.
	 * @return bool
	 */
	private static function types_agree( $declared, $sniffed, $ext ) {
		$declared = strtolower( (string) $declared );
		$sniffed  = strtolower( (string) $sniffed );
		$ext      = strtolower( (string) $ext );

		if ( '' === $sniffed || 'application/octet-stream' === $sniffed ) {
			// finfo could not identify the container. Images were already
			// proven by getimagesize inside wp_check_filetype_and_ext.
			return 0 !== strpos( $declared, 'image/' );
		}

		$df = self::mime_family( $declared );
		$sf = self::mime_family( $sniffed );
		if ( $df === $sf ) {
			return true;
		}
		// Audio-only WebM/MP4 containers are reported as video.
		if ( in_array( $df, array( 'audio', 'video' ), true ) && in_array( $sf, array( 'audio', 'video' ), true ) ) {
			return true;
		}
		// OOXML documents live inside a zip; Telegram stickers are gzip.
		if ( in_array( $ext, array( 'docx', 'xlsx', 'pptx' ), true ) && in_array( $sf, array( 'archive' ), true ) ) {
			return true;
		}
		if ( 'tgs' === $ext && in_array( $sf, array( 'archive' ), true ) ) {
			return true;
		}
		// Legacy Office files are OLE containers finfo labels as "other".
		if ( in_array( $ext, array( 'doc', 'xls', 'ppt' ), true ) && in_array( $sf, array( 'office', 'other' ), true ) ) {
			return true;
		}
		// RTF and CSV are text with a declared application/* type.
		if ( in_array( $ext, array( 'rtf', 'csv', 'txt' ), true ) && 'text' === $sf ) {
			return true;
		}
		return false;
	}

	/**
	 * Validate one upload: WordPress' own check plus a byte-level agreement.
	 *
	 * @param string $tmp  Uploaded temp path.
	 * @param string $name Client file name.
	 * @return array|WP_Error {type, ext}
	 */
	public static function validate_upload( $tmp, $name ) {
		$checked = wp_check_filetype_and_ext( $tmp, $name, self::mime_map() );
		$type    = isset( $checked['type'] ) ? strtolower( (string) $checked['type'] ) : '';
		$ext     = isset( $checked['ext'] ) ? strtolower( (string) $checked['ext'] ) : '';

		if ( '' === $type || '' === $ext ) {
			// WordPress compares the declared type with finfo byte for byte and
			// then requires it in get_allowed_mime_types(). Its list spells rar
			// as application/rar and gz as application/x-gzip while finfo reports
			// application/x-rar and application/gzip, so those two can never pass
			// there. Archive and container extensions are therefore decided by
			// family against our own table; everything else keeps WordPress'
			// exact rule.
			$ours = wp_check_filetype( $name, self::mime_map() );
			$type = isset( $ours['type'] ) ? strtolower( (string) $ours['type'] ) : '';
			$ext  = isset( $ours['ext'] ) ? strtolower( (string) $ours['ext'] ) : '';
			if (
				'' === $type || '' === $ext
				|| ! in_array( $ext, self::alias_tolerant_exts(), true )
			) {
				return new WP_Error( 'uniom_media_type', __( 'This file type is not supported.', 'uniom-connect' ) );
			}
		}
		$sniffed = self::finfo_mime( $tmp );
		if ( ! self::types_agree( $type, $sniffed, $ext ) ) {
			return new WP_Error( 'uniom_media_mismatch', __( 'This file does not match its type.', 'uniom-connect' ) );
		}
		return array(
			'type' => $type,
			'ext'  => $ext,
		);
	}

	/**
	 * Extensions whose MIME alias differs between WordPress and finfo.
	 *
	 * @return string[]
	 */
	private static function alias_tolerant_exts() {
		return array( 'rar', 'gz', 'tgz', 'tar', '7z', 'zip', 'mkv' );
	}

	/**
	 * Real MIME type of a file, from its bytes.
	 *
	 * Only concrete media/document types are returned; anything else stays
	 * octet-stream so the browser cannot render it.
	 *
	 * @param string $path Absolute path.
	 * @param string $ext  Extension hint.
	 * @return string MIME or '' when unknown.
	 */
	public static function sniff( $path, $ext = '' ) {
		$by_ext = self::mime_map();

		$safe = array(
			'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp',
			'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/wav', 'audio/x-wav', 'audio/flac', 'audio/aac',
			'video/mp4', 'video/webm', 'video/quicktime',
			'application/pdf', 'application/zip', 'application/x-tgsticker',
			'application/msword',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'application/vnd.ms-excel',
			'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'application/vnd.ms-powerpoint',
			'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'application/rtf',
			'application/vnd.rar', 'application/x-rar',
			'application/x-7z-compressed', 'application/gzip', 'application/x-tar',
			'video/x-matroska',
			'text/plain', 'text/csv',
		);

		$mime = self::finfo_mime( $path );

		if ( in_array( $mime, $safe, true ) ) {
			return $mime;
		}
		// finfo says application/octet-stream (or something odd) for several
		// legitimate containers; trust the allowlisted extension then.
		$ext = strtolower( (string) preg_replace( '/[^a-z0-9]/', '', (string) $ext ) );
		if ( '' !== $ext && isset( $by_ext[ $ext ] ) ) {
			return $by_ext[ $ext ];
		}
		return in_array( $mime, $safe, true ) ? $mime : '';
	}

	/* ---------------------------------------------------------------------
	 * Send side
	 * ------------------------------------------------------------------- */

	/**
	 * `unium_inbox_send_media`: upload one file from the composer.
	 *
	 * Envelope is unchanged ({success, data:{message}}); `data.row` is added
	 * so the bubble can be reconciled without a refetch.
	 */
	public static function send() {
		// An oversized body is discarded by PHP before any handler runs, so the
		// nonce is gone with it: answer the real limit before the guard would
		// report "Choose a file first" (-1 from check_ajax_referer).
		$overflow = self::overflow_limit();
		if ( null !== $overflow ) {
			if ( ! is_user_logged_in() || ! current_user_can( self::capability() ) ) {
				wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
			}
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %s: server upload limit, e.g. "8 MB" */
						__( 'This file is larger than the server allows (%s). Raise post_max_size and upload_max_filesize, or send a smaller file.', 'uniom-connect' ),
						size_format( $overflow )
					),
				)
			);
		}

		check_ajax_referer( 'uniom_admin', 'nonce' );
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'uniom-connect' ) ), 403 );
		}

		$chat_id       = isset( $_POST['chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['chat_id'] ) ) : '';
		$credential_id = isset( $_POST['credential_id'] ) ? (int) $_POST['credential_id'] : 0;
		$caption       = isset( $_POST['caption'] ) ? sanitize_textarea_field( wp_unslash( $_POST['caption'] ) ) : '';
		$reply_to      = isset( $_POST['reply_to'] ) ? max( 0, (int) $_POST['reply_to'] ) : 0;
		$as_file       = ! empty( $_POST['as_file'] );
		$kind_hint     = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		$duration      = isset( $_POST['duration'] ) ? max( 0, (int) $_POST['duration'] ) : 0;
		$thread_id     = 0;
		if ( isset( $_POST['thread_id'] ) && '' !== $_POST['thread_id'] ) {
			$thread_id = max( 0, (int) $_POST['thread_id'] );
		}

		if ( '' === $chat_id ) {
			wp_send_json_error( array( 'message' => __( 'No chat selected.', 'uniom-connect' ) ) );
		}
		if ( empty( $_FILES['file'] ) || ! isset( $_FILES['file']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a file first.', 'uniom-connect' ) ) );
		}

		$upload_error = isset( $_FILES['file']['error'] ) ? (int) $_FILES['file']['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $upload_error ) {
			wp_send_json_error( array( 'message' => self::upload_error_message( $upload_error ) ) );
		}

		$tmp  = (string) $_FILES['file']['tmp_name'];
		$size = (int) $_FILES['file']['size'];
		if ( ! is_uploaded_file( $tmp ) || $size < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Choose a file first.', 'uniom-connect' ) ) );
		}

		$name = sanitize_file_name( wp_unslash( (string) $_FILES['file']['name'] ) );
		if ( '' === $name ) {
			$name = 'file';
		}
		$ext = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );

		// Type check: WordPress' own check (extension whitelist + getimagesize
		// for images) must agree with what the bytes say. A file named x.jpg
		// that is not an image never reaches the messenger.
		$checked = self::validate_upload( $tmp, $name );
		if ( is_wp_error( $checked ) ) {
			wp_send_json_error( array( 'message' => $checked->get_error_message() ) );
		}
		$mime = $checked['type'];
		$ext  = '' !== $checked['ext'] ? $checked['ext'] : $ext;

		$cap_photo = (int) apply_filters( 'uniom_connect_media_max_photo', 10 * MB_IN_BYTES );
		$cap_file  = (int) apply_filters( 'uniom_connect_media_max_file', 50 * MB_IN_BYTES );
		$post_max  = self::bytes_from_ini( ini_get( 'post_max_size' ) );
		$up_max    = self::bytes_from_ini( ini_get( 'upload_max_filesize' ) );
		foreach ( array( $post_max, $up_max ) as $server_cap ) {
			if ( $server_cap > 0 ) {
				$cap_file = min( $cap_file, max( MB_IN_BYTES, $server_cap ) );
			}
		}

		list( $method, $kind ) = self::route_upload( $mime, $ext, $size, $as_file, $kind_hint, $cap_photo );

		if ( $size > $cap_file ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: size limit in MB */
						__( 'This file is larger than the %d MB limit.', 'uniom-connect' ),
						(int) ( $cap_file / MB_IN_BYTES )
					),
				)
			);
		}

		if ( $credential_id && ! Uniom_Connect_Settings::has_account_key( $credential_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This account has no API key. Enable it on the Accounts tab.', 'uniom-connect' ) ) );
		}
		$api = $credential_id ? Uniom_Connect_Api::instance()->for_credential( $credential_id ) : Uniom_Connect_Api::instance();

		$fields = array();
		if ( '' !== $caption ) {
			$fields['caption'] = $caption;
		}
		if ( $reply_to > 0 ) {
			$fields['reply_to_message_id'] = $reply_to;
		}
		if ( $thread_id > 0 ) {
			$fields['message_thread_id'] = $thread_id;
		}
		if ( $duration > 0 && in_array( $kind, array( 'voice', 'audio', 'video', 'animation' ), true ) ) {
			$fields['duration'] = $duration;
		}
		if ( 'video' === $kind || 'animation' === $kind ) {
			$fields['supports_streaming'] = 'true';
		}

		$result = self::retry_native_chat_id(
			static function ( $id ) use ( $api, $method, $tmp, $name, $mime, $fields ) {
				return $api->send_media( $method, $id, $tmp, $name, $mime, $fields );
			},
			$chat_id
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Keep a local copy so the sent bubble renders immediately — and only
		// claim it in the row when the copy really happened.
		$local_ext  = in_array( $ext, Uniom_Connect_Inbox::media_ext_allowlist(), true ) ? $ext : 'bin';
		$local_name = self::store_upload( $tmp, $local_ext );
		if ( is_wp_error( $local_name ) ) {
			$local_name = '';
		}

		$media = Uniom_Connect_Inbox::extract_media( is_array( $result ) ? $result : array() );
		if ( ! is_array( $media ) ) {
			$media = array();
		}
		$media['kind']      = isset( $media['kind'] ) && '' !== $media['kind'] ? $media['kind'] : $kind;
		$media['mime_type'] = ! empty( $media['mime_type'] ) ? $media['mime_type'] : $mime;
		$media['file_size'] = ! empty( $media['file_size'] ) ? (int) $media['file_size'] : $size;
		$media['file_name'] = ! empty( $media['file_name'] ) ? (string) $media['file_name'] : $name;
		if ( $duration > 0 && empty( $media['duration'] ) ) {
			$media['duration'] = $duration;
		}
		if ( '' !== $local_name ) {
			$media['local'] = $local_name;
		}
		if ( ! empty( $_FILES['poster']['tmp_name'] ) && '' !== $local_name && self::store_poster( $local_name, (string) $_FILES['poster']['tmp_name'] ) ) {
			$media['poster'] = $local_name;
		}

		$text = $caption;
		if ( '' === $text ) {
			/* translators: %s: message content kind (photo, voice, …) */
			$text = '[' . sprintf( __( '%s attachment', 'uniom-connect' ), $kind ) . ']';
		}

		$sent_chat = isset( $result['chat'] ) && is_array( $result['chat'] ) ? $result['chat'] : array();
		$row_id    = Uniom_Connect_Inbox::record_outbound(
			isset( $sent_chat['id'] ) ? (string) $sent_chat['id'] : $chat_id,
			$text,
			isset( $result['message_id'] ) ? (int) $result['message_id'] : 0,
			$sent_chat,
			$credential_id,
			isset( $result['message_thread_id'] ) ? (int) $result['message_thread_id'] : $thread_id,
			'',
			$media,
			$reply_to
		);

		$row = null;
		if ( $row_id > 0 ) {
			global $wpdb;
			$raw = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM ' . Uniom_Connect_Inbox::table() . ' WHERE id = %d', $row_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				ARRAY_A
			);
			$row = Uniom_Connect_Inbox::ui_row( $raw );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Sent.', 'uniom-connect' ),
				'row'     => $row,
				'kind'    => $kind,
			)
		);
	}

	/**
	 * Detect the "PHP swallowed the body" case.
	 *
	 * @return int|null The post_max_size limit in bytes, or null when nothing overflowed.
	 */
	public static function overflow_limit() {
		$content_length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		$post_max       = self::bytes_from_ini( ini_get( 'post_max_size' ) );
		// PHP only drops the body when the limit is exceeded; a parsed form
		// means this was a normal request.
		if ( $content_length < 1 || ! empty( $_POST ) || ! empty( $_FILES ) ) {
			return null;
		}
		if ( $post_max > 0 && $content_length > $post_max ) {
			return $post_max;
		}
		return null;
	}

	/**
	 * Pick the gateway method for one upload.
	 *
	 * @param string $mime    Sniffed MIME.
	 * @param string $ext     Extension.
	 * @param int    $size    Bytes.
	 * @param bool   $as_file Force a document send.
	 * @param string $hint    Client kind (auto|photo|video|audio|voice|document|animation).
	 * @param int    $cap_photo Photo size cap.
	 * @return array [method, kind]
	 */
	private static function route_upload( $mime, $ext, $size, $as_file, $hint, $cap_photo ) {
		$mime = strtolower( (string) $mime );
		$is_image = 0 === strpos( $mime, 'image/' );
		// Only containers the messenger accepts as video go to sendVideo;
		// Matroska and anything else labelled video travels as a document.
		$is_video = in_array( $mime, array( 'video/mp4', 'video/webm', 'video/quicktime' ), true );
		$is_audio = 0 === strpos( $mime, 'audio/' );

		// A recording the composer marks as a voice note is a voice message
		// even when finfo sees the WebM container as video/webm.
		if ( 'voice' === $hint ) {
			$voice_cap = (int) apply_filters( 'uniom_connect_media_voice_cap', $cap_photo );
			if ( $size <= $voice_cap ) {
				return array( 'sendVoice', 'voice' );
			}
			return array( 'sendAudio', 'audio' );
		}
		if ( $as_file ) {
			return array( 'sendDocument', 'document' );
		}
		if ( $is_image ) {
			if ( 'image/gif' === $mime ) {
				return array( 'sendAnimation', 'animation' );
			}
			if ( $size <= $cap_photo ) {
				return array( 'sendPhoto', 'photo' );
			}
			return array( 'sendDocument', 'document' );
		}
		if ( $is_video ) {
			return array( 'sendVideo', 'video' );
		}
		if ( $is_audio ) {
			// A recording named voice.webm/ogg is a voice message.
			if ( in_array( strtolower( (string) $ext ), array( 'webm', 'ogg', 'opus' ), true ) && $size <= (int) apply_filters( 'uniom_connect_media_voice_cap', MB_IN_BYTES ) ) {
				return array( 'sendVoice', 'voice' );
			}
			return array( 'sendAudio', 'audio' );
		}
		return array( 'sendDocument', 'document' );
	}

	/**
	 * Human message for one PHP upload error code.
	 *
	 * @param int $code $_FILES error.
	 * @return string
	 */
	private static function upload_error_message( $code ) {
		switch ( (int) $code ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return sprintf(
					/* translators: %s: server upload limit */
					__( 'This file is larger than the server allows (%s).', 'uniom-connect' ),
					size_format( self::bytes_from_ini( ini_get( 'upload_max_filesize' ) ) )
				);
			case UPLOAD_ERR_PARTIAL:
				return __( 'The upload was interrupted. Please try again.', 'uniom-connect' );
			case UPLOAD_ERR_NO_TMP_DIR:
				return __( 'The server has no temporary folder to receive uploads.', 'uniom-connect' );
			case UPLOAD_ERR_CANT_WRITE:
				return __( 'The server could not write the uploaded file to disk.', 'uniom-connect' );
			case UPLOAD_ERR_EXTENSION:
				return __( 'A server extension stopped the upload.', 'uniom-connect' );
			default:
				return __( 'Choose a file first.', 'uniom-connect' );
		}
	}

	/**
	 * Some bridges store a "-100…" id for channels but only accept the
	 * native id on writes. Retry once with the id key on "chat not found".
	 *
	 * @param callable $call    Callback receiving a chat-id string.
	 * @param string   $chat_id Stored chat id.
	 * @return mixed
	 */
	private static function retry_native_chat_id( $call, $chat_id ) {
		$result = $call( (string) $chat_id );
		if ( ! is_wp_error( $result ) || false === stripos( $result->get_error_message(), 'chat not found' ) ) {
			return $result;
		}
		$alt = Uniom_Connect_Directory::id_key( $chat_id );
		if ( '' === $alt || (string) $chat_id === $alt ) {
			return $result;
		}
		return $call( $alt );
	}

	/**
	 * Parse a php.ini size ("8M", "1G", "512K") into bytes.
	 *
	 * @param string $value Raw ini value.
	 * @return int
	 */
	public static function bytes_from_ini( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || '-1' === $value ) {
			return 0; // unlimited
		}
		$unit  = strtolower( substr( $value, -1 ) );
		$num   = (float) $value;
		switch ( $unit ) {
			case 'g':
				$num *= 1024;
				// Fall through.
			case 'm':
				$num *= 1024;
				// Fall through.
			case 'k':
				$num *= 1024;
				break;
		}
		return (int) $num;
	}

	/**
	 * Terminate the request with a status and no body.
	 *
	 * @param int $code HTTP status.
	 */
	private static function fail( $code ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( (int) $code );
		header( 'Content-Length: 0' );
		exit;
	}
}